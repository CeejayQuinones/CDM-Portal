import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const read = (path) => readFile(new URL(path, import.meta.url), 'utf8')

test('Student Settings exposes the complete Record Requirements workflow', async () => {
  const settings = await read('../src/views/SettingsView.vue')

  assert.match(settings, /Record Requirements/)
  for (const state of ['Missing', 'Submitted', 'Under Review', 'Verified', 'Needs Resubmission']) assert.match(settings, new RegExp(state))
  assert.match(settings, /Physical Copy Required/)
  assert.match(settings, /Upload Document/)
  assert.match(settings, /Upload Replacement/)
  assert.match(settings, /record_requirements\.unresolved_count/)
  assert.match(settings, /Your Student Record requirements are complete/)
  assert.match(settings, /@media \(max-width: 720px\)/)
  assert.match(settings, /var\(--settings-surface/)
})

test('Registrar Document Requirements uses one student matrix with integrated authorized review', async () => {
  const [records, operations, matrix, documents] = await Promise.all([
    read('../src/modules/student-management/StudentRecordsView.vue'),
    read('../src/modules/registrar-operations/RegistrarRequirementsView.vue'),
    read('../src/modules/student-management/StudentDocumentRequirementsMatrix.vue'),
    read('../src/modules/student-management/StudentDocumentsView.vue'),
  ])

  // The document checklist has its own Registrar Operations page, not a Student Records tab.
  assert.doesNotMatch(records, /activeTab === 'requirements'/)
  assert.doesNotMatch(records, /documentRequirementsOpen|trapDocumentRequirementsFocus|id="document-requirements-dialog"/)
  assert.doesNotMatch(records, /const requirementsTab|label: 'Pending requirements'|label: 'Check requirements'|label: 'Account visits'/)
  assert.match(operations, /StudentDocumentRequirementsMatrix/)
  assert.match(operations, /:attention="attention"/)
  assert.match(operations, /@refresh="load"/)
  assert.doesNotMatch(records, /class="attention-table"/)
  assert.doesNotMatch(records, /query: \{ document: item\.document_type_id \}/)
  assert.match(records, /nonDocumentAttentionStudents/)
  assert.match(records, /filter\(issue => issue\.area !== 'documents'\)/)
  // Records missing profile details or a file location are listed on the Overview tab.
  assert.match(records, /class="productivity-card attention-card overview-attention"/)
  assert.doesNotMatch(records, /No other Student Records currently need attention\./)
  assert.match(records, /recordsMissingInformation = computed\(\(\) => Math\.max\(0, \(productivity\.attention\.total \|\| 0\) - documentRequirementCount\.value\)\)/)
  assert.match(records, /\.overview-grid \{[^}]*grid-template-columns: minmax\(0, 1\.5fr\) minmax\(280px, 1fr\)/)
  assert.match(records, /grid-template-areas: 'attention tasks' 'recent activity'/)
  assert.match(records, /\.overview-side \{ display: contents; \}/)
  assert.match(records, /grid-template-areas: 'attention' 'tasks' 'recent' 'activity'/)
  assert.match(records, /prefers-reduced-motion: reduce/)
  assert.match(records, /var\(--color-surface\)/)

  for (const label of ['Students needing attention', 'Missing documents', 'Awaiting review', 'Other unresolved']) assert.match(matrix, new RegExp(label))
  for (const status of ['missing', 'awaiting_review', 'needs_resubmission', 'hard_copy_required', 'accepted', 'not_required']) assert.match(matrix, new RegExp(status))
  assert.match(matrix, /class="requirements-matrix"/)
  assert.match(matrix, /class="student-column"/)
  assert.match(matrix, /class="requirement-review-panel"/)
  assert.match(matrix, /apiClient\.get\(`\/students\/\$\{student\.student_id\}\/documents`\)/)
  assert.match(matrix, /registrar\/student-documents\/\$\{document\.id\}\/view/)
  assert.match(matrix, /version: document\.version/)
  assert.match(matrix, /record-requirements\/\$\{document\.document_type_id\}\/\$\{action\}/)
  assert.match(matrix, /@media\(max-width:820px\)/)
  assert.match(matrix, /overflow:auto/)
  assert.match(matrix, /position:sticky;left:0/)
  for (const action of ['Verify', 'Needs Resubmission', 'Require Hard Copy', 'Mark Hard Copy Received', 'Require Again']) assert.match(documents, new RegExp(action))
  assert.match(documents, /role="dialog"/)
  assert.match(documents, /aria-modal="true"/)
  assert.match(documents, /version: document\.version/)
})

test('Registrar requirement actions stay enabled while no action is running', async () => {
  const matrix = await read('../src/modules/student-management/StudentDocumentRequirementsMatrix.vue')

  assert.doesNotMatch(matrix, /:disabled="activeAction"/)
  assert.match(matrix, /:disabled="Boolean\(activeAction\)" @click="beginAction\('require'\)"/)
})

test('Student Records keeps listing search primary and advanced controls collapsed', async () => {
  const records = await read('../src/modules/student-management/StudentRecordsView.vue')

  assert.match(records, /filtersOpen = ref\(false\)/)
  assert.match(records, /class="listing-search"/)
  assert.match(records, /aria-controls="advanced-student-filters"/)
  assert.match(records, /:aria-expanded="filtersOpen"/)
  assert.match(records, /v-if="filtersOpen" id="advanced-student-filters"/)
  assert.match(records, /activeAdvancedFilterCount/)
  assert.match(records, /filters\.sort !== 'student_number'/)
  assert.match(records, /filters\.direction !== 'asc'/)
  assert.match(records, /function clearAdvancedFilters\(\)/)
  assert.match(records, /Object\.assign\(filters, \{ course: ''/)
  assert.doesNotMatch(records, /function resetFilters\(\)/)
  assert.match(records, /Saved filter/)
  assert.match(records, /Visible Columns/)
  assert.match(records, /advanced-filters-enter-active.*200ms/)
})
