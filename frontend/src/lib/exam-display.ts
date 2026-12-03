/**
 * Shared, exam-mode display rules.
 *
 * A teacher can mark an exam as an ungraded "practice" (`assessment_mode ===
 * 'practice'`), or create a worksheet/exercise with no pass mark (a 0% mark).
 * Both carry no grade, so every student-facing surface must hide pass-mark and
 * passing-score indicators for them — while graded exams keep their normal
 * pass/fail behaviour untouched.
 */

type ExamDisplayFields = {
  assessment_mode?: string | null;
  pass_mark_percent?: number | string | null;
};

export type ExamModeCarrier = ExamDisplayFields | null | undefined;

/** True for an ungraded practice; false for a normal graded exam. */
export function isPracticeExam(exam: ExamModeCarrier): boolean {
  return exam?.assessment_mode === 'practice';
}

/**
 * A real passing threshold exists. A graded exam needs one; a worksheet the
 * teacher created with a 0% mark has none. A missing value is treated as a
 * graded exam (legacy payloads predate the pass-mark field).
 */
export function hasPassMark(exam: ExamModeCarrier): boolean {
  const raw = exam?.pass_mark_percent;
  if (raw === undefined || raw === null) return true;
  const mark = Number(raw);
  return Number.isFinite(mark) && mark > 0;
}

/**
 * An exam with no scoring outcome: an interactive practice, or a worksheet
 * created without a pass mark. Its percentage and pass/fail must be hidden.
 */
export function isUngradedExam(exam: ExamModeCarrier): boolean {
  return isPracticeExam(exam) || !hasPassMark(exam);
}

/**
 * Should this exam surface show its pass mark / passing indicators at all?
 * Only real graded exams do — never an ungraded exercise.
 */
export function showsPassMark(exam: ExamModeCarrier): boolean {
  return !isUngradedExam(exam);
}

/** A payload that also carries the server's resolved `is_ungraded` flag. */
export type ExamIntroCarrier = (ExamDisplayFields & { is_ungraded?: boolean | null }) | null | undefined;

/** The server's resolved verdict wins when present; otherwise derive locally. */
function isUngraded(exam: ExamIntroCarrier): boolean {
  return exam?.is_ungraded ?? isUngradedExam(exam);
}

/**
 * Does the exam start screen show a score/pass tile? A practice never does
 * (it renders its own Mode/Time tiles) and an ungraded worksheet has no mark to
 * announce, so it opens like a plain worksheet with two tiles only.
 */
export function showsExamScoreTile(exam: ExamIntroCarrier): boolean {
  return !isPracticeExam(exam) && !isUngraded(exam);
}

/**
 * Which explanatory line the start screen shows: the skill-practice blurb, the
 * normal «duration / pass mark» line, or (for an ungraded worksheet) nothing.
 */
export function examIntroNotice(exam: ExamIntroCarrier): 'practice' | 'graded' | null {
  if (isPracticeExam(exam)) return 'practice';
  return isUngraded(exam) ? null : 'graded';
}

/**
 * Newest first. Used by the teacher «الامتحانات والتصحيح» worklist so the exam
 * they just made is never buried behind old ones. This is a display order for
 * one screen only — the shared delivery order in the course editor and the
 * student exam hall is untouched.
 */
export function sortNewestFirst<T extends { created_at?: string | null }>(items: T[]): T[] {
  const at = (item: T) => {
    const ts = Date.parse(item.created_at ?? '');
    return Number.isNaN(ts) ? 0 : ts;
  };
  return [...items].sort((a, b) => at(b) - at(a));
}
