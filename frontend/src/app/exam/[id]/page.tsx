'use client';

import { useEffect, useRef, useState } from 'react';
import { useRouter } from 'next/navigation';
import { use } from 'react';
import { useAuth } from '@/store';
import { useLocale } from '@/store/locale';
import { Card, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Loader2, AlertTriangle, Clock, CheckCircle, Trophy, XCircle, ArrowLeft, RotateCcw, ShieldAlert, Pencil, Sparkles } from 'lucide-react';
import { QuestionRenderer, type AnswerValue } from '@/components/exam/question-renderer';
import { Latex } from '@/components/exam/latex';
import { confirmDialog } from '@/components/ui/confirm-dialog';
import { examIntroNotice, showsExamScoreTile } from '@/lib/exam-display';
import { toast } from 'sonner';

const API = process.env.NEXT_PUBLIC_API_URL || '/api/v1';

export default function ExamPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const { initialized, user, status } = useAuth();
  const { locale } = useLocale();
  const router = useRouter();
  const t = (ar: string, en: string) => (locale === 'ar' ? ar : en);

  const [exam, setExam] = useState<any>(null);
  const [questions, setQuestions] = useState<any[]>([]);
  const [attemptId, setAttemptId] = useState('');
  const [started, setStarted] = useState(false);
  const [current, setCurrent] = useState(0);
  const [answers, setAnswers] = useState<Record<string, AnswerValue>>({});
  const [result, setResult] = useState<any>(null);
  const [loading, setLoading] = useState(true);
  const [metaError, setMetaError] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [deadline, setDeadline] = useState<number | null>(null);
  const [timeLeft, setTimeLeft] = useState<number | null>(null);
  const [violations, setViolations] = useState(0);
  const [antiCheat, setAntiCheat] = useState(false);
  // The auto-submit threshold comes from the server (single source of truth);
  // 3 is only a placeholder until the attempt payload arrives.
  const [violationLimit, setViolationLimit] = useState(3);
  const [warnShown, setWarnShown] = useState(false);
  const [previewAnswers, setPreviewAnswers] = useState<any[]>([]);
  // Ungraded skill-practice completion (practice exams only).
  const [practiceCompleted, setPracticeCompleted] = useState(false);
  // Teacher preview: `?preview=1` replays the exact student experience against
  // the preview endpoints — no attempt is recorded, no score stored, and no
  // anti-cheat (verifying an exam must not auto-submit the teacher).
  const [previewMode] = useState(
    () => typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('preview') === '1',
  );
  const submitRef = useRef<(() => void) | null>(null);
  const submittedRef = useRef(false);
  const startedAtRef = useRef(0);
  const autosaveTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const lastSavedRef = useRef('');
  // Always points at the latest violation handler so the document listeners
  // (bound once per exam) never capture stale state.
  const violationRef = useRef<() => void>(() => {});

  /**
   * Anti-cheat: the browser is the sensor, the server is the authority.
   * Every violation is reported so the count lives server-side (monotonic —
   * a reload can't reset it) and the auto-submit decision comes from the
   * server's threshold, not a client constant.
   */
  const registerViolation = () => {
    if (submittedRef.current) return;
    setViolations((v) => v + 1);
    if (!warnShown) {
      setWarnShown(true);
      toast.warning(t(
        `انتبه: مغادرة صفحة الاختبار تُسجل كمخالفة — ${violationLimit} مخالفات = تسليم تلقائي`,
        `Warning: leaving the exam page counts as a violation — ${violationLimit} = auto-submit`,
      ));
    }
    if (previewMode || !attemptId) return;
    try {
      fetch(`${API}/exams/${id}/attempts/${attemptId}/violation`, {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-Tenant-Id': localStorage.getItem('tenant_id') || '' },
        keepalive: true,
      })
        .then((r) => (r.ok ? r.json() : null))
        .then((d) => {
          if (d?.should_submit && !submittedRef.current) {
            toast.error(t('تم اكتشاف مخالفات متكررة — تم تسليم الاختبار', 'Repeated violations detected — exam submitted'));
            submitRef.current?.();
          }
        })
        .catch(() => {});
    } catch { /* never let proctoring break the exam */ }
  };
  violationRef.current = registerViolation;

  // Ungraded skill practice: no timer, no points, no pass/fail, no anti-cheat.
  // The server decides completion; this only reflects the exam's own mode. A
  // worksheet created without a pass mark is ungraded too, so fold it in.
  const practice = exam?.assessment_mode === 'practice';
  const ungraded = exam?.is_ungraded ?? practice;

  const typeLabel = (tp: string) => {
    const map: Record<string, [string, string]> = {
      multiple_choice: ['اختيار متعدد', 'Multiple choice'],
      true_false: ['صح/خطأ', 'True/False'],
      drag_drop: ['سحب وإفلات', 'Drag & drop'],
      matching: ['مطابقة', 'Matching'],
      ordering: ['ترتيب', 'Ordering'],
      fill_blank: ['املأ الفراغ', 'Fill blank'],
      writing: ['إجابة كتابية', 'Written'],
      file_upload: ['رفع ملف', 'File upload'],
      interactive_html: ['سؤال تفاعلي', 'Interactive'],
      custom_html: ['سؤال HTML', 'HTML'],
    };
    const l = map[tp] || [tp, tp];
    return locale === 'ar' ? l[0] : l[1];
  };

  const loadMeta = () => {
    setLoading(true);
    setMetaError(false);
    // /exams/{id} is tenant-protected: without X-Tenant-Id the API answers 400
    // and the intro card would silently show zeros.
    const tenantId = localStorage.getItem('tenant_id') || '';
    fetch(`${API}/exams/${id}`, {
      headers: { Accept: 'application/json', 'X-Tenant-Id': tenantId },
      credentials: 'same-origin',
    })
      .then((r) => { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
      .then((d) => setExam(d.exam || null))
      .catch(() => setMetaError(true))
      .finally(() => setLoading(false));
  };

  useEffect(() => {
    // Wait for the session check: a missing localStorage hint is not proof of
    // being signed out, and an outage must not bounce the student to login.
    if (!initialized) return;
    if (!user) {
      if (status === 'unauthenticated') router.replace('/student/login');
      return;
    }
    loadMeta();
  }, [id, initialized, user, status, router]);

  // Timer
  useEffect(() => {
    if (!deadline) return;
    const tick = () => {
      const left = deadline - Date.now();
      setTimeLeft(Math.max(0, left));
      if (left <= 0 && !submittedRef.current) {
        clearInterval(timer);
        toast.warning(t('انتهى الوقت — تم تسليم الإجابات تلقائياً', 'Time is up — answers submitted automatically'));
        submitRef.current?.();
      }
    };
    const timer = setInterval(tick, 1000);
    tick();
    return () => clearInterval(timer);
  }, [deadline]);

  // Anti-cheat
  useEffect(() => {
    if (!started || !antiCheat || submittedRef.current) return;
    const onHide = () => {
      if (document.hidden) violationRef.current();
    };
    const onBlur = () => {
      // Focus moving into the interactive-question sandbox iframe is the
      // student answering that question, not leaving the exam. Tab switches are
      // still caught by the visibilitychange handler above.
      const active = document.activeElement as HTMLElement | null;
      if (active?.tagName === 'IFRAME' && active.dataset.fahimniInteractive === 'true') return;
      if (document.hasFocus() === false) {
        violationRef.current();
      }
    };
    const onCopy = (e: ClipboardEvent) => { e.preventDefault(); violationRef.current(); };
    const onCtx = (e: Event) => e.preventDefault();
    document.addEventListener('visibilitychange', onHide);
    window.addEventListener('blur', onBlur);
    document.addEventListener('copy', onCopy);
    document.addEventListener('contextmenu', onCtx);
    return () => {
      document.removeEventListener('visibilitychange', onHide);
      window.removeEventListener('blur', onBlur);
      document.removeEventListener('copy', onCopy);
      document.removeEventListener('contextmenu', onCtx);
    };
  }, [started, antiCheat]);

  // Autosave: persist in-progress answers (debounced) so a reload, a dropped
  // connection or an accidental close can always resume the same attempt
  // without losing answers. Grading still happens only on the real submit.
  useEffect(() => {
    if (!started || previewMode || !attemptId || submittedRef.current) return;
    const snapshot = JSON.stringify(answers);
    if (snapshot === lastSavedRef.current) return;
    if (autosaveTimerRef.current) clearTimeout(autosaveTimerRef.current);
    autosaveTimerRef.current = setTimeout(async () => {
      try {
        const tid = localStorage.getItem('tenant_id');
        const payload = Object.entries(answers).map(([examQuestionId, v]) => ({
          exam_question_id: examQuestionId,
          given_answer: v,
        }));
        const res = await fetch(`${API}/exams/${id}/attempts/${attemptId}/autosave`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Tenant-Id': tid || '', Accept: 'application/json' },
          body: JSON.stringify({ answers: payload }),
          keepalive: true,
        });
        // The server clock ran out while the tab was idle: submit right away.
        if (res.status === 409 && !submittedRef.current) {
          submitRef.current?.();
          return;
        }
        if (res.ok) lastSavedRef.current = snapshot;
      } catch { /* offline: the next change retries */ }
    }, 2500);
    return () => { if (autosaveTimerRef.current) clearTimeout(autosaveTimerRef.current); };
  }, [answers, started, previewMode, attemptId, id]);

  const startExam = async () => {
    setLoading(true);
    const tid = localStorage.getItem('tenant_id');
    try {
      const res = await fetch(`${API}/exams/${id}/${previewMode ? 'preview' : 'attempt'}`, {
        method: 'POST',
        headers: { 'X-Tenant-Id': tid || '', Accept: 'application/json' },
      });
      const d = await res.json();
      if (!res.ok) { toast.error(d.message || t('فشل', 'Failed')); return; }
      if (!previewMode) setAttemptId(d.attempt.id);
      setQuestions(d.questions || []);
      setAntiCheat(previewMode ? false : !!d.exam?.anti_cheat_enabled);
      setViolationLimit(Number(d.exam?.anti_cheat_violation_limit) || 3);
      setViolations(0);
      setWarnShown(false);
      submittedRef.current = false;
      // A resumed attempt restores the answers already saved (reconnect/reload)
      // so the student continues where they left off.
      setAnswers(d.resumed && d.saved_answers ? d.saved_answers : {});
      // The real clock runs from the attempt's own start, not from this render.
      const durationMs = (d.exam?.duration_minutes || 0) * 60000;
      startedAtRef.current = d.deadline && durationMs ? new Date(d.deadline).getTime() - durationMs : Date.now();
      setPreviewAnswers([]);
      setCurrent(0);
      setResult(null);
      setPracticeCompleted(false);
      if (d.deadline) setDeadline(new Date(d.deadline).getTime());
      else setDeadline(null);
      if (d.resumed && !previewMode) {
        toast.info(t('تم استئناف محاولتك السابقة — لا تُحتسب محاولة جديدة.', 'Your previous attempt was resumed — no new attempt was used.'));
      }
      setStarted(true);
      window.scrollTo(0, 0);
    } catch { toast.error(t('فشل', 'Failed')); }
    setLoading(false);
  };

  const submit = async () => {
    if (submittedRef.current) return;
    submittedRef.current = true;
    setSubmitting(true);
    const tid = localStorage.getItem('tenant_id');
    try {
      const payload = questions.map(q => {
        const a = answers[q.exam_question_id];
        const given = a === undefined ? '' : typeof a === 'string' ? a : JSON.stringify(a);
        return { exam_question_id: q.exam_question_id, question_id: q.question_id, given_answer: given, time_spent_seconds: 0 };
      }).filter(a => a.given_answer !== '');

      if (previewMode) {
        const res = await fetch(`${API}/exams/${id}/preview/grade`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Tenant-Id': tid || '', Accept: 'application/json' },
          body: JSON.stringify({ answers: payload }),
        });
        const d = await res.json();
        if (!res.ok) { submittedRef.current = false; toast.error(d.message || t('فشل', 'Failed')); return; }
        setResult(d.result);
        setPreviewAnswers(d.answers || []);
        setStarted(false);
        setDeadline(null);
        setSubmitting(false);
        return;
      }

      const res = await fetch(`${API}/exams/${id}/attempts/${attemptId}/submit`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Tenant-Id': tid || '', Accept: 'application/json' },
        body: JSON.stringify({
          answers: payload,
          anti_cheat_violations: violations,
          // Actual time spent since the attempt started — not the remaining time.
          time_spent_seconds: startedAtRef.current ? Math.round((Date.now() - startedAtRef.current) / 1000) : 0,
        }),
      });
      const d = await res.json();
      if (!res.ok) { submittedRef.current = false; toast.error(d.message || t('فشل', 'Failed')); return; }
      setResult(d.result);
      setStarted(false);
      setDeadline(null);
    } catch { submittedRef.current = false; toast.error(t('فشل', 'Failed')); }
    setSubmitting(false);
  };

  // Complete an ungraded skill-practice attempt. Idempotent on the server: a
  // duplicate done:true, a retry or a reload all land on the same "completed"
  // state and never record a second result or a fake grade.
  const completePractice = async () => {
    if (submittedRef.current || previewMode) return;
    submittedRef.current = true;
    setSubmitting(true);
    const tid = localStorage.getItem('tenant_id');
    try {
      const res = await fetch(`${API}/exams/${id}/attempts/${attemptId}/complete`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Tenant-Id': tid || '', Accept: 'application/json' },
      });
      const d = await res.json();
      if (!res.ok) { submittedRef.current = false; toast.error(d.message || t('فشل', 'Failed')); return; }
      setPracticeCompleted(true);
      setStarted(false);
      setDeadline(null);
    } catch { submittedRef.current = false; toast.error(t('فشل', 'Failed')); }
    setSubmitting(false);
  };
  submitRef.current = submit;

  if (loading) return <div className="flex items-center justify-center h-screen"><Loader2 className="h-8 w-8 animate-spin text-teal-600" /></div>;

  if (metaError) {
    return (
      <div className="max-w-md mx-auto py-16 px-4">
        <Card className="border-0 shadow-sm p-8 text-center space-y-4">
          <AlertTriangle className="mx-auto h-10 w-10 text-amber-500" />
          <h1 className="text-xl font-bold">{t('تعذر تحميل الاختبار', 'Could not load the exam')}</h1>
          <p className="text-sm text-gray-500">{t('تحقق من اتصالك ثم حاول مرة أخرى', 'Check your connection and try again')}</p>
          <Button onClick={loadMeta} variant="outline" className="gap-2"><RotateCcw className="h-4 w-4" />{t('إعادة المحاولة', 'Retry')}</Button>
        </Card>
      </div>
    );
  }

  if (!started) {
    return (
      <div className="max-w-2xl mx-auto space-y-8 py-8 px-4">
        {previewMode && (
          <div className="flex flex-wrap items-start gap-2 rounded-xl border border-violet-200 bg-violet-50 p-3 text-sm text-violet-800" role="status">
            <ShieldAlert className="h-4 w-4 shrink-0 mt-0.5" />
            <span className="flex-1 min-w-[200px]">{t('وضع المعاينة (كما يراها الطالب): لا تُسجَّل محاولة، ولا تُحفظ درجات، ولا تُحتسب ضدّ الطلاب. تظهر حتى لو كان الاختبار غير منشور.', 'Preview mode (exactly as a student sees it): no attempt is recorded, no score is saved, and nothing counts against students. Works even for an unpublished exam.')}</span>
            {exam?.course_id && (
              <a href={`/teacher/courses/${exam.course_id}`} className="inline-flex items-center gap-1.5 rounded-full bg-violet-600 px-3 py-1 text-xs font-semibold text-white hover:bg-violet-700 shrink-0">
                <Pencil className="h-3.5 w-3.5" />{t('العودة للتحرير', 'Back to editing')}
              </a>
            )}
          </div>
        )}
        <Card className="border-0 shadow-sm p-8 text-center space-y-6">
          <div className="flex h-20 w-20 items-center justify-center rounded-full bg-primary/10 mx-auto"><AlertTriangle className="h-10 w-10 text-primary" /></div>
          <h1 className="text-3xl font-bold">{exam?.title || t('اختبار', 'Exam')}</h1>
          <div className={`grid ${examIntroNotice(exam) === null ? 'grid-cols-2' : 'grid-cols-3'} gap-3 text-sm`}>
            {practice ? (
              <>
                <div className="p-3 rounded-xl bg-teal-50"><p className="text-xs text-teal-700/70">{t('النمط', 'Mode')}</p><p className="font-bold text-base">{t('تمرين مهارة', 'Skill practice')}</p></div>
                <div className="p-3 rounded-xl bg-gray-50"><p className="text-xs text-gray-400">{t('الأسئلة', 'Questions')}</p><p className="font-bold text-lg">{exam?.questions_count ?? questions.length}</p></div>
                <div className="p-3 rounded-xl bg-gray-50"><p className="text-xs text-gray-400">{t('الوقت', 'Time')}</p><p className="font-bold text-base">{t('بدون حد', 'No limit')}</p></div>
              </>
            ) : (
              <>
                <div className="p-3 rounded-xl bg-gray-50"><p className="text-xs text-gray-400">{t('المدة', 'Duration')}</p><p className="font-bold text-lg">{exam?.duration_minutes || 0} {t('د', 'm')}</p></div>
                <div className="p-3 rounded-xl bg-gray-50"><p className="text-xs text-gray-400">{t('الأسئلة', 'Questions')}</p><p className="font-bold text-lg">{exam?.questions_count ?? questions.length}</p></div>
                {/* An ungraded worksheet has no mark to announce — show no score tile. */}
                {showsExamScoreTile(exam) && (
                  <div className="p-3 rounded-xl bg-gray-50">
                    <p className="text-xs text-gray-400">{t('النجاح', 'Pass')}</p>
                    <p className="font-bold text-lg">{`${exam?.pass_mark_percent || 0}%`}</p>
                  </div>
                )}
              </>
            )}
          </div>
          {practiceCompleted ? (
            <div className="space-y-3">
              <div className="flex h-24 w-24 items-center justify-center rounded-full bg-teal-100 mx-auto"><CheckCircle className="h-12 w-12 text-teal-600" /></div>
              <h2 className="text-3xl font-bold">{t('أكملت التمرين!', 'Practice completed!')}</h2>
              <p className="text-sm text-gray-500">{t('هذا تمرين مهارة غير مُقيَّم — لا تُحتسب درجات، ولا يؤثر على معدلك أو ترتيبك.', 'This is an ungraded skill practice — no score, and it does not affect your average or ranking.')}</p>
              <div className="flex justify-center gap-3 pt-2">
                <Button onClick={startExam} className="gap-2 rounded-full"><RotateCcw className="h-4 w-4" />{t('تمرين مرة أخرى', 'Practice again')}</Button>
                <a href="/my-learning"><Button variant="outline">{t('العودة', 'Back')}</Button></a>
              </div>
            </div>
          ) : result && result.needs_review ? (
            <div className="space-y-3">
              <div className="flex h-24 w-24 items-center justify-center rounded-full bg-teal-100 mx-auto"><CheckCircle className="h-12 w-12 text-teal-600" /></div>
              <h2 className="text-3xl font-bold">{t('تم التسليم', 'Submitted')}</h2>
              {previewMode && previewAnswers.length > 0 && (
                <div className="space-y-1.5 rounded-xl border border-violet-100 bg-violet-50/40 p-3 text-start">
                  <p className="text-xs font-bold text-violet-800">{t('نتيجة التصحيح التجريبي لكل سؤال', 'Dry-run grading per question')}</p>
                  {previewAnswers.map((a, i) => (
                    <div key={a.exam_question_id} className="flex items-center justify-between text-xs">
                      <span className="text-gray-600">{t('سؤال', 'Q')} {i + 1} · {a.points_earned}/{a.points_max} {t('نقطة', 'pts')}</span>
                      {a.is_correct === true ? (
                        <Badge className="border-0 bg-emerald-100 text-emerald-700">{t('صحيح', 'Correct')}</Badge>
                      ) : a.is_correct === false ? (
                        <Badge className="border-0 bg-red-100 text-red-700">{t('خطأ', 'Wrong')}</Badge>
                      ) : (
                        <Badge className="border-0 bg-amber-100 text-amber-700">{t('يحتاج مراجعة', 'Needs review')}</Badge>
                      )}
                    </div>
                  ))}
                </div>
              )}
              <div className="flex justify-center gap-3 pt-2">
                {previewMode ? (
                  <>
                    <Button onClick={startExam} className="gap-2 rounded-full"><RotateCcw className="h-4 w-4" />{t('إعادة المعاينة', 'Preview again')}</Button>
                    <Button variant="outline" onClick={() => window.close()}>{t('إغلاق المعاينة', 'Close preview')}</Button>
                  </>
                ) : (
                  <a href="/my-learning"><Button variant="outline">{t('العودة', 'Back')}</Button></a>
                )}
              </div>
            </div>
          ) : result && ungraded ? (
            <div className="space-y-3">
              <div className="flex h-24 w-24 items-center justify-center rounded-full bg-teal-100 mx-auto"><CheckCircle className="h-12 w-12 text-teal-600" /></div>
              <h2 className="text-3xl font-bold">{t('تم التسليم', 'Submitted')}</h2>
              <p className="text-sm text-gray-500">{t('تم استلام تسليمك — هذا التمرين غير مُقيَّم ولا تُحتسب له درجة.', 'Your submission was received — this exercise is ungraded and no score is recorded.')}</p>
              <div className="flex justify-center gap-3 pt-2">
                {previewMode ? (
                  <>
                    <Button onClick={startExam} className="gap-2 rounded-full"><RotateCcw className="h-4 w-4" />{t('إعادة المعاينة', 'Preview again')}</Button>
                    <Button variant="outline" onClick={() => window.close()}>{t('إغلاق المعاينة', 'Close preview')}</Button>
                  </>
                ) : (
                  <a href="/my-learning"><Button variant="outline">{t('العودة', 'Back')}</Button></a>
                )}
              </div>
            </div>
          ) : result ? (
            <div className="space-y-3">
              <div className={`flex h-24 w-24 items-center justify-center rounded-full mx-auto ${result.passed ? 'bg-emerald-100' : 'bg-red-100'}`}>{result.passed ? <Trophy className="h-12 w-12 text-emerald-500" /> : <XCircle className="h-12 w-12 text-red-500" />}</div>
              <h2 className="text-3xl font-bold">{result.passed ? t('مبروك!', 'Passed!') : t('حاول مرة أخرى', 'Try again')}</h2>
              <div className="text-6xl font-bold">{result.percentage}%</div>
              <div className="text-sm text-gray-500">{result.score} / {result.total} · {t('النجاح', 'Pass')}: {result.pass_mark}%</div>
              {previewMode && previewAnswers.length > 0 && (
                <div className="space-y-1.5 rounded-xl border border-violet-100 bg-violet-50/40 p-3 text-start">
                  <p className="text-xs font-bold text-violet-800">{t('نتيجة التصحيح التجريبي لكل سؤال', 'Dry-run grading per question')}</p>
                  {previewAnswers.map((a, i) => (
                    <div key={a.exam_question_id} className="flex items-center justify-between text-xs">
                      <span className="text-gray-600">{t('سؤال', 'Q')} {i + 1} · {a.points_earned}/{a.points_max} {t('نقطة', 'pts')}</span>
                      {a.is_correct === true ? (
                        <Badge className="border-0 bg-emerald-100 text-emerald-700">{t('صحيح', 'Correct')}</Badge>
                      ) : a.is_correct === false ? (
                        <Badge className="border-0 bg-red-100 text-red-700">{t('خطأ', 'Wrong')}</Badge>
                      ) : (
                        <Badge className="border-0 bg-amber-100 text-amber-700">{t('يحتاج مراجعة', 'Needs review')}</Badge>
                      )}
                    </div>
                  ))}
                </div>
              )}
              {result.attempts_left !== undefined && result.attempts_left !== -1 && (
                <div className="text-sm text-gray-400">{t('المحاولات المتبقية', 'Attempts left')}: <b>{result.attempts_left}</b></div>
              )}
              <div className="flex justify-center gap-3 pt-2">
                {previewMode ? (
                  <>
                    <Button onClick={startExam} className="gap-2 rounded-full"><RotateCcw className="h-4 w-4" />{t('إعادة المعاينة', 'Preview again')}</Button>
                    <Button variant="outline" onClick={() => window.close()}>{t('إغلاق المعاينة', 'Close preview')}</Button>
                  </>
                ) : (
                  <>
                    {(result.attempts_left === undefined || result.attempts_left > 0) && (
                      <Button onClick={startExam} className="gap-2 rounded-full"><RotateCcw className="h-4 w-4" />{t('إعادة الاختبار', 'Retake exam')}</Button>
                    )}
                    <a href="/my-learning"><Button variant="outline">{t('العودة', 'Back')}</Button></a>
                  </>
                )}
              </div>
            </div>
          ) : (
            <>
              {/* An ungraded worksheet shows no "no mark" notice — it should
                  read like a normal worksheet the moment it opens, while a
                  skill practice keeps its own explanatory line. */}
              {examIntroNotice(exam) === 'practice' && (
                <p className="text-gray-500">{t('تمرين مهارة بلا وقت ولا درجات — أكمله متى شئت. لا يُحتسب في معدلك ولا في ترتيب الطلاب.', 'A skill practice with no timer and no score — finish whenever you like. It never affects your average or the leaderboard.')}</p>
              )}
              {examIntroNotice(exam) === 'graded' && (
                <p className="text-gray-500">{t(`لديك ${exam?.duration_minutes || 30} دقيقة. نسبة النجاح ${exam?.pass_mark_percent ?? 0}%.`, `You have ${exam?.duration_minutes || 30} minutes. Pass mark ${exam?.pass_mark_percent ?? 0}%.`)}</p>
              )}
              {!previewMode && !practice && exam?.anti_cheat_enabled !== false && (
                <div className="flex items-start gap-2 p-3 rounded-xl bg-amber-50 text-amber-700 text-xs text-start">
                  <ShieldAlert className="h-4 w-4 shrink-0 mt-0.5" />
                  <span>{t(`وضع منع الغش مفعل: مغادرة الصفحة تُسجل مخالفة، و${violationLimit} مخالفات = تسليم تلقائي. النسخ والنقر الأيمن معطلان.`, `Anti-cheat is ON: leaving the page counts as a violation, ${violationLimit} = auto-submit. Copy & right-click are disabled.`)}</span>
                </div>
              )}
              {!previewMode && !practice && exam?.max_attempts > 0 && (
                <p className="text-xs text-gray-400">{t(`عدد المحاولات المسموح بها لهذا الاختبار: ${exam.max_attempts}. تظهر لك المتبقي عند البدء.`, `This exam allows ${exam.max_attempts} attempts. Your remaining count is shown when you start.`)}</p>
              )}
              <Button size="lg" onClick={startExam}>{previewMode ? t('ابدأ المعاينة', 'Start preview') : ungraded ? t('ابدأ التمرين', 'Start exercise') : t('ابدأ الاختبار', 'Start Exam')}</Button>
            </>
          )}
        </Card>
      </div>
    );
  }

  const q = questions[current];
  if (!q) return null;

  const answeredCount = questions.filter((x) => {
    const a = answers[x.exam_question_id];
    if (a === undefined) return false;
    if (typeof a === 'string') return a !== '';
    if (Array.isArray(a)) return a.length > 0;
    return true;
  }).length;

  const fmt = (ms: number) => {
    const s = Math.max(0, Math.floor(ms / 1000));
    const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
    return `${h > 0 ? h + ':' : ''}${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}`;
  };

  // Submitting ends the attempt for good; if questions are still blank, make
  // that explicit instead of silently dropping them.
  const confirmSubmit = async () => {
    if (previewMode) { submit(); return; }
    // A skill practice has nothing to grade and no pass mark: completing it is
    // the whole point, so skip the "unanswered questions" warning.
    if (practice) { completePractice(); return; }
    const unanswered = questions.length - answeredCount;
    if (unanswered > 0 && !(await confirmDialog({
      description: t(
        `لديك ${unanswered} سؤالاً بلا إجابة. هل تريد تسليم الاختبار الآن؟`,
        `You have ${unanswered} unanswered question(s). Submit the exam now?`,
      ),
    }))) return;
    submit();
  };

  return (
    <div className="max-w-3xl mx-auto space-y-6 py-8 px-4 select-none" style={{ userSelect: 'none' }}>
      <h1 className="sr-only">{exam?.title || t('اختبار', 'Exam')}</h1>
      {previewMode && (
        <div className="flex items-center gap-2 rounded-xl border border-violet-200 bg-violet-50 p-2.5 text-xs font-semibold text-violet-800" role="status">
          <ShieldAlert className="h-3.5 w-3.5" />
          {t('وضع المعاينة — لا تُحفظ الإجابات ولا تُحتسب النتيجة.', 'Preview mode — answers and score are not saved.')}
        </div>
      )}
      {practice && !previewMode && (
        <div className="flex items-center gap-2 rounded-xl border border-teal-200 bg-teal-50 p-2.5 text-xs font-semibold text-teal-800" role="status">
          <Sparkles className="h-3.5 w-3.5" />
          {t('تمرين مهارة — بلا وقت ولا درجات، ولا يُحتسب في معدلك أو ترتيبك.', 'Skill practice — no timer, no score, and it does not affect your average or ranking.')}
        </div>
      )}
      <div className="flex items-center justify-between gap-3 flex-wrap">
        <a href="/my-learning" className="flex items-center gap-1 text-sm text-gray-500"><ArrowLeft className="h-4 w-4" /> {t('خروج', 'Exit')}</a>
        <div className="flex items-center gap-2">
          {antiCheat && (
            <span className={`flex items-center gap-1 text-[11px] ${violations >= violationLimit ? 'text-red-600 font-bold' : violations > 0 ? 'text-amber-600' : 'text-gray-400'}`}>
              <ShieldAlert className="h-3.5 w-3.5" />{t('مخالفات', 'Violations')}: {violations}/{violationLimit}
            </span>
          )}
          {timeLeft !== null && (
            <span className={`flex items-center gap-1.5 px-3 py-1.5 rounded-full font-mono text-sm font-bold ${timeLeft < 60000 ? 'bg-red-50 text-red-600 animate-pulse' : 'bg-teal-50 text-teal-700'}`}>
              <Clock className="h-4 w-4" />{fmt(timeLeft)}
            </span>
          )}
        </div>
        <span className="text-sm text-gray-500">{t('سؤال', 'Q')} {current + 1}/{questions.length}</span>
      </div>

      {/* Progress */}
      <div className="flex gap-1">
        {questions.map((xq, i) => {
          const a = answers[xq.exam_question_id];
          const done = a !== undefined && (typeof a === 'string' ? a !== '' : Array.isArray(a) ? a.length > 0 : true);
          return (
            <button key={xq.exam_question_id} onClick={() => setCurrent(i)} className={`h-2 flex-1 rounded-full transition-all ${i === current ? 'bg-teal-600' : done ? 'bg-green-400' : 'bg-gray-200'}`} title={`${i + 1}`} aria-label={t(`سؤال رقم ${i + 1}${i === current ? ' — الحالي' : done ? ' — مُجاب' : ' — غير مُجاب'}`, `Question ${i + 1}${i === current ? ' — current' : done ? ' — answered' : ' — unanswered'}`)} />
          );
        })}
      </div>

      <Card className="border-0 shadow-sm p-8">
        <div className="flex items-center gap-1.5 mb-2">
          <Badge variant="outline" className="text-[10px]">{typeLabel(q.question_type)}</Badge>
          {/* Practice hides points — there is no score to earn. */}
          {!practice && <Badge variant="outline" className="text-[10px]">{q.points} {t('نقطة', 'pts')}</Badge>}
        </div>
        <h2 className="text-xl font-semibold mb-3"><Latex text={q.question_text} /></h2>
        {q.metadata?.image_url && <img src={q.metadata.image_url} className="rounded-xl border max-h-64 mb-4 object-contain" alt={t('صورة السؤال', 'Question image')} />}
        {/* key forces a fresh renderer per question: an interactive iframe must
            not be reused across questions (no duplicate init, no stale HTML). */}
        <QuestionRenderer key={q.exam_question_id} q={q} value={answers[q.exam_question_id] ?? (q.question_type === 'drag_drop' || q.question_type === 'matching' ? [] : q.question_type === 'ordering' ? (q.metadata?.items || []).map((i: any) => typeof i === 'string' ? i : i.text) : q.question_type === 'fill_blank' ? [] : '')} onChange={(v) => setAnswers({ ...answers, [q.exam_question_id]: v })} onDone={practice && !previewMode ? completePractice : undefined} />
      </Card>

      <div className="flex justify-between items-center gap-3 flex-wrap">
        <div className="text-xs text-gray-400">{answeredCount}/{questions.length} {t('مُجاب', 'answered')}</div>
        <div className="flex gap-2 flex-wrap">
          <Button variant="outline" disabled={current === 0} onClick={() => setCurrent(current - 1)}>{t('السابق', 'Prev')}</Button>
          {current < questions.length - 1 && (
            <Button onClick={() => setCurrent(current + 1)}>{t('التالي', 'Next')}</Button>
          )}
          {/* Always offer an explicit, clearly-labelled submit — not only on the
              last question — so a student can finish early on purpose. */}
          <Button
            onClick={confirmSubmit}
            disabled={submitting}
            className="gap-2 bg-emerald-600 text-white hover:bg-emerald-700"
            aria-label={previewMode ? t('تصحيح المعاينة', 'Grade preview') : practice ? t('إكمال التمرين', 'Complete practice') : t('تسليم الاختبار', 'Submit exam')}
          >
            {submitting ? <Loader2 className="h-4 w-4 animate-spin" /> : <CheckCircle className="h-4 w-4" />}
            {previewMode ? t('إنهاء المعاينة والتصحيح', 'Finish & grade preview') : practice ? t('إكمال التمرين', 'Complete practice') : t('تسليم الاختبار', 'Submit exam')}
          </Button>
        </div>
      </div>
    </div>
  );
}
