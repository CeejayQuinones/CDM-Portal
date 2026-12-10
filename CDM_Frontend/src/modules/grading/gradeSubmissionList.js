// Grade Submission list: how a submitted grade sheet reads, and which filter a whole row belongs to.
// Midterm and Final grades are sent together; a Midterm sent on its own before that change is shown as history. Statuses come from the server (GradingController::submissions).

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

/** The tracks shown for one class: the combined submission, then an older separate Midterm if there is one. */
export function submissionTracks(row = {}) {
  const tracks = [submissionTrack(row?.final, 'Midterm & Final grades')]
  if (row?.midterm?.submitted_at) {
    const earlier = submissionTrack(row.midterm, 'Earlier Midterm (sent on its own)')
    // The Registrar no longer reviews a Midterm on its own, so one still waiting is answered by the combined submission.
    if (row.midterm.status === 'submitted') Object.assign(earlier, { label: 'Not reviewed', tone: 'muted', note: 'The Registrar now reviews the Midterm together with the Final grades.' })
    tracks.push(earlier)
  }
  return tracks
}

const SENT = ['submitted', 'approved', 'published', 'returned']

/** The filter a row falls under: rejected first, then waiting, approved, released. Once the combined
 * submission exists it decides; an older separate Midterm only counts before that. */
export function submissionBucket(row = {}) {
  // A separate Midterm still marked submitted is no longer reviewed, so it does not count as waiting.
  const statuses = SENT.includes(row?.final?.status) ? [row.final.status] : [row?.midterm?.status === 'submitted' ? null : row?.midterm?.status]
  if (statuses.includes('returned')) return 'rejected'
  if (statuses.includes('submitted')) return 'waiting'
  if (statuses.includes('approved')) return 'approved'
  if (statuses.includes('published')) return 'released'
  return 'not-sent'
}
