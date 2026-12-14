<script setup>
import { computed, onMounted, ref } from 'vue'
import { apiClient } from '../../services/apiClient'
import StudentDocumentRequirementsMatrix from '../student-management/StudentDocumentRequirementsMatrix.vue'

const attention = ref({ total: 0, students: [], items: [], document_types: [], matrix_students: [], categories: [] })
const loading = ref(true)
const loaded = ref(false)
const error = ref('')
const unresolved = computed(() => Number(attention.value.requirements_total || 0).toLocaleString())

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await apiClient.get('/student-records/productivity')
    attention.value = data.data.attention
    loaded.value = true
  } catch (requestError) {
    error.value = requestError.response?.data?.message || 'Unable to load document requirements.'
  } finally {
    loading.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="registrar-operations-page">
    <header class="operations-heading">
      <div><p>Registrar Operations</p><h1>Requirements Tracking</h1><span>Review each student's digital documents and physical-copy requirements.</span></div>
      <strong v-if="loaded">{{ unresolved }} unresolved</strong>
    </header>
    <p v-if="error" class="operations-error" role="alert">{{ error }} <button type="button" @click="load">Retry</button></p>
    <p v-if="!loaded && loading" class="operations-state" role="status">Loading document requirements...</p>
    <StudentDocumentRequirementsMatrix v-if="loaded" :attention="attention" @refresh="load" />
  </div>
</template>

<style scoped>
.registrar-operations-page{display:grid;gap:14px;min-width:0}
.operations-heading{align-items:center;display:flex;flex-wrap:wrap;gap:12px;justify-content:space-between}
.operations-heading p{color:var(--color-dartmouth-green);font-size:.72rem;font-weight:800;letter-spacing:.08em;margin:0;text-transform:uppercase}
.operations-heading h1{color:var(--color-eerie-black);font-size:1.55rem;margin:3px 0}
.operations-heading span{color:var(--color-muted);font-size:.86rem}
.operations-heading strong{background:var(--color-surface);border:1px solid var(--color-border);border-radius:8px;color:var(--color-dartmouth-green);font-size:.8rem;padding:8px 12px}
.operations-error,.operations-state{background:var(--color-surface);border:1px solid var(--color-border);border-radius:9px;color:var(--color-eerie-black);margin:0;padding:14px}
.operations-error button{background:none;border:0;color:var(--color-dartmouth-green);cursor:pointer;font-weight:700}
</style>
