<script setup>
import { nextTick, onMounted, ref } from 'vue'
import { documentRequestService as api } from './documentRequestService'

/** Registrar editor for the purposes students pick when requesting documents. */
const emit = defineEmits(['message', 'error'])
const purposes = ref([])
const loading = ref(false)
const busyId = ref(null)
const newName = ref('')
const adding = ref(false)
const editingId = ref(null)
const editName = ref('')
let editInput = null

const errorMessage = (err) => err.response?.data?.errors?.name?.[0] || err.response?.data?.message || 'The purpose could not be saved.'

async function load() {
  loading.value = true
  try { purposes.value = await api.registrarPurposes() } catch (err) { emit('error', errorMessage(err)) } finally { loading.value = false }
}

async function add() {
  const name = newName.value.trim()
  if (!name || adding.value) return
  adding.value = true
  try {
    await api.createPurpose({ name })
    newName.value = ''
    await load()
    emit('message', `Purpose "${name}" added. Students can pick it now.`)
  } catch (err) { emit('error', errorMessage(err)) } finally { adding.value = false }
}

function startEdit(purpose) {
  editingId.value = purpose.id
  editName.value = purpose.name
  nextTick(() => editInput?.focus())
}
function cancelEdit() { editingId.value = null; editName.value = '' }

async function saveEdit(purpose) {
  const name = editName.value.trim()
  if (!name || busyId.value) return
  if (name === purpose.name) { cancelEdit(); return }
  busyId.value = purpose.id
  try {
    await api.updatePurpose(purpose.id, { name })
    cancelEdit()
    await load()
    emit('message', 'Purpose renamed. Requests already made keep their original purpose.')
  } catch (err) { emit('error', errorMessage(err)) } finally { busyId.value = null }
}

async function remove(purpose) {
  if (busyId.value || !window.confirm(`Delete the purpose "${purpose.name}"? Students will no longer see it. Requests already made keep their purpose.`)) return
  busyId.value = purpose.id
  try {
    purposes.value = await api.deletePurpose(purpose.id)
    emit('message', `Purpose "${purpose.name}" deleted.`)
  } catch (err) { emit('error', errorMessage(err)) } finally { busyId.value = null }
}

onMounted(load)
</script>

<template>
  <section class="dr-table-panel document-purposes-panel" aria-labelledby="document-purposes-title">
    <header class="dr-records-heading">
      <div><h2 id="document-purposes-title">Request purposes</h2><p>{{ purposes.length + 1 }} purposes · students pick one when they request documents; "Others" is always offered so they can type their own.</p></div>
    </header>
    <form class="document-purpose-add" @submit.prevent="add">
      <label>New purpose<input v-model="newName" type="text" maxlength="120" placeholder="e.g. Employment, Transfer, Board exam" :disabled="adding" /></label>
      <button type="submit" class="dr-button dr-button--primary" :disabled="adding || !newName.trim()">{{ adding ? 'Adding…' : 'Add purpose' }}</button>
    </form>
    <p v-if="loading && !purposes.length" class="document-purpose-note">Loading purposes…</p>
    <ul v-else class="document-purpose-list">
      <li v-for="purpose in purposes" :key="purpose.id">
        <template v-if="editingId === purpose.id">
          <label class="document-purpose-edit"><span class="visually-hidden">Purpose name</span><input :ref="el => { editInput = el }" v-model="editName" type="text" maxlength="120" :disabled="busyId === purpose.id" @keydown.enter.prevent="saveEdit(purpose)" @keydown.esc.prevent="cancelEdit" /></label>
          <div class="document-purpose-actions">
            <button type="button" class="dr-button dr-button--primary" :disabled="busyId === purpose.id || !editName.trim()" @click="saveEdit(purpose)">{{ busyId === purpose.id ? 'Saving…' : 'Save' }}</button>
            <button type="button" class="dr-button dr-button--secondary" :disabled="busyId === purpose.id" @click="cancelEdit">Cancel</button>
          </div>
        </template>
        <template v-else>
          <strong>{{ purpose.name }}</strong>
          <div class="document-purpose-actions">
            <button type="button" class="dr-button dr-button--secondary" :disabled="Boolean(busyId)" :aria-label="`Edit ${purpose.name}`" @click="startEdit(purpose)">Edit</button>
            <button type="button" class="dr-button dr-button--secondary document-purpose-delete" :disabled="Boolean(busyId)" :aria-label="`Delete ${purpose.name}`" @click="remove(purpose)">{{ busyId === purpose.id ? 'Deleting…' : 'Delete' }}</button>
          </div>
        </template>
      </li>
      <li class="document-purpose-builtin"><strong>Others</strong><small>Built in · the student types the reason</small></li>
    </ul>
  </section>
</template>

<style scoped src="./documentRequest.css"></style>
<style scoped>
.document-purposes-panel { margin-top: 1.25rem; }
.document-purpose-add { align-items: end; display: flex; flex-wrap: wrap; gap: .75rem; padding: 1rem 1.1rem; }
.document-purpose-add label { display: grid; flex: 1 1 260px; gap: .3rem; font-size: .8rem; font-weight: 700; }
.document-purpose-add input,
.document-purpose-edit input { border: 1px solid var(--border-strong); border-radius: 8px; font: inherit; padding: .5rem .65rem; width: 100%; }
.document-purpose-list { display: grid; list-style: none; margin: 0; padding: 0 1.1rem 1.1rem; }
.document-purpose-list li { align-items: center; border-top: 1px solid var(--border-color); display: flex; gap: .75rem; justify-content: space-between; min-height: 52px; padding: .45rem 0; }
.document-purpose-edit { flex: 1; }
.document-purpose-actions { display: flex; flex: none; gap: .5rem; }
.document-purpose-delete { color: var(--danger) !important; }
.document-purpose-builtin small,
.document-purpose-note { color: var(--text-muted); font-size: .78rem; }
.document-purpose-note { padding: 0 1.1rem 1rem; }
.visually-hidden { clip: rect(0 0 0 0); height: 1px; overflow: hidden; position: absolute; width: 1px; }
</style>
