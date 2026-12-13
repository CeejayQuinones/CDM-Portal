<script setup>
import { onMounted, ref } from 'vue'
import { getRegistrarActivityLogs } from './registrarActivityService'

const modules = ['Dashboard', 'Admission', 'Enrollment', 'Grading', 'Account Management', 'Campus Notices', 'Document Requests', 'Events', 'Student Records', 'Legacy Migration', 'Settings', 'Other']
const filters = ref({ module: '', method: '', from: '', to: '' })
const page = ref(1)
const result = ref({ data: [], current_page: 1, last_page: 1, total: 0 })
const loading = ref(false)
const error = ref('')

const dateTime = value => value ? new Date(value).toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'medium' }) : '—'
const titleCase = value => String(value || '').replace(/[._-]+/g, ' ').replace(/\b\w/g, letter => letter.toUpperCase())
const actionLabel = log => titleCase(log.audit_events?.[0]?.action || log.action)
const outcomeLabel = status => status < 400 ? 'Completed' : status < 500 ? 'Not completed' : 'Failed'
const detailPairs = (value, prefix = '') => Object.entries(value || {}).flatMap(([key, item]) => {
  const label = prefix ? `${prefix} · ${titleCase(key)}` : titleCase(key)
  return item && typeof item === 'object' && !Array.isArray(item)
    ? detailPairs(item, label)
    : [{ label, value: String(item ?? '—') }]
})

async function load(nextPage = 1) {
  loading.value = true
  error.value = ''
  try {
    result.value = await getRegistrarActivityLogs({
      ...Object.fromEntries(Object.entries(filters.value).filter(([, value]) => value)),
      page: nextPage,
      per_page: 25,
    })
    page.value = result.value.current_page
  } catch (exception) {
    error.value = exception.response?.data?.message || 'Registrar logs could not be loaded. Please try again.'
  } finally {
    loading.value = false
  }
}

onMounted(() => load())
</script>

<template>
  <section class="registrar-logs-page">
    <header class="registrar-logs-header">
      <div><p class="registrar-logs-eyebrow">Registrar workspace</p><h1>Registrar Logs</h1><p>Server-recorded activity across Registrar modules. Audit details appear when the module provides them.</p></div>
      <button type="button" :disabled="loading" @click="load(page)">{{ loading ? 'Refreshing…' : 'Refresh' }}</button>
    </header>

    <form class="registrar-logs-filters" @submit.prevent="load(1)">
      <label>Module<select v-model="filters.module"><option value="">All modules</option><option v-for="module in modules" :key="module" :value="module">{{ module }}</option></select></label>
      <label>Action type<select v-model="filters.method"><option value="">All actions</option><option value="GET">Viewed</option><option value="POST">Submitted</option><option value="PUT">Updated</option><option value="PATCH">Changed</option><option value="DELETE">Removed</option></select></label>
      <label>From<input v-model="filters.from" type="date"></label>
      <label>To<input v-model="filters.to" type="date" :min="filters.from || undefined"></label>
      <button type="submit" :disabled="loading">Apply filters</button>
    </form>

    <p v-if="error" class="registrar-logs-error" role="alert">{{ error }}</p>
    <div class="registrar-logs-list" :aria-busy="loading">
      <p v-if="loading && !result.data.length" class="registrar-logs-empty">Loading activity…</p>
      <p v-else-if="!result.data.length" class="registrar-logs-empty">No Registrar activity matches these filters. New actions appear here after the logging migration is applied.</p>
      <article v-for="log in result.data" :key="log.id" class="registrar-log-entry">
        <div class="registrar-log-main">
          <time :datetime="log.occurred_at">{{ dateTime(log.occurred_at) }}</time>
          <div class="registrar-log-summary"><strong>{{ actionLabel(log) }}</strong><span>{{ log.module }} · {{ log.actor?.name || 'Registrar' }}</span></div>
          <span class="registrar-log-outcome" :data-state="log.response_status < 400 ? 'success' : 'failed'">{{ outcomeLabel(log.response_status) }} · {{ log.response_status }}</span>
        </div>
        <details class="registrar-log-details">
          <summary>View action details</summary>
          <div class="registrar-log-detail-grid">
            <div><small>Request</small><span>{{ log.method }} {{ log.route_pattern }}</span></div>
            <div><small>Target</small><span>{{ Object.entries(log.target || {}).map(([key, value]) => `${titleCase(key)} #${value}`).join(' · ') || '—' }}</span></div>
            <div><small>Submitted fields</small><span>{{ (log.changed_fields || []).map(titleCase).join(' · ') || '—' }}</span></div>
            <div><small>IP address</small><span>{{ log.ip_address || '—' }}</span></div>
          </div>
          <div v-if="log.audit_events?.length" class="registrar-log-audits">
            <h3>Recorded changes</h3>
            <div v-for="event in log.audit_events" :key="event.id" class="registrar-log-audit">
              <strong>{{ titleCase(event.action) }}</strong>
              <dl v-if="detailPairs(event.changes).length"><div v-for="pair in detailPairs(event.changes)" :key="pair.label"><dt>{{ pair.label }}</dt><dd>{{ pair.value }}</dd></div></dl>
              <p v-else>No additional safe field values were recorded by this module.</p>
            </div>
          </div>
          <p v-else class="registrar-log-note">This action has no linked before/after audit detail. Submitted field names are shown without their sensitive values.</p>
        </details>
      </article>
    </div>
    <footer v-if="result.total" class="registrar-logs-pagination">
      <span>{{ Number(result.total).toLocaleString('en-PH') }} recorded actions · Page {{ page }} of {{ result.last_page }}</span>
      <div><button type="button" :disabled="loading || page <= 1" @click="load(page - 1)">Previous</button><button type="button" :disabled="loading || page >= result.last_page" @click="load(page + 1)">Next</button></div>
    </footer>
  </section>
</template>

<style scoped>
.registrar-logs-page{display:grid;gap:1rem;max-width:1440px;margin:0 auto;padding:clamp(1rem,2vw,2rem);color:var(--text-primary)}
.registrar-logs-header,.registrar-logs-filters,.registrar-logs-list,.registrar-logs-pagination{background:var(--bg-surface);border:1px solid var(--border-color);border-radius:12px}
.registrar-logs-header{display:flex;justify-content:space-between;align-items:center;gap:1rem;padding:1.25rem 1.5rem}
.registrar-logs-header h1{margin:.2rem 0;font-size:clamp(1.35rem,2vw,1.8rem)}
.registrar-logs-header p:last-child{margin:.35rem 0 0;color:var(--text-secondary);font-size:.85rem}
.registrar-logs-eyebrow{margin:0;color:var(--accent);font-size:.7rem;font-weight:800;letter-spacing:.12em;text-transform:uppercase}
.registrar-logs-page button{background:var(--bg-surface-alt);border:1px solid var(--border-strong);border-radius:8px;color:var(--text-primary);cursor:pointer;font-weight:700;min-height:38px;padding:.5rem .85rem}
.registrar-logs-page button:hover:not(:disabled){border-color:var(--accent);color:var(--accent)}
.registrar-logs-page button:disabled{cursor:not-allowed;opacity:.5}
.registrar-logs-filters{display:grid;grid-template-columns:repeat(4,minmax(130px,1fr)) auto;align-items:end;gap:.75rem;padding:1rem}
.registrar-logs-filters label{display:grid;gap:.35rem;font-size:.72rem;font-weight:800}
.registrar-logs-filters input,.registrar-logs-filters select{background:var(--bg-input);border:1px solid var(--border-color);border-radius:8px;color:var(--text-primary);min-height:38px;padding:.5rem .6rem;width:100%}
.registrar-logs-filters button{background:var(--accent);border-color:var(--accent);color:var(--text-on-accent)}
.registrar-logs-filters button:hover:not(:disabled){color:var(--text-on-accent);filter:brightness(1.08)}
.registrar-logs-error{background:var(--danger-bg);border:1px solid var(--danger);border-radius:8px;color:var(--danger);margin:0;padding:.75rem}
.registrar-logs-list{overflow:hidden}.registrar-logs-empty{color:var(--text-secondary);margin:0;padding:2rem;text-align:center}
.registrar-log-entry+.registrar-log-entry{border-top:1px solid var(--border-color)}
.registrar-log-main{align-items:center;display:grid;grid-template-columns:minmax(150px,.75fr) minmax(220px,2fr) auto;gap:1rem;padding:.85rem 1rem}
.registrar-log-main time{color:var(--text-secondary);font-size:.78rem;font-variant-numeric:tabular-nums}
.registrar-log-summary{display:grid;gap:.15rem;min-width:0}.registrar-log-summary strong{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.registrar-log-summary span{color:var(--text-secondary);font-size:.78rem}
.registrar-log-outcome{border-radius:999px;background:var(--success-bg);color:var(--success);font-size:.72rem;font-weight:800;padding:.35rem .6rem;white-space:nowrap}.registrar-log-outcome[data-state=failed]{background:var(--danger-bg);color:var(--danger)}
.registrar-log-details{border-top:1px solid var(--border-color);padding:.55rem 1rem .8rem}.registrar-log-details summary{color:var(--accent);cursor:pointer;font-size:.78rem;font-weight:800}
.registrar-log-detail-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.75rem 1rem;margin-top:.85rem}.registrar-log-detail-grid>div{display:grid;gap:.18rem;min-width:0;overflow-wrap:anywhere}.registrar-log-detail-grid small{color:var(--text-secondary);font-size:.68rem;font-weight:800;text-transform:uppercase}.registrar-log-detail-grid span{font-size:.8rem}
.registrar-log-audits{border-top:1px solid var(--border-color);margin-top:1rem;padding-top:.8rem}.registrar-log-audits h3{font-size:.84rem;margin:0 0 .65rem}.registrar-log-audit{background:var(--bg-surface-alt);border:1px solid var(--border-color);border-radius:8px;margin-top:.5rem;padding:.7rem}.registrar-log-audit strong{font-size:.78rem}.registrar-log-audit dl{display:flex;flex-wrap:wrap;gap:.5rem 1rem;margin:.5rem 0 0}.registrar-log-audit dl div{display:flex;gap:.35rem;font-size:.75rem}.registrar-log-audit dt{color:var(--text-secondary)}.registrar-log-audit dd{font-weight:700;margin:0}.registrar-log-audit p,.registrar-log-note{color:var(--text-secondary);font-size:.75rem;margin:.6rem 0 0}
.registrar-logs-pagination{align-items:center;display:flex;justify-content:space-between;gap:1rem;padding:.8rem 1rem;font-size:.8rem}.registrar-logs-pagination>div{display:flex;gap:.5rem}
@media(max-width:850px){.registrar-logs-filters{grid-template-columns:repeat(2,minmax(0,1fr))}.registrar-log-main{grid-template-columns:1fr auto}.registrar-log-main time{grid-column:1/-1}}
@media(max-width:500px){.registrar-logs-header,.registrar-logs-pagination{align-items:stretch;flex-direction:column}.registrar-logs-filters,.registrar-log-detail-grid{grid-template-columns:1fr}.registrar-log-main{grid-template-columns:1fr}.registrar-log-main time{grid-column:auto}}
</style>
