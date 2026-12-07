<script setup>
import StatusToast from '../../components/StatusToast.vue'
// Registrar workbench ("Petition classes"): endorsed retake and opening petitions grouped by subject,
// program, curriculum and term. One published class can serve several students; each add or drop is a
// separate, reasoned amendment.
import { computed, onMounted, ref, watch } from 'vue'
import { apiClient } from '../../services/apiClient'
import { safeError } from './enrollment'
import { announcePetitionChange, isRetake, studentName } from './petitions'
import EnrollmentLoad from './EnrollmentLoad.vue'

// A petition from the Requests tab whose group should open first.
const props = defineProps({ focus: { type: Object, default: null } })

const base = '/enrollment/academic/back-subjects'
const REASON_MIN = 8
const days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']
const blankSchedule = () => ({ section_id: '', professor_id: '', day: 'Monday', start_time: '', end_time: '', room: '' })

const groups = ref(null)
const groupPage = ref(1)
const groupSearch = ref('')
const groupType = ref('')
const selected = ref(null)
const detail = ref(null)
const studentPage = ref(1)
const sections = ref([])
const professors = ref([])
const professorPage = ref(1)
const professorLastPage = ref(1)
const loadingGroups = ref(false)
const loadingDetail = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const setupOpen = ref(false)
const sectionFormOpen = ref(false)
const newSection = ref({ section_name: '', capacity: 40 })
const schedule = ref(blankSchedule())
const assignmentChoices = ref({})
const reasons = ref({})
const confirmations = ref({})
const reviewNotes = ref({})
const reviewConfirmations = ref({})
const publishConfirmations = ref({})
const openLoad = ref(null)
let detailSequence = 0

const busy = computed(() => saving.value || loadingDetail.value)
const groupKey = group => [group.period_id, group.subject_id, group.course_id, group.curriculum_id].join(':')
const params = group => ({ period_id: group.period_id, subject_id: group.subject_id, course_id: group.course_id, curriculum_id: group.curriculum_id })
const plural = (count, word) => `${count} ${word}${Number(count) === 1 ? '' : 's'}`
const publishedOfferings = computed(() => detail.value?.offerings?.filter(row => row.publication_state === 'published') || [])
const sortedProfessors = computed(() => [...professors.value].sort((a, b) => professorName(a).localeCompare(professorName(b))))
const scheduleReady = computed(() => schedule.value.section_id && schedule.value.professor_id && schedule.value.start_time
  && schedule.value.end_time && schedule.value.room.trim())
const reasonReady = id => (reasons.value[id]?.trim().length || 0) >= REASON_MIN

function professorName(professor) {
  return [professor?.user?.profile?.first_name, professor?.user?.profile?.last_name].filter(Boolean).join(' ') || professor?.employee_number || 'Professor'
}
const meetingText = offering => offering.meetings?.map(m => `${m.day.slice(0, 3)} ${m.start_time?.slice(0, 5)}–${m.end_time?.slice(0, 5)}`).join(', ') || 'Meeting not set'
const publicationLabel = state => ({ published: 'Published', changes_pending: 'Changes not published' }[state] || 'Draft')

function studentState(petition) {
  if (petition.status === 'pending') return { label: 'Needs review', tone: 'wait' }
  if (petition.status === 'declined') return { label: 'Declined', tone: 'muted' }
  if (petition.subject_status === 'enrolled') return { label: 'In class', tone: 'good' }
  if (petition.subject_status === 'dropped') return { label: 'Dropped', tone: 'muted' }
  if (petition.enrollment_state === 'enrolled') return { label: 'Ready to add', tone: 'good' }
  if (petition.enrollment_state === 'approved_application') return { label: 'Finalize enrollment first', tone: 'wait' }
  return { label: 'No approved enrollment', tone: 'muted' }
}
const canAmend = petition => petition.status === 'endorsed' && petition.enrollment_state === 'enrolled'
  && (petition.subject_status === 'enrolled' ? petition.can_drop : !petition.enrollment_subject_id)

async function loadGroups() {
  loadingGroups.value = true; error.value = ''
  try {
    const response = await apiClient.get(base, { params: { page: groupPage.value, search: groupSearch.value.trim(), petition_type: groupType.value || undefined } })
    groups.value = response.data.data
  } catch (cause) { error.value = safeError(cause) }
  finally { loadingGroups.value = false }
}

async function loadDetail() {
  if (!selected.value) return
  const sequence = ++detailSequence
  loadingDetail.value = true; error.value = ''
  try {
    const response = await apiClient.get(`${base}/group`, { params: { ...params(selected.value), page: studentPage.value } })
    // A slower answer for a previously selected subject must not replace the current one.
    if (sequence === detailSequence) detail.value = response.data.data
  } catch (cause) { if (sequence === detailSequence) error.value = safeError(cause) }
  finally { if (sequence === detailSequence) loadingDetail.value = false }
}

async function loadSections() {
  if (!selected.value || !detail.value) return
  try {
    const response = await apiClient.get('/enrollment/academic/sections', { params: {
      course_id: selected.value.course_id,
      curriculum_id: selected.value.curriculum_id,
      academic_year_id: detail.value.period.academic_year_id,
      semester_id: detail.value.period.semester_id,
      year_level: detail.value.subject.year_level,
      status: 'open',
    } })
    sections.value = response.data.data.data || []
  } catch (cause) { error.value = safeError(cause) }
}

async function loadProfessors(more = false) {
  try {
    const response = await apiClient.get('/enrollment/academic/options', { params: { page: more ? professorPage.value + 1 : 1 } })
    const page = response.data.data.professors
    professors.value = more ? [...professors.value, ...page.data] : page.data
    professorPage.value = page.current_page
    professorLastPage.value = page.last_page || 1
  } catch (cause) { error.value = safeError(cause) }
}

async function selectGroup(group) {
  selected.value = group; detail.value = null; studentPage.value = 1; openLoad.value = null; notice.value = ''
  reasons.value = {}; confirmations.value = {}; assignmentChoices.value = {}
  reviewNotes.value = {}; reviewConfirmations.value = {}; publishConfirmations.value = {}
  sections.value = []; schedule.value = blankSchedule(); sectionFormOpen.value = false; setupOpen.value = false
  await loadDetail()
  if (detail.value && selected.value === group) {
    await Promise.all([loadSections(), professors.value.length ? null : loadProfessors()])
    setupOpen.value = !detail.value.offerings.length
  }
}

async function refresh() {
  notice.value = ''
  await Promise.all([loadGroups(), loadDetail()])
}

async function run(task) {
  if (saving.value || !selected.value) return
  saving.value = true; error.value = ''; notice.value = ''
  try { await task() } catch (cause) { error.value = safeError(cause) }
  finally { saving.value = false }
}

const createSection = () => run(async () => {
  const response = await apiClient.post('/enrollment/academic/sections', {
    course_id: Number(selected.value.course_id), curriculum_id: Number(selected.value.curriculum_id),
    academic_year_id: Number(detail.value.period.academic_year_id), semester_id: Number(detail.value.period.semester_id),
    section_name: newSection.value.section_name.trim(), year_level: Number(detail.value.subject.year_level),
    capacity: Number(newSection.value.capacity), status: 'open',
  })
  await loadSections()
  schedule.value.section_id = response.data.data.id
  sectionFormOpen.value = false; newSection.value = { section_name: '', capacity: 40 }
  notice.value = 'Section created and selected. Add the professor and meeting next.'
})

const createSchedule = () => run(async () => {
  const payload = { ...schedule.value, section_id: Number(schedule.value.section_id),
    subject_id: Number(detail.value.subject.id), professor_id: Number(schedule.value.professor_id), room: schedule.value.room.trim() }
  const availability = await apiClient.post('/enrollment/academic/schedules/availability', {
    section_id: payload.section_id, subject_id: payload.subject_id, professor_id: payload.professor_id,
    room: payload.room, meetings: [{ day: payload.day, start_time: payload.start_time, end_time: payload.end_time }],
  })
  if (!availability.data.data.available) throw new Error('This meeting conflicts with another class, professor, or room. Choose a different time.')
  await apiClient.post('/enrollment/academic/schedules', payload)
  schedule.value = { ...blankSchedule(), section_id: schedule.value.section_id, professor_id: schedule.value.professor_id }
  setupOpen.value = false
  notice.value = 'Class saved as a draft. Check it, then publish it below.'
  await loadDetail()
})

const publish = offering => run(async () => {
  if (!publishConfirmations.value[offering.id]) return
  await apiClient.post(`/enrollment/academic/schedules/${offering.id}/publish`, { version: offering.version, confirmed: true })
  publishConfirmations.value[offering.id] = false
  notice.value = 'Schedule published. You can now add endorsed students to this class.'
  await loadDetail()
})

const amend = (petition, action) => run(async () => {
  if (!confirmations.value[petition.id] || !reasonReady(petition.id)) return
  await apiClient.post(`${base}/petitions/${petition.id}/amend`, {
    action, assignment_id: action === 'add' ? Number(assignmentChoices.value[petition.id]) : null,
    reason: reasons.value[petition.id].trim(), confirmed: true,
  })
  confirmations.value[petition.id] = false; reasons.value[petition.id] = ''
  notice.value = action === 'add'
    ? `${studentName(petition.student)} was added to the class.`
    : `The subject was dropped from ${studentName(petition.student)}’s current load. The petition can now be reopened in Requests if needed.`
  announcePetitionChange()
  await loadDetail()
})

const review = (petition, decision) => run(async () => {
  if (!reviewConfirmations.value[petition.id]) return
  await apiClient.patch(`/enrollment/academic/petitions/${petition.id}/review`, {
    decision, review_note: reviewNotes.value[petition.id]?.trim() || null,
  })
  reviewConfirmations.value[petition.id] = false; reviewNotes.value[petition.id] = ''
  notice.value = decision === 'endorsed' ? 'Petition endorsed. Add the student once their enrollment is finalized.' : 'Petition declined. The student can send it again this term.'
  announcePetitionChange()
  await Promise.all([loadDetail(), loadGroups()])
})

async function searchGroups() { groupPage.value = 1; await loadGroups() }
const typeSummary = group => [Number(group.retake_count) && `${group.retake_count} retake`, Number(group.opening_count) && `${group.opening_count} opening`].filter(Boolean).join(' · ')

/** Opens the group of a petition chosen in the Requests tab. */
async function openFocus(petition) {
  if (!petition?.student) return
  await selectGroup({
    period_id: petition.enrollment_period_id, subject_id: petition.subject_id,
    course_id: petition.student.course_id, curriculum_id: petition.student.curriculum_id,
    subject_code: petition.subject?.subject_code, subject_name: petition.subject?.subject_name,
    course_code: petition.student.course?.course_code, school_year: petition.period?.academic_year?.school_year,
    semester_name: petition.period?.semester?.semester_name,
  })
}
watch(() => props.focus, openFocus)
async function changeStudentPage(page) { studentPage.value = page; await loadDetail() }
async function changeGroupPage(page) { groupPage.value = page; await loadGroups() }
onMounted(() => { loadGroups(); openFocus(props.focus) })
</script>

<template>
  <section class="back-workbench" aria-labelledby="back-workbench-title">
    <header class="back-header">
      <div>
        <h2 id="back-workbench-title">Petition classes</h2>
        <p>Set up one class for students who petitioned the same subject, then add each endorsed student.</p>
      </div>
      <button type="button" class="back-quiet" :disabled="loadingGroups || busy" @click="refresh">Refresh</button>
    </header>
    <p v-if="error" class="back-message back-error" role="alert">{{ error }}</p>
    <StatusToast v-model="notice" />

    <div class="back-layout">
      <aside class="back-groups" aria-label="Subjects with petitions">
        <form class="back-search" role="search" @submit.prevent="searchGroups">
          <label for="back-group-search">Find subject or program</label>
          <div>
            <input id="back-group-search" v-model="groupSearch" type="search" maxlength="100" placeholder="Code or program">
            <button type="submit" :disabled="loadingGroups">Search</button>
          </div>
          <label for="back-group-type">Request type</label>
          <select id="back-group-type" v-model="groupType" @change="searchGroups">
            <option value="">Retakes and openings</option>
            <option value="retake">Retakes only</option>
            <option value="opening">Openings only</option>
          </select>
        </form>
        <p v-if="loadingGroups && !groups" class="back-muted">Loading petition subjects…</p>
        <p v-else-if="groups && !groups.data.length" class="back-muted">No petitions match this search.</p>
        <ul v-else class="back-group-list">
          <li v-for="group in groups?.data || []" :key="groupKey(group)">
            <button type="button" class="back-group" :aria-current="selected && groupKey(selected) === groupKey(group) ? 'true' : undefined" @click="selectGroup(group)">
              <span class="back-group-top"><strong>{{ group.subject_code }}</strong><span class="back-count" :class="{ 'is-ready': Number(group.endorsed_count) > 0 }">{{ group.endorsed_count }}/{{ group.petition_count }}</span></span>
              <span class="back-group-name">{{ group.subject_name }}</span>
              <small>{{ group.course_code }} · {{ group.school_year }} · {{ group.semester_name }}</small>
              <small>{{ plural(group.endorsed_count, 'endorsed request') }} of {{ group.petition_count }}<template v-if="typeSummary(group)"> · {{ typeSummary(group) }}</template></small>
            </button>
          </li>
        </ul>
        <nav v-if="groups?.last_page > 1" class="back-pages" aria-label="Petition subject pages">
          <button type="button" :disabled="loadingGroups || groupPage <= 1" @click="changeGroupPage(groupPage - 1)">‹ Previous</button>
          <span>{{ groupPage }} of {{ groups.last_page }}</span>
          <button type="button" :disabled="loadingGroups || groupPage >= groups.last_page" @click="changeGroupPage(groupPage + 1)">Next ›</button>
        </nav>
      </aside>

      <div v-if="!selected" class="back-empty">
        <strong>Choose a subject</strong>
        <p>Its class, schedule and petitioning students will appear here.</p>
      </div>
      <div v-else-if="!detail" class="back-empty" aria-live="polite">
        <p>{{ loadingDetail ? `Loading ${selected.subject_code || 'subject'}…` : 'This subject could not be loaded.' }}</p>
        <button v-if="!loadingDetail" type="button" class="back-quiet" @click="loadDetail">Try again</button>
      </div>
      <div v-else class="back-detail" :aria-busy="loadingDetail ? 'true' : 'false'">
        <header class="back-title">
          <small>{{ selected.course_code }} · {{ selected.school_year }} · {{ selected.semester_name }} · Year {{ detail.subject.year_level }}</small>
          <h3>{{ detail.subject.subject_code }} — {{ detail.subject.subject_name }}</h3>
        </header>

        <section class="back-step" aria-labelledby="back-offering-title">
          <div class="back-step-title">
            <small>Step 1</small>
            <h4 id="back-offering-title">Class and schedule</h4>
            <p>Publish a class before adding students. One class can take every endorsed student.</p>
          </div>
          <ul v-if="detail.offerings.length" class="back-offerings">
            <li v-for="offering in detail.offerings" :key="offering.id" class="back-offering">
              <div class="back-offering-info">
                <p class="back-offering-head"><strong>{{ offering.section?.section_name }}</strong><span class="back-state" :class="offering.publication_state === 'published' ? 'is-good' : 'is-wait'">{{ publicationLabel(offering.publication_state) }}</span></p>
                <p>{{ professorName(offering.professor) }} · {{ meetingText(offering) }} · {{ offering.room || 'Room not set' }}</p>
                <small>{{ offering.occupied_count }} of {{ offering.section?.capacity }} seats taken or reserved<template v-if="offering.retake_count"> · {{ offering.retake_count }} retaking here</template></small>
              </div>
              <div v-if="offering.publication_state !== 'published'" class="back-publish">
                <label class="back-check"><input v-model="publishConfirmations[offering.id]" type="checkbox"> Professor, room and time are correct</label>
                <button type="button" class="back-primary" :disabled="busy || !publishConfirmations[offering.id]" @click="publish(offering)">Publish</button>
              </div>
            </li>
          </ul>
          <p v-else class="back-muted">No class is set up for this subject yet.</p>

          <details class="back-setup" :open="setupOpen" @toggle="setupOpen = $event.target.open">
            <summary>{{ detail.offerings.length ? 'Add another class' : 'Set up a class' }}</summary>
            <div class="back-setup-body">
              <fieldset class="back-fieldset">
                <legend>Section</legend>
                <div class="back-row">
                  <label class="back-grow">Teaching section
                    <select v-model="schedule.section_id">
                      <option value="">{{ sections.length ? 'Choose a section' : 'No open section for this year level' }}</option>
                      <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.section_name }} · {{ plural(section.capacity, 'seat') }}</option>
                    </select>
                  </label>
                  <button type="button" class="back-quiet" :aria-expanded="sectionFormOpen ? 'true' : 'false'" @click="sectionFormOpen = !sectionFormOpen">{{ sectionFormOpen ? 'Cancel' : 'New section' }}</button>
                </div>
                <form v-if="sectionFormOpen" class="back-row back-inset" @submit.prevent="createSection">
                  <label class="back-grow">Section name<input v-model="newSection.section_name" maxlength="20" required placeholder="e.g. BSIT-1R"></label>
                  <label class="back-narrow">Capacity<input v-model.number="newSection.capacity" type="number" min="1" max="65535" required></label>
                  <button type="submit" class="back-primary" :disabled="busy || !newSection.section_name.trim()">Create section</button>
                </form>
              </fieldset>
              <form class="back-fieldset" @submit.prevent="createSchedule">
                <fieldset>
                  <legend>Professor and meeting</legend>
                  <div class="back-meeting-grid">
                    <label class="back-prof">Professor
                      <select v-model="schedule.professor_id" required>
                        <option value="">Choose a professor</option>
                        <option v-for="professor in sortedProfessors" :key="professor.id" :value="professor.id">{{ professorName(professor) }}</option>
                      </select>
                    </label>
                    <label>Day<select v-model="schedule.day"><option v-for="day in days" :key="day">{{ day }}</option></select></label>
                    <label>Starts<input v-model="schedule.start_time" type="time" required></label>
                    <label>Ends<input v-model="schedule.end_time" type="time" required></label>
                    <label>Room<input v-model="schedule.room" maxlength="50" required placeholder="Room or lab"></label>
                  </div>
                  <div class="back-actions">
                    <button v-if="professorPage < professorLastPage" type="button" class="back-link" @click="loadProfessors(true)">Load more professors</button>
                    <button type="submit" class="back-primary" :disabled="busy || !scheduleReady">Save as draft</button>
                  </div>
                </fieldset>
              </form>
            </div>
          </details>
        </section>

        <section class="back-step" aria-labelledby="back-students-title">
          <div class="back-step-title">
            <small>Step 2</small>
            <h4 id="back-students-title">Students ({{ detail.petitions.total ?? detail.petitions.data.length }})</h4>
            <p>Endorsing does not enroll anyone. Each add or drop needs a reason and your confirmation.</p>
          </div>
          <p v-if="!detail.petitions.data.length" class="back-muted">No students in this group.</p>
          <ul class="back-students">
            <li v-for="petition in detail.petitions.data" :key="petition.id" class="back-student">
              <div class="back-student-top">
                <div>
                  <strong>{{ studentName(petition.student) || 'Student' }}</strong>
                  <small>{{ petition.student?.student_number }} · <template v-if="isRetake(petition)">Retake · {{ petition.failure_source_type === 'verified_historical' ? 'failed grade verified by the Registrar' : 'failed grade on official record' }}</template><template v-else>Asked to open this subject</template></small>
                </div>
                <span class="back-state" :class="`is-${studentState(petition).tone}`">{{ studentState(petition).label }}</span>
              </div>
              <p v-if="petition.reason" class="back-quote">“{{ petition.reason }}”</p>

              <form v-if="canAmend(petition)" class="back-amend" @submit.prevent="amend(petition, petition.enrollment_subject_id ? 'drop' : 'add')">
                <label v-if="!petition.enrollment_subject_id">Class
                  <select :value="assignmentChoices[petition.id] || ''" required @change="assignmentChoices[petition.id] = $event.target.value">
                    <option value="">{{ publishedOfferings.length ? 'Choose a published class' : 'Publish a class first' }}</option>
                    <option v-for="offering in publishedOfferings" :key="offering.id" :value="offering.id">{{ offering.section?.section_name }} · {{ professorName(offering.professor) }}</option>
                  </select>
                </label>
                <label :class="{ 'back-span-2': petition.enrollment_subject_id }">Reason
                  <input v-model="reasons[petition.id]" maxlength="1000" :minlength="REASON_MIN" required :placeholder="petition.enrollment_subject_id ? 'Why drop this subject?' : 'Why add this student?'">
                </label>
                <label class="back-check back-span-2"><input v-model="confirmations[petition.id]" type="checkbox"> I reviewed this student’s record and want to {{ petition.enrollment_subject_id ? 'drop' : 'add' }} this subject</label>
                <div class="back-actions back-span-2">
                  <small v-if="reasons[petition.id]?.trim() && !reasonReady(petition.id)" class="back-muted">Write at least {{ REASON_MIN }} characters.</small>
                  <button type="submit" :class="petition.enrollment_subject_id ? 'back-danger' : 'back-primary'"
                    :disabled="busy || !confirmations[petition.id] || !reasonReady(petition.id) || (!petition.enrollment_subject_id && !assignmentChoices[petition.id])">{{ petition.enrollment_subject_id ? 'Drop subject' : 'Add to class' }}</button>
                </div>
              </form>
              <div v-else-if="petition.status === 'endorsed' && petition.enrollment_state === 'approved_application'" class="back-finalize">
                <div class="back-inline">
                  <p class="back-muted">Finalize this student’s enrollment first, then come back to add the back subject.</p>
                  <button type="button" class="back-quiet" :aria-expanded="openLoad === petition.id ? 'true' : 'false'" @click="openLoad = openLoad === petition.id ? null : petition.id">{{ openLoad === petition.id ? 'Close enrollment' : 'Finalize enrollment' }}</button>
                </div>
                <EnrollmentLoad v-if="openLoad === petition.id && petition.application_id" :application-id="Number(petition.application_id)" @changed="loadDetail" />
              </div>
              <form v-else-if="petition.status === 'pending'" class="back-amend" @submit.prevent>
                <label class="back-span-2">Review note (optional)<input v-model="reviewNotes[petition.id]" maxlength="1000" placeholder="Context for the student"></label>
                <label class="back-check back-span-2"><input v-model="reviewConfirmations[petition.id]" type="checkbox"> {{ isRetake(petition) ? 'I checked the recorded failed grade' : 'I checked the student’s curriculum and the reason' }}</label>
                <div class="back-actions back-span-2">
                  <button type="button" class="back-quiet" :disabled="busy || !reviewConfirmations[petition.id]" @click="review(petition, 'declined')">Decline</button>
                  <button type="button" class="back-primary" :disabled="busy || !reviewConfirmations[petition.id]" @click="review(petition, 'endorsed')">{{ isRetake(petition) ? 'Endorse retake' : 'Endorse opening' }}</button>
                </div>
              </form>
              <p v-else-if="petition.status === 'declined'" class="back-muted">Declined. Reopen it in Requests if this decision should change.</p>
              <p v-else-if="petition.subject_status === 'dropped'" class="back-muted">Dropped by an earlier amendment. Check the enrollment history before re-enrolling.</p>
              <p v-else-if="petition.subject_status === 'enrolled'" class="back-muted">Already in a class for this subject.</p>
              <p v-else-if="petition.enrollment_state === 'not_finalized'" class="back-muted">The student needs an approved enrollment application for this term first.</p>
            </li>
          </ul>
          <nav v-if="detail.petitions.last_page > 1" class="back-pages" aria-label="Student pages">
            <button type="button" :disabled="busy || studentPage <= 1" @click="changeStudentPage(studentPage - 1)">‹ Previous</button>
            <span>{{ studentPage }} of {{ detail.petitions.last_page }}</span>
            <button type="button" :disabled="busy || studentPage >= detail.petitions.last_page" @click="changeStudentPage(studentPage + 1)">Next ›</button>
          </nav>
        </section>
      </div>
    </div>
  </section>
</template>

<style scoped>
.back-workbench { --bw-line: var(--color-border, #d9e2dc); --bw-sheet: var(--surface-1, #fff); --bw-sheet-2: var(--surface-2, #f6f8f6); --bw-muted: var(--text-secondary, #5d6b62); --bw-accent: var(--accent, #075f43); --bw-on-accent: var(--text-on-accent, #fff); --bw-danger: var(--danger, #a32920); --bw-warning: var(--warning, #8a5a0f);
  margin-top: 16px; color: var(--text-primary, #172b22); }
.back-workbench :is(h2, h3, h4, p, ul, fieldset) { margin: 0; }
.back-workbench :is(ul) { list-style: none; padding: 0; }
/* enrollment.css stacks every label in a column with a bottom margin; this panel lays out its own fields. */
.back-workbench label { margin: 0; flex-direction: row; }
.back-header { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 12px; }
.back-header h2 { font-size: 1.15rem; }
.back-header p, .back-step-title p { margin-top: 3px; color: var(--bw-muted); font-size: .86rem; }
.back-message { margin-bottom: 12px; padding: 9px 12px; border-left: 3px solid currentColor; background: var(--bw-sheet); font-size: .88rem; }
.back-error { color: var(--bw-danger); } .back-notice { color: var(--bw-accent); }
.back-layout { display: grid; grid-template-columns: minmax(240px, 290px) minmax(0, 1fr); gap: 16px; align-items: start; }
.back-groups, .back-step, .back-empty { border: 1px solid var(--bw-line); border-radius: 10px; background: var(--bw-sheet); }
.back-groups { position: sticky; top: 12px; display: grid; gap: 10px; padding: 12px; max-height: calc(100vh - 140px); overflow: auto; }
.back-search { display: grid; gap: 5px; }
.back-search label, .back-workbench fieldset label, .back-amend label, .back-row label { display: grid; gap: 5px; font-size: .78rem; font-weight: 700; color: var(--bw-muted); }
.back-search > div { display: flex; gap: 6px; } .back-search input { flex: 1; min-width: 0; }
.back-search label[for='back-group-type'] { margin-top: 6px; }
.back-group-list { display: grid; gap: 4px; }
.back-group { width: 100%; display: grid; gap: 2px; padding: 10px 11px; text-align: left; border: 1px solid transparent; border-radius: 8px; background: transparent; color: inherit; cursor: pointer; font: inherit; }
.back-group:hover { background: var(--bw-sheet-2); }
.back-group[aria-current='true'] { border-color: var(--bw-accent); background: color-mix(in srgb, var(--bw-accent) 8%, var(--bw-sheet)); box-shadow: inset 3px 0 0 var(--bw-accent); }
.back-group-top { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; }
.back-group-name { font-size: .86rem; }
.back-group small, .back-muted, .back-offering small, .back-student-top small { color: var(--bw-muted); font-size: .78rem; }
.back-count { font-size: .76rem; font-weight: 700; color: var(--bw-muted); font-variant-numeric: tabular-nums; }
.back-count.is-ready { color: var(--bw-accent); }
.back-empty { display: grid; justify-items: center; gap: 6px; padding: 40px 20px; text-align: center; color: var(--bw-muted); }
.back-empty strong { color: var(--text-primary, #172b22); }
.back-detail { display: grid; gap: 14px; min-width: 0; }
.back-title { display: grid; gap: 3px; padding: 2px 2px 0; }
.back-title small, .back-step-title small { color: var(--bw-accent); font-size: .76rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
.back-title h3 { font-size: 1.2rem; }
.back-step { padding: 16px 18px; display: grid; gap: 12px; }
.back-step-title { display: grid; gap: 2px; padding-bottom: 12px; border-bottom: 1px solid var(--bw-line); }
.back-step-title h4 { font-size: 1rem; }
.back-offerings, .back-students { display: grid; }
.back-offering, .back-student { padding: 12px 0; border-bottom: 1px solid var(--bw-line); }
.back-offering:first-child, .back-student:first-child { padding-top: 0; }
.back-offering:last-child, .back-student:last-child { border-bottom: 0; padding-bottom: 0; }
.back-offering { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
.back-offering-info { display: grid; gap: 3px; font-size: .86rem; }
.back-offering-head { display: flex; align-items: center; gap: 10px; }
.back-state { display: inline-flex; align-items: center; gap: 6px; font-size: .78rem; font-weight: 700; white-space: nowrap; color: var(--bw-muted); }
.back-state::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.back-state.is-good { color: var(--bw-accent); } .back-state.is-wait { color: var(--bw-warning); }
.back-publish { display: grid; gap: 8px; justify-items: end; }
.back-setup { border-top: 1px dashed var(--bw-line); padding-top: 12px; }
.back-setup summary { cursor: pointer; font-weight: 700; color: var(--bw-accent); width: max-content; }
.back-setup-body { display: grid; gap: 12px; margin-top: 12px; }
.back-fieldset, .back-fieldset fieldset { border: 0; padding: 0; min-width: 0; }
.back-fieldset { display: grid; gap: 10px; padding: 12px; border: 1px solid var(--bw-line); border-radius: 8px; background: var(--bw-sheet-2); }
.back-workbench legend { padding: 0; margin-bottom: 8px; font-weight: 700; font-size: .86rem; }
.back-row { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; }
.back-grow { flex: 1 1 220px; } .back-narrow { flex: 0 0 110px; }
.back-meeting-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
.back-prof { grid-column: span 2; }
.back-finalize { display: grid; gap: 10px; }
.back-actions { display: flex; align-items: center; justify-content: flex-end; gap: 10px; margin-top: 10px; }
.back-student { display: grid; gap: 8px; }
.back-student-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.back-student-top > div { display: grid; gap: 2px; }
.back-quote { font-size: .86rem; color: var(--bw-muted); font-style: italic; }
.back-amend { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; padding: 12px; border: 1px solid var(--bw-line); border-radius: 8px; background: var(--bw-sheet-2); }
.back-amend .back-actions { margin-top: 0; }
.back-span-2 { grid-column: 1 / -1; }
.back-workbench label.back-check { display: flex; flex-direction: row; align-items: center; gap: 8px; font-weight: 600; color: var(--text-primary, #172b22); font-size: .84rem; }
.back-inline { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.back-pages { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: .84rem; color: var(--bw-muted); }
.back-workbench input:not([type=checkbox]), .back-workbench select { width: 100%; min-height: 36px; box-sizing: border-box; padding: 7px 10px; border: 1px solid var(--bw-line); border-radius: 6px; background: var(--bw-sheet); color: inherit; font: inherit; font-size: .9rem; font-weight: 400; }
.back-workbench input[type=checkbox] { width: 16px; height: 16px; margin: 0; accent-color: var(--bw-accent); flex: none; }
.back-workbench button:not(.back-group) { min-height: 36px; padding: 0 14px; border: 1px solid var(--bw-line); border-radius: 6px; background: var(--bw-sheet); color: inherit; cursor: pointer; font: inherit; font-size: .88rem; font-weight: 600; white-space: nowrap; }
.back-workbench button:not(.back-group):hover:not(:disabled) { border-color: var(--bw-accent); color: var(--bw-accent); }
.back-workbench button:disabled { opacity: .55; cursor: not-allowed; }
.back-workbench button.back-primary, .back-search button { background: var(--bw-accent); border-color: var(--bw-accent); color: var(--bw-on-accent); }
.back-workbench button.back-primary:hover:not(:disabled), .back-search button:hover:not(:disabled) { color: var(--bw-on-accent); filter: brightness(1.08); }
.back-workbench button.back-danger { border-color: var(--bw-danger); color: var(--bw-danger); }
.back-workbench button.back-link { border: 0; padding: 0; background: transparent; color: var(--bw-accent); margin-right: auto; }
.back-workbench :is(button, input, select, summary):focus-visible { outline: 2px solid var(--bw-accent); outline-offset: 2px; }
@media (max-width: 900px) {
  .back-layout { grid-template-columns: 1fr; }
  .back-groups { position: static; max-height: 320px; }
}
@media (max-width: 600px) {
  .back-meeting-grid, .back-amend { grid-template-columns: 1fr; }
  .back-prof { grid-column: auto; }
  .back-offering { flex-direction: column; } .back-publish { justify-items: start; }
}
</style>
