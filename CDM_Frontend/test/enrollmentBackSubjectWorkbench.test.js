import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')
const workbench = () => read('src/modules/enrollment/EnrollmentBackSubjectWorkbench.vue')

test('petition workspaces are real tabs with one labelled panel', async () => {
  const view = await read('src/modules/enrollment/EnrollmentPetitionsView.vue')
  assert.match(view, /class="en-petitions-tabs" role="tablist"/)
  assert.equal((view.match(/role="tab"/g) || []).length, 2)
  assert.match(view, /:aria-selected="activeTab === 'back' \? 'true' : 'false'"/)
  assert.match(view, /role="tabpanel"/)
  assert.doesNotMatch(view, /aria-current=/)
})

test('the workbench asks the server only for sections that can teach the back subject', async () => {
  const source = await workbench()
  const call = source.slice(source.indexOf("apiClient.get('/enrollment/academic/sections'"), source.indexOf('} })', source.indexOf("apiClient.get('/enrollment/academic/sections'")))
  for (const key of ['course_id', 'curriculum_id', 'academic_year_id', 'semester_id', 'year_level']) assert.match(call, new RegExp(`${key}:`))
  assert.match(call, /status: 'open'/)
  assert.doesNotMatch(source, /availableSections/)
})

test('a slow answer for an earlier subject cannot replace the one on screen', async () => {
  const source = await workbench()
  assert.match(source, /const sequence = \+\+detailSequence/)
  assert.match(source, /if \(sequence === detailSequence\) detail\.value = response\.data\.data/)
})

test('Refresh reloads both the subject list and the open subject', async () => {
  const source = await workbench()
  assert.match(source, /async function refresh\(\) \{[\s\S]{0,80}Promise\.all\(\[loadGroups\(\), loadDetail\(\)\]\)/)
  assert.match(source, /@click="refresh">Refresh</)
})

test('amendments match the server reason rule before submitting', async () => {
  const source = await workbench()
  assert.match(source, /const REASON_MIN = 8/)
  assert.match(source, /!reasonReady\(petition\.id\)/)
  assert.match(source, /Write at least \{\{ REASON_MIN \}\} characters\./)
})

test('counts read naturally and the layout uses no decorative step badges', async () => {
  const source = await workbench()
  assert.match(source, /plural\(group\.endorsed_count, 'endorsed request'\)/)
  assert.doesNotMatch(source, /<span>0[12]<\/span>/)
  // The legacy enrollment label rule stacks fields in a column with a margin; the panel resets it.
  assert.match(source, /\.back-workbench label \{ margin: 0; flex-direction: row; \}/)
  assert.match(source, /color: var\(--bw-on-accent\)/)
  assert.doesNotMatch(source, /color:\s*#fff\b/)
})

test('schedules, rosters and Scheduling mark back subjects for every audience', async () => {
  const [schedule, professor, staff, css] = await Promise.all([
    read('src/modules/enrollment/EnrollmentSchedule.vue'),
    read('src/modules/enrollment/EnrollmentProfessor.vue'),
    read('src/modules/enrollment/EnrollmentAcademicStaff.vue'),
    read('src/modules/enrollment/enrollment.css'),
  ])
  // Students see their own retake; Professors and Registrar staff see how many students retake the class.
  assert.match(schedule, /schedule\.subject\?\.back_subject \? 'Back subject' : retakes\(schedule\) \? `Back subject · \$\{retakes\(schedule\)\} retaking`/)
  assert.ok((schedule.match(/class="en-back-tag"/g) || []).length >= 6, 'cards, list, timetables and pending list carry the tag')
  assert.match(schedule, /'is-back-subject': isBackSubject\(schedule\)/)
  assert.match(professor, /<span v-if="r\.is_retake" class="en-back-tag"[^>]*>Retake<\/span>/)
  assert.match(professor, /Back subject · \{\{ assignment\.retake_count \}\} retaking/)
  assert.match(staff, /Back subject · \{\{ schedule\.retake_count \}\} retaking/)
  assert.match(staff, /Petitioned \(\$\{parts\.join/)
  assert.match(css, /\.en-back-tag \{[^}]*color:var\(--warning,#765300\)/)
})

test('students get a dedicated petitions page that explains every back subject', async () => {
  const [page, student, access, router] = await Promise.all([
    read('src/modules/enrollment/EnrollmentPetitions.vue'),
    read('src/modules/enrollment/EnrollmentAcademicStudent.vue'),
    read('src/config/accessControl.js'),
    read('src/router/index.js'),
  ])
  assert.match(access, /name: 'enrollment-my-petitions', label: 'Petitions', path: '\/enrollment\/my-petitions'/)
  assert.match(router, /path: 'enrollment\/my-petitions', name: 'enrollment-my-petitions'/)
  assert.match(student, /<RouterLink v-if="subjects" class="en-petitions-callout"/)
  // Failed grade and term, the next step, the actual class, and a tracked history.
  assert.match(page, /subject\.failed_result\.grade/)
  assert.match(page, /<strong>Next step<\/strong>/)
  assert.match(page, /subject\.current_class\.section/)
  assert.match(page, /:to="`\/enrollment\/schedule\?record=\$\{subject\.current_class\.enrollment_id\}`"/)
  assert.match(page, /class="sp-steps"/)
  for (const state of ['In class this term', 'Offered this term', 'Waiting for review', 'Retake endorsed', 'Request declined', 'You can request a retake']) assert.ok(page.includes(state), state)
})
