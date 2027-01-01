'use client';

import { useEffect, useState } from 'react';
import { useLocale } from '@/store/locale';
import { Card, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select } from '@/components/ui/select';
import { TableSkeleton } from '@/components/ui/skeleton';
import { EmptyState } from '@/components/ui/empty-state';
import { ClipboardCheck, Search, CheckCircle2, Clock, Users, Percent, X, Loader2, ExternalLink } from 'lucide-react';

const API = process.env.NEXT_PUBLIC_API_URL || '/api/v1';

const fmt = (iso: string | null, locale: string) => (iso ? new Date(iso).toLocaleString(locale === 'ar' ? 'ar-EG' : 'en-US') : '—');

/**
 * «متابعة التسليمات» — who has delivered an exercise and who has not.
 *
 * Every number comes from the database: effective enrolments (the eligible
 * cohort) and real submitted attempts. Each eligible student is counted once
 * per exercise however many enrolment records or retakes they hold. The list,
 * the name search and the totals are all resolved server-side.
 */
export default function TeacherSubmissionsReportPage() {
  const { locale } = useLocale();
  const t = (ar: string, en: string) => (locale === 'ar' ? ar : en);

  const [courses, setCourses] = useState<any[]>([]);
  const [exams, setExams] = useState<any[]>([]);
  const [groups, setGroups] = useState<any[]>([]);
  const [data, setData] = useState<any>(null);
  const [loading, setLoading] = useState(false);
  const [viewing, setViewing] = useState<any>(null);
  const [viewLoading, setViewLoading] = useState(false);

  const [courseId, setCourseId] = useState('');
  const [examId, setExamId] = useState('');
  const [groupId, setGroupId] = useState('');
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [status, setStatus] = useState('all');
  const [page, setPage] = useState(1);

  const headers = () => ({
    'Content-Type': 'application/json',
    'X-Tenant-Id': localStorage.getItem('tenant_id') || '',
    Accept: 'application/json',
  });

  const courseTitle = (id: string) => courses.find((c) => c.id === id)?.title || '';

  useEffect(() => {
    fetch(`${API}/courses`, { headers: headers() })
      .then((r) => r.json())
      .then((d) => {
        const list = Array.isArray(d?.courses) ? d.courses : Array.isArray(d) ? d : [];
        setCourses(list.map((c: any) => ({ id: c.id, title: c.title })).filter((c: any) => c.id && c.title));
      })
      .catch(() => {});
    fetch(`${API}/exams`, { headers: headers() })
      .then((r) => r.json())
      .then((d) => setExams(Array.isArray(d?.exams) ? d.exams : Array.isArray(d) ? d : []))
      .catch(() => {});
  }, []);

  // Groups are scoped to the selected course — a group of another course would
  // never be a valid narrowing here.
  useEffect(() => {
    setGroupId('');
    if (!courseId) { setGroups([]); return; }
    fetch(`${API}/courses/${courseId}/groups`, { headers: headers() })
      .then((r) => r.json())
      .then((d) => setGroups(Array.isArray(d?.groups) ? d.groups : Array.isArray(d) ? d : []))
      .catch(() => setGroups([]));
  }, [courseId]);

  // Selecting a course narrows the exercise list; changing it invalidates a
  // chosen exercise from another course.
  useEffect(() => {
    if (examId && courseId && exams.find((e) => e.id === examId)?.course_id !== courseId) setExamId('');
  }, [courseId, exams, examId]);

  useEffect(() => {
    const id = setTimeout(() => { setDebouncedSearch(search); setPage(1); }, 400);
    return () => clearTimeout(id);
  }, [search]);

  const load = () => {
    if (!examId) { setData(null); return; }
    const params = new URLSearchParams({ exam_id: examId, page: String(page), per_page: '25' });
    if (groupId) params.set('group_id', groupId);
    if (debouncedSearch) params.set('q', debouncedSearch);
    if (status !== 'all') params.set('status', status);
    setLoading(true);
    fetch(`${API}/teacher/submissions-report?${params.toString()}`, { headers: headers() })
      .then((r) => (r.ok ? r.json() : null))
      .then((d) => { if (d) setData(d); })
      .catch(() => {})
      .finally(() => setLoading(false));
  };

  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => { load(); }, [examId, groupId, debouncedSearch, status, page]);
  useEffect(() => { setPage(1); }, [examId, groupId, status]);

  const openAnswers = async (row: any) => {
    if (!row.attempt_id) return;
    setViewing({ row, attempt: null });
    setViewLoading(true);
    try {
      const res = await fetch(`${API}/exam-attempts/${row.attempt_id}`, { headers: headers() });
      if (res.ok) {
        const d = await res.json();
        setViewing({ row, attempt: d.attempt, context: d.context });
      }
    } catch { /* keep the row */ }
    setViewLoading(false);
  };

  const summary = data?.summary;
  const examOptions = exams.filter((e) => !courseId || e.course_id === courseId);

  return (
    <div className="space-y-6 max-w-7xl mx-auto">
      <div className="flex items-center gap-3">
        <span className="flex h-12 w-12 items-center justify-center rounded-2xl bg-teal-500/10">
          <ClipboardCheck className="h-6 w-6 text-teal-600" />
        </span>
        <div>
          <h1 className="text-2xl sm:text-3xl font-bold">{t('متابعة التسليمات', 'Submissions Report')}</h1>
          <p className="text-muted-foreground mt-1">{t('اختر الكورس والتمرين لترى من سلّم ومن لم يسلّم، مع نسبة الإنجاز.', 'Pick a course and an exercise to see who has delivered and who has not, with the completion rate.')}</p>
        </div>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap items-center gap-3">
        <Select value={courseId} onChange={(e) => setCourseId(e.target.value)} className="h-11 sm:w-56 rounded-full border-teal-100 bg-white shadow-sm">
          <option value="">{t('كل الكورسات', 'All courses')}</option>
          {courses.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
        </Select>
        <Select value={examId} onChange={(e) => setExamId(e.target.value)} className="h-11 sm:w-64 rounded-full border-teal-100 bg-white shadow-sm">
          <option value="">{t('اختر تمريناً', 'Select an exercise')}</option>
          {examOptions.map((e) => (
            <option key={e.id} value={e.id}>
              {courseId ? e.title : `${courseTitle(e.course_id)} — ${e.title}`}
            </option>
          ))}
        </Select>
        {groups.length > 0 && (
          <Select value={groupId} onChange={(e) => setGroupId(e.target.value)} className="h-11 sm:w-48 rounded-full border-teal-100 bg-white shadow-sm">
            <option value="">{t('كل المجموعات', 'All groups')}</option>
            {groups.map((g: any) => <option key={g.id} value={g.id}>{g.name}</option>)}
          </Select>
        )}
        <div className="relative flex-1 max-w-xs min-w-[200px]">
          <Search className="h-4 w-4 absolute start-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
          <Input value={search} onChange={(e) => setSearch(e.target.value)} placeholder={t('ابحث باسم الطالب...', 'Search by student name...')} className="h-11 ps-10 rounded-full border-teal-100 bg-white shadow-sm focus-visible:ring-teal-500" />
        </div>
        <Select value={status} onChange={(e) => setStatus(e.target.value)} className="h-11 sm:w-44 rounded-full border-teal-100 bg-white shadow-sm">
          <option value="all">{t('الكل', 'All')}</option>
          <option value="submitted">{t('سلّم', 'Delivered')}</option>
          <option value="not_submitted">{t('لم يسلّم', 'Not delivered')}</option>
        </Select>
      </div>

      {!examId ? (
        <EmptyState icon={ClipboardCheck} title={t('اختر تمريناً لعرض التقرير', 'Select an exercise to see the report')} description={t('سيظهر هنا جدول التسليمات مع الإجماليات.', 'The submissions table and totals will appear here.')} />
      ) : loading && !data ? (
        <TableSkeleton rows={6} cols={4} />
      ) : data ? (
        <>
          {/* Totals */}
          <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
            {[
              { label: t('مستحقون', 'Eligible'), value: summary?.eligible ?? 0, icon: Users, color: '#0d9488' },
              { label: t('سلّموا', 'Delivered'), value: summary?.submitted ?? 0, icon: CheckCircle2, color: '#059669' },
              { label: t('لم يسلّموا', 'Not delivered'), value: summary?.not_submitted ?? 0, icon: Clock, color: '#d97706' },
              { label: t('نسبة الإنجاز', 'Completion'), value: `${summary?.completion_percent ?? 0}%`, icon: Percent, color: '#7c3aed' },
            ].map((c, i) => (
              <Card key={i} className="border-0 shadow-sm">
                <CardContent className="p-5">
                  <div className="flex h-11 w-11 items-center justify-center rounded-2xl mb-4" style={{ backgroundColor: `${c.color}15` }}><c.icon className="h-5 w-5" style={{ color: c.color }} /></div>
                  <div className="text-3xl font-black tracking-tight">{c.value}</div>
                  <div className="text-sm text-muted-foreground mt-1">{c.label}</div>
                </CardContent>
              </Card>
            ))}
          </div>

          <p className="text-sm text-muted-foreground -mt-2">
            {data.exercise?.title}{data.exercise?.course_title ? ` · ${data.exercise.course_title}` : ''}{data.exercise?.section_title ? ` · ${data.exercise.section_title}` : ''}
          </p>

          {/* Table */}
          <Card className="border-0 shadow-sm overflow-hidden">
            <CardContent className="p-0">
              {data.students?.length === 0 ? (
                <p className="py-12 text-center text-sm text-muted-foreground">{t('لا يوجد طلاب مطابقون.', 'No matching students.')}</p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b bg-slate-50/70 text-start text-xs text-gray-500">
                        <th className="px-4 py-3 text-start font-semibold">{t('الطالب', 'Student')}</th>
                        <th className="px-4 py-3 text-start font-semibold">{t('التمرين', 'Exercise')}</th>
                        <th className="px-4 py-3 text-start font-semibold">{t('الحالة', 'Status')}</th>
                        <th className="px-4 py-3 text-start font-semibold">{t('وقت التسليم', 'Submitted at')}</th>
                        <th className="px-4 py-3 text-start font-semibold">{t('الإجراء', 'Action')}</th>
                      </tr>
                    </thead>
                    <tbody>
                      {data.students.map((row: any) => (
                        <tr key={row.student_id} className="border-b last:border-0 hover:bg-slate-50/60">
                          <td className="px-4 py-3">
                            <div className="flex items-center gap-2">
                              <span className="flex h-8 w-8 items-center justify-center rounded-full bg-gradient-to-br from-teal-400 to-emerald-500 text-white text-xs font-bold shrink-0">{row.student_name?.[0] || '؟'}</span>
                              <span className="font-medium truncate">{row.student_name || '—'}</span>
                            </div>
                          </td>
                          <td className="px-4 py-3 text-muted-foreground truncate max-w-[220px]">{data.exercise?.title}</td>
                          <td className="px-4 py-3">
                            {row.submitted ? (
                              <Badge className="border-0 bg-teal-50 text-teal-700 rounded-full">{t('تم التسليم', 'Delivered')}</Badge>
                            ) : (
                              <Badge className="border-0 bg-amber-50 text-amber-700 rounded-full">{t('لم يسلّم', 'Not delivered')}</Badge>
                            )}
                          </td>
                          <td className="px-4 py-3 text-muted-foreground">{fmt(row.submitted_at, locale)}</td>
                          <td className="px-4 py-3">
                            {row.submitted ? (
                              <Button size="sm" variant="outline" className="gap-1.5 rounded-full text-xs" onClick={() => openAnswers(row)}>
                                <ExternalLink className="h-3.5 w-3.5" />{t('عرض الإجابات', 'View answers')}
                              </Button>
                            ) : <span className="text-xs text-gray-400">—</span>}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </CardContent>
          </Card>

          {data.pagination?.last_page > 1 && (
            <div className="flex items-center justify-center gap-3">
              <Button variant="outline" size="sm" className="rounded-full" disabled={data.pagination.current_page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>{t('السابق', 'Previous')}</Button>
              <span className="text-sm text-muted-foreground">{t(`صفحة ${data.pagination.current_page} من ${data.pagination.last_page}`, `Page ${data.pagination.current_page} of ${data.pagination.last_page}`)}</span>
              <Button variant="outline" size="sm" className="rounded-full" disabled={data.pagination.current_page >= data.pagination.last_page} onClick={() => setPage((p) => p + 1)}>{t('التالي', 'Next')}</Button>
            </div>
          )}
        </>
      ) : null}

      {/* View-answers modal (read-only; ungraded exercises are never scored) */}
      {viewing && (
        <div className="fixed inset-0 z-50 bg-black/50 flex items-end sm:items-center justify-center p-0 sm:p-4" onClick={() => setViewing(null)}>
          <div className="w-full sm:max-w-2xl bg-white rounded-t-2xl sm:rounded-2xl p-6 space-y-4 max-h-[88vh] overflow-y-auto" onClick={(e) => e.stopPropagation()}>
            <div className="flex items-center justify-between">
              <div>
                <h2 className="font-bold">{t('إجابات الطالب', 'Student answers')}</h2>
                <p className="text-xs text-muted-foreground">{[viewing.row?.student_name, data?.exercise?.title].filter(Boolean).join(' · ')}</p>
              </div>
              <button onClick={() => setViewing(null)} className="text-gray-400 hover:text-gray-600" aria-label={t('إغلاق', 'Close')}><X className="h-5 w-5" /></button>
            </div>
            {viewLoading ? (
              <div className="flex justify-center py-10"><Loader2 className="h-6 w-6 animate-spin text-teal-600" /></div>
            ) : (
              <div className="space-y-3">
                {(viewing.attempt?.answers || []).map((ans: any) => {
                  const given = ans.given_answer;
                  const text = typeof given === 'string' ? given : given == null ? '' : JSON.stringify(given);
                  return (
                    <div key={ans.id} className="p-3 rounded-xl bg-gray-50 space-y-2">
                      <p className="text-sm font-medium">{ans.question?.question_text || t('سؤال', 'Question')}</p>
                      <pre className="whitespace-pre-wrap break-words text-sm text-gray-700" dir="auto">{text || t('بدون إجابة', 'No answer')}</pre>
                    </div>
                  );
                })}
                {(viewing.attempt?.answers || []).length === 0 && <p className="text-sm text-muted-foreground py-6 text-center">{t('لا توجد إجابات محفوظة.', 'No saved answers.')}</p>}
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
