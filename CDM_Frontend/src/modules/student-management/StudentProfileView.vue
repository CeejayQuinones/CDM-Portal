<script setup>
import StatusToast from '../../components/StatusToast.vue'
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiClient } from '../../services/apiClient'
import { useAuthStore } from '../../stores/authStore'
import { ROLES } from '../../config/accessControl'
import { isStepUpCancelled, useStepUpAuth } from '../../composables/useStepUpAuth'
import { documentRequestReturnContext } from '../document-request/documentRequestNavigation'
import { physicalRecordsService } from './physicalRecordsService'
import StudentAcademicHistory from './StudentAcademicHistory.vue'
import HistoricalGradesPanel from './HistoricalGradesPanel.vue'
import { profilePhotoUrl } from '../../utils/profilePhoto'

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const { runWithStepUp } = useStepUpAuth()
const student = ref(null)
const loading = ref(false)
const error = ref('')
const editMode = ref(false)
const saving = ref(false)
const success = ref('')
const validationErrors = ref({})
const photoFailed = ref(false)
const activation = ref(null)
const activationBusy = ref(false)
const activationError = ref('')
const activationForm = reactive({ record_reference: '', email_checked_against_record: false, email: '', identity_check_reference: '', physical_school_id_checked: false })
const form = reactive({})
const cabinets = ref([])
const locationEditing = ref(false)
const locationLoading = ref(false)
const locationSaving = ref(false)
const locationError = ref('')
const locationForm = reactive({ cabinet_slot_id: '', remarks: '' })
const historyPanel = ref(null)
const activeSection = ref('overview')
const profileSections = [
  { id: 'overview', label: 'Overview' },
  { id: 'academic', label: 'Academic & grades' },
  { id: 'documents', label: 'Documents' },
  { id: 'account', label: 'Account & records' },
]
const academicEditMode = ref(false)
const academicLoading = ref(false)
const academicSaving = ref(false)
const academicError = ref('')
const academicValidationErrors = ref({})
const academicOptions = ref({ courses: [], identity_locked: false })
const academicForm = reactive({ course_id: '', curriculum_id: '', year_level: 1, admission_date: '', reason: '' })
const selectedAcademicCourse = computed(() => academicOptions.value.courses.find(course => course.id === Number(academicForm.course_id)))
const academicChanged = computed(() => student.value && (
  Number(academicForm.course_id) !== student.value.course?.id
  || Number(academicForm.curriculum_id) !== student.value.curriculum?.id
  || Number(academicForm.year_level) !== student.value.year_level
  || academicForm.admission_date !== student.value.admission_date
))
const text = (value) =>
  value
    ? String(value)
        .replaceAll('_', ' ')
        .replace(/\b\w/g, (letter) => letter.toUpperCase())
    : 'Not provided'
const date = (value) =>
  value
    ? new Intl.DateTimeFormat('en-PH', { dateStyle: 'long' }).format(new Date(`${String(value).slice(0, 10)}T00:00:00`))
    : 'Not provided'
const initials = computed(
  () =>
    student.value?.full_name
      ?.split(' ')
      .map((part) => part[0])
      .slice(0, 2)
      .join('')
      .toUpperCase() || 'ST',
)
const studentPhoto = computed(() => photoFailed.value ? '' : profilePhotoUrl(student.value?.profile))
const physicalLocation = computed(() => student.value?.physical_record_location || null)
const returnContext = computed(() => documentRequestReturnContext(route.query))
const canManagePhysicalRecords = computed(() => authStore.currentRole === ROLES.REGISTRAR_STAFF)
const activeCabinets = computed(() =>
  cabinets.value
    .map((cabinet) => ({
      ...cabinet,
      slots: (cabinet.slots || []).filter((slot) => (slot.status || 'active') === 'active'),
    }))
    .filter((cabinet) => cabinet.slots.length),
)
const slotOptionLabel = (slot) =>
  slot.capacity
    ? `${slot.slot_code} — ${slot.record_count} / ${slot.capacity} records`
    : `${slot.slot_code} — ${slot.record_count} records`

async function loadProfile() {
  loading.value = true
  error.value = ''
  student.value = null
  activeSection.value = 'overview'
  academicEditMode.value = false
  photoFailed.value = false
  locationEditing.value = false
  locationError.value = ''
  try {
    const { data } = await apiClient.get(`/students/${route.params.id}`)
    student.value = data.data
    if (canManagePhysicalRecords.value) {
      try {
        const activationResponse = await apiClient.get(`/students/${route.params.id}/account-activation`)
        activation.value = activationResponse.data.data
        activationForm.email = activation.value.email || ''
      } catch {
        activation.value = null
      }
    }
  } catch (requestError) {
    error.value =
      requestError.response?.status === 404
        ? 'This student record could not be found.'
        : requestError.response?.data?.message || 'Unable to load the student profile.'
  } finally {
    loading.value = false
  }
}

async function prepareActivation() {
  activationBusy.value = true
  activationError.value = ''
  try {
    await runWithStepUp(() => apiClient.post(`/students/${route.params.id}/account-activation`, {
      record_reference: activationForm.record_reference,
      email_checked_against_record: activationForm.email_checked_against_record,
    }))
    activation.value.prepared = true
    activation.value.eligible_to_prepare = false
    success.value = 'Account prepared for student activation.'
  } catch (requestError) {
    if (!isStepUpCancelled(requestError)) activationError.value = requestError.response?.data?.errors?.student?.[0] || requestError.response?.data?.message || 'Unable to prepare the account.'
  } finally {
    activationBusy.value = false
  }
}

async function correctActivationEmail() {
  activationBusy.value = true
  activationError.value = ''
  try {
    await runWithStepUp(() => apiClient.patch(`/students/${route.params.id}/activation-email`, {
      email: activationForm.email,
      identity_check_reference: activationForm.identity_check_reference,
      physical_school_id_checked: activationForm.physical_school_id_checked,
    }))
    activation.value.email = activationForm.email.trim().toLowerCase()
    activation.value.prepared = true
    activation.value.eligible_to_prepare = false
    success.value = 'Email corrected. The student must verify it during activation.'
    activationForm.identity_check_reference = ''
    activationForm.physical_school_id_checked = false
  } catch (requestError) {
    if (!isStepUpCancelled(requestError)) activationError.value = requestError.response?.data?.errors?.email?.[0] || requestError.response?.data?.message || 'Unable to correct the email.'
  } finally {
    activationBusy.value = false
  }
}

async function startLocationEdit() {
  locationEditing.value = true
  locationError.value = ''
  Object.assign(locationForm, {
    cabinet_slot_id: physicalLocation.value?.cabinet_slot?.id || '',
    remarks: physicalLocation.value?.remarks || '',
  })

  locationLoading.value = true
  try {
    const data = await physicalRecordsService.cabinets()
    cabinets.value = Array.isArray(data) ? data : []
  } catch (requestError) {
    locationError.value = requestError.response?.data?.message || 'Unable to load cabinet slots.'
  } finally {
    locationLoading.value = false
  }
}

function cancelLocationEdit() {
  locationEditing.value = false
  locationError.value = ''
}

async function saveLocation() {
  if (!locationForm.cabinet_slot_id) {
    locationError.value = 'Select a cabinet slot.'
    return
  }

  locationSaving.value = true
  locationError.value = ''
  success.value = ''
  try {
    const location = await runWithStepUp(() =>
      physicalRecordsService.assignStudentLocation(student.value.id, {
        cabinet_slot_id: Number(locationForm.cabinet_slot_id),
        remarks: locationForm.remarks.trim() || null,
      }),
    )
    student.value = { ...student.value, physical_record_location: location }
    locationEditing.value = false
    success.value = 'Physical record location updated.'
  } catch (requestError) {
    if (isStepUpCancelled(requestError)) return
    locationError.value =
      requestError.response?.data?.errors?.cabinet_slot_id?.[0] ||
      requestError.response?.data?.message ||
      'Unable to update the physical record location.'
  } finally {
    locationSaving.value = false
  }
}

function viewCabinet() {
  if (!physicalLocation.value) return
  router.push({
    name: 'physical-records',
    query: {
      cabinet: physicalLocation.value.cabinet_slot.cabinet.id,
      slot: physicalLocation.value.cabinet_slot.id,
    },
  })
}

function scrollTo(sectionId) {
  document.getElementById(sectionId)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

function showRecordActivity() {
  activeSection.value = 'academic'
  nextTick(() => {
    historyPanel.value?.showRecordActivity()
    scrollTo('academic-history')
  })
}

function returnToSource() {
  if (returnContext.value) router.push(returnContext.value.to)
}

function startEdit() {
  activeSection.value = 'overview'
  Object.assign(form, {
    first_name: student.value.profile?.first_name || '',
    middle_name: student.value.profile?.middle_name || '',
    last_name: student.value.profile?.last_name || '',
    suffix: student.value.profile?.suffix || '',
    birth_date: student.value.profile?.birth_date || '',
    gender: student.value.profile?.gender || '',
    civil_status: student.value.profile?.civil_status || '',
    nationality: student.value.profile?.nationality || '',
    contact_number: student.value.profile?.contact_number || '',
    address: student.value.profile?.address || '',
    student_status: student.value.student_status,
  })
  validationErrors.value = {}
  success.value = ''
  editMode.value = true
}

async function startAcademicEdit() {
  academicLoading.value = true
  academicError.value = ''
  academicValidationErrors.value = {}
  try {
    const { data } = await apiClient.get(`/students/${student.value.id}/academic-options`)
    academicOptions.value = data.data
    Object.assign(academicForm, {
      course_id: student.value.course?.id || '',
      curriculum_id: student.value.curriculum?.id || '',
      year_level: student.value.year_level,
      admission_date: student.value.admission_date || '',
      reason: '',
    })
    academicEditMode.value = true
  } catch (requestError) {
    academicError.value = requestError.response?.data?.message || 'Unable to load academic options.'
  } finally {
    academicLoading.value = false
  }
}

function changeAcademicCourse() {
  academicForm.curriculum_id = selectedAcademicCourse.value?.curriculums[0]?.id || ''
  academicForm.year_level = Math.min(Number(academicForm.year_level) || 1, selectedAcademicCourse.value?.years || 1)
}

async function saveAcademic() {
  academicSaving.value = true
  academicError.value = ''
  academicValidationErrors.value = {}
  try {
    const { data } = await runWithStepUp(() => apiClient.patch(`/students/${student.value.id}/academic`, { ...academicForm }))
    student.value = data.data
    academicEditMode.value = false
    success.value = data.message
  } catch (requestError) {
    if (!isStepUpCancelled(requestError)) {
      academicValidationErrors.value = requestError.response?.data?.errors || {}
      academicError.value = requestError.response?.data?.message || 'Unable to save academic information.'
    }
  } finally {
    academicSaving.value = false
  }
}

function cancelEdit() {
  editMode.value = false
  validationErrors.value = {}
}

async function saveChanges() {
  saving.value = true
  validationErrors.value = {}
  success.value = ''
  error.value = ''
  try {
    const { data } = await runWithStepUp(() => apiClient.patch(`/students/${route.params.id}`, form))
    student.value = data.data
    editMode.value = false
    success.value = data.message
  } catch (requestError) {
    if (isStepUpCancelled(requestError)) return
    validationErrors.value = requestError.response?.data?.errors || {}
    error.value = requestError.response?.data?.message || 'Unable to save the student record.'
  } finally {
    saving.value = false
  }
}

// Plain words for each completeness issue, and the one button that fixes it.
const ISSUE_TEXT = Object.freeze({
  first_name: 'First name is missing',
  last_name: 'Last name is missing',
  birth_date: 'Birth date is missing',
  email: 'Email address is missing',
  contact_number: 'Contact number is missing',
  address: 'Home address is missing',
  physical_record_location: 'The paper file has no storage place yet',
  document_metadata: 'No documents are recorded yet',
  document_attention: 'Some documents still need checking',
})

function openSection(id, anchor) {
  activeSection.value = id
  if (anchor) nextTick(() => scrollTo(anchor))
}

function issueAction(issue) {
  if (issue.key === 'email') return { label: 'Open account', run: () => openSection('account') }
  if (issue.area === 'physical_record') {
    return canManagePhysicalRecords.value
      ? { label: 'Assign a place', run: () => { openSection('account', 'physical-record'); startLocationEdit() } }
      : { label: 'Open', run: () => openSection('account', 'physical-record') }
  }
  if (issue.area === 'documents') return { label: 'Open documents', run: () => openSection('documents') }
  return { label: 'Fill in', run: startEdit }
}

const recordIssues = computed(() => (student.value?.record_completeness?.issues || []).map((issue) => ({
  ...issue,
  text: ISSUE_TEXT[issue.key] || String(issue.label || '').replace(/\.$/, ''),
  action: issueAction(issue),
})))
const documentCounts = computed(() => {
  const documents = student.value?.documents || []
  return {
    total: documents.length,
    attention: documents.filter((document) => ['missing', 'pending', 'rejected'].includes(document.status)).length,
  }
})
const sectionCounts = computed(() => ({ overview: recordIssues.value.length, documents: documentCounts.value.attention }))
const statusTone = (value) => ({ regular: 'good', active: 'good', irregular: 'warn', leave_of_absence: 'warn', dropped: 'bad', graduated: 'info', transferred: 'info' })[value] || 'neutral'
const SECTION_ICONS = Object.freeze({
  overview: 'M4 4h6v7H4zM14 4h6v4h-6zM14 12h6v8h-6zM4 15h6v5H4z',
  academic: 'M3 9l9-5 9 5-9 5zM7 11.5V16c0 1.5 2.5 3 5 3s5-1.5 5-3v-4.5',
  documents: 'M7 3h7l4 4v14H7zM14 3v5h5M10 12h5M10 16h5',
  account: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1',
})

watch(() => route.params.id, loadProfile)
onMounted(loadProfile)
</script>

<template>
  <div class="student-profile">
    <nav class="profile-topbar" aria-label="Back">
      <button v-if="returnContext" class="profile-back" type="button" @click="returnToSource">{{ returnContext.label }}</button>
      <button v-else-if="!editMode" class="profile-back" type="button" @click="router.push({ name: 'student-management', query: { tab: 'students' } })">
        ← Back to Students
      </button>
    </nav>

    <section v-if="loading" class="record-card state">Loading student profile…</section>
    <section v-else-if="error && !student" class="record-card state error" role="alert">
      {{ error }} <button type="button" @click="loadProfile">Retry</button>
    </section>

    <template v-else-if="student">
      <!-- Who this is, at a glance: photo, name, number, and the four facts staff ask about most. -->
      <section class="profile-hero" aria-label="Student identification card">
        <div class="hero-photo">
          <img v-if="studentPhoto" :src="studentPhoto" :alt="`${student.full_name} photo`" @error="photoFailed = true" />
          <span v-else class="photo-placeholder" aria-label="Student photo placeholder">{{ initials }}</span>
        </div>
        <div class="hero-identity">
          <p class="hero-kicker">Student record</p>
          <h1>{{ student.full_name }}</h1>
          <p class="hero-number">Student No. <strong>{{ student.student_number }}</strong></p>
        </div>
        <div v-if="!editMode" class="hero-actions">
          <button class="primary" type="button" @click="startEdit">Edit profile</button>
          <details class="profile-more-actions">
            <summary>More actions</summary>
            <div>
              <button type="button" @click="router.push({ name: 'student-record-reports', query: { search: student.student_number } })">Open reports</button>
              <button type="button" @click="router.push({ name: 'student-documents', params: { id: student.id } })">Open document page</button>
              <button type="button" @click="showRecordActivity">View activity</button>
            </div>
          </details>
        </div>
        <ul class="hero-facts">
          <li><span>Course</span><strong>{{ student.course?.code }} — {{ student.course?.name }}</strong></li>
          <li><span>Year level</span><strong>Year {{ student.year_level }}</strong></li>
          <li><span>Student status</span><strong class="pill" :data-tone="statusTone(student.student_status)">{{ text(student.student_status) }}</strong></li>
          <li><span>Portal account</span><strong class="pill" :data-tone="statusTone(student.account_status)">{{ text(student.account_status) }}</strong></li>
        </ul>
      </section>

      <StatusToast v-model="success" />

      <!-- While editing, one bar says so and holds Save / Cancel. -->
      <div v-if="editMode" class="profile-edit-bar" role="region" aria-label="Editing this record">
        <div>
          <strong>You are editing this record</strong>
          <span>Change the boxes below, then press Save. Saving may ask for your password.</span>
        </div>
        <button type="button" @click="cancelEdit">Cancel</button>
        <button class="primary" type="button" :disabled="saving" @click="saveChanges">{{ saving ? 'Saving…' : 'Save Changes' }}</button>
      </div>
      <p v-if="editMode && error" class="save-error" role="alert">{{ error }}</p>

      <nav v-if="!editMode" class="profile-section-nav" aria-label="Student record sections">
        <button
          v-for="section in profileSections"
          :key="section.id"
          type="button"
          :class="{ active: activeSection === section.id }"
          :aria-current="activeSection === section.id ? 'page' : undefined"
          @click="activeSection = section.id"
        >
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="SECTION_ICONS[section.id]" stroke-linecap="round" stroke-linejoin="round" /></svg>
          {{ section.label }}
          <span v-if="sectionCounts[section.id]" class="section-count">{{ sectionCounts[section.id] }}</span>
        </button>
      </nav>

      <!-- ============ Overview ============ -->
      <section v-show="activeSection === 'overview' && !editMode" class="record-card record-health" :class="student.record_completeness?.status" aria-label="Student record completeness">
        <template v-if="recordIssues.length">
          <div class="health-heading">
            <span class="health-icon" aria-hidden="true">!</span>
            <div>
              <h2>{{ recordIssues.length }} {{ recordIssues.length === 1 ? 'thing' : 'things' }} to fix on this record</h2>
              <p>Press the button beside an item to go straight to where it is fixed.</p>
            </div>
            <span class="completeness-badge" :class="student.record_completeness?.status">{{ student.record_completeness?.label }}</span>
          </div>
          <ul class="health-list">
            <li v-for="issue in recordIssues" :key="issue.key">
              <span>{{ issue.text }}</span>
              <button type="button" @click="issue.action.run">{{ issue.action.label }} →</button>
            </li>
          </ul>
        </template>
        <div v-else class="health-heading">
          <span class="health-icon" aria-hidden="true">✓</span>
          <div>
            <h2>This record is complete</h2>
            <p>All tracked Student Records information is complete.</p>
          </div>
        </div>
      </section>

      <div v-show="activeSection === 'overview' && !editMode" class="glance-grid">
        <button type="button" class="glance" @click="openSection('account', 'physical-record')">
          <span>Paper file</span>
          <strong v-if="physicalLocation">Cabinet {{ physicalLocation.cabinet_slot.cabinet.cabinet_code }} · {{ physicalLocation.cabinet_slot.slot_code }}</strong>
          <strong v-else class="is-empty">No place assigned</strong>
          <small>{{ physicalLocation ? text(student.physical_record_locator?.availability) : 'Where the folder is kept' }}</small>
        </button>
        <button type="button" class="glance" @click="openSection('documents')">
          <span>Documents</span>
          <strong>{{ documentCounts.total }} recorded</strong>
          <small :class="{ warn: documentCounts.attention }">{{ documentCounts.attention ? `${documentCounts.attention} need checking` : 'Nothing to check' }}</small>
        </button>
        <button type="button" class="glance" @click="openSection('account')">
          <span>Portal account</span>
          <strong>{{ text(student.account_status) }}</strong>
          <small>Last sign-in: {{ student.account?.last_login ? date(student.account.last_login) : 'never' }}</small>
        </button>
      </div>

      <section v-if="student.duplicate_warnings?.length" v-show="activeSection === 'overview'" class="duplicate-warning" role="status">
        <strong>Possible duplicate identity — review only</strong>
        <p>This warning does not merge or change records.</p>
        <button v-for="warning in student.duplicate_warnings" :key="warning.student_id" type="button" @click="router.push({ name: 'student-details', params: { id: warning.student_id } })">
          Compare {{ warning.student_number }} · {{ warning.student_name }}
        </button>
      </section>

      <section id="personal-information" v-show="activeSection === 'overview' || editMode" class="record-card">
        <div class="card-heading"><h2>Personal details</h2><p>Name, birth, and how to reach the student.</p></div>
        <div class="detail-columns">
          <dl class="detail-list">
            <div>
              <dt>First name</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.first_name }">
                <input v-if="editMode" v-model.trim="form.first_name" />
                <template v-else>{{ text(student.profile?.first_name) }}</template>
                <small v-if="validationErrors.first_name">{{ validationErrors.first_name[0] }}</small>
              </dd>
            </div>
            <div>
              <dt>Middle name</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.middle_name }">
                <input v-if="editMode" v-model.trim="form.middle_name" />
                <template v-else>{{ text(student.profile?.middle_name) }}</template>
              </dd>
            </div>
            <div>
              <dt>Last name</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.last_name }">
                <input v-if="editMode" v-model.trim="form.last_name" />
                <template v-else>{{ text(student.profile?.last_name) }}</template>
                <small v-if="validationErrors.last_name">{{ validationErrors.last_name[0] }}</small>
              </dd>
            </div>
            <div>
              <dt>Suffix</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.suffix }">
                <input v-if="editMode" v-model.trim="form.suffix" placeholder="Jr., III…" />
                <template v-else>{{ text(student.profile?.suffix) }}</template>
              </dd>
            </div>
            <div>
              <dt>Birth date</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.birth_date }">
                <input v-if="editMode" v-model="form.birth_date" type="date" />
                <template v-else>{{ date(student.profile?.birth_date) }}</template>
              </dd>
            </div>
            <div>
              <dt>Gender</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.gender }">
                <input v-if="editMode" v-model.trim="form.gender" />
                <template v-else>{{ text(student.profile?.gender) }}</template>
              </dd>
            </div>
            <div>
              <dt>Civil status</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.civil_status }">
                <input v-if="editMode" v-model.trim="form.civil_status" />
                <template v-else>{{ text(student.profile?.civil_status) }}</template>
              </dd>
            </div>
            <div>
              <dt>Nationality</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.nationality }">
                <input v-if="editMode" v-model.trim="form.nationality" />
                <template v-else>{{ text(student.profile?.nationality) }}</template>
              </dd>
            </div>
          </dl>
          <dl class="detail-list">
            <div>
              <dt>Email</dt>
              <dd :class="{ 'is-empty': !student.profile?.email }">
                {{ student.profile?.email || 'Not provided' }}
                <small v-if="editMode" class="field-hint">The email is changed from Account &amp; records.</small>
              </dd>
            </div>
            <div>
              <dt>Contact number</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.contact_number }">
                <input v-if="editMode" v-model.trim="form.contact_number" inputmode="tel" />
                <template v-else>{{ student.profile?.contact_number || 'Not provided' }}</template>
              </dd>
            </div>
            <div>
              <dt>Home address</dt>
              <dd :class="{ 'is-empty': !editMode && !student.profile?.address }">
                <textarea v-if="editMode" v-model.trim="form.address" rows="3"></textarea>
                <template v-else>{{ student.profile?.address || 'Not provided' }}</template>
              </dd>
            </div>
          </dl>
        </div>
      </section>

      <!-- ============ Academic & grades ============ -->
      <section v-show="activeSection === 'academic' || editMode" class="record-card academic-information-card">
        <div class="card-heading">
          <div><h2>School information</h2><p>Course, curriculum, year level, and enrollment.</p></div>
          <button v-if="!editMode && !academicEditMode" type="button" :disabled="academicLoading" @click="startAcademicEdit">{{ academicLoading ? 'Loading…' : 'Correct information' }}</button>
        </div>
        <p v-if="academicEditMode" class="academic-help">Course and curriculum come from the school catalog. Department follows the selected course; term and enrollment status come from enrollment records.</p>
        <p v-if="academicError" class="save-error" role="alert">{{ academicError }}</p>
        <p v-if="academicEditMode && academicOptions.identity_locked" class="academic-locked-note">Enrollment or grades are already linked. Course, curriculum, and year level are locked here; admission date may still be corrected.</p>
        <dl class="detail-list detail-list-grid">
          <div>
            <dt>Student number</dt>
            <dd>{{ student.student_number }}</dd>
          </div>
          <div>
            <dt>Course</dt>
            <dd><select v-if="academicEditMode" v-model.number="academicForm.course_id" :disabled="academicOptions.identity_locked" @change="changeAcademicCourse"><option value="" disabled>Select course</option><option v-for="course in academicOptions.courses" :key="course.id" :value="course.id">{{ course.code }} — {{ course.name }}</option></select><template v-else>{{ student.course?.code }} — {{ student.course?.name }}</template><small v-if="academicValidationErrors.course_id">{{ academicValidationErrors.course_id[0] }}</small></dd>
          </div>
          <div>
            <dt>Curriculum</dt>
            <dd><select v-if="academicEditMode" v-model.number="academicForm.curriculum_id" :disabled="academicOptions.identity_locked"><option value="" disabled>Select curriculum</option><option v-for="curriculum in selectedAcademicCourse?.curriculums || []" :key="curriculum.id" :value="curriculum.id">{{ curriculum.code }} — {{ curriculum.name }}</option></select><template v-else>{{ student.curriculum?.code }} — {{ student.curriculum?.name }}</template><small v-if="academicValidationErrors.curriculum_id">{{ academicValidationErrors.curriculum_id[0] }}</small></dd>
          </div>
          <div>
            <dt>Department</dt>
            <dd>{{ academicEditMode ? (selectedAcademicCourse?.department?.code && `${selectedAcademicCourse.department.code} — ${selectedAcademicCourse.department.name}`) || 'Not assigned to course' : `${student.department?.code || '—'} — ${student.department?.name || 'Not assigned'}` }}</dd>
          </div>
          <div>
            <dt>Year level</dt>
            <dd><select v-if="academicEditMode" v-model.number="academicForm.year_level" :disabled="academicOptions.identity_locked"><option v-for="level in selectedAcademicCourse?.years || 4" :key="level" :value="level">Year {{ level }}</option></select><template v-else>Year {{ student.current_enrollment?.year_level || student.year_level }}</template><small v-if="academicValidationErrors.year_level">{{ academicValidationErrors.year_level[0] }}</small></dd>
          </div>
          <div>
            <dt>Student status</dt>
            <dd>
              <select v-if="editMode" v-model="form.student_status">
                <option value="regular">Regular</option>
                <option value="irregular">Irregular</option>
                <option value="graduated">Graduated</option>
                <option value="transferred">Transferred</option>
                <option value="dropped">Dropped</option>
                <option value="leave_of_absence">Leave of absence</option>
              </select>
              <template v-else>{{ text(student.student_status) }}</template>
              <small v-if="!editMode && student.status_source === 'back_subjects'" class="student-status-source">Set automatically: this student has a back subject. It returns to Regular when every back subject is passed. Editing the status yourself stops the automatic switch.</small>
              <small v-if="validationErrors.student_status">{{ validationErrors.student_status[0] }}</small>
            </dd>
          </div>
          <div>
            <dt>Semester</dt>
            <dd :class="{ 'is-empty': !student.semester?.name }">{{ text(student.semester?.name) }}</dd>
          </div>
          <div>
            <dt>Academic year</dt>
            <dd :class="{ 'is-empty': !student.academic_year?.school_year }">{{ text(student.academic_year?.school_year) }}</dd>
          </div>
          <div>
            <dt>Admission date</dt>
            <dd :class="{ 'is-empty': !academicEditMode && !student.admission_date }"><input v-if="academicEditMode" v-model="academicForm.admission_date" type="date" /><template v-else>{{ date(student.admission_date) }}</template><small v-if="academicValidationErrors.admission_date">{{ academicValidationErrors.admission_date[0] }}</small></dd>
          </div>
          <div>
            <dt>Enrollment status</dt>
            <dd :class="{ 'is-empty': !student.enrollment_status }">{{ text(student.enrollment_status) }}</dd>
          </div>
        </dl>
        <form v-if="academicEditMode" class="academic-correction-form" @submit.prevent="saveAcademic"><label>Reason for correction <textarea v-model.trim="academicForm.reason" required minlength="10" maxlength="500" rows="2" placeholder="Briefly cite the source record and why this correction is needed"></textarea><small v-if="academicValidationErrors.reason">{{ academicValidationErrors.reason[0] }}</small></label><p>Saving requires password confirmation and records the change in the audit history.</p><div><button type="button" :disabled="academicSaving" @click="academicEditMode = false">Cancel</button><button class="academic-save" type="submit" :disabled="academicSaving || !academicChanged || !academicForm.course_id || !academicForm.curriculum_id || !academicForm.admission_date || academicForm.reason.trim().length < 10">{{ academicSaving ? 'Saving…' : 'Save correction' }}</button></div></form>
      </section>

      <div id="academic-history" v-show="activeSection === 'academic' && !editMode">
        <div class="profile-subsection-heading"><div><h2>Academic history and grades</h2><p>Every term, subject, and grade on the official record.</p></div><button type="button" @click="showRecordActivity">View activity</button></div>
        <StudentAcademicHistory ref="historyPanel" :student-id="student.id" />
      </div>
      <div v-if="canManagePhysicalRecords" v-show="activeSection === 'academic' && !editMode"><HistoricalGradesPanel :student-id="student.id" :student-number="student.student_number" /></div>

      <!-- ============ Documents ============ -->
      <section id="student-documents" v-show="activeSection === 'documents' && !editMode" class="record-card">
        <div class="card-heading">
          <div><h2>Documents on file</h2><p>Papers the student has handed in, and whether each one is checked.</p></div>
          <button type="button" @click="router.push({ name: 'student-documents', params: { id: student.id } })">View document page</button>
        </div>
        <p v-if="!student.documents?.length" class="empty-state">No documents are recorded for this student yet.</p>
        <div v-else class="data-table document-records" role="table">
          <div class="data-row data-head" role="row">
            <strong>Document</strong>
            <strong>Status</strong>
            <strong>Remarks</strong>
            <strong>Received</strong>
          </div>
          <div v-for="document in student.documents" :key="document.id" class="data-row" role="row">
            <span class="data-main">{{ document.name }}</span>
            <span><span class="badge" :class="document.status">{{ text(document.status) }}</span></span>
            <span>{{ document.remarks || '—' }}</span>
            <span>{{ date(document.received_at) }}</span>
          </div>
        </div>
      </section>

      <section v-show="activeSection === 'documents' && !editMode" class="record-card">
        <div class="card-heading"><div><h2>Recent document requests</h2><p>Documents the student asked the Registrar to release.</p></div></div>
        <p v-if="!student.recent_document_requests?.length" class="empty-state">No document requests recorded for this student.</p>
        <div v-else class="data-table request-records" role="table">
          <div class="data-row data-head" role="row">
            <strong>Request</strong>
            <strong>Document</strong>
            <strong>Status</strong>
            <strong>Requested</strong>
            <strong>Remarks</strong>
          </div>
          <div v-for="request in student.recent_document_requests" :key="request.id" class="data-row" role="row">
            <span>#{{ request.id }}</span>
            <span class="data-main">{{ request.document }}</span>
            <span><span class="badge" :class="request.status">{{ text(request.status) }}</span></span>
            <span>{{ date(request.request_date) }}</span>
            <span>{{ request.remarks || '—' }}</span>
          </div>
        </div>
      </section>

      <!-- ============ Account & records ============ -->
      <section id="physical-record" v-show="activeSection === 'account' && !editMode" class="record-card physical-location-card">
        <div class="card-heading">
          <div><h2>Paper file location</h2><p>The cabinet and slot where this student's folder is kept.</p></div>
          <div v-if="canManagePhysicalRecords && !locationEditing" class="location-actions">
            <button v-if="physicalLocation" type="button" @click="viewCabinet">View Cabinet</button>
            <button class="primary" type="button" @click="startLocationEdit">{{ physicalLocation ? 'Change Location' : 'Assign Location' }}</button>
          </div>
        </div>

        <dl v-if="physicalLocation && !locationEditing" class="detail-list detail-list-grid">
          <div><dt>Cabinet</dt><dd><strong>{{ physicalLocation.cabinet_slot.cabinet.cabinet_code }}</strong></dd></div>
          <div><dt>Slot</dt><dd><strong>{{ physicalLocation.cabinet_slot.slot_code }}</strong></dd></div>
          <div><dt>Availability</dt><dd>{{ text(student.physical_record_locator?.availability) }}</dd></div>
          <div><dt>Assigned</dt><dd>{{ date(physicalLocation.assigned_at) }}</dd></div>
          <div><dt>Last movement</dt><dd>{{ student.physical_record_locator?.last_moved_at ? new Date(student.physical_record_locator.last_moved_at).toLocaleString() : 'No movement recorded' }}</dd></div>
          <div><dt>Moved by</dt><dd>{{ student.physical_record_locator?.last_moved_by || 'Not recorded' }}</dd></div>
          <div><dt>Remarks</dt><dd :class="{ 'is-empty': !physicalLocation.remarks }">{{ physicalLocation.remarks || 'No remarks' }}</dd></div>
        </dl>
        <p v-else-if="!locationEditing" class="empty-state">No storage place is assigned to this student's paper file yet.</p>

        <form v-if="locationEditing" class="location-form" @submit.prevent="saveLocation">
          <p class="security-note">Changing the physical record location may require password verification.</p>
          <p v-if="locationError" class="save-error" role="alert">{{ locationError }}</p>
          <p v-if="locationLoading" class="empty-state">Loading cabinet slots…</p>
          <template v-else>
            <label>
              Cabinet Slot
              <select v-model="locationForm.cabinet_slot_id" required>
                <option value="" disabled>Select a cabinet slot</option>
                <optgroup v-for="cabinet in activeCabinets" :key="cabinet.id" :label="`Cabinet ${cabinet.cabinet_code}`">
                  <option v-for="slot in cabinet.slots" :key="slot.id" :value="slot.id">{{ slotOptionLabel(slot) }}</option>
                </optgroup>
              </select>
            </label>
            <label>
              Registrar Remarks <span>(optional)</span>
              <textarea v-model.trim="locationForm.remarks" rows="2" maxlength="500"></textarea>
            </label>
            <p v-if="!activeCabinets.length" class="empty-state">No cabinets are available. Create a cabinet from Physical Records first.</p>
            <div class="location-form-actions">
              <button type="button" :disabled="locationSaving" @click="cancelLocationEdit">Cancel</button>
              <button class="primary" type="submit" :disabled="locationSaving || !activeCabinets.length">{{ locationSaving ? 'Saving…' : 'Change Physical Record Location' }}</button>
            </div>
          </template>
        </form>
      </section>

      <section v-if="canManagePhysicalRecords && activation && (activation.prepared || activation.eligible_to_prepare)" v-show="activeSection === 'account' && !editMode" class="record-card account-activation-card" aria-label="Student account activation">
        <div class="card-heading"><div><h2>Account activation</h2><p>Only inactive, never-used student accounts can be prepared. Verify the enrollment email against the original school record first.</p></div></div>
        <p v-if="activationError" role="alert" class="save-error">{{ activationError }}</p>
        <div v-if="activation.eligible_to_prepare" class="account-activation-actions">
          <label>Enrollment record reference <input v-model.trim="activationForm.record_reference" maxlength="120" placeholder="Record or file reference" /></label>
          <label><input v-model="activationForm.email_checked_against_record" type="checkbox" /> I checked the recorded email against the original enrollment record.</label>
          <button class="primary" type="button" :disabled="activationBusy || !activationForm.record_reference || !activationForm.email_checked_against_record" @click="prepareActivation">Prepare account</button>
        </div>
        <div v-if="!activation.claimed" class="account-activation-actions">
          <p>Recorded email: <strong>{{ activation.email }}</strong></p>
          <p>If the student cannot use that email, inspect their physical school ID and confirm their name and student number before updating it.</p>
          <label>Corrected email <input v-model.trim="activationForm.email" type="email" autocomplete="off" /></label>
          <label>ID check reference <input v-model.trim="activationForm.identity_check_reference" maxlength="120" placeholder="Appointment or verification reference" /></label>
          <label><input v-model="activationForm.physical_school_id_checked" type="checkbox" /> I personally checked the physical school ID, name, and student number.</label>
          <button class="primary" type="button" :disabled="activationBusy || !activationForm.physical_school_id_checked || !activationForm.identity_check_reference || !activationForm.email || activationForm.email === activation.email" @click="correctActivationEmail">Save corrected email</button>
        </div>
        <p v-else class="empty-state">This record has already been activated. Use the normal account recovery process for any later email change.</p>
      </section>

      <div v-show="activeSection === 'account' && !editMode" class="account-columns">
        <section class="record-card">
          <div class="card-heading"><div><h2>Portal account</h2><p>The student's sign-in for the CDM Portal.</p></div></div>
          <dl class="detail-list">
            <div><dt>Username</dt><dd :class="{ 'is-empty': !student.account?.username }">{{ text(student.account?.username) }}</dd></div>
            <div><dt>Account role</dt><dd>{{ text(student.account?.role) }}</dd></div>
            <div><dt>Linked to record</dt><dd>{{ student.account?.linked ? 'Linked' : 'Not linked' }}</dd></div>
            <div><dt>Last sign-in</dt><dd :class="{ 'is-empty': !student.account?.last_login }">{{ student.account?.last_login ? date(student.account.last_login) : 'Never signed in' }}</dd></div>
            <div><dt>Must change password</dt><dd>{{ student.account?.is_first_login ? 'Yes, on first sign-in' : 'No' }}</dd></div>
          </dl>
        </section>
        <section class="record-card">
          <div class="card-heading"><div><h2>Record history</h2><p>When this record was made and last changed.</p></div></div>
          <dl class="detail-list">
            <div><dt>Record created</dt><dd>{{ date(student.record_created_at) }}</dd></div>
            <div><dt>Last updated</dt><dd>{{ date(student.record_updated_at) }}</dd></div>
            <div><dt>Created by</dt><dd>{{ text(student.created_by) }}</dd></div>
          </dl>
        </section>
      </div>
    </template>
  </div>
</template>

<style scoped>
/* Calm, readable record page: one identity header, plain tabs, label/value rows.
   Colours come from the app theme so light and dark both work. */
.student-profile {
  --sp-surface: var(--color-surface, #fffdf8);
  --sp-surface-2: var(--surface-2, color-mix(in srgb, var(--sp-surface) 92%, var(--color-border, #d9d4c5)));
  --sp-border: var(--color-border, #d9d4c5);
  --sp-ink: var(--color-eerie-black, #1d211f);
  --sp-muted: var(--color-muted, #5d675f);
  --sp-accent: var(--accent, #10563a);
  --sp-primary: var(--color-dartmouth-green, #10563a);
  --sp-on-primary: var(--text-on-accent, #fff);
  --sp-gold: var(--ledger-gold, #b2873a);
  display: grid;
  gap: 14px;
  min-width: 0;
}
.student-profile button { font: inherit; cursor: pointer; }
.student-profile button:disabled { cursor: not-allowed; opacity: .55; }
.student-profile :is(button, summary):focus-visible { outline: 2px solid var(--sp-accent); outline-offset: 2px; }

.profile-topbar { display: flex; min-height: 22px; }
.profile-back { padding: 0; border: 0; background: none; color: var(--sp-accent); font-weight: 750; }
.profile-back:hover { text-decoration: underline; }

/* Buttons */
.student-profile .primary,
.card-heading button.primary { border: 1px solid var(--sp-primary); background: var(--sp-primary); color: var(--sp-on-primary); }
.hero-actions button,
.card-heading button,
.profile-subsection-heading button,
.location-form-actions button,
.profile-edit-bar button,
.profile-more-actions summary {
  min-height: 40px;
  padding: 8px 15px;
  border: 1px solid var(--sp-border);
  border-radius: 9px;
  background: var(--sp-surface);
  color: var(--sp-accent);
  font-weight: 700;
  white-space: nowrap;
}
.hero-actions .primary, .card-heading .primary, .location-form-actions .primary, .profile-edit-bar .primary {
  border-color: var(--sp-primary); background: var(--sp-primary); color: var(--sp-on-primary);
}

/* Identity header */
.profile-hero {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  gap: 22px;
  align-items: start;
  padding: 22px 24px;
  border: 1px solid var(--sp-border);
  border-top: 4px solid var(--sp-gold);
  border-radius: 14px;
  background: var(--sp-surface);
}
.hero-photo { display: grid; place-items: center; width: 96px; height: 96px; overflow: hidden; border-radius: 16px; background: var(--sp-primary); color: var(--sp-on-primary); font-size: 1.7rem; font-weight: 800; }
.hero-photo img { width: 100%; height: 100%; object-fit: cover; }
.hero-kicker { margin: 0; color: var(--sp-muted); font-size: .72rem; font-weight: 800; letter-spacing: .1em; text-transform: uppercase; }
.hero-identity { align-self: center; }
.hero-identity h1 { margin: 2px 0 2px; color: var(--sp-ink); font-size: clamp(1.45rem, 2.4vw, 1.95rem); line-height: 1.15; overflow-wrap: anywhere; }
.hero-number { margin: 0; color: var(--sp-muted); font-size: .92rem; }
.hero-number strong { color: var(--sp-accent); font-size: 1rem; letter-spacing: .02em; }
.hero-facts { grid-column: 2 / -1; display: grid; grid-template-columns: minmax(200px, 2fr) repeat(3, minmax(110px, 1fr)); gap: 10px; margin: 0; padding: 0; list-style: none; }
.hero-facts li { display: grid; gap: 4px; align-content: start; min-width: 0; padding: 10px 12px; border-radius: 10px; background: var(--sp-surface-2); }
.hero-facts span { color: var(--sp-muted); font-size: .7rem; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; }
.hero-facts strong { color: var(--sp-ink); font-size: .9rem; line-height: 1.35; }
.hero-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; }

.pill { justify-self: start; padding: 3px 10px; border-radius: 999px; background: var(--sp-surface); color: var(--sp-ink); font-size: .8rem !important; }
.pill[data-tone='good'] { background: var(--success-bg, #e3f2e8); color: var(--success, #17613a); }
.pill[data-tone='warn'] { background: var(--warning-bg, #fbefd6); color: var(--warning, #8a5a00); }
.pill[data-tone='bad'] { background: var(--danger-bg, #f9e1df); color: var(--danger, #9c2222); }
.pill[data-tone='info'] { background: var(--info-bg, #e1ecf7); color: var(--info, #1d4f7a); }
.pill[data-tone='neutral'] { border: 1px solid var(--sp-border); color: var(--sp-muted); }

.profile-more-actions { position: relative; z-index: 4; }
.profile-more-actions summary { display: flex; align-items: center; list-style: none; cursor: pointer; }
.profile-more-actions summary::-webkit-details-marker { display: none; }
.profile-more-actions summary::after { content: '▾'; padding-left: 8px; font-size: .8em; }
.profile-more-actions > div { position: absolute; right: 0; top: calc(100% + 6px); display: grid; min-width: 210px; padding: 6px; border: 1px solid var(--sp-border); border-radius: 10px; background: var(--sp-surface); box-shadow: 0 14px 30px rgb(0 0 0 / 16%); }
.profile-more-actions > div button { padding: 10px 12px; border: 0; border-radius: 7px; background: transparent; color: var(--sp-ink); text-align: left; }
.profile-more-actions > div button:hover { background: var(--sp-surface-2); }

/* Edit bar */
.profile-edit-bar { position: sticky; top: 64px; z-index: 4; display: flex; align-items: center; gap: 10px; padding: 12px 16px; border: 1px solid color-mix(in srgb, var(--sp-gold) 60%, var(--sp-border)); border-radius: 12px; background: color-mix(in srgb, var(--sp-gold) 12%, var(--sp-surface)); }
.profile-edit-bar > div { display: grid; gap: 2px; margin-right: auto; }
.profile-edit-bar strong { color: var(--sp-ink); }
.profile-edit-bar span { color: var(--sp-muted); font-size: .84rem; }

/* Section tabs: plain underline tabs, lighter than the workspace bar above them. */
.profile-section-nav { display: flex; gap: 4px; overflow-x: auto; overflow-y: hidden; border-bottom: 1px solid var(--sp-border); }
.profile-section-nav button { position: relative; display: inline-flex; align-items: center; gap: 8px; min-height: 46px; padding: 8px 16px; border: 0; background: transparent; color: var(--sp-muted); font-weight: 700; white-space: nowrap; }
.profile-section-nav button svg { width: 18px; height: 18px; }
.profile-section-nav button:hover { color: var(--sp-ink); }
.profile-section-nav button.active { color: var(--sp-ink); }
.profile-section-nav button.active svg { color: var(--sp-gold); }
.profile-section-nav button.active::after { content: ''; position: absolute; left: 10px; right: 10px; bottom: -1px; height: 3px; border-radius: 3px 3px 0 0; background: var(--sp-gold); }
.section-count { min-width: 20px; padding: 2px 6px; border-radius: 999px; background: var(--warning-bg, #fbefd6); color: var(--warning, #8a5a00); font-size: .72rem; font-weight: 800; text-align: center; }

/* Cards */
.record-card { padding: 20px 22px; border: 1px solid var(--sp-border); border-radius: 14px; background: var(--sp-surface); }
.card-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; margin-bottom: 14px; }
.card-heading h2, .profile-subsection-heading h2 { margin: 0; color: var(--sp-ink); font-size: 1.08rem; }
.card-heading p, .profile-subsection-heading p { margin: 3px 0 0; color: var(--sp-muted); font-size: .86rem; line-height: 1.45; }
.card-heading > :first-child:not(div) { margin: 0; }
.card-heading:has(> h2) { display: block; }

/* Checklist */
.record-health { border-left: 5px solid var(--success, #17613a); }
.record-health.needs_attention { border-left-color: var(--warning, #c58a15); }
.record-health.incomplete { border-left-color: var(--danger, #9c2222); }
.health-heading { display: flex; align-items: center; gap: 14px; }
.health-heading > div { margin-right: auto; }
.health-heading h2 { margin: 0; color: var(--sp-ink); font-size: 1.1rem; }
.health-heading p { margin: 3px 0 0; color: var(--sp-muted); font-size: .88rem; }
.health-icon { display: grid; place-items: center; flex: 0 0 38px; width: 38px; height: 38px; border-radius: 50%; background: var(--success-bg, #e3f2e8); color: var(--success, #17613a); font-size: 1.1rem; font-weight: 900; }
.needs_attention .health-icon { background: var(--warning-bg, #fbefd6); color: var(--warning, #8a5a00); }
.incomplete .health-icon { background: var(--danger-bg, #f9e1df); color: var(--danger, #9c2222); }
.completeness-badge { padding: 5px 11px; border-radius: 999px; font-size: .78rem; font-weight: 800; }
.completeness-badge.complete { background: var(--success-bg); color: var(--success); }
.completeness-badge.needs_attention { background: var(--warning-bg); color: var(--warning); }
.completeness-badge.incomplete { background: var(--danger-bg); color: var(--danger); }
.health-list { display: grid; gap: 6px; margin: 16px 0 0; padding: 0; list-style: none; }
.health-list li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 12px 10px 14px; border: 1px solid var(--sp-border); border-radius: 10px; background: var(--sp-surface-2); color: var(--sp-ink); font-weight: 600; }
.health-list button { flex: 0 0 auto; padding: 6px 12px; border: 1px solid var(--sp-border); border-radius: 8px; background: var(--sp-surface); color: var(--sp-accent); font-size: .84rem; font-weight: 750; }
.health-list button:hover { border-color: var(--sp-accent); }

/* At a glance */
.glance-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.glance { display: grid; gap: 4px; justify-items: start; padding: 14px 16px; border: 1px solid var(--sp-border); border-radius: 12px; background: var(--sp-surface); color: var(--sp-ink); text-align: left; }
.glance:hover { border-color: var(--sp-accent); }
.glance span { color: var(--sp-muted); font-size: .7rem; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; }
.glance strong { font-size: 1.05rem; }
.glance small { color: var(--sp-muted); font-size: .82rem; }
.glance small.warn { color: var(--warning, #8a5a00); font-weight: 700; }
.glance .is-empty { color: var(--warning, #8a5a00); }

.duplicate-warning { padding: 16px 20px; border: 1px solid var(--sp-border); border-radius: 12px; background: var(--warning-bg); color: var(--warning); }
.duplicate-warning p { margin: 5px 0 10px; }
.duplicate-warning button { margin: 4px 8px 0 0; padding: 8px 10px; border: 1px solid currentColor; border-radius: 7px; background: var(--sp-surface); color: inherit; }

/* Label / value rows */
.detail-columns { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 36px; }
.detail-list { display: grid; align-content: start; margin: 0; }
.detail-list > div { display: grid; grid-template-columns: minmax(120px, 38%) minmax(0, 1fr); gap: 12px; align-items: center; padding: 11px 2px; border-bottom: 1px solid var(--sp-border); }
.detail-list > div:last-child { border-bottom: 0; }
.detail-list dt { color: var(--sp-muted); font-size: .86rem; font-weight: 600; }
.detail-list dd { margin: 0; color: var(--sp-ink); font-weight: 600; overflow-wrap: anywhere; }
.detail-list dd.is-empty { color: var(--sp-muted); font-style: italic; font-weight: 400; }
.detail-list-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: 36px; }
.detail-list-grid > div:nth-last-child(2):nth-child(odd) { border-bottom: 0; }
.detail-list-grid .wide { grid-column: 1 / -1; }
.detail-list :is(input, select, textarea) { width: 100%; min-height: 38px; padding: 7px 10px; border: 1px solid var(--sp-border); border-radius: 8px; background: var(--sp-surface); color: var(--sp-ink); font: inherit; font-weight: 500; font-style: normal; }
.detail-list small { display: block; margin-top: 5px; color: var(--danger, #9c2222); font-size: .8rem; font-style: normal; }
.detail-list small.student-status-source,
.detail-list small.field-hint { color: var(--sp-muted); font-weight: 500; line-height: 1.4; }

.academic-help { margin: -4px 0 12px; color: var(--sp-muted); font-size: .85rem; line-height: 1.5; }
.academic-locked-note { margin: 0 0 12px; padding: 10px 12px; border: 1px solid var(--sp-border); border-radius: 8px; background: var(--sp-surface-2); color: var(--sp-muted); font-size: .84rem; }
.academic-correction-form { display: grid; gap: 10px; margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--sp-border); }
.academic-correction-form label { display: grid; gap: 6px; max-width: 650px; font-size: .84rem; font-weight: 700; }
.academic-correction-form textarea { width: 100%; padding: 10px; border: 1px solid var(--sp-border); border-radius: 8px; background: var(--sp-surface); color: var(--sp-ink); font: inherit; }
.academic-correction-form small { color: var(--danger, #9c2222); }
.academic-correction-form p { margin: 0; color: var(--sp-muted); font-size: .8rem; }
.academic-correction-form > div { display: flex; justify-content: flex-end; gap: 8px; }
.academic-correction-form button { padding: 9px 14px; border: 1px solid var(--sp-border); border-radius: 8px; background: var(--sp-surface); color: var(--sp-accent); font-weight: 700; }
.academic-correction-form .academic-save { border-color: var(--sp-primary); background: var(--sp-primary); color: var(--sp-on-primary); }

.profile-subsection-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; margin: 8px 0 0; }

/* Tables */
.data-table { overflow-x: auto; }
.data-row { display: grid; align-items: center; gap: 12px; min-width: 700px; padding: 12px 6px; border-top: 1px solid var(--sp-border); color: var(--sp-ink); }
.data-main { font-weight: 700; }
.document-records .data-row { grid-template-columns: 1.4fr .8fr 1.6fr 1fr; }
.request-records .data-row { grid-template-columns: .5fr 1.4fr .9fr 1fr 1.5fr; }
.data-head { border-top: 0; color: var(--sp-muted); font-size: .74rem; letter-spacing: .04em; text-transform: uppercase; }
.badge { display: inline-block; padding: 4px 10px; border-radius: 999px; background: var(--sp-surface-2); color: var(--sp-muted); font-size: .78rem; font-weight: 700; }
.badge.available, .badge.released, .badge.verified, .badge.completed { background: var(--success-bg); color: var(--success); }
.badge.missing, .badge.rejected, .badge.cancelled { background: var(--danger-bg); color: var(--danger); }
.badge.pending { background: var(--warning-bg); color: var(--warning); }
.badge.processing, .badge.ready_for_release { background: var(--info-bg); color: var(--info); }

/* Paper file and account */
.location-actions, .location-form-actions { display: flex; flex-wrap: wrap; gap: 8px; }
.location-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 13px; }
.location-form label { display: grid; gap: 6px; color: var(--sp-muted); font-size: .82rem; font-weight: 700; }
.location-form label span { font-weight: 400; }
.location-form :is(select, textarea) { width: 100%; min-height: 38px; padding: 7px 10px; border: 1px solid var(--sp-border); border-radius: 8px; background: var(--sp-surface); color: var(--sp-ink); font: inherit; }
.location-form :is(.save-error, .empty-state, .security-note), .location-form-actions { grid-column: 1 / -1; }
.location-form-actions { justify-content: flex-end; }
.account-columns { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
.account-activation-card { display: grid; gap: 12px; }
.account-activation-card .card-heading { margin-bottom: 0; }
.account-activation-actions { display: grid; gap: 10px; max-width: 640px; padding: 14px; border: 1px solid var(--sp-border); border-radius: 10px; background: var(--sp-surface-2); }
.account-activation-actions p { margin: 0; line-height: 1.45; color: var(--sp-ink); }
.account-activation-actions label { display: grid; gap: 5px; color: var(--sp-ink); font-size: .84rem; font-weight: 700; }
.account-activation-actions label:has(input[type=checkbox]) { display: flex; align-items: start; gap: 8px; font-weight: 500; line-height: 1.4; }
.account-activation-actions input:not([type=checkbox]) { width: 100%; min-height: 39px; padding: 8px 10px; border: 1px solid var(--sp-border); border-radius: 8px; background: var(--sp-surface); color: var(--sp-ink); }
.account-activation-actions button { justify-self: start; min-height: 38px; padding: 7px 14px; border-radius: 8px; font-weight: 700; }

.empty-state { margin: 0; color: var(--sp-muted); }
.security-note { margin: 0; color: var(--sp-muted); font-size: .82rem; }
.save-error, .error { margin: 0; padding: 12px; border-radius: 8px; background: var(--danger-bg); color: var(--danger); }
.state { color: var(--sp-muted); text-align: center; }

@media (max-width: 1100px) {
  .profile-hero { grid-template-columns: auto minmax(0, 1fr); }
  .hero-actions { grid-column: 1 / -1; justify-content: flex-start; }
  .hero-facts { grid-column: 1 / -1; grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 820px) {
  .detail-columns, .detail-list-grid, .account-columns, .glance-grid, .location-form { grid-template-columns: 1fr; }
  .detail-list-grid > div:nth-last-child(2):nth-child(odd) { border-bottom: 1px solid var(--sp-border); }
  .detail-columns > .detail-list:first-child > div:last-child { border-bottom: 1px solid var(--sp-border); }
  .profile-edit-bar { flex-wrap: wrap; }
}
@media (max-width: 560px) {
  .profile-hero { grid-template-columns: 1fr; padding: 18px; }
  .hero-photo { width: 76px; height: 76px; }
  .hero-facts { grid-template-columns: 1fr; }
  .card-heading, .health-heading, .profile-subsection-heading { flex-direction: column; align-items: stretch; }
  .detail-list > div { grid-template-columns: 1fr; gap: 3px; }
}
</style>
