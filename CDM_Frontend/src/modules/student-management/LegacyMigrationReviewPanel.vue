<script setup>
import StatusToast from '../../components/StatusToast.vue'
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { apiClient } from '../../services/apiClient'
import { isStepUpCancelled, useStepUpAuth } from '../../composables/useStepUpAuth'

const { runWithStepUp } = useStepUpAuth()
const API = '/registrar/legacy-migration'
const BUSY_UPLOAD = ['uploaded', 'scanning', 'queued', 'processing']
const BUSY_JOB = ['recheck_queued', 'rechecking', 'commit_queued', 'committing']

const REASONS = {
  missing_student_number: 'Student number is blank',
  duplicate_source_key: 'The same record appears more than once in the file',
  student_already_exists: 'Student number already exists in CDM Portal',
  missing_required_roster_field: 'A required student field is blank',
  unknown_course: 'Program/course is not in CDM Portal',
  unknown_curriculum: 'Curriculum is not set up for the program',
  duplicate_enrollment_email: 'Email is used by more than one record',
  roster_validation_failed: 'Student details do not pass validation',
  missing_grade_field: 'A required grade field is blank',
  ambiguous_student: 'Student number matches more than one record',
  unknown_student: 'Student is not in CDM Portal yet',
  unknown_term: 'School year or semester is not set up in CDM Portal',
  unknown_or_ambiguous_subject: "Subject code is not in the student's curriculum",
  missing_official_result_or_source: 'Result or grade reference is blank',
  student_not_imported: 'Student is not imported yet',
  grade_validation_failed: 'Grade does not pass validation',
}
const STATE_LABELS = {
  uploaded: 'Waiting to read', scanning: 'Reading file', scanned: 'Match columns', queued: 'Waiting to check',
  processing: 'Checking records', ready: 'Checked', failed: 'Needs attention', imported: 'Imported',
}
// Spellings the server already understands, so they need no manual translation.
const BUILT_IN = {
  gender: ['m', 'male', 'f', 'female', 'prefer not to say'],
  student_status: ['graduate', 'graduated', 'alumni', 'alumnus', 'alumna', 'regular', 'reg', 'irregular', 'irreg', 'transferred', 'transferred out', 'transfer', 'dropped', 'drop', 'dropout', 'loa', 'leave', 'leave of absence', 'on leave'],
  official_result: ['passed', 'pass', 'p', 'failed', 'fail', 'f', 'incomplete', 'inc', 'inc.'],
}

const options = ref(null)
const uploads = ref([])
const serverBatches = ref([])
const selected = ref(null)
const selectedBatch = ref(null)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const newUpload = reactive({ entity: 'students', file: null })
const fileInput = ref(null)
const form = reactive({ mapping: {}, defaults: {}, values: {}, date_order: 'mdy', auto_curriculum: true, skip_existing: true, result_from_remarks: false })
const approval = reactive({ approval_reference: '', backup_reference: '', backupConfirmed: false })
// Editable suggestions for the two approval notes, filled once per batch when it becomes approvable.
const suggestions = reactive({ reconciliation: '', backup: '' })
let suggestedFor = null
let timer = null
let busySince = null

const fields = computed(() => (selected.value && options.value ? options.value.fields[selected.value.entity] : {}))
const columns = computed(() => selected.value?.scan?.columns || [])
const batch = computed(() => selected.value?.batch || selectedBatch.value)
const reviewCount = computed(() => batch.value?.by_status?.needs_review || 0)
const readyCount = computed(() => batch.value?.by_status?.ready || 0)
const importedCount = computed(() => batch.value?.by_status?.imported || 0)
const canApprove = computed(() => batch.value?.status === 'preflighted' && batch.value.row_count > 0 && readyCount.value === batch.value.row_count && !batch.value.job_state)
const canImport = computed(() => ['approved', 'importing'].includes(batch.value?.status) && !BUSY_JOB.includes(batch.value?.job_state))
/** Rows in the uploaded file: the checked rows plus students skipped as already in CDM Portal. */
const sourceCount = computed(() => (batch.value?.row_count || 0) + (selected.value?.batch?.batch_id === batch.value?.batch_id ? selected.value?.skipped_count || 0 : 0))

function suggestApprovalNotes() {
  const now = new Date()
  const pad = (value) => String(value).padStart(2, '0')
  const date = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
  const time = `${pad(now.getHours())}:${pad(now.getMinutes())}`
  const name = selected.value?.original_name || `batch #${batch.value.batch_id}`
  const skipped = sourceCount.value - batch.value.row_count
  suggestions.reconciliation = `${name}: ${sourceCount.value} rows in the Access table`
    + (skipped ? `, ${skipped} already in CDM Portal (skipped)` : '')
    + `, ${batch.value.row_count} checked and ready. Counts compared ${date}.`
  suggestions.backup = `cdm_portal database backup made ${date} ${time}, before importing ${name}`
  approval.approval_reference = suggestions.reconciliation.slice(0, 255)
  approval.backup_reference = suggestions.backup.slice(0, 255)
}

const isWorking = computed(() => BUSY_UPLOAD.includes(selected.value?.state) || BUSY_JOB.includes(batch.value?.job_state))
const slowQueue = ref(false)

function errorText(exception, fallback) {
  return Object.values(exception.response?.data?.errors || {}).flat().join(' ') || exception.response?.data?.message || fallback
}

async function run(action, fallback) {
  busy.value = true
  error.value = ''
  try { return await action() } catch (exception) {
    if (!isStepUpCancelled(exception)) error.value = errorText(exception, fallback)
    return null
  } finally { busy.value = false }
}

async function refresh() {
  const [uploadResponse, batchResponse] = await Promise.all([
    apiClient.get(`${API}/uploads`),
    apiClient.get('/registrar/legacy-migration/batches'),
  ])
  uploads.value = uploadResponse.data.data || []
  serverBatches.value = (batchResponse.data.data || []).filter((item) => !item.upload_id)
}

async function load() {
  await run(async () => {
    if (!options.value) options.value = (await apiClient.get(`${API}/options`)).data.data
    await refresh()
  }, 'Migration records could not be loaded.')
}

async function openUpload(id) {
  selectedBatch.value = null
  const detail = await run(async () => (await apiClient.get(`${API}/uploads/${id}`)).data.data, 'This file could not be opened.')
  if (detail) applyDetail(detail, true)
}

function applyDetail(detail, resetForm = false) {
  const changedState = selected.value?.id !== detail.id || selected.value?.state !== detail.state
  selected.value = detail
  if ((resetForm || changedState) && detail.state === 'scanned') prepareForm(detail)
}

const asObject = (value) => (value && typeof value === 'object' && !Array.isArray(value) ? value : {})

function prepareForm(detail) {
  const saved = detail.settings
  const entityFields = options.value?.fields[detail.entity] || {}
  form.mapping = Object.fromEntries(Object.keys(entityFields).map((field) => [field, saved?.mapping?.[field] ?? detail.scan?.suggested_mapping?.[field] ?? null]))
  const reference = `MS Access export: ${detail.original_name}`
  form.defaults = { ...(detail.entity === 'students' ? { record_reference: reference } : { source_reference: reference }), ...asObject(saved?.defaults) }
  // Saved maps can arrive as [] when empty; an array would silently drop the named keys chosen here.
  form.values = Object.fromEntries(Object.entries(asObject(saved?.values)).map(([field, map]) => [field, { ...asObject(map) }]))
  form.date_order = saved?.date_order || 'mdy'
  form.auto_curriculum = saved?.auto_curriculum ?? true
  form.skip_existing = saved?.skip_existing ?? true
  form.result_from_remarks = saved?.result_from_remarks ?? false
}

async function openServerBatch(item) {
  selected.value = null
  const detail = await run(async () => (await apiClient.get(`/registrar/legacy-migration/batches/${item.batch_id}`)).data.data, 'Batch details could not be loaded.')
  if (detail) selectedBatch.value = detail
}

function chooseFile(event) {
  newUpload.file = event.target.files?.[0] || null
}

async function upload() {
  if (!newUpload.file) return
  const body = new FormData()
  body.append('entity', newUpload.entity)
  body.append('file', newUpload.file, newUpload.file.name)
  const created = await run(async () => (await apiClient.post(`${API}/uploads`, body, { timeout: 180000 })).data.data, 'The file could not be uploaded.')
  if (!created) return
  newUpload.file = null
  if (fileInput.value) fileInput.value.value = ''
  notice.value = ''
  await refresh()
  await openUpload(created.id)
}

const targetsFor = (field) => {
  const o = options.value
  if (!o) return []
  switch (field) {
    case 'course_code': return o.courses.map((course) => ({ value: course.course_code, label: `${course.course_code} — ${course.course_name}` }))
    case 'curriculum_code': return o.courses.flatMap((course) => course.curricula.map((curriculum) => ({ value: curriculum.curriculum_code, label: `${curriculum.curriculum_code} (${course.course_code})` })))
    case 'academic_year': return o.academic_years.map((value) => ({ value, label: value }))
    case 'semester': return o.semesters.map((value) => ({ value, label: value }))
    case 'student_status': return o.statuses.map((value) => ({ value, label: value === 'graduated' ? 'graduated (alumni)' : value.replaceAll('_', ' ') }))
    case 'gender': return o.genders.map((value) => ({ value, label: value }))
    case 'official_result': return o.results.map((value) => ({ value, label: value }))
    default: return []
  }
}

/** Distinct file values that still need a decision for each translatable field. */
const translations = computed(() => {
  if (!options.value || !selected.value) return []
  return options.value.value_mapped.filter((field) => field in fields.value).map((field) => {
    const sourceField = field === 'official_result' && form.mapping.official_result == null && form.result_from_remarks ? 'remarks' : field
    const column = columns.value[form.mapping[sourceField]]
    if (!column?.distinct) return null
    const targets = targetsFor(field)
    const known = new Set(targets.map((target) => target.value.toLowerCase()))
    const builtIn = new Set(BUILT_IN[field] || [])
    const values = Object.entries(column.distinct)
      .filter(([value]) => !known.has(value.toLowerCase()) && !builtIn.has(value.toLowerCase()))
      .map(([value, count]) => ({ value, count }))
    return values.length ? { field, label: fields.value[field].label, column: column.name, values, targets } : null
  }).filter(Boolean)
})

function setTranslation(field, source, target) {
  form.values[field] = { ...(form.values[field] || {}) }
  if (target) form.values[field][source] = target
  else delete form.values[field][source]
}

const missingRequired = computed(() => Object.entries(fields.value)
  .filter(([field, rule]) => rule.required && form.mapping[field] == null && !String(form.defaults[field] || '').trim()
    && !(field === 'curriculum_code' && form.auto_curriculum)
    && !(field === 'official_result' && form.result_from_remarks && form.mapping.remarks != null))
  .map(([, rule]) => rule.label))

function sampleOf(index) {
  const value = selected.value?.scan?.samples?.find((row) => String(row[index] || '').trim())?.[index]
  return value ? ` — e.g. ${String(value).slice(0, 24)}` : ''
}

async function check() {
  if (missingRequired.value.length) return
  const detail = await run(async () => (await apiClient.post(`${API}/uploads/${selected.value.id}/settings`, {
    mapping: form.mapping, defaults: form.defaults, values: form.values,
    date_order: form.date_order, auto_curriculum: form.auto_curriculum, skip_existing: form.skip_existing, result_from_remarks: form.result_from_remarks,
  })).data.data, 'The records could not be checked.')
  if (detail) applyDetail(detail)
}

async function remap() {
  const detail = await run(async () => (await apiClient.post(`${API}/uploads/${selected.value.id}/remap`)).data.data, 'The column matching could not be reopened.')
  if (detail) applyDetail(detail, true)
}

async function discard() {
  if (!window.confirm(`Discard "${selected.value.original_name}"? Its check results are removed. No student or grade records are affected.`)) return
  const done = await run(async () => apiClient.delete(`${API}/uploads/${selected.value.id}`), 'The file could not be discarded.')
  if (done) { selected.value = null; await refresh() }
}

async function recheck() {
  await run(async () => apiClient.post(`/registrar/legacy-migration/batches/${batch.value.batch_id}/recheck`), 'The check could not be started.')
  await poll()
}

async function downloadProblems() {
  await run(async () => {
    const response = await apiClient.get(`/registrar/legacy-migration/batches/${batch.value.batch_id}/exceptions`, { responseType: 'blob', timeout: 120000 })
    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = `migration-batch-${batch.value.batch_id}-rows-to-fix.csv`
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  }, 'The list of rows to fix could not be downloaded.')
}

async function approve() {
  const current = batch.value
  if (!canApprove.value || !approval.approval_reference.trim() || !approval.backup_reference.trim()) return
  const response = await run(() => runWithStepUp(() => apiClient.post(`/registrar/legacy-migration/batches/${current.batch_id}/approve`, {
    source_sha256: current.source_sha256,
    reconciled_row_count: current.row_count,
    approval_reference: approval.approval_reference.trim(),
    backup_reference: approval.backup_reference.trim(),
  })), 'Batch approval failed.')
  if (!response) return
  approval.approval_reference = ''
  approval.backup_reference = ''
  notice.value = `Batch #${current.batch_id} approved. Import it when you are ready.`
  await poll()
}

async function withdraw() {
  const target = batch.value
  if (!target || !window.confirm(`Withdraw the approval of batch #${target.batch_id}? Nothing has been imported from it; it returns to "checked" so you can check it again, change the matching or discard it.`)) return
  const response = await run(() => runWithStepUp(() => apiClient.post(`/registrar/legacy-migration/batches/${target.batch_id}/withdraw`)), 'The approval could not be withdrawn.')
  if (response) { suggestedFor = null; approval.backupConfirmed = false; await poll() }
}

async function startImport(target = batch.value) {
  if (!target || !approval.backupConfirmed) return
  if (!window.confirm(`Create ${target.row_count} official ${target.entity === 'students' ? 'student records' : 'grade records'} from batch #${target.batch_id}? Imported records stay in CDM Portal.`)) return
  const response = await run(() => runWithStepUp(() => apiClient.post(`/registrar/legacy-migration/batches/${target.batch_id}/commit`, { source_sha256: target.source_sha256 })), 'The import could not be started.')
  if (response) { notice.value = ''; approval.backupConfirmed = false; await poll() }
}

async function poll() {
  try {
    if (selected.value) applyDetail((await apiClient.get(`${API}/uploads/${selected.value.id}`)).data.data)
    else if (selectedBatch.value) selectedBatch.value = (await apiClient.get(`/registrar/legacy-migration/batches/${selectedBatch.value.batch_id}`)).data.data
    await refresh()
  } catch { /* keep the last view; the next poll retries */ }
}

watch(isWorking, (working) => {
  clearInterval(timer)
  slowQueue.value = false
  busySince = working ? Date.now() : null
  if (working) {
    timer = setInterval(async () => {
      await poll()
      slowQueue.value = ['uploaded', 'queued'].includes(selected.value?.state) || ['recheck_queued', 'commit_queued'].includes(batch.value?.job_state)
        ? Date.now() - busySince > 30000 : false
    }, 2500)
  }
})

watch(() => (canApprove.value ? batch.value?.batch_id : null), (id) => {
  if (id && id !== suggestedFor) {
    suggestedFor = id
    suggestApprovalNotes()
  }
}, { immediate: true })

onMounted(load)
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <section class="migration" aria-labelledby="migration-title">
    <header class="migration-heading">
      <div>
        <p class="migration-kicker">Large imports · students, alumni and previous grades</p>
        <h2 id="migration-title">Migrate from MS Access</h2>
        <p>Bring the registrar's Access tables into CDM Portal. Nothing becomes an official record until you approve the checked file and start the import.</p>
      </div>
      <button type="button" class="migration-quiet" :disabled="busy" @click="load">Refresh</button>
    </header>

    <ol class="migration-guide">
      <li><strong>Export from Access</strong><span>Open the table, then External Data → Excel. Export students first, then grades; split very large grade tables by school year.</span></li>
      <li><strong>Upload and match columns</strong><span>CDM Portal suggests a match for each column; translate codes such as program names.</span></li>
      <li><strong>Fix problem rows</strong><span>Download the rows to fix, correct them in Access, and upload again or check again.</span></li>
      <li><strong>Approve and import</strong><span>Record your reconciliation and backup, then import. Imported accounts stay inactive until claimed.</span></li>
    </ol>

    <p v-if="error" role="alert" class="migration-error">{{ error }}</p>
    <StatusToast v-model="notice" />

    <form class="migration-upload" @submit.prevent="upload">
      <fieldset>
        <legend>What does the file contain?</legend>
        <label><input v-model="newUpload.entity" type="radio" value="students" /> Students and alumni</label>
        <label><input v-model="newUpload.entity" type="radio" value="grades" /> Previous grades</label>
      </fieldset>
      <label class="migration-file"><span>Excel (.xlsx) or CSV export · up to 100 MB and 50,000 records per file</span><input ref="fileInput" type="file" accept=".xlsx,.csv" @change="chooseFile" /></label>
      <button type="submit" :disabled="!newUpload.file || busy">Upload file</button>
    </form>

    <div v-if="uploads.length" class="migration-list" role="list" aria-label="Uploaded files">
      <button v-for="item in uploads" :key="item.id" type="button" role="listitem" class="migration-row" :aria-current="selected?.id === item.id" :disabled="busy" @click="openUpload(item.id)">
        <span><strong>{{ item.original_name }}</strong><small>{{ item.entity === 'students' ? 'Students and alumni' : 'Previous grades' }} · {{ item.row_count ?? '…' }} rows · {{ item.uploaded_by }}</small></span>
        <span class="migration-chip" :data-state="item.batch?.status === 'imported' ? 'imported' : item.state">{{ item.batch?.status === 'approved' ? 'Approved' : item.batch?.job_state === 'committing' ? 'Importing' : STATE_LABELS[item.state] || item.state }}</span>
      </button>
    </div>

    <section v-if="selected" class="migration-detail" aria-live="polite">
      <header><h3>{{ selected.original_name }}</h3><button type="button" class="migration-quiet" @click="selected = null">Close</button></header>

      <p v-if="['uploaded', 'scanning'].includes(selected.state)" class="migration-progress">Reading the file…</p>
      <p v-else-if="['queued', 'processing'].includes(selected.state)" class="migration-progress">Checking {{ selected.row_count }} records against CDM Portal… You can leave this page; the check continues.</p>
      <p v-if="slowQueue" class="migration-warning">This has not started yet. The background worker may be stopped; ask the system administrator to start it.</p>
      <p v-if="selected.state === 'failed'" role="alert" class="migration-error">{{ selected.error }}</p>
      <div v-if="selected.state === 'failed' && !selected.batch && !selected.scan" class="migration-actions"><button type="button" class="migration-quiet" :disabled="busy" @click="discard">Discard file</button></div>

      <template v-if="selected.state === 'scanned' || (selected.state === 'failed' && !selected.batch && selected.scan)">
        <h4>1. Match the file's columns</h4>
        <p class="migration-help">Each CDM Portal field is filled from the column you choose. If a column is blank or missing, the value you type is used instead.</p>
        <div class="migration-table-wrap">
          <table class="migration-map">
            <thead><tr><th>CDM Portal field</th><th>Column in your file</th><th>If blank, use</th></tr></thead>
            <tbody>
              <tr v-for="(rule, field) in fields" :key="field">
                <th scope="row">{{ rule.label }}<small v-if="rule.required">Required</small></th>
                <td>
                  <select v-model="form.mapping[field]" :aria-label="`Column for ${rule.label}`">
                    <option :value="null">— Not in this file —</option>
                    <option v-for="column in columns" :key="column.index" :value="column.index">{{ column.name }}{{ sampleOf(column.index) }}</option>
                  </select>
                  <label v-if="field === 'curriculum_code'" class="migration-inline"><input v-model="form.auto_curriculum" type="checkbox" /> Use the program's active curriculum when blank</label>
                  <label v-if="field === 'official_result' && form.mapping.official_result == null && form.mapping.remarks != null" class="migration-inline"><input v-model="form.result_from_remarks" type="checkbox" /> The Remarks column holds the official result (PASSED, FAILED, INC)</label>
                </td>
                <td><input v-model="form.defaults[field]" type="text" maxlength="255" :aria-label="`Value when ${rule.label} is blank`" /></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="migration-options">
          <label>Dates in the file are written as
            <select v-model="form.date_order"><option value="mdy">Month/Day/Year (Access default, 8/1/2018)</option><option value="dmy">Day/Month/Year (1/8/2018)</option></select>
          </label>
          <label v-if="selected.entity === 'students'" class="migration-inline"><input v-model="form.skip_existing" type="checkbox" /> Skip students already in CDM Portal (useful when running a file again)</label>
        </div>

        <template v-if="translations.length">
          <h4>2. Translate codes</h4>
          <p class="migration-help">These values in your file do not match CDM Portal. Choose what each one means. Common spellings such as M/F, Graduate, LOA and INC are recognized automatically.</p>
          <div v-for="group in translations" :key="group.field" class="migration-translate">
            <h5>{{ group.label }} <small>from column “{{ group.column }}”</small></h5>
            <div v-for="item in group.values" :key="item.value" class="migration-translate-row">
              <span>{{ item.value }} <small>{{ item.count }} rows</small></span>
              <select :value="form.values[group.field]?.[item.value] || ''" :aria-label="`Meaning of ${item.value}`" @change="setTranslation(group.field, item.value, $event.target.value)">
                <option value="">Use as written</option>
                <option v-for="target in group.targets" :key="target.value" :value="target.value">{{ target.label }}</option>
              </select>
            </div>
          </div>
        </template>

        <details class="migration-sample"><summary>First rows of the file</summary>
          <div class="migration-table-wrap"><table><thead><tr><th v-for="column in columns" :key="column.index">{{ column.name }}</th></tr></thead>
            <tbody><tr v-for="(row, index) in selected.scan.samples" :key="index"><td v-for="column in columns" :key="column.index">{{ row[column.index] }}</td></tr></tbody></table></div>
        </details>

        <p v-if="missingRequired.length" class="migration-warning">Still needed: {{ missingRequired.join(', ') }}.</p>
        <div class="migration-actions">
          <button type="button" :disabled="busy || missingRequired.length > 0" @click="check">Check {{ selected.row_count }} records</button>
          <button type="button" class="migration-quiet" :disabled="busy" @click="discard">Discard file</button>
        </div>
      </template>

      <template v-if="batch && !['uploaded', 'scanning', 'queued', 'processing'].includes(selected.state)">
        <div class="migration-summary">
          <div><strong>{{ readyCount + importedCount }}</strong><span>ready{{ importedCount ? ' or imported' : '' }}</span></div>
          <div :class="{ 'migration-bad': reviewCount }"><strong>{{ reviewCount }}</strong><span>need fixing</span></div>
          <div v-if="selected.skipped_count"><strong>{{ selected.skipped_count }}</strong><span>already in CDM Portal, skipped</span></div>
          <div><strong>{{ batch.row_count }}</strong><span>checked in batch #{{ batch.batch_id }}</span></div>
        </div>
        <div v-if="selected.state !== 'imported' && !['approved', 'importing', 'imported'].includes(batch.status)" class="migration-actions">
          <button type="button" class="migration-quiet" :disabled="busy || isWorking" @click="remap">Change column matching</button>
          <button type="button" class="migration-quiet" :disabled="busy || isWorking" @click="recheck">Check again</button>
          <button type="button" class="migration-quiet" :disabled="busy || isWorking" @click="discard">Discard</button>
        </div>
      </template>
    </section>

    <template v-if="serverBatches.length">
      <h3 class="migration-subtitle">Batches loaded on the server</h3>
      <div class="migration-list" role="list">
        <button v-for="item in serverBatches" :key="item.batch_id" type="button" role="listitem" class="migration-row" :aria-current="selectedBatch?.batch_id === item.batch_id" :disabled="busy" @click="openServerBatch(item)">
          <span><strong>{{ item.entity === 'students' ? 'Student identities' : 'Previous grades' }}</strong><small>Batch #{{ item.batch_id }} · {{ item.row_count }} rows</small></span>
          <span class="migration-chip" :data-state="item.status">{{ item.status }}</span>
        </button>
      </div>
    </template>

    <section v-if="batch && (selectedBatch || !['uploaded', 'scanning', 'queued', 'processing'].includes(selected?.state))" class="migration-detail migration-batch" aria-live="polite">
      <header><h3>Batch #{{ batch.batch_id }} · {{ batch.entity === 'students' ? 'Students and alumni' : 'Previous grades' }}</h3>
        <button v-if="selectedBatch" type="button" class="migration-quiet" @click="selectedBatch = null">Close</button></header>
      <p class="migration-help">{{ batch.note }}</p>
      <p v-if="batch.job_state === 'recheck_queued' || batch.job_state === 'rechecking'" class="migration-progress">Checking the records again…</p>
      <p v-if="batch.job_state === 'commit_queued' || batch.job_state === 'committing'" class="migration-progress">
        Importing… {{ importedCount }} of {{ batch.row_count }} records created.
        <progress :value="importedCount" :max="batch.row_count" />
      </p>
      <p v-if="batch.job_state === 'failed'" role="alert" class="migration-error">{{ batch.job_error }}</p>

      <template v-if="reviewCount">
        <h4>Rows to fix</h4>
        <ul class="migration-reasons"><li v-for="(count, reason) in batch.by_reason" :key="reason"><span>{{ REASONS[reason] || reason.replaceAll('_', ' ') }}</span><strong>{{ count }}</strong></li></ul>
        <p class="migration-help">Download the list, fix those rows in Access (or set up the missing program, school year or subject in CDM Portal), then upload the file again or choose “Check again”. Grades can only be checked after their students are imported.</p>
        <button type="button" class="migration-quiet" :disabled="busy" @click="downloadProblems">Download rows to fix (CSV)</button>
      </template>

      <form v-if="canApprove" class="migration-approve" @submit.prevent="approve">
        <h4>Approve the checked file</h4>
        <p>All {{ batch.row_count }} records passed. Compare this count with the Access table, make a database backup, then record both below. Approval alone creates no records.</p>
        <label>Reconciliation reference<input v-model="approval.approval_reference" required minlength="10" maxlength="255" placeholder="e.g. Access Students table count 4,812 checked 2026-12-07" />
          <small class="migration-suggest">Suggested from this check ({{ sourceCount }} {{ sourceCount === 1 ? 'row' : 'rows' }} in the file). If your Access table shows a different count, change it here and find out why before approving.
            <button v-if="approval.approval_reference !== suggestions.reconciliation" type="button" class="migration-link" @click="approval.approval_reference = suggestions.reconciliation">Use suggestion</button></small>
        </label>
        <label>Backup reference<input v-model="approval.backup_reference" required minlength="10" maxlength="255" placeholder="e.g. cdm_portal backup 2026-12-07 09:57" />
          <small class="migration-suggest">Suggested. Replace it with the name or time of the backup you actually made.
            <button v-if="approval.backup_reference !== suggestions.backup" type="button" class="migration-link" @click="approval.backup_reference = suggestions.backup">Use suggestion</button></small>
        </label>
        <button type="submit" :disabled="busy || approval.approval_reference.trim().length < 10 || approval.backup_reference.trim().length < 10">Approve batch</button>
      </form>

      <div v-if="canImport" class="migration-approve">
        <h4>{{ batch.status === 'importing' ? 'Continue the import' : 'Import the approved records' }}</h4>
        <p>{{ batch.row_count }} {{ batch.entity === 'students' ? 'student and alumni records (inactive until claimed)' : 'verified previous grades' }} will be created. The import runs in steps of 100; if it stops, start it again to continue where it left off.</p>
        <label class="migration-inline"><input v-model="approval.backupConfirmed" type="checkbox" /> The backup recorded at approval is complete and can be restored.</label>
        <button type="button" :disabled="busy || !approval.backupConfirmed" @click="startImport()">{{ batch.status === 'importing' ? 'Continue import' : `Import ${batch.row_count} records` }}</button>
        <p v-if="batch.status === 'approved' && !importedCount" class="migration-help">If the import keeps failing (for example, a student was added by hand after approval), withdraw the approval, then check the file again or change the column matching.
          <button type="button" class="migration-link" :disabled="busy" @click="withdraw">Withdraw approval</button></p>
      </div>

      <p v-if="batch.status === 'imported'" class="migration-success">Import complete: {{ importedCount }} records created{{ batch.committed_at ? ` on ${new Date(batch.committed_at).toLocaleString()}` : '' }}.
        <router-link v-if="batch.entity === 'students'" to="/student-management?tab=students">View in Student Records</router-link></p>
    </section>
  </section>
</template>

<style scoped>
.migration{border:1px solid var(--border-color);border-radius:14px;background:var(--bg-surface);padding:20px;display:grid;gap:16px;color:var(--text-primary)}
.migration-heading,.migration-detail>header{display:flex;justify-content:space-between;align-items:start;gap:16px}
.migration-heading h2{font-size:1.15rem;margin:2px 0}.migration-heading p,.migration-help{color:var(--text-secondary);line-height:1.5;margin:4px 0}
.migration-kicker{font-size:.72rem;color:var(--success)!important;font-weight:800;text-transform:uppercase;letter-spacing:.08em;margin:0!important}
.migration button{font:inherit;cursor:pointer;border:1px solid #087443;border-radius:8px;background:#087443;color:#fff;font-weight:700;padding:9px 14px}
.migration button.migration-quiet,.migration button.migration-row{background:var(--bg-surface);color:var(--text-primary);border:1px solid var(--border-color);font-weight:600}
.migration button:disabled{opacity:.5;cursor:not-allowed}
.migration-guide{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;counter-reset:step}
.migration-guide li{border:1px solid var(--border-color);border-radius:10px;padding:12px;display:grid;gap:5px;align-content:start;line-height:1.45}
.migration-guide li::before{counter-increment:step;content:counter(step);display:grid;place-items:center;width:24px;height:24px;border-radius:50%;background:var(--success-bg);color:var(--success);font-weight:800}
.migration-guide span{color:var(--text-secondary);font-size:.84rem}
.migration-upload{display:flex;flex-wrap:wrap;align-items:end;gap:14px;padding:14px;border:1px dashed var(--border-color);border-radius:10px}
.migration-upload fieldset{border:0;margin:0;padding:0;display:flex;gap:14px;flex-wrap:wrap}.migration-upload legend{font-weight:700;margin-bottom:6px}
.migration-file{display:grid;gap:5px;font-size:.84rem;color:var(--text-secondary);max-width:100%}.migration-file input{max-width:100%}
.migration-list{display:grid;gap:6px}
.migration button.migration-row{display:flex;justify-content:space-between;align-items:center;gap:14px;text-align:left;border-radius:9px;padding:11px 12px}
.migration button.migration-row:hover:not(:disabled){border-color:#087443}
.migration button.migration-row[aria-current=true]{border-color:#087443;background:var(--bg-hover);color:var(--text-primary)}
.migration-row span:first-child{display:grid;gap:3px;min-width:0}.migration-row strong{overflow-wrap:anywhere;color:inherit}.migration-row small{color:var(--text-secondary);font-weight:500}
.migration-chip{font-size:.75rem;font-weight:700;border-radius:999px;padding:3px 10px;background:var(--bg-surface-alt);color:var(--text-primary);white-space:nowrap;text-transform:capitalize}
.migration-chip[data-state=uploaded],.migration-chip[data-state=scanning],.migration-chip[data-state=queued],.migration-chip[data-state=processing]{background:var(--warning-bg);color:var(--warning)}
.migration-chip[data-state=scanned]{background:var(--info-bg);color:var(--info)}
.migration-chip[data-state=ready],.migration-chip[data-state=preflighted]{background:var(--success-bg);color:var(--success)}.migration-chip[data-state=imported]{background:#087443;color:#fff}
.migration-chip[data-state=failed]{background:var(--danger-bg);color:var(--danger)}
.migration-detail{border-top:1px solid var(--border-color);padding-top:14px;display:grid;gap:12px}
.migration-detail h3{font-size:1rem;margin:0;overflow-wrap:anywhere}.migration-detail h4{margin:6px 0 0;font-size:.95rem}.migration-detail h5{margin:0 0 6px;font-size:.88rem}
.migration-table-wrap{overflow-x:auto;border:1px solid var(--border-color);border-radius:9px}
.migration-table-wrap table{border-collapse:collapse;width:100%;font-size:.84rem}
.migration-table-wrap th,.migration-table-wrap td{padding:8px 10px;border-bottom:1px solid var(--border-color);text-align:left;vertical-align:top}
.migration-map th small{display:block;color:#a35b00;font-weight:600;font-size:.72rem}
.migration-map select,.migration-map input,.migration-options select,.migration-translate select,.migration-approve input{font:inherit;padding:7px 8px;border:1px solid var(--border-color);border-radius:7px;background:var(--bg-surface);color:inherit;max-width:100%}
.migration-map select{min-width:200px}.migration-inline{display:flex;gap:6px;align-items:center;margin-top:6px;font-size:.82rem;color:var(--text-secondary)}
.migration-options{display:flex;flex-wrap:wrap;gap:16px;align-items:center}.migration-options>label:first-child{display:grid;gap:5px;font-weight:600}
.migration-translate{border:1px solid var(--border-color);border-radius:9px;padding:12px}
.migration-translate-row{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:6px 0;border-bottom:1px solid var(--border-color);flex-wrap:wrap}
.migration-translate-row small,.migration-translate h5 small{color:var(--text-secondary);font-weight:400}
.migration-sample summary{cursor:pointer;font-weight:600}
.migration-actions{display:flex;gap:10px;flex-wrap:wrap}
.migration-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px}
.migration-summary div{border:1px solid var(--border-color);border-radius:9px;padding:10px;display:grid}
.migration-summary strong{font-size:1.4rem}.migration-summary span{color:var(--text-secondary);font-size:.82rem}
.migration-summary .migration-bad{border-color:var(--danger);background:var(--danger-bg)}
.migration-reasons{list-style:none;margin:0;padding:0;max-width:560px}
.migration-reasons li{display:flex;justify-content:space-between;gap:14px;border-bottom:1px solid var(--border-color);padding:7px 0}
.migration-approve{display:grid;gap:10px;max-width:620px;padding:14px;border:1px solid var(--border-color);border-radius:10px}
.migration-approve h4,.migration-approve p{margin:0}.migration-approve>label:not(.migration-inline){display:grid;gap:5px;font-weight:600}
.migration-approve button{justify-self:start}
.migration-suggest{font-weight:400;font-size:.8rem;color:var(--text-secondary);line-height:1.45}
.migration button.migration-link{background:none;border:0;padding:0 0 0 4px;color:#087443;font-size:inherit;font-weight:700;text-decoration:underline;cursor:pointer}
.migration-progress{margin:0;font-weight:600;display:grid;gap:6px}.migration-progress progress{width:100%;max-width:420px}
.migration-error,.migration-warning,.migration-notice,.migration-success{margin:0;padding:10px 12px;border-radius:8px;line-height:1.45}
.migration-error{background:var(--danger-bg);color:var(--danger)}.migration-warning{background:var(--warning-bg);color:var(--warning)}
.migration-notice,.migration-success{background:var(--success-bg);color:var(--success)}.migration-success a{margin-left:8px;font-weight:700;color:inherit}
.migration-subtitle{font-size:.95rem;margin:4px 0 0}
@media(max-width:900px){.migration-guide{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:600px){.migration-guide{grid-template-columns:1fr}.migration-heading,.migration-detail>header{flex-direction:column}.migration{padding:14px}}
</style>
