<script setup>
// Admin > System health: errors caught by the built-in monitor on the server, Website, Desktop
// and Android app. Messages arrive with e-mail addresses and numbers already masked.
import { computed, onMounted, ref, watch } from 'vue'
import { apiClient } from '../../services/apiClient'
import StatusToast from '../../components/StatusToast.vue'
import CdmButton from '../../design-system/CdmButton.vue'
import CdmLoadingState from '../../design-system/CdmLoadingState.vue'
import './adminDashboard.css'

const SOURCES = { server: 'Server', web: 'Website', desktop: 'Desktop app', mobile: 'Android app' }
const status = ref('open')
const source = ref('')
const page = ref(1)
const loading = ref(true)
const error = ref('')
const notice = ref('')
const loadedAt = ref(null)
const busyId = ref(null)
const expanded = ref(null)
const data = ref({ summary: { open: 0, new_today: 0, seen_today: 0, by_source: {} }, items: [], meta: { current_page: 1, last_page: 1, total: 0 } })

const summaryCards = computed(() => [
  { key: 'open', label: 'Open errors', value: data.value.summary.open },
  { key: 'new', label: 'New in the last 24 hours', value: data.value.summary.new_today },
  { key: 'seen', label: 'Happened in the last 24 hours', value: data.value.summary.seen_today },
  { key: 'apps', label: 'Open, by app', value: Object.entries(data.value.summary.by_source || {}).map(([key, total]) => `${SOURCES[key] || key} ${total}`).join(' · ') || 'None' },
])

const formatDateTime = value => value ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—'

const load = async () => {
  loading.value = true
  error.value = ''
  try {
    const { data: response } = await apiClient.get('/admin/system-health/errors', { params: { status: status.value, source: source.value || undefined, page: page.value } })
    data.value = response.data
    loadedAt.value = new Date()
  } catch (err) {
    error.value = err.response?.data?.message || 'System health could not be loaded.'
  } finally {
    loading.value = false
  }
}

const setResolved = async (item, resolved) => {
  busyId.value = item.id
  notice.value = ''
  try {
    const { data: response } = await apiClient.patch(`/admin/system-health/errors/${item.id}/${resolved ? 'resolve' : 'reopen'}`)
    notice.value = response.message
    await load()
  } catch (err) {
    error.value = err.response?.data?.message || 'The error could not be updated.'
  } finally {
    busyId.value = null
  }
}

watch([status, source], () => { page.value = 1; load() })
watch(page, load)
onMounted(load)
</script>

<template>
  <section class="admin-dashboard system-health">
    <header class="ledger-page-header admin-dashboard__header">
      <div><h1>System Health</h1><p>Errors across the server, website, desktop, and Android app.</p></div>
      <div class="admin-dashboard__refresh"><small v-if="loadedAt">Updated {{ loadedAt.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' }) }}</small><button type="button" class="ledger-button" :disabled="loading" aria-label="Refresh system health" @click="load">{{ loading ? 'Refreshing…' : 'Refresh' }}</button></div>
    </header>

    <p v-if="error" class="admin-dashboard__error" role="alert">{{ error }}</p>
    <StatusToast v-model="notice" />

    <div class="admin-summary" :aria-busy="loading">
      <div v-for="card in summaryCards" :key="card.key" class="admin-summary__card">
        <span>{{ card.label }}</span>
        <strong :class="{ 'is-text': card.key === 'apps' }">{{ card.value }}</strong>
      </div>
    </div>

    <section class="admin-panel" aria-labelledby="system-health-list-title">
      <div class="admin-dashboard__heading">
        <div><p class="admin-dashboard__kicker">Errors</p><h2 id="system-health-list-title">{{ status === 'open' ? 'Needs attention' : status === 'resolved' ? 'Marked fixed' : 'All errors' }}</h2></div>
        <div class="system-health__filters">
          <label>Show
            <select v-model="status"><option value="open">Open</option><option value="resolved">Fixed</option><option value="all">All</option></select>
          </label>
          <label>App
            <select v-model="source"><option value="">All apps</option><option v-for="(label, key) in SOURCES" :key="key" :value="key">{{ label }}</option></select>
          </label>
        </div>
      </div>

      <CdmLoadingState v-if="loading && !data.items.length" label="Loading errors…" />
      <p v-else-if="!data.items.length" class="admin-empty">{{ status === 'open' ? 'No open errors. Everything recorded so far is marked fixed.' : 'Nothing to show.' }}</p>
      <ul v-else class="system-health__list">
        <li v-for="item in data.items" :key="item.id" :class="{ 'is-resolved': item.resolved_at }">
          <div class="system-health__main">
            <div class="system-health__title">
              <span class="admin-badge" :class="{ 'is-open': !item.resolved_at }">{{ SOURCES[item.source] || item.source }}</span>
              <strong>{{ item.kind }}</strong>
            </div>
            <p class="system-health__message">{{ item.message }}</p>
            <p class="system-health__meta">
              <span>{{ item.occurrences }} {{ item.occurrences === 1 ? 'time' : 'times' }}</span>
              <span v-if="item.affected_users">{{ item.affected_users }} {{ item.affected_users === 1 ? 'user' : 'users' }}</span>
              <span>Last {{ formatDateTime(item.last_seen_at) }}</span>
              <span>First {{ formatDateTime(item.first_seen_at) }}</span>
              <span v-if="item.path">{{ item.path }}</span>
              <span v-if="item.location">{{ item.location }}</span>
            </p>
            <button v-if="item.trace" type="button" class="system-health__trace-toggle" :aria-expanded="expanded === item.id" @click="expanded = expanded === item.id ? null : item.id">{{ expanded === item.id ? 'Hide details' : 'Show details' }}</button>
            <pre v-if="expanded === item.id" class="system-health__trace">{{ item.trace }}</pre>
          </div>
          <CdmButton :variant="item.resolved_at ? 'outline' : 'primary'" size="sm" :loading="busyId === item.id" @click="setResolved(item, !item.resolved_at)">{{ item.resolved_at ? 'Reopen' : 'Mark fixed' }}</CdmButton>
        </li>
      </ul>

      <div v-if="data.meta.last_page > 1" class="system-health__pages">
        <CdmButton variant="outline" size="sm" :disabled="page <= 1 || loading" @click="page--">Previous</CdmButton>
        <span>Page {{ data.meta.current_page }} of {{ data.meta.last_page }}</span>
        <CdmButton variant="outline" size="sm" :disabled="page >= data.meta.last_page || loading" @click="page++">Next</CdmButton>
      </div>
    </section>
  </section>
</template>

<style scoped>
.system-health { container: system-health / inline-size; }
.system-health .admin-summary__card strong.is-text { font-size: 1rem; line-height: 1.4; }
.system-health__filters { display: flex; flex-wrap: wrap; gap: .75rem; }
.system-health__filters label { display: grid; gap: .25rem; color: var(--text-secondary); font-size: .75rem; font-weight: 700; }
.system-health__filters select { min-height: 2.3rem; border: 1px solid var(--border-color); border-radius: .55rem; padding: 0 .6rem; background: var(--bg-surface); color: var(--text-primary); font: inherit; font-size: .85rem; }
.system-health__list { display: grid; margin: .75rem 0 0; padding: 0; list-style: none; }
.system-health__list > li { display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; padding: 1rem 0; border-bottom: 1px solid var(--border-color); }
.system-health__list > li:last-child { border-bottom: 0; }
.system-health__list > li.is-resolved { opacity: .75; }
.system-health__main { display: grid; gap: .4rem; min-width: 0; }
.system-health__title { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; }
.system-health__title strong { overflow-wrap: anywhere; color: var(--text-primary); }
.system-health__message { margin: 0; color: var(--text-primary); font-family: Consolas, 'Courier New', monospace; font-size: .82rem; overflow-wrap: anywhere; white-space: pre-wrap; }
.system-health__meta { display: flex; flex-wrap: wrap; gap: .35rem .9rem; margin: 0; color: var(--text-secondary); font-size: .78rem; }
.system-health__meta span { overflow-wrap: anywhere; }
.system-health__trace-toggle { justify-self: start; border: 0; padding: 0; background: none; color: var(--color-dartmouth-green); font: inherit; font-size: .8rem; font-weight: 700; cursor: pointer; }
.system-health__trace { max-height: 18rem; margin: 0; overflow: auto; border-radius: .55rem; padding: .75rem; background: var(--bg-surface-alt); color: var(--text-primary); font-size: .75rem; white-space: pre-wrap; overflow-wrap: anywhere; }
.system-health__pages { display: flex; align-items: center; justify-content: flex-end; gap: .75rem; margin-top: .75rem; color: var(--text-secondary); font-size: .85rem; }
@container system-health (max-width: 760px) {
  .system-health .admin-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .system-health__list > li { flex-direction: column; }
}
</style>
