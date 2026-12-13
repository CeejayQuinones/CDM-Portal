import { scoreCellKey } from './gradeSpreadsheet.js'

const scaled = value => Math.round(Number(value) * 100)
const validScore = (value, maximum) => value !== '' && value !== null && value !== undefined
  && Number.isFinite(Number(value)) && Number(value) >= 0 && Number(value) <= Number(maximum)

export function calculatePeriodPreview({ student, period, assessments, weights, drafts }) {
  const active = assessments.filter(item => item.period === period && item.status === 'active')
  if (!active.length) return { value: null, state: 'empty' }
  const periodWeights = weights.filter(item => item.period === period && item.status !== 'archived')
  if (Math.abs(periodWeights.reduce((sum, item) => sum + Number(item.weight_percentage), 0) - 100) > 0.005) {
    return { value: null, state: 'criteria' }
  }
  if (active.some(item => !periodWeights.some(weight => weight.category === item.category && Number(weight.weight_percentage) > 0))) {
    return { value: null, state: 'unweighted' }
  }

  let basis = 0
  let entered = 0
  let missing = false
  let invalid = false
  let zero = false
  for (const weight of periodWeights) {
    const category = active.filter(item => item.category === weight.category)
    if (!category.length && Number(weight.weight_percentage) > 0) missing = true
    const possible = category.reduce((sum, item) => sum + scaled(item.max_score), 0)
    let earned = 0
    for (const item of category) {
      const cell = scoreCellKey(student.enrollment_subject_id, item.id)
      const saved = item.scores?.find(row => String(row.enrollment_subject_id) === String(student.enrollment_subject_id))?.score
      const value = Object.hasOwn(drafts, cell) ? drafts[cell] : saved
      if (value === '' || value === null || value === undefined) { missing = true; continue }
      if (!validScore(value, item.max_score)) { invalid = true; continue }
      entered++
      if (Number(value) === 0) zero = true
      earned += scaled(value)
    }
    if (possible) basis += Math.round(earned * scaled(weight.weight_percentage) / possible)
  }

  if (invalid) return { value: null, state: 'invalid' }
  if (!entered) return { value: null, state: 'empty' }
  return { value: basis / 100, state: missing ? 'partial' : 'complete', zero }
}

export const ZERO_SCORE_POLICIES = ['failed', 'inc', 'normal']

/** The sheet's rule for a score of 0, as on the server: failed (default), INC, or a normal score. */
export function zeroScorePolicy(sheet) {
  return ZERO_SCORE_POLICIES.includes(sheet?.zero_score_policy) ? sheet.zero_score_policy : 'failed'
}

export function calculateLiveGradeResult({ student, sheet, drafts, scales }) {
  const args = { student, assessments: sheet.assessments || [], weights: sheet.weights || [], drafts }
  const policy = zeroScorePolicy(sheet)
  const withPolicy = preview => {
    if (!preview.zero || policy === 'normal') return preview
    // INC: the period cannot be computed until the 0 is replaced. Failed: keep the number, mark it failed.
    return policy === 'inc' ? { value: null, state: 'inc', zero: true } : { ...preview, failed: true }
  }
  const midterm = withPolicy(calculatePeriodPreview({ ...args, period: 'midterm' }))
  const finals = withPolicy(calculatePeriodPreview({ ...args, period: 'finals' }))
  const zeroFailed = Boolean(midterm.failed || finals.failed)
  if (midterm.state === 'unweighted' || finals.state === 'unweighted') {
    return { midterm, finals, final: { value: null, state: 'unweighted' }, gradePoint: null, remarks: null }
  }
  if (Math.abs(Number(sheet.midterm_weight) + Number(sheet.finals_weight) - 100) > 0.005) {
    return { midterm, finals, final: { value: null, state: 'criteria' }, gradePoint: null, remarks: null }
  }
  if (midterm.state === 'inc' || finals.state === 'inc') {
    return { midterm, finals, final: { value: null, state: 'inc' }, gradePoint: null, remarks: 'INC' }
  }
  if (midterm.state !== 'complete' || finals.state !== 'complete') {
    // A 0 under the "failed" rule already decides the result, even before the other period is complete.
    return { midterm, finals, final: { value: null, state: 'pending' }, gradePoint: zeroFailed ? '5.00' : null, remarks: zeroFailed ? 'FAILED' : null }
  }
  const finalBasis = Math.round((scaled(midterm.value) * scaled(sheet.midterm_weight)
    + scaled(finals.value) * scaled(sheet.finals_weight)) / 10000)
  const value = finalBasis / 100
  // The scale is looked up with the final grade rounded half-up to a whole number (74.50 -> 75), as on the server.
  const lookup = scaleLookupValue(finalBasis)
  const scale = scales.filter(item => item.is_active && Number(item.min_percentage) <= lookup && Number(item.max_percentage) >= lookup)
    .sort((a, b) => Number(b.min_percentage) - Number(a.min_percentage))[0]
  return {
    midterm,
    finals,
    final: { value, state: 'complete' },
    gradePoint: zeroFailed ? '5.00' : scale ? Number(scale.grade_point).toFixed(2) : null,
    remarks: zeroFailed ? 'FAILED' : scale?.remark || null,
    zeroFailed,
  }
}

export function displayLiveGrade(preview) {
  if (preview?.state === 'inc') return 'INC'
  if (preview?.state === 'criteria') return 'Set criteria'
  if (preview?.state === 'unweighted') return 'Set weight'
  if (preview?.state === 'invalid') return 'Fix score'
  return preview?.value === null || preview?.value === undefined ? '—' : Number(preview.value).toFixed(2)
}

/** Whole-number grade used for the scale lookup, from a final grade in integer hundredths (7450 -> 75). */
export function scaleLookupValue(finalHundredths) {
  return Math.floor((Number(finalHundredths) + 50) / 100)
}

/**
 * Class summary for the Professor's final-grade view, from the live previews of every student.
 * Only complete final grades count toward the average, highest and lowest.
 */
export function summarizeClass(previews) {
  const finals = previews.filter(preview => preview?.final?.state === 'complete')
  const hundredths = finals.map(preview => Math.round(Number(preview.final.value) * 100))
  const average = hundredths.length ? Math.floor((2 * hundredths.reduce((sum, value) => sum + value, 0) + hundredths.length) / (2 * hundredths.length)) : null
  return {
    students: previews.length,
    computed: finals.length,
    pending: previews.length - finals.length,
    average: average === null ? null : (average / 100).toFixed(2),
    highest: hundredths.length ? (Math.max(...hundredths) / 100).toFixed(2) : null,
    lowest: hundredths.length ? (Math.min(...hundredths) / 100).toFixed(2) : null,
    passed: finals.filter(preview => String(preview.remarks || '').toUpperCase() === 'PASSED').length,
    failed: finals.filter(preview => String(preview.remarks || '').toUpperCase() === 'FAILED').length,
  }
}
