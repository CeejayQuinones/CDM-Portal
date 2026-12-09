// Grade Submission list: how one track (Midterm or Final grades) of a submitted grade sheet reads, and which
// filter a whole row belongs to. Statuses come from the server (GradingController::submissions).

const LABELS = {
  submitted: { label: 'Waiting for review', tone: 'pending' },
  approved: { label: 'Approved', tone: 'info' },
  published: { label: 'Released to students', tone: 'success' },
  returned: { label: 'Rejected', tone: 'danger' },
}

/** One track's badge, tone, dated steps and the Registrar's reason when it was rejected. */
export function submissionTrack(track = {}, title = '') {
  const status = track?.status || null
  const known = LABELS[status]
  const submitted = Boolean(track?.submitted_at)
  const base = known || { label: submitted ? 'Submitted' : 'Not submitted', tone: submitted ? 'pending' : 'muted' }
  const steps = [
    ['Submitted', track?.submitted_at],
    [status === 'returned' ? 'Rejected' : 'Reviewed', status === 'returned' ? (track?.returned_at || track?.reviewed_at) : track?.reviewed_at],
    ['Released', track?.published_at],
  ].filter(([, at]) => at).map(([label, at]) => ({ label, at }))
  return { title, ...base, steps, reason: status === 'returned' ? (track?.return_reason || '') : '' }
}

/** The filter a row falls under: rejected first, then waiting, approved, released. */
export function submissionBucket(row = {}) {
  const statuses = [row?.midterm?.status, row?.final?.status]
  if (statuses.includes('returned')) return 'rejected'
  if (statuses.includes('submitted')) return 'waiting'
  if (statuses.includes('approved')) return 'approved'
  if (statuses.includes('published')) return 'released'
  return 'waiting'
}
