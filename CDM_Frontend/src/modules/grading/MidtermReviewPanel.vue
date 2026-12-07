<script setup>
import StatusToast from '../../components/StatusToast.vue'
import { onMounted, ref } from 'vue'
import { isStepUpCancelled, useStepUpAuth } from '../../composables/useStepUpAuth'
import { gradingError, gradingService } from './gradingService'

const { runWithStepUp } = useStepUpAuth()
const data = ref(null)
const open = ref(null)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const reason = ref('')
const releaseAt = ref('')

const STATUS = { submitted: 'Waiting for review', approved: 'Approved', published: 'Published to students' }

async function load() {
  try { data.value = await gradingService.midterms() } catch (exception) { error.value = gradingError(exception) }
}

async function act(sheet, request, message) {
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await runWithStepUp(request)
    notice.value = message
    reason.value = ''
    releaseAt.value = ''
    await load()
    open.value = data.value?.sheets.find((item) => item.id === sheet.id)?.id ?? null
  } catch (exception) {
    if (!isStepUpCancelled(exception)) error.value = gradingError(exception)
  } finally { busy.value = false }
}

const approve = (sheet) => act(sheet, () => gradingService.reviewMidterm(sheet.id, 'approve', sheet.version), `Midterm for ${sheet.subject_code} approved. Publish it now or schedule it.`)
const returnMidterm = (sheet) => reason.value.trim().length >= 3
  && act(sheet, () => gradingService.reviewMidterm(sheet.id, 'return', sheet.version, reason.value.trim()), `Midterm for ${sheet.subject_code} returned to the Professor.`)
const publishNow = (sheet) => window.confirm(`Publish the Midterm grades of ${sheet.subject_code} (${sheet.section}) to its students now?`)
  && act(sheet, () => gradingService.publishMidterm(sheet.id, sheet.version), `Midterm for ${sheet.subject_code} published to students.`)
const schedule = (sheet) => releaseAt.value
  && act(sheet, () => gradingService.publishMidterm(sheet.id, sheet.version, new Date(releaseAt.value).toISOString()), `Midterm for ${sheet.subject_code} scheduled for ${new Date(releaseAt.value).toLocaleString()}.`)

const when = (value) => (value ? new Date(value).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }) : '—')

onMounted(load)
</script>

<template>
  <section class="midterm-review" aria-labelledby="midterm-review-title">
    <header>
      <div>
        <h2 id="midterm-review-title">Midterm grades</h2>
        <p>Professors submit Midterm grades before Finals. Approve them, then publish now or on a date; students see only published Midterms. Final grade sheets are reviewed below.</p>
      </div>
      <div v-if="data" class="midterm-counts">
        <span><strong>{{ data.summary.submitted }}</strong> waiting</span>
        <span><strong>{{ data.summary.approved }}</strong> approved</span>
        <span><strong>{{ data.summary.published }}</strong> published</span>
      </div>
    </header>
    <p v-if="error" class="midterm-error" role="alert">{{ error }}</p>
    <StatusToast v-model="notice" />
    <p v-if="data && !data.sheets.length" class="midterm-empty">No Midterm grades have been submitted yet.</p>

    <div v-for="sheet in data?.sheets || []" :key="sheet.id" class="midterm-sheet">
      <button type="button" class="midterm-row" :aria-expanded="open === sheet.id" @click="open = open === sheet.id ? null : sheet.id">
        <span><strong>{{ sheet.subject_code }}</strong> {{ sheet.subject_name }}<small>{{ sheet.course }} · {{ sheet.section }} · {{ sheet.term }} · {{ sheet.professor }}</small></span>
        <em :data-state="sheet.midterm_status">{{ sheet.midterm_status === 'approved' && sheet.midterm_release_at ? `Scheduled ${when(sheet.midterm_release_at)}` : STATUS[sheet.midterm_status] }}</em>
      </button>
      <div v-if="open === sheet.id" class="midterm-detail">
        <div class="midterm-table-wrap">
          <table>
            <thead><tr><th>Student no.</th><th>Student</th><th>Midterm grade</th><th>Grade point</th></tr></thead>
            <tbody><tr v-for="row in sheet.results" :key="row.student_number"><td>{{ row.student_number }}</td><td>{{ row.student_name }}</td><td>{{ Number(row.midterm_grade).toFixed(2) }}</td><td>{{ row.grade_point === null ? '—' : Number(row.grade_point).toFixed(2) }}</td></tr></tbody>
          </table>
        </div>
        <p class="midterm-meta">Submitted {{ when(sheet.midterm_submitted_at) }}<template v-if="sheet.midterm_published_at"> · Published {{ when(sheet.midterm_published_at) }}</template></p>
        <div v-if="sheet.midterm_status === 'submitted'" class="midterm-actions">
          <button type="button" class="grading-button primary" :disabled="busy" @click="approve(sheet)">Approve Midterm</button>
        </div>
        <div v-if="sheet.midterm_status === 'approved'" class="midterm-actions">
          <button type="button" class="grading-button primary" :disabled="busy" @click="publishNow(sheet)">Publish now</button>
          <label>or publish on <input v-model="releaseAt" type="datetime-local" :min="new Date().toISOString().slice(0, 16)" /></label>
          <button type="button" class="grading-button" :disabled="busy || !releaseAt" @click="schedule(sheet)">Schedule</button>
        </div>
        <div v-if="['submitted', 'approved'].includes(sheet.midterm_status)" class="midterm-actions">
          <label class="midterm-reason">Return to the Professor with a reason<input v-model="reason" type="text" maxlength="2000" placeholder="e.g. Recheck the Major Exam scores" /></label>
          <button type="button" class="grading-button" :disabled="busy || reason.trim().length < 3" @click="returnMidterm(sheet)">Return Midterm</button>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.midterm-review{border:1px solid var(--border-color);border-radius:12px;padding:16px;display:grid;gap:10px;background:var(--bg-surface);margin-bottom:16px}
.midterm-review>header{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;align-items:start}
.midterm-review h2{font-size:1.05rem;margin:0 0 4px}.midterm-review header p{margin:0;color:var(--text-secondary);max-width:640px;line-height:1.5}
.midterm-counts{display:flex;gap:12px;flex-wrap:wrap;font-size:.85rem;color:var(--text-secondary)}.midterm-counts strong{color:var(--text-primary);font-size:1.05rem}
.midterm-sheet{border:1px solid var(--border-color);border-radius:9px;overflow:hidden}
.midterm-row{width:100%;display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px 12px;background:var(--bg-surface);border:0;text-align:left;font:inherit;color:inherit;cursor:pointer}
.midterm-row small{display:block;color:var(--text-secondary);font-size:.8rem}
.midterm-row em{font-style:normal;font-size:.78rem;font-weight:700;padding:3px 9px;border-radius:999px;background:var(--warning-bg);color:var(--warning);white-space:nowrap}
.midterm-row em[data-state=approved]{background:var(--info-bg);color:var(--info)}.midterm-row em[data-state=published]{background:var(--success-bg);color:var(--success)}
.midterm-detail{border-top:1px solid var(--border-color);padding:10px 12px;display:grid;gap:10px}
.midterm-table-wrap{overflow-x:auto;max-height:320px;border:1px solid var(--border-color);border-radius:8px}
.midterm-table-wrap table{border-collapse:collapse;width:100%;font-size:.85rem}.midterm-table-wrap th,.midterm-table-wrap td{padding:6px 9px;border-bottom:1px solid var(--border-color);text-align:left}
.midterm-meta{margin:0;font-size:.8rem;color:var(--text-secondary)}
.midterm-actions{display:flex;gap:8px;flex-wrap:wrap;align-items:end}
.midterm-actions label{display:grid;gap:4px;font-size:.82rem}.midterm-reason{flex:1;min-width:240px}
.midterm-actions input{font:inherit;padding:6px 8px;border:1px solid var(--border-color);border-radius:7px;background:var(--bg-surface);color:inherit}
.midterm-error,.midterm-notice,.midterm-empty{margin:0;padding:8px 10px;border-radius:8px}
.midterm-error{background:var(--danger-bg);color:var(--danger)}.midterm-notice{background:var(--success-bg);color:var(--success)}.midterm-empty{color:var(--text-secondary);background:var(--bg-surface-alt)}
</style>
