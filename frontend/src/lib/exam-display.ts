/**
 * Shared, exam-mode display rules.
 *
 * A teacher can mark an exam as an ungraded "practice" (`assessment_mode ===
 * 'practice'`), or create a worksheet/exercise with no pass mark (a 0% mark).
 * Both carry no grade, so every student-facing surface must hide pass-mark and
 * passing-score indicators for them — while graded exams keep their normal
 * pass/fail behaviour untouched.
 */

export type ExamModeCarrier = {
  assessment_mode?: string | null;
  pass_mark_percent?: number | string | null;
} | null | undefined;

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
