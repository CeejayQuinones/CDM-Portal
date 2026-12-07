<script setup>
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { formatExactDateTime, formatRelativeTime } from '../document-request/documentRequestPresentation'
import { useAuthStore } from '../../stores/authStore'
import { getRegistrarDashboard } from './registrarDashboardService'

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
const dashboard = ref({
  summary: {},
  recent_activity: [],
  todays_appointments: [],
})

const summaryCards = computed(() => [
  {
    key: 'total_students',
    label: 'Total Students',
    value: dashboard.value.summary.total_students ?? 0,
    tone: 'green',
  },
  {
    key: 'pending_document_requests',
    label: 'Pending Document Requests',
    value: dashboard.value.summary.pending_document_requests ?? 0,
    tone: 'yellow',
  },
  {
    key: 'todays_appointments',
    label: "Today's Appointments",
    value: dashboard.value.summary.todays_appointments ?? 0,
    tone: 'teal',
  },
  {
    key: 'students_without_record_location',
    label: 'No Record Location',
    value: dashboard.value.summary.students_without_record_location ?? 0,
    tone: 'amber',
  },
])

const priorityItems = computed(() => [
  {
    key: 'pending-documents',
    count: dashboard.value.summary.pending_document_requests ?? 0,
    title: 'Pending document requests',
    detail: 'Review requests awaiting Registrar processing.',
    to: { name: 'registrar-document-requests' },
    tone: 'priority',
  },
  {
    key: 'missing-documents',
    count: dashboard.value.summary.students_with_unresolved_requirements ?? dashboard.value.summary.students_with_missing_documents ?? 0,
    title: 'Incomplete student requirements',
    detail: 'Open Student Records requiring document follow-up.',
    to: { name: 'student-management' },
    tone: 'warning',
  },
  {
    key: 'record-location',
    count: dashboard.value.summary.students_without_record_location ?? 0,
    title: 'Records without a physical location',
    detail: 'Assign or verify the physical filing location.',
    to: { name: 'physical-records' },
    tone: 'warning',
  },
  {
    key: 'appointments',
    count: dashboard.value.summary.todays_appointments ?? 0,
    title: "Today's document appointments",
    detail: 'Open the current appointment schedule.',
    to: { name: 'registrar-document-appointments', query: { group: 'today' } },
    tone: 'schedule',
  },
])

function activityDestination(activity) {
  if (activity.type === 'appointment') return { name: 'registrar-document-appointments' }
  if (activity.type === 'record_location') return { name: 'physical-records' }

  return {
    name: 'registrar-document-requests',
    query: activity.request_id ? { request_id: activity.request_id } : undefined,
  }
}

function formatAppointmentTime(value) {
  if (!value) return 'Time not set'

  const date = new Date(`2000-01-01T${String(value).slice(0, 5)}:00`)
  return new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit' }).format(date)
}

function readableStatus(status) {
  return String(status || 'pending').replaceAll('_', ' ')
}

async function loadDashboard() {
  loading.value = true
  error.value = ''

  try {
    dashboard.value = await getRegistrarDashboard()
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
        <p>The Registrar’s Office at a glance: records, document requests, and today’s appointments.</p>
      </div>
      <button type="button" class="ledger-button retry-button" aria-label="Refresh dashboard" :disabled="loading" @click="loadDashboard">{{ loading ? 'Refreshing…' : 'Refresh' }}</button>
    </header>
    <p v-if="error" class="dashboard-error" role="alert">{{ error }}</p>

    <section class="operations-metric-strip" aria-label="Registrar work summary">
      <div v-for="card in summaryCards" :key="card.key" class="operations-metric">
        <span>{{ card.label }}</span><strong>{{ loading ? '—' : card.value.toLocaleString() }}</strong>
      </div>
    </section>

    <div class="operations-grid">
      <section class="operations-queue" aria-labelledby="priority-work-title">
        <header class="operations-section-heading">
          <h2 id="priority-work-title">Needs attention</h2>
          <span>Live counts</span>
        </header>
        <p v-if="loading" class="operations-state">Loading priority work…</p>
        <div v-else class="priority-list">
          <RouterLink v-for="item in priorityItems" :key="item.key" :to="item.to" class="priority-row" :class="{ 'is-clear': !item.count }">
            <span class="priority-count" :class="item.tone">{{ item.count.toLocaleString() }}</span>
            <span class="priority-copy"><strong>{{ item.title }}</strong><small>{{ item.detail }}</small></span>
            <span class="priority-action">Open <span aria-hidden="true">→</span></span>
          </RouterLink>
        </div>
      </section>

      <aside class="operations-side-column">
        <section class="operations-appointments" aria-labelledby="today-title">
          <header class="operations-section-heading">
            <h2 id="today-title">Today’s appointments</h2>
            <RouterLink :to="{ name: 'registrar-document-appointments', query: { group: 'today' } }">View all</RouterLink>
          </header>
          <p v-if="loading" class="operations-state">Loading schedule…</p>
          <p v-else-if="!dashboard.todays_appointments.length" class="operations-empty">No appointments today. The schedule is clear.</p>
          <div v-else class="compact-appointment-list">
            <RouterLink v-for="appointment in dashboard.todays_appointments" :key="appointment.id" :to="{ name: 'registrar-document-appointments', query: { appointment_id: appointment.id } }">
              <time>{{ formatAppointmentTime(appointment.appointment_time) }}</time>
              <span><strong>{{ appointment.student_name }}</strong><small>{{ appointment.student_number }} · {{ appointment.document }}</small></span>
              <span class="status-badge" :data-status="appointment.status">{{ readableStatus(appointment.status) }}</span>
            </RouterLink>
          </div>
        </section>

        <section class="operations-activity" aria-labelledby="activity-title">
          <header class="operations-section-heading"><h2 id="activity-title">Recent activity</h2></header>
          <p v-if="loading" class="operations-state">Loading recent activity…</p>
          <p v-else-if="!dashboard.recent_activity.length" class="operations-state">No recent activity yet.</p>
          <ol v-else class="compact-activity-list">
            <li v-for="activity in dashboard.recent_activity" :key="activity.id">
              <RouterLink :to="activityDestination(activity)">
                <span><strong>{{ activity.student_name }}</strong><small>{{ activity.action }}</small></span>
                <time :datetime="activity.occurred_at" :title="formatExactDateTime(activity.occurred_at)">{{ formatRelativeTime(activity.occurred_at) }}</time>
              </RouterLink>
            </li>
          </ol>
        </section>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.operations-dashboard { display: grid; gap: 18px; min-width: 0; }
.operations-header { margin-bottom: 4px; }
.dashboard-error { background: var(--ledger-danger-soft, #f8e6e1); border-radius: 4px; color: var(--ledger-danger, #a5362c); margin: 0; padding: 10px 12px; }

/* Four figures in one ruled strip, like the totals line of a ledger page. */
.operations-metric-strip {
  background: var(--ledger-sheet, #fff);
  border: 1px solid var(--ledger-rule, #e3ddcf);
  border-radius: 6px;
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
}
.operations-metric { display: grid; gap: 6px; padding: 16px 20px; }
.operations-metric + .operations-metric { border-left: 1px solid var(--ledger-rule, #e3ddcf); }
.operations-metric span { color: var(--ledger-muted, #646960); font-size: .84rem; }
.operations-metric strong {
  color: var(--ledger-ink, #1c2620);
  font-family: var(--ledger-serif, Georgia, serif);
  font-size: 2rem;
  font-variant-numeric: lining-nums tabular-nums;
  font-weight: 600;
  line-height: 1;
}

.operations-grid { align-items: start; display: grid; gap: 18px; grid-template-columns: minmax(0, 1.6fr) minmax(300px, 1fr); }
.operations-side-column { display: grid; gap: 18px; }
:is(.operations-queue, .operations-appointments, .operations-activity) {
  background: var(--ledger-sheet, #fff);
  border: 1px solid var(--ledger-rule, #e3ddcf);
  border-radius: 6px;
  min-width: 0;
}
.operations-section-heading {
  align-items: baseline;
  border-bottom: 1px solid var(--ledger-rule, #e3ddcf);
  display: flex;
  gap: 12px;
  justify-content: space-between;
  padding: 14px 18px 12px;
}
.operations-section-heading h2 { color: var(--ledger-ink, #1c2620); font-size: 1rem; font-weight: 600; margin: 0; }
.operations-section-heading > span { color: var(--ledger-muted, #646960); font-size: .8rem; }
.operations-section-heading a { color: var(--ledger-green, #0e5e3d); font-size: .84rem; font-weight: 600; text-decoration: none; }
.operations-section-heading a:hover { text-decoration: underline; text-underline-offset: 3px; }
:is(.operations-state, .operations-empty) { color: var(--ledger-muted, #646960); font-size: .88rem; margin: 0; padding: 18px; }

.priority-list { display: grid; }
.priority-row {
  align-items: center;
  color: inherit;
  display: grid;
  gap: 18px;
  grid-template-columns: 92px minmax(0, 1fr) auto;
  padding: 16px 18px;
  text-decoration: none;
}
.priority-row + .priority-row { border-top: 1px solid var(--ledger-rule, #e3ddcf); }
.priority-row:hover { background: var(--ledger-sheet-2, #f8f5ed); }
.priority-count {
  color: var(--ledger-ink, #1c2620);
  font-family: var(--ledger-serif, Georgia, serif);
  font-size: 1.6rem;
  font-variant-numeric: lining-nums tabular-nums;
  font-weight: 600;
  line-height: 1;
  text-align: right;
}
.priority-count.priority { color: var(--ledger-green, #0e5e3d); }
.priority-count.warning { color: var(--ledger-warning, #87590b); }
.priority-row.is-clear .priority-count { color: var(--ledger-muted, #646960); }
.priority-copy { display: grid; gap: 3px; min-width: 0; }
.priority-copy strong { color: var(--ledger-ink, #1c2620); font-size: .95rem; font-weight: 600; }
.priority-copy small { color: var(--ledger-muted, #646960); font-size: .84rem; }
.priority-action { color: var(--ledger-green, #0e5e3d); font-size: .84rem; font-weight: 600; white-space: nowrap; }

.compact-appointment-list { display: grid; }
.compact-appointment-list a {
  align-items: center;
  color: inherit;
  display: grid;
  gap: 12px;
  grid-template-columns: 70px minmax(0, 1fr) auto;
  padding: 11px 18px;
  text-decoration: none;
}
.compact-appointment-list a + a { border-top: 1px solid var(--ledger-rule, #e3ddcf); }
.compact-appointment-list time { color: var(--ledger-ink-2, #45514a); font-variant-numeric: tabular-nums; font-weight: 600; }

.compact-activity-list { list-style: none; margin: 0; max-height: 420px; overflow: auto; padding: 4px 0; }
.compact-activity-list a {
  align-items: baseline;
  color: inherit;
  display: flex;
  gap: 12px;
  justify-content: space-between;
  padding: 9px 18px;
  text-decoration: none;
}
.compact-activity-list a:hover { background: var(--ledger-sheet-2, #f8f5ed); }
:is(.compact-appointment-list, .compact-activity-list) strong { color: var(--ledger-ink, #1c2620); display: block; font-size: .9rem; font-weight: 600; }
:is(.compact-appointment-list, .compact-activity-list) small { color: var(--ledger-muted, #646960); display: block; font-size: .8rem; margin-top: 1px; }
.compact-activity-list time { color: var(--ledger-muted, #646960); flex: 0 0 auto; font-size: .78rem; white-space: nowrap; }

@media (max-width: 1180px) {
  .operations-grid { grid-template-columns: minmax(0, 1fr); }
  .operations-metric-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .operations-metric:nth-child(3) { border-left: 0; }
  .operations-metric:nth-child(n + 3) { border-top: 1px solid var(--ledger-rule, #e3ddcf); }
}
</style>
