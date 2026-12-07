// Account recovery visits: the school works in Asia/Manila time whatever the device clock says.
export const VISIT_TIMEZONE = 'Asia/Manila'
const STORAGE_KEY = 'cdm_account_visit_reference'
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i

export function schoolDate(now = new Date(), addDays = 0) {
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: VISIT_TIMEZONE, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now)
  const [year, month, day] = today.split('-').map(Number)
  return new Date(Date.UTC(year, month - 1, day + addDays)).toISOString().slice(0, 10)
}

export function formatVisitDate(value) {
  if (!value) return ''
  const [year, month, day] = value.slice(0, 10).split('-').map(Number)
  return new Date(Date.UTC(year, month - 1, day)).toLocaleDateString('en-PH', { timeZone: 'UTC', weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
}

export function formatVisitTime(value) {
  if (!value) return ''
  if (value === 'morning' || value === 'afternoon') return value[0].toUpperCase() + value.slice(1)
  const [hours, minutes] = value.split(':').map(Number)
  return `${hours % 12 || 12}:${String(minutes).padStart(2, '0')} ${hours < 12 ? 'AM' : 'PM'}`
}

export const VISIT_STATUS = {
  requested: { label: 'Waiting for the Registrar', tone: 'pending', text: 'Your preferred date is not confirmed yet. Do not travel until the status says Scheduled. We will e-mail you when it changes.' },
  scheduled: { label: 'Scheduled', tone: 'ready', text: 'Bring your physical school ID and show the visit pass below at the Registrar Office.' },
  resolved: { label: 'Email corrected', tone: 'done', text: 'The Registrar updated your enrollment email. Go back to activation and enter your student number with the new email to get your code.' },
  declined: { label: 'Declined', tone: 'stopped', text: 'The Registrar declined this request.' },
  expired: { label: 'Expired', tone: 'stopped', text: 'Nobody handled this request within a week of its date, so it closed. Request a new visit if you still need help.' },
}

export const isVisitReference = (value) => UUID.test(String(value || '').trim())

export function rememberVisitReference(reference) {
  try { reference ? localStorage.setItem(STORAGE_KEY, reference) : localStorage.removeItem(STORAGE_KEY) } catch { /* private mode */ }
}

export function savedVisitReference() {
  try { const value = localStorage.getItem(STORAGE_KEY); return isVisitReference(value) ? value : '' } catch { return '' }
}
