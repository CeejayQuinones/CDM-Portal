<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import PaginationControls from '../../components/PaginationControls.vue'
import CdmButton from '../../design-system/CdmButton.vue'
import DocumentRequestDialog from './DocumentRequestDialog.vue'
import DocumentRequestStatusBadge from './DocumentRequestStatusBadge.vue'
import { documentRequestService as api } from './documentRequestService'
import { groupStudentSubmissions } from './documentRequestWorkspace'

const emit = defineEmits(['process', 'retrieval-change'])
const route = useRoute()
const queryValue = (value) => Array.isArray(value) ? value[0] : value
const positiveId = (value) => { const id = Number(queryValue(value)); return Number.isInteger(id) && id > 0 ? id : null }
const students = ref([])
const search = ref(String(queryValue(route.query.student_search) || ''))
const status = ref(['pending', 'approved'].includes(queryValue(route.query.student_status)) ? queryValue(route.query.student_status) : '')
const page = ref(positiveId(route.query.student_page) || 1)
const lastPage = ref(1)
const total = ref(0)
const loading = ref(false)
const listError = ref('')
const message = ref('')
const selectedStudentId = ref(null)
const detail = ref(null)
const detailLoading = ref(false)
const detailError = ref('')
const detailPage = ref(1)
const sameLocation = ref(null)
const locationLoading = ref(false)
const locationError = ref('')
const locationPage = ref(1)
const backStack = ref([])
const selectedIds = ref([])
const rejectionReason = ref('')
const rejecting = ref(false)
const retrievalBusy = ref(false)
const detailHeading = ref(null)
const listHeading = ref(null)
const neighborsSection = ref(null)
// Bulk actions on ticked pending requests: '' (choose), 'approve' or 'reject'.
const bulkMode = ref('')
const releaseDate = ref('')
const releaseWindow = ref('')
const approvalPlan = ref(null)
const planning = ref(false)
const approving = ref(false)
const approvalProgress = ref(0)
const MAX_SELECTION = 20
let searchTimer
let listSequence = 0
let detailSequence = 0
let locationSequence = 0

const submissions = computed(() => groupStudentSubmissions(detail.value?.requests?.data || []))
const activeTask = computed(() => detail.value?.retrieval_task || null)
const location = computed(() => detail.value?.student?.physical_record_location?.cabinet_slot || null)
const retrievalRequestIds = computed(() => new Set(detail.value?.retrieval_request_ids || []))
const studentName = (student) => [student?.user?.profile?.first_name, student?.user?.profile?.last_name].filter(Boolean).join(' ') || 'Student record'
const activeCount = (student) => student?.active_requests_count ?? detail.value?.requests?.total ?? 0
const requestDate = (value) => value ? new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(value)) : 'Date unavailable'
const requestError = (error, fallback) => error.response?.data?.message || fallback
const pendingCount = computed(() => (detail.value?.requests?.data || []).filter((item) => item.status === 'pending').length)
const folderTaskLabel = computed(() => !activeTask.value ? 'No folder retrieval needed' : activeTask.value.status === 'awaiting' ? 'Folder awaiting retrieval' : 'Folder retrieved')

async function loadStudents(resetPage = false) {
  clearTimeout(searchTimer)
  if (resetPage) page.value = 1
  const sequence = ++listSequence
  loading.value = true
  listError.value = ''
  try {
    const result = await api.registrarRequestStudents({ search: search.value || undefined, status: status.value || undefined, page: page.value })
    if (sequence !== listSequence) return
    students.value = result.data
    page.value = result.current_page
    lastPage.value = result.last_page
    total.value = result.total
  } catch (error) {
    if (sequence === listSequence) listError.value = requestError(error, 'Student requests could not be loaded.')
  } finally {
    if (sequence === listSequence) loading.value = false
  }
}

async function loadDetail(nextPage = detailPage.value) {
  if (!selectedStudentId.value) return
  detailPage.value = nextPage
  const id = selectedStudentId.value
  const sequence = ++detailSequence
  detailLoading.value = true
  detailError.value = ''
  try {
    const result = await api.registrarRequestStudent(id, { page: nextPage })
    if (sequence !== detailSequence || id !== selectedStudentId.value) return
    detail.value = result
    selectedIds.value = []
    await nextTick()
    detailHeading.value?.focus()
  } catch (error) {
    if (sequence === detailSequence) detailError.value = requestError(error, 'Student request details could not be loaded.')
  } finally {
    if (sequence === detailSequence) detailLoading.value = false
  }
}

async function openStudent(id) {
  if (id === selectedStudentId.value) return
  if (selectedStudentId.value && detail.value) {
    backStack.value.push({ id: selectedStudentId.value, detail: detail.value, detailPage: detailPage.value, sameLocation: sameLocation.value, locationPage: locationPage.value })
  }
  selectedStudentId.value = id
  detail.value = null
  message.value = ''
  bulkMode.value = ''
  detailPage.value = 1
  sameLocation.value = null
  locationPage.value = 1
  locationError.value = ''
  locationSequence++
  selectedIds.value = []
  await loadDetail(1)
}

async function closeStudent() {
  const id = selectedStudentId.value
  selectedStudentId.value = null
  detail.value = null
  backStack.value = []
  detailSequence++
  locationSequence++
  await nextTick()
  const trigger = document.getElementById(`student-request-${id}`)
  if (trigger) trigger.focus()
  else listHeading.value?.focus()
}

async function goBack() {
  const previous = backStack.value.pop()
  if (!previous) return closeStudent()
  selectedStudentId.value = previous.id
  detail.value = previous.detail
  detailPage.value = previous.detailPage
  sameLocation.value = previous.sameLocation
  locationPage.value = previous.locationPage
  detailError.value = ''
  locationError.value = ''
  detailSequence++
  locationSequence++
  selectedIds.value = []
  await nextTick()
  detailHeading.value?.focus()
}

async function findSameLocation(nextPage = 1) {
  if (!selectedStudentId.value || !location.value?.cabinet?.cabinet_code || !location.value?.slot_code) return
  const id = selectedStudentId.value
  const sequence = ++locationSequence
  locationPage.value = nextPage
  locationLoading.value = true
  locationError.value = ''
  try {
    const result = await api.sameLocationRequests(id, { page: nextPage })
    if (sequence === locationSequence && id === selectedStudentId.value) {
      sameLocation.value = result
      locationLoading.value = false
      await nextTick()
      const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
      neighborsSection.value?.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' })
      neighborsSection.value?.querySelector('h3')?.focus({ preventScroll: true })
    }
  } catch (error) {
    if (sequence === locationSequence) locationError.value = requestError(error, 'Requests in this location could not be loaded.')
  } finally {
    if (sequence === locationSequence) locationLoading.value = false
  }
}

async function rejectSelected() {
  if (rejecting.value || !selectedIds.value.length || !rejectionReason.value.trim()) return
  if (!window.confirm(`Reject ${selectedIds.value.length} selected pending requests? This cannot be undone.`)) return
  rejecting.value = true
  detailError.value = ''
  try {
    await api.bulkRejectRequests({ request_ids: selectedIds.value, reason: rejectionReason.value.trim() })
    message.value = `${selectedIds.value.length} pending requests rejected.`
    rejectionReason.value = ''
    selectedIds.value = []
    await Promise.all([loadStudents(), loadDetail(detailPage.value)])
    sameLocation.value = null
  } catch (error) {
    detailError.value = requestError(error, 'Selected requests could not be rejected.')
  } finally {
    rejecting.value = false
  }
}

async function transitionFolder(action) {
  if (!activeTask.value || retrievalBusy.value) return
  if (!window.confirm(`Confirm ${action === 'retrieve' ? 'retrieval' : 'return'} of this physical folder? The action is audited.`)) return
  retrievalBusy.value = true
  detailError.value = ''
  try {
    await api.updateRetrievalTask(activeTask.value.id, action)
    message.value = action === 'retrieve' ? 'Physical folder marked retrieved.' : 'Physical folder marked returned.'
    await loadDetail(detailPage.value)
    emit('retrieval-change')
  } catch (error) {
    detailError.value = requestError(error, 'Physical folder status could not be updated.')
  } finally {
    retrievalBusy.value = false
  }
}

const manilaToday = () => new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })
const pendingOnPage = computed(() => (detail.value?.requests?.data || []).filter((item) => item.status === 'pending').map((item) => item.id))
const requestLabel = (item) => `${item.document_type?.document_name || 'Document request'} (${item.request_reference || `#${item.id}`})`
const needsWindowChoice = computed(() => (approvalPlan.value?.unresolved.length || 0) > 0)
const releaseDateLabel = computed(() => releaseDate.value ? new Intl.DateTimeFormat('en-PH', { month: 'long', day: 'numeric', year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(`${releaseDate.value}T12:00:00+08:00`)) : '')

function selectAllPending() { selectedIds.value = pendingOnPage.value.slice(0, MAX_SELECTION) }
function clearSelection() { selectedIds.value = []; bulkMode.value = '' }

// Work out each request's service window the way the single Process dialog does:
// keep a valid existing booking, use the only option, otherwise ask once for a window all of them accept.
async function startApprove() {
  bulkMode.value = 'approve'
  planning.value = true
  approvalPlan.value = null
  releaseWindow.value = ''
  if (!releaseDate.value || releaseDate.value < manilaToday()) releaseDate.value = manilaToday()
  detailError.value = ''
  try {
    const details = await Promise.all(selectedIds.value.map((id) => api.registrarRequest(id)))
    const plan = { fixed: {}, unresolved: [], choices: [], blocked: [] }
    for (const request of details) {
      const options = request.appointment_window_options || []
      const existing = request.appointments?.find((appointment) => ['pending', 'confirmed'].includes(appointment.status))?.service_window
      if (!options.length) plan.blocked.push(requestLabel(request))
      else if (options.includes(existing)) plan.fixed[request.id] = existing
      else if (options.length === 1) plan.fixed[request.id] = options[0]
      else plan.unresolved.push(request)
    }
    plan.choices = plan.unresolved.reduce((common, request) => common.filter((window) => request.appointment_window_options.includes(window)), plan.unresolved[0]?.appointment_window_options || [])
    if (plan.choices.length === 1) releaseWindow.value = plan.choices[0]
    approvalPlan.value = plan
  } catch (error) {
    detailError.value = requestError(error, 'The selected requests could not be prepared for approval.')
    bulkMode.value = ''
  } finally {
    planning.value = false
  }
}

const canApprove = computed(() => {
  const plan = approvalPlan.value
  if (!plan || approving.value || plan.blocked.length || !releaseDate.value || releaseDate.value < manilaToday()) return false
  return !needsWindowChoice.value || (plan.choices.includes(releaseWindow.value))
})

async function approveSelectedRequests() {
  if (!canApprove.value) return
  const ids = [...selectedIds.value]
  if (!window.confirm(`Approve ${ids.length} ${ids.length === 1 ? 'request' : 'requests'} for release on ${releaseDateLabel.value}? Each student receives a claim code by email.`)) return
  approving.value = true
  approvalProgress.value = 0
  detailError.value = ''
  message.value = ''
  const failures = []
  // One at a time: the server locks each date's capacity, so parallel bookings would only race.
  for (const id of ids) {
    const item = detail.value?.requests?.data?.find((request) => request.id === id) || { id }
    try {
      await api.assignAppointment(id, { appointment_date: releaseDate.value, service_window: approvalPlan.value.fixed[id] || releaseWindow.value })
      await api.updateRequest(id, { action: 'approve', reason: null })
    } catch (error) {
      failures.push(`${requestLabel(item)}: ${requestError(error, 'could not be approved')}`)
    }
    approvalProgress.value += 1
  }
  const approved = ids.length - failures.length
  approving.value = false
  bulkMode.value = ''
  approvalPlan.value = null
  // Reload first: loadDetail clears earlier errors, and the outcome must stay visible.
  await Promise.all([loadStudents(), loadDetail(detailPage.value)])
  if (approved) message.value = `${approved} ${approved === 1 ? 'request' : 'requests'} approved for release on ${releaseDateLabel.value}. Claim codes were sent to the student.`
  if (failures.length) detailError.value = `${failures.length} not approved — ${failures.join('; ')}`
  emit('retrieval-change')
}

function changePage(nextPage) { page.value = nextPage; loadStudents() }
function clearFilters() { clearTimeout(searchTimer); search.value = ''; status.value = ''; loadStudents(true) }
async function refresh() { await Promise.all([loadStudents(), selectedStudentId.value ? loadDetail(detailPage.value) : Promise.resolve()]) }

watch(selectedIds, (ids) => { if (!ids.length && !approving.value) bulkMode.value = '' })
watch(search, () => { clearTimeout(searchTimer); searchTimer = setTimeout(() => loadStudents(true), 350) })
onMounted(async () => {
  await loadStudents()
  const studentId = positiveId(route.query.student_id)
  if (studentId) await openStudent(studentId)
})
onBeforeUnmount(() => { clearTimeout(searchTimer); listSequence++; detailSequence++; locationSequence++ })
defineExpose({ refresh, contextQuery: () => ({ studentSearch: search.value, studentStatus: status.value, studentPage: page.value }) })
</script>

<template>
  <section class="dr-unified-workspace" aria-labelledby="student-requests-heading">
    <div class="dr-unified-toolbar">
      <div><h2 id="student-requests-heading" ref="listHeading" tabindex="-1">Active requests</h2><p>One student at a time. Counts include all pending and approved documents.</p></div>
      <div class="dr-unified-filters" role="search" aria-label="Filter student requests">
        <label>Find student or request<input v-model="search" type="search" placeholder="Name, student number, or REQ reference" /></label>
        <label>Status<select v-model="status" @change="loadStudents(true)"><option value="">Pending and approved</option><option value="pending">Has pending</option><option value="approved">Has approved</option></select></label>
        <CdmButton type="button" variant="outline" :disabled="!search && !status" @click="clearFilters">Clear filters</CdmButton>
      </div>
    </div>
    <p v-if="message" class="notice success" role="status">{{ message }}</p>
    <div v-if="listError" class="notice error" role="alert">{{ listError }} <CdmButton type="button" variant="outline" @click="loadStudents()">Retry</CdmButton></div>
    <p v-if="loading && !students.length" role="status" class="dr-unified-state">Loading student requests…</p>
    <div v-else-if="!students.length && !listError" class="dr-unified-state"><strong>{{ search || status ? 'No matching active requests' : 'No active document requests' }}</strong><p>{{ search || status ? 'Try another search or clear the filter.' : 'New student requests will appear here.' }}</p></div>
    <div v-else class="dr-unified-list" :aria-busy="loading">
      <article v-for="student in students" :key="student.id" class="dr-unified-student" :class="{ 'is-selected': selectedStudentId === student.id }">
        <div><strong>{{ studentName(student) }}</strong><small>{{ student.student_number || 'Student number unavailable' }}</small></div>
        <p>{{ activeCount(student) }} active {{ activeCount(student) === 1 ? 'document' : 'documents' }} <span v-if="student.pending_requests_count">· {{ student.pending_requests_count }} pending</span><span v-if="student.approved_requests_count"> · {{ student.approved_requests_count }} approved</span></p>
        <CdmButton :id="`student-request-${student.id}`" variant="outline" size="sm" type="button" @click="openStudent(student.id)">{{ activeCount(student) === 1 ? 'View request' : 'View requests' }}</CdmButton>
      </article>
    </div>
    <PaginationControls v-if="total" :current-page="page" :last-page="lastPage" :total="total" total-label="students" aria-label="Student request pages" @page-change="changePage" />

    <DocumentRequestDialog
      v-if="selectedStudentId"
      labelledby="student-request-detail-heading"
      panel-class="dr-student-dialog"
      wide
      :busy="rejecting || retrievalBusy || approving"
      @cancel="closeStudent"
    >
      <header class="drs-header">
        <div class="drs-identity">
          <h2 id="student-request-detail-heading" ref="detailHeading" tabindex="-1">{{ detail ? studentName(detail.student) : 'Loading student…' }}</h2>
          <p v-if="detail">
            <span>{{ detail.student.student_number }}</span>
            <span>{{ detail.requests.total }} active {{ detail.requests.total === 1 ? 'document' : 'documents' }}</span>
            <span v-if="pendingCount">{{ pendingCount }} pending on this page</span>
          </p>
        </div>
        <div class="drs-header-actions">
          <CdmButton v-if="backStack.length" type="button" variant="outline" size="sm" @click="goBack">‹ Previous student</CdmButton>
          <button type="button" class="drs-close" aria-label="Close student requests" @click="closeStudent">×</button>
        </div>
      </header>

      <div class="drs-body">
        <p v-if="message" class="notice success drs-notice" role="status">{{ message }}</p>
        <p v-if="detailLoading && !detail" role="status" class="dr-unified-state">Loading request details…</p>
        <div v-if="detailError" class="notice error drs-notice" role="alert">{{ detailError }} <CdmButton type="button" variant="outline" size="sm" @click="loadDetail(detailPage)">Retry</CdmButton></div>
        <template v-if="detail">
          <section class="drs-physical" aria-label="Physical Record">
            <dl>
              <div><dt>Physical record</dt><dd v-if="location?.cabinet">Cabinet {{ location.cabinet.cabinet_code }} · Drawer / Slot {{ location.slot_code }}</dd><dd v-else>No physical location is assigned.</dd></div>
              <div><dt>Folder</dt><dd>{{ folderTaskLabel }}</dd></div>
            </dl>
            <div class="drs-physical-actions">
              <CdmButton v-if="activeTask?.status === 'awaiting'" type="button" size="sm" :disabled="retrievalBusy || !location?.cabinet || !location?.slot_code" @click="transitionFolder('retrieve')">{{ retrievalBusy ? 'Saving…' : 'Mark retrieved' }}</CdmButton>
              <CdmButton v-if="activeTask?.status === 'retrieved'" type="button" variant="outline" size="sm" :disabled="retrievalBusy" @click="transitionFolder('return')">{{ retrievalBusy ? 'Saving…' : 'Mark returned' }}</CdmButton>
              <CdmButton type="button" variant="outline" size="sm" :disabled="!location?.cabinet || !location?.slot_code || locationLoading" @click="findSameLocation(1)">Find requests in the same location</CdmButton>
            </div>
          </section>

          <section class="drs-submissions" aria-label="Student submissions">
            <div v-for="submission in submissions" :key="submission.key" class="drs-submission">
              <h3>{{ requestDate(submission.date) }} <small>{{ submission.reference }}</small></h3>
              <ul>
                <li v-for="item in submission.requests" :key="item.id" class="drs-document">
                  <label v-if="item.status === 'pending'" class="drs-check"><input v-model="selectedIds" type="checkbox" :value="item.id" :disabled="approving || (selectedIds.length >= 20 && !selectedIds.includes(item.id))" :aria-label="`Select ${item.document_type?.document_name} request ${item.request_reference}`" /></label><span v-else class="drs-check" aria-hidden="true"></span>
                  <div class="drs-document-name"><strong>{{ item.document_type?.document_name || 'Document request' }}</strong><small>{{ item.request_reference }} · {{ item.quantity }} {{ item.quantity === 1 ? 'copy' : 'copies' }}<span v-if="retrievalRequestIds.has(item.id)"> · Folder retrieval required</span></small></div>
                  <DocumentRequestStatusBadge :status="item.status" />
                  <CdmButton type="button" size="sm" :aria-label="`Process ${item.document_type?.document_name} request ${item.request_reference}`" @click="emit('process', item)">Process</CdmButton>
                </li>
              </ul>
            </div>
            <p v-if="!detail.requests.data.length" class="dr-unified-state">No active documents remain for this student.</p>
            <PaginationControls v-if="detail.requests.total" :current-page="detail.requests.current_page" :last-page="detail.requests.last_page" :total="detail.requests.total" total-label="documents" aria-label="Student document pages" @page-change="loadDetail" />
          </section>

          <div v-if="locationError" class="notice error" role="alert">{{ locationError }} <CdmButton type="button" variant="outline" size="sm" @click="findSameLocation(locationPage)">Retry</CdmButton></div>
          <p v-if="locationLoading" role="status" class="dr-unified-state">Checking this drawer…</p>
          <section v-if="sameLocation && !locationLoading" ref="neighborsSection" class="drs-neighbors" aria-label="Other active requests in this location">
            <h3 tabindex="-1">Same drawer · Cabinet {{ sameLocation.location.cabinet }}, Drawer / Slot {{ sameLocation.location.drawer }}</h3>
            <p v-if="!sameLocation.students.data.length">No other active requests in this drawer.</p>
            <div v-for="student in sameLocation.students.data" :key="student.id" class="drs-neighbor">
              <div><strong>{{ studentName(student) }}</strong><small>{{ student.student_number }} · {{ student.active_requests_count }} active {{ student.active_requests_count === 1 ? 'document' : 'documents' }} · {{ student.pending_requests_count }} pending · {{ student.approved_requests_count }} approved<span v-if="student.retrieval_required_count"> · {{ student.retrieval_required_count }} requiring folder retrieval</span><span v-else> · No folder retrieval task required for these requests</span></small></div>
              <CdmButton type="button" variant="outline" size="sm" @click="openStudent(student.id)">{{ student.active_requests_count === 1 ? 'View request' : 'View requests' }}</CdmButton>
            </div>
            <PaginationControls v-if="sameLocation.students.total" :current-page="sameLocation.students.current_page" :last-page="sameLocation.students.last_page" :total="sameLocation.students.total" total-label="students" aria-label="Same-location request pages" @page-change="findSameLocation" />
          </section>
        </template>
      </div>

      <footer class="drs-footer" :class="{ 'has-selection': selectedIds.length }">
        <template v-if="selectedIds.length">
          <div class="drs-selection">
            <strong>{{ selectedIds.length }} pending selected</strong>
            <button v-if="!approving" type="button" class="drs-text-button" @click="clearSelection">Clear</button>
          </div>
          <div v-if="!bulkMode" class="drs-bulk-choices">
            <CdmButton type="button" variant="outline" @click="bulkMode = 'reject'">Reject selected…</CdmButton>
            <CdmButton type="button" @click="startApprove">Process selected</CdmButton>
          </div>
          <form v-else-if="bulkMode === 'approve'" class="drs-bulk" aria-label="Approve selected requests" @submit.prevent="approveSelectedRequests">
            <p v-if="planning" role="status" class="drs-bulk-note">Checking release windows…</p>
            <template v-else-if="approvalPlan">
              <p v-if="approvalPlan.blocked.length" class="drs-bulk-note is-error" role="alert">No release window is configured for {{ approvalPlan.blocked.join(', ') }}. Process {{ approvalPlan.blocked.length === 1 ? 'it' : 'them' }} individually.</p>
              <p v-else-if="needsWindowChoice && !approvalPlan.choices.length" class="drs-bulk-note is-error" role="alert">These documents are released at different windows. Process them in smaller groups.</p>
              <label>Release date<input v-model="releaseDate" type="date" required :min="manilaToday()" :disabled="approving" /></label>
              <label v-if="needsWindowChoice && approvalPlan.choices.length > 1">Registrar window<select v-model="releaseWindow" required :disabled="approving"><option value="" disabled>Select window</option><option v-for="window in approvalPlan.choices" :key="window" :value="window">{{ window }}</option></select></label>
              <div class="drs-bulk-buttons">
                <CdmButton type="button" variant="outline" :disabled="approving" @click="bulkMode = ''">Back</CdmButton>
                <CdmButton type="submit" :disabled="!canApprove">{{ approving ? `Approving ${approvalProgress} of ${selectedIds.length}…` : `Approve ${selectedIds.length}` }}</CdmButton>
              </div>
              <p class="drs-bulk-note">Each request is booked for this release date and approved. Students get their claim codes by email.</p>
            </template>
          </form>
          <form v-else class="drs-bulk" aria-label="Reject selected requests" @submit.prevent="rejectSelected">
            <label>Rejection reason<input v-model="rejectionReason" required maxlength="2000" placeholder="Required for the audit" /></label>
            <div class="drs-bulk-buttons">
              <CdmButton type="button" variant="outline" :disabled="rejecting" @click="bulkMode = ''">Back</CdmButton>
              <CdmButton type="submit" variant="danger" :disabled="rejecting || !rejectionReason.trim()">{{ rejecting ? 'Rejecting…' : 'Reject selected' }}</CdmButton>
            </div>
          </form>
        </template>
        <template v-else>
          <p>Tick pending requests to process or reject several at once.<button v-if="pendingOnPage.length > 1" type="button" class="drs-text-button" @click="selectAllPending">Select all pending</button></p>
          <CdmButton type="button" variant="outline" @click="closeStudent">Close</CdmButton>
        </template>
      </footer>
    </DocumentRequestDialog>
  </section>
</template>

<style scoped>
.dr-unified-workspace>.pagination-controls{margin:0;padding:12px 16px;border-top:1px solid var(--border-color)}.dr-unified-workspace{min-width:0;border:1px solid var(--border-color);border-radius:10px;background:var(--bg-surface);color:var(--text-primary)}.dr-unified-toolbar{display:grid;gap:12px;padding:16px;border-bottom:1px solid var(--border-color)}.dr-unified-toolbar h2{margin:0;font-size:1.1rem}.dr-unified-toolbar p{margin:3px 0 0;color:var(--text-secondary);font-size:.82rem}.dr-unified-filters{display:flex;align-items:end;flex-wrap:wrap;gap:10px}.dr-unified-filters label{display:grid;flex:1 1 180px;gap:5px;min-width:0;color:var(--text-secondary);font-size:.78rem}.dr-unified-filters label:first-child{flex:2 1 250px}.dr-unified-filters :is(input,select){width:100%;height:40px;padding:0 10px;border:1px solid var(--border-strong);border-radius:7px;background:var(--bg-input);color:var(--text-primary);font:inherit}.dr-unified-filters button{min-height:40px}.dr-unified-list{display:grid}.dr-unified-student{display:flex;align-items:center;flex-wrap:wrap;gap:8px 16px;padding:13px 16px;border-bottom:1px solid var(--border-color)}.dr-unified-student.is-selected{background:var(--bg-surface-alt)}.dr-unified-student>div{display:grid;gap:2px;flex:1 1 190px;min-width:0}.dr-unified-student strong{font-size:.88rem}.dr-unified-student small{color:var(--text-secondary);font-size:.76rem;overflow-wrap:anywhere}.dr-unified-student p{flex:1 1 180px;margin:0;color:var(--text-secondary);font-size:.8rem}.dr-unified-state{padding:22px 16px;color:var(--text-secondary);font-size:.84rem}.dr-unified-state p{margin:5px 0 0}.dr-unified-workspace :is(button,input,select,h2,h3):focus-visible{outline:2px solid var(--accent);outline-offset:2px}@media(max-width:700px){.dr-unified-student .cdm-button{margin-left:auto}}@media(prefers-reduced-motion:reduce){.dr-unified-workspace *{scroll-behavior:auto}}

/* Student requests modal (teleported; these rules stay scoped to this component's slot content). */
.drs-header{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;padding:20px 24px 16px;border-bottom:3px double var(--border-strong);background:var(--bg-surface)}
.drs-identity{min-width:0}
.drs-identity h2{margin:0;color:var(--text-primary);font-family:var(--ledger-serif,inherit);font-size:1.45rem;font-weight:600;line-height:1.2;overflow-wrap:anywhere}
.drs-identity h2:focus{outline:none}
.drs-identity h2:focus-visible{outline:2px solid var(--accent);outline-offset:3px}
.drs-identity p{display:flex;flex-wrap:wrap;gap:4px 0;margin:6px 0 0;color:var(--text-secondary);font-size:.84rem}
.drs-identity p span+span::before{content:'·';margin:0 8px;color:var(--text-muted)}
.drs-header-actions{display:flex;align-items:center;gap:8px;flex:none}
.drs-close{display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;padding:0;border:1px solid var(--border-color);border-radius:4px;background:transparent;color:var(--text-secondary);font-size:1.3rem;line-height:1;cursor:pointer}
.drs-close:hover{border-color:var(--accent);color:var(--accent)}
.drs-body{flex:1 1 auto;min-height:0;overflow-y:auto;scrollbar-gutter:stable;padding:0 24px 8px;background:var(--bg-surface)}
.drs-physical{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:12px 20px;margin:16px 0 4px;padding:12px 14px;border:1px solid var(--border-color);border-left:3px solid var(--ledger-gold,var(--color-naples-yellow));border-radius:4px;background:var(--bg-surface-alt)}
.drs-physical dl{display:grid;grid-template-columns:repeat(2,minmax(0,max-content));gap:8px 28px;margin:0}
.drs-physical dl div{display:grid;gap:2px}
.drs-physical dt{color:var(--text-muted);font-size:.74rem}
.drs-physical dd{margin:0;color:var(--text-primary);font-size:.86rem;font-weight:600}
.drs-physical-actions{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:8px}
.drs-submission{padding:16px 0 4px}
.drs-submission+.drs-submission{border-top:1px solid var(--border-color)}
.drs-submission h3{display:flex;align-items:baseline;gap:10px;margin:0 0 4px;color:var(--text-primary);font-size:.86rem;font-weight:650}
.drs-submission h3 small{color:var(--text-muted);font-size:.78rem;font-weight:400;font-variant-numeric:tabular-nums}
.drs-submission ul{margin:0;padding:0;list-style:none}
.drs-document{display:grid;grid-template-columns:22px minmax(0,1fr) auto auto;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid var(--border-color)}
.drs-document:last-child{border-bottom:0}
.drs-check{display:flex;align-items:center}
.drs-check input{width:17px;height:17px;margin:0;accent-color:var(--accent)}
.drs-document-name{display:grid;gap:2px;min-width:0;overflow-wrap:anywhere}
.drs-document-name strong{color:var(--text-primary);font-size:.9rem;font-weight:600}
.drs-document-name small{color:var(--text-secondary);font-size:.78rem;font-variant-numeric:tabular-nums}
.drs-submissions :deep(.pagination-controls){margin:8px 0 12px}
.drs-neighbors{scroll-margin-top:12px;margin:8px 0 12px;padding-top:14px;border-top:3px double var(--border-strong)}
.drs-neighbors h3:focus{outline:none}.drs-neighbors h3{margin:0 0 6px;color:var(--text-primary);font-size:.9rem;font-weight:650}
.drs-neighbors>p{color:var(--text-secondary);font-size:.84rem}
.drs-neighbor{display:flex;align-items:center;gap:8px 16px;padding:10px 0;border-bottom:1px solid var(--border-color)}
.drs-neighbor>div{display:grid;gap:2px;flex:1 1 auto;min-width:0}
.drs-neighbor strong{font-size:.88rem}
.drs-neighbor small{color:var(--text-secondary);font-size:.78rem;overflow-wrap:anywhere}
.drs-footer{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 24px;border-top:1px solid var(--border-color);background:var(--bg-surface-alt)}
.drs-footer>p{margin:0;color:var(--text-muted);font-size:.8rem}
.drs-footer.has-selection{display:grid;grid-template-columns:auto minmax(0,1fr);align-items:start}
.drs-footer>p{display:flex;align-items:center;flex-wrap:wrap;gap:4px 12px}
.drs-selection{display:flex;align-items:center;gap:10px;min-height:36px}
.drs-selection strong{color:var(--text-primary);font-size:.86rem}
.drs-text-button{padding:2px 0;border:0;background:none;color:var(--accent);font:inherit;font-size:.82rem;font-weight:600;text-decoration:underline;text-underline-offset:3px;cursor:pointer}
.drs-bulk-choices{display:flex;justify-content:flex-end;flex-wrap:wrap;gap:8px}
.drs-bulk{display:flex;align-items:end;justify-content:flex-end;flex-wrap:wrap;gap:10px 12px;min-width:0}
.drs-bulk label{display:grid;flex:1 1 180px;gap:4px;max-width:300px;color:var(--text-secondary);font-size:.78rem}
.drs-bulk :is(input,select){width:100%;height:36px;padding:0 10px;border:1px solid var(--border-strong);border-radius:4px;background:var(--bg-input);color:var(--text-primary);font:inherit}
.drs-bulk-buttons{display:flex;gap:8px}
.drs-bulk-note{flex-basis:100%;margin:0;color:var(--text-muted);font-size:.78rem;text-align:right}
.drs-bulk-note.is-error{color:var(--danger);text-align:left}
.drs-header :is(button,h2):focus-visible,.drs-body :is(button,input):focus-visible,.drs-footer :is(button,input):focus-visible{outline:2px solid var(--accent);outline-offset:2px}
@media(max-width:700px){.drs-physical{grid-template-columns:minmax(0,1fr)}.drs-physical-actions{justify-content:flex-start}.drs-footer.has-selection{grid-template-columns:minmax(0,1fr)}.drs-bulk,.drs-bulk-choices{justify-content:flex-start}.drs-header{padding:16px}.drs-body{padding:0 16px 8px}.drs-footer{padding:12px 16px}.drs-document{grid-template-columns:22px minmax(0,1fr) auto}.drs-document .cdm-button{grid-column:2 / -1;justify-self:start}.drs-footer>p{display:none}}
.drs-notice{margin:14px 0 0;padding:10px 12px;border-radius:4px;font-size:.84rem}.drs-notice.success{border:1px solid color-mix(in srgb,var(--accent) 35%,transparent);background:var(--success-bg,var(--bg-surface-alt));color:var(--accent)}.drs-notice.error{border:1px solid color-mix(in srgb,var(--danger) 35%,transparent);background:var(--danger-bg,var(--bg-surface-alt));color:var(--danger)}
</style>
