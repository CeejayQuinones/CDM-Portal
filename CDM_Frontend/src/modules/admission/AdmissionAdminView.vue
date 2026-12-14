<script setup>
import AdmissionStaffWorkspace from './components/AdmissionStaffWorkspace.vue'
import AdmissionDialog from './components/AdmissionDialog.vue'
import PortalSelect from '../../components/PortalSelect.vue'
import { computed, onMounted, ref, watch } from 'vue'
import { admissionApi, admissionError, topics } from './services/workflowService'
const props = defineProps({ title: String, mode: String, embedded: Boolean })
const emit = defineEmits(['saved'])
const data = ref(null), error = ref(''), busy = ref(false), form = ref(null), search = ref(''), page = ref(1)
const topicFilter = ref(''), statusFilter = ref(''), difficultyFilter = ref(''), cycleFilter = ref(''), academic = ref(false), fieldErrors = ref({})
const filtersOpen = ref(false)
const selectedProgram = ref(null)
const dateLabel = value => value ? new Date(value).toLocaleString() : 'Not set'
const programStatus = row => data.value?.settings?.find(s => s.course_id === row.id)?.status || 'Not configured'
const confirmation = ref(null)
const programSubjects = ref(''), programCareers = ref('')
const rows = computed(() => props.mode === 'cycles' ? data.value?.cycles || [] : props.mode === 'questions' ? data.value?.questions?.data || [] : data.value?.courses || [])
const activeFilterCount = computed(() => [topicFilter.value, statusFilter.value, difficultyFilter.value, cycleFilter.value].filter(Boolean).length)
const requiredForTopic = topic => data.value?.readiness?.requirements?.[topic]
const topicIsReady = topic => requiredForTopic(topic) != null && (data.value?.counts?.[topic] || 0) >= requiredForTopic(topic)
async function load() {
  busy.value = true; error.value = ''
  try { data.value = await admissionApi('get', 'admin/' + props.mode, { search: search.value, topic: topicFilter.value, status: statusFilter.value, difficulty: difficultyFilter.value, cycle_id: cycleFilter.value, page: page.value }) }
  catch (e) { error.value = admissionError(e) }
  finally { busy.value = false }
}
function editCourse(row) {
  academic.value = true; error.value = ''; fieldErrors.value = {}
  form.value = row ? { ...row, expected_updated_at: row.updated_at } : { course_code: '', course_name: '', years: 4, department_id: data.value.departments?.[0]?.id, status: 'active' }
}
function editProgramFromCard(row, event) {
  event?.stopPropagation?.()
  editCourse(row)
}
function edit(row) {
  academic.value = false
  error.value = ''; fieldErrors.value = {}
  if (props.mode === 'cycles') {
    form.value = row ? { ...row, expected_updated_at: row.updated_at } : { code: '', name: '', academic_year_id: data.value.academic_years[0]?.id, status: 'draft', opens_at: '', closes_at: '', confirmation_closes_at: '' }
    for (const key of ['opens_at','closes_at','confirmation_closes_at']) {
      if (form.value[key]) {
        const date = new Date(form.value[key])
        form.value[key] = new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0,16)
      }
    }
  } else if (props.mode === 'questions') {
    form.value = row ? { ...row } : { question_code: '', topic: topics[0], question_text: '', option_a: '', option_b: '', option_c: '', option_d: '', correct_answer: 'A', difficulty: 'medium', status: 'draft' }
  } else {
    const setting = data.value.settings.find(s => s.course_id === row.id)
    form.value = setting ? JSON.parse(JSON.stringify(setting)) : { course_id: row.id, status: 'inactive', is_recommendable: false, program_type: 'degree', description: '', duration: '', subjects: [], career_paths: [], recommendation_profile: Object.fromEntries(topics.map(t => [t, 0])), display_order: 0 }
    programSubjects.value = form.value.subjects?.join('\n') || ''
    programCareers.value = form.value.career_paths?.join('\n') || ''
  }
}
async function save(confirmed = false) {
  if (busy.value) return
  if (props.mode === 'cycles' && ['open','closed'].includes(form.value.status) && confirmed !== true) { confirmation.value = { kind: 'cycle', status: form.value.status }; return }
  busy.value = true; error.value = ''; fieldErrors.value = {}
  try {
    const body = { ...form.value }
    if (props.mode === 'cycles') for (const key of ['opens_at','closes_at','confirmation_closes_at']) body[key] = new Date(body[key]).toISOString()
    if (props.mode === 'programs' && !academic.value) {
      body.subjects = programSubjects.value.split('\n').map(s=>s.trim()).filter(Boolean)
      body.career_paths = programCareers.value.split('\n').map(s=>s.trim()).filter(Boolean)
    }
    const id = props.mode === 'programs' && !academic.value ? body.course_id : body.id
    await admissionApi(id ? 'put' : 'post', 'admin/' + props.mode + (id ? '/' + id : '') + (academic.value && id ? '/academic' : ''), body)
    form.value = null
    await load(); emit('saved')
  } catch (e) { error.value = admissionError(e); fieldErrors.value = e?.response?.status === 422 ? e.response.data?.errors || {} : {} }
  finally { busy.value = false }
}
async function remove(row, confirmed = false) {
  if (busy.value) return
  if (!confirmed) { confirmation.value = { kind: 'delete', row }; return }
  busy.value = true
  try { await admissionApi('delete', 'admin/questions/' + row.id, { version: row.version }); await load() }
  catch (e) { error.value = admissionError(e) }
  finally { busy.value = false }
}
async function confirmChange() {
  if (busy.value || !confirmation.value) return
  const pending = confirmation.value; confirmation.value = null
  if (pending.kind === 'cycle') await save(true)
  else await remove(pending.row, true)
}
async function changeStatus(row, status) { edit(row); form.value.status = status; await save() }
function closeQuestionMenu(event) {
  const menu = event.currentTarget.closest('details')
  if (menu) menu.open = false
}
watch(() => props.mode, () => { confirmation.value = null; selectedProgram.value = null; academic.value = false; filtersOpen.value = false; statusFilter.value = ''; difficultyFilter.value = ''; cycleFilter.value = ''; topicFilter.value = ''; search.value = ''; fieldErrors.value = {}; data.value = null; form.value = null; page.value = 1; load() })
onMounted(load)
</script>
<template>
  <AdmissionStaffWorkspace :title="title" :embedded="embedded">
    <div class="admission-management-toolbar">
      <input v-if="mode !== 'cycles'" v-model="search" :aria-label="mode === 'questions' ? 'Search questions' : 'Search programs'" :placeholder="mode === 'questions' ? 'Search questions...' : 'Search programs...'">
      <button v-if="mode !== 'cycles'" class="primary" :disabled="busy" @click="page = 1; load()">Search</button>
      <button v-if="mode === 'questions'" type="button" aria-controls="admission-question-filters" :aria-expanded="filtersOpen" @click="filtersOpen = !filtersOpen">Filters<span v-if="activeFilterCount" class="filter-count">{{ activeFilterCount }}</span></button>
      <button class="admission-quiet-action" :disabled="busy" @click="load">Reload</button>
      <button class="primary" v-if="mode !== 'programs'" :disabled="busy || !data" @click="edit(null)">{{ mode === 'cycles' ? 'New cycle' : 'Add Question' }}</button>
      <button v-if="mode === 'programs'" class="primary" :disabled="busy || !data" @click="editCourse(null)">Add program</button>
    </div>
    <div v-if="mode === 'questions' && filtersOpen" id="admission-question-filters" class="toolbar filters admission-advanced-filters"><select v-model="cycleFilter" aria-label="Exam cycle context"><option value="">{{ data?.cycles?.length ? 'Latest admission cycle' : 'Default exam requirements' }}</option><option v-for="cycle in data?.cycles || []" :key="cycle.id" :value="cycle.id">{{ cycle.name }}</option></select><select v-model="statusFilter" aria-label="Question status"><option value="">All statuses</option><option>draft</option><option>active</option><option>retired</option></select><select v-model="difficultyFilter" aria-label="Question difficulty"><option value="">All difficulties</option><option>easy</option><option>medium</option><option>hard</option></select><select v-model="topicFilter" aria-label="Filter by topic"><option value="">All topics</option><option v-for="topic in topics" :key="topic">{{ topic }}</option></select><button class="primary" :disabled="busy" @click="page = 1; load()">Apply filters</button></div>
    <p v-if="busy" class="placeholder-panel panel status-block" role="status">Loading or saving...</p><p v-if="error" class="placeholder-panel panel status-block" role="alert">{{ error }}</p>
    <section v-if="mode === 'questions' && data" class="admission-question-readiness" aria-label="Question readiness by category"><header><div><small>General exam readiness<span v-if="data.readiness_cycle"> · {{ data.readiness_cycle.name }}</span></small><strong>{{ data.readiness?.ready ? 'Ready for exam generation' : 'More active questions required' }}</strong></div><span class="badge" :class="{ positive: data.readiness?.ready }">{{ data.readiness?.ready ? 'READY' : 'NOT READY' }}</span></header><div class="admission-topic-strip"><button v-for="topic in topics" :key="topic" type="button" :class="{ active: topicFilter === topic }" @click="topicFilter = topicFilter === topic ? '' : topic; page = 1; load()"><span>{{ topic }}</span><strong>{{ data.counts[topic] || 0 }} / {{ requiredForTopic(topic) ?? '—' }}</strong><small>{{ topicIsReady(topic) ? 'Ready' : 'Needs questions' }}</small></button></div></section>
    <AdmissionDialog v-if="form" labelledby="admission-editor-title" :busy="busy" wide @cancel="form = null"><form class="admission-editor" @submit.prevent="save">
      <ul v-if="Object.keys(fieldErrors).length" role="alert"><li v-for="(messages,field) in fieldErrors" :key="field">{{ field }}: {{ messages.join(" ") }}</li></ul>
      <header class="admission-dialog-header"><div><p class="page-kicker">Admission workspace</p><h2 id="admission-editor-title">{{ form.id ? 'Edit' : 'Configure' }} {{ mode }}</h2></div><button type="button" :disabled="busy" aria-label="Close editor" @click="form = null">Close</button></header>
      <div class="admission-dialog-body">
      <template v-if="academic"><p>Edits update the existing academic Course. Recommendation descriptions and weights are configured separately.</p><div class="grid"><label>Program code<input v-model="form.course_code" required maxlength="20"></label><label>Program name<input v-model="form.course_name" required maxlength="150"></label><label>Duration (years)<input v-model.number="form.years" type="number" min="1" max="255" required></label><label>Department<select v-model="form.department_id" required><option v-for="d in data.departments" :key="d.id" :value="d.id">{{ d.department_name }}</option></select></label><label>Status<select v-model="form.status"><option>active</option><option>inactive</option></select></label></div></template>
      <template v-else-if="mode === 'cycles'">
        <div class="grid">
          <label>Code<input v-model="form.code" required maxlength="16"><small v-if="fieldErrors.code" class="field-error">{{ fieldErrors.code.join(" ") }}</small></label>
          <label>Name<input v-model="form.name" required><small v-if="fieldErrors.name" class="field-error">{{ fieldErrors.name.join(" ") }}</small></label>
          <label>Academic year<select v-model="form.academic_year_id" required><option v-for="year in data.academic_years" :key="year.id" :value="year.id">{{ year.school_year }}</option></select></label>
          <label>Status<select v-model="form.status"><option v-for="s in ['draft','open','closed','archived']" :key="s">{{ s }}</option></select></label>
          <label>Applications open (local time)<input v-model="form.opens_at" type="datetime-local" required><small v-if="fieldErrors.opens_at" class="field-error">{{ fieldErrors.opens_at.join(" ") }}</small></label>
          <label>Applications close (local time)<input v-model="form.closes_at" type="datetime-local" required><small v-if="fieldErrors.closes_at" class="field-error">{{ fieldErrors.closes_at.join(" ") }}</small></label>
          <label>Confirmation closes (local time)<input v-model="form.confirmation_closes_at" type="datetime-local" required><small v-if="fieldErrors.confirmation_closes_at" class="field-error">{{ fieldErrors.confirmation_closes_at.join(" ") }}</small></label>
        </div>
      </template>
      <template v-else-if="mode === 'questions'">
        <div class="grid"><label>Question code<input v-model="form.question_code" required maxlength="64"></label><label>Topic<PortalSelect v-model="form.topic" :options="topics" aria-label="Question topic" required /></label></div>
        <label>Question<textarea v-model="form.question_text" required rows="3"></textarea></label>
        <div class="grid"><label v-for="key in ['a','b','c','d']" :key="key">Option {{ key.toUpperCase() }}<input v-model="form['option_'+key]" required></label></div>
        <div class="grid"><label>Correct answer<PortalSelect v-model="form.correct_answer" :options="['A','B','C','D']" aria-label="Correct answer" :error="fieldErrors.correct_answer?.join(' ')" required /></label><label>Difficulty<PortalSelect v-model="form.difficulty" :options="['easy','medium','hard']" aria-label="Question difficulty" :error="fieldErrors.difficulty?.join(' ')" required /></label><label>Status<PortalSelect v-model="form.status" :options="['draft','active','retired']" aria-label="Question status" :error="fieldErrors.status?.join(' ')" required /></label></div>
      </template>
      <template v-else>
        <p>Choose whether applicants can receive this program as a recommendation. Use school-approved topic weights.</p>
        <div class="grid"><label>Status<select v-model="form.status"><option>active</option><option>inactive</option></select></label><label>Recommendable<input v-model="form.is_recommendable" type="checkbox"></label><label>Type<select v-model="form.program_type"><option>degree</option><option>certificate</option></select></label><label>Duration<input v-model="form.duration"></label><label>Display order<input v-model.number="form.display_order" type="number" min="0"></label></div>
        <label>Description<textarea v-model="form.description"></textarea></label>
        <div class="grid"><label>Subjects (one per line)<textarea v-model="programSubjects"></textarea></label><label>Career paths (one per line)<textarea v-model="programCareers"></textarea></label></div>
        <div class="grid"><label v-for="(_,topic) in form.recommendation_profile" :key="topic">{{ topic }} weight<input v-model.number="form.recommendation_profile[topic]" type="number" min="0" max="1" step="0.01"></label></div>
      </template>
      <div class="toolbar"><button class="primary" :disabled="busy">Save</button><button type="button" :disabled="busy" @click="form = null">Cancel</button></div>
      </div></form></AdmissionDialog>
    <div v-if="mode === 'programs'" class="admission-program-workspace" :class="{ 'has-selection': selectedProgram }">
      <section class="admission-program-catalog" aria-label="Academic program catalog"><article v-for="row in rows" :key="row.id" class="admission-program-card" :class="{ selected: selectedProgram?.id === row.id }" tabindex="0" @click="selectedProgram = row" @keydown.enter="selectedProgram = row"><span class="admission-program-code">{{ row.course_code }}</span><span class="badge" :class="{ positive: row.status === 'active' }">{{ row.status }}</span><h2>{{ row.course_name }}</h2><p>{{ row.department?.department_name || 'Department not recorded' }}</p><footer><span>{{ row.years }} years · Recommendations: {{ programStatus(row) }}</span><button type="button" :disabled="busy" @click="editProgramFromCard(row, $event)">Edit program</button></footer></article><p v-if="!busy && !rows.length" class="admission-inline-empty">No programs match your search.</p></section>
      <aside v-if="selectedProgram" class="admission-program-detail"><header><div><small>Selected program</small><h2>{{ selectedProgram.course_name }}</h2><p>{{ selectedProgram.course_code }}</p></div><button type="button" aria-label="Close program details" @click="selectedProgram = null">×</button></header><dl><div><dt>Department</dt><dd>{{ selectedProgram.department?.department_name || 'Not recorded' }}</dd></div><div><dt>Duration</dt><dd>{{ selectedProgram.years }} years</dd></div><div><dt>Academic status</dt><dd>{{ selectedProgram.status }}</dd></div><div><dt>Recommendation configuration</dt><dd>{{ programStatus(selectedProgram) }}</dd></div></dl><footer><button :disabled="busy" @click="editCourse(selectedProgram)">Edit program</button><button class="primary" :disabled="busy" @click="edit(selectedProgram)">Recommendation settings</button></footer></aside>
    </div>
    <section v-else-if="mode === 'questions'" class="admission-question-bank" aria-label="Question bank">
      <article v-for="row in rows" :key="row.id" class="admission-question-row">
        <div class="admission-question-code"><strong>{{ row.question_code }}</strong><span class="badge" :class="{ positive: row.status === 'active' }">{{ row.status }}</span></div>
        <div class="admission-question-copy"><small>{{ row.topic }}</small><h2>{{ row.question_text }}</h2><p>{{ row.difficulty }} · Updated {{ dateLabel(row.updated_at) }}</p></div>
        <details class="admission-question-actions" name="admission-question-actions">
          <summary :aria-label="`Manage question ${row.question_code}`">Manage</summary>
          <div class="admission-question-action-menu">
            <button type="button" :disabled="busy" @click="closeQuestionMenu($event); edit(row)">Edit question</button>
            <button type="button" :disabled="busy" @click="closeQuestionMenu($event); changeStatus(row, row.status === 'active' ? 'retired' : 'active')">{{ row.status === 'active' ? 'Deactivate' : 'Activate' }}</button>
            <button type="button" class="danger" :disabled="busy" @click="closeQuestionMenu($event); remove(row)">Delete</button>
          </div>
        </details>
      </article>
      <p v-if="!busy && !rows.length" class="admission-inline-empty">No questions match the current search and filters.</p>
    </section>
    <section v-else class="admission-cycle-list" aria-label="Admission cycles"><article v-for="row in rows" :key="row.id"><header><div><small>{{ row.code }}</small><h2>{{ row.name }}</h2></div><span class="badge" :class="{ positive: row.status === 'open' }">{{ row.status }}</span></header><dl><div><dt>Applications open</dt><dd>{{ dateLabel(row.opens_at) }}</dd></div><div><dt>Applications close</dt><dd>{{ dateLabel(row.closes_at) }}</dd></div><div><dt>Confirmation closes</dt><dd>{{ dateLabel(row.confirmation_closes_at) }}</dd></div></dl><footer><button :disabled="busy" @click="edit(row)">Edit cycle</button><button v-if="['draft','closed'].includes(row.status)" class="primary" :disabled="busy" @click="changeStatus(row, 'open')">Open</button><button v-if="row.status === 'open'" :disabled="busy" @click="changeStatus(row, 'closed')">Close</button></footer></article><p v-if="!busy && !rows.length" class="admission-inline-empty">No Admission cycles configured.</p></section>
    <div v-if="mode === 'questions' && data" class="toolbar"><button :disabled="busy || page <= 1" @click="page--; load()">Previous page</button><span>Page {{ page }} of {{ data.questions.last_page }}</span><button :disabled="busy || page >= data.questions.last_page" @click="page++; load()">Next page</button></div>
    <AdmissionDialog v-if="confirmation" labelledby="admin-admission-confirm" :busy="busy" @cancel="confirmation = null"><h2 id="admin-admission-confirm">{{ confirmation.kind === 'cycle' ? 'Confirm cycle status' : 'Delete unused question?' }}</h2><p>{{ confirmation.kind === 'cycle' ? 'Save ' + form.name + ' as ' + confirmation.status + '? This changes application availability.' : 'Assigned questions cannot be deleted. Retire them to preserve exam history.' }}</p><div class="toolbar"><button :disabled="busy" @click="confirmation = null">Cancel</button><button class="primary" :disabled="busy" @click="confirmChange">Confirm change</button></div></AdmissionDialog>
  </AdmissionStaffWorkspace>
</template>
<style src="./admission.css"></style>
