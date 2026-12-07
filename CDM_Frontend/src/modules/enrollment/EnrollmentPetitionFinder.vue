<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { apiClient } from '../../services/apiClient'
import { safeError } from './enrollment'
import { PETITIONS_API, PETITION_STATUSES, PETITION_TYPES, studentName } from './petitions'

// Compact Scheduling shortcut into the Registrar petition queue; loads only when expanded.
const opened = ref(false)
const loading = ref(false)
const error = ref('')
const data = ref(null)
const filters = ref({ search: '', status: 'pending', petition_type: '' })
let searchTimer
let requestSequence = 0

async function load() {
  const sequence = ++requestSequence
  loading.value = true
  error.value = ''
  try {
    const response = await apiClient.get(PETITIONS_API, {
      params: { ...filters.value, search: filters.value.search.trim(), per_page: 5, page: 1 },
    })
    if (sequence === requestSequence) data.value = response.data.data
  } catch (cause) {
    if (sequence === requestSequence) error.value = safeError(cause)
  } finally {
    if (sequence === requestSequence) loading.value = false
  }
}
function toggle(event) {
  opened.value = event.target.open
  if (opened.value) load()
}
function searchLater() {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(load, 300)
}
function searchNow() { clearTimeout(searchTimer); load() }
const destination = petition => ({
  name: 'enrollment-petitions',
  query: {
    search: `${petition.subject?.subject_code || ''} ${petition.student?.student_number || ''}`.trim(),
    status: petition.status,
  },
})
onBeforeUnmount(() => { clearTimeout(searchTimer); requestSequence++ })
</script>

<template>
  <details class="en-petition-finder en-no-print" @toggle="toggle">
    <summary><strong>Petitions</strong><span>Find a request from Scheduling</span><span class="en-petition-finder-mark" aria-hidden="true">{{ opened ? '−' : '+' }}</span></summary>
    <div v-if="opened" class="en-petition-finder-body">
      <div class="en-petition-finder-controls">
        <label>Search
          <input v-model="filters.search" type="search" maxlength="100" placeholder="Student or subject" autocomplete="off" @input="searchLater" @keyup.enter="searchNow">
        </label>
        <label>Status
          <select v-model="filters.status" @change="searchNow">
            <option v-for="item in PETITION_STATUSES" :key="item.value" :value="item.value">{{ item.label }}</option>
            <option value="">All</option>
          </select>
        </label>
        <label>Type
          <select v-model="filters.petition_type" @change="searchNow">
            <option value="">All types</option>
            <option v-for="item in PETITION_TYPES" :key="item.value" :value="item.value">{{ item.label }}</option>
          </select>
        </label>
      </div>
      <p v-if="error" role="alert">{{ error }}</p>
      <p v-else-if="loading && !data" role="status">Finding petitions…</p>
      <template v-if="data">
        <p class="en-petition-finder-count">{{ data.total }} {{ data.total === 1 ? 'match' : 'matches' }}</p>
        <p v-if="!data.data.length" class="en-petition-finder-empty">No matching requests.</p>
        <RouterLink v-for="petition in data.data" :key="petition.id" class="en-petition-finder-result" :to="destination(petition)">
          <span>
            <strong>{{ petition.subject?.subject_code }}</strong> · {{ petition.subject?.subject_name }}
            <small>{{ studentName(petition.student) }} · {{ petition.student?.student_number }}</small>
          </span>
          <span aria-hidden="true">→</span>
        </RouterLink>
        <RouterLink class="en-petition-finder-all" :to="{ name: 'enrollment-petitions', query: { search: filters.search.trim(), status: filters.status, petition_type: filters.petition_type } }">Open full petition list</RouterLink>
      </template>
    </div>
  </details>
</template>

<style scoped>
.en-petition-finder { margin:12px 0 18px; padding:0 14px; border:1px solid var(--color-border,#d9e2dc); border-radius:10px; background:var(--surface-1,#fff); }
.en-petition-finder summary { display:flex; align-items:center; gap:10px; min-height:42px; cursor:pointer; list-style:none; }
.en-petition-finder summary::-webkit-details-marker { display:none; }
.en-petition-finder summary strong { font-size:.88rem; }
.en-petition-finder summary span:not(.en-petition-finder-mark) { color:var(--text-secondary,#66766c); font-size:.8rem; }
.en-petition-finder-mark { margin-left:auto; font-size:1.25rem; }
.en-petition-finder-body { border-top:1px solid var(--color-border,#d9e2dc); padding:12px 0 14px; }
.en-petition-finder-controls { display:grid; grid-template-columns:minmax(0,2fr) repeat(2,minmax(135px,1fr)); gap:10px; }
.en-petition-finder-controls label { min-width:0; margin:0; font-size:.78rem; font-weight:700; }
.en-petition-finder-controls input,.en-petition-finder-controls select { min-height:38px; padding:7px 9px; }
.en-petition-finder-count,.en-petition-finder-empty { margin:12px 0 4px; color:var(--text-secondary,#66766c); font-size:.8rem; }
.en-petition-finder-result { display:flex; justify-content:space-between; gap:12px; padding:9px 2px; border-bottom:1px solid var(--color-border,#d9e2dc); color:inherit; text-decoration:none; font-size:.85rem; }
.en-petition-finder-result:hover,.en-petition-finder-all:hover { color:var(--accent,#087452); }
.en-petition-finder-result small { display:block; color:var(--text-secondary,#66766c); font-size:.76rem; margin-top:2px; }
.en-petition-finder-all { display:inline-flex; margin-top:12px; color:var(--accent,#087452); font-size:.82rem; font-weight:700; text-decoration:none; }
@media(max-width:640px) { .en-petition-finder-controls { grid-template-columns:minmax(0,1fr); } .en-petition-finder summary span:not(.en-petition-finder-mark) { display:none; } }
</style>
