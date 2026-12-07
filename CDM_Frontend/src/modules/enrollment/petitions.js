// Shared vocabulary for subject petitions (student form, Registrar queue, Scheduling finder).
// Values must match EnrollmentSubjectPetition constants in the Laravel backend.

export const PETITIONS_API = '/enrollment/academic/petitions'
export const MY_PETITIONS_API = `${PETITIONS_API}/mine`
export const reviewPetitionUrl = id => `${PETITIONS_API}/${id}/review`
export const reopenPetitionUrl = id => `${PETITIONS_API}/${id}/reopen`
export const withdrawPetitionUrl = id => `${MY_PETITIONS_API}/${id}/withdraw`
export const PETITIONS_SUMMARY_API = `${PETITIONS_API}/summary`
export const PETITIONS_EXPORT_API = `${PETITIONS_API}/export`
export const REOPEN_REASON_MIN = 8
// Sent after any petition change so the staff menu badge refreshes at once.
export const PETITIONS_CHANGED_EVENT = 'cdm:petitions-changed'
export const announcePetitionChange = () => globalThis.dispatchEvent?.(new Event(PETITIONS_CHANGED_EVENT))

export const PETITION_STATUSES = [
  { value: 'pending', label: 'Pending' },
  { value: 'endorsed', label: 'Endorsed' },
  { value: 'declined', label: 'Declined' },
  { value: 'withdrawn', label: 'Withdrawn' },
]
export const PETITION_TYPES = [
  { value: 'opening', label: 'Open a subject' },
  { value: 'retake', label: 'Retake' },
]
const STATUS_VALUES = PETITION_STATUSES.map(item => item.value)
const TYPE_VALUES = PETITION_TYPES.map(item => item.value)

export const isRetake = petition => petition?.petition_type === 'retake'
export const petitionTypeLabel = petition => isRetake(petition) ? 'Retake' : 'Open subject'
export const statusLabel = status => status === 'pending' ? 'Waiting for review' : PETITION_STATUSES.find(item => item.value === status)?.label || status
export const termName = period => [period?.academic_year?.school_year, period?.semester?.semester_name].filter(Boolean).join(' · ')
export const studentName = student => [student?.user_profile?.first_name, student?.user_profile?.last_name].filter(Boolean).join(' ')
export const subjectLine = subject => [subject?.subject_code, subject?.subject_name].filter(Boolean).join(' · ')

/** Staff queue filters read from a route query, ignoring anything the API would reject. */
export function filtersFromQuery(query = {}) {
  return {
    search: String(query.search || '').slice(0, 100),
    status: STATUS_VALUES.includes(query.status) || query.status === '' ? query.status : 'pending',
    petition_type: TYPE_VALUES.includes(query.petition_type) ? query.petition_type : '',
  }
}
