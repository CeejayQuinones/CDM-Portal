// Account notifications shown in the website bell (Student and Professor).
// Each server event maps to a short title, the page that shows it, and a tone for the list marker.
import { ROLES } from './accessControl'

const STUDENT = {
  schedule_published: { title: 'Class schedule updated', link: '/enrollment/schedule', tone: 'info' },
  petition_reviewed: { title: 'Petition reviewed', link: '/enrollment/my-petitions', tone: 'good' },
  petition_reopened: { title: 'Petition reopened', link: '/enrollment/my-petitions', tone: 'info' },
  academic_standing_changed: { title: 'Student status updated', link: '/enrollment/my-petitions', tone: 'info' },
  back_subject_add: { title: 'Subject added to your load', link: '/enrollment/schedule', tone: 'good' },
  back_subject_drop: { title: 'Subject dropped from your load', link: '/enrollment/schedule', tone: 'warn' },
  rejected: { title: 'Enrollment application update', link: '/enrollment/status', tone: 'warn' },
  finalized: { title: 'Enrollment completed', link: '/enrollment/schedule', tone: 'good' },
  // Registrar actions on the Student's record requirements (Settings > Record Requirements).
  document_verified: { title: 'Document verified', link: '/settings?section=record-requirements', tone: 'good' },
  document_resubmission: { title: 'Upload your document again', link: '/settings?section=record-requirements', tone: 'warn' },
  hard_copy_required: { title: 'Hard copy needed', link: '/settings?section=record-requirements', tone: 'warn' },
  hard_copy_reopened: { title: 'Hard copy needed again', link: '/settings?section=record-requirements', tone: 'warn' },
  hard_copy_received: { title: 'Hard copy received', link: '/settings?section=record-requirements', tone: 'good' },
  hard_copy_cancelled: { title: 'Hard copy no longer needed', link: '/settings?section=record-requirements', tone: 'good' },
}
const PROFESSOR = {
  schedule_published: { title: 'Class schedule published', link: '/enrollment/teaching', tone: 'info' },
  teaching_assignment_reassigned: { title: 'Teaching assignment transferred', link: '/enrollment/teaching', tone: 'warn' },
  back_subject_roster_changed: { title: 'Class list changed', link: '/enrollment/teaching', tone: 'info' },
  // The Registrar returned (rejected) grades; the notice opens that class in Grading.
  grade_sheet_returned: { title: 'Final grades returned', link: '/grading', tone: 'warn' },
  midterm_returned: { title: 'Midterm grades returned', link: '/grading', tone: 'warn' },
}

export function notificationMeta(notification, role) {
  const event = notification?.data?.event
  const table = role === ROLES.PROFESSOR ? PROFESSOR : role === ROLES.STUDENT ? STUDENT : {}
  const meta = table[event] || { title: 'Enrollment update', link: role === ROLES.STUDENT ? '/enrollment/status' : role === ROLES.PROFESSOR ? '/enrollment/teaching' : null, tone: 'info' }
  // A back subject notice names the Student's enrollment, so My Schedule can open that term directly.
  const reference = Number(notification?.data?.reference_id)
  const link = role === ROLES.STUDENT && ['back_subject_add', 'back_subject_drop'].includes(event) && reference > 0
    ? `${meta.link}?record=${reference}`
    : role === ROLES.PROFESSOR && ['grade_sheet_returned', 'midterm_returned'].includes(event) && reference > 0
      ? `${meta.link}?class=${reference}` : meta.link
  return { ...meta, link }
}

/** "Just now", "5 min ago", "3 h ago", "Yesterday", then a short date. */
export function notificationAge(value, now = Date.now()) {
  const time = Date.parse(value || '')
  if (!Number.isFinite(time)) return ''
  const minutes = Math.max(0, Math.round((now - time) / 60000))
  if (minutes < 1) return 'Just now'
  if (minutes < 60) return `${minutes} min ago`
  const hours = Math.round(minutes / 60)
  if (hours < 24) return `${hours} h ago`
  if (hours < 48) return 'Yesterday'
  return new Date(time).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: new Date(time).getFullYear() === new Date(now).getFullYear() ? undefined : 'numeric' })
}

export const NOTIFICATION_ROLES = [ROLES.STUDENT, ROLES.PROFESSOR]
