/**
 * Where a Professor's grade sheet stands after submission, for class cards and the dashboard.
 * The Registrar "returns" a sheet to reject it; Professors call that Rejected.
 * tone: neutral (not yet submitted), pending (with the Registrar), success, danger.
 */
export function gradeSheetStatus(item) {
  const status = item?.sheet_status || item?.status || ''
  const midterm = item?.midterm_status || ''
  const reason = item?.return_reason || ''

  if (status === 'returned') return { key: 'rejected', label: 'Rejected', detail: 'Final grades returned. Correct and resubmit.', tone: 'danger', reason }
  if (status === 'submitted') return { key: 'submitted', label: 'Submitted', detail: 'Final grades are waiting for the Registrar.', tone: 'pending', reason: '' }
  if (status === 'approved') return { key: 'approved', label: 'Approved', detail: 'Final grades approved by the Registrar.', tone: 'success', reason: '' }
  if (status === 'published') return { key: 'published', label: 'Published', detail: 'Final grades released to students.', tone: 'success', reason: '' }
  if (midterm === 'returned') return { key: 'midterm-rejected', label: 'Midterm rejected', detail: 'Midterm grades returned. Correct and resubmit.', tone: 'danger', reason }
  if (midterm === 'submitted') return { key: 'midterm-submitted', label: 'Midterm submitted', detail: 'Midterm grades are waiting for the Registrar.', tone: 'pending', reason: '' }
  if (midterm === 'approved') return { key: 'midterm-approved', label: 'Midterm approved', detail: 'Midterm approved. Final grades not submitted yet.', tone: 'success', reason: '' }
  if (midterm === 'published') return { key: 'midterm-published', label: 'Midterm published', detail: 'Midterm released. Final grades not submitted yet.', tone: 'success', reason: '' }
  return { key: 'not-submitted', label: 'Not submitted', detail: 'No grades submitted yet.', tone: 'neutral', reason: '' }
}
