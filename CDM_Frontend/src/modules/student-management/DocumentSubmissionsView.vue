<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import PaginationControls from '../../components/PaginationControls.vue'
import HistoryExportMenu from '../../components/HistoryExportMenu.vue'
import { apiClient } from '../../services/apiClient'

// Every document a student hands in, newest first: what it is, which version, when it arrived,
// where it came from and where the review stands. File locations are never shown here.
const STATE_TABS = [
  { value: '', label: 'All' },
  { value: 'pending', label: 'Awaiting review' },
  { value: 'verified', label: 'Verified' },
  { value: 'rejected', label: 'Needs resubmission' },
  { value: 'replaced', label: 'Replaced' },
]
const SOURCE_LABELS = {
  student: 'Student upload',
  enrollment: 'Enrollment application',
  registrar: 'Registrar upload',
  imported: 'Imported record',
}
const EMPTY_FILTERS = { state: '', source: '', document_type_id: '', from: '', to: '', search: '', sort: 'newest' }

const router = useRouter()
const filters = reactive({ ...EMPTY_FILTERS })
const page = ref(1)
const log = ref(null)
const summary = ref({ awaiting_review: 0, submitted_today: 0, submitted_this_week: 0, needs_resubmission: 0 })
const documentTypes = ref([])
const loading = ref(true)
const error = ref('')
let requestId = 0
let searchTimer

const rows = computed(() => log.value?.data || [])
const activeTile = computed(() => {
  const today = isoDate(new Date())
  if (filters.state === 'pending' && !filters.from && !filters.to) return 'awaiting'
  if (filters.state === 'rejected' && !filters.from && !filters.to) return 'resubmission'
  if (!filters.state && filters.from === today && filters.to === today) return 'today'
  if (!filters.state && filters.from === isoDate(daysAgo(6)) && !filters.to) return 'week'
  return ''
})
const tiles = computed(() => [
  { key: 'awaiting', label: 'Awaiting review', value: summary.value.awaiting_review, hint: 'Current files no one has reviewed yet' },
  { key: 'today', label: 'Submitted today', value: summary.value.submitted_today, hint: 'Arrived since midnight' },
  { key: 'week', label: 'Last 7 days', value: summary.value.submitted_this_week, hint: 'Including today' },
  { key: 'resubmission', label: 'Needs resubmission', value: summary.value.needs_resubmission, hint: 'Returned to the student' },
])
const hasFilters = computed(() => Object.entries(filters).some(([key, value]) => value !== EMPTY_FILTERS[key]))
// Rows are grouped by the day they arrived, so a busy week reads like a register.
const days = computed(() => {
  const groups = []
  for (const row of rows.value) {
    const key = row.submitted_at ? isoDate(new Date(row.submitted_at)) : 'unknown'
    let group = groups.at(-1)
    if (!group || group.key !== key) groups.push(group = { key, label: dayLabel(row.submitted_at), rows: [] })
    group.rows.push(row)
  }
  return groups
})

function isoDate(date) {
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000)
  return local.toISOString().slice(0, 10)
}
function daysAgo(count) {
  const date = new Date()
  date.setDate(date.getDate() - count)
  return date
}
function dayLabel(value) {
  if (!value) return 'Date not recorded'
  const date = new Date(value)
  const key = isoDate(date)
  if (key === isoDate(new Date())) return 'Today'
  if (key === isoDate(daysAgo(1))) return 'Yesterday'
  return date.toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
}
function timeOf(value) {
  return value ? new Date(value).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' }) : '—'
}
function ageOf(value) {
  if (!value) return ''
  const minutes = Math.max(0, Math.round((Date.now() - Date.parse(value)) / 60000))
  if (minutes < 1) return 'just now'
  if (minutes < 60) return `${minutes} min ago`
  const hours = Math.round(minutes / 60)
  if (hours < 24) return `${hours} h ago`
  const daysOld = Math.round(hours / 24)
  return daysOld === 1 ? '1 day ago' : `${daysOld} days ago`
}
function shortDate(value) {
  return value ? new Date(value).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' }) : ''
}
function stateLabel(row) {
  if (row.state === 'pending') return 'Awaiting review'
  if (row.state === 'verified') return 'Verified'
  if (row.state === 'replaced') return 'Replaced'
  return row.kind === 'enrollment' ? 'Application rejected' : 'Needs resubmission'
}
function identityOf(row) {
  return row.student_number || (row.applicant_number ? `Applicant ${row.applicant_number}` : 'No student number yet')
}
function openLabel(row) {
  return row.kind === 'enrollment' ? 'Open application' : 'Open documents'
}

// The export takes the same filters as the list, without paging.
const exportParams = () => Object.fromEntries(Object.entries({ ...filters }).filter(([, value]) => value !== ''))

function params() {
  return Object.fromEntries(Object.entries({ ...filters, page: page.value, per_page: 25 }).filter(([, value]) => value !== ''))
}

async function load(nextPage = page.value) {
  page.value = nextPage
  const id = ++requestId
  loading.value = true
  error.value = ''
  try {
    const { data } = await apiClient.get('/registrar/document-submissions', { params: params() })
    if (id !== requestId) return
    log.value = data.data
    summary.value = data.summary
    documentTypes.value = data.document_types
  } catch (reason) {
    if (id !== requestId) return
    error.value = reason.response?.data?.message || 'Document submissions could not be loaded. Try again.'
  } finally {
    if (id === requestId) loading.value = false
  }
}

function setState(value) {
  filters.state = value
  load(1)
}
function selectTile(key) {
  const today = isoDate(new Date())
  const next = {
    awaiting: { state: 'pending', from: '', to: '' },
    today: { state: '', from: today, to: today },
    week: { state: '', from: isoDate(daysAgo(6)), to: '' },
    resubmission: { state: 'rejected', from: '', to: '' },
  }[key]
  Object.assign(filters, activeTile.value === key ? { state: '', from: '', to: '' } : next)
  load(1)
}
function resetFilters() {
  Object.assign(filters, EMPTY_FILTERS)
  load(1)
}
function openRow(row) {
  if (row.kind === 'enrollment') router.push({ path: '/enrollment/applications', query: { application: row.application_id } })
  else router.push({ name: 'student-documents', params: { id: row.student_id } })
}

watch(() => filters.search, () => {
  window.clearTimeout(searchTimer)
  searchTimer = window.setTimeout(() => load(1), 300)
})
watch(() => [filters.source, filters.document_type_id, filters.from, filters.to, filters.sort], () => load(1))

onMounted(() => load(1))
onBeforeUnmount(() => {
  requestId++
  window.clearTimeout(searchTimer)
})
</script>

<template>
  <section class="submissions-page">
    <header class="page-header submissions-header">
      <div>
        <p class="page-kicker">Registrar / Student Records</p>
        <h1 class="page-title">Document Submissions</h1>
        <p class="page-description">Every document students hand in, newest first: what arrived, when, from where, and where its review stands.</p>
      </div>
      <HistoryExportMenu endpoint="/registrar/document-submissions/export" :params="exportParams" :disabled="loading || !rows.length" />
    </header>

    <div class="submission-tiles" role="group" aria-label="Submission summary">
      <button
        v-for="tile in tiles"
        :key="tile.key"
        type="button"
        class="submission-tile"
        :class="[`tile-${tile.key}`, { active: activeTile === tile.key }]"
        :aria-pressed="activeTile === tile.key ? 'true' : 'false'"
        @click="selectTile(tile.key)"
      >
        <span class="tile-label">{{ tile.label }}</span>
        <strong>{{ tile.value }}</strong>
        <small>{{ tile.hint }}</small>
      </button>
    </div>

    <div class="submission-sheet">
      <div class="submission-tabs" role="tablist" aria-label="Review status">
        <button
          v-for="tab in STATE_TABS"
          :key="tab.value || 'all'"
          type="button"
          role="tab"
          :aria-selected="filters.state === tab.value ? 'true' : 'false'"
          @click="setState(tab.value)"
        >{{ tab.label }}</button>
      </div>

      <form class="submission-filters" role="search" @submit.prevent="load(1)">
        <label class="filter-search">
          <span>Search</span>
          <input v-model.trim="filters.search" type="search" placeholder="Student name, student number or document" autocomplete="off" />
        </label>
        <label>
          <span>Document</span>
          <select v-model="filters.document_type_id">
            <option value="">All documents</option>
            <option v-for="type in documentTypes" :key="type.id" :value="String(type.id)">{{ type.name }}</option>
          </select>
        </label>
        <label>
          <span>Source</span>
          <select v-model="filters.source">
            <option value="">All sources</option>
            <option v-for="(text, value) in SOURCE_LABELS" :key="value" :value="value">{{ text }}</option>
          </select>
        </label>
        <label>
          <span>From</span>
          <input v-model="filters.from" type="date" :max="filters.to || undefined" />
        </label>
        <label>
          <span>To</span>
          <input v-model="filters.to" type="date" :min="filters.from || undefined" />
        </label>
        <label>
          <span>Order</span>
          <select v-model="filters.sort">
            <option value="newest">Newest first</option>
            <option value="oldest">Oldest first</option>
          </select>
        </label>
        <button v-if="hasFilters" type="button" class="ledger-button clear-filters" @click="resetFilters">Clear filters</button>
      </form>

      <p v-if="error" class="submission-error" role="alert">{{ error }} <button type="button" class="ledger-button" @click="load()">Try again</button></p>

      <div class="submission-table-wrap" :aria-busy="loading ? 'true' : 'false'">
        <table class="submission-table">
          <caption class="sr-only">Document submissions, grouped by the day they arrived</caption>
          <thead>
            <tr>
              <th scope="col">Time</th>
              <th scope="col">Student</th>
              <th scope="col">Document</th>
              <th scope="col">Source</th>
              <th scope="col">Review</th>
              <th scope="col"><span class="sr-only">Open</span></th>
            </tr>
          </thead>
          <tbody v-for="day in days" :key="day.key">
            <tr class="day-row">
              <th colspan="6" scope="colgroup">{{ day.label }} <span>{{ day.rows.length }} {{ day.rows.length === 1 ? 'submission' : 'submissions' }}</span></th>
            </tr>
            <tr v-for="row in day.rows" :key="row.id" :class="{ 'is-old-version': !row.is_current }">
              <td class="cell-time"><strong>{{ timeOf(row.submitted_at) }}</strong><small>{{ ageOf(row.submitted_at) }}</small></td>
              <td class="cell-student"><strong>{{ row.student_name }}</strong><small>{{ identityOf(row) }}</small></td>
              <td class="cell-document"><strong>{{ row.document_name }}</strong><small>Version {{ row.version }}<template v-if="!row.is_current"> · earlier file</template></small></td>
              <td><span class="source-tag" :class="`source-${row.source}`">{{ SOURCE_LABELS[row.source] || row.source }}</span></td>
              <td class="cell-review">
                <span class="state-chip" :class="`state-${row.state}`">{{ stateLabel(row) }}</span>
                <small v-if="row.reviewed_at && row.state !== 'pending'">{{ row.reviewed_by || 'Registrar' }} · {{ shortDate(row.reviewed_at) }}</small>
                <small v-if="row.review_remark" class="review-remark" :title="row.review_remark">“{{ row.review_remark }}”</small>
              </td>
              <td class="cell-open">
                <button
                  type="button"
                  class="ledger-button"
                  :disabled="row.kind === 'record' ? !row.student_id : !row.application_id"
                  :aria-label="`${openLabel(row)} for ${row.student_name}, ${row.document_name}`"
                  @click="openRow(row)"
                >{{ openLabel(row) }}</button>
              </td>
            </tr>
          </tbody>
          <tbody v-if="!loading && !rows.length">
            <tr class="empty-row">
              <td colspan="6">
                <strong>{{ hasFilters ? 'No submissions match these filters.' : 'No documents have been submitted yet.' }}</strong>
                <span v-if="hasFilters">Clear the filters or widen the dates to see more.</span>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="loading && !rows.length" class="submission-loading" role="status">Loading submissions…</p>
      </div>

      <PaginationControls
        v-if="log && log.last_page > 1"
        :current-page="log.current_page"
        :last-page="log.last_page"
        :total="log.total"
        total-label="submissions"
        :busy="loading"
        aria-label="Document submission pages"
        @page-change="load"
      />
    </div>
  </section>
</template>

<style scoped>
.sr-only { clip: rect(0 0 0 0); clip-path: inset(50%); height: 1px; overflow: hidden; position: absolute; white-space: nowrap; width: 1px; }
.submissions-page { display: grid; gap: 18px; }
.submission-tiles { display: grid; gap: 12px; grid-template-columns: repeat(4, minmax(0, 1fr)); }
.submission-tile { background: var(--ledger-sheet, #fffdf8); border: 1px solid var(--ledger-rule, #ddd5c4); border-radius: var(--ledger-radius, 10px); color: var(--ledger-ink, #1d2a22); cursor: pointer; display: grid; font: inherit; gap: 2px; padding: 12px 14px; position: relative; text-align: left; transition: border-color .15s ease, box-shadow .15s ease, transform .15s ease; }
.submission-tile::before { background: var(--tile-accent, var(--ledger-green, #1f6b46)); border-radius: var(--ledger-radius, 10px) 0 0 var(--ledger-radius, 10px); bottom: -1px; content: ''; left: -1px; position: absolute; top: -1px; width: 4px; }
.submission-tile:hover { border-color: var(--ledger-rule-strong, #b9ae97); transform: translateY(-1px); }
.submission-tile.active { border-color: var(--tile-accent, var(--ledger-green, #1f6b46)); box-shadow: 0 0 0 1px var(--tile-accent, var(--ledger-green, #1f6b46)); }
.submission-tile:focus-visible { outline: 2px solid var(--ledger-gold, #b8892b); outline-offset: 2px; }
.tile-awaiting { --tile-accent: var(--ledger-warning, #8a5a00); }
.tile-today, .tile-week { --tile-accent: var(--ledger-green, #1f6b46); }
.tile-resubmission { --tile-accent: var(--ledger-danger, #a4302a); }
.tile-label { color: var(--ledger-muted, #5d665f); font-size: 12px; font-weight: 700; letter-spacing: .02em; }
.submission-tile strong { font-family: var(--ledger-serif, Georgia, serif); font-size: 28px; font-variant-numeric: tabular-nums; font-weight: 600; line-height: 1.15; }
.submission-tile small { color: var(--ledger-muted, #5d665f); font-size: 12px; }
.submission-sheet { background: var(--ledger-sheet, #fffdf8); border: 1px solid var(--ledger-rule, #ddd5c4); border-radius: var(--ledger-radius, 10px); display: grid; gap: 0; overflow: hidden; }
.submission-tabs { border-bottom: 1px solid var(--ledger-rule, #ddd5c4); padding: 10px 14px 0; }
.submissions-header { align-items: flex-start; display: flex; gap: 16px; justify-content: space-between; }
.submission-filters { align-items: end; border-bottom: 1px solid var(--ledger-rule, #ddd5c4); display: grid; gap: 10px; grid-template-columns: minmax(240px, 2.2fr) minmax(170px, 1.1fr) minmax(170px, 1.1fr) minmax(140px, .8fr) minmax(140px, .8fr) minmax(140px, .8fr) auto; padding: 12px 14px; }
.submission-filters label { display: grid; gap: 4px; margin: 0; min-width: 0; }
.submission-filters label > span { color: var(--ledger-muted, #5d665f); font-size: 12px; font-weight: 700; }
.submission-filters :is(input, select) { box-sizing: border-box; font-size: 14px; height: 38px; min-width: 0; padding: 0 10px; width: 100%; }
.submissions-page .clear-filters { font-size: 13px; min-height: 38px; white-space: nowrap; }
.submission-error { align-items: center; background: var(--ledger-danger-soft, #f8e3e1); color: var(--ledger-danger, #a4302a); display: flex; gap: 10px; justify-content: space-between; margin: 0; padding: 10px 14px; }
.submission-table-wrap { overflow-x: auto; position: relative; }
.submission-table { border-collapse: collapse; min-width: 900px; width: 100%; }
.submissions-page .submission-table :is(thead th, tbody td) { padding: 10px 14px; }
.submissions-page .submission-table thead th { padding-bottom: 8px; padding-top: 10px; white-space: nowrap; }
.submissions-page .submission-table .cell-open .ledger-button { font-size: 13px; min-height: 34px; padding: 0 12px; }
.submission-table td { vertical-align: top; }
.submission-table td :is(strong, small) { display: block; }
.submission-table td strong { font-size: 14px; }
.submission-table td small { color: var(--ledger-muted, #5d665f); font-size: 12px; margin-top: 2px; }
.day-row th { background: var(--ledger-paper, #f6f1e6); border-bottom: 1px solid var(--ledger-rule, #ddd5c4); color: var(--ledger-ink, #1d2a22); font-family: var(--ledger-serif, Georgia, serif); font-size: 15px; font-weight: 600; padding: 9px 14px; position: sticky; text-align: left; top: 0; z-index: 1; }
.day-row th span { color: var(--ledger-muted, #5d665f); font-family: var(--ledger-sans, inherit); font-size: 12px; font-weight: 600; margin-left: 8px; }
.cell-time { white-space: nowrap; width: 110px; }
.cell-time strong { font-variant-numeric: tabular-nums; }
.cell-review { min-width: 190px; }
.review-remark { max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.cell-open { text-align: right; white-space: nowrap; width: 1%; }
.is-old-version td { background: color-mix(in srgb, var(--ledger-paper, #f6f1e6) 55%, transparent); }
.is-old-version .cell-document strong, .is-old-version .cell-student strong { color: var(--ledger-muted, #5d665f); }
.source-tag { border: 1px solid var(--ledger-rule, #ddd5c4); border-radius: 999px; color: var(--ledger-ink, #1d2a22); display: inline-block; font-size: 12px; font-weight: 600; padding: 2px 9px; white-space: nowrap; }
.source-enrollment { border-color: var(--ledger-info, #1f5f8b); color: var(--ledger-info, #1f5f8b); }
.source-registrar { border-color: var(--ledger-gold, #b8892b); }
.state-chip { border-radius: 999px; display: inline-block; font-size: 12px; font-weight: 700; padding: 3px 10px; white-space: nowrap; }
.state-pending { background: var(--ledger-warning-soft, #fbefd5); color: var(--ledger-warning, #8a5a00); }
.state-verified { background: var(--ledger-green-soft, #e2efe6); color: var(--ledger-green, #1f6b46); }
.state-rejected { background: var(--ledger-danger-soft, #f8e3e1); color: var(--ledger-danger, #a4302a); }
.state-replaced { background: var(--ledger-paper, #f6f1e6); color: var(--ledger-muted, #5d665f); }
.empty-row td { padding: 36px 14px; text-align: center; }
.empty-row strong { display: block; font-family: var(--ledger-serif, Georgia, serif); font-size: 17px; }
.empty-row span { color: var(--ledger-muted, #5d665f); display: block; font-size: 13px; margin-top: 4px; }
.submission-loading { color: var(--ledger-muted, #5d665f); font-size: 13px; margin: 0; padding: 24px 14px; text-align: center; }
.submission-sheet :deep(.pagination-controls) { border-top: 1px solid var(--ledger-rule, #ddd5c4); padding: 10px 14px; }
@media (max-width: 1180px) {
  .submission-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .submission-filters { grid-template-columns: repeat(3, minmax(0, 1fr)); }
  .filter-search { grid-column: 1 / -1; }
}
/* Page-width breakpoints: the desktop sidebar makes the page far narrower than the window. */
.submissions-page { container: submissions / inline-size; min-width: 0; }
.submissions-header { flex-wrap: wrap; }
.submission-table-wrap .cell-open { background: var(--ledger-sheet, #fffdf8); box-shadow: -10px 0 12px -12px rgb(0 0 0 / 40%); position: sticky; right: 0; }
.submission-table thead th:last-child { background: var(--ledger-sheet, #fffdf8); position: sticky; right: 0; }
@container submissions (max-width: 1240px) {
  .submission-filters { grid-template-columns: repeat(3, minmax(0, 1fr)); }
  .filter-search { grid-column: 1 / -1; }
  .submissions-page .clear-filters { justify-self: start; }
}
@container submissions (max-width: 900px) {
  .submission-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@container submissions (max-width: 620px) {
  .submission-filters { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@container submissions (max-width: 400px) {
  .submission-tiles, .submission-filters { grid-template-columns: minmax(0, 1fr); }
}
@media (prefers-reduced-motion: reduce) { .submission-tile { transition: none; } }
</style>
