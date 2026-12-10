<script setup>
import StatusToast from '../../components/StatusToast.vue'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { apiClient } from '../../services/apiClient'
import { createHistoricalGradesImportForm } from './historicalGradesImportForm'

const props = defineProps({ studentId: { type: [Number, String], default: null }, studentNumber: { type: String, default: '' } })
const options = ref({ academic_years: [], semesters: [] })
const records = ref([])
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const success = ref('')
const mode = ref('')
const review = ref(false)
const preview = ref(null)
const file = ref(null)
const fileInput = ref(null)
const importStep = ref(1)
const importReachedStep = ref(1)
const templateDownloaded = ref(false)
const importedCount = ref(0)
const editingId = ref(null)
const importSteps = ['Choose format', 'Prepare file', 'Upload file', 'Review rows', 'Save grades']
const importColumns = [
  ['A', 'Student Number', 'Exact existing CDM student number. Do not enter a name.'],
  ['B', 'Academic Year', 'Use the configured format, for example 2025-2026.'],
  ['C', 'Semester', 'Use the exact configured semester name.'],
  ['D', 'Subject Code', 'Exact subject code from the student curriculum.'],
  ['E', 'Final Grade', 'Copy the official value exactly, such as 1.75 or 85.'],
  ['F', 'Official Result', 'Passed, Failed, or Incomplete only.'],
  ['G', 'Credited Units', 'Numeric units from 0 to 99.99.'],
  ['H', 'Source Reference', 'Official transcript, register, volume, or page reference.'],
]
const fields = reactive({ academic_year: '', semester: '', subject_code: '', final_grade: '', official_result: 'Passed', credited_units: '', source_reference: '', verification_status: 'verified', reason: '' })
const grouped = computed(() => Object.entries(records.value.reduce((groups, record) => {
  const key = `${record.academic_year} · ${record.semester}`
  ;(groups[key] ||= []).push(record)
  return groups
}, {})))
const message = exception => Object.values(exception.response?.data?.errors || {}).flat().join(' ') || exception.response?.data?.message || 'Unable to complete the request.'

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await apiClient.get('/registrar/historical-grades/options')
    options.value = data.data
    if (props.studentId) {
      const result = await apiClient.get(`/registrar/students/${props.studentId}/historical-grades`)
      records.value = result.data.data
    }
  } catch (exception) { error.value = message(exception) } finally { loading.value = false }
}
onMounted(load)
watch(() => props.studentId, load)

function resetForm() {
  Object.assign(fields, { academic_year: '', semester: '', subject_code: '', final_grade: '', official_result: 'Passed', credited_units: '', source_reference: '', verification_status: 'verified', reason: '' })
  editingId.value = null
  review.value = false
  error.value = ''
}
function startManual(record = null) {
  resetForm()
  if (record) {
    editingId.value = record.id
    Object.assign(fields, { academic_year: record.academic_year, semester: record.semester, subject_code: record.subject_code,
      final_grade: record.final_grade, official_result: record.official_result, credited_units: record.credited_units,
      source_reference: record.source_reference, verification_status: record.verification_status })
  }
  mode.value = 'manual'
}
function close() {
  mode.value = ''
  preview.value = null
  file.value = null
  importStep.value = 1
  importReachedStep.value = 1
  templateDownloaded.value = false
  importedCount.value = 0
  if (fileInput.value) fileInput.value.value = ''
  resetForm()
}
function openImport() {
  close()
  mode.value = 'import'
}
function goImportStep(step) {
  importStep.value = step
  importReachedStep.value = Math.max(importReachedStep.value, step)
}
async function downloadTemplate() {
  busy.value = true
  error.value = ''
  try {
    const response = await apiClient.get('/registrar/historical-grades/template', { responseType: 'blob' })
    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = 'historical-grades-template.xlsx'
    link.click()
    templateDownloaded.value = true
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  } catch (exception) { error.value = message(exception) } finally { busy.value = false }
}
function selectFile(event) { file.value = event.target.files?.[0] || null; preview.value = null; error.value = '' }
async function previewFile() {
  if (!file.value) return
  busy.value = true
  error.value = ''
  try {
    const body = createHistoricalGradesImportForm(file.value)
    const { data } = await apiClient.post('/registrar/historical-grades/preview', body)
    preview.value = data.data
    goImportStep(4)
  } catch (exception) { error.value = message(exception) } finally { busy.value = false }
}
async function confirmImport() {
  busy.value = true
  error.value = ''
  try {
    const { data } = await apiClient.post('/registrar/historical-grades/confirm', { preview_token: preview.value.preview_token })
    success.value = `${data.data.imported} historical grades imported.`
    importedCount.value = data.data.imported
    goImportStep(5)
    await load()
  } catch (exception) { error.value = message(exception) } finally { busy.value = false }
}
async function saveManual() {
  busy.value = true
  error.value = ''
  try {
    const endpoint = `/registrar/students/${props.studentId}/historical-grades`
    if (editingId.value) await apiClient.patch(`${endpoint}/${editingId.value}`, { ...fields })
    else await apiClient.post(endpoint, { ...fields })
    success.value = editingId.value ? 'Correction recorded in the audit history.' : 'Previous grade verified and saved.'
    close()
    await load()
  } catch (exception) { error.value = message(exception); review.value = false } finally { busy.value = false }
}
</script>

<template>
  <section class="historical-panel" aria-label="Historical grades">
    <header class="historical-heading">
      <div class="historical-heading-copy">
        <span class="historical-kicker">{{ studentId ? 'Official academic history' : 'Bulk import' }}</span>
        <h2>{{ studentId ? 'Previous grades' : 'Import previous grades from a file' }}</h2>
        <p v-if="studentId">Grades this student earned outside CDM grade sheets: from another school, an older system or the Registrar archive. They stay separate from CDM-published grades.</p>
        <p v-else>For transferees, records from the old system, or grades kept in the Registrar archive. Every row is checked first, and nothing is saved until you confirm.</p>
      </div>
      <div class="historical-actions">
        <button class="historical-primary-action" type="button" :disabled="busy" @click="openImport"><span aria-hidden="true">⇧</span> Import grades</button>
        <button v-if="studentId" type="button" :disabled="busy" @click="startManual()">Add manually</button>
      </div>
    </header>
    <ol v-if="!studentId" class="historical-flow" aria-label="How importing previous grades works">
      <li><b>1</b><strong>Prepare the file</strong><span>Download the Excel template or export a CSV from Access. One subject per row.</span></li>
      <li><b>2</b><strong>Check every row</strong><span>Upload the file. Each row is validated and shown to you; nothing is saved yet.</span></li>
      <li><b>3</b><strong>Confirm and save</strong><span>Save all valid rows at once. Each grade keeps an audit record.</span></li>
    </ol>
    <p v-if="!studentId" class="historical-one-student">Only one student? Open them in <RouterLink :to="{ name: 'student-management', query: { tab: 'students' } }">Students</RouterLink>, go to <strong>Academic &amp; grades</strong>, then choose <strong>Add manually</strong>.</p>
    <StatusToast v-model="success" />
    <p v-if="error && mode !== 'import'" class="historical-error" role="alert">{{ error }}</p>
    <p v-if="loading">Loading previous grades…</p>

    <div v-if="mode === 'import'" class="historical-import-backdrop" @click.self="close">
      <section class="historical-import-dialog" role="dialog" aria-modal="true" aria-labelledby="historical-import-title">
        <header class="historical-dialog-header"><div><span class="historical-kicker">Registrar import</span><h3 id="historical-import-title">Import previous grades</h3></div><button type="button" aria-label="Close import" @click="close">×</button></header>
        <nav class="historical-import-progress" aria-label="Import progress">
          <button v-for="(label, index) in importSteps" :key="label" type="button" :class="{ active: importStep === index + 1, complete: importReachedStep > index + 1 }" :disabled="busy || importStep === 5 || index + 1 > importReachedStep || (index + 1 === 4 && !preview)" @click="goImportStep(index + 1)"><b>{{ index + 1 }}</b><span>{{ label }}</span></button>
        </nav>

        <form class="historical-import-body" @submit.prevent="previewFile">
          <p v-if="error" class="historical-dialog-error" role="alert">{{ error }}</p>
          <section v-if="importStep === 1" class="historical-import-step">
            <span class="historical-step-label">Step 1 of 5</span><h4>Choose how to prepare grades</h4><p>Use the optional Excel template, or export a CSV from Access. CSV columns can be in any order and familiar Access field names are recognized.</p>
            <div class="historical-callout"><strong>Before you continue</strong><ul><li>For Excel, keep the eight template headers and Instructions worksheet.</li><li>For Access CSV, include student number, academic year, semester, subject code, final grade, official result, credited units, and source reference.</li><li>Do not infer official result from remarks or grade value; confirm it against the official record.</li></ul></div>
            <button class="historical-download" type="button" :disabled="busy" @click="downloadTemplate">{{ busy ? 'Preparing…' : '↓ Download Excel template' }}</button>
            <StatusToast v-model="templateDownloaded" text="Template download started. Open it and continue to the filling guide." />
            <footer><button type="button" @click="close">Cancel</button><button class="historical-primary-action" type="button" @click="goImportStep(2)">Continue to column guide</button></footer>
          </section>

          <section v-else-if="importStep === 2" class="historical-import-step">
            <span class="historical-step-label">Step 2 of 5</span><h4>Prepare one subject per row</h4><p>The first row contains headers. Each data row represents one student and one subject. The Excel template uses the column order below; CSV headers may be reordered.</p>
            <div class="historical-column-guide historical-scroll"><table><thead><tr><th>Column</th><th>Header</th><th>What to enter</th></tr></thead><tbody><tr v-for="column in importColumns" :key="column[0]"><td><b>{{ column[0] }}</b></td><td><strong>{{ column[1] }}</strong></td><td>{{ column[2] }}</td></tr></tbody></table></div>
            <div class="historical-rules"><div><strong>Accepted files</strong><span>.xlsx or .csv · Maximum 200 data rows · Maximum 2 MB</span></div><div><strong>Do not use</strong><span>Formulas, blank required cells, or duplicate rows</span></div><div><strong>Saving rule</strong><span>All rows must pass. One invalid row prevents the entire import.</span></div></div>
            <footer><button type="button" @click="goImportStep(1)">Back</button><button class="historical-primary-action" type="button" @click="goImportStep(3)">My file is ready</button></footer>
          </section>

          <section v-else-if="importStep === 3" class="historical-import-step">
            <span class="historical-step-label">Step 3 of 5</span><h4>Upload the completed file</h4><p>Select an Excel workbook or Access CSV. Validation reads the file only; no grade is saved at this step.</p>
            <label class="historical-file-picker"><span aria-hidden="true">⇧</span><strong>{{ file ? file.name : 'Choose Excel workbook or Access CSV' }}</strong><small>{{ file ? `${Math.ceil(file.size / 1024)} KB selected` : '.xlsx or .csv · up to 200 rows and 2 MB' }}</small><input ref="fileInput" type="file" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required @change="selectFile" /></label>
            <p class="historical-safety-note"><strong>Safe preview:</strong> validating does not create, update, or publish any grade.</p>
            <footer><button type="button" @click="goImportStep(2)">Back</button><button class="historical-primary-action" type="submit" :disabled="busy || !file">{{ busy ? 'Checking every row…' : 'Validate and preview' }}</button></footer>
          </section>

          <section v-else-if="importStep === 4 && preview" class="historical-import-step historical-preview">
            <span class="historical-step-label">Step 4 of 5</span><h4>Review validation results</h4>
            <div class="historical-counts"><div><strong>{{ preview.counts.total }}</strong><span>Total rows</span></div><div data-state="valid"><strong>{{ preview.counts.valid }}</strong><span>Valid</span></div><div data-state="invalid"><strong>{{ preview.counts.invalid }}</strong><span>Invalid</span></div><div><strong>{{ preview.counts.duplicates }}</strong><span>Duplicates</span></div><div><strong>{{ preview.counts.manual_review }}</strong><span>Review</span></div></div>
            <p class="historical-preview-summary">{{ preview.counts.unknown_students }} unknown students · {{ preview.counts.unknown_subjects }} unknown subjects. {{ preview.message }}</p>
            <div class="historical-scroll historical-preview-table"><table><thead><tr><th>File row</th><th>Student Number</th><th>Academic term</th><th>Subject</th><th>Final grade / result</th><th>Validation</th></tr></thead><tbody><tr v-for="row in preview.rows" :key="row.row"><td>{{ row.row }}</td><td>{{ row.data.student_number }}</td><td>{{ row.data.academic_year }} · {{ row.data.semester }}</td><td>{{ row.data.subject_code }}</td><td>{{ row.data.final_grade }} · {{ row.data.official_result }}</td><td><span class="historical-row-status" :data-state="row.status">{{ row.status }}</span><small v-for="reason in row.errors" :key="reason">{{ reason }}</small></td></tr></tbody></table></div>
            <div v-if="preview.preview_token" class="historical-confirm-note"><strong>Ready to save</strong><span>Confirming will atomically create all {{ preview.counts.valid }} verified historical grade records and audit entries.</span></div>
            <div v-else class="historical-confirm-note invalid"><strong>Nothing can be saved yet</strong><span>Correct every reported row in the file, save it, and upload it again.</span></div>
            <footer><button type="button" @click="preview = null; file = null; goImportStep(3)">{{ preview.preview_token ? 'Choose another file' : 'Fix and upload again' }}</button><button v-if="preview.preview_token" class="historical-primary-action" type="button" :disabled="busy" @click="confirmImport">{{ busy ? 'Saving all grades…' : 'Confirm all grades' }}</button></footer>
          </section>

          <section v-else-if="importStep === 5" class="historical-import-step historical-import-complete">
            <span class="historical-complete-icon" aria-hidden="true">✓</span><span class="historical-step-label">Step 5 of 5</span><h4>Import complete</h4><p><strong>{{ importedCount }} historical grades</strong> were verified and saved with audit history. No CDM-published grade sheet was changed.</p>
            <footer><button class="historical-primary-action" type="button" @click="close">Done</button></footer>
          </section>
        </form>
      </section>
    </div>

    <form v-if="mode === 'manual'" class="historical-form" @submit.prevent="review ? saveManual() : review = true">
      <h3>{{ editingId ? 'Correct previous grade' : 'Add previous grade' }} · {{ studentNumber }}</h3>
      <div class="historical-fields">
        <label>Academic year<select v-model="fields.academic_year" required :disabled="review"><option value="">Select year</option><option v-for="year in options.academic_years" :key="year.id">{{ year.school_year }}</option></select></label>
        <label>Semester<select v-model="fields.semester" required :disabled="review"><option value="">Select semester</option><option v-for="term in options.semesters" :key="term.id">{{ term.semester_name }}</option></select></label>
        <label>Subject code<input v-model.trim="fields.subject_code" required maxlength="50" :disabled="review" placeholder="Exact code in Student curriculum" /></label>
        <label>Original final grade<input v-model.trim="fields.final_grade" required maxlength="40" :disabled="review" /></label>
        <label>Official result<select v-model="fields.official_result" required :disabled="review"><option>Passed</option><option>Failed</option><option>Incomplete</option></select></label>
        <label>Credited units<input v-model="fields.credited_units" type="number" min="0" max="99.99" step="0.01" required :disabled="review" /></label>
        <label>Source reference<input v-model.trim="fields.source_reference" required maxlength="255" :disabled="review" placeholder="Official register or document reference" /></label>
        <label v-if="editingId">Verification status<select v-model="fields.verification_status" :disabled="review"><option value="verified">Verified</option><option value="disputed">Disputed</option><option value="revoked">Revoked</option></select></label>
        <label v-if="editingId">Correction reason<textarea v-model.trim="fields.reason" required minlength="10" maxlength="1000" :disabled="review" /></label>
      </div>
      <p v-if="review" role="status">Review: {{ fields.academic_year }} · {{ fields.semester }} · {{ fields.subject_code }} · {{ fields.final_grade }} · {{ fields.official_result }} · {{ fields.credited_units }} units · {{ fields.source_reference }}. {{ editingId ? `Reason: ${fields.reason}` : '' }}</p>
      <div class="historical-actions"><button type="submit" :disabled="busy">{{ busy ? 'Saving…' : review ? 'Confirm and save' : 'Review entry' }}</button><button v-if="review" type="button" @click="review = false">Edit</button><button type="button" @click="close">Cancel</button></div>
    </form>

    <template v-if="studentId && !loading">
      <p v-if="!records.length">No previous grades recorded for this Student.</p>
      <div v-for="[term, entries] in grouped" :key="term" class="historical-term"><h3>{{ term }}</h3><div class="historical-scroll"><table><thead><tr><th>Subject</th><th>Grade</th><th>Result</th><th>Units</th><th>Source</th><th>Verification</th><th>Action</th></tr></thead><tbody><tr v-for="record in entries" :key="record.id"><td><strong>{{ record.subject_code }}</strong><small>{{ record.subject_name }}</small></td><td>{{ record.final_grade }}</td><td>{{ record.official_result }}</td><td>{{ record.credited_units }}</td><td>{{ record.source_type }} · {{ record.source_reference }}</td><td>{{ record.verification_status }}<small>{{ record.entered_by }} · {{ new Date(record.created_at).toLocaleDateString() }}</small><details v-if="record.events?.length"><summary>Audit history</summary><p v-for="(event, index) in record.events" :key="index">{{ event.action }} by {{ event.actor }} · {{ new Date(event.created_at).toLocaleString() }}<br />{{ event.reason || 'Initial entry' }}<template v-if="event.before"> · Previous: {{ event.before.final_grade }} / {{ event.before.official_result }} / {{ event.before.source_reference }}</template></p></details></td><td><button type="button" @click="startManual(record)">Correct</button></td></tr></tbody></table></div></div>
    </template>
  </section>
</template>

<style scoped>
/* Colours come from the app's theme (the ledger tokens on the desktop app), so the panel and its
   import dialog read correctly in light and dark mode. The fallbacks are the website's light colours. */
.historical-panel{--hg-surface:var(--ledger-sheet,var(--color-surface,#fff));--hg-soft:var(--ledger-sheet-2,#f4f8f5);--hg-ink:var(--ledger-ink,var(--color-eerie-black,#172b20));--hg-ink-2:var(--ledger-ink-2,#3f5248);--hg-muted:var(--ledger-muted,var(--color-muted,#5c6b63));--hg-rule:var(--ledger-rule,#dce7e1);--hg-rule-strong:var(--ledger-rule-strong,#c3d3ca);--hg-green:var(--ledger-green,#087c55);--hg-green-hover:var(--ledger-green-hover,#056b49);--hg-on-green:var(--ledger-on-green,#fff);--hg-green-soft:var(--ledger-green-soft,#e2f3e9);--hg-gold:var(--ledger-gold,#c49a24);--hg-gold-soft:var(--ledger-gold-soft,#fff7e3);--hg-danger:var(--ledger-danger,#a92520);--hg-danger-soft:var(--ledger-danger-soft,#fff0ef);--hg-info:var(--ledger-info,#36506d);--hg-info-soft:var(--ledger-info-soft,#eef4ff)}
.historical-panel{display:grid;gap:16px;padding:22px 24px;border:1px solid var(--hg-rule);border-radius:10px;background:var(--hg-surface);color:var(--hg-ink)}
.historical-heading{display:flex;justify-content:space-between;align-items:flex-start;gap:24px;flex-wrap:wrap}.historical-heading-copy{display:grid;gap:6px;max-width:760px}
.historical-kicker,.historical-step-label{color:var(--hg-green);font-size:.72rem;font-weight:800;letter-spacing:.1em;text-transform:uppercase}
.historical-heading h2,.historical-term h3,.historical-dialog-header h3,.historical-import-step h4{margin:0;color:var(--hg-ink)}.historical-heading h2{font-size:1.35rem}
.historical-heading p,.historical-form p,.historical-import-step>p{margin:0;color:var(--hg-muted);line-height:1.55}
.historical-flow{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:0;margin:0;padding:0;list-style:none;border:1px solid var(--hg-rule);border-radius:8px;background:var(--hg-soft)}
.historical-flow li{display:grid;grid-template-columns:auto minmax(0,1fr);column-gap:12px;row-gap:3px;padding:14px 16px}.historical-flow li+li{border-left:1px solid var(--hg-rule)}
.historical-flow b{grid-row:span 2;display:grid;place-items:center;width:28px;height:28px;border-radius:50%;background:var(--hg-green);color:var(--hg-on-green);font-size:.85rem}
.historical-flow strong{color:var(--hg-ink);font-size:.92rem}.historical-flow span{color:var(--hg-muted);font-size:.8rem;line-height:1.45}
.historical-one-student{margin:0;padding:10px 14px;border-left:3px solid var(--hg-gold);border-radius:0 6px 6px 0;background:var(--hg-gold-soft);color:var(--hg-ink-2);font-size:.86rem}.historical-one-student a{color:var(--hg-green);font-weight:750}
.historical-actions{display:flex;gap:8px;flex-wrap:wrap}
.historical-actions button,.historical-panel button{border:1px solid var(--hg-rule-strong);border-radius:7px;padding:9px 14px;background:var(--hg-surface);color:var(--hg-ink);font:inherit;font-weight:650;cursor:pointer}
.historical-panel button:hover:not(:disabled){border-color:var(--hg-green);background:var(--hg-soft)}.historical-panel button:disabled{opacity:.55;cursor:not-allowed}
.historical-panel button:focus-visible{outline:2px solid var(--hg-green);outline-offset:2px}
.historical-panel .historical-primary-action,.historical-panel .historical-download{border-color:var(--hg-green);background:var(--hg-green);color:var(--hg-on-green)}
.historical-panel .historical-primary-action:hover:not(:disabled),.historical-panel .historical-download:hover:not(:disabled){background:var(--hg-green-hover);border-color:var(--hg-green-hover)}
.historical-form{display:grid;gap:12px;padding:15px;border:1px solid var(--hg-rule);border-radius:8px;background:var(--hg-surface)}.historical-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:10px}.historical-form label{display:grid;gap:5px;font-size:.85rem}
.historical-form input,.historical-form select,.historical-form textarea{min-width:0;padding:8px;border:1px solid var(--hg-rule-strong);border-radius:6px;background:var(--hg-surface);color:var(--hg-ink)}
.historical-import-backdrop{position:fixed;z-index:1200;inset:0;display:grid;place-items:center;padding:24px;background:rgb(8 26 18 / 68%)}
.historical-import-dialog{display:grid;grid-template-rows:auto auto minmax(0,1fr);width:min(960px,calc(100vw - 32px));max-height:min(860px,calc(100vh - 32px));overflow:hidden;border:1px solid var(--hg-rule-strong);border-radius:12px;background:var(--hg-surface);color:var(--hg-ink);box-shadow:0 30px 80px rgb(2 20 12 / 35%)}
.historical-dialog-header{display:flex;align-items:center;justify-content:space-between;padding:18px 22px;border-bottom:1px solid var(--hg-rule)}.historical-dialog-header>div{display:grid;gap:4px}.historical-dialog-header h3{font-size:1.25rem}.historical-dialog-header>button{display:grid;place-items:center;width:36px;height:36px;padding:0;font-size:1.35rem}
.historical-import-progress{position:relative;display:grid;grid-template-columns:repeat(5,1fr);padding:20px 22px 16px;background:var(--hg-soft)}
.historical-import-progress::before{content:"";position:absolute;left:10%;right:10%;top:36px;height:1px;background:var(--hg-rule-strong)}
.historical-import-progress button{position:relative;z-index:1;display:grid;justify-items:center;gap:7px;padding:0;border:0;background:transparent!important;color:var(--hg-muted);font-size:.72rem}
.historical-import-progress button b{display:grid;place-items:center;width:30px;height:30px;border:1px solid var(--hg-rule-strong);border-radius:50%;background:var(--hg-surface);color:var(--hg-muted)}
.historical-import-progress button.active{color:var(--hg-green)}.historical-import-progress button.active b{border-color:var(--hg-green);background:var(--hg-green);color:var(--hg-on-green)}.historical-import-progress button.complete b{border-color:var(--hg-green);background:var(--hg-green-soft);color:var(--hg-green)}
.historical-import-body{min-height:0;overflow-y:auto;padding:4px 22px 22px}.historical-import-step{display:grid;gap:14px}.historical-import-step h4{font-size:1.3rem}
.historical-import-step footer{display:flex;justify-content:flex-end;gap:9px;padding-top:16px;border-top:1px solid var(--hg-rule)}
.historical-callout{padding:14px 16px;border-left:4px solid var(--hg-gold);border-radius:6px;background:var(--hg-gold-soft)}.historical-callout ul{display:grid;gap:5px;margin:8px 0 0;padding-left:20px;color:var(--hg-ink-2)}
.historical-download{justify-self:start}.historical-success-note{padding:9px 12px;border-radius:6px;background:var(--hg-green-soft);color:var(--hg-green)!important;font-weight:700}
.historical-column-guide{border:1px solid var(--hg-rule);border-radius:8px}.historical-column-guide table{min-width:690px}.historical-column-guide th{background:var(--hg-soft);color:var(--hg-ink-2);font-size:.72rem;letter-spacing:.06em;text-transform:uppercase}
.historical-column-guide td:first-child b{display:grid;place-items:center;width:29px;height:29px;border-radius:6px;background:var(--hg-green-soft);color:var(--hg-green)}
.historical-rules{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}.historical-rules div{display:grid;gap:5px;padding:12px;border:1px solid var(--hg-rule);border-radius:8px;background:var(--hg-soft)}.historical-rules span{color:var(--hg-muted);font-size:.8rem;line-height:1.4}
.historical-file-picker{position:relative;display:grid!important;justify-items:center;gap:8px;padding:32px 20px!important;border:2px dashed var(--hg-green)!important;border-radius:10px!important;background:var(--hg-soft)!important;text-align:center;cursor:pointer}
.historical-file-picker>span{display:grid;place-items:center;width:48px;height:48px;border-radius:50%;background:var(--hg-green-soft);color:var(--hg-green);font-size:1.45rem}.historical-file-picker small{color:var(--hg-muted)}.historical-file-picker input{position:absolute;width:1px;height:1px;opacity:0;pointer-events:none}
.historical-safety-note{padding:10px 12px;border-radius:6px;background:var(--hg-info-soft);color:var(--hg-info)!important}
.historical-counts{display:grid;grid-template-columns:repeat(5,1fr);gap:8px}.historical-counts div{display:grid;gap:2px;padding:12px;border:1px solid var(--hg-rule);border-radius:8px;background:var(--hg-soft)}.historical-counts strong{font-size:1.3rem}.historical-counts span{font-size:.74rem;color:var(--hg-muted)}
.historical-counts [data-state="valid"]{border-color:var(--hg-green);background:var(--hg-green-soft);color:var(--hg-green)}.historical-counts [data-state="invalid"]{border-color:var(--hg-danger);background:var(--hg-danger-soft);color:var(--hg-danger)}
.historical-preview-summary{padding:10px 12px;border-radius:6px;background:var(--hg-soft)}.historical-preview-table{max-height:300px;border:1px solid var(--hg-rule);border-radius:8px}.historical-preview-table table{min-width:760px}.historical-preview-table thead{position:sticky;top:0;background:var(--hg-soft)}
.historical-row-status{display:inline-block;padding:3px 7px;border-radius:999px;background:var(--hg-soft);font-size:.72rem;font-weight:800;text-transform:capitalize}.historical-row-status[data-state="valid"]{background:var(--hg-green-soft);color:var(--hg-green)}.historical-row-status[data-state="invalid"]{background:var(--hg-danger-soft);color:var(--hg-danger)}
.historical-confirm-note{display:grid;gap:3px;padding:12px 14px;border:1px solid var(--hg-green);border-radius:8px;background:var(--hg-green-soft);color:var(--hg-green)}.historical-confirm-note.invalid{border-color:var(--hg-danger);background:var(--hg-danger-soft);color:var(--hg-danger)}.historical-confirm-note span{font-size:.82rem}
.historical-import-complete{justify-items:center;padding:30px;text-align:center}.historical-complete-icon{display:grid;place-items:center;width:70px;height:70px;border-radius:50%;background:var(--hg-green-soft);color:var(--hg-green);font-size:2rem;font-weight:900}.historical-import-complete footer{justify-content:center;width:100%}
.historical-scroll{overflow-x:auto}.historical-panel table{width:100%;border-collapse:collapse;font-size:.85rem}.historical-panel th,.historical-panel td{padding:9px;border-bottom:1px solid var(--hg-rule);text-align:left;vertical-align:top}.historical-panel td small{display:block;margin-top:4px;color:var(--hg-muted)}
.historical-error{color:var(--hg-danger)}.historical-term{display:grid;gap:8px}
.historical-dialog-error{margin:0 0 12px;padding:10px 12px;border:1px solid var(--hg-danger);border-radius:6px;background:var(--hg-danger-soft);color:var(--hg-danger);font-weight:700}
@media(max-width:900px){.historical-flow{grid-template-columns:1fr}.historical-flow li+li{border-left:0;border-top:1px solid var(--hg-rule)}}
@media(max-width:720px){.historical-panel{padding:14px}.historical-heading{display:grid}.historical-import-backdrop{padding:0}.historical-import-dialog{width:100vw;max-height:100vh;height:100vh;border-radius:0}.historical-import-progress{padding-inline:8px}.historical-import-progress button span{display:none}.historical-import-body{padding-inline:14px}.historical-rules,.historical-counts{grid-template-columns:1fr}.historical-import-step footer{flex-wrap:wrap}.historical-import-step footer button{flex:1}.historical-panel table{min-width:650px}}
</style>
