/**
 * Active grading-scale ranges as rows for the "Grading System" table beside the gradesheet header,
 * highest range first. Consecutive rows with the same remark share one merged Remarks cell
 * (span = rows covered on the first row of a run, 0 on the rest).
 */
const whole = value => {
  const number = Number(value)
  return Number.isInteger(number) ? String(number) : number.toFixed(2)
}

export function remarkTone(remark) {
  const text = String(remark || '').toLowerCase()
  if (text.includes('pass')) return 'passed'
  if (text.includes('inc')) return 'inc'
  if (text.includes('fail')) return 'failed'
  return 'other'
}

export function gradeScaleRows(scales = []) {
  const rows = [...scales]
    .filter(scale => scale && scale.is_active !== false)
    .sort((a, b) => Number(b.min_percentage) - Number(a.min_percentage))
    .map(scale => ({
      range: `${whole(scale.min_percentage)} – ${whole(scale.max_percentage)}`,
      grade: Number(scale.grade_point).toFixed(2),
      remark: String(scale.remark || ''),
      tone: remarkTone(scale.remark),
      span: 1,
    }))
  for (let start = 0; start < rows.length;) {
    let end = start + 1
    while (end < rows.length && rows[end].remark.toLowerCase() === rows[start].remark.toLowerCase()) rows[end++].span = 0
    rows[start].span = end - start
    start = end
  }
  return rows
}
