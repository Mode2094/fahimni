import { describe, it, expect } from 'vitest';

import { hasPassMark, isPracticeExam, isUngradedExam, showsPassMark } from './exam-display';

describe('exam-display — practice vs graded', () => {
  it('flags an ungraded practice', () => {
    expect(isPracticeExam({ assessment_mode: 'practice' })).toBe(true);
    expect(showsPassMark({ assessment_mode: 'practice' })).toBe(false);
  });

  it('keeps normal graded exams intact', () => {
    expect(isPracticeExam({ assessment_mode: 'graded' })).toBe(false);
    expect(showsPassMark({ assessment_mode: 'graded' })).toBe(true);
    // A graded exam with no explicit mode (legacy rows) is still graded.
    expect(showsPassMark({})).toBe(true);
  });

  it('never crashes on a missing exam', () => {
    expect(isPracticeExam(null)).toBe(false);
    expect(isPracticeExam(undefined)).toBe(false);
    expect(showsPassMark(null)).toBe(true);
  });
});

describe('exam-display — a worksheet created without a pass mark', () => {
  it('is ungraded even though its mode is "graded"', () => {
    const worksheet = { assessment_mode: 'graded', pass_mark_percent: 0 };
    expect(isPracticeExam(worksheet)).toBe(false);
    expect(hasPassMark(worksheet)).toBe(false);
    expect(isUngradedExam(worksheet)).toBe(true);
    expect(showsPassMark(worksheet)).toBe(false);
  });

  it('treats a "0.00" string (the API decimal cast) as no pass mark', () => {
    expect(showsPassMark({ assessment_mode: 'graded', pass_mark_percent: '0.00' })).toBe(false);
  });

  it('keeps a graded exam with a real pass mark', () => {
    const graded = { assessment_mode: 'graded', pass_mark_percent: 60 };
    expect(hasPassMark(graded)).toBe(true);
    expect(isUngradedExam(graded)).toBe(false);
    expect(showsPassMark(graded)).toBe(true);
  });

  it('treats a practice as ungraded regardless of any stored mark', () => {
    expect(isUngradedExam({ assessment_mode: 'practice', pass_mark_percent: 60 })).toBe(true);
  });
});

