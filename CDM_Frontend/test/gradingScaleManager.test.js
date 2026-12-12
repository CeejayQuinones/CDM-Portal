import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const manager = read('../src/modules/grading/GradingScaleManager.vue')
const view = read('../src/modules/grading/GradingView.vue')
const service = read('../src/modules/grading/gradingService.js')
const student = read('../src/modules/grading/StudentGradesView.vue')

test('grading scale manager compiles and is mounted on the Grading Scale tab', () => {
  const { descriptor, errors } = parse(manager, { filename: 'GradingScaleManager.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'scale-manager' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'GradingScaleManager.vue', id: 'scale-manager' }).errors, [])
  assert.match(view, /<template v-else-if="staffTab==='scales'"><section v-if="finalWeightConfiguration"[^\n]*<GradingScaleManager ref="scaleManager" @saved="reloadScales" \/>/)
  assert.match(view, /@submit\.prevent="saveRegistrarFinalWeights"/)
  assert.match(service, /finalWeightConfiguration: \(\) => apiClient\.get/)
})

test('the whole scale is previewed and checked for gaps and overlaps before it replaces the active scale', () => {
  assert.match(service, /replaceScale: \(rows\) => apiClient\.put\('\/grading\/scales', \{ rows \}\)/)
  assert.match(manager, /Not covered by any row: \{\{ draftCheck\.gaps\.join\(', '\) \}\}/)
  assert.match(manager, /Covered by more than one row: \{\{ draftCheck\.overlaps\.join\(', '\) \}\}/)
  assert.match(manager, /:disabled="busy \|\| !draftReady" @click="save"/)
  assert.match(manager, /Use standard scale/)
})

test('the scale is set from the standard or edited by hand; uploads are gone, and edits can be reset', () => {
  assert.doesNotMatch(manager, /Upload|type="file"|readScaleImage|photo/i)
  assert.doesNotMatch(service, /previewScale/)
  assert.match(manager, /@click="resetToStandard">Reset to standard</)
  assert.match(manager, /:disabled="busy \|\| !draftChanged" @click="undoChanges">Undo my changes</)
  assert.match(manager, /@click="removeAllRows">Remove all rows</)
  assert.match(manager, /Edited, not saved/)
})

test('students see this term and cumulative GWA', () => {
  assert.match(student, /GWA this term/)
  assert.match(student, /Cumulative GWA/)
})

test('students see unpublished subjects with their scheduled release date; professors see a class summary', () => {
  assert.match(student, /v-if="data\.pending_subjects\?\.length"/)
  assert.match(student, /Scheduled for release on/)
  assert.match(view, /<section class="grade-class-summary" aria-label="Class summary">/)
  const { descriptor, errors } = parse(student, { filename: 'StudentGradesView.vue' })
  assert.deepEqual(errors, [])
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'StudentGradesView.vue', id: 'student-grades' }).errors, [])
  const gradingView = parse(view, { filename: 'GradingView.vue' })
  assert.deepEqual(gradingView.errors, [])
  assert.deepEqual(compileTemplate({ source: gradingView.descriptor.template.content, filename: 'GradingView.vue', id: 'grading-view' }).errors, [])
})
