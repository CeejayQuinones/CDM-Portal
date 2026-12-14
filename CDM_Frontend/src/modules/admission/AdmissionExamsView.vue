<script setup>
import StatusToast from '../../components/StatusToast.vue'
import HowToUseGuide from '../../components/HowToUseGuide.vue'
import AdmissionStaffWorkspace from './components/AdmissionStaffWorkspace.vue'
import AdmissionDialog from './components/AdmissionDialog.vue'
import { computed, onMounted, ref } from 'vue'
import AdmissionAdminView from './AdmissionAdminView.vue'
import { admissionApi, admissionError, topics } from './services/workflowService'
const guideInstructions = [
  'Choose the admission cycle and review its current exam settings.',
  'Edit duration, passing score, attempts, and required questions per topic; then save the configuration.',
  'Check Question readiness. The exam can start only when every topic has enough active questions and the policy is active.',
]
const guideSteps = [
  { selector: '.admission-exam-cyclebar', title: 'Choose an admission cycle', description: 'Each cycle has its own general entrance exam policy.', details: ['Reload fetches the latest settings from the server.'] },
  { selector: '.admission-exam-configuration', title: 'Edit exam settings', description: 'Edit Exam Settings opens the title, status, duration, passing score, attempt limit, and required-question fields.', details: ['Save the configuration after reviewing the totals.', 'Changes apply to eligible new attempts; started attempts and retakes retain their saved rules.'] },
  { selector: '.admission-exam-readiness', title: 'Check question readiness', description: 'Compare active questions with the required count for every topic.', details: ['A ready total is not enough if any individual topic is short.', 'Draft and inactive exams cannot start.'] },
  { selector: '.admission-cycle-management', title: 'Manage admission cycles', description: 'Use Cycle administration to create or update the cycle linked to this exam.', details: ['Configure the exam only after selecting the intended cycle.'] },
]
const exams = ref([]), selected = ref(''), form = ref(null), busy = ref(false), error = ref(''), saved = ref('')
const current = computed(() => exams.value.find(e => e.cycle_id === Number(selected.value)))
const policy = computed(() => current.value?.policy || null)
const total = computed(() => Object.values((form.value || policy.value)?.category_counts || {}).reduce((sum, n) => sum + Number(n || 0), 0))
function edit() { form.value = current.value ? JSON.parse(JSON.stringify({ ...current.value.policy, version: current.value.version })) : null; saved.value = '' }
async function load() {
  busy.value = true; error.value = ''
  try { exams.value = (await admissionApi('get', 'admin/exams')).exams; selected.value ||= exams.value[0]?.cycle_id || ''; form.value = null }
  catch (e) { error.value = admissionError(e) }
  finally { busy.value = false }
}
async function save() {
  if (busy.value) return
  busy.value = true; error.value = ''; saved.value = ''
  try { await admissionApi('put', 'admin/exams/' + selected.value, form.value); await load(); saved.value = 'Exam configuration saved. Existing attempts and retakes retain their original policy.' }
  catch (e) { error.value = admissionError(e) }
  finally { busy.value = false }
}
onMounted(load)
</script>
<template>
<AdmissionStaffWorkspace title="Exams" description="One general entrance exam per cycle. Every program uses the same general question bank.">
  <p v-if="error" role="alert" class="placeholder-panel panel">{{ error }}</p><StatusToast v-model="saved" />
  <div class="admission-exam-cyclebar"><label><span>Admission cycle</span><select v-model="selected" :disabled="busy" @change="form = null"><option v-for="exam in exams" :key="exam.cycle_id" :value="exam.cycle_id">{{ exam.cycle }} · {{ exam.cycle_status }}</option></select></label><button class="admission-quiet-action" :disabled="busy" @click="load">Reload</button><span v-if="current" class="badge" :class="{ positive: current.cycle_status === 'open' }">{{ current.cycle_status }}</span></div>
  <p v-if="!busy && !exams.length" class="placeholder-panel panel">Create an Admission cycle below to configure its exam.</p>
  <div v-if="policy" class="admission-exam-workspace">
    <section class="admission-exam-configuration exam-summary"><header><div><p class="page-kicker">General entrance exam</p><h2>{{ policy.title }}</h2><span>Rules are snapshotted for each started attempt.</span></div><span class="badge" :class="{ positive: policy.status === 'active' }">{{ policy.status }}</span></header><dl class="exam-policy-facts"><div><dt>Duration</dt><dd>{{ policy.duration_minutes }} min</dd></div><div><dt>Passing score</dt><dd>{{ policy.passing_score }}%</dd></div><div><dt>Maximum attempts</dt><dd>{{ policy.max_attempts }}</dd></div></dl><footer><p>Changes apply only to eligible new attempts. Existing attempts retain their saved policy.</p><button class="primary" type="button" :disabled="busy" @click="edit">Edit Exam Settings</button></footer></section>
    <aside class="admission-exam-readiness"><header><div><small>Question readiness</small><h2>{{ current?.readiness.ready ? 'Ready to generate exams' : 'Question bank incomplete' }}</h2></div><span class="badge" :class="{ positive: current?.readiness.ready }">{{ current?.readiness.ready ? 'READY' : 'NOT READY' }}</span></header><div class="admission-exam-topic-list"><p v-for="topic in topics" :key="topic"><span>{{ topic }}</span><strong>{{ current?.readiness.counts[topic] || 0 }} / {{ policy.category_counts[topic] }}</strong></p></div><footer>Total requirement: <strong>{{ total }} questions</strong></footer></aside>
  </div>
  <AdmissionDialog v-if="form" labelledby="exam-settings-title" :busy="busy" wide @cancel="form = null"><form class="admission-editor" @submit.prevent="save">
    <header class="admission-dialog-header"><div><p class="page-kicker">General entrance exam</p><h2 id="exam-settings-title">Edit Exam Settings</h2></div><button type="button" :disabled="busy" aria-label="Close exam settings" @click="form = null">Close</button></header><div class="admission-dialog-body">
    <div class="grid"><label>Exam title<input v-model="form.title" required maxlength="255"></label><label>Status<select v-model="form.status"><option>draft</option><option>active</option><option>inactive</option></select></label><label>Duration (minutes)<input v-model.number="form.duration_minutes" required type="number" min="1" max="240"></label><label>Passing score (%)<input v-model.number="form.passing_score" required type="number" min="1" max="100"></label><label>Maximum attempts<input v-model.number="form.max_attempts" required type="number" min="1" max="2"></label></div>
    <h2>Required questions</h2><div class="grid"><label v-for="topic in topics" :key="topic">{{ topic }}<input v-model.number="form.category_counts[topic]" required type="number" min="1" max="100"><small>{{ current?.readiness.counts[topic] || 0 }} active questions available</small></label></div>
    <p>Total: <strong>{{ total }} questions</strong> · <span class="badge">{{ topics.every(t => (current?.readiness.counts[t] || 0) >= form.category_counts[t]) ? 'READY' : 'NOT READY' }}</span></p>
    <p class="muted">Readiness requires enough active questions in every category. Draft and inactive exams cannot start. Changes apply to new applicants’ first attempts; saved attempts and their retakes retain their original rules. No third attempt is allowed.</p>
    <div class="toolbar"><button type="button" :disabled="busy" @click="form = null">Cancel</button><button class="primary" :disabled="busy">Save exam configuration</button></div>
    </div></form></AdmissionDialog>
  <details class="admission-cycle-management"><summary><span><small>Cycle administration</small><strong>Manage Admission cycles</strong></span><b aria-hidden="true">+</b></summary><AdmissionAdminView title="Admission cycles" mode="cycles" embedded @saved="load" /></details>
  <HowToUseGuide id="exam-setup-help" title="Exam Setup" :instructions="guideInstructions" :steps="guideSteps" />
</AdmissionStaffWorkspace>
</template>
<style src="./admission.css"></style>
