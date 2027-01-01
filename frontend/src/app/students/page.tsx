'use client';

import { Suspense, useEffect, useRef, useState } from 'react';
import { useSearchParams } from 'next/navigation';
import { useAuth } from '@/store';
import { useLocale } from '@/store/locale';
import { Card, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select } from '@/components/ui/select';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/components/ui/dialog';
import { confirmDialog } from '@/components/ui/confirm-dialog';
import { TableSkeleton } from '@/components/ui/skeleton';
import { EmptyState } from '@/components/ui/empty-state';
import {
  Users, Loader2, MonitorSmartphone, RotateCcw, Settings2, Search, Mail, Calendar,
  BookOpen, Award, TrendingUp, XCircle, CheckCircle2, UserX, Clock, Smartphone, Star,
  Coins, Trophy, Activity as ActivityIcon, History, Ticket, Play, Trash2,
} from 'lucide-react';
import { toast } from 'sonner';
import { getApiErrorMessage } from '@/services/api';

const API = process.env.NEXT_PUBLIC_API_URL || '/api/v1';

function StudentsPageInner() {
  const { check } = useAuth();
  const { locale } = useLocale();
  const t = (ar: string, en: string) => (locale === 'ar' ? ar : en);

  const [students, setStudents] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);
  const [seats, setSeats] = useState<any>(null);
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [courseFilter, setCourseFilter] = useState('');
  const [page, setPage] = useState(1);
  const [pagination, setPagination] = useState<any>({ current_page: 1, last_page: 1, per_page: 25, total: 0 });
  const [stats, setStats] = useState<any>(null);
  const [courseOptions, setCourseOptions] = useState<{ id: string; title: string }[]>([]);
  const [profile, setProfile] = useState<any>(null);
  const [profileLoading, setProfileLoading] = useState(false);
  const [videoReport, setVideoReport] = useState<any>(null);
  const [limitTarget, setLimitTarget] = useState<any>(null);
  const [limitVal, setLimitVal] = useState('1');
  const [busyId, setBusyId] = useState('');

  const headers = () => {
    const token = localStorage.getItem('lms_authed');
    const tid = localStorage.getItem('tenant_id');
    return { 'Content-Type': 'application/json', 'X-Tenant-Id': tid || '', Accept: 'application/json' };
  };

  // Search, course and page are all resolved server-side so the list keeps
  // working however many students a teacher has; typing is debounced so we do
  // not fire a request per keystroke.
  const load = (opts: { q?: string; course?: string; page?: number } = {}) => {
    const params = new URLSearchParams();
    const q = opts.q ?? debouncedSearch;
    const course = opts.course ?? courseFilter;
    if (q) params.set('q', q);
    if (course) params.set('course_id', course);
    params.set('page', String(opts.page ?? page));
    params.set('per_page', '25');

    setLoading(true);
    fetch(`${API}/teacher/students?${params.toString()}`, { headers: headers() })
      .then(r => r.json())
      .then(d => {
        setStudents(d.students || []);
        if (d.pagination) setPagination(d.pagination);
        if (d.stats) setStats(d.stats);
      })
      .catch(() => {})
      .finally(() => setLoading(false));
  };
  const loadSeats = () => {
    // Seats = distinct students with a currently-effective enrollment
    // (active/completed, not expired, not archived). Server-owned value.
    fetch(`${API}/teacher/plan`, { headers: headers() })
      .then(r => r.json()).then(d => setSeats(d.usage?.students || null)).catch(() => {});
  };
  // Course dropdown options come from the course list, not from the current
  // page of students — otherwise filtering by a course would be impossible
  // once that course's students are on a later page.
  const loadCourses = () => {
    fetch(`${API}/courses`, { headers: headers() })
      .then(r => r.json())
      .then(d => {
        const list = Array.isArray(d?.courses) ? d.courses : Array.isArray(d) ? d : [];
        setCourseOptions(list.map((c: any) => ({ id: c.id, title: c.title })).filter((c: any) => c.id && c.title));
      })
      .catch(() => {});
  };
  useEffect(() => { if (check()) loadSeats(); }, [check()]);
  useEffect(() => { if (check()) loadCourses(); }, [check()]);
  // Debounce: only query the server once the teacher pauses typing.
  useEffect(() => {
    const id = setTimeout(() => { setDebouncedSearch(search); setPage(1); }, 400);
    return () => clearTimeout(id);
  }, [search]);
  // One loader owns every server-side filter, so they compose predictably.
  useEffect(() => { if (check()) load(); /* eslint-disable-next-line react-hooks/exhaustive-deps */ }, [check(), debouncedSearch, courseFilter, page]);

  const openProfile = async (s: any) => {
    setProfileLoading(true);
    setVideoReport(null);
    try {
      const res = await fetch(`${API}/teacher/students/${s.id}`, { headers: headers() });
      if (!res.ok) throw new Error();
      setProfile((await res.json()).student);
      // Video watch report loads alongside; a failure only hides that section.
      fetch(`${API}/teacher/students/${s.id}/video-progress`, { headers: headers() })
        .then(r => r.ok ? r.json() : null).then(d => setVideoReport(d)).catch(() => {});
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر تحميل ملف الطالب', 'Could not load the student profile'))); }
    setProfileLoading(false);
  };

  // انتقال مباشر من «متابعة الطلاب»: /students?student=<id> يفتح ملف الطالب.
  const searchParams = useSearchParams();
  const deepLinked = useRef(false);
  useEffect(() => {
    const target = searchParams.get('student');
    if (!target || deepLinked.current) return;
    deepLinked.current = true;
    // The student may sit on a different page than the one currently loaded,
    // so open the profile straight by id.
    void openProfile({ id: target });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [searchParams]);

  const saveLimit = async () => {
    if (!limitTarget) return;
    setBusyId(limitTarget.id);
    try {
      const res = await fetch(`${API}/teacher/students/${limitTarget.id}/device-limit`, { method: 'POST', headers: headers(), body: JSON.stringify({ max_devices: Math.max(1, Number(limitVal) || 1), notes: 'override' }) });
      if (!res.ok) throw new Error();
      toast.success(t(`تم منح ${limitTarget.name} الدخول من ${limitVal} أجهزة`, `Granted ${limitTarget.name} ${limitVal} device(s)`));
      setLimitTarget(null); load();
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر حفظ حد الأجهزة', 'Could not save the device limit'))); }
    setBusyId('');
  };

  const resetDevices = async (s: any) => {
    if (!(await confirmDialog({
      danger: true,
      description: t(`إعادة تعيين أجهزة ${s.name}؟ سيتم فصل كل أجهزته الحالية ويُطلب منه تسجيل الدخول من جديد، ثم يمكنه الدخول من أي جهاز يريد.`, `Reset ${s.name}'s devices? All current devices will be unbound and they will be asked to sign in again, then can log in from any device they want.`),
    }))) return;
    setBusyId(s.id);
    try {
      const res = await fetch(`${API}/teacher/students/${s.id}/reset-devices`, { method: 'POST', headers: headers() });
      if (!res.ok) throw new Error();
      toast.success(t(`تم إعادة تعيين أجهزة ${s.name} — يمكنه الدخول من جهاز جديد الآن`, `Devices reset for ${s.name} — they can log in from a new device now`));
      if (profile?.id === s.id) openProfile(s);
      load();
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر إعادة تعيين الأجهزة', 'Could not reset the devices'))); }
    setBusyId('');
  };

  // إزالة جهاز واحد بعينه (هاتف مفقود، متصفح مشترك) — يُحرَّر مقعده ويُنهى
  // الارتباط به، ويُطلب من الطالب تسجيل الدخول من جديد.
  const removeDevice = async (s: any, dv: any) => {
    if (!(await confirmDialog({
      danger: true,
      description: t(`إزالة جهاز «${dv.device_name || t('جهاز غير معروف', 'Unknown device')}»؟ سيُفصل هذا الجهاز ويُطلب من الطالب تسجيل الدخول من جديد.`, `Remove device "${dv.device_name || 'Unknown device'}"? It will be unbound and the student must sign in again.`),
    }))) return;
    setBusyId(dv.id);
    try {
      const res = await fetch(`${API}/teacher/students/${s.id}/devices/${dv.id}`, { method: 'DELETE', headers: headers() });
      if (!res.ok) throw new Error();
      toast.success(t('تمت إزالة الجهاز — سجّل الطالب الدخول من جديد', 'Device removed — the student must sign in again'));
      if (profile?.id === s.id) openProfile(s);
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر إزالة الجهاز', 'Could not remove the device'))); }
    setBusyId('');
  };

  const clearOverride = async (s: any) => {
    if (!(await confirmDialog({ description: t('إزالة الصلاحية الخاصة عن هذا الطالب؟', 'Remove the special grant from this student?') }))) return;
    setBusyId(s.id);
    try {
      const res = await fetch(`${API}/teacher/students/${s.id}/device-limit`, { method: 'DELETE', headers: headers() });
      if (!res.ok) throw new Error();
      toast.success(t('تمت إزالة الصلاحية — عاد للحد الافتراضي', 'Override removed — back to default'));
      if (profile?.id === s.id) openProfile(s);
      load();
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر إزالة الصلاحية', 'Could not remove the override'))); }
    setBusyId('');
  };

  // حذف حساب طالب مكرّر/شارد (طالب سجّل بالكود ثم أنشأ حساباً جديداً). الحذف
  // ناعم وقابل للاستعادة من الإدارة: تُحفظ النتائج والسجل وتُؤرشف التسجيلات
  // ليُحرَّر المقعد.
  const deleteStudent = async (s: any) => {
    if (!(await confirmDialog({
      danger: true,
      title: t('حذف حساب الطالب', 'Delete student account'),
      confirmLabel: t('حذف الحساب', 'Delete account'),
      description: t(
        `سيتم حذف حساب «${s.name}» وإزالة تسجيلاته من كورسات منصتك. تُحفظ النتائج وسجل النشاط للمراجعة، ويُحرَّر المقعد. لا يمكن التراجع من هنا.`,
        `Deletes ${s.name}'s account and removes their enrollments from your courses. Results and activity stay for review and the seat is freed. This cannot be undone from here.`,
      ),
    }))) return;
    setBusyId(s.id);
    try {
      const res = await fetch(`${API}/teacher/students/${s.id}`, { method: 'DELETE', headers: headers() });
      if (!res.ok) throw new Error();
      toast.success(t(`تم حذف حساب ${s.name}`, `${s.name}'s account was deleted`));
      if (profile?.id === s.id) setProfile(null);
      load();
      loadSeats();
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر حذف الحساب', 'Could not delete the account'))); }
    setBusyId('');
  };

  const resetAllDevices = async () => {
    if (!(await confirmDialog({
      danger: true,
      description: t('إعادة تعيين أجهزة جميع الطلاب؟ سيتم فصل كل الأجهزة الحالية لكل طالب ويُطلب منهم تسجيل الدخول من جديد، ثم يستطيع كل طالب الدخول من أي جهاز يريد. لا يمسّ هذا الإجراء حدود الأجهزة ولا صلاحياتها الفردية، ولا بيانات الدروس أو النتائج.', 'Reset devices for all students? Every current device is unbound and each student is asked to sign in again, then can log in from any device they want. This does not change any device limit or individual grant, and leaves lesson data and results untouched.'),
    }))) return;
    setBusyId('__all__');
    try {
      const res = await fetch(`${API}/teacher/students/reset-all-devices`, { method: 'POST', headers: headers() });
      if (!res.ok) throw new Error();
      const d = await res.json().catch(() => ({}));
      toast.success(t(`تم إعادة تعيين أجهزة ${d.students ?? students.length} طالباً — يمكنهم الدخول من أجهزة جديدة الآن`, `Devices reset for ${d.students ?? students.length} students — they can log in from new devices now`));
      setProfile(null); load();
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر إعادة تعيين الأجهزة', 'Could not reset the devices'))); }
    setBusyId('');
  };

  const resetAllLimits = async () => {
    if (!(await confirmDialog({
      description: t('إزالة كل الصلاحيات الفردية للأجهزة؟ سيعود كل طالب إلى الحد الافتراضي للمنصة. هذا تغيير سياسة فقط: لا يُفصل أي جهاز ولا تُنهى أي جلسة.', 'Remove every individual device grant? Every student returns to the platform default limit. This is a policy-only change: no device is unbound and no session is ended.'),
    }))) return;
    setBusyId('__limits__');
    try {
      const res = await fetch(`${API}/teacher/students/reset-all-limits`, { method: 'POST', headers: headers() });
      if (!res.ok) throw new Error();
      const d = await res.json().catch(() => ({}));
      toast.success(t(`تمت إزالة ${d.removed ?? 0} صلاحية فردية — الجميع على الحد الافتراضي`, `Removed ${d.removed ?? 0} individual grants — everyone on the default limit`));
      setProfile(null); load();
    } catch (err) { toast.error(getApiErrorMessage(err, t('تعذر إزالة الصلاحيات', 'Could not remove the grants'))); }
    setBusyId('');
  };

  const openLimit = (s: any) => { setLimitTarget(s); setLimitVal(String(s.max_devices)); };

  const hasFilter = !!(search || courseFilter);

  const statCards = [
    { label: t('الطلاب', 'Students'), value: stats?.students ?? pagination.total, icon: Users, color: '#0d9488' },
    { label: t('إجمالي النقاط', 'Total points'), value: stats?.points ?? 0, icon: Coins, color: '#d97706' },
    { label: t('إنجازات مفتوحة', 'Achievements'), value: stats?.achievements ?? 0, icon: Trophy, color: '#7c3aed' },
    { label: t('اختبارات ناجحة', 'Exams passed'), value: stats?.exams_passed ?? 0, icon: Award, color: '#059669' },
  ];

  return (
    <div className="space-y-6 max-w-7xl mx-auto">
      <div className="flex flex-wrap items-center gap-3">
        <span className="flex h-12 w-12 items-center justify-center rounded-2xl bg-teal-500/10">
          <Users className="h-6 w-6 text-teal-600" />
        </span>
        <div>
          <h1 className="text-2xl sm:text-3xl font-bold">{t('الطلاب', 'Students')}</h1>
          <p className="text-muted-foreground mt-1">{t('إدارة كاملة: الأداء، الأجهزة، الحدود، وإعادة التعيين', 'Full control: performance, devices, limits & resets')}</p>
        </div>
        {seats && (
          <div className="flex items-center gap-2 rounded-full bg-teal-50 px-4 py-2 text-sm font-semibold text-teal-700 ms-auto">
            <Users className="h-4 w-4" />
            {seats.unlimited
              ? t(`${seats.used} مقعد مستخدم (غير محدود)`, `${seats.used} seats used (unlimited)`)
              : t(`${seats.used} / ${seats.limit} مقعد · متاح ${seats.remaining}`, `${seats.used} / ${seats.limit} seats · ${seats.remaining} available`)}
          </div>
        )}
        <a
          href="/teacher/terms"
          className={`inline-flex items-center gap-1.5 rounded-full border px-4 py-2 text-sm font-semibold ${seats ? '' : 'ms-auto'}`}
        >
          <Calendar className="h-4 w-4" />
          {t('الفصول وربط الطلاب', 'Terms & link students')}
        </a>
      </div>

      {seats && (
        <p className="text-[11px] leading-relaxed text-muted-foreground -mt-1">
          {t(
            'المقعد يُحسب لكل طالب عندك مرة واحدة مهما التحق بعدة كورسات. إنهاء الدروس لا يحرّر المقعد؛ يتحرّر فقط عندما لا يبقى له أي تسجيل ساري (كأن تُنهي الفصل أو تؤرشف تسجيلاته).',
            'A seat is counted once per student in your platform however many courses they join. Finishing lessons does not free the seat; it is freed only when they have no active enrolment left (e.g. you end the term or archive their enrolments).',
          )}
        </p>
      )}

      <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
        {statCards.map((s, i) => (
          <Card key={i} className="group border-0 shadow-sm card-hover overflow-hidden relative">
            <div className="absolute -top-8 -end-8 h-24 w-24 rounded-full opacity-10 transition-opacity group-hover:opacity-20" style={{ background: s.color }} />
            <CardContent className="p-5">
              <div className="flex h-11 w-11 items-center justify-center rounded-2xl mb-4" style={{ backgroundColor: `${s.color}15` }}><s.icon className="h-5 w-5" style={{ color: s.color }} /></div>
              <div className="text-3xl font-black tracking-tight">{s.value}</div>
              <div className="text-sm text-muted-foreground mt-1">{s.label}</div>
            </CardContent>
          </Card>
        ))}
      </div>

      <div className="flex flex-wrap items-center gap-3">
        <div className="relative flex-1 max-w-md min-w-[220px]">
          <Search className="h-4 w-4 absolute start-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
          <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('ابحث بالاسم أو الإيميل...', 'Search by name or email...')} className="h-11 ps-10 rounded-full border-teal-100 bg-white shadow-sm focus-visible:ring-teal-500" />
        </div>
        {courseOptions.length > 0 && (
          <Select value={courseFilter} onChange={(e) => setCourseFilter(e.target.value)} className="h-11 sm:w-56 rounded-full border-teal-100 bg-white shadow-sm">
            <option value="">{t('كل الكورسات', 'All courses')}</option>
            {courseOptions.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
          </Select>
        )}
        {students.some((s) => s.devices_count > 0) && (
          <Button
            variant="outline"
            className="h-11 gap-2 rounded-full text-red-600 border-red-100 hover:bg-red-50"
            disabled={busyId === '__all__'}
            onClick={resetAllDevices}
          >
            {busyId === '__all__' ? <Loader2 className="h-4 w-4 animate-spin" /> : <RotateCcw className="h-4 w-4" />}
            {t('إعادة تعيين أجهزة الجميع', 'Reset all devices')}
          </Button>
        )}
        {students.some((s) => s.override) && (
          <Button
            variant="outline"
            className="h-11 gap-2 rounded-full"
            disabled={busyId === '__limits__'}
            onClick={resetAllLimits}
          >
            {busyId === '__limits__' ? <Loader2 className="h-4 w-4 animate-spin" /> : <XCircle className="h-4 w-4" />}
            {t('إزالة صلاحيات الأجهزة الفردية', 'Reset individual device grants')}
          </Button>
        )}
      </div>

      {loading ? <TableSkeleton rows={6} cols={4} /> :
        students.length === 0 ? (
          <EmptyState
            icon={hasFilter ? UserX : Users}
            title={hasFilter ? t('لا نتائج مطابقة', 'No matching students') : t('لا يوجد طلاب بعد', 'No students yet')}
            description={!hasFilter ? t('شارك رابط منصتك، أو أنشئ بطاقة تسجيل برمز QR ليظهر طلابك هنا.', 'Share your platform link, or create a QR registration card to see your students here.') : undefined}
            action={!hasFilter ? (
              <a href="/teacher/cards">
                <Button className="gap-2 rounded-full text-white shadow-brand" style={{ background: 'linear-gradient(135deg, #0d9488, #14b8a6)' }}>
                  <Ticket className="h-4 w-4" /> {t('أنشئ بطاقة تسجيل', 'Create a registration card')}
                </Button>
              </a>
            ) : undefined}
          />
        ) : (
          <div className="grid gap-4">
            {students.map((s) => (
              <Card key={s.id} className="border-0 shadow-sm overflow-hidden transition-all hover:shadow-md hover:border-teal-100">
                <CardContent className="p-5">
                  <div className="flex flex-wrap items-center gap-4">
                    <div className="flex h-12 w-12 items-center justify-center rounded-full bg-gradient-to-br from-teal-600 to-emerald-500 text-white font-bold shrink-0 ring-2 ring-teal-100">{s.name?.[0]?.toUpperCase() || '?'}</div>
                    <div className="flex-1 min-w-[160px]">
                      <p className="font-bold">{s.name}</p>
                      <div className="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-gray-500 mt-0.5">
                        <span className="flex items-center gap-1"><Mail className="h-3 w-3 text-teal-500" />{s.email}</span>
                        <span className="flex items-center gap-1"><Calendar className="h-3 w-3 text-amber-500" />{s.joined_at ? new Date(s.joined_at).toLocaleDateString() : '—'}</span>
                      </div>
                      <div className="flex flex-wrap items-center gap-x-4 gap-y-0.5 mt-1.5 text-xs">
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-teal-50 px-2.5 py-1 font-semibold text-teal-700"><BookOpen className="h-3 w-3" />{s.courses_count} {t('كورس', 'courses')}</span>
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-violet-50 px-2.5 py-1 font-semibold text-violet-700"><TrendingUp className="h-3 w-3" />{s.avg_percentage}% {t('متوسط', 'avg')}</span>
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 font-semibold text-emerald-700"><Award className="h-3 w-3" />{s.passed_count}/{s.attempts_count} {t('ناجح', 'passed')}</span>
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2.5 py-1 font-semibold text-amber-700"><Coins className="h-3 w-3" />{s.points || 0} {t('نقطة', 'pts')}</span>
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-fuchsia-50 px-2.5 py-1 font-semibold text-fuchsia-700"><Trophy className="h-3 w-3" />{s.achievements_count || 0} {t('إنجاز', 'badges')}</span>
                      </div>
                    </div>
                    <div className="flex items-center gap-1.5 px-3.5 py-1.5 rounded-full bg-teal-50 border border-teal-100 text-teal-700 text-sm shrink-0">
                      <MonitorSmartphone className="h-4 w-4" /><b>{s.devices_count}</b> / {s.max_devices}
                    </div>
                    {s.override ? (
                      <Badge className="bg-violet-100 text-violet-700 border-0 shrink-0 rounded-full">{t('صلاحية خاصة', 'Special grant')}</Badge>
                    ) : s.devices_count >= s.max_devices ? (
                      <Badge className="bg-amber-100 text-amber-700 border-0 shrink-0 rounded-full">{t('الحد مكتمل', 'Limit reached')}</Badge>
                    ) : (
                      <Badge variant="outline" className="text-xs shrink-0 rounded-full border-teal-200 text-teal-600">{t('متاح', 'Available')}</Badge>
                    )}
                    <div className="flex gap-1.5 flex-wrap">
                      <Button size="sm" variant="outline" className="gap-1 rounded-full text-xs" onClick={() => openProfile(s)}><Users className="h-3.5 w-3.5" />{t('الملف', 'Profile')}</Button>
                      <Button size="sm" variant="outline" className="gap-1 rounded-full text-xs" onClick={() => openLimit(s)} disabled={busyId === s.id}><Settings2 className="h-3.5 w-3.5" />{t('الحد', 'Limit')}</Button>
                      <Button size="sm" variant="outline" className="gap-1 rounded-full text-xs text-red-600 border-red-100 hover:bg-red-50" onClick={() => resetDevices(s)} disabled={busyId === s.id}><RotateCcw className="h-3.5 w-3.5" />{t('إعادة الأجهزة', 'Reset')}</Button>
                      {s.override && <Button size="sm" variant="ghost" className="gap-1 rounded-full text-xs text-gray-500" onClick={() => clearOverride(s)} disabled={busyId === s.id}><XCircle className="h-3.5 w-3.5" />{t('إزالة', 'Remove')}</Button>}
                      <Button size="sm" variant="ghost" className="gap-1 rounded-full text-xs text-red-600 hover:bg-red-50" onClick={() => deleteStudent(s)} disabled={busyId === s.id}><Trash2 className="h-3.5 w-3.5" />{t('حذف', 'Delete')}</Button>
                    </div>
                  </div>
                </CardContent>
              </Card>
            ))}
          </div>
        )}

      {/* Server-side pagination: the page and its counts describe the whole
          roster, not only the rows already on screen. */}
      {!loading && pagination.last_page > 1 && (
        <div className="flex items-center justify-center gap-3 pt-2">
          <Button
            variant="outline"
            size="sm"
            className="rounded-full"
            disabled={pagination.current_page <= 1}
            onClick={() => setPage((p) => Math.max(1, p - 1))}
          >
            {t('السابق', 'Previous')}
          </Button>
          <span className="text-sm text-muted-foreground">
            {t(`صفحة ${pagination.current_page} من ${pagination.last_page}`, `Page ${pagination.current_page} of ${pagination.last_page}`)}
            {' · '}
            {t(`${pagination.total} طالب`, `${pagination.total} students`)}
          </span>
          <Button
            variant="outline"
            size="sm"
            className="rounded-full"
            disabled={pagination.current_page >= pagination.last_page}
            onClick={() => setPage((p) => Math.min(pagination.last_page, p + 1))}
          >
            {t('التالي', 'Next')}
          </Button>
        </div>
      )}

      {/* ─── Limit dialog ───────────────────────── */}
      <Dialog open={!!limitTarget} onOpenChange={(v) => { if (!v) setLimitTarget(null); }}>
        <DialogContent><DialogHeader><DialogTitle>{t('تحديد حد الأجهزة', 'Set device limit')}</DialogTitle></DialogHeader>
          {limitTarget && (
            <div className="space-y-4">
              <div className="flex items-center gap-3 p-3 rounded-xl bg-teal-50">
                <div className="flex h-10 w-10 items-center justify-center rounded-full bg-teal-600 text-white font-bold">{limitTarget.name?.[0]?.toUpperCase()}</div>
                <div><p className="font-medium text-sm">{limitTarget.name}</p><p className="text-xs text-gray-500">{limitTarget.email}</p></div>
              </div>
              <div className="space-y-2">
                <Label>{t('عدد الأجهزة المسموحة', 'Allowed devices')}</Label>
                <Input type="number" min={1} max={20} value={limitVal} onChange={(e) => setLimitVal(e.target.value)} className="h-11" />
                <p className="text-xs text-gray-400">{t('1 = جهاز واحد فقط، 3 = ثلاثة أجهزة', '1 = one device only, 3 = three devices')}</p>
              </div>
              <div className="flex items-center gap-2 p-3 rounded-xl bg-gray-50 text-sm text-gray-600">
                <Smartphone className="h-4 w-4 text-green-600 shrink-0" />
                {t('مسجل حالياً من', 'Currently on')} <b>{limitTarget.devices_count}</b> {t('أجهزة من أصل', 'of')} {limitTarget.max_devices}
              </div>
            </div>
          )}
          <DialogFooter><Button variant="outline" onClick={() => setLimitTarget(null)}>{t('إلغاء', 'Cancel')}</Button><Button onClick={saveLimit} className="gap-1.5 rounded-full"><Settings2 className="h-4 w-4" />{t('حفظ الصلاحية', 'Save grant')}</Button></DialogFooter>
        </DialogContent>
      </Dialog>

      {/* ─── Profile dialog ──────────────────────── */}
      <Dialog open={!!profile} onOpenChange={(v) => { if (!v) setProfile(null); }} className="max-w-2xl">
        <DialogContent>
          <DialogHeader><DialogTitle>{t('ملف الطالب', 'Student profile')}</DialogTitle></DialogHeader>
          {profileLoading ? <div className="flex justify-center py-12"><Loader2 className="h-8 w-8 animate-spin text-teal-600" /></div> : profile && (
            <div className="space-y-5">
              <div className="flex items-center gap-4">
                <div className="flex h-14 w-14 items-center justify-center rounded-full bg-gradient-to-br from-teal-500 to-emerald-400 text-white font-bold text-lg">{profile.name?.[0]?.toUpperCase()}</div>
                <div className="flex-1">
                  <p className="font-bold text-lg">{profile.name}</p>
                  <p className="text-sm text-gray-500">{profile.email}</p>
                </div>
                <div className="text-start">
                  <div className="flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-teal-50 text-teal-700 text-sm"><MonitorSmartphone className="h-4 w-4" /><b>{profile.devices?.length || 0}</b> / {profile.max_devices}</div>
                  {profile.override && <Badge className="bg-violet-100 text-violet-700 border-0 mt-1.5">{t('صلاحية خاصة', 'Special grant')}</Badge>}
                </div>
              </div>

              <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-center">
                <div className="p-3 rounded-xl bg-teal-50"><p className="text-xl font-bold text-teal-700">{profile.enrollments?.length || 0}</p><p className="text-xs text-gray-500">{t('كورسات', 'Courses')}</p></div>
                <div className="p-3 rounded-xl bg-violet-50"><p className="text-xl font-bold text-violet-600">{profile.attempts?.length || 0}</p><p className="text-xs text-gray-500">{t('محاولات', 'Attempts')}</p></div>
                <div className="p-3 rounded-xl bg-amber-50"><p className="text-xl font-bold text-amber-600">{profile.stats?.points || 0}</p><p className="text-xs text-gray-500">{t('نقاط', 'Points')}{profile.stats?.rank ? ` · #${profile.stats.rank}` : ''}</p></div>
                <div className="p-3 rounded-xl bg-emerald-50"><p className="text-xl font-bold text-emerald-600">{profile.stats?.unlocked_count || 0}</p><p className="text-xs text-gray-500">{t('إنجازات', 'Badges')}</p></div>
              </div>

              {profile.activity?.length > 0 && (
                <div>
                  <h3 className="font-semibold text-sm mb-2 flex items-center gap-1.5"><ActivityIcon className="h-4 w-4 text-teal-600" />{t('سجل النشاط', 'Activity log')}</h3>
                  <div className="max-h-48 overflow-y-auto space-y-1.5 pe-1">
                    {(profile.activity || []).map((a: any) => (
                      <div key={a.id} className="flex items-center gap-2.5 p-2.5 rounded-xl bg-gray-50">
                        <div className="flex h-7 w-7 items-center justify-center rounded-full bg-teal-100 shrink-0"><History className="h-3.5 w-3.5 text-teal-700" /></div>
                        <div className="flex-1 min-w-0">
                          <p className="text-xs text-gray-700 truncate">{a.description}</p>
                          <p className="text-[10px] text-gray-400">{new Date(a.created_at).toLocaleString()}</p>
                        </div>
                      </div>
                    ))}
                  </div>
                </div>
              )}

              {profile.stats?.achievements?.filter((x: any) => x.unlocked).length > 0 && (
                <div>
                  <h3 className="font-semibold text-sm mb-2 flex items-center gap-1.5"><Trophy className="h-4 w-4 text-amber-500" />{t('الإنجازات المحققة', 'Earned achievements')}</h3>
                  <div className="flex flex-wrap gap-1.5">
                    {profile.stats.achievements.filter((x: any) => x.unlocked).map((a: any) => (
                      <span key={a.id} className="flex items-center gap-1 px-2.5 py-1 rounded-full bg-amber-50 text-amber-700 text-[11px] font-medium"><Star className="h-3 w-3 fill-amber-500 text-amber-500" />{locale === 'ar' ? (a.title_ar || a.title) : a.title}</span>
                    ))}
                  </div>
                </div>
              )}

              <div>
                <h3 className="font-semibold text-sm mb-2 flex items-center gap-1.5"><BookOpen className="h-4 w-4 text-teal-600" />{t('الكورسات المسجل بها', 'Enrolled courses')}</h3>
                <div className="space-y-2">
                  {(profile.enrollments || []).length === 0 && <p className="text-sm text-gray-400">{t('لا يوجد', 'None')}</p>}
                  {(profile.enrollments || []).map((e: any) => (
                    <div key={e.id} className="flex items-center gap-3 p-3 rounded-xl border">
                      <div className="flex-1"><p className="text-sm font-medium">{e.course_title}</p><p className="text-[11px] text-gray-400">{new Date(e.enrolled_at).toLocaleDateString()} · {t('المصدر', 'source')}: {e.source}</p></div>
                      <div className="w-28"><div className="flex justify-between text-[10px] text-gray-400 mb-1"><span>{t('التقدم', 'progress')}</span><span>{e.progress_percent}%</span></div><div className="h-1.5 rounded-full bg-gray-100"><div className="h-1.5 rounded-full bg-teal-500" style={{ width: `${e.progress_percent}%` }} /></div></div>
                    </div>
                  ))}
                </div>
              </div>

              {videoReport && videoReport.summary?.videos_total > 0 && (
                <div>
                  <h3 className="font-semibold text-sm mb-2 flex items-center gap-1.5">
                    <Play className="h-4 w-4 text-teal-600" />{t('تقرير مشاهدة الفيديو', 'Video watch report')}
                    <span className="ms-auto text-[11px] font-normal text-gray-400">{videoReport.summary.videos_completed}/{videoReport.summary.videos_total} {t('مكتمل', 'done')}</span>
                  </h3>
                  <div className="space-y-3">
                    {(videoReport.courses || []).filter((c: any) => (c.lessons || []).length > 0).map((c: any) => (
                      <div key={c.enrollment_id} className="rounded-xl border p-3">
                        <p className="text-xs font-semibold text-gray-600 mb-2">{c.course_title}</p>
                        <div className="space-y-1.5">
                          {(c.lessons || []).map((l: any) => (
                            <div key={l.lesson_id} className="flex items-center gap-3">
                              <span className={`flex h-6 w-6 items-center justify-center rounded-full shrink-0 ${l.status === 'completed' ? 'bg-emerald-100 text-emerald-600' : l.status === 'in_progress' ? 'bg-amber-100 text-amber-600' : 'bg-gray-100 text-gray-400'}`}>
                                {l.status === 'completed' ? <CheckCircle2 className="h-3.5 w-3.5" /> : <Play className="h-3 w-3" />}
                              </span>
                              <span className="flex-1 text-xs text-gray-700 truncate">{l.lesson_title}</span>
                              <span className="text-[11px] text-gray-400 w-12 text-end">{l.coverage_percent}%</span>
                              <div className="w-20 h-1.5 rounded-full bg-gray-100"><div className="h-1.5 rounded-full bg-teal-500" style={{ width: `${l.coverage_percent}%` }} /></div>
                            </div>
                          ))}
                        </div>
                      </div>
                    ))}
                  </div>
                </div>
              )}

              <div>
                <h3 className="font-semibold text-sm mb-2 flex items-center gap-1.5"><Award className="h-4 w-4 text-violet-500" />{t('نتائج الاختبارات', 'Exam results')}</h3>
                <div className="space-y-2">
                  {(profile.attempts || []).length === 0 && <p className="text-sm text-gray-400">{t('لم يقدم أي اختبار', 'No attempts yet')}</p>}
                  {(profile.attempts || []).map((a: any) => (
                    <div key={a.id} className="flex items-center gap-3 p-3 rounded-xl border">
                      {a.passed ? <CheckCircle2 className="h-5 w-5 text-emerald-500 shrink-0" /> : <XCircle className="h-5 w-5 text-red-400 shrink-0" />}
                      <div className="flex-1"><p className="text-sm font-medium">{a.exam_title}</p><p className="text-[11px] text-gray-400">{a.score} / {a.total_points} · {new Date(a.submitted_at).toLocaleDateString()}</p></div>
                      <span className={`text-sm font-bold ${a.passed ? 'text-emerald-600' : 'text-red-500'}`}>{a.percentage}%</span>
                    </div>
                  ))}
                </div>
              </div>

              <div>
                <h3 className="font-semibold text-sm mb-2 flex items-center gap-1.5"><MonitorSmartphone className="h-4 w-4 text-amber-500" />{t('الأجهزة المسجلة', 'Registered devices')}</h3>
                <div className="space-y-2">
                  {(profile.devices || []).length === 0 && <p className="text-sm text-gray-400">{t('لا أجهزة مسجلة', 'No devices')}</p>}
                  {(profile.devices || []).map((dv: any) => (
                    <div key={dv.id} className="flex items-center gap-3 p-3 rounded-xl bg-gray-50">
                      <Smartphone className="h-4 w-4 text-gray-500 shrink-0" />
                      <div className="flex-1 min-w-0">
                        <p className="text-sm font-medium truncate">{dv.device_name || t('جهاز غير معروف', 'Unknown device')}</p>
                        <p className="text-[11px] text-gray-400 truncate" dir="ltr">{dv.device_id}</p>
                        <p className="text-[11px] text-gray-400">{dv.ip_address} · {dv.last_seen_at ? new Date(dv.last_seen_at).toLocaleString() : '—'}</p>
                      </div>
                      <Button variant="ghost" size="sm" className="h-8 w-8 shrink-0 text-red-500 hover:bg-red-50" disabled={busyId === dv.id} onClick={() => removeDevice(profile, dv)} aria-label={t('إزالة الجهاز', 'Remove device')} title={t('إزالة الجهاز', 'Remove device')}><Trash2 className="h-3.5 w-3.5" /></Button>
                    </div>
                  ))}
                </div>
                <p className="text-[11px] text-muted-foreground mt-2 leading-relaxed">
                  {t('كل متصفح أو تطبيق يُحتسب جهازاً منفصلاً: متصفح الهاتف ومتصفح الحاسب وداخل تطبيق تيليجرام/واتساب أو التصفح الخاص كلها أجهزة مختلفة. لإزالة جهاز مفرد اضغط سلة المهملات بجانبه؛ ولإعادة تعيينها كلها اضغط «إعادة تعيين الأجهزة» — وسيُطلب من الطالب تسجيل الدخول من جديد.', 'Each browser or app counts as a separate device: phone browser, desktop browser, the in-app Telegram/WhatsApp browser, and private browsing are all different devices. Remove one with its trash button, or reset them all with “Reset devices” — the student will be asked to sign in again.')}
                </p>
              </div>

              <div className="flex gap-2 pt-2 border-t flex-wrap">
                <Button variant="outline" size="sm" className="gap-1.5 rounded-full" onClick={() => { setLimitTarget({ id: profile.id, name: profile.name, email: profile.email, devices_count: profile.devices?.length || 0, max_devices: profile.max_devices }); setLimitVal(String(profile.max_devices)); setProfile(null); }}><Settings2 className="h-3.5 w-3.5" />{t('تحديد الحد', 'Set limit')}</Button>
                <Button variant="outline" size="sm" className="gap-1.5 rounded-full text-red-600 border-red-100 hover:bg-red-50" onClick={() => resetDevices(profile)} disabled={busyId === profile.id}><RotateCcw className="h-3.5 w-3.5" />{t('إعادة تعيين الأجهزة', 'Reset devices')}</Button>
                {profile.override && <Button variant="ghost" size="sm" className="gap-1.5 rounded-full" onClick={() => clearOverride(profile)} disabled={busyId === profile.id}><XCircle className="h-3.5 w-3.5" />{t('إزالة الصلاحية', 'Remove grant')}</Button>}
                <Button variant="ghost" size="sm" className="gap-1.5 rounded-full text-red-600 hover:bg-red-50" onClick={() => deleteStudent(profile)} disabled={busyId === profile.id}><Trash2 className="h-3.5 w-3.5" />{t('حذف الحساب', 'Delete account')}</Button>
                <Button variant="ghost" size="sm" className="gap-1.5 rounded-full text-gray-400" onClick={() => setProfile(null)}><Clock className="h-3.5 w-3.5" />{t('آخر دخول', 'Last login')}: {profile.last_login_at ? new Date(profile.last_login_at).toLocaleString() : '—'}</Button>
              </div>
            </div>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}

export default function StudentsPage() {
  // `useSearchParams` requires a Suspense boundary in this Next version; the
  // fallback keeps the shell from flashing while the params resolve.
  return (
    <Suspense fallback={<div className="mx-auto max-w-7xl p-6"><TableSkeleton rows={6} cols={4} /></div>}>
      <StudentsPageInner />
    </Suspense>
  );
}
