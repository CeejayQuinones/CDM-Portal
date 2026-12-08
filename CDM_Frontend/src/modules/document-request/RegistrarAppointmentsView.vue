<script setup>
import StatusToast from '../../components/StatusToast.vue'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import DocumentRequestDialog from './DocumentRequestDialog.vue'
import DocumentRequestAppointmentSkeleton from './DocumentRequestAppointmentSkeleton.vue'
import DocumentRequestPageHeader from './DocumentRequestPageHeader.vue'
import { useAppointmentAvailabilityState } from './appointmentAvailabilityState'
import { documentRequestService as api } from './documentRequestService'

const appointments = ref([]), loading = ref(false), error = ref(''), message = ref('')
// Approved requests released on a later date: shown so they are not mistaken for missing appointments.
const upcoming = ref([]), upcomingTotal = ref(0)
const byReleaseDate = (a, b) => String(a.appointment_date).localeCompare(String(b.appointment_date)) || String(a.appointment_time || '').localeCompare(String(b.appointment_time || ''))
const code = ref(''), verifying = ref(false), verifiedRequest = ref(null), finalizing = ref(false), cancellationReason = ref('')
const earlyReleaseCandidate = ref(null), documentReadyConfirmed = ref(false), earlyReleaseError = ref('')
const resendingId = ref(null)
const { isOpen: availabilityOpen, open: openAvailability, close: closeAvailability } = useAppointmentAvailabilityState()
const month = ref(new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', timeZone: 'Asia/Manila' }).format(new Date()))
const calendar = ref(null), calendarLoading = ref(false), calendarError = ref(''), capacityDraft = ref(5), selectedDate = ref(''), savingCapacity = ref(false)
const selectedWindow = ref('Window 1'), windowCapacityDraft = ref(5), savingWindowCapacity = ref(false)
const windowDefaultDraft = ref(100), savingWindowDefault = ref(false)
const windows = ['Window 1', 'Window 2', 'Window 3', 'Window 4']
const holidayRows = ref([]), weekendDraft = ref({ block_saturday: true, block_sunday: true }), savingSettings = ref(false)
const closureDate = ref(''), closureReason = ref(''), savingBlock = ref(false)
const today = () => new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'Asia/Manila' }).format(new Date())
const requestError = (err) => Object.values(err.response?.data?.errors || {}).flat()[0] || err.response?.data?.message || 'The request could not be completed.'
const formatDate = (value) => value ? new Intl.DateTimeFormat('en-PH', { dateStyle: 'long', timeZone: 'Asia/Manila' }).format(new Date(`${String(value).slice(0, 10)}T00:00:00+08:00`)) : 'Not assigned'
const formatDateWithDay = (value) => value ? new Intl.DateTimeFormat('en-PH', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(`${String(value).slice(0, 10)}T00:00:00+08:00`)) : 'Not assigned'
const formatTime = (value) => {
  const time = String(value || '').slice(0, 5)
  if (!time) return 'Time not assigned'
  const [hour, minute] = time.split(':').map(Number)
  return new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit' }).format(new Date(2000, 0, 1, hour, minute))
}
const formatStatus = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
const profileOf = (item) => item?.student?.user?.profile || item?.student?.user_profile
const studentName = (item) => [profileOf(item)?.first_name, profileOf(item)?.last_name].filter(Boolean).join(' ') || 'Student'
const documentName = (item) => item?.document_request?.document_type?.document_name || item?.document_type?.document_name || 'Document'
const verifiedToday = computed(() => appointments.value.filter((item) => item.document_request?.code_verified_at).length)
const calendarDays = computed(() => calendar.value?.days || [])
const defaultCapacity = computed(() => Number(calendar.value?.default_capacity || 5))
const defaultWindowCapacity = computed(() => Number(calendar.value?.default_window_capacity || 100))
const selectedWindowDefault = computed(() => Number(calendar.value?.window_defaults?.[selectedWindow.value] || defaultWindowCapacity.value))
const monthLabel = computed(() => new Intl.DateTimeFormat('en-PH', { month: 'long', year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(`${month.value}-01T00:00:00+08:00`)))
const selectedDay = computed(() => calendarDays.value.find((day) => day.date === selectedDate.value) || null)
const selectedWindowStats = computed(() => selectedDay.value?.windows?.[selectedWindow.value] || null)
const windowCapacityValidation = computed(() => {
  const booked = (selectedWindowStats.value?.booked || 0) + (selectedWindowStats.value?.unassigned || 0)
  if (!Number.isInteger(Number(windowCapacityDraft.value)) || windowCapacityDraft.value < 1 || windowCapacityDraft.value > 100) return 'Enter a whole number between 1 and 100.'
  if (windowCapacityDraft.value < booked) return `Capacity cannot be below ${booked} booked appointments (including unassigned legacy appointments).`
  return ''
})
watch(selectedWindow, () => { windowCapacityDraft.value = selectedWindowStats.value?.capacity || selectedWindowDefault.value; windowDefaultDraft.value = selectedWindowDefault.value })
const calendarLeadingDays = computed(() => {
  const day = new Date(`${month.value}-01T00:00:00+08:00`).getDay()
  return (day + 6) % 7
})
const blockedDates = computed(() => Object.fromEntries((calendar.value?.blocked_dates || []).filter((item) => item.is_active !== false).map((item) => [item.date || item.blocked_date, item])))
const monthHolidays = computed(() => holidayRows.value.filter((item) => item.type === 'holiday' && item.blocked_date?.slice(0, 7) === month.value))
const weekendChanged = computed(() => weekendDraft.value.block_saturday !== calendar.value?.settings?.block_saturday || weekendDraft.value.block_sunday !== calendar.value?.settings?.block_sunday)
const bookedOn = (date) => calendarDays.value.find((day) => day.date === date)?.booked || 0
const closureBooked = computed(() => bookedOn(closureDate.value))
const calendarSummary = computed(() => {
  const businessDays = calendarDays.value.filter((day) => !isUnavailable(day))
  const fullDays = businessDays.filter((day) => day.booked >= day.capacity).length
  return { businessDays: businessDays.length, booked: businessDays.reduce((total, day) => total + day.booked, 0), fullDays, availableDays: businessDays.length - fullDays }
})

async function refresh() {
  loading.value = true; error.value = ''
  try {
    const [result, later] = await Promise.all([
      api.registrarAppointments({ group: 'today', date: today(), page: 1 }),
      api.registrarAppointments({ group: 'upcoming', page: 1 }),
    ])
    appointments.value = result.data || result
    upcoming.value = [...(later.data || later)].sort(byReleaseDate)
    upcomingTotal.value = later.total ?? upcoming.value.length
  }
  catch (err) { error.value = requestError(err) } finally { loading.value = false }
}
async function verify() {
  if (!/^\d{6}$/.test(code.value)) { error.value = 'Enter exactly 6 digits.'; return }
  verifying.value = true; error.value = ''; message.value = ''
  try {
    const result = await api.verifyCode(code.value)
    if (result.requires_early_release_confirmation) {
      verifiedRequest.value = null
      earlyReleaseCandidate.value = result
      documentReadyConfirmed.value = false
      earlyReleaseError.value = ''
      return
    }
    verifiedRequest.value = result
    message.value = 'Code verified. Complete or cancel this request below.'
    code.value = ''
    await refresh()
  }
  catch (err) { verifiedRequest.value = null; error.value = requestError(err) } finally { verifying.value = false }
}
function closeEarlyRelease() {
  if (verifying.value) return
  earlyReleaseCandidate.value = null
  documentReadyConfirmed.value = false
  earlyReleaseError.value = ''
}
async function confirmEarlyRelease() {
  if (!earlyReleaseCandidate.value || !documentReadyConfirmed.value || verifying.value) return
  verifying.value = true; earlyReleaseError.value = ''
  try {
    const result = await api.verifyCode(code.value, { early_release_confirmed: true, document_ready_confirmed: true })
    if (result.requires_early_release_confirmation) {
      earlyReleaseError.value = 'Early release was not confirmed. Please check the appointment and try again.'
      return
    }
    verifiedRequest.value = result
    message.value = 'Early verification recorded. Complete or cancel this request below.'
    code.value = ''
    earlyReleaseCandidate.value = null
    documentReadyConfirmed.value = false
    await refresh()
  } catch (err) { earlyReleaseError.value = requestError(err) } finally { verifying.value = false }
}
async function finalize(action) {
  if (action === 'cancel' && !cancellationReason.value.trim()) { error.value = 'Enter a cancellation reason.'; return }
  finalizing.value = true; error.value = ''
  try {
    await api.updateRequest(verifiedRequest.value.id, { action, reason: action === 'cancel' ? cancellationReason.value : undefined })
    appointments.value = appointments.value.filter((item) => item.document_request_id !== verifiedRequest.value.id)
    message.value = action === 'complete' ? 'Request completed and moved to History.' : 'Request cancelled and moved to History.'
    verifiedRequest.value = null; cancellationReason.value = ''
    await refresh()
  } catch (err) { error.value = requestError(err) } finally { finalizing.value = false }
}
async function resend(appointment) {
  const request = appointment.document_request
  if (!request || resendingId.value) return
  resendingId.value = request.id; error.value = ''
  try {
    const updated = await api.resendClaimCode(request.id)
    message.value = updated._demo_claim_code
      ? `DEMO ONLY — new claim code: ${updated._demo_claim_code}. No email is sent in offline demo mode.`
      : 'A new claim code was sent to the student.'
  } catch (err) { error.value = requestError(err) } finally { resendingId.value = null }
}
async function loadCalendar() {
  calendarLoading.value = true; calendarError.value = ''
  try {
    const [calendarResult, blockedResult] = await Promise.all([api.registrarCalendar(month.value), api.appointmentBlockedDates()])
    calendar.value = calendarResult
    holidayRows.value = blockedResult
    weekendDraft.value = { ...calendarResult.settings }
    const current = calendarDays.value.find((day) => day.date === selectedDate.value)
    windowDefaultDraft.value = selectedWindowDefault.value
    if (current && !isUnavailable(current)) { capacityDraft.value = current.capacity; windowCapacityDraft.value = current.windows?.[selectedWindow.value]?.capacity || selectedWindowDefault.value }
    else selectFirstEditableDay()
  } catch (err) { calendarError.value = requestError(err) } finally { calendarLoading.value = false }
}
async function saveWeekends() {
  savingSettings.value = true; calendarError.value = ''
  try {
    const response = await api.updateAppointmentAvailabilitySettings(weekendDraft.value)
    calendar.value = { ...calendar.value, settings: response.data }
    message.value = 'Weekend appointment availability updated.'
    selectFirstEditableDay()
  } catch (err) { calendarError.value = requestError(err) } finally { savingSettings.value = false }
}
async function toggleHoliday(holiday) {
  savingBlock.value = true; calendarError.value = ''
  try {
    const response = await api.updateAppointmentBlockedDate(holiday.id, { is_active: !holiday.is_active })
    message.value = response.message || 'Holiday availability updated.'
    await loadCalendar()
  } catch (err) { calendarError.value = requestError(err) } finally { savingBlock.value = false }
}
async function addClosure() {
  if (!closureDate.value || !closureReason.value.trim()) return
  savingBlock.value = true; calendarError.value = ''
  try {
    const response = await api.createAppointmentBlockedDate({
      blocked_date: closureDate.value, type: 'office_closure', reason: closureReason.value.trim(),
    })
    message.value = response.message || 'Date blocked.'
    closureDate.value = ''; closureReason.value = ''
    await loadCalendar()
  } catch (err) { calendarError.value = requestError(err) } finally { savingBlock.value = false }
}
async function reopenDate(block) {
  savingBlock.value = true; calendarError.value = ''
  try {
    const response = await api.updateAppointmentBlockedDate(block.id, { is_active: false })
    message.value = response.message || 'Date reopened.'
    await loadCalendar()
  } catch (err) { calendarError.value = requestError(err) } finally { savingBlock.value = false }
}
function blockedDate(day) { return blockedDates.value[day.date] }
function isWeekend(day) {
  const weekday = new Date(`${day.date}T00:00:00+08:00`).getDay()
  return (weekday === 6 && calendar.value?.settings?.block_saturday) || (weekday === 0 && calendar.value?.settings?.block_sunday)
}
function isUnavailable(day) { return Boolean(blockedDate(day)) || isWeekend(day) }
function dayStatus(day) {
  const blocked = blockedDate(day)
  if (blocked) return blocked.type === 'holiday' ? 'Holiday' : 'Blocked'
  if (isWeekend(day)) return 'Closed'
  if (day.booked >= day.capacity) return 'Full'
  if (day.capacity - day.booked === 1) return 'Nearly full'
  return 'Available'
}
function dayStatusClass(day) { return dayStatus(day).toLowerCase().replaceAll(' ', '-') }
function slotsLeft(day) { return Math.max(0, day.capacity - day.booked) }
function dayAriaLabel(day) {
  const blocked = blockedDate(day)
  if (blocked) return `${formatDate(day.date)}, ${dayStatus(day)}${blocked.reason ? `: ${blocked.reason}` : ''}`
  if (isWeekend(day)) return `${formatDate(day.date)}, closed`
  return `${formatDate(day.date)}, ${day.booked} of ${day.capacity} appointments booked, ${slotsLeft(day)} slots available, ${dayStatus(day)}`
}
function selectDay(day) {
  if (isUnavailable(day)) return
  selectedDate.value = day.date
  capacityDraft.value = day.capacity
  windowCapacityDraft.value = day.windows?.[selectedWindow.value]?.capacity || selectedWindowDefault.value
  calendarError.value = ''
}
function selectFirstEditableDay() {
  const first = calendarDays.value.find((day) => !isUnavailable(day))
  if (first) selectDay(first)
}
function adjustCapacity(amount) {
  if (!selectedDay.value) return
  capacityDraft.value = Math.min(100, Math.max(selectedDay.value.booked || 1, Number(capacityDraft.value) + amount))
}
function resetCapacity() { if (selectedDay.value) capacityDraft.value = defaultCapacity.value }
const capacityValidation = computed(() => {
  if (!selectedDay.value || !Number.isInteger(Number(capacityDraft.value))) return 'Enter a whole-number daily capacity.'
  if (Number(capacityDraft.value) < 1 || Number(capacityDraft.value) > 100) return 'Daily capacity must be between 1 and 100.'
  if (Number(capacityDraft.value) < selectedDay.value.booked) return `Capacity cannot be lower than ${selectedDay.value.booked} because ${selectedDay.value.booked} appointments are already assigned.`
  return ''
})
async function saveCapacity() {
  if (!selectedDay.value || capacityValidation.value) return
  savingCapacity.value = true; calendarError.value = ''
  try {
    const capacity = Number(capacityDraft.value)
    await api.updateDateCapacity(selectedDay.value.date, capacity)
    const updated = { ...selectedDay.value, capacity, has_custom_capacity: capacity !== defaultCapacity.value }
    calendar.value = { ...calendar.value, days: calendarDays.value.map((day) => day.date === updated.date ? updated : day) }
    message.value = capacity === defaultCapacity.value ? `${formatDate(updated.date)} now uses the default capacity of ${defaultCapacity.value}.` : `Capacity for ${formatDate(updated.date)} updated to ${capacity}.`
  } catch (err) { calendarError.value = requestError(err) } finally { savingCapacity.value = false }
}
async function saveWindowCapacity() {
  if (!selectedDay.value || windowCapacityValidation.value) return
  savingWindowCapacity.value = true; calendarError.value = ''
  try {
    const date = selectedDay.value.date, window = selectedWindow.value, capacity = Number(windowCapacityDraft.value)
    await api.updateWindowCapacity(date, window, capacity)
    calendar.value = { ...calendar.value, days: calendarDays.value.map((day) => day.date === date ? { ...day, windows: { ...day.windows, [window]: { ...day.windows?.[window], capacity, has_custom_capacity: true } } } : day) }
    message.value = `${window} capacity for ${formatDate(date)} updated to ${capacity}.`
  } catch (err) { calendarError.value = requestError(err) } finally { savingWindowCapacity.value = false }
}
async function saveWindowDefault() {
  const capacity = Number(windowDefaultDraft.value)
  if (!Number.isInteger(capacity) || capacity < 1 || capacity > 100) return
  savingWindowDefault.value = true; calendarError.value = ''
  try {
    await api.updateWindowDefault(selectedWindow.value, capacity)
    message.value = `${selectedWindow.value} now defaults to ${capacity} appointments per day.`
    await loadCalendar()
  } catch (err) { calendarError.value = requestError(err) } finally { savingWindowDefault.value = false }
}
function changeMonth(offset) {
  const [year, monthNumber] = month.value.split('-').map(Number), next = new Date(year, monthNumber - 1 + offset, 1)
  month.value = `${next.getFullYear()}-${String(next.getMonth() + 1).padStart(2, '0')}`
}
function goToToday() { month.value = today().slice(0, 7); selectedDate.value = today() }
watch(availabilityOpen, async (open) => { if (open) { await nextTick(); await loadCalendar() } })
watch(month, () => { if (availabilityOpen.value) loadCalendar() })
onMounted(refresh)
</script>

<template>
  <div class="ta-page">
  <DocumentRequestPageHeader eyebrow="Registrar Staff" title="Today's Appointments" description="Verify the student's claim code before completing or cancelling a document release.">
    <template #actions><button type="button" class="ta-header-action" @click="openAvailability">Configure availability</button></template>
  </DocumentRequestPageHeader>
  <StatusToast v-model="message" />
  <p v-if="error" class="notice error" role="alert">{{ error }}</p>

  <dl class="ta-stats" aria-label="Release summary">
    <div><dt>Scheduled today</dt><dd>{{ loading ? '—' : appointments.length }}</dd></div>
    <div class="is-good"><dt>Code verified</dt><dd>{{ loading ? '—' : verifiedToday }}</dd></div>
    <div class="is-wait"><dt>Awaiting code</dt><dd>{{ loading ? '—' : appointments.length - verifiedToday }}</dd></div>
    <div><dt>Upcoming</dt><dd>{{ loading ? '—' : upcomingTotal }}</dd></div>
  </dl>

  <div class="ta-workspace">
  <section class="dr-panel verification-panel" :class="{ 'is-verified': verifiedRequest }" aria-labelledby="claim-title">
    <header class="verification-copy"><p class="page-kicker">Release desk</p><h2 id="claim-title">Claim Verification</h2><p>Enter the six-digit code the student received before releasing a document.</p></header>
    <form class="verification-form" @submit.prevent="verify"><input v-model="code" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" aria-label="Six-digit verification code" placeholder="000000" /><button class="verification-submit" :disabled="verifying || !/^\d{6}$/.test(code)">{{ verifying ? 'Verifying…' : 'Verify code' }}</button></form>
    <Transition name="verified-details"><article v-if="verifiedRequest" class="verified-request-details">
      <p class="ta-verified-flag">Code verified</p>
      <dl class="ta-verified-facts">
        <div><dt>Student</dt><dd>{{ studentName(verifiedRequest) }}</dd></div>
        <div><dt>Document</dt><dd>{{ documentName(verifiedRequest) }}</dd></div>
        <div><dt>Reference</dt><dd>{{ verifiedRequest.request_reference }}</dd></div>
        <div><dt>Appointment</dt><dd>{{ formatDate(verifiedRequest.active_appointment?.appointment_date) }}</dd></div>
      </dl>
      <label class="ta-reason">Cancellation reason <small>(only needed to cancel)</small><textarea v-model="cancellationReason" rows="2" placeholder="Why is this release being cancelled?"></textarea></label>
      <div class="ta-verified-actions"><button type="button" class="danger-action" :disabled="finalizing" @click="finalize('cancel')">Cancel request</button><button type="button" class="primary-action" :disabled="finalizing" @click="finalize('complete')">{{ finalizing ? 'Saving…' : 'Complete release' }}</button></div>
    </article></Transition>
  </section>

  <div class="ta-queues">
  <section class="dr-panel appointment-main-table" aria-live="polite" aria-labelledby="today-title">
    <header class="release-queue-header"><div><p class="page-kicker">{{ formatDateWithDay(today()) }}</p><h2 id="today-title">Scheduled Today</h2></div><strong class="work-queue-count" aria-label="Appointments today">{{ appointments.length }}</strong></header>
    <DocumentRequestAppointmentSkeleton v-if="loading" :rows="4" />
    <p v-else-if="!appointments.length" class="empty ta-empty">No approved appointments scheduled today. Approved requests appear here on their release date<template v-if="upcomingTotal">; {{ upcomingTotal }} {{ upcomingTotal === 1 ? 'is' : 'are' }} scheduled for later dates below</template>.</p>
    <TransitionGroup v-else name="appointment-row" tag="div" class="work-queue-list"><article v-for="appointment in appointments" :key="appointment.id" class="release-request-row" :class="{ 'is-verified': appointment.document_request?.code_verified_at }">
      <div class="release-request-schedule"><strong>{{ formatTime(appointment.appointment_time) }}</strong><span>{{ appointment.service_window || 'No window' }}</span></div>
      <div class="release-request-summary"><strong>{{ studentName(appointment) }}</strong><span>{{ appointment.student?.student_number }}</span></div>
      <div class="release-request-document"><small>Document</small><strong>{{ documentName(appointment) }}</strong></div>
      <div class="release-request-actions"><span class="badge" :class="appointment.document_request?.code_verified_at ? 'approved' : appointment.status">{{ appointment.document_request?.code_verified_at ? 'Verified' : formatStatus(appointment.status) }}</span><button v-if="!appointment.document_request?.code_verified_at" type="button" class="secondary-action" :disabled="resendingId === appointment.document_request_id" @click="resend(appointment)">{{ resendingId === appointment.document_request_id ? 'Sending…' : 'Resend Claim Code' }}</button></div>
    </article></TransitionGroup>
  </section>

  <section class="dr-panel appointment-main-table appointment-upcoming" aria-labelledby="upcoming-releases-title">
    <header class="release-queue-header"><div><h2 id="upcoming-releases-title">Upcoming releases</h2><p class="appointment-upcoming-note">Approved requests booked after today, earliest first.</p></div><strong class="work-queue-count" aria-label="Upcoming releases">{{ upcomingTotal }}</strong></header>
    <DocumentRequestAppointmentSkeleton v-if="loading" :rows="2" />
    <p v-else-if="!upcoming.length" class="empty ta-empty">No approved releases are scheduled after today.</p>
    <div v-else class="work-queue-list"><article v-for="appointment in upcoming" :key="appointment.id" class="release-request-row" :class="{ 'is-verified': appointment.document_request?.code_verified_at }">
      <div class="release-request-schedule"><small>{{ formatDate(appointment.appointment_date) }}</small><strong>{{ formatTime(appointment.appointment_time) }}</strong><span>{{ appointment.service_window || 'No window' }}</span></div>
      <div class="release-request-summary"><strong>{{ studentName(appointment) }}</strong><span>{{ appointment.student?.student_number }}</span></div>
      <div class="release-request-document"><small>Document</small><strong>{{ documentName(appointment) }}</strong></div>
      <div class="release-request-actions"><span class="badge" :class="appointment.document_request?.code_verified_at ? 'approved' : appointment.status">{{ appointment.document_request?.code_verified_at ? 'Verified' : formatStatus(appointment.status) }}</span><button v-if="!appointment.document_request?.code_verified_at" type="button" class="secondary-action" :disabled="resendingId === appointment.document_request_id" @click="resend(appointment)">{{ resendingId === appointment.document_request_id ? 'Sending…' : 'Resend Claim Code' }}</button></div>
    </article></div>
    <p v-if="!loading && upcomingTotal > upcoming.length" class="appointment-upcoming-note">Showing the first {{ upcoming.length }} of {{ upcomingTotal }}.</p>
  </section>
  </div>
  </div>

  <DocumentRequestDialog v-if="earlyReleaseCandidate" labelledby="early-release-title" :busy="verifying" :close-on-backdrop="false" @cancel="closeEarlyRelease">
    <div class="early-release-confirmation">
      <p class="page-kicker">Appointment date exception</p>
      <h2 id="early-release-title">Allow release before the appointment?</h2>
      <p class="early-release-warning">This request is booked for <strong>{{ formatDateWithDay(earlyReleaseCandidate.active_appointment?.appointment_date) }}</strong>, not today ({{ formatDateWithDay(today()) }}).</p>
      <dl class="early-release-summary">
        <div><dt>Student</dt><dd>{{ studentName(earlyReleaseCandidate) }}</dd></div>
        <div><dt>Request</dt><dd>{{ earlyReleaseCandidate.request_reference }} · {{ documentName(earlyReleaseCandidate) }}</dd></div>
      </dl>
      <label class="early-release-ready"><input v-model="documentReadyConfirmed" type="checkbox" :disabled="verifying"><span>I confirm the requested document is ready for release today.</span></label>
      <p v-if="earlyReleaseError" class="notice error" role="alert">{{ earlyReleaseError }}</p>
      <div class="early-release-actions"><button type="button" class="secondary-action" :disabled="verifying" @click="closeEarlyRelease">Keep scheduled date</button><button type="button" class="primary-action" :disabled="verifying || !documentReadyConfirmed" @click="confirmEarlyRelease">{{ verifying ? 'Verifying…' : 'Allow early release' }}</button></div>
      <small>Allowing this only verifies the claim code. Use Complete below after handing over the document.</small>
    </div>
  </DocumentRequestDialog>

  <DocumentRequestDialog v-if="availabilityOpen" labelledby="capacity-title" panel-class="capacity-planner-modal" wide :busy="savingCapacity" @cancel="closeAvailability">
    <header class="appointment-details-header"><div><p class="page-kicker">Availability</p><h2 id="capacity-title">Daily Appointment Capacity</h2></div><button class="capacity-close" aria-label="Close daily appointment capacity" @click="closeAvailability">&times;</button></header>
    <div class="appointment-details-body capacity-planner-body">
      <StatusToast v-model="message" />
      <div class="capacity-month-heading"><div><h3>{{ monthLabel }}</h3><p>Choose a day to change its capacity. Default: <strong>{{ defaultCapacity }} appointments per day</strong>.</p></div><nav class="calendar-navigation" aria-label="Calendar navigation"><button type="button" @click="changeMonth(-1)">Previous</button><button type="button" @click="goToToday">Today</button><button type="button" @click="changeMonth(1)">Next</button></nav></div>
      <p v-if="calendarError && calendar" class="capacity-validation" role="alert">{{ calendarError }}</p>

      <div v-if="calendarLoading" class="capacity-state" role="status">Loading appointment availability...</div>
      <div v-else-if="calendarError && !calendar" class="capacity-state capacity-state-error" role="alert"><span>Could not load appointment availability.</span><button type="button" @click="loadCalendar">Retry</button></div>
      <template v-else-if="calendarDays.length">
        <dl class="capacity-summary" aria-label="Monthly appointment capacity summary"><div><dt>Business days</dt><dd>{{ calendarSummary.businessDays }}</dd></div><div><dt>Scheduled</dt><dd>{{ calendarSummary.booked }}</dd></div><div><dt>Full days</dt><dd>{{ calendarSummary.fullDays }}</dd></div><div><dt>Available days</dt><dd>{{ calendarSummary.availableDays }}</dd></div></dl>
        <section class="availability-rules" aria-label="Closed days">
          <div><h3>Closed days</h3><p>Weekends and listed holidays are blocked by default. You can reopen either. National holiday presets cover the rest of 2026 and 2027; add later or local closures as needed.</p></div>
          <div class="availability-weekend-controls"><label><input v-model="weekendDraft.block_saturday" type="checkbox"> Block Saturdays</label><label><input v-model="weekendDraft.block_sunday" type="checkbox"> Block Sundays</label><button type="button" :disabled="savingSettings || !weekendChanged" @click="saveWeekends">{{ savingSettings ? 'Saving…' : 'Save weekends' }}</button></div>
          <div class="availability-holidays"><strong>Holidays in {{ monthLabel }}</strong><p v-if="!monthHolidays.length">No preset holidays this month. Add a closure below if needed.</p><div v-for="holiday in monthHolidays" :key="holiday.id" class="holiday-row"><span>{{ formatDate(holiday.blocked_date) }} · {{ holiday.reason }}<small v-if="!holiday.is_active && bookedOn(holiday.blocked_date)"> · {{ bookedOn(holiday.blocked_date) }} booked; reschedule first</small></span><button type="button" :disabled="savingBlock || (!holiday.is_active && bookedOn(holiday.blocked_date) > 0)" @click="toggleHoliday(holiday)">{{ holiday.is_active ? 'Reopen' : 'Block again' }}</button></div></div>
          <form class="availability-closure-form" @submit.prevent="addClosure"><label>Block another date<input v-model="closureDate" type="date" required></label><label>Reason<input v-model="closureReason" type="text" maxlength="255" placeholder="Office closure or school event" required></label><button type="submit" :disabled="savingBlock || !closureDate || !closureReason.trim() || closureBooked > 0">{{ savingBlock ? 'Saving…' : 'Block date' }}</button></form>
          <p v-if="closureBooked" class="capacity-validation" role="alert">{{ closureBooked }} active {{ closureBooked === 1 ? 'appointment must' : 'appointments must' }} be rescheduled or cancelled before this date can be blocked.</p>
        </section>
        <div class="capacity-workspace">
          <section class="capacity-calendar" aria-label="Appointment capacity calendar"><div class="calendar-weekdays" aria-hidden="true"><span v-for="weekday in ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']" :key="weekday">{{ weekday }}</span></div><div class="capacity-calendar-grid">
            <span v-for="(_, index) in calendarLeadingDays" :key="`blank-${index}`" class="calendar-blank" aria-hidden="true"></span>
            <button v-for="day in calendarDays" :key="day.date" type="button" class="appointment-calendar-day" :class="[dayStatusClass(day), { selected: day.date === selectedDate, today: day.date === today(), 'is-unavailable': isUnavailable(day) }]" :disabled="isUnavailable(day)" :aria-label="dayAriaLabel(day)" @click="selectDay(day)"><span class="calendar-day-number">{{ Number(day.date.slice(-2)) }}</span><template v-if="!isUnavailable(day)"><span class="calendar-booked">{{ day.booked }} / {{ day.capacity }} booked</span><span class="calendar-remaining">{{ slotsLeft(day) }} {{ slotsLeft(day) === 1 ? 'slot' : 'slots' }} left</span><span class="calendar-status">{{ dayStatus(day) }}</span><span class="calendar-progress" aria-hidden="true"><i :style="{ width: `${Math.min(100, (day.booked / day.capacity) * 100)}%` }"></i></span></template><template v-else><span class="calendar-status">{{ dayStatus(day) }}</span><small v-if="blockedDate(day)?.reason">{{ blockedDate(day).reason }}</small></template></button>
          </div></section>

          <aside v-if="selectedDay" class="capacity-editor" aria-labelledby="capacity-editor-title"><header><p class="page-kicker">Selected date</p><h3 id="capacity-editor-title">{{ formatDate(selectedDay.date) }}</h3><span class="capacity-status-badge" :class="dayStatusClass(selectedDay)">{{ dayStatus(selectedDay) }}</span></header><dl class="capacity-editor-stats"><div><dt>Appointments</dt><dd>{{ selectedDay.booked }} booked</dd></div><div><dt>Capacity</dt><dd>{{ selectedDay.capacity }}</dd></div><div><dt>Remaining</dt><dd>{{ slotsLeft(selectedDay) }} slots</dd></div><div><dt>Capacity type</dt><dd>{{ selectedDay.has_custom_capacity ? 'Custom' : 'Default' }}</dd></div></dl><label class="capacity-stepper-label" for="daily-capacity">Daily capacity</label><div class="capacity-stepper"><button type="button" aria-label="Decrease daily capacity" :disabled="savingCapacity || capacityDraft <= selectedDay.booked" @click="adjustCapacity(-1)">-</button><input id="daily-capacity" v-model.number="capacityDraft" type="number" :min="selectedDay.booked" max="100" inputmode="numeric" :aria-describedby="capacityValidation ? 'capacity-validation' : undefined" /><button type="button" aria-label="Increase daily capacity" :disabled="savingCapacity || capacityDraft >= 100" @click="adjustCapacity(1)">+</button></div><p v-if="capacityValidation" id="capacity-validation" class="capacity-validation" role="alert">{{ capacityValidation }}</p><p v-else class="capacity-editor-hint">{{ selectedDay.has_custom_capacity ? `Custom capacity: ${selectedDay.capacity}` : `Uses the default capacity of ${defaultCapacity}` }}</p><footer><button type="button" class="reset-capacity" :disabled="savingCapacity || capacityDraft === defaultCapacity" @click="resetCapacity">Reset to Default</button><button type="button" class="save-capacity" :disabled="savingCapacity || Boolean(capacityValidation) || capacityDraft === selectedDay.capacity" @click="saveCapacity">{{ savingCapacity ? 'Saving...' : 'Save Changes' }}</button></footer></aside>
        </div>
        <section v-if="selectedDay" class="window-capacity-editor" aria-label="Registrar window capacity">
          <div><h3>Capacity by window</h3><p>Set a daily default for the selected window, or override it for {{ formatDate(selectedDay.date) }}. The overall daily limit still applies.</p></div>
          <div class="window-capacity-controls"><label>Window<select v-model="selectedWindow"><option v-for="window in windows" :key="window" :value="window">{{ window }}</option></select></label><label>Daily default<input v-model.number="windowDefaultDraft" type="number" min="1" max="100" inputmode="numeric"></label><button type="button" :disabled="savingWindowDefault || !Number.isInteger(Number(windowDefaultDraft)) || windowDefaultDraft < 1 || windowDefaultDraft > 100 || windowDefaultDraft === selectedWindowDefault" @click="saveWindowDefault">{{ savingWindowDefault ? 'Saving…' : 'Save default' }}</button></div>
          <div class="window-capacity-controls"><label>Selected-date limit<input v-model.number="windowCapacityDraft" type="number" min="1" max="100" inputmode="numeric"></label><button type="button" :disabled="savingWindowCapacity || Boolean(windowCapacityValidation) || windowCapacityDraft === selectedWindowStats?.capacity" @click="saveWindowCapacity">{{ savingWindowCapacity ? 'Saving…' : 'Save date override' }}</button></div>
          <p v-if="selectedWindowStats">{{ selectedWindowStats.booked }} assigned to {{ selectedWindow }}<span v-if="selectedWindowStats.unassigned"> · {{ selectedWindowStats.unassigned }} older appointments have no recorded window</span> · {{ selectedWindowStats.has_custom_capacity ? 'date override' : 'daily default' }} {{ selectedWindowStats.capacity }}</p>
          <p v-if="windowCapacityValidation" class="capacity-validation" role="alert">{{ windowCapacityValidation }}</p>
        </section>
        <div class="capacity-legend" aria-label="Calendar legend"><span><i class="legend-dot available"></i>Available</span><span><i class="legend-dot nearly-full"></i>Nearly full</span><span><i class="legend-dot full"></i>Full</span><span><i class="legend-dot closed"></i>Closed / blocked</span></div>
        <div v-if="calendar.blocked_dates?.some(item => item.type !== 'holiday' && (item.date || item.blocked_date)?.slice(0, 7) === month)" class="availability-custom-blocks"><strong>Other closures this month</strong><div v-for="block in calendar.blocked_dates.filter(item => item.type !== 'holiday' && (item.date || item.blocked_date)?.slice(0, 7) === month)" :key="block.id" class="holiday-row"><span>{{ formatDate(block.date || block.blocked_date) }} · {{ block.reason }}</span><button type="button" :disabled="savingBlock" @click="reopenDate(block)">Reopen</button></div></div>
      </template>
      <div v-else class="capacity-state">No appointment availability data for this month.</div>
    </div>
  </DocumentRequestDialog>
  </div>
</template>

<style scoped src="./documentRequest.css"></style>
<style scoped>
.early-release-confirmation{display:grid;gap:16px;padding:24px;max-width:560px;color:var(--text-primary,#193e29)}.early-release-confirmation .page-kicker,.early-release-confirmation h2,.early-release-confirmation p{margin:0}.early-release-confirmation h2{font-size:1.35rem;line-height:1.25}.early-release-warning{background:#fff8e9;border-left:3px solid #b78923;line-height:1.5;padding:12px 14px}.early-release-summary{display:grid;gap:8px;margin:0}.early-release-summary div{display:grid;gap:3px}.early-release-summary dt{color:var(--color-muted);font-size:.7rem;font-weight:800;text-transform:uppercase}.early-release-summary dd{margin:0;font-weight:700}.early-release-ready{align-items:flex-start;display:flex;gap:10px;line-height:1.4}.early-release-ready input{flex:none;margin-top:3px}.early-release-actions{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end}.early-release-actions button{min-height:40px}.early-release-confirmation small{color:var(--color-muted);line-height:1.4}
.window-capacity-editor{background:var(--bg-surface,#fff);border:1px solid #d5e1d7;border-radius:8px;display:grid;gap:12px;padding:16px}.window-capacity-editor h3{font-size:1rem;margin:0 0 4px}.window-capacity-editor p{color:var(--color-muted);font-size:.78rem;margin:0}.window-capacity-controls{align-items:end;display:flex;flex-wrap:wrap;gap:10px}.window-capacity-controls label{display:grid;flex:1 1 140px;font-size:.75rem;font-weight:800;gap:5px}.window-capacity-controls select,.window-capacity-controls input{background:var(--bg-surface,#fff);border:1px solid #bdcdbf;border-radius:6px;color:var(--text-primary,#193e29);font:inherit;min-height:38px;padding:6px 9px}.window-capacity-controls button{background:var(--color-dartmouth-green);border:0;border-radius:6px;color:#fff;cursor:pointer;font:inherit;font-size:.78rem;font-weight:800;min-height:38px;padding:8px 14px}.window-capacity-controls button:disabled{opacity:.5;cursor:not-allowed}
.verification-panel{transition:border-color .22s ease,background-color .22s ease}.verification-panel.is-verified{border-color:rgba(38,166,91,.65)}
.verified-details-enter-active,.verified-details-leave-active{transition:opacity .24s ease,transform .24s ease}.verified-details-enter-from,.verified-details-leave-to{opacity:0;transform:translateY(8px)}
.appointment-row-enter-active,.appointment-row-leave-active{transition:opacity .28s ease,transform .28s ease}.appointment-row-leave-to{opacity:0;transform:translateY(-6px)}.modal-enter-active,.modal-leave-active{transition:opacity .2s ease}.modal-enter-from,.modal-leave-to{opacity:0}
.capacity-planner-modal{max-width:1120px}.capacity-close{align-items:center;background:#edf3ef;border:1px solid #d5dfd8;border-radius:50%;color:#405047;cursor:pointer;display:inline-flex;font-size:1.35rem;height:36px;justify-content:center;line-height:1;padding:0;width:36px}.capacity-close:focus-visible,.capacity-close:hover{border-color:var(--color-dark-spring-green);outline:2px solid rgb(0 111 60 / 18%);outline-offset:2px}.capacity-planner-body{display:grid;gap:18px}.capacity-month-heading{align-items:center;display:flex;gap:16px;justify-content:space-between}.capacity-month-heading h3,.capacity-editor h3{color:#193e29;font-size:1.05rem;margin:0}.capacity-month-heading p{color:var(--color-muted);font-size:.82rem;margin:5px 0 0}.calendar-navigation{display:flex;gap:7px}.calendar-navigation button,.capacity-state button{background:#fff;border:1px solid #cfdcd2;border-radius:6px;color:#245238;cursor:pointer;font:inherit;font-size:.78rem;font-weight:800;min-height:34px;padding:6px 10px}.calendar-navigation button:hover,.calendar-navigation button:focus-visible,.capacity-state button:hover,.capacity-state button:focus-visible{background:#f1f7f2;border-color:var(--color-dark-spring-green);outline:none}.capacity-summary{display:grid;gap:8px;grid-template-columns:repeat(4,minmax(0,1fr));margin:0}.capacity-summary div{background:#f5f8f5;border-left:3px solid #d9e8dd;min-width:0;padding:9px 11px}.capacity-summary dt,.capacity-editor-stats dt{color:var(--color-muted);font-size:.65rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase}.capacity-summary dd,.capacity-editor-stats dd{color:#193e29;font-size:.94rem;font-weight:800;margin:4px 0 0}.capacity-workspace{align-items:start;display:grid;gap:18px;grid-template-columns:minmax(0,1fr) 270px}.capacity-calendar{min-width:0}.calendar-weekdays,.capacity-calendar-grid{display:grid;grid-template-columns:repeat(7,minmax(90px,1fr))}.calendar-weekdays{gap:5px;margin-bottom:5px}.calendar-weekdays span{color:var(--color-muted);font-size:.68rem;font-weight:800;padding:0 4px;text-align:left;text-transform:uppercase}.capacity-calendar-grid{background:#e0e8e2;border:1px solid #d4dfd6;gap:1px;overflow:auto}.calendar-blank{background:#f7f9f7;min-height:132px}.appointment-calendar-day{align-items:flex-start;background:#fff;border:0;border-left:3px solid #c4dfcb;color:#264533;cursor:pointer;display:flex;flex-direction:column;min-height:132px;padding:10px;text-align:left;transition:background-color .18s ease,box-shadow .18s ease,transform .18s ease}.appointment-calendar-day:hover:not(:disabled){background:#f7fbf7;transform:translateY(-1px)}.appointment-calendar-day:focus-visible{box-shadow:inset 0 0 0 3px var(--color-naples-yellow);outline:none;position:relative;z-index:1}.appointment-calendar-day.selected{box-shadow:inset 0 0 0 2px var(--color-dartmouth-green);position:relative;z-index:1}.appointment-calendar-day.today .calendar-day-number{background:var(--color-dartmouth-green);border-radius:50%;color:#fff;height:25px;line-height:25px;text-align:center;width:25px}.calendar-day-number{color:#173c27;font-size:.91rem;font-weight:900}.calendar-booked{font-size:.75rem;font-weight:800;margin-top:11px}.calendar-remaining{color:#536259;font-size:.7rem;margin-top:2px}.calendar-status{font-size:.67rem;font-weight:900;margin-top:auto;text-transform:uppercase}.calendar-progress{background:#dfe8e1;border-radius:4px;height:4px;margin-top:7px;overflow:hidden;width:100%}.calendar-progress i{background:#31965b;display:block;height:100%}.appointment-calendar-day.nearly-full{border-left-color:#d1a227}.appointment-calendar-day.nearly-full .calendar-progress i{background:#d1a227}.appointment-calendar-day.full{background:#fff7f5;border-left-color:#bf5648}.appointment-calendar-day.full .calendar-status{color:#9f3f34}.appointment-calendar-day.full .calendar-progress i{background:#bf5648}.appointment-calendar-day.is-unavailable{background:#f3f5f3;border-left-color:#97a39b;color:#607067;cursor:not-allowed}.appointment-calendar-day.is-unavailable small{font-size:.67rem;line-height:1.25;margin-top:4px}.capacity-editor{background:#f8fbf9;border:1px solid #d5e1d7;border-radius:8px;box-shadow:0 4px 14px rgb(19 60 39 / 8%);padding:16px}.capacity-editor header{border-bottom:1px solid #dce6de;padding-bottom:12px}.capacity-status-badge{border-radius:999px;display:inline-block;font-size:.66rem;font-weight:900;margin-top:9px;padding:4px 7px;text-transform:uppercase}.capacity-status-badge.available{background:#e8f5ec;color:#176c3a}.capacity-status-badge.nearly-full{background:#fff5d8;color:#795c06}.capacity-status-badge.full{background:#fff0ed;color:#9f3f34}.capacity-editor-stats{display:grid;gap:8px;grid-template-columns:repeat(2,minmax(0,1fr));margin:14px 0}.capacity-editor-stats div{background:#fff;border-left:2px solid #d9e8dd;padding:8px}.capacity-editor-stats dd{font-size:.78rem}.capacity-stepper-label{color:#264533;display:block;font-size:.78rem;font-weight:800;margin-bottom:7px}.capacity-stepper{display:grid;grid-template-columns:38px minmax(0,1fr) 38px}.capacity-stepper button,.capacity-stepper input{border:1px solid #bdcdbf;min-height:38px}.capacity-stepper button{background:#edf3ef;color:#245238;cursor:pointer;font-size:1.1rem;font-weight:800}.capacity-stepper button:disabled{cursor:not-allowed;opacity:.45}.capacity-stepper input{border-left:0;border-right:0;color:#193e29;font:inherit;font-weight:800;min-width:0;text-align:center}.capacity-stepper input:focus-visible{outline:2px solid rgb(0 111 60 / 25%);outline-offset:-2px}.capacity-editor-hint,.capacity-validation{font-size:.72rem;line-height:1.4;margin:9px 0}.capacity-editor-hint{color:var(--color-muted)}.capacity-validation{color:#9f3f34}.capacity-editor footer{display:grid;gap:8px;grid-template-columns:1fr 1fr;margin-top:16px}.capacity-editor footer button{border-radius:6px;cursor:pointer;font:inherit;font-size:.75rem;font-weight:800;min-height:37px;padding:7px}.reset-capacity{background:#fff;border:1px solid #c5d1c7;color:#385448}.save-capacity{background:var(--color-dartmouth-green);border:1px solid var(--color-dartmouth-green);color:#fff}.capacity-editor footer button:disabled{cursor:not-allowed;opacity:.5}.capacity-legend{display:flex;flex-wrap:wrap;gap:13px}.capacity-legend span{align-items:center;color:#536259;display:inline-flex;font-size:.71rem;font-weight:700;gap:5px}.legend-dot{border-radius:50%;height:8px;width:8px}.legend-dot.available{background:#31965b}.legend-dot.nearly-full{background:#d1a227}.legend-dot.full{background:#bf5648}.legend-dot.closed{background:#97a39b}.capacity-state{align-items:center;background:#f5f8f5;border:1px dashed #cbd9ce;color:#536259;display:flex;font-size:.84rem;gap:12px;justify-content:center;min-height:180px;padding:18px;text-align:center}.capacity-state-error{color:#9f3f34}
@media(max-width:800px){.capacity-workspace{grid-template-columns:1fr}.capacity-editor{position:relative}.capacity-calendar-grid{max-width:100%;overflow-x:auto}.calendar-weekdays,.capacity-calendar-grid{grid-template-columns:repeat(7,minmax(88px,1fr))}}@media(max-width:560px){.capacity-month-heading{align-items:flex-start;flex-direction:column}.capacity-summary{grid-template-columns:repeat(2,minmax(0,1fr))}.capacity-calendar{overflow-x:auto}.calendar-weekdays,.capacity-calendar-grid{min-width:630px}.capacity-editor footer{grid-template-columns:1fr}.appointment-calendar-day,.calendar-blank{min-height:118px}}
@media(prefers-reduced-motion:reduce){*{transition-duration:.01ms!important;scroll-behavior:auto!important}}
</style>

<style scoped>
.capacity-planner-modal { background: var(--bg-surface); color: var(--text-primary); width: min(1120px, 100%); }
.capacity-close,
.calendar-navigation button,
.capacity-state button,
.capacity-stepper button,
.reset-capacity { background: var(--bg-surface-alt); border-color: var(--border-color); color: var(--text-secondary); }
.capacity-close:hover,
.capacity-close:focus-visible,
.calendar-navigation button:hover,
.calendar-navigation button:focus-visible,
.capacity-state button:hover,
.capacity-state button:focus-visible { background: var(--bg-hover); border-color: var(--accent); }
.capacity-month-heading h3,
.capacity-editor h3,
.capacity-summary dd,
.capacity-editor-stats dd,
.calendar-day-number,
.capacity-stepper-label { color: var(--text-primary); }
.capacity-summary div,
.capacity-editor-stats div,
.calendar-blank,
.capacity-state { background: var(--bg-surface-alt); border-color: var(--border-color); }
.capacity-calendar-grid { background: var(--border-color); border-color: var(--border-color); }
.appointment-calendar-day { background: var(--bg-surface); border-left-color: color-mix(in srgb, var(--success) 48%, var(--border-color)); color: var(--text-secondary); }
.appointment-calendar-day:hover:not(:disabled) { background: var(--bg-hover); }
.appointment-calendar-day.full { background: var(--danger-bg); border-left-color: var(--danger); }
.appointment-calendar-day.full .calendar-status,
.capacity-validation,
.capacity-state-error { color: var(--danger); }
.appointment-calendar-day.is-unavailable { background: var(--bg-surface-alt); border-left-color: var(--border-color); color: var(--text-muted); }
.calendar-remaining,
.capacity-legend span { color: var(--text-muted); }
.capacity-editor { background: var(--bg-surface-alt); border-color: var(--border-color); box-shadow: var(--shadow-soft); }
.capacity-editor header { border-color: var(--border-color); }
.capacity-stepper button,
.capacity-stepper input { border-color: var(--border-color); }
.capacity-stepper input { background: var(--bg-input); color: var(--text-primary); }
.save-capacity { background: var(--accent); border-color: var(--accent); color: var(--text-on-accent); }
.capacity-status-badge.available { background: var(--success-bg); color: var(--success); }
.capacity-status-badge.nearly-full { background: var(--warning-bg); color: var(--warning); }
.capacity-status-badge.full { background: var(--danger-bg); color: var(--danger); }
.appointment-heading-actions { align-items: center; display: flex; gap: 10px; }
.availability-rules, .availability-custom-blocks { background: var(--bg-surface-alt); border: 1px solid var(--border-color); border-radius: 10px; display: grid; gap: 12px; padding: 15px; }
.availability-rules h3, .availability-rules p { margin: 0; }
.availability-rules h3 { color: var(--text-primary); font-size: 1rem; }
.availability-rules p { color: var(--text-muted); font-size: .8rem; }
.availability-weekend-controls { align-items: center; display: flex; flex-wrap: wrap; gap: 12px; }
.availability-weekend-controls label { align-items: center; display: inline-flex; gap: 6px; }
.availability-weekend-controls input { accent-color: var(--accent); }
.availability-rules button, .availability-custom-blocks button { background: var(--bg-surface); border: 1px solid var(--border-color); border-radius: 7px; color: var(--text-primary); cursor: pointer; font: inherit; font-size: .78rem; font-weight: 700; min-height: 34px; padding: 6px 10px; }
.availability-rules button:disabled, .availability-custom-blocks button:disabled { cursor: not-allowed; opacity: .5; }
.availability-holidays, .availability-custom-blocks { display: grid; gap: 8px; }
.availability-holidays > strong, .availability-custom-blocks > strong { font-size: .8rem; }
.holiday-row { align-items: center; border-top: 1px solid var(--border-color); display: flex; gap: 10px; justify-content: space-between; padding-top: 7px; }
.holiday-row span { font-size: .8rem; }
.availability-closure-form { align-items: end; display: grid; gap: 10px; grid-template-columns: 180px minmax(0, 1fr) auto; }
.availability-closure-form label { display: grid; font-size: .76rem; font-weight: 700; gap: 5px; }
.availability-closure-form input { background: var(--bg-input); border: 1px solid var(--border-color); border-radius: 7px; color: var(--text-primary); font: inherit; min-height: 36px; padding: 6px 9px; }
@media(max-width: 640px) { .availability-closure-form { grid-template-columns: 1fr; } .appointment-heading-actions { flex-wrap: wrap; justify-content: flex-end; } }
.appointment-upcoming{margin-top:16px}.appointment-upcoming-note{margin:4px 0 0;color:var(--text-secondary);font-size:.84rem}
</style>

<style scoped>
/* Today's Appointments layout. Sized from the content area (container queries), not the window,
   so it never spills past the edge when the desktop app is narrowed beside the sidebar. */
.ta-page{container-type:inline-size;display:grid;gap:16px;min-width:0}
.ta-page > *{min-width:0}
.ta-page .dr-panel{margin:0;max-width:100%;min-width:0}
.ta-header-action{background:var(--surface-1);border:1px solid var(--border-strong);border-radius:8px;color:var(--text-primary);cursor:pointer;font:inherit;font-size:.82rem;font-weight:700;min-height:38px;padding:8px 14px;white-space:nowrap}
.ta-header-action:hover{background:var(--bg-hover);border-color:var(--accent)}
.ta-header-action:focus-visible{outline:3px solid color-mix(in srgb,var(--accent) 36%,transparent);outline-offset:2px}

.ta-stats{display:grid;gap:10px;grid-template-columns:repeat(4,minmax(0,1fr));margin:0}
.ta-stats div{background:var(--surface-1);border:1px solid var(--border-color);border-left:3px solid var(--border-strong);border-radius:10px;min-width:0;padding:11px 14px}
.ta-stats .is-good{border-left-color:var(--success)}
.ta-stats .is-wait{border-left-color:var(--warning)}
.ta-stats dt{color:var(--text-muted);font-size:.68rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
.ta-stats dd{color:var(--text-primary);font-size:1.45rem;font-variant-numeric:tabular-nums;font-weight:800;line-height:1.15;margin:4px 0 0}

.ta-workspace{align-items:start;display:grid;gap:16px;grid-template-columns:minmax(0,1fr)}
.ta-queues{display:grid;gap:16px;min-width:0}
.ta-page .appointment-upcoming{margin-top:0}

/* Claim verification card */
.ta-page .verification-panel{align-items:stretch;display:grid;gap:14px;grid-template-columns:minmax(0,1fr);padding:18px}
.ta-page .verification-copy h2{font-size:1.1rem}
.ta-page .verification-form{display:grid;gap:10px;grid-template-columns:minmax(0,1fr) auto}
.ta-page .verification-form input{border:1px solid var(--border-strong);border-radius:8px;color:var(--text-primary);font:inherit;font-size:1.25rem;font-weight:800;letter-spacing:.32em;min-height:46px;min-width:0;padding:8px 12px;text-align:center;width:100%}
.ta-page .verification-form input::placeholder{color:var(--text-muted);opacity:.45}
.ta-page .verification-form input:focus-visible{border-color:var(--accent);outline:3px solid color-mix(in srgb,var(--accent) 24%,transparent)}
.ta-page .dr-panel .verification-submit{border-radius:8px;min-height:46px;white-space:nowrap}
.ta-page .verified-request-details{border-top:1px solid var(--border-color);display:grid;gap:12px;padding-top:14px}
.ta-verified-flag{color:var(--success);font-size:.72rem;font-weight:800;letter-spacing:.05em;margin:0;text-transform:uppercase}
.ta-verified-facts{display:grid;gap:8px;grid-template-columns:repeat(2,minmax(0,1fr));margin:0}
.ta-verified-facts div{background:var(--surface-2);border-radius:8px;min-width:0;padding:8px 10px}
.ta-verified-facts dt{color:var(--text-muted);font-size:.66rem;font-weight:800;text-transform:uppercase}
.ta-verified-facts dd{color:var(--text-primary);font-size:.84rem;font-weight:700;margin:3px 0 0;overflow-wrap:anywhere}
.ta-page .ta-reason{color:var(--text-secondary);display:grid;font-size:.78rem;font-weight:700;gap:6px}
.ta-reason small{color:var(--text-muted);font-weight:500}
.ta-reason textarea{background:var(--bg-input);border:1px solid var(--border-color);border-radius:8px;color:var(--text-primary);font:inherit;min-height:60px;padding:8px 10px;resize:vertical;width:100%}
.ta-verified-actions{display:grid;gap:8px;grid-template-columns:minmax(0,1fr) minmax(0,1.4fr)}
.ta-page .dr-panel .ta-verified-actions button{border-radius:8px;min-height:42px}
.ta-page .dr-panel .ta-verified-actions .danger-action{background:var(--danger-bg);border:1px solid color-mix(in srgb,var(--danger) 40%,var(--border-color));color:var(--danger)}
.ta-page .dr-panel .ta-verified-actions .primary-action{background:var(--accent);color:var(--text-on-accent)}

/* Queue panels and rows */
.ta-page .appointment-main-table{min-height:0;padding:18px}
.ta-page .release-queue-header{align-items:center;background:transparent;margin:0}
.ta-page .release-queue-header h2{font-size:1.05rem;margin:2px 0 0}
.ta-page .appointment-main-table .work-queue-list{border-top:0;display:grid;gap:8px;margin:0;padding:12px 0 0}
.ta-page .release-request-row{align-items:center;border-bottom-width:1px;display:grid;gap:14px;grid-template-columns:96px minmax(0,1.2fr) minmax(0,1fr) auto;min-height:0;padding:12px 14px}
.ta-page .release-request-row.is-verified{border-left-color:var(--success)}
.ta-page .release-request-schedule{border-right:1px solid var(--border-color);gap:2px;padding-right:12px}
.ta-page .release-request-schedule > strong{font-size:.98rem;font-variant-numeric:tabular-nums}
.ta-page .release-request-schedule > small{color:var(--text-secondary);font-size:.7rem;font-weight:700}
.ta-page .release-request-summary{gap:2px}
.ta-page .release-request-actions{align-items:center;display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;min-width:0}
.ta-page .release-request-actions .badge{margin:0}
.ta-page .dr-panel .release-request-actions .secondary-action{border-radius:8px;font-size:.78rem;min-height:34px;padding:6px 11px}
.ta-page .ta-empty{background:var(--surface-2);border:1px dashed var(--border-strong);border-radius:10px;line-height:1.5;margin:12px 0 0;padding:16px}

/* Wide: verification card beside the queues. */
@container (min-width: 1040px){
  .ta-workspace{grid-template-columns:340px minmax(0,1fr)}
  .ta-page .verification-panel{position:sticky;top:12px}
  .ta-page .verification-form{grid-template-columns:minmax(0,1fr)}
}
/* Medium: rows drop the document into a second line. */
@container (max-width: 760px){
  .ta-page .release-request-row{grid-template-columns:88px minmax(0,1fr)}
  .ta-page .release-request-document,.ta-page .release-request-actions{grid-column:2}
  .ta-page .release-request-actions{justify-content:flex-start}
  .ta-stats{grid-template-columns:repeat(2,minmax(0,1fr))}
}
/* Narrow: everything stacks. */
@container (max-width: 460px){
  .ta-page .release-request-row{grid-template-columns:minmax(0,1fr)}
  .ta-page .release-request-document,.ta-page .release-request-actions{grid-column:1}
  .ta-page .release-request-schedule{border-bottom:1px solid var(--border-color);border-right:0;padding:0 0 8px}
  .ta-page .verification-form,.ta-verified-facts,.ta-verified-actions{grid-template-columns:minmax(0,1fr)}
}
</style>
