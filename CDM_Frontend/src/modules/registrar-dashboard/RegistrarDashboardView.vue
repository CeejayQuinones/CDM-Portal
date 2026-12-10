<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { formatExactDateTime, formatRelativeTime } from '../document-request/documentRequestPresentation'
import { useAuthStore } from '../../stores/authStore'
import { getRegistrarDashboard } from './registrarDashboardService'
import { REVIEW_TARGET_DAYS, focusSentence, formatSlot, groupQueues, waitText } from './registrarDashboardPresentation'

const auth = useAuthStore()
// Greets the staff member by first name for the time of day, like a note at the top of the day's page.
const greeting = computed(() => {
  const hour = new Date().getHours()
  const part = hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening'
  const name = auth.currentUser?.profile?.first_name
  return name ? `${part}, ${name}` : part
})
const loading = ref(true)
const error = ref('')
const loadedAt = ref(null)
const dashboard = ref({ summary: {}, queues: [], agenda: { items: [] }, tomorrow: {}, week: {}, recent_activity: [] })

const areas = computed(() => groupQueues(dashboard.value.queues))
// Areas with nothing waiting do not take a column; they are named in one line under the queues.
const busyAreas = computed(() => areas.value.filter((area) => area.open.length))
const clearAreas = computed(() => areas.value.filter((area) => !area.open.length).map((area) => area.label))
const agenda = computed(() => dashboard.value.agenda || { items: [] })
const focus = computed(() => focusSentence(dashboard.value))
const week = computed(() => dashboard.value.week || {})
const tomorrow = computed(() => dashboard.value.tomorrow || {})
const number = (value) => Number(value || 0).toLocaleString('en-PH')

function activityDestination(activity) {
  if (activity.type === 'appointment') return { name: 'registrar-document-appointments' }
  if (activity.type === 'record_location') return { name: 'physical-records' }
  return { name: 'registrar-document-requests', query: activity.request_id ? { request_id: activity.request_id } : undefined }
}

const agendaLink = (item) => item.kind === 'visit'
  ? { name: 'student-management', query: { tab: 'visits' } }
  : { name: 'registrar-document-appointments', query: { appointment_id: item.first_appointment_id } }

const statusLabel = (status) => ({ confirmed: 'Confirmed', pending: 'Waiting to confirm', completed: 'Released', scheduled: 'Scheduled' }[status] || status)

async function loadDashboard() {
  loading.value = true
  error.value = ''
  try {
    dashboard.value = await getRegistrarDashboard()
    loadedAt.value = new Date()
  } catch (err) {
    error.value = err.response?.data?.message || 'The dashboard could not be loaded. Please try again.'
  } finally {
    loading.value = false
  }
}

onMounted(loadDashboard)
</script>

<template>
  <section class="operations-dashboard">
    <header class="ledger-page-header operations-header">
      <div>
        <h1>{{ greeting }}</h1>
        <p class="operations-focus" aria-live="polite">{{ loading && !loadedAt ? 'Checking today’s work…' : focus }}</p>
      </div>
      <div class="operations-refresh">
        <small v-if="loadedAt">Updated {{ loadedAt.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' }) }}</small>
        <button type="button" class="ledger-button retry-button" aria-label="Refresh dashboard" :disabled="loading" @click="loadDashboard">{{ loading ? 'Refreshing…' : 'Refresh' }}</button>
      </div>
    </header>
    <p v-if="error" class="dashboard-error" role="alert">{{ error }}</p>

    <div class="operations-grid">
      <section class="operations-panel operations-today" aria-labelledby="today-title">
        <header class="operations-section-heading">
          <div>
            <h2 id="today-title">Today at the counter</h2>
            <span v-if="!loading || loadedAt">{{ number(agenda.students) }} {{ agenda.students === 1 ? 'student' : 'students' }} · {{ number(agenda.appointments) }} {{ agenda.appointments === 1 ? 'document' : 'documents' }} to release · {{ number(agenda.done) }} done</span>
          </div>
          <RouterLink :to="{ name: 'registrar-document-appointments', query: { group: 'today' } }">Full schedule</RouterLink>
        </header>
        <p v-if="loading && !loadedAt" class="operations-state">Loading today’s schedule…</p>
        <p v-else-if="!agenda.items.length" class="operations-empty">No pickups or visits today. The counter is clear.</p>
        <ol v-else class="agenda-list">
          <li v-for="item in agenda.items" :key="`${item.kind}-${item.first_appointment_id || item.short_code}`" :class="{ 'is-done': item.status === 'completed' }">
            <RouterLink :to="agendaLink(item)" class="agenda-row">
              <time :class="{ 'is-unset': !item.time }">{{ formatSlot(item.time) }}</time>
              <span class="agenda-who">
                <strong>{{ item.student_name }}</strong>
                <small>{{ item.student_number }}<template v-if="item.kind === 'visit'"> · Account recovery visit · pass code <b class="agenda-code">{{ item.short_code }}</b></template></small>
                <span v-if="item.kind === 'appointment'" class="agenda-documents">
                  <span v-for="document in item.documents" :key="document.appointment_id" class="agenda-document" :class="{ 'is-unready': !document.ready }" :title="document.ready ? 'Approved and ready to release' : 'Not approved yet: prepare before release'">{{ document.name }}<template v-if="!document.ready"> · not ready</template></span>
                </span>
                <small v-else class="agenda-hint">Check the physical school ID, then correct the email in Account visits.</small>
              </span>
              <span class="status-badge" :data-status="item.status">{{ statusLabel(item.status) }}</span>
            </RouterLink>
          </li>
        </ol>
      </section>

      <aside class="operations-side-column">
        <section class="operations-panel operations-ahead" aria-labelledby="tomorrow-title">
          <header class="operations-section-heading"><h2 id="tomorrow-title">Tomorrow</h2></header>
          <p v-if="!tomorrow.appointments" class="operations-empty">No pickups booked yet.</p>
          <div v-else class="operations-facts">
            <p><strong>{{ number(tomorrow.students) }}</strong> {{ tomorrow.students === 1 ? 'student' : 'students' }} collecting <strong>{{ number(tomorrow.appointments) }}</strong> {{ tomorrow.appointments === 1 ? 'document' : 'documents' }}</p>
            <p v-if="tomorrow.not_ready" class="is-warning"><strong>{{ number(tomorrow.not_ready) }}</strong> still need approval before they can be released.</p>
            <p v-else class="is-good">Every document for tomorrow is approved.</p>
          </div>
        </section>

        <section class="operations-panel" aria-labelledby="week-title">
          <header class="operations-section-heading"><h2 id="week-title">Last 7 days</h2><span>Document requests</span></header>
          <dl class="operations-week">
            <div><dt>Received</dt><dd>{{ number(week.received) }}</dd></div>
            <div><dt>Released</dt><dd>{{ number(week.completed) }}</dd></div>
            <div><dt>Rejected</dt><dd>{{ number(week.rejected) }}</dd></div>
            <div><dt>Days to release</dt><dd>{{ week.average_days_to_complete ?? '—' }}</dd></div>
          </dl>
          <p v-if="week.received > week.completed" class="operations-note">{{ number(week.received - week.completed) }} more came in than were released this week; the backlog is growing.</p>
        </section>
      </aside>
    </div>

    <section class="operations-panel operations-queues" aria-labelledby="queues-title">
      <header class="operations-section-heading">
        <div><h2 id="queues-title">Work queues</h2><span>Oldest first is fairest. Requests should get a decision within {{ REVIEW_TARGET_DAYS }} days.</span></div>
      </header>
      <p v-if="loading && !loadedAt" class="operations-state">Counting open work…</p>
      <div v-else class="queue-areas">
        <section v-for="area in busyAreas" :key="area.key" class="queue-area" :aria-label="area.label">
          <h3>{{ area.label }}<span v-if="area.total">{{ number(area.total) }} open</span></h3>
          <RouterLink v-for="queue in area.open" :key="queue.key" :to="queue.to" class="queue-row" :class="{ 'is-overdue': queue.overdue }">
            <span class="queue-count">{{ number(queue.count) }}</span>
            <span class="queue-copy">
              <strong>{{ queue.label }}</strong>
              <small>{{ queue.hint }}</small>
              <small v-if="waitText(queue)" class="queue-wait">{{ waitText(queue) }}</small>
            </span>
            <span class="queue-action" aria-hidden="true">→</span>
          </RouterLink>
          <p v-if="area.clear.length" class="queue-clear"><span aria-hidden="true">✓</span> Clear: {{ area.clear.join(', ') }}</p>
        </section>
      </div>
      <p v-if="clearAreas.length && !(loading && !loadedAt)" class="queue-clear queue-clear-areas"><span aria-hidden="true">✓</span> Nothing waiting in {{ clearAreas.join(' or ') }}.</p>
    </section>

    <section class="operations-panel operations-activity" aria-labelledby="activity-title">
      <header class="operations-section-heading"><h2 id="activity-title">Recent activity</h2></header>
      <p v-if="loading && !loadedAt" class="operations-state">Loading recent activity…</p>
      <p v-else-if="!dashboard.recent_activity?.length" class="operations-state">No recent activity yet.</p>
      <ol v-else class="compact-activity-list">
        <li v-for="activity in dashboard.recent_activity" :key="activity.id">
          <RouterLink :to="activityDestination(activity)">
            <span><strong>{{ activity.student_name }}</strong><small>{{ activity.action }}<template v-if="activity.detail"> · {{ activity.detail }}</template></small></span>
            <time :datetime="activity.occurred_at" :title="formatExactDateTime(activity.occurred_at)">{{ formatRelativeTime(activity.occurred_at) }}</time>
          </RouterLink>
        </li>
      </ol>
    </section>
  </section>
</template>

<style scoped>
.operations-dashboard { display: grid; gap: 18px; min-width: 0; }
.operations-header { margin-bottom: 0; }
.operations-focus { color: var(--ledger-ink-2, #45514a); max-width: 62ch; }
.operations-refresh { align-items: center; display: flex; gap: 10px; }
.operations-refresh small { color: var(--ledger-muted, #646960); font-size: .78rem; white-space: nowrap; }
.dashboard-error { background: var(--ledger-danger-soft, #f8e6e1); border-radius: 4px; color: var(--ledger-danger, #a5362c); margin: 0; padding: 10px 12px; }

.operations-grid { align-items: start; display: grid; gap: 18px; grid-template-columns: minmax(0, 1.7fr) minmax(280px, 1fr); }
.operations-side-column { display: grid; gap: 18px; }
.operations-panel { background: var(--ledger-sheet, #fff); border: 1px solid var(--ledger-rule, #e3ddcf); border-radius: 6px; min-width: 0; }
.operations-section-heading { align-items: baseline; border-bottom: 1px solid var(--ledger-rule, #e3ddcf); display: flex; gap: 12px; justify-content: space-between; padding: 14px 18px 12px; }
.operations-section-heading div { display: grid; gap: 3px; }
.operations-section-heading h2 { color: var(--ledger-ink, #1c2620); font-size: 1rem; font-weight: 600; margin: 0; }
.operations-section-heading span { color: var(--ledger-muted, #646960); font-size: .8rem; }
.operations-section-heading a { color: var(--ledger-green, #0e5e3d); font-size: .84rem; font-weight: 600; text-decoration: none; white-space: nowrap; }
.operations-section-heading a:hover { text-decoration: underline; text-underline-offset: 3px; }
:is(.operations-state, .operations-empty) { color: var(--ledger-muted, #646960); font-size: .88rem; margin: 0; padding: 18px; }

/* Today: a time-ordered counter list, one row per student. */
.agenda-list { list-style: none; margin: 0; padding: 0; }
.agenda-list li + li { border-top: 1px solid var(--ledger-rule, #e3ddcf); }
.agenda-row { align-items: start; color: inherit; display: grid; gap: 14px; grid-template-columns: 84px minmax(0, 1fr) auto; padding: 13px 18px; text-decoration: none; }
.agenda-row:hover { background: var(--ledger-sheet-2, #f8f5ed); }
.agenda-row time { color: var(--ledger-ink, #1c2620); font-variant-numeric: tabular-nums; font-weight: 700; padding-top: 1px; }
.agenda-row time.is-unset { color: var(--ledger-muted, #646960); font-size: .78rem; font-weight: 600; }
.agenda-who { display: grid; gap: 4px; min-width: 0; }
.agenda-who strong { color: var(--ledger-ink, #1c2620); font-size: .95rem; font-weight: 600; }
.agenda-who small { color: var(--ledger-muted, #646960); font-size: .8rem; }
.agenda-code { color: var(--ledger-ink, #1c2620); font-family: ui-monospace, Consolas, monospace; letter-spacing: .08em; }
.agenda-documents { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 2px; }
.agenda-document { background: var(--ledger-sheet-2, #f3efe4); border-radius: 4px; color: var(--ledger-ink-2, #45514a); font-size: .76rem; padding: 2px 7px; }
.agenda-document.is-unready { background: var(--ledger-warning-soft, #f7ecd4); color: var(--ledger-warning, #87590b); font-weight: 600; }
.agenda-hint { font-style: italic; }
.agenda-list li.is-done .agenda-row { opacity: .55; }

.operations-facts { display: grid; gap: 8px; padding: 14px 18px 16px; }
.operations-facts p { color: var(--ledger-ink-2, #45514a); font-size: .9rem; line-height: 1.45; margin: 0; }
.operations-facts strong { color: var(--ledger-ink, #1c2620); }
.operations-facts .is-warning { color: var(--ledger-warning, #87590b); }
.operations-facts .is-good { color: var(--ledger-green, #0e5e3d); }
.operations-week { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); margin: 0; }
.operations-week div { display: grid; gap: 4px; padding: 12px 18px; }
.operations-week div:nth-child(even) { border-left: 1px solid var(--ledger-rule, #e3ddcf); }
.operations-week div:nth-child(n + 3) { border-top: 1px solid var(--ledger-rule, #e3ddcf); }
.operations-week dt { color: var(--ledger-muted, #646960); font-size: .8rem; }
.operations-week dd { color: var(--ledger-ink, #1c2620); font-family: var(--ledger-serif, Georgia, serif); font-size: 1.45rem; font-variant-numeric: lining-nums tabular-nums; font-weight: 600; margin: 0; }
.operations-note { border-top: 1px solid var(--ledger-rule, #e3ddcf); color: var(--ledger-warning, #87590b); font-size: .82rem; margin: 0; padding: 10px 18px 12px; }

/* Work queues: four areas side by side, each a short ledger of what is open. */
.queue-areas { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); }
.queue-area { border-right: 1px solid var(--ledger-rule, #e3ddcf); display: grid; align-content: start; padding: 6px 0 10px; }
.queue-area:last-child { border-right: 0; }
.queue-area h3 { align-items: baseline; color: var(--ledger-ink, #1c2620); display: flex; font-size: .82rem; font-weight: 700; gap: 8px; justify-content: space-between; letter-spacing: .04em; margin: 0; padding: 10px 18px 6px; text-transform: uppercase; }
.queue-area h3 span { color: var(--ledger-muted, #646960); font-size: .76rem; font-weight: 600; letter-spacing: 0; text-transform: none; }
.queue-row { align-items: start; color: inherit; display: grid; gap: 12px; grid-template-columns: 64px minmax(0, 1fr) auto; padding: 10px 18px; text-decoration: none; }
.queue-row:hover { background: var(--ledger-sheet-2, #f8f5ed); }
.queue-count { color: var(--ledger-ink, #1c2620); font-family: var(--ledger-serif, Georgia, serif); font-size: 1.3rem; font-variant-numeric: lining-nums tabular-nums; font-weight: 600; line-height: 1.1; text-align: right; }
.queue-row.is-overdue .queue-count { color: var(--ledger-danger, #a5362c); }
.queue-copy { display: grid; gap: 2px; min-width: 0; }
.queue-copy strong { color: var(--ledger-ink, #1c2620); font-size: .9rem; font-weight: 600; }
.queue-copy small { color: var(--ledger-muted, #646960); font-size: .78rem; line-height: 1.35; }
.queue-copy .queue-wait { color: var(--ledger-ink-2, #45514a); font-weight: 600; }
.queue-row.is-overdue .queue-wait { color: var(--ledger-danger, #a5362c); }
.queue-action { color: var(--ledger-green, #0e5e3d); font-weight: 700; padding-top: 2px; }
.queue-clear-areas { border-top: 1px solid var(--ledger-rule, #e3ddcf); margin: 0; padding: 10px 18px 12px; }
.queue-clear { color: var(--ledger-green, #0e5e3d); font-size: .78rem; margin: 4px 0 0; padding: 4px 18px; }

.compact-activity-list { columns: 2 320px; column-gap: 0; list-style: none; margin: 0; padding: 4px 0; }
.compact-activity-list li { break-inside: avoid; }
.compact-activity-list a { align-items: baseline; color: inherit; display: flex; gap: 12px; justify-content: space-between; padding: 9px 18px; text-decoration: none; }
.compact-activity-list a:hover { background: var(--ledger-sheet-2, #f8f5ed); }
.compact-activity-list strong { color: var(--ledger-ink, #1c2620); display: block; font-size: .9rem; font-weight: 600; }
.compact-activity-list small { color: var(--ledger-muted, #646960); display: block; font-size: .8rem; margin-top: 1px; }
.compact-activity-list time { color: var(--ledger-muted, #646960); flex: 0 0 auto; font-size: .78rem; white-space: nowrap; }

@media (max-width: 1180px) {
  .operations-grid { grid-template-columns: minmax(0, 1fr); }
  .operations-side-column { grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); }
  .queue-area { border-right: 0; border-top: 1px solid var(--ledger-rule, #e3ddcf); }
  .queue-area:first-child { border-top: 0; }
}
@media (max-width: 560px) {
  .agenda-row { grid-template-columns: 64px minmax(0, 1fr); }
  .agenda-row .status-badge { grid-column: 2; justify-self: start; }
}
</style>
