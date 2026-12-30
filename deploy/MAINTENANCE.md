# صيانة القرص ودوكر على سيرفر الإنتاج

يحدّد هذا المستند سياسة **آمنة ومحدودة** لمنع تراكم صور Docker وكاش البناء على
مضيف الإنتاج (`fahimni.me`). طُبّقت بعد حادثة امتلاء القرص (76GB → 41GB →
44GB) التي كان سببها صور Docker القديمة وكاش BuildKit، لا فيديوهات المعلمين.

## الملخّص

| العنصر | الحدّ | آلية التنفيذ |
|--------|-------|--------------|
| صور إصدارات `fahimni-*` | الإصدار الحالي + نسخة Rollback المسجّلة + أحدث نسخة سابقة (≤ 3 وسوم) | `fahimni-docker-gc` (يوميًا) |
| كاش البناء (BuildKit) | ≤ 8 GiB | `docker builder prune -a --keep-storage` (يوميًا) |
| مجلدات `releases/` | الحالي + Rollback + 3 أحدث (≤ 5) | `fahimni-docker-gc` (يوميًا) |
| إصدار يُركَّب منه ملف داخل حاوية قائمة | لا يُحذف أبدًا | `fahimni-docker-gc` (`container_uses_path`) |
| تنبيه استخدام القرص | عند بلوغ 75% | `fahimni-disk-alert` (كل ساعة) |
| توقّف الموقع (522/502/500) | إشعار خلال دقيقة | `fahimni-uptime-probe` (كل دقيقة) + GitHub Actions (`*/5`) |

**لا يُلمس إطلاقًا:** الـVolumes، النسخ الاحتياطية، قواعد البيانات، مساحة
تخزين التطبيق، ملفات الفيديو المحلية، وأصول Bunny.

## السكربتات

- `deploy/scripts/docker-gc.sh` → يُثبَّت كـ`/usr/local/bin/fahimni-docker-gc`.
- `deploy/scripts/disk-alert.sh` → يُثبَّت كـ`/usr/local/bin/fahimni-disk-alert`.
- `deploy/scripts/uptime-probe.sh` → يُثبَّت كـ`/usr/local/bin/fahimni-uptime-probe`
  (مراقبة التوفّر + تنبيه فوري — انظر قسم «التنبيه الفوري»).

كل هذه مكتفية ذاتيًا، و`docker-gc.sh` يتجاهل التنفيذ أثناء وجود قفل نشر
(`.deploy.lock`) أو عملية بناء/نشر جارية.

## حماية مجلّدات الإصدارات (حادثة 522)

لا يحذف `docker-gc.sh` أبدًا مجلّد إصدار **يشير إليه تركيب حاوية قائمة**
(`container_uses_path`). كان حذف إصدار يُركَّب منه ملف إعداد Caddy هو سبب
حادثة **Cloudflare 522** بتاريخ 2026-12-30: بعد إعادة تشغيل الخادم فشلت حاوية
البوابة في الإقلاع لأن مصدر التركيب اختفى. بالإضافة لذلك، صار إعداد البوابة
يُحفظ في مسار ثابت `/opt/fahimni/edge` (خارج `releases/`) ويثبّته
`fresh-install.sh` عبر `FAHIMNI_CADDYFILE`.

## التنبيه الفوري (الموقع متوقّف → إشعار خلال دقيقة)

السبب الجذري لتأخّر الكشف في حادثة 522 (≈7.5 ساعة) هو **غياب المراقبة**. أوقف
`uptime-probe.sh` هذه الفجوة بطبقتين:

1. **على المضيف (كل دقيقة):** يفحص المنافذ العامة ويعيد فحص الفشل مرة واحدة
   قبل التنبيه، ثم ينشر تنبيهًا عاجلًا إلى **ntfy.sh**، ولا يكرّر التنبيه حتى
   يتعافى الموقع (ثم يرسل إشعار تعافٍ).
2. **خارج المضيف (GitHub Actions):** سير عمل `Uptime probe (external)`
   (`*/5 * * * *`) يجري على خوادم GitHub، فيكتشف حتى انقطاع الخادم بالكامل.

السر (`ntfy` الموضوع) يُقرأ من `/etc/fahimni/alerts.env` (نمط 600) ومن سرّ
المستودع `FAHIMNI_ALERT_NTFY_URL`، ولا يُكتب في أي ملف متعقّب في git.

التركيب على المضيف:

```bash
install -m 755 deploy/scripts/uptime-probe.sh /usr/local/bin/fahimni-uptime-probe
install -d -m 755 /var/lib/fahimni
install -m 644 /dev/stdin /etc/cron.d/fahimni-alerts <<'CRON'
# Fahimni uptime alerting — every minute.
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * root set -a; . /etc/fahimni/alerts.env; set +a; /usr/local/bin/fahimni-uptime-probe --state-file /var/lib/fahimni/uptime-probe.state >> /var/log/fahimni-uptime-probe.log 2>&1
CRON
```

تشغيل يدوي آمن (طباعة فقط، بلا تنبيه):

```bash
FAHIMNI_ALERT_NTFY_URL=... /usr/local/bin/fahimni-uptime-probe --no-alert
```

اختبار مسار التنبيه الحقيقي (يرسل فعليًا، للتحقّق من الوصول):

```bash
set -a; . /etc/fahimni/alerts.env; set +a
/usr/local/bin/fahimni-uptime-probe --confirm-delay 0 https://fahimni.invalid-test.example/
```

**ملاحظة:** تُعطِّل GitHub سير العمل المجدول على المستودع العام بعد 60 يومًا
بلا نشاط، وترسل بريدًا للمالك؛ يبقى فحص المضيف يعمل. أعد تفعيله من تبويب Actions.

## التركيب على المضيف (آمن، idempotent)

```bash
install -m 755 deploy/scripts/docker-gc.sh   /usr/local/bin/fahimni-docker-gc
install -m 755 deploy/scripts/disk-alert.sh  /usr/local/bin/fahimni-disk-alert
install -m 644 /dev/stdin /etc/cron.d/fahimni-maintenance <<'CRON'
# Fahimni production maintenance
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
30 4 * * * root /usr/local/bin/fahimni-docker-gc >> /var/log/fahimni-docker-gc.log 2>&1
15 * * * * root /usr/local/bin/fahimni-disk-alert >> /var/log/fahimni-disk-alert.log 2>&1
CRON
```

قابل للتشغيل يدويًا في أي وقت (تشغيل تجريبي آمن):

```bash
/usr/local/bin/fahimni-docker-gc      # حدود واضحة، لا حذف شامل
FAHIMNI_DISK_VERBOSE=1 /usr/local/bin/fahimni-disk-alert
```

## علاقة السياسة بالنشر

- يبقى `fresh-install.sh` كما هو: لا يحذف كاشًا ولا صورًا (لمنع أي مفاجأة أثناء
  النشر).
- التنظيف يحدث **بعد** نجاح النشر والتحقق من صحة الموقع، وليس قبله — عبر المهمة
  اليومية، مع ضمانها عدم العمل أثناء النشر. يُنصح بتشغيل
  `/usr/local/bin/fahimni-docker-gc` يدويًا بعد أي نشر تمّ التحقق منه يدويًا.
- **متابعة مقترحة (لم تُطبّق بعد):** استدعاء `fahimni-docker-gc` من
  `fresh-install.sh` في نهاية خطوة التحقق فقط، بعد التأكد من ثبات السياسة الحالية
  عبر عدة نشرات.
