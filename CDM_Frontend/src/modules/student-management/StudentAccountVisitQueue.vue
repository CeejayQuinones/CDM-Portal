<script setup>
import StatusToast from '../../components/StatusToast.vue'
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { apiClient } from '../../services/apiClient'
import { isStepUpCancelled, useStepUpAuth } from '../../composables/useStepUpAuth'
import { formatVisitDate, formatVisitTime } from '../../utils/accountVisit'

// On its own Student Records tab the queue is the whole page, so it starts expanded.
const props = defineProps({ startOpen: { type: Boolean, default: false } })
const { runWithStepUp } = useStepUpAuth()
const visits = ref([])
const counts = ref({ open: 0, today: 0 })
const today = ref('')
const loading = ref(false)
const error = ref('')
const message = ref('')
const saving = ref(null)
const search = ref('')
const open = ref(props.startOpen)

const normalize = (value) => String(value || '').toLowerCase().replace(/[^a-z0-9]/g, '')
const filtered = computed(() => {
  const term = normalize(search.value)
  if (!term) return visits.value
  return visits.value.filter((visit) => [visit.short_code, visit.reference, visit.full_name, visit.student_number, visit.student?.name, visit.contact_email]
    .some((value) => normalize(value).includes(term)))
})

const errorText = (requestError, fallback) => Object.values(requestError.response?.data?.errors || {}).flat()[0]
  || requestError.response?.data?.message || fallback

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await apiClient.get('/registrar/student-account/visit-requests')
    today.value = data.today || ''
    counts.value = data.counts || { open: data.data.length, today: 0 }
    visits.value = data.data.map((visit) => ({
      ...visit,
      action: '',
      scheduled_date: visit.scheduled_date || visit.preferred_date || '',
      scheduled_time: visit.scheduled_time || (visit.preferred_time === 'afternoon' ? '13:00' : '09:00'),
      decline_reason: '',
      email: visit.contact_email || '',
      physical_school_id_checked: false,
    }))
    if (counts.value.today > 0) open.value = true
  } catch (requestError) {
    error.value = errorText(requestError, 'Unable to load account visits.')
  } finally {
    loading.value = false
  }
}

const canSave = (visit) => ({
  scheduled: Boolean(visit.scheduled_date && visit.scheduled_time),
  declined: visit.decline_reason.trim().length >= 5,
  resolved: visit.can_correct_email && visit.physical_school_id_checked && Boolean(visit.email.trim()),
}[visit.action] || false)

async function save(visit) {
  if (!canSave(visit)) return
  saving.value = visit.id
  error.value = ''
  message.value = ''
  const payload = { status: visit.action }
  if (visit.action === 'scheduled') Object.assign(payload, { scheduled_date: visit.scheduled_date, scheduled_time: visit.scheduled_time })
  if (visit.action === 'declined') payload.decline_reason = visit.decline_reason.trim()
  if (visit.action === 'resolved') Object.assign(payload, { email: visit.email.trim(), physical_school_id_checked: true })
  try {
    const { data } = await runWithStepUp(() => apiClient.patch(`/registrar/student-account/visit-requests/${visit.id}`, payload))
    message.value = data?.message || 'Visit updated.'
    await load()
  } catch (requestError) {
    if (!isStepUpCancelled(requestError)) error.value = errorText(requestError, 'Unable to update the visit.')
  } finally {
    saving.value = null
  }
}

const whenText = (visit) => visit.status === 'scheduled'
  ? `${formatVisitDate(visit.scheduled_date)}, ${formatVisitTime(visit.scheduled_time)}`
  : `Asked for ${formatVisitDate(visit.preferred_date)}, ${formatVisitTime(visit.preferred_time).toLowerCase()}`

onMounted(load)
defineExpose({ load })
</script>

<template>
  <details class="account-visit-queue" :open="open" @toggle="open = $event.target.open">
    <summary>
      Account recovery visits
      <span class="queue-count">{{ counts.open }} open</span>
      <span v-if="counts.today" class="queue-today">{{ counts.today }} today</span>
    </summary>
    <p class="queue-intro">A visit request is not proof of identity. Ask for the student's visit pass code, find it below, then check the physical school ID, name and student number before correcting the email.</p>
    <div class="queue-tools">
      <label>Find a visit<input v-model="search" type="search" placeholder="Pass code, name or student number" autocomplete="off" /></label>
      <button type="button" :disabled="loading" @click="load">{{ loading ? 'Loading…' : 'Reload' }}</button>
    </div>
    <p v-if="error" role="alert" class="queue-error">{{ error }}</p>
    <StatusToast v-model="message" />
    <p v-if="loading && !visits.length">Loading visits…</p>
    <p v-else-if="!visits.length" class="queue-empty">No open account recovery visits.</p>
    <p v-else-if="!filtered.length" class="queue-empty">No open visit matches “{{ search }}”.</p>
    <div v-else class="visit-list">
      <article v-for="visit in filtered" :key="visit.id" :class="{ 'visit-today': visit.is_today }">
        <div class="visit-main">
          <div class="visit-heading">
            <span v-if="visit.is_today" class="visit-badge visit-badge--today">Today</span>
            <span v-else class="visit-badge">{{ visit.status === 'scheduled' ? 'Scheduled' : 'Requested' }}</span>
            <code class="visit-code" title="Visit pass code">{{ visit.short_code }}</code>
          </div>
          <strong>{{ visit.full_name }}</strong>
          <small>{{ visit.student_number }} · contact {{ visit.contact_email }}</small>
          <small>{{ whenText(visit) }}</small>
          <div class="visit-match" :class="visit.student ? (visit.can_correct_email ? 'match-ok' : 'match-warn') : 'match-bad'">
            <template v-if="visit.student">
              Record: <RouterLink :to="`/student-management/${visit.student.id}`">{{ visit.student.name || visit.student_number }}</RouterLink>
              · email on file {{ visit.student.recorded_email || 'none' }}
              <span v-if="visit.correction_blocker" class="match-note">{{ visit.correction_blocker }}</span>
            </template>
            <template v-else>No Student record has this student number.</template>
          </div>
          <small v-if="visit.other_open_requests" class="match-note">{{ visit.other_open_requests }} other open request(s) use this student number.</small>
        </div>
        <div class="visit-controls">
          <div class="visit-actions" role="group" aria-label="Choose an action">
            <button type="button" :class="{ active: visit.action === 'scheduled' }" @click="visit.action = 'scheduled'">{{ visit.status === 'scheduled' ? 'Reschedule' : 'Schedule' }}</button>
            <button type="button" :class="{ active: visit.action === 'resolved' }" :disabled="!visit.can_correct_email" :title="visit.correction_blocker || ''" @click="visit.action = 'resolved'">ID checked · fix email</button>
            <button type="button" :class="{ active: visit.action === 'declined' }" @click="visit.action = 'declined'">Decline</button>
          </div>
          <div v-if="visit.action === 'scheduled'" class="visit-form">
            <label>Date<input v-model="visit.scheduled_date" type="date" :min="today" /></label>
            <label>Time<input v-model="visit.scheduled_time" type="time" /></label>
            <small>The student is e-mailed a visit pass with this date, time and code {{ visit.short_code }}.</small>
          </div>
          <div v-else-if="visit.action === 'resolved'" class="visit-form">
            <label class="visit-wide">New email for the enrollment record<input v-model="visit.email" type="email" autocomplete="off" /></label>
            <label class="visit-check visit-wide"><input v-model="visit.physical_school_id_checked" type="checkbox" /> I checked the physical school ID, name and student number in person</label>
            <small class="visit-wide">The student then activates the account with this email and gets the code there.</small>
          </div>
          <div v-else-if="visit.action === 'declined'" class="visit-form">
            <label class="visit-wide">Reason the student will see<textarea v-model="visit.decline_reason" rows="2" maxlength="500" placeholder="e.g. The student number does not match the name on the school ID." /></label>
          </div>
          <div v-if="visit.action" class="visit-save">
            <button type="button" class="visit-primary" :disabled="saving === visit.id || !canSave(visit)" @click="save(visit)">{{ saving === visit.id ? 'Saving…' : 'Save and e-mail student' }}</button>
            <button type="button" @click="visit.action = ''">Cancel</button>
          </div>
        </div>
      </article>
    </div>
  </details>
</template>

<style scoped>
.account-visit-queue{border:1px solid var(--color-border);border-radius:9px;background:var(--color-surface);min-width:175px}
.account-visit-queue[open]{flex-basis:100%;padding:0 12px 12px}
.account-visit-queue summary{cursor:pointer;font-size:.82rem;font-weight:700;padding:10px 12px;color:var(--color-eerie-black)}
.account-visit-queue[open] summary{padding-left:0}
.queue-count{margin-left:8px;color:var(--color-muted);font-size:.78rem}
.queue-today{margin-left:6px;padding:2px 8px;border-radius:999px;background:#d08a00;color:#fff;font-size:.72rem}
.queue-intro,.queue-empty{font-size:.8rem;color:var(--color-muted)}
.queue-tools{display:flex;flex-wrap:wrap;align-items:end;gap:8px;margin-bottom:10px}
.queue-tools label{display:grid;gap:4px;flex:1 1 240px;font-size:.75rem;font-weight:700}
.queue-tools input,.visit-form input:not([type=checkbox]),.visit-form textarea{min-height:36px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface);color:inherit;padding:6px 8px;font:inherit}
.queue-tools button,.visit-actions button,.visit-save button{min-height:36px;padding:6px 12px;border:1px solid var(--color-border);border-radius:6px;background:var(--color-surface);color:inherit;font-weight:700;cursor:pointer}
.visit-list{display:grid;gap:8px}
.visit-list article{display:grid;grid-template-columns:minmax(220px,1fr) minmax(0,1.4fr);gap:14px;padding:12px;border:1px solid var(--color-border);border-radius:8px}
.visit-list article.visit-today{border:2px solid #d08a00;background:color-mix(in srgb,#d08a00 6%,var(--color-surface))}
.visit-main{display:grid;gap:4px;align-content:start}
.visit-heading{display:flex;align-items:center;gap:8px}
.visit-badge{padding:2px 8px;border-radius:999px;background:var(--color-border);font-size:.7rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em}
.visit-badge--today{background:#d08a00;color:#fff}
.visit-code{font:800 1.05rem/1 ui-monospace,Consolas,monospace;letter-spacing:.12em}
.visit-main small{overflow-wrap:anywhere;color:var(--color-muted)}
.visit-match{font-size:.78rem;padding:6px 8px;border-radius:6px;overflow-wrap:anywhere}
.match-ok{background:color-mix(in srgb,#087654 10%,transparent)}
.match-warn{background:color-mix(in srgb,#d08a00 14%,transparent)}
.match-bad{background:color-mix(in srgb,#a02d1d 12%,transparent)}
.match-note{display:block;color:#a05a00!important;font-weight:700}
.visit-controls{display:grid;gap:10px;align-content:start}
.visit-actions{display:flex;flex-wrap:wrap;gap:6px}
.visit-actions button.active{border-color:var(--color-dartmouth-green);box-shadow:inset 0 0 0 1px var(--color-dartmouth-green)}
.visit-actions button:disabled{opacity:.45;cursor:not-allowed}
.visit-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.visit-form label{display:grid;gap:4px;font-size:.75rem;font-weight:700}
.visit-form small{grid-column:1/-1;color:var(--color-muted)}
.visit-wide{grid-column:1/-1}
.visit-check{display:flex!important;align-items:center;gap:6px}
.visit-save{display:flex;gap:6px}
.visit-save .visit-primary{background:var(--color-dartmouth-green);border-color:var(--color-dartmouth-green);color:#fff}
.visit-save button:disabled{opacity:.5}
.queue-error{color:#a02d1d!important}.queue-success{color:#087654!important}
@media(max-width:760px){.visit-list article{grid-template-columns:1fr}.visit-form{grid-template-columns:1fr}}
</style>
