import { describe, it, expect } from 'vitest';

import {
  examIntroNotice, hasPassMark, isPracticeExam, isUngradedExam, showsExamScoreTile, showsPassMark, sortNewestFirst,
} from './exam-display';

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

describe('exam-display — the exam start screen', () => {
  it('shows a score tile and the pass-mark line on a graded exam', () => {
    const graded = { assessment_mode: 'graded', pass_mark_percent: 60 };
    expect(showsExamScoreTile(graded)).toBe(true);
    expect(examIntroNotice(graded)).toBe('graded');
  });

  it('shows no score tile and no notice on an ungraded worksheet', () => {
    const worksheet = { assessment_mode: 'graded', pass_mark_percent: 0 };
    expect(showsExamScoreTile(worksheet)).toBe(false);
    expect(examIntroNotice(worksheet)).toBeNull();
  });

  it('gives a practice its own line and never a score tile', () => {
    const practice = { assessment_mode: 'practice', pass_mark_percent: 60 };
    expect(showsExamScoreTile(practice)).toBe(false);
    expect(examIntroNotice(practice)).toBe('practice');
  });

  it('honours the server is_ungraded flag over the local pass-mark guess', () => {
    // The server resolved it as ungraded even though a mark is present.
    const flagged = { assessment_mode: 'graded', pass_mark_percent: 60, is_ungraded: true };
    expect(showsExamScoreTile(flagged)).toBe(false);
    expect(examIntroNotice(flagged)).toBeNull();
  });

  it('defaults a missing exam to the graded behaviour (no screen anyway)', () => {
    expect(showsExamScoreTile(null)).toBe(true);
    expect(examIntroNotice(undefined)).toBe('graded');
  });
});

describe('exam-display — newest-first worklist order', () => {
  const exams: { id: string; created_at?: string }[] = [
    { id: 'old', created_at: '2026-11-01T10:00:00Z' },
    { id: 'new', created_at: '2026-12-03T10:00:00Z' },
    { id: 'mid', created_at: '2026-11-20T10:00:00Z' },
  ];

  it('sorts newest first without mutating the input', () => {
    const before = exams.map((e) => e.id);
    expect(sortNewestFirst(exams).map((e) => e.id)).toEqual(['new', 'mid', 'old']);
    expect(exams.map((e) => e.id)).toEqual(before);
  });

  it('pushes undated rows to the end instead of crashing', () => {
    expect(sortNewestFirst([...exams, { id: 'none' }]).map((e) => e.id))
      .toEqual(['new', 'mid', 'old', 'none']);
  });
});

