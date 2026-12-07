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
    : 'Not available'
const date = (value) =>
  value
    ? new Intl.DateTimeFormat('en-PH', { dateStyle: 'long' }).format(new Date(`${String(value).slice(0, 10)}T00:00:00`))
    : 'Not available'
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

watch(() => route.params.id, loadProfile)
onMounted(loadProfile)
</script>

<template>
  <section class="page-header">
    <button v-if="returnContext" class="contextual-back" type="button" @click="returnToSource">
      {{ returnContext.label }}
    </button>
    <p class="page-kicker">Students / Official record</p>
    <h1 class="page-title">Student record</h1>
    <p class="page-description">Identity, academic history, documents, and account details in one place.</p>
  </section>

  <section v-if="loading" class="record-card state">Loading student profile…</section>
  <section v-else-if="error && !student" class="record-card state error" role="alert">
    {{ error }} <button type="button" @click="loadProfile">Retry</button>
  </section>

  <template v-else-if="student">
    <section class="student-id-card" aria-label="Student identification card">
      <div class="id-card-banner">
        <span>CDM Portal</span>
        <strong>Official student record</strong>
      </div>
      <div class="id-card-body">
        <div class="id-photo-frame">
          <img
            v-if="studentPhoto"
            :src="studentPhoto"
            :alt="`${student.full_name} photo`"
            @error="photoFailed = true"
          />
          <div v-else class="photo-placeholder" aria-label="Student photo placeholder">
            {{ initials }}
          </div>
        </div>
        <div class="id-identity">
          <p class="id-label">Student profile</p>
          <h2>{{ student.full_name }}</h2>
          <p class="id-number">{{ student.student_number }}</p>
          <div class="id-facts">
            <div>
              <span>Course</span>
              <strong>{{ student.course?.code }} — {{ student.course?.name }}</strong>
            </div>
            <div>
              <span>Year Level</span>
              <strong>Year {{ student.year_level }}</strong>
            </div>
            <div>
              <span>Student Status</span>
              <strong>
                <span class="badge student-status">{{ text(student.student_status) }}</span>
              </strong>
            </div>
          </div>
        </div>
        <div class="id-account">
          <span>Account</span>
          <strong>{{ text(student.account_status) }}</strong>
        </div>
      </div>
    </section>

    <StatusToast v-model="success" />
    <p v-if="editMode && error" class="save-error" role="alert">{{ error }}</p>
    <p v-if="editMode" class="security-note">Saving official record changes may require password verification.</p>

    <div class="profile-toolbar">
      <nav class="action-bar" aria-label="Student profile actions">
        <button v-if="!editMode && !returnContext" class="back" type="button" @click="router.push({ name: 'student-management' })">
          ← Students
        </button>
        <button v-if="!editMode" type="button" @click="startEdit">Edit profile</button>
        <button v-if="editMode" type="button" @click="cancelEdit">Cancel</button>
        <button v-if="editMode" class="back" type="button" :disabled="saving" @click="saveChanges">
          {{ saving ? 'Saving…' : 'Save Changes' }}
        </button>
      </nav>
      <details v-if="!editMode" class="profile-more-actions"><summary>More actions</summary><div><button type="button" @click="router.push({ name: 'student-record-reports', query: { search: student.student_number } })">Open reports</button><button type="button" @click="router.push({ name: 'student-documents', params: { id: student.id } })">Open document page</button></div></details>
      <nav v-if="!editMode" class="profile-section-nav" aria-label="Student record sections">
        <button v-for="section in profileSections" :key="section.id" type="button" :class="{ active: activeSection === section.id }" :aria-current="activeSection === section.id ? 'page' : undefined" @click="activeSection = section.id">{{ section.label }}</button>
      </nav>
    </div>

    <section v-show="activeSection === 'overview'" class="record-health" aria-label="Student record completeness">
      <div>
        <p class="section-kicker">Record health</p>
        <h2><span class="completeness-badge" :class="student.record_completeness?.status">{{ student.record_completeness?.label || 'Unavailable' }}</span></h2>
      </div>
      <ul v-if="student.record_completeness?.issues?.length">
        <li v-for="issue in student.record_completeness.issues" :key="issue.key">{{ issue.label }}</li>
      </ul>
      <p v-else>All tracked Student Records information is complete.</p>
    </section>

    <section v-if="canManagePhysicalRecords && activation && (activation.prepared || activation.eligible_to_prepare)" v-show="activeSection === 'account'" class="record-card account-activation-card" aria-label="Student account activation">
      <h2>Account activation</h2>
      <p>Only inactive, never-used student accounts can be prepared. Verify the enrollment email against the original school record first.</p>
      <p v-if="activationError" role="alert" class="save-error">{{ activationError }}</p>
      <div v-if="activation.eligible_to_prepare" class="account-activation-actions">
        <label>Enrollment record reference <input v-model.trim="activationForm.record_reference" maxlength="120" placeholder="Record or file reference" /></label>
        <label><input v-model="activationForm.email_checked_against_record" type="checkbox" /> I checked the recorded email against the original enrollment record.</label>
        <button type="button" :disabled="activationBusy || !activationForm.record_reference || !activationForm.email_checked_against_record" @click="prepareActivation">Prepare account</button>
      </div>
      <div v-if="!activation.claimed" class="account-activation-actions">
        <p>Recorded email: <strong>{{ activation.email }}</strong></p>
        <p>If the student cannot use that email, inspect their physical school ID and confirm their name and student number before updating it.</p>
        <label>Corrected email <input v-model.trim="activationForm.email" type="email" autocomplete="off" /></label>
        <label>ID check reference <input v-model.trim="activationForm.identity_check_reference" maxlength="120" placeholder="Appointment or verification reference" /></label>
        <label><input v-model="activationForm.physical_school_id_checked" type="checkbox" /> I personally checked the physical school ID, name, and student number.</label>
        <button type="button" :disabled="activationBusy || !activationForm.physical_school_id_checked || !activationForm.identity_check_reference || !activationForm.email || activationForm.email === activation.email" @click="correctActivationEmail">Save corrected email</button>
      </div>
      <p v-else>This record has already been activated. Use the normal account recovery process for any later email change.</p>
    </section>

    <section v-if="student.duplicate_warnings?.length" v-show="activeSection === 'overview'" class="duplicate-warning" role="status">
      <strong>Possible duplicate identity — review only</strong>
      <p>This warning does not merge or change records.</p>
      <button v-for="warning in student.duplicate_warnings" :key="warning.student_id" type="button" @click="router.push({ name: 'student-details', params: { id: warning.student_id } })">
        Compare {{ warning.student_number }} · {{ warning.student_name }}
      </button>
    </section>

    <section id="personal-information" v-show="activeSection === 'overview' || editMode" class="record-card">
      <h2>Personal Information</h2>
      <dl class="information-grid">
        <div>
          <dt>First Name</dt>
          <dd>
            <input v-if="editMode" v-model.trim="form.first_name" />
            <template v-else>{{ text(student.profile?.first_name) }}</template>
            <small v-if="validationErrors.first_name">{{ validationErrors.first_name[0] }}</small>
          </dd>
        </div>
        <div>
          <dt>Middle Name</dt>
          <dd>
            <input v-if="editMode" v-model.trim="form.middle_name" />
            <template v-else>{{ text(student.profile?.middle_name) }}</template>
          </dd>
        </div>
        <div>
          <dt>Last Name</dt>
          <dd>
            <input v-if="editMode" v-model.trim="form.last_name" />
            <template v-else>{{ text(student.profile?.last_name) }}</template>
            <small v-if="validationErrors.last_name">{{ validationErrors.last_name[0] }}</small>
          </dd>
        </div>
        <div>
          <dt>Suffix</dt>
          <dd>
            <input v-if="editMode" v-model.trim="form.suffix" />
            <template v-else>{{ text(student.profile?.suffix) }}</template>
          </dd>
        </div>
        <div>
          <dt>Birth Date</dt>
          <dd>
            <input v-if="editMode" v-model="form.birth_date" type="date" />
            <template v-else>{{ date(student.profile?.birth_date) }}</template>
          </dd>
        </div>
        <div>
          <dt>Gender</dt>
          <dd>
            <input v-if="editMode" v-model.trim="form.gender" />
            <template v-else>{{ text(student.profile?.gender) }}</template>
          </dd>
        </div>
        <div>
          <dt>Civil Status</dt>
          <dd>
            <input v-if="editMode" v-model.trim="form.civil_status" />
            <template v-else>{{ text(student.profile?.civil_status) }}</template>
          </dd>
        </div>
        <div>
          <dt>Nationality</dt>
          <dd>
            <input v-if="editMode" v-model.trim="form.nationality" />
            <template v-else>{{ text(student.profile?.nationality) }}</template>
          </dd>
        </div>
      </dl>
    </section>

    <section v-show="activeSection === 'overview' || editMode" class="record-card">
      <h2>Contact Information</h2>
      <dl class="information-grid">
        <div>
          <dt>Email</dt>
          <dd>{{ text(student.profile?.email) }}</dd>
        </div>
        <div>
          <dt>Contact Number</dt>
          <dd>
            <input v-if="editMode" v-model.trim="form.contact_number" />
            <template v-else>{{ text(student.profile?.contact_number) }}</template>
          </dd>
        </div>
        <div class="wide">
          <dt>Complete Address</dt>
          <dd>
            <textarea v-if="editMode" v-model.trim="form.address" rows="2"></textarea>
            <template v-else>{{ text(student.profile?.address) }}</template>
          </dd>
        </div>
      </dl>
    </section>

    <section v-show="activeSection === 'academic' || editMode" class="record-card academic-information-card">
      <div class="section-heading"><div><p class="section-kicker">Student master record</p><h2>Academic Information</h2></div><button v-if="!editMode && !academicEditMode" type="button" :disabled="academicLoading" @click="startAcademicEdit">{{ academicLoading ? 'Loading…' : 'Correct information' }}</button></div>
      <p class="academic-help">Course and curriculum come from the school catalog. Department follows the selected course; term and enrollment status come from enrollment records.</p>
      <p v-if="academicError" class="save-error" role="alert">{{ academicError }}</p>
      <p v-if="academicEditMode && academicOptions.identity_locked" class="academic-locked-note">Enrollment or grades are already linked. Course, curriculum, and year level are locked here; admission date may still be corrected.</p>
      <dl class="information-grid">
        <div>
          <dt>Student Number</dt>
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
          <dt>Year Level</dt>
          <dd><select v-if="academicEditMode" v-model.number="academicForm.year_level" :disabled="academicOptions.identity_locked"><option v-for="level in selectedAcademicCourse?.years || 4" :key="level" :value="level">Year {{ level }}</option></select><template v-else>Year {{ student.current_enrollment?.year_level || student.year_level }}</template><small v-if="academicValidationErrors.year_level">{{ academicValidationErrors.year_level[0] }}</small></dd>
        </div>
        <div>
          <dt>Student Status</dt>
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
          <dd>{{ text(student.semester?.name) }}</dd>
        </div>
        <div>
          <dt>Academic Year</dt>
          <dd>{{ text(student.academic_year?.school_year) }}</dd>
        </div>
        <div>
          <dt>Admission Date</dt>
          <dd><input v-if="academicEditMode" v-model="academicForm.admission_date" type="date" /><template v-else>{{ date(student.admission_date) }}</template><small v-if="academicValidationErrors.admission_date">{{ academicValidationErrors.admission_date[0] }}</small></dd>
        </div>
        <div>
          <dt>Enrollment Status</dt>
          <dd>{{ text(student.enrollment_status) }}</dd>
        </div>
      </dl>
      <form v-if="academicEditMode" class="academic-correction-form" @submit.prevent="saveAcademic"><label>Reason for correction <textarea v-model.trim="academicForm.reason" required minlength="10" maxlength="500" rows="2" placeholder="Briefly cite the source record and why this correction is needed"></textarea><small v-if="academicValidationErrors.reason">{{ academicValidationErrors.reason[0] }}</small></label><p>Saving requires password confirmation and records the change in the audit history.</p><div><button type="button" :disabled="academicSaving" @click="academicEditMode = false">Cancel</button><button class="academic-save" type="submit" :disabled="academicSaving || !academicChanged || !academicForm.course_id || !academicForm.curriculum_id || !academicForm.admission_date || academicForm.reason.trim().length < 10">{{ academicSaving ? 'Saving…' : 'Save correction' }}</button></div></form>
    </section>

    <section v-show="activeSection === 'account'" class="record-card">
      <h2>Account Information</h2>
      <dl class="information-grid">
        <div>
          <dt>Username</dt>
          <dd>{{ text(student.account?.username) }}</dd>
        </div>
        <div>
          <dt>Account Role</dt>
          <dd>{{ text(student.account?.role) }}</dd>
        </div>
        <div>
          <dt>Linked Account Status</dt>
          <dd>{{ student.account?.linked ? 'Linked' : 'Not linked' }}</dd>
        </div>
        <div>
          <dt>Last Login</dt>
          <dd>{{ date(student.account?.last_login) }}</dd>
        </div>
        <div>
          <dt>First Login Required</dt>
          <dd>{{ student.account?.is_first_login ? 'Yes' : 'No' }}</dd>
        </div>
      </dl>
    </section>

    <section v-show="activeSection === 'account'" class="record-card">
      <h2>Registrar Information</h2>
      <dl class="information-grid">
        <div>
          <dt>Record Created</dt>
          <dd>{{ date(student.record_created_at) }}</dd>
        </div>
        <div>
          <dt>Last Updated</dt>
          <dd>{{ date(student.record_updated_at) }}</dd>
        </div>
        <div>
          <dt>Created By</dt>
          <dd>{{ text(student.created_by) }}</dd>
        </div>
      </dl>
    </section>

    <section id="physical-record" v-show="activeSection === 'account'" class="record-card physical-location-card">
      <div class="section-heading">
        <div>
          <p class="section-kicker">Paper records storage</p>
          <h2>Physical Record Location</h2>
        </div>
        <div v-if="canManagePhysicalRecords && !locationEditing" class="location-actions">
          <button v-if="physicalLocation" type="button" @click="viewCabinet">View Cabinet</button>
          <button type="button" @click="startLocationEdit">
            {{ physicalLocation ? 'Change Location' : 'Assign Location' }}
          </button>
        </div>
      </div>

      <div v-if="physicalLocation && !locationEditing" class="location-summary">
        <div>
          <span>Availability</span>
          <strong>{{ text(student.physical_record_locator?.availability) }}</strong>
        </div>
        <div>
          <span>Cabinet</span>
          <strong>{{ physicalLocation.cabinet_slot.cabinet.cabinet_code }}</strong>
        </div>
        <div>
          <span>Slot</span>
          <strong>{{ physicalLocation.cabinet_slot.slot_code }}</strong>
        </div>
        <div>
          <span>Assigned</span>
          <strong>{{ date(physicalLocation.assigned_at) }}</strong>
        </div>
        <div class="location-remarks">
          <span>Remarks</span>
          <strong>{{ physicalLocation.remarks || 'No remarks' }}</strong>
        </div>
        <div>
          <span>Last Movement</span>
          <strong>{{ student.physical_record_locator?.last_moved_at ? new Date(student.physical_record_locator.last_moved_at).toLocaleString() : 'No movement recorded' }}</strong>
        </div>
        <div>
          <span>Moved By</span>
          <strong>{{ student.physical_record_locator?.last_moved_by || 'Not recorded' }}</strong>
        </div>
      </div>
      <p v-else-if="!locationEditing" class="empty-state">No physical record location assigned.</p>

      <form v-if="locationEditing" class="location-form" @submit.prevent="saveLocation">
        <p class="security-note">Changing the physical record location may require password verification.</p>
        <p v-if="locationError" class="save-error" role="alert">
          {{ locationError }}
        </p>
        <p v-if="locationLoading" class="empty-state">Loading cabinet slots…</p>
        <template v-else>
          <label>
            Cabinet Slot
            <select v-model="locationForm.cabinet_slot_id" required>
              <option value="" disabled>Select a cabinet slot</option>
              <optgroup v-for="cabinet in activeCabinets" :key="cabinet.id" :label="`Cabinet ${cabinet.cabinet_code}`">
                <option v-for="slot in cabinet.slots" :key="slot.id" :value="slot.id">
                  {{ slotOptionLabel(slot) }}
                </option>
              </optgroup>
            </select>
          </label>
          <label>
            Registrar Remarks
            <span>(optional)</span>
            <textarea v-model.trim="locationForm.remarks" rows="2" maxlength="500"></textarea>
          </label>
          <p v-if="!activeCabinets.length" class="empty-state">
            No cabinets are available. Create a cabinet from Physical Records first.
          </p>
          <div class="location-form-actions">
            <button type="button" :disabled="locationSaving" @click="cancelLocationEdit">Cancel</button>
            <button class="location-save" type="submit" :disabled="locationSaving || !activeCabinets.length">
              {{ locationSaving ? 'Saving…' : 'Change Physical Record Location' }}
            </button>
          </div>
        </template>
      </form>
    </section>

    <section id="student-documents" v-show="activeSection === 'documents'" class="record-card">
      <div class="section-heading">
        <h2>Document Records</h2>
        <button
          type="button"
          @click="
            router.push({
              name: 'student-documents',
              params: { id: student.id },
            })
          "
        >
          View document page
        </button>
      </div>
      <p v-if="!student.documents?.length" class="empty-state">No StudentDocument records exist for this student.</p>
      <div v-else class="data-table document-records" role="table">
        <div class="data-row data-head" role="row">
          <strong>Document Name</strong>
          <strong>Status</strong>
          <strong>Remarks</strong>
          <strong>Received Date</strong>
        </div>
        <div v-for="document in student.documents" :key="document.id" class="data-row" role="row">
          <span>{{ document.name }}</span>
          <span>
            <span class="badge" :class="document.status">{{ text(document.status) }}</span>
          </span>
          <span>{{ document.remarks || '—' }}</span>
          <span>{{ date(document.received_at) }}</span>
        </div>
      </div>
    </section>

    <div id="academic-history" v-show="activeSection === 'academic'">
      <div class="profile-subsection-heading"><div><p class="section-kicker">Official record</p><h2>Academic history and grades</h2></div><button type="button" @click="showRecordActivity">View activity</button></div>
      <StudentAcademicHistory ref="historyPanel" :student-id="student.id" />
    </div>
    <div v-if="canManagePhysicalRecords" v-show="activeSection === 'academic'"><HistoricalGradesPanel :student-id="student.id" :student-number="student.student_number" /></div>

    <section v-show="activeSection === 'documents'" class="record-card">
      <h2>Recent Document Requests</h2>
      <p v-if="!student.recent_document_requests?.length" class="empty-state">
        No document requests recorded for this student.
      </p>
      <div v-else class="data-table request-records" role="table">
        <div class="data-row data-head" role="row">
          <strong>Request</strong>
          <strong>Document</strong>
          <strong>Status</strong>
          <strong>Request Date</strong>
          <strong>Remarks</strong>
        </div>
        <div v-for="request in student.recent_document_requests" :key="request.id" class="data-row" role="row">
          <span>#{{ request.id }}</span>
          <span>{{ request.document }}</span>
          <span>
            <span class="badge" :class="request.status">{{ text(request.status) }}</span>
          </span>
          <span>{{ date(request.request_date) }}</span>
          <span>{{ request.remarks || '—' }}</span>
        </div>
      </div>
    </section>
  </template>
</template>

<style scoped>
.account-activation-card{display:grid;gap:12px}.account-activation-card>p{margin:0;color:var(--color-muted);line-height:1.5}.account-activation-actions{display:grid;gap:10px;max-width:620px;padding:14px;border:1px solid var(--color-border);border-radius:10px;background:var(--color-surface)}.account-activation-actions p{margin:0;line-height:1.45}.account-activation-actions label{display:grid;gap:5px;font-size:.82rem;font-weight:700}.account-activation-actions label:has(input[type=checkbox]){display:flex;align-items:start;gap:8px;font-weight:500;line-height:1.4}.account-activation-actions input:not([type=checkbox]){width:100%;min-height:39px;padding:8px 10px;border:1px solid var(--color-border);border-radius:7px;background:var(--color-surface)}.account-activation-actions button{justify-self:start;min-height:38px;padding:7px 13px;border:1px solid var(--color-border);border-radius:7px;background:var(--color-dartmouth-green);color:#fff;font-weight:700;cursor:pointer}.account-activation-actions button:disabled{opacity:.55;cursor:not-allowed}
.contextual-back {
  align-items: center;
  align-self: flex-start;
  background: transparent;
  border: 0;
  color: var(--accent);
  cursor: pointer;
  display: inline-flex;
  font-weight: 800;
  margin: 0 0 12px;
  padding: 0;
}
.contextual-back:hover {
  text-decoration: underline;
}
.record-card {
  background: var(--color-surface);
  border: 1px solid var(--color-border);
  border-radius: 12px;
  box-shadow: var(--shadow-soft);
  margin-bottom: 20px;
  padding: 24px;
}
.record-health,
.duplicate-warning {
  background: var(--color-surface);
  border: 1px solid var(--color-border);
  border-radius: 12px;
  box-shadow: var(--shadow-soft);
  margin-bottom: 20px;
  padding: 18px 22px;
}
.record-health { align-items: start; display: grid; gap: 18px; grid-template-columns: minmax(180px, .55fr) 1fr; }
.record-health h2,.record-health p { margin: 4px 0; }
.record-health ul { color: var(--color-muted); margin: 0; padding-left: 20px; }
.completeness-badge { border-radius: 999px; display: inline-flex; font-size: .82rem; padding: 6px 10px; }
.completeness-badge.complete { background: var(--success-bg); color: var(--success); }
.completeness-badge.needs_attention { background: var(--warning-bg); color: var(--warning); }
.completeness-badge.incomplete { background: var(--danger-bg); color: var(--danger); }
.duplicate-warning { background: var(--warning-bg); color: var(--warning); }
.duplicate-warning p { margin: 5px 0 10px; }
.duplicate-warning button { background: var(--color-surface); border: 1px solid currentColor; border-radius: 7px; color: inherit; cursor: pointer; margin: 4px 8px 0 0; padding: 8px 10px; }
.student-id-card {
  background: var(--surface-1);
  border: 1px solid var(--border-color);
  border-radius: 18px;
  box-shadow: 0 14px 32px rgba(16, 86, 50, 0.14);
  margin-bottom: 20px;
  overflow: hidden;
}
.id-card-banner {
  align-items: center;
  background: linear-gradient(90deg, var(--color-dartmouth-green), var(--color-dark-spring-green));
  color: #fff;
  display: flex;
  justify-content: space-between;
  padding: 11px 20px;
}
.id-card-banner span {
  font-weight: 800;
  letter-spacing: 0.04em;
}
.id-card-banner strong {
  color: var(--color-naples-yellow);
  font-size: 0.8rem;
  letter-spacing: 0.12em;
  text-transform: uppercase;
}
.id-card-body {
  align-items: center;
  background: linear-gradient(135deg, var(--surface-1) 0%, var(--surface-2) 72%, color-mix(in srgb, var(--warning-bg) 46%, var(--surface-1)) 100%);
  display: grid;
  gap: 24px;
  grid-template-columns: auto 1fr auto;
  padding: 26px;
}
.id-photo-frame {
  background: var(--surface-3);
  border: 5px solid var(--surface-3);
  border-radius: 14px;
  box-shadow: 0 5px 18px rgba(0, 0, 0, 0.16);
  height: 145px;
  overflow: hidden;
  width: 118px;
}
.id-photo-frame img,
.photo-placeholder {
  height: 100%;
  object-fit: cover;
  width: 100%;
}
.photo-placeholder {
  align-items: center;
  background: var(--color-dartmouth-green);
  color: #fff;
  display: flex;
  font-size: 2rem;
  font-weight: 800;
  justify-content: center;
}
.id-label {
  color: var(--color-muted);
  font-size: 0.72rem;
  font-weight: 800;
  letter-spacing: 0.1em;
  margin: 0;
  text-transform: uppercase;
}
.id-identity h2 {
  color: var(--color-eerie-black);
  font-size: clamp(1.55rem, 3vw, 2.25rem);
  margin: 4px 0;
}
.id-number {
  color: var(--accent);
  font-size: 1rem;
  font-weight: 800;
  margin: 0 0 15px;
}
.id-facts {
  display: grid;
  gap: 10px;
  grid-template-columns: minmax(180px, 2fr) minmax(90px, 0.7fr) minmax(120px, 0.8fr);
}
.id-facts div {
  border-left: 3px solid var(--color-naples-yellow);
  padding-left: 9px;
}
.id-facts span,
.id-account span {
  color: var(--color-muted);
  display: block;
  font-size: 0.7rem;
  font-weight: 800;
  margin-bottom: 3px;
  text-transform: uppercase;
}
.id-facts strong {
  font-size: 0.86rem;
}
.id-account {
  align-self: start;
  background: var(--surface-1);
  border: 1px solid var(--color-border);
  border-radius: 9px;
  padding: 9px 12px;
  text-align: right;
}
.id-account strong {
  color: var(--accent);
  font-size: 0.85rem;
}
.badge {
  border-radius: 999px;
  display: inline-block;
  font-size: 0.78rem;
  font-weight: 700;
  padding: 5px 9px;
}
.student-status,
.badge.available,
.badge.released {
  background: var(--success-bg);
  color: var(--success);
}
.badge.missing,
.badge.rejected,
.badge.cancelled {
  background: var(--danger-bg);
  color: var(--danger);
}
.badge.pending {
  background: var(--warning-bg);
  color: var(--warning);
}
.badge.processing,
.badge.ready_for_release {
  background: var(--info-bg);
  color: var(--info);
}
.action-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 9px;
  margin: 0 0 20px;
}
.action-bar button,
.section-heading button {
  background: var(--color-green-tint);
  border: 1px solid transparent;
  border-radius: 7px;
  color: var(--accent);
  cursor: pointer;
  min-height: 40px;
  padding: 8px 13px;
}
.action-bar .back {
  background: var(--color-dartmouth-green);
  color: #fff;
}
.action-bar button:disabled {
  cursor: not-allowed;
  opacity: 0.58;
}
.record-card h2 {
  font-size: 1.1rem;
  margin: 0 0 18px;
}
.information-grid {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  margin: 0;
}
.information-grid div {
  background: var(--color-anti-flash-white);
  border-radius: 7px;
  min-width: 0;
  padding: 12px;
}
.information-grid dt {
  color: var(--color-muted);
  font-size: 0.75rem;
  font-weight: 700;
}
.information-grid dd {
  margin: 5px 0 0;
  overflow-wrap: anywhere;
}
.information-grid input,
.information-grid select,
.information-grid textarea {
  border: 1px solid var(--color-border);
  border-radius: 5px;
  padding: 7px;
  width: 100%;
}
.information-grid small {
  color: #9c2222;
  display: block;
  margin-top: 5px;
}
/* An explanation, not an error. */
.information-grid small.student-status-source {
  color: var(--text-secondary, #4f5d55);
  font-size: .78rem;
  font-weight: 500;
  line-height: 1.4;
}
.wide {
  grid-column: span 2;
}
.section-heading {
  align-items: center;
  display: flex;
  gap: 12px;
  justify-content: space-between;
}
.section-heading h2 {
  margin-bottom: 0;
}
.section-heading > div h2 {
  margin: 2px 0 0;
}
.section-kicker {
  color: var(--accent);
  font-size: 0.72rem;
  font-weight: 800;
  letter-spacing: 0.09em;
  margin: 0;
  text-transform: uppercase;
}
.location-actions,
.location-form-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 9px;
}
.location-summary {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  margin-top: 18px;
}
.location-summary > div {
  background: linear-gradient(135deg, var(--surface-2), color-mix(in srgb, var(--warning-bg) 38%, var(--surface-1)));
  border: 1px solid var(--color-border);
  border-radius: 9px;
  padding: 13px;
}
.location-summary span {
  color: var(--color-muted);
  display: block;
  font-size: 0.72rem;
  font-weight: 800;
  margin-bottom: 5px;
  text-transform: uppercase;
}
.location-summary strong {
  color: var(--accent);
}
.location-summary .location-remarks {
  grid-column: 1 / -1;
}
.location-form {
  display: grid;
  gap: 13px;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  margin-top: 18px;
}
.location-form label {
  color: var(--color-muted);
  display: grid;
  font-size: 0.8rem;
  font-weight: 700;
  gap: 6px;
}
.location-form label span {
  font-weight: 400;
}
.location-form select,
.location-form textarea {
  width: 100%;
}
.location-form .save-error,
.location-form .empty-state,
.location-form .security-note,
.location-form-actions {
  grid-column: 1 / -1;
}
.location-form-actions {
  justify-content: flex-end;
}
.location-form-actions button {
  background: var(--color-green-tint);
  border: 0;
  border-radius: 7px;
  color: var(--accent);
  cursor: pointer;
  min-height: 40px;
  padding: 8px 13px;
}
.location-form-actions .location-save {
  background: var(--color-dartmouth-green);
  color: #fff;
}
.data-table {
  overflow-x: auto;
}
.data-row {
  align-items: center;
  border-top: 1px solid var(--color-border);
  display: grid;
  gap: 12px;
  min-width: 760px;
  padding: 12px 4px;
}
.document-records .data-row {
  grid-template-columns: 1.3fr 0.7fr 1.7fr 1fr;
}
.request-records .data-row {
  grid-template-columns: 0.5fr 1.4fr 0.9fr 1fr 1.5fr;
}
.data-head {
  border-top: 0;
  color: var(--color-muted);
  font-size: 0.75rem;
  text-transform: uppercase;
}
.empty-state {
  color: var(--color-muted);
  margin: 0;
}
.security-note {
  color: var(--color-muted);
  font-size: 0.82rem;
  margin: -6px 0 14px;
}
.location-form .security-note {
  margin: 0;
}
.success,
.save-error {
  border-radius: 7px;
  margin: 0 0 16px;
  padding: 12px;
}
.success {
  background: var(--success-bg);
  color: var(--success);
}
.save-error,
.error {
  background: var(--danger-bg);
  color: var(--danger);
}
.state {
  color: var(--color-muted);
  text-align: center;
}

@media (max-width: 900px) {
  .id-card-body {
    align-items: start;
    grid-template-columns: auto 1fr;
  }
  .id-account {
    grid-column: 1 / -1;
    justify-self: stretch;
    text-align: left;
  }
  .id-facts {
    grid-template-columns: 1fr 1fr;
  }
}

@media (max-width: 720px) {
  .information-grid,
  .location-summary,
  .location-form {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 520px) {
  .student-id-card,
  .record-card {
    border-radius: 12px;
  }
  .id-card-body {
    grid-template-columns: 1fr;
    padding: 20px;
  }
  .id-photo-frame {
    height: 132px;
    width: 106px;
  }
  .id-facts,
  .information-grid,
  .location-summary,
  .location-form {
    grid-template-columns: 1fr;
  }
  .wide {
    grid-column: auto;
  }
  .action-bar button {
    flex: 1;
  }
  .section-heading {
    align-items: stretch;
    flex-direction: column;
  }
  .location-summary .location-remarks,
  .location-form .save-error,
  .location-form .empty-state,
  .location-form-actions {
    grid-column: auto;
  }
  .location-actions button,
  .location-form-actions button {
    flex: 1;
  }
}

/* Focused record workspace: identity first, one task area at a time. */
.student-id-card { box-shadow: 0 8px 24px rgba(16, 86, 50, .07); margin-bottom: 14px; }
.id-card-banner { padding: 8px 20px; background: var(--color-dartmouth-green); }
.id-card-banner span { font-size: .8rem; }
.id-card-banner strong { font-size: .68rem; }
.id-card-body { gap: 18px; padding: 18px 22px; background: var(--color-surface); }
.id-photo-frame { width: 72px; height: 72px; border: 0; border-radius: 14px; box-shadow: none; }
.photo-placeholder { font-size: 1.35rem; }
.id-identity h2 { font-size: clamp(1.4rem, 2.5vw, 1.8rem); margin: 1px 0; }
.id-number { font-size: .88rem; margin-bottom: 10px; }
.id-facts { grid-template-columns: minmax(150px, 1.7fr) minmax(80px, .55fr) minmax(110px, .7fr); gap: 12px; }
.id-facts div { border-left: 0; padding-left: 0; }
.id-facts span { font-size: .65rem; }
.id-account { align-self: center; text-align: left; box-shadow: none; }
.profile-toolbar { display: grid; grid-template-columns: 1fr auto; gap: 12px; margin-bottom: 18px; }
.profile-toolbar .action-bar { margin: 0; }
.profile-toolbar .action-bar button, .profile-more-actions summary { background: var(--color-surface); border: 1px solid var(--color-border); border-radius: 9px; color: var(--accent); font-weight: 700; }
.profile-toolbar .action-bar .back { background: var(--color-dartmouth-green); border-color: var(--color-dartmouth-green); color: #fff; }
.profile-more-actions { position: relative; z-index: 3; }
.profile-more-actions summary { cursor: pointer; display: flex; align-items: center; min-height: 40px; padding: 8px 13px; list-style: none; }
.profile-more-actions summary::-webkit-details-marker { display: none; }
.profile-more-actions summary::after { content: '⌄'; padding-left: 8px; }
.profile-more-actions > div { position: absolute; right: 0; top: calc(100% + 5px); display: grid; min-width: 205px; padding: 5px; border: 1px solid var(--color-border); border-radius: 10px; background: var(--color-surface); box-shadow: 0 12px 30px rgba(0,0,0,.12); }
.profile-more-actions button { border: 0; border-radius: 6px; padding: 10px; background: transparent; color: var(--color-eerie-black); font: inherit; text-align: left; cursor: pointer; }
.profile-more-actions button:hover { background: var(--color-green-tint); }
.profile-section-nav { grid-column: 1 / -1; display: flex; gap: 5px; overflow-x: auto; padding: 5px; border: 1px solid var(--color-border); border-radius: 11px; background: var(--color-surface); }
.profile-section-nav button { flex: 1 0 auto; min-height: 40px; padding: 8px 14px; border: 0; border-radius: 8px; background: transparent; color: var(--color-muted); font: inherit; font-weight: 700; cursor: pointer; white-space: nowrap; }
.profile-section-nav button:hover { background: var(--color-green-tint); color: var(--accent); }
.profile-section-nav button.active { background: var(--color-dartmouth-green); color: #fff; }
.profile-section-nav button:focus-visible, .profile-more-actions summary:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
.record-card, .record-health { box-shadow: none; }
.information-grid div { background: var(--surface-2, var(--color-anti-flash-white)); border: 1px solid var(--color-border); border-radius: 9px; }
.record-health { grid-template-columns: minmax(150px, .35fr) 1fr; }
.record-health ul { display: grid; gap: 5px; }
.profile-subsection-heading { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin: 22px 0 12px; }
.profile-subsection-heading h2 { margin: 3px 0 0; font-size: 1.2rem; }
.profile-subsection-heading button { border: 1px solid var(--color-border); border-radius: 8px; padding: 8px 12px; background: var(--color-surface); color: var(--accent); font: inherit; font-weight: 700; cursor: pointer; }
.academic-information-card .section-heading { margin-bottom: 9px; }
.academic-help { margin: 0 0 16px; color: var(--color-muted); font-size: .85rem; line-height: 1.5; }
.academic-locked-note { margin: 0 0 14px; padding: 10px 12px; border: 1px solid var(--color-border); border-radius: 8px; background: var(--surface-2); color: var(--color-muted); font-size: .84rem; }
.academic-correction-form { display: grid; gap: 10px; margin-top: 18px; padding-top: 16px; border-top: 1px solid var(--color-border); }
.academic-correction-form label { display: grid; gap: 6px; max-width: 650px; font-size: .84rem; font-weight: 700; }
.academic-correction-form textarea { width: 100%; border: 1px solid var(--color-border); border-radius: 8px; padding: 10px; background: var(--color-surface); color: var(--color-eerie-black); font: inherit; }
.academic-correction-form small { color: #9c2222; }
.academic-correction-form p { margin: 0; color: var(--color-muted); font-size: .8rem; }
.academic-correction-form > div { display: flex; justify-content: flex-end; gap: 8px; }
.academic-correction-form button { border: 1px solid var(--color-border); border-radius: 8px; padding: 9px 14px; background: var(--color-surface); color: var(--accent); font: inherit; font-weight: 700; cursor: pointer; }
.academic-correction-form .academic-save { border-color: var(--color-dartmouth-green); background: var(--color-dartmouth-green); color: #fff; }
.academic-correction-form button:disabled { opacity: .55; cursor: not-allowed; }
@media (max-width: 700px) { .profile-toolbar { grid-template-columns: 1fr auto; } .id-card-body { grid-template-columns: auto 1fr; } .id-account { grid-column: 1 / -1; } .id-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 520px) { .id-card-body { grid-template-columns: auto 1fr; padding: 16px; } .id-facts { grid-template-columns: 1fr; } .profile-toolbar .action-bar button { flex: initial; } .record-health { grid-template-columns: 1fr; } .profile-section-nav button { flex-grow: 0; } }
</style>
