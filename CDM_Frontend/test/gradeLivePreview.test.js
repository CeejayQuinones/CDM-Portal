import assert from 'node:assert/strict'
import test from 'node:test'
import { calculateLiveGradeResult, displayLiveGrade, scaleLookupValue } from '../src/modules/grading/gradeLivePreview.js'

const student = { enrollment_subject_id: 1 }
const sheet = {
  midterm_weight: 40,
  finals_weight: 60,
  weights: [
    { period: 'midterm', category: 'Quiz', weight_percentage: 100 },
    { period: 'finals', category: 'Quiz', weight_percentage: 100 },
  ],
  assessments: [
    { id: 11, period: 'midterm', category: 'Quiz', max_score: 100, status: 'active', scores: [] },
    { id: 12, period: 'finals', category: 'Quiz', max_score: 100, status: 'active', scores: [{ enrollment_subject_id: 1, score: 90 }] },
  ],
}
const scales = [
  { min_percentage: 75, max_percentage: 100, grade_point: 1.75, remark: 'PASSED', is_active: true },
  { min_percentage: 0, max_percentage: 74.99, grade_point: 5, remark: 'FAILED', is_active: true },
]
const preview = drafts => calculateLiveGradeResult({ student, sheet, drafts, scales })

test('draft scores calculate the period, final grade, and registrar grade point immediately', () => {
  assert.equal(displayLiveGrade(preview({})?.midterm), '—')
  assert.equal(displayLiveGrade(preview({ '1:11': '80' }).midterm), '80.00')
  assert.equal(displayLiveGrade(preview({ '1:11': '80' }).final), '86.00')
  assert.equal(preview({ '1:11': '80' }).gradePoint, '1.75')
  assert.equal(preview({ '1:11': '80' }).remarks, 'PASSED')
})

// Two Midterm quizzes: 0 + 100 with Finals 100 -> 50 x 40% + 100 x 60% = 80, a pass unless the sheet counts a 0 as failed.
const zeroSheet = policy => ({
  ...sheet,
  zero_score_policy: policy,
  assessments: [
    { id: 11, period: 'midterm', category: 'Quiz', max_score: 100, status: 'active', scores: [] },
    { id: 13, period: 'midterm', category: 'Quiz', max_score: 100, status: 'active', scores: [] },
    { id: 12, period: 'finals', category: 'Quiz', max_score: 100, status: 'active', scores: [] },
  ],
})
const zeroPreview = (policy, drafts) => calculateLiveGradeResult({ student, sheet: zeroSheet(policy), drafts, scales })

test('by default a 0 fails the student but the Midterm still shows its number (policy 2026-12-07)', () => {
  for (const policy of [undefined, 'failed', 'unknown']) {
    const result = zeroPreview(policy, { '1:11': '0', '1:13': '100', '1:12': '100' })
    assert.equal(displayLiveGrade(result.midterm), '50.00')
    assert.equal(result.midterm.failed, true)
    assert.equal(displayLiveGrade(result.final), '80.00')
    assert.equal(result.gradePoint, '5.00')
    assert.equal(result.remarks, 'FAILED')
  }
  // Decided as soon as the Midterm has the 0, before Finals are entered, so the row marker turns red.
  const early = zeroPreview('failed', { '1:11': '0', '1:13': '100' })
  assert.equal(early.final.state, 'pending')
  assert.equal(early.remarks, 'FAILED')
})

test('INC setting: a 0 makes the period and the final grade INC', () => {
  const result = zeroPreview('inc', { '1:11': '0', '1:13': '100', '1:12': '100' })
  assert.equal(displayLiveGrade(result.midterm), 'INC')
  assert.equal(displayLiveGrade(result.final), 'INC')
  assert.equal(result.remarks, 'INC')
  assert.equal(result.gradePoint, null)
})

test('normal setting: a 0 is an ordinary score and the scale decides', () => {
  const result = zeroPreview('normal', { '1:11': '0', '1:13': '100', '1:12': '100' })
  assert.equal(result.midterm.failed, undefined)
  assert.equal(displayLiveGrade(result.final), '80.00')
  assert.equal(result.remarks, 'PASSED')
  assert.equal(zeroPreview('normal', { '1:11': '0', '1:13': '0', '1:12': '90' }).remarks, 'FAILED')
})

test('the scale lookup uses the final grade rounded half-up to a whole number, like the server', () => {
  assert.equal(scaleLookupValue(7450), 75)
  assert.equal(scaleLookupValue(7449), 74)
  assert.equal(scaleLookupValue(10000), 100)
  assert.equal(scaleLookupValue(0), 0)
})

test('missing and invalid scores never claim an official final result', () => {
  const partial = preview({ '1:11': '' })
  assert.equal(displayLiveGrade(partial.final), '—')
  const invalid = preview({ '1:11': '101' })
  assert.equal(displayLiveGrade(invalid.midterm), 'Fix score')
  assert.equal(displayLiveGrade(invalid.final), '—')
})

test('Finals Grade shows a placeholder before Finals scores are entered', () => {
  const noFinalsScores = {
    ...sheet,
    assessments: sheet.assessments.map(assessment => ({ ...assessment, scores: [] })),
  }
  const result = calculateLiveGradeResult({ student, sheet: noFinalsScores, drafts: { '1:11': '80' }, scales })
  assert.equal(displayLiveGrade(result.finals), '—')
  assert.equal(displayLiveGrade(result.final), '—')
})

test('subpassing percentage receives only the configured failed remark', () => {
  const result = preview({ '1:11': '30' })
  assert.equal(displayLiveGrade(result.final), '66.00')
  assert.equal(result.gradePoint, '5.00')
  assert.equal(result.remarks, 'FAILED')
})

test('invalid grading criteria never produce a misleading numeric preview', () => {
  const changedSheet = { ...sheet, midterm_weight: 50 }
  const result = calculateLiveGradeResult({ student, sheet: changedSheet, drafts: { '1:11': '80' }, scales })
  assert.equal(displayLiveGrade(result.final), 'Set criteria')
  assert.equal(result.gradePoint, null)
})

test('an active custom category with zero weight cannot show a misleading grade', () => {
  const changedSheet = {
    ...sheet,
    weights: [...sheet.weights, { period: 'midterm', category: 'Notes', weight_percentage: 0 }],
    assessments: [...sheet.assessments, { id: 13, period: 'midterm', category: 'Notes', max_score: 100, status: 'active', scores: [{ enrollment_subject_id: 1, score: 75 }] }],
  }
  const result = calculateLiveGradeResult({ student, sheet: changedSheet, drafts: { '1:11': '80' }, scales })
  assert.equal(displayLiveGrade(result.midterm), 'Set weight')
  assert.equal(displayLiveGrade(result.final), 'Set weight')
  assert.equal(result.gradePoint, null)
})

test('class summary averages only complete final grades and counts passed, failed and pending', async () => {
  const { summarizeClass } = await import('../src/modules/grading/gradeLivePreview.js')
  const summary = summarizeClass([
    { final: { state: 'complete', value: 86 }, remarks: 'PASSED' },
    { final: { state: 'complete', value: 74.5 }, remarks: 'PASSED' },
    { final: { state: 'complete', value: 60.25 }, remarks: 'FAILED' },
    { final: { state: 'pending', value: null }, remarks: null },
  ])
  assert.deepEqual(summary, { students: 4, computed: 3, pending: 1, average: '73.58', highest: '86.00', lowest: '60.25', passed: 2, failed: 1 })
  assert.equal(summarizeClass([]).average, null)
})
