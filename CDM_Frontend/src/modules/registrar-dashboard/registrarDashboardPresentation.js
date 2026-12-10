// Labels, links and wording for the Registrar overview. Kept apart from the view so they can be tested.

export const REVIEW_TARGET_DAYS = 3

export const AREAS = [
  { key: 'documents', label: 'Document requests' },
  { key: 'records', label: 'Student records' },
  { key: 'enrollment', label: 'Enrollment' },
  { key: 'grading', label: 'Grading' },
]

export const QUEUES = {
  document_requests_to_review: { label: 'Requests waiting for a decision', hint: 'Approve or reject so students can book a pickup.', to: { name: 'registrar-document-requests' } },
  document_requests_in_process: { label: 'Approved, being prepared', hint: 'Prepare these before the student’s pickup date.', to: { name: 'registrar-document-requests' } },
  uploads_to_verify: { label: 'Student uploads to verify', hint: 'Check uploaded requirements against the record.', to: { name: 'document-submissions' } },
  hard_copies_waiting: { label: 'Hard copies still to receive', hint: 'Mark them received when the student submits the original.', to: { name: 'document-submissions' } },
  records_without_location: { label: 'Folders without a cabinet slot', hint: 'Assign where the physical folder is filed.', to: { name: 'physical-records' } },
  visit_requests_to_schedule: { label: 'Account visits to schedule', hint: 'Students locked out of their email are waiting for a date.', to: { name: 'student-management', query: { tab: 'visits' } } },
  enrollment_applications_to_review: { label: 'Applications to review', hint: 'Verify requirements and approve or return.', to: { name: 'enrollment-applications' } },
  enrollment_to_finalize: { label: 'Approved, not yet enrolled', hint: 'Assign the section and finalize academic enrollment.', to: { name: 'enrollment-applications' } },
  petitions_pending: { label: 'Subject petitions', hint: 'Endorse or decline subject opening and retake requests.', to: { name: 'enrollment-petitions' } },
  grade_sheets_to_review: { label: 'Grade sheets to review', hint: 'Approve or return submitted class grades.', to: { name: 'grading', query: { view: 'reviews' } } },
  grades_to_release: { label: 'Approved grades to release', hint: 'Publish or schedule the release to students.', to: { name: 'grading', query: { view: 'releases' } } },
}

const DAY = 86_400_000

export function daysWaiting(iso, now = Date.now()) {
  if (!iso) return null
  return Math.max(0, Math.floor((now - new Date(iso).getTime()) / DAY))
}

export function waitText(queue, now = Date.now()) {
  if (!queue.count) return ''
  const parts = []
  const days = daysWaiting(queue.oldest_at, now)
  if (days !== null) parts.push(days === 0 ? 'oldest from today' : `oldest waiting ${days} day${days === 1 ? '' : 's'}`)
  if (queue.overdue) parts.push(`${queue.overdue.toLocaleString('en-PH')} past ${REVIEW_TARGET_DAYS} days`)
  return parts.join(' · ')
}

/** Queues grouped by area; empty ones are listed by name as clear instead of taking a row. */
export function groupQueues(queues = []) {
  return AREAS.map((area) => {
    const inArea = queues.filter((queue) => queue.area === area.key && QUEUES[queue.key])
      .map((queue) => ({ ...queue, ...QUEUES[queue.key] }))
    return {
      ...area,
      open: inArea.filter((queue) => queue.count > 0),
      clear: inArea.filter((queue) => !queue.count).map((queue) => queue.label),
      total: inArea.reduce((sum, queue) => sum + queue.count, 0),
    }
  }).filter((area) => area.open.length || area.clear.length)
}

export function formatSlot(time) {
  if (!time) return 'Time not set'
  const [hours, minutes] = time.split(':').map(Number)
  return `${hours % 12 || 12}:${String(minutes).padStart(2, '0')} ${hours < 12 ? 'AM' : 'PM'}`
}

const plural = (count, one, many = `${one}s`) => `${count.toLocaleString('en-PH')} ${count === 1 ? one : many}`

/** One plain sentence on what matters most today, built only from real counts. */
export function focusSentence(data) {
  const agenda = data.agenda || {}
  const queues = Object.fromEntries((data.queues || []).map((queue) => [queue.key, queue]))
  const parts = []
  const visits = (agenda.items || []).filter((item) => item.kind === 'visit').length
  const left = (agenda.students || 0) - (agenda.done || 0)
  if (left > 0) parts.push(`${plural(left, 'student')} still to serve at the counter today`)
  if (visits) parts.push(`${plural(visits, 'account visit')} today`)
  const overdue = queues.document_requests_to_review?.overdue || 0
  if (overdue) parts.push(`${plural(overdue, 'document request')} past the ${REVIEW_TARGET_DAYS}-day review target`)
  if (data.tomorrow?.not_ready) parts.push(`${plural(data.tomorrow.not_ready, 'document')} for tomorrow not approved yet`)
  if (!parts.length) return 'Nothing urgent. The counter is clear and no request is past its review target.'
  const text = parts.join(', ')
  return `${text[0].toUpperCase()}${text.slice(1)}.`
}
