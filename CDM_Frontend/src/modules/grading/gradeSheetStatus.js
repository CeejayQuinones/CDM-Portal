/**
 * Where a Professor's grade sheet stands after submission, for class cards and the dashboard.
 * Midterm and Final grades are sent together, so the sheet status alone tells the whole story.
 * The Registrar "returns" a sheet to reject it; Professors call that Rejected.
 * tone: neutral (not yet submitted), pending (with the Registrar), success, danger.
 */
export function gradeSheetStatus(item) {
  const status = item?.sheet_status || item?.status || ''
  const reason = item?.return_reason || ''

  if (status === 'returned') return { key: 'rejected', label: 'Rejected', detail: 'Grades returned. Correct them and resubmit.', tone: 'danger', reason }
  if (status === 'submitted') return { key: 'submitted', label: 'Submitted', detail: 'Midterm and Final grades are waiting for the Registrar.', tone: 'pending', reason: '' }
  if (status === 'approved') return { key: 'approved', label: 'Approved', detail: 'Grades approved by the Registrar.', tone: 'success', reason: '' }
  if (status === 'published') return { key: 'published', label: 'Published', detail: 'Grades released to students.', tone: 'success', reason: '' }
  return { key: 'not-submitted', label: 'Not submitted', detail: 'No grades submitted yet.', tone: 'neutral', reason: '' }
}
