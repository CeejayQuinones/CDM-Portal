<script setup>
import StatusToast from '../../components/StatusToast.vue'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import EnrollmentDialog from './EnrollmentDialog.vue'
import { apiClient } from '../../services/apiClient'
import { label, termLabel, safeError } from './enrollment'
import './enrollment.css'
import './registrarEnrollmentUi4.css'

// First-time applicants hand in their original documents on a Registrar schedule; only then can
// their enrollment be finalized (which creates the Student and files the originals).
const BASE = '/enrollment/physical-documents'
const data = ref(null), busy = ref(false), error = ref(''), notice = ref('')
const periodId = ref(''), selected = ref([]), targetSession = ref('')
const form = ref(null), roster = ref(null), drafts = ref({}), cancelling = ref(null)
let epoch = 0

const sessions = computed(() => data.value?.sessions || [])
const liveSessions = computed(() => sessions.value.filter(session => session.status === 'scheduled'))
const waiting = computed(() => data.value?.waiting || [])
const typeName = id => data.value?.document_types?.find(type => type.id === id)?.document_name || 'Document'
const totals = computed(() => ({
  waiting: waiting.value.length,
  scheduled: liveSessions.value.reduce((sum, session) => sum + session.assigned_count - session.completed_count, 0),
  completed: sessions.value.reduce((sum, session) => sum + session.completed_count, 0),
}))
const clock = value => { if (!value) return ''; const [h, m] = value.split(':').map(Number); return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}` }
const day = value => new Date(`${value}T00:00:00`).toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })
const when = session => `${day(session.scheduled_date)} · ${clock(session.starts_at)}–${clock(session.ends_at)}`
const seats = session => session.capacity ? `${session.assigned_count}/${session.capacity} booked` : `${session.assigned_count} booked`
const today = () => { const now = new Date(); return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10) }

async function run(task, message) {
  const v = ++epoch; busy.value = true; error.value = ''
  try { await task(); if (v === epoch && message) notice.value = message }
  catch (reason) { if (v === epoch) error.value = safeError(reason) }
  finally { if (v === epoch) busy.value = false }
}
async function fetchOverview() {
  const response = await apiClient.get(BASE, { params: periodId.value ? { period_id: periodId.value } : {} })
  data.value = response.data.data
  periodId.value = String(data.value.period?.id || '')
  selected.value = selected.value.filter(id => waiting.value.some(item => item.application_id === id))
  if (!liveSessions.value.some(session => String(session.id) === String(targetSession.value))) targetSession.value = String(liveSessions.value[0]?.id || '')
}
const load = () => run(fetchOverview)

function newSession() {
  form.value = { title: 'Original documents hand-in', scheduled_date: today(), starts_at: '08:00', ends_at: '12:00', venue: 'Registrar Office', instructions: 'Bring the original and one photocopy of each document. Originals are kept on file by the Registrar.', document_type_ids: [...(data.value?.suggested_document_type_ids || [])], capacity: '' }
}
function editSession(session) { form.value = { ...session, document_type_ids: [...session.document_type_ids], capacity: session.capacity ?? '' } }
const saveSession = () => run(async () => {
  const payload = { ...form.value, capacity: form.value.capacity === '' ? null : Number(form.value.capacity) }
  if (form.value.id) await apiClient.put(`${BASE}/sessions/${form.value.id}`, { title: payload.title, scheduled_date: payload.scheduled_date, starts_at: payload.starts_at, ends_at: payload.ends_at, venue: payload.venue, instructions: payload.instructions, document_type_ids: payload.document_type_ids, capacity: payload.capacity, version: payload.version })
  else await apiClient.post(`${BASE}/sessions`, { ...payload, period_id: Number(periodId.value) })
  form.value = null
  await fetchOverview()
}, 'Hand-in schedule saved. Applicants on it were notified of any change.')
const cancelSession = () => run(async () => {
  await apiClient.post(`${BASE}/sessions/${cancelling.value.id}/cancel`, { version: cancelling.value.version })
  cancelling.value = null
  await fetchOverview()
}, 'Schedule cancelled. Its applicants are back on the waiting list and were notified.')

const assign = (all = false) => run(async () => {
  const response = await apiClient.post(`${BASE}/sessions/${targetSession.value}/assign`, all ? { all_waiting: true } : { application_ids: selected.value })
  selected.value = []
  await fetchOverview()
  notice.value = `${response.data.data.assigned} applicant(s) scheduled and notified.`
})

async function fetchRoster(session) {
  const response = await apiClient.get(`${BASE}/sessions/${session.id}`)
  roster.value = response.data.data
  drafts.value = Object.fromEntries(roster.value.applicants.map(item => [item.application_id, {
    received: [...(item.checkin?.received_document_type_ids || [])],
    slot: String(item.checkin?.cabinet_slot?.id || ''), notes: item.checkin?.notes || '',
  }]))
}
const openRoster = session => run(() => fetchRoster(session))
const missing = item => roster.value.session.document_type_ids.filter(id => !drafts.value[item.application_id].received.includes(id))
const saveCheckin = (item, complete) => run(async () => {
  const draft = drafts.value[item.application_id]
  await apiClient.put(`${BASE}/applications/${item.application_id}`, {
    version: item.checkin.version, received_document_type_ids: draft.received,
    cabinet_slot_id: draft.slot ? Number(draft.slot) : null, notes: draft.notes, complete,
  })
  await fetchRoster(roster.value.session)
  await fetchOverview()
}, complete ? 'Originals received and filed. The applicant can now be finalized.' : 'Hand-in saved.')
const removeFromSession = item => run(async () => {
  await apiClient.delete(`${BASE}/applications/${item.application_id}`, { data: { version: item.checkin.version } })
  await fetchRoster(roster.value.session)
  await fetchOverview()
}, 'Applicant removed from this schedule and returned to the waiting list.')

const toggleAll = event => { selected.value = event.target.checked ? waiting.value.map(item => item.application_id) : [] }
onMounted(load)
onBeforeUnmount(() => { epoch++ })
</script>

<template>
  <section class="enrollment-workspace">
  <div class="ui4-staff od-page">
    <header class="ui4-staff-header">
      <div><p class="ui4-kicker">Enrollment management</p><h1>Original Documents</h1><p>First-time applicants hand in their original documents before they become Students. Schedule the hand-in, tick off each original, and file them.</p></div>
      <div v-if="data" class="ui4-header-actions">
        <label class="od-term">Term<select v-model="periodId" :disabled="busy" @change="load"><option v-for="period in data.periods" :key="period.id" :value="String(period.id)">{{ termLabel(period) }}</option></select></label>
        <button type="button" class="ui4-button ui4-primary" :disabled="busy || !data.period" @click="newSession">New hand-in schedule</button>
      </div>
    </header>

    <div v-if="error" class="ui4-feedback ui4-error" role="alert"><span>{{ error }}</span><button type="button" class="ui4-button ui4-outline" :disabled="busy" @click="load">Reload</button></div>
    <StatusToast v-model="notice" />
    <p v-if="busy && !data" class="ui4-loading" role="status">Loading hand-in schedules…</p>

    <template v-if="data">
      <p v-if="!data.period" class="ui4-empty">No enrollment term yet. Create an enrollment period first.</p>
      <template v-else>
        <section class="od-totals" aria-label="Hand-in progress">
          <div><span>Waiting for a schedule</span><strong>{{ totals.waiting }}</strong></div>
          <div><span>Scheduled, not yet received</span><strong>{{ totals.scheduled }}</strong></div>
          <div><span>Originals received</span><strong>{{ totals.completed }}</strong></div>
        </section>

        <section class="ui4-panel" aria-labelledby="od-waiting-title">
          <div class="ui4-panel-head"><div><h2 id="od-waiting-title">Waiting for a schedule</h2><p>Approved first-time applicants. They cannot be finalized until their originals are received.</p></div></div>
          <p v-if="!waiting.length" class="ui4-empty">Nobody is waiting. Newly approved first-time applicants appear here.</p>
          <template v-else>
            <div class="od-assign">
              <label>Schedule<select v-model="targetSession" :disabled="busy || !liveSessions.length"><option v-if="!liveSessions.length" value="">Create a schedule first</option><option v-for="session in liveSessions" :key="session.id" :value="String(session.id)">{{ session.title }} — {{ when(session) }} ({{ seats(session) }})</option></select></label>
              <button type="button" class="ui4-button ui4-outline" :disabled="busy || !targetSession || !selected.length" @click="assign(false)">Add selected ({{ selected.length }})</button>
              <button type="button" class="ui4-button ui4-primary" :disabled="busy || !targetSession" @click="assign(true)">Add everyone waiting</button>
            </div>
            <div class="ui4-table-scroll" role="region" aria-label="Applicants waiting for a schedule" tabindex="0">
              <table class="ui4-records-table"><thead><tr><th scope="col"><input type="checkbox" :checked="selected.length === waiting.length" aria-label="Select everyone waiting" @change="toggleAll"></th><th scope="col">Applicant</th><th scope="col">Program</th><th scope="col">Classification</th></tr></thead>
                <tbody><tr v-for="item in waiting" :key="item.application_id"><td><input v-model="selected" type="checkbox" :value="item.application_id" :aria-label="`Select ${item.name}`"></td><td><strong>{{ item.name }}</strong><small>{{ item.applicant_number || 'Applicant' }}</small></td><td>{{ item.course }}</td><td>{{ label(item.classification) }}</td></tr></tbody>
              </table>
            </div>
          </template>
        </section>

        <section class="ui4-panel" aria-labelledby="od-sessions-title">
          <div class="ui4-panel-head"><div><h2 id="od-sessions-title">Hand-in schedules</h2><p>Applicants are notified of the date, time, venue and the documents to bring.</p></div></div>
          <p v-if="!sessions.length" class="ui4-empty">No hand-in schedules for this term yet.</p>
          <div v-else class="od-sessions">
            <article v-for="session in sessions" :key="session.id" class="od-session" :class="{ 'is-cancelled': session.status === 'cancelled' }">
              <header><div><h3>{{ session.title }}</h3><p>{{ when(session) }}</p><p>{{ session.venue }}</p></div><span class="ui4-status" :data-status="session.status === 'cancelled' ? 'cancelled' : 'approved'">{{ session.status === 'cancelled' ? 'Cancelled' : seats(session) }}</span></header>
              <ul class="od-chips" aria-label="Documents to bring"><li v-for="id in session.document_type_ids" :key="id">{{ typeName(id) }}</li></ul>
              <div class="od-progress" role="img" :aria-label="`${session.completed_count} of ${session.assigned_count} received`"><span :style="{ width: session.assigned_count ? `${(session.completed_count / session.assigned_count) * 100}%` : '0%' }"></span></div>
              <small>{{ session.completed_count }} of {{ session.assigned_count }} received</small>
              <footer v-if="session.status !== 'cancelled'">
                <button type="button" class="ui4-button ui4-primary" :disabled="busy || !session.assigned_count" @click="openRoster(session)">Receive documents</button>
                <button type="button" class="ui4-button ui4-outline" :disabled="busy" @click="editSession(session)">Edit</button>
                <button type="button" class="ui4-button ui4-ghost" :disabled="busy || session.completed_count > 0" @click="cancelling = session">Cancel</button>
              </footer>
            </article>
          </div>
        </section>
      </template>
    </template>

    <EnrollmentDialog v-if="form" labelledby="od-form-title" :busy="busy" wide @cancel="form = null">
      <form class="ui4-form-dialog od-form" @submit.prevent="saveSession">
        <header><p class="ui4-kicker">{{ termLabel(data.period) }}</p><h2 id="od-form-title">{{ form.id ? 'Edit hand-in schedule' : 'New hand-in schedule' }}</h2></header>
        <p v-if="error" class="ui4-dialog-error" role="alert">{{ error }}</p>
        <label>Title<input v-model.trim="form.title" required maxlength="120"></label>
        <div class="od-form-row">
          <label>Date<input v-model="form.scheduled_date" type="date" :min="today()" required></label>
          <label>From<input v-model="form.starts_at" type="time" required></label>
          <label>To<input v-model="form.ends_at" type="time" required></label>
          <label>Capacity<input v-model="form.capacity" type="number" min="1" max="5000" placeholder="No limit"></label>
        </div>
        <label>Venue<input v-model.trim="form.venue" required maxlength="160"></label>
        <label>Instructions for applicants<textarea v-model="form.instructions" rows="3" maxlength="2000"></textarea></label>
        <fieldset class="od-types"><legend>Original documents to bring</legend>
          <label v-for="type in data.document_types" :key="type.id"><input v-model="form.document_type_ids" type="checkbox" :value="type.id"> {{ type.document_name }}</label>
        </fieldset>
        <footer><button type="button" class="ui4-button ui4-outline" :disabled="busy" @click="form = null">Cancel</button><button type="submit" class="ui4-button ui4-primary" :disabled="busy || !form.document_type_ids.length">{{ busy ? 'Saving…' : 'Save schedule' }}</button></footer>
      </form>
    </EnrollmentDialog>

    <EnrollmentDialog v-if="cancelling" labelledby="od-cancel-title" :busy="busy" @cancel="cancelling = null">
      <div class="ui4-form-dialog"><header><p class="ui4-kicker">Hand-in schedule</p><h2 id="od-cancel-title">Cancel {{ cancelling.title }}?</h2></header>
        <p>{{ when(cancelling) }} · {{ cancelling.venue }}. The {{ cancelling.assigned_count }} applicant(s) on it go back to the waiting list and are notified.</p>
        <footer><button type="button" class="ui4-button ui4-outline" :disabled="busy" @click="cancelling = null">Keep schedule</button><button type="button" class="ui4-button ui4-primary" :disabled="busy" @click="cancelSession">Cancel schedule</button></footer>
      </div>
    </EnrollmentDialog>

    <EnrollmentDialog v-if="roster" labelledby="od-roster-title" :busy="busy" wide @cancel="roster = null">
      <div class="ui4-form-dialog od-roster">
        <header><p class="ui4-kicker">{{ when(roster.session) }} · {{ roster.session.venue }}</p><h2 id="od-roster-title">Receive original documents</h2></header>
        <p v-if="error" class="ui4-dialog-error" role="alert">{{ error }}</p>
        <article v-for="item in roster.applicants" :key="item.application_id" class="od-applicant" :class="{ 'is-complete': item.checkin.completed_at }">
          <header><div><strong>{{ item.name }}</strong><small>{{ item.student_number || item.applicant_number }} · {{ item.course }}</small></div><span class="ui4-status" :data-status="item.checkin.completed_at ? 'enrolled' : 'under_review'">{{ item.checkin.completed_at ? 'Received' : `${missing(item).length} to receive` }}</span></header>
          <fieldset :disabled="busy || item.application_status === 'enrolled'"><legend class="ui4-sr-only">Originals received from {{ item.name }}</legend>
            <label v-for="id in roster.session.document_type_ids" :key="id" class="od-check"><input v-model="drafts[item.application_id].received" type="checkbox" :value="id"> {{ typeName(id) }}</label>
          </fieldset>
          <div class="od-file">
            <label>Filed in cabinet slot<select v-model="drafts[item.application_id].slot" :disabled="busy || item.application_status === 'enrolled'"><option value="">Choose slot</option><option v-for="slot in roster.cabinet_slots" :key="slot.id" :value="String(slot.id)">{{ slot.label }}</option></select></label>
            <label>Notes<input v-model="drafts[item.application_id].notes" maxlength="2000" :disabled="busy || item.application_status === 'enrolled'" placeholder="Optional"></label>
          </div>
          <footer v-if="item.application_status !== 'enrolled'">
            <button v-if="!item.checkin.completed_at" type="button" class="ui4-button ui4-ghost" :disabled="busy" @click="removeFromSession(item)">Remove from schedule</button>
            <button type="button" class="ui4-button ui4-outline" :disabled="busy" @click="saveCheckin(item, false)">{{ item.checkin.completed_at ? 'Reopen' : 'Save progress' }}</button>
            <button type="button" class="ui4-button ui4-primary" :disabled="busy || missing(item).length > 0 || !drafts[item.application_id].slot" @click="saveCheckin(item, true)">{{ item.checkin.completed_at ? 'Update filing' : 'Mark complete' }}</button>
          </footer>
          <p v-else class="od-enrolled">Enrolled as a Student. Change the filing in Student Records.</p>
        </article>
        <footer><button type="button" class="ui4-button ui4-outline" :disabled="busy" @click="roster = null">Close</button></footer>
      </div>
    </EnrollmentDialog>
  </div>
  </section>
</template>

<style scoped>
/* Header: the Term picker and the action button share one height and baseline. */
.od-page .ui4-header-actions{display:flex;flex-wrap:wrap;align-items:flex-end;gap:10px}
.od-term{display:grid;gap:5px;font-size:.78rem;font-weight:700}
.od-page .od-term select,.od-page .ui4-header-actions .ui4-button{box-sizing:border-box;height:40px;min-height:40px;margin:0}
.od-page .od-term select{min-width:220px;padding:0 32px 0 12px}
.od-page .ui4-header-actions .ui4-button{padding:0 16px;white-space:nowrap}
/* Dialog forms: evenly spaced fields that never spill past the dialog edge. */
.od-page .od-form,.od-page .od-roster{display:grid;gap:14px;min-width:0}
.od-page .od-form > label,.od-page .od-form-row > label,.od-page .od-file > label{display:grid;gap:6px;min-width:0;margin:0;font-size:.78rem;font-weight:700}
.od-page :is(.od-form,.od-roster) :is(input:not([type=checkbox]),select,textarea){box-sizing:border-box;width:100%;max-width:100%;min-width:0;margin:0}
.od-page .od-form footer,.od-page .od-roster > footer{margin-top:4px}
.od-totals{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:0 0 16px}
.od-page .ui4-panel + .ui4-panel{margin-top:16px}
.od-totals div{display:grid;gap:4px;padding:14px 16px;border-radius:14px;background:var(--desk-surface,#fff);border:1px solid var(--desk-line,#dce7e1)}
.od-totals span{color:var(--desk-muted,#5d6f67);font-size:.8rem}.od-totals strong{font-size:1.6rem}
.od-assign{display:flex;flex-wrap:wrap;align-items:end;gap:10px;margin:0 0 12px}.od-assign label{display:grid;gap:4px;flex:1 1 320px;font-size:.8rem;font-weight:700}
.od-sessions{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px}
.od-session{display:grid;gap:10px;padding:16px;border-radius:14px;border:1px solid var(--desk-line,#dce7e1);background:var(--desk-surface,#fff)}
.od-session.is-cancelled{opacity:.6}
.od-session header,.od-applicant header{display:flex;justify-content:space-between;gap:10px;align-items:start}
.od-session h3{margin:0 0 4px;font-size:1rem}.od-session p{margin:0;color:var(--desk-muted,#5d6f67);font-size:.85rem}
.od-chips{display:flex;flex-wrap:wrap;gap:6px;margin:0;padding:0;list-style:none}.od-chips li{padding:3px 10px;border-radius:999px;background:color-mix(in srgb,var(--desk-accent,#0f7a55) 12%,transparent);font-size:.78rem;font-weight:600}
.od-progress{height:6px;border-radius:999px;background:var(--desk-line,#dce7e1);overflow:hidden}.od-progress span{display:block;height:100%;border-radius:inherit;background:var(--desk-accent,#0f7a55);transition:width .4s ease}
.od-session footer,.od-applicant footer{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end}
.od-form-row{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px}
.od-types{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:10px 16px;margin:0;border:1px solid var(--desk-line,#dce7e1);border-radius:12px;padding:10px 12px}
.od-page .od-types label,.od-page .od-check{display:flex;flex-direction:row;gap:8px;align-items:center;font-weight:500;line-height:1.3}
.od-page :is(.od-types,.od-check) input[type=checkbox]{flex:0 0 auto;width:16px;height:16px;min-height:16px;margin:0}
.od-roster{max-height:80vh;overflow:auto}
.od-applicant{display:grid;gap:10px;padding:14px;border-radius:12px;border:1px solid var(--desk-line,#dce7e1)}
.od-applicant.is-complete{border-color:var(--desk-accent,#0f7a55)}
.od-applicant header small{display:block;color:var(--desk-muted,#5d6f67)}
.od-applicant fieldset{display:flex;flex-wrap:wrap;gap:8px 18px;border:0;margin:0;padding:0}
.od-file{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.4fr);gap:10px}.od-file label{display:grid;gap:4px;font-size:.8rem;font-weight:700}
.od-enrolled{margin:0;color:var(--desk-muted,#5d6f67);font-size:.85rem}
@media (max-width:720px){.od-totals{grid-template-columns:1fr}.od-file{grid-template-columns:1fr}}
</style>
