<script setup>
import StatusToast from '../../components/StatusToast.vue'
import { computed, onMounted, ref } from 'vue'
import { gradingError, gradingService } from './gradingService'

const emit = defineEmits(['saved'])

const options = ref(null)
const draft = ref(null) // { source, rows: [{ min_percentage, max_percentage, grade_point, remark }] }
const draftStart = ref('') // the rows as opened, so "Undo my changes" can put them back
const serverProblems = ref([])
const busy = ref(false)
const error = ref('')
const notice = ref('')

const gradePoints = computed(() => options.value?.grade_points || [])
const remarks = computed(() => options.value?.remarks || ['PASSED', 'FAILED'])

/** Same rules as the server: whole numbers 0-100, each covered by exactly one range. */
const draftCheck = computed(() => {
  if (!draft.value) return { gaps: [], overlaps: [], invalid: [] }
  const counts = Array(101).fill(0)
  const invalid = []
  draft.value.rows.forEach((row, index) => {
    const min = Number(row.min_percentage)
    const max = Number(row.max_percentage)
    if (row.min_percentage === '' || row.max_percentage === '' || !Number.isInteger(min) || !Number.isInteger(max) || min < 0 || max > 100 || min > max) {
      invalid.push(`Row ${index + 1}: use whole numbers from 0 to 100, minimum not above maximum.`)
      return
    }
    for (let grade = min; grade <= max; grade++) counts[grade]++
  })
  return { gaps: ranges(counts.map((count) => count === 0)), overlaps: ranges(counts.map((count) => count > 1)), invalid }
})
const rowsKey = (rows) => JSON.stringify(rows.map(normalizeRow))
const draftChanged = computed(() => Boolean(draft.value) && rowsKey(draft.value.rows) !== draftStart.value)
const draftIsStandard = computed(() => Boolean(draft.value && options.value) && rowsKey(sortRows(draft.value.rows)) === rowsKey(sortRows(options.value.standard)))
const draftReady = computed(() => draft.value && draft.value.rows.length > 0 && !draftCheck.value.invalid.length
  && !draftCheck.value.gaps.length && !draftCheck.value.overlaps.length
  && draft.value.rows.every((row) => gradePoints.value.includes(row.grade_point) && remarks.value.includes(row.remark)))

function ranges(flags) {
  const found = []
  let start = null
  flags.concat(false).forEach((flag, grade) => {
    if (flag && start === null) start = grade
    if (!flag && start !== null) { found.push(start === grade - 1 ? `${start}` : `${start}-${grade - 1}`); start = null }
  })
  return found
}

const normalizeRow = (row) => ({
  min_percentage: row.min_percentage === '' || row.min_percentage === null ? '' : Number(row.min_percentage),
  max_percentage: row.max_percentage === '' || row.max_percentage === null ? '' : Number(row.max_percentage),
  grade_point: Number.isFinite(Number(row.grade_point)) && row.grade_point !== '' ? Number(row.grade_point).toFixed(2) : '',
  remark: String(row.remark || '').toUpperCase(),
})
const sortRows = (rows) => [...rows].sort((a, b) => Number(b.min_percentage) - Number(a.min_percentage))

async function loadOptions() {
  try { options.value = await gradingService.scaleOptions() } catch (exception) { error.value = gradingError(exception) }
}

function openDraft(source, rows, problems = []) {
  draft.value = { source, rows: sortRows(rows.map(normalizeRow)) }
  draftStart.value = rowsKey(draft.value.rows)
  serverProblems.value = problems
  notice.value = ''
  error.value = ''
}

function useStandard() {
  openDraft('Standard scale (edit any row before saving)', options.value.standard)
}

async function editCurrent() {
  busy.value = true
  try {
    const rows = (await gradingService.scales()).filter((row) => row.is_active)
    openDraft('Current active scale', rows.length ? rows : options.value.standard)
  } catch (exception) { error.value = gradingError(exception) } finally { busy.value = false }
}

function closeDraft() {
  draft.value = null
  draftStart.value = ''
  serverProblems.value = []
}

/** Put the standard rows in the editor; nothing is saved until "Save as the active scale". */
function resetToStandard() {
  draft.value.rows = sortRows(options.value.standard.map(normalizeRow))
  serverProblems.value = []
}

function undoChanges() {
  draft.value.rows = JSON.parse(draftStart.value)
  serverProblems.value = []
}

/** Start from an empty table, e.g. to type a completely different scale. */
function removeAllRows() {
  draft.value.rows = []
  serverProblems.value = []
  addRow()
}

function addRow() {
  draft.value.rows.push({ min_percentage: '', max_percentage: '', grade_point: '', remark: 'PASSED' })
}

function removeRow(index) {
  draft.value.rows.splice(index, 1)
}

async function save() {
  if (!draftReady.value) return
  if (!window.confirm('Replace the active grading scale with these rows? Grades already submitted keep their saved grade points; new submissions use this scale.')) return
  busy.value = true
  error.value = ''
  try {
    await gradingService.replaceScale(sortRows(draft.value.rows))
    closeDraft()
    notice.value = 'Grading scale saved. It covers every grade from 0 to 100.'
    await loadOptions()
    emit('saved')
  } catch (exception) {
    error.value = gradingError(exception)
    serverProblems.value = exception.response?.data?.errors?.rows || []
  } finally { busy.value = false }
}

onMounted(loadOptions)
defineExpose({ openDraft, reload: loadOptions })
</script>

<template>
  <section class="scale-manager" aria-labelledby="scale-manager-title">
    <header>
      <div>
        <h2 id="scale-manager-title">Grading scale setup</h2>
        <p v-if="options" :class="options.complete ? 'scale-ok' : 'scale-warn'" role="status">
          <template v-if="options.complete">The active scale covers every grade from 0 to 100.</template>
          <template v-else-if="options.gaps.length === 1 && options.gaps[0] === '0-100'">No active scale yet. Grade points, remarks and GWA stay empty until one is saved.</template>
          <template v-else>Not covered by the active scale: <strong>{{ options.gaps.join(', ') }}</strong>. Those grades get no grade point.</template>
        </p>
        <small v-if="options">{{ options.rounding }}</small>
      </div>
      <div class="scale-manager-actions">
        <button type="button" class="grading-button primary" :disabled="busy || !options" @click="useStandard">Use standard scale</button>
        <button type="button" class="grading-button" :disabled="busy || !options" @click="editCurrent">Edit whole scale</button>
        <slot name="actions" :open-draft="openDraft" :busy="busy" />
      </div>
    </header>
    <p v-if="error" class="scale-error" role="alert">{{ error }}</p>
    <StatusToast v-model="notice" />

    <div v-if="draft" class="scale-draft">
      <div class="scale-draft-head">
        <h3>{{ draft.source }}<span v-if="draftChanged" class="scale-edited">Edited, not saved</span></h3>
        <div class="scale-manager-actions" aria-label="Start over">
          <button type="button" class="grading-button" :disabled="busy || draftIsStandard" @click="resetToStandard">Reset to standard</button>
          <button type="button" class="grading-button" :disabled="busy || !draftChanged" @click="undoChanges">Undo my changes</button>
          <button type="button" class="grading-button danger" :disabled="busy || !draft.rows.length" @click="removeAllRows">Remove all rows</button>
        </div>
      </div>
      <div class="scale-table-wrap">
        <table>
          <thead><tr><th>Minimum grade</th><th>Maximum grade</th><th>Grade point</th><th>Remark</th><th><span class="visually-hidden">Remove</span></th></tr></thead>
          <tbody>
            <tr v-for="(row, index) in draft.rows" :key="index">
              <td><input v-model.number="row.min_percentage" type="number" min="0" max="100" step="1" :aria-label="`Row ${index + 1} minimum grade`" /></td>
              <td><input v-model.number="row.max_percentage" type="number" min="0" max="100" step="1" :aria-label="`Row ${index + 1} maximum grade`" /></td>
              <td><select v-model="row.grade_point" :aria-label="`Row ${index + 1} grade point`"><option value="" disabled>Choose</option><option v-for="point in gradePoints" :key="point" :value="point">{{ point }}</option></select></td>
              <td><select v-model="row.remark" :aria-label="`Row ${index + 1} remark`"><option v-for="remark in remarks" :key="remark" :value="remark">{{ remark }}</option></select></td>
              <td><button type="button" class="scale-remove" :aria-label="`Remove row ${index + 1}`" @click="removeRow(index)">Remove</button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <button type="button" class="grading-button" @click="addRow">Add row</button>
      <ul v-if="draftCheck.invalid.length || draftCheck.gaps.length || draftCheck.overlaps.length || serverProblems.length" class="scale-problems">
        <li v-for="problem in draftCheck.invalid" :key="problem">{{ problem }}</li>
        <li v-if="draftCheck.gaps.length">Not covered by any row: {{ draftCheck.gaps.join(', ') }}</li>
        <li v-if="draftCheck.overlaps.length">Covered by more than one row: {{ draftCheck.overlaps.join(', ') }}</li>
        <li v-for="problem in serverProblems" :key="`server-${problem}`">{{ problem }}</li>
      </ul>
      <p v-else class="scale-ok">Every grade from 0 to 100 is covered exactly once.</p>
      <div class="scale-manager-actions">
        <button type="button" class="grading-button primary" :disabled="busy || !draftReady" @click="save">Save as the active scale</button>
        <button type="button" class="grading-button" :disabled="busy" @click="closeDraft">Cancel</button>
      </div>
    </div>
  </section>
</template>

<style scoped>
.scale-manager{border:1px solid var(--border-color);border-radius:12px;padding:16px;display:grid;gap:12px;background:var(--bg-surface);margin-bottom:14px}
.scale-manager>header{display:flex;justify-content:space-between;gap:16px;align-items:start;flex-wrap:wrap}
.scale-manager h2{font-size:1.05rem;margin:0 0 4px}.scale-manager h3{font-size:.95rem;margin:0}
.scale-manager small{color:var(--text-secondary)}
.scale-manager-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.scale-manager .grading-button{cursor:pointer}.scale-manager .grading-button:disabled{cursor:not-allowed;opacity:.55}
.scale-manager .grading-button.danger{color:var(--danger);border-color:color-mix(in srgb,var(--danger) 45%,transparent)}
.scale-draft-head{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.scale-edited{margin-left:8px;padding:2px 8px;border-radius:999px;background:var(--warning-bg);color:var(--warning);font-size:.72rem;font-weight:700;vertical-align:middle}
.scale-ok,.scale-warn,.scale-error{margin:0;padding:8px 10px;border-radius:8px;line-height:1.45}
.scale-ok{background:var(--success-bg);color:var(--success)}.scale-warn{background:var(--warning-bg);color:var(--warning)}.scale-error{background:var(--danger-bg);color:var(--danger)}
.scale-draft{display:grid;gap:10px;border-top:1px solid var(--border-color);padding-top:12px}
.scale-table-wrap{overflow-x:auto;border:1px solid var(--border-color);border-radius:9px}
.scale-table-wrap table{border-collapse:collapse;width:100%;font-size:.86rem}
.scale-table-wrap th,.scale-table-wrap td{padding:6px 8px;border-bottom:1px solid var(--border-color);text-align:left}
.scale-table-wrap input,.scale-table-wrap select{font:inherit;padding:5px 7px;border:1px solid var(--border-color);border-radius:6px;background:var(--bg-surface);color:inherit;width:100%;min-width:80px}
.scale-remove{font:inherit;border:0;background:none;color:var(--danger);cursor:pointer;text-decoration:underline}
.scale-problems{margin:0;padding:8px 10px 8px 28px;border-radius:8px;background:var(--warning-bg);color:var(--warning);line-height:1.5}
.visually-hidden{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}
</style>
