import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const page = read('../src/modules/student-management/StudentRosterImportView.vue')
const migrationReview = read('../src/modules/student-management/LegacyMigrationReviewPanel.vue')
const records = read('../src/modules/student-management/StudentRecordsView.vue')
const routes = read('../src/router/index.js')

test('Registrar roster import page compiles and is reachable from Student Records', () => {
  const { descriptor, errors } = parse(page, { filename: 'StudentRosterImportView.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'roster-import-test' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'StudentRosterImportView.vue', id: 'roster-import-test' }).errors, [])
  // Reachable from the sidebar and from the Overview's common tasks; it has no Student Records tab.
  assert.match(records, /label: 'Import a roster'[^\n]*to: \{ name: 'student-roster-import' \}/)
  assert.match(page, /<router-link to="\/student-management">Back to records<\/router-link>/)
  assert.doesNotMatch(page, /StudentRecordsTabs/)
  assert.match(routes, /name: 'student-roster-import'/)
})

test('Access migration compiles, and approval and import both require step-up and the checked file', () => {
  const { descriptor, errors } = parse(migrationReview, { filename: 'LegacyMigrationReviewPanel.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'legacy-review-test' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'LegacyMigrationReviewPanel.vue', id: 'legacy-review-test' }).errors, [])
  assert.match(page, /<LegacyMigrationReviewPanel\s*\/>/)
  assert.match(migrationReview, /apiClient\.get\('\/registrar\/legacy-migration\/batches'\)/)
  assert.match(migrationReview, /runWithStepUp\(\(\) => apiClient\.post\(`\/registrar\/legacy-migration\/batches\/\$\{current\.batch_id\}\/approve`/)
  assert.match(migrationReview, /runWithStepUp\(\(\) => apiClient\.post\(`\/registrar\/legacy-migration\/batches\/\$\{target\.batch_id\}\/commit`, \{ source_sha256: target\.source_sha256 \}\)\)/)
  assert.match(migrationReview, /source_sha256: current\.source_sha256/)
  // Import is offered only after approval, and only once the backup is confirmed.
  assert.match(migrationReview, /canImport = computed\(\(\) => \['approved', 'importing'\]\.includes\(batch\.value\?\.status\)/)
  assert.match(migrationReview, /if \(!target \|\| !approval\.backupConfirmed\) return/)
  assert.match(migrationReview, /accept="\.xlsx,\.csv"/)
})

test('roster import accepts the template filled in Excel', () => {
  assert.match(page, /accept="\.csv,\.xlsx,text\/csv"/)
})

test('roster preview uploads the actual file and confirm requires explicit review', () => {
  assert.match(page, /body\.append\('file', file\.value, file\.value\.name\)/)
  assert.match(page, /apiClient\.post\('\/students\/roster-import\/preview', body\)/)
  assert.match(page, /preview\.value\?\.preview_token && reviewed\.value && !busy\.value/)
  assert.match(page, /runWithStepUp\(\(\) => apiClient\.post\('\/students\/roster-import\/confirm'/)
  assert.match(page, /function clear\(\)/)
})

test('reopened Access mappings never reuse an array for named translations', () => {
  assert.match(migrationReview, /const asObject = \(value\) => \(value && typeof value === 'object' && !Array\.isArray\(value\) \? value : \{\}\)/)
  assert.match(migrationReview, /form\.values = Object\.fromEntries\(Object\.entries\(asObject\(saved\?\.values\)\)/)
  assert.match(migrationReview, /\.\.\.asObject\(saved\?\.defaults\)/)
})

test('approval notes are pre-filled with editable suggestions', () => {
  assert.match(migrationReview, /function suggestApprovalNotes\(\)/)
  assert.match(migrationReview, /approval\.approval_reference = suggestions\.reconciliation/)
  assert.match(migrationReview, /v-model="approval\.approval_reference"/)
  assert.match(migrationReview, /@click="approval\.backup_reference = suggestions\.backup">Use suggestion<\/button>/)
})

test('a file that failed while being read can still be discarded', () => {
  assert.match(migrationReview, /v-if="selected\.state === 'failed' && !selected\.batch && !selected\.scan" class="migration-actions"><button type="button" class="migration-quiet" :disabled="busy" @click="discard">Discard file<\/button>/)
})

test('an approval with nothing imported can be withdrawn behind step-up', () => {
  assert.match(migrationReview, /runWithStepUp\(\(\) => apiClient\.post\(`\/registrar\/legacy-migration\/batches\/\$\{target\.batch_id\}\/withdraw`\)\)/)
  assert.match(migrationReview, /v-if="batch\.status === 'approved' && !importedCount"/)
})
