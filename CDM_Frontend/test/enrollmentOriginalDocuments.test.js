import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const read = path => readFileSync(new URL(path, import.meta.url), 'utf8')
const compile = (source, filename) => {
  const { descriptor, errors } = parse(source, { filename })
  assert.deepEqual(errors, [])
  const script = compileScript(descriptor, { id: filename })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename, compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  return script.bindings
}

test('the Registrar schedules hand-ins, ticks off originals and files them before finalization', () => {
  const page = read('../src/modules/enrollment/EnrollmentOriginalDocuments.vue')
  const bindings = compile(page, 'EnrollmentOriginalDocuments.vue')
  for (const name of ['saveSession', 'cancelSession', 'assign', 'openRoster', 'saveCheckin', 'removeFromSession']) assert.ok(bindings[name], name)
  assert.match(page, /const BASE = '\/enrollment\/physical-documents'/)
  // Completing needs every original on the schedule and a cabinet slot.
  assert.match(page, /:disabled="busy \|\| missing\(item\)\.length > 0 \|\| !drafts\[item\.application_id\]\.slot" @click="saveCheckin\(item, true\)"/)

  const access = read('../src/config/accessControl.js')
  assert.match(access, /'enrollment-originals': \[ROLES\.REGISTRAR_STAFF, ROLES\.ADMIN\]/)
  assert.match(read('../src/router/index.js'), /path: 'enrollment\/original-documents', name: 'enrollment-originals'/)

  // The finalize screen explains why a first-time applicant cannot be finalized yet.
  const load = read('../src/modules/enrollment/EnrollmentLoad.vue')
  assert.match(load, /const originals = data\.value\?\.physical_documents\s*\n\s*if \(originals && originals\.status !== 'completed'\) blockers\.push/)
})

test('applicants see when and where to bring their originals, never where they are filed', () => {
  const student = read('../src/modules/enrollment/EnrollmentStudent.vue')
  compile(student, 'EnrollmentStudent.vue')
  assert.match(student, /originals\.value=r\.data\.data\.physical_documents\|\|null/)
  const card = student.match(/<section v-if="originals[\s\S]*?<\/section>/)?.[0]
  assert.ok(card, 'original documents card')
  assert.match(card, /originals\.session\.venue/)
  assert.match(card, /v-for="d in originals\.documents"/)
  assert.doesNotMatch(card, /cabinet|slot/i)
})
