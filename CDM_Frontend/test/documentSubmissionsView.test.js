import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('Registrar staff and Admins get a Document Submissions page under Student Management', async () => {
  const [access, router] = await Promise.all([read('src/config/accessControl.js'), read('src/router/index.js')])
  assert.match(access, /'document-submissions': \[ROLES\.REGISTRAR_STAFF, ROLES\.ADMIN\]/)
  assert.match(access, /name: 'document-submissions',\s+label: 'Document Submissions',\s+path: '\/student-management\/submissions'/)
  assert.match(router, /path: 'student-management\/submissions',\s+name: 'document-submissions'/)
})

test('the log reads the registrar endpoint with every filter and never shows file locations', async () => {
  const view = await read('src/modules/student-management/DocumentSubmissionsView.vue')
  assert.match(view, /apiClient\.get\('\/registrar\/document-submissions', \{ params: params\(\) \}\)/)
  assert.match(view, /EMPTY_FILTERS = \{ state: '', source: '', document_type_id: '', from: '', to: '', search: '', sort: 'newest' \}/)
  assert.doesNotMatch(view, /file_path|storage|cabinet/i)
  // A slow answer for older filters cannot replace a newer one.
  assert.match(view, /if \(id !== requestId\) return/)
})

test('submissions are grouped by day with time, student, document version, source and review outcome', async () => {
  const view = await read('src/modules/student-management/DocumentSubmissionsView.vue')
  assert.match(view, /class="day-row"/)
  assert.match(view, /if \(key === isoDate\(new Date\(\)\)\) return 'Today'/)
  for (const text of ['Awaiting review', 'Needs resubmission', 'Application rejected', 'Student upload', 'Enrollment application', 'Registrar upload', 'Version {{ row.version }}']) {
    assert.ok(view.includes(text), text)
  }
  assert.match(view, /role="tablist" aria-label="Review status"/)
  assert.match(view, /:aria-pressed="activeTile === tile\.key \? 'true' : 'false'"/)
  const tiny = [...view.matchAll(/font-size:\s*(\d+(?:\.\d+)?)px/g)].filter(match => Number(match[1]) < 11)
  assert.deepEqual(tiny.map(match => match[0]), [])
})

test('each entry opens the student documents or the exact enrollment application', async () => {
  const [view, staff] = await Promise.all([
    read('src/modules/student-management/DocumentSubmissionsView.vue'),
    read('src/modules/enrollment/EnrollmentStaff.vue'),
  ])
  assert.match(view, /router\.push\(\{ path: '\/enrollment\/applications', query: \{ application: row\.application_id \} \}\)/)
  assert.match(view, /router\.push\(\{ name: 'student-documents', params: \{ id: row\.student_id \} \}\)/)
  assert.match(staff, /const requested = Number\(route\.query\.application\)/)
  assert.match(staff, /await load\(\)\s+const requested[\s\S]{0,140}await inspect\(\{ id: requested \}\)/)
})
