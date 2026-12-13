import test from 'node:test'
import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { gradeSheetStatus } from '../src/modules/grading/gradeSheetStatus.js'
import { gradeScaleRows } from '../src/modules/grading/gradeScaleRows.js'
import { cartIsComplete } from '../src/modules/document-request/documentRequestCart.js'
import { professorPdfBundle, PDF_BUNDLE_LIMIT } from '../src/modules/grading/professorClassGroups.js'

test('the Final Grade summary shows Midterm, Finals and Final grades in distinct columns', async () => {
  const [view, styles] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])
  const summary = view.slice(view.indexOf('<table class="grade-final-live-table">'), view.indexOf('</table>', view.indexOf('<table class="grade-final-live-table">')))
  assert.match(summary, /data-grade-kind="midterm">Midterm Grade<\/th><th data-grade-kind="finals">Finals Grade<\/th><th data-grade-kind="final-grade">Final Grade/)
  assert.match(summary, /data-grade-kind="finals">\{\{displayLiveGrade\(result\.preview\.finals\)\}\}<\/td>/)
  assert.match(styles, /--grade-kind-finals: #1d5fa8/)
  assert.match(styles, /\.grade-final-live-table \{[^}]*min-width: 900px;/)
})

test('students pick from the Registrar\'s purposes, and the Registrar can add, edit and delete them', async () => {
  const cart = [{ document_type_id: 1, quantity: 1, overridePurpose: false, purposeCategory: '', purposeDetails: '' }]
  assert.equal(cartIsComplete(cart, 'Employment', '', ['Scholarship', 'Employment', 'Others']), true)
  assert.equal(cartIsComplete(cart, 'Employment', ''), false)
  assert.equal(cartIsComplete(cart, 'Scholarship', ''), true)

  const [student, types, editor] = await Promise.all([
    read('src/modules/document-request/StudentDocumentRequestView.vue'),
    read('src/modules/document-request/DocumentTypesManagementView.vue'),
    read('src/modules/document-request/DocumentRequestPurposesEditor.vue'),
  ])
  assert.match(student, /api\.purposes\(\)/)
  assert.match(student, /v-for="option in purposeOptions"/)
  assert.match(types, /<DocumentRequestPurposesEditor/)
  for (const call of ['createPurpose', 'updatePurpose', 'deletePurpose']) assert.match(editor, new RegExp(`api\\.${call}`))
})

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('class cards and the dashboard say whether grades were submitted or rejected', () => {
  assert.equal(gradeSheetStatus({ sheet_status: 'draft' }).label, 'Not submitted')
  // Midterm and Final grades are sent together, so an older separate Midterm status no longer decides the badge.
  assert.equal(gradeSheetStatus({ sheet_status: 'draft', midterm_status: 'submitted' }).label, 'Not submitted')
  assert.equal(gradeSheetStatus({ sheet_status: 'draft', midterm_status: 'returned' }).label, 'Not submitted')
  assert.equal(gradeSheetStatus({ sheet_status: 'submitted', midterm_status: 'approved' }).label, 'Submitted')
  assert.equal(gradeSheetStatus({ sheet_status: 'returned', return_reason: 'Check Quiz 2' }).reason, 'Check Quiz 2')
  assert.equal(gradeSheetStatus({ sheet_status: 'returned' }).label, 'Rejected')
  assert.equal(gradeSheetStatus({ sheet_status: 'returned' }).tone, 'danger')
  assert.equal(gradeSheetStatus({ status: 'published' }).label, 'Published')
})

test('the grading system table merges consecutive remarks like the printed scale', () => {
  const rows = gradeScaleRows([
    { min_percentage: '0.00', max_percentage: '69.00', grade_point: '5.00', remark: 'Failed', is_active: true },
    { min_percentage: '98.00', max_percentage: '100.00', grade_point: '1.00', remark: 'Passed', is_active: true },
    { min_percentage: '75.00', max_percentage: '77.00', grade_point: '3.00', remark: 'Passed', is_active: true },
    { min_percentage: '70.00', max_percentage: '74.00', grade_point: '4.00', remark: 'INC', is_active: true },
    { min_percentage: '50.00', max_percentage: '60.00', grade_point: '5.00', remark: 'Old', is_active: false },
  ])
  assert.deepEqual(rows.map(row => [row.range, row.grade, row.span, row.tone]), [
    ['98 – 100', '1.00', 2, 'passed'],
    ['75 – 77', '3.00', 0, 'passed'],
    ['70 – 74', '4.00', 1, 'inc'],
    ['0 – 69', '5.00', 1, 'failed'],
  ])
})

test('grade entry shows the grading system, institute cards and class statuses', async () => {
  const [view, header, dashboard] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/RegistrarGradesheetHeader.vue'),
    read('src/modules/dashboard/ProfessorWebsiteDashboard.vue'),
  ])
  assert.match(view, /:grade-scales="workspace\.grade_scales\|\|\[\]"/)
  assert.match(header, /Grading System/)
  assert.match(header, /:rowspan="row\.span"/)
  assert.match(view, /<section v-else-if="showInstitutePicker" class="professor-institute-grid"/)
  assert.match(view, /class="professor-institute-back"/)
  assert.match(view, /v-for="group in visibleClassGroups"/)
  assert.match(view, /class="grading-sheet-status" :data-tone="gradeSheetStatus\(item\)\.tone"/)
  assert.match(view, /@click="downloadPdf"/)
  assert.match(dashboard, /Grade submission status/)
  assert.match(dashboard, /rejected_grade_sheets/)
})

test('Submit to Registrar explains what is missing instead of letting the server list every blank score', async () => {
  const view = await read('src/modules/grading/GradingView.vue')
  assert.match(view, /return count\?`\$\{count\} \$\{count===1\?'requirement is':'requirements are'\} left before you can submit\.`:'The grades are not complete yet\.'/)
  assert.match(view, /if\(!canSubmit\.value\)\{error\.value=finalBlockNote\.value\|\|'These grades cannot be submitted yet\.';return\}/)
  assert.match(view, /<span v-if="finalBlockNote&&\['Open','Late access'\]\.includes\(submissionWindow\)" class="grade-entry-midterm-blocked">\{\{finalBlockNote\}\}<\/span>/)
  assert.match(view, /<summary>Show what is missing<\/summary>/)
})

test('professors pick an institute card first, like the Registrar, even with a single institute', async () => {
  const { groupProfessorClasses, professorInstituteSummary } = await import('../src/modules/grading/professorClassGroups.js')
  const classes = [
    { id: 1, program: 'BSIT', institute: 'Institute of Computer Studies', year_level: 1, student_count: 30, sheet_status: 'returned' },
    { id: 2, program: 'BSIT', institute: 'Institute of Computer Studies', year_level: 2, student_count: 25, sheet_status: 'draft', midterm_status: 'returned' },
    { id: 3, program: 'BSED', institute: 'Institute of Education', year_level: 1, student_count: 40, sheet_status: 'submitted', midterm_status: 'returned' },
  ]
  const groups = groupProfessorClasses(classes, '')
  assert.equal(groups.length, 2)
  const ics = groups.find(group => group.code === 'ICS')
  // Only returned (rejected) grade sheets count; an older separate Midterm return does not.
  assert.deepEqual(professorInstituteSummary(ics), { classes: 2, students: 55, rejected: 1 })
  assert.equal(professorInstituteSummary(groups.find(group => group.code === 'ITE')).rejected, 0)

  const view = await read('src/modules/grading/GradingView.vue')
  // The cards show for one institute or more, until one is picked or a search is typed.
  assert.match(view, /const showInstitutePicker=computed\(\(\)=>professorInstitutes\.value\.length>0&&!classInstitute\.value&&!search\.value\.trim\(\)\)/)
  assert.match(view, /@click="classInstitute=group\.code">Manage Grades/)
  assert.match(view, /<nav v-if="classInstitute" class="professor-institute-back">/)
  assert.doesNotMatch(view, /professor-institute-tabs/)
})

test('institute cards use ICS orange, ITE blue and IBE yellow', async () => {
  const css = await read('src/modules/grading/grading.css')
  assert.match(css, /\.professor-institute-card\[data-institute="ICS"\] \{ --institute-card: #e8741c; \}/)
  assert.match(css, /\.professor-institute-card\[data-institute="ITE"\] \{ --institute-card: #1f63c6; \}/)
  assert.match(css, /\.professor-institute-card\[data-institute="IBE"\] \{ --institute-card: #e2b100; \}/)
  assert.match(css, /border-top: 6px solid var\(--institute-card\);/)
  assert.match(css, /min-height: 340px;/)
})

test('one PDF can hold every class or one institute, leaving out classes never opened', () => {
  const classes = [
    { id: 1, program: 'BSIT', institute: 'Institute of Computer Studies', sheet_id: 11, year_level: 1, section: 'A', subject_code: 'IT1' },
    { id: 2, program: 'BSCS', institute: 'Institute of Computer Studies', sheet_id: null, year_level: 1, section: 'B', subject_code: 'CS1' },
    { id: 3, program: 'BSED', institute: 'Institute of Teacher Education', sheet_id: 33, year_level: 2, section: 'A', subject_code: 'ED1' },
  ]
  const all = professorPdfBundle(classes)
  assert.equal(all.label, 'ALL')
  assert.equal(all.classes, 3)
  assert.deepEqual([...all.sheetIds].sort(), [11, 33])
  assert.equal(all.skipped, 1)
  const ics = professorPdfBundle(classes, 'ICS')
  assert.equal(ics.label, 'ICS')
  assert.deepEqual(ics.sheetIds, [11])
  assert.equal(ics.skipped, 1)
  assert.match(ics.title, /Computer Studies classes/)
  const many = Array.from({ length: PDF_BUNDLE_LIMIT + 1 }, (_, index) => ({ id: index + 1, program: 'BSIT', sheet_id: index + 1, year_level: 1, section: 'A', subject_code: 'S' + index }))
  assert.equal(professorPdfBundle(many).tooMany, true)
})

test('the class search and a Download PDF menu share one toolbar; choosing a period downloads at once', async () => {
  const view = await read('src/modules/grading/GradingView.vue')
  const service = await read('src/modules/grading/gradingService.js')
  const toolbar = view.slice(view.indexOf('<section class="grading-toolbar professor-class-toolbar">'), view.indexOf('<div v-if="!classes.length" class="grading-state">'))
  assert.ok(toolbar.includes('Search classes'))
  assert.ok(toolbar.includes('class="professor-bundle-menu"'))
  assert.ok(!view.includes('professor-bundle-bar'), 'the separate PDF bar is gone')
  assert.ok(!toolbar.includes('<select'), 'no period dropdown; the menu lists the periods')
  assert.ok(toolbar.includes('@click="downloadPdfBundle(option.value)"'))
  assert.ok(view.includes("label:'Midterm'") && view.includes("label:'Finals'") && view.includes("label:'Final Grades'"))
  assert.ok(view.includes('professorPdfBundle(classes.value,classInstitute.value)'))
  assert.ok(service.includes("exportPdfBundle: (sheets, period, label) => apiClient.get('/grading/pdf-bundle'"))
})

test('a returned grade sheet in the bell opens that class in Grading', async () => {
  const view = await read('src/modules/grading/GradingView.vue')
  assert.ok(view.includes("watch(()=>route.query.class"))
})

test('the dashboard lists each subject once with all its sections, under the professor name', async () => {
  const { professorTeachingLoad } = await import('../src/modules/dashboard/professorTeachingLoad.js')
  const load = professorTeachingLoad([
    { subject_code: 'IT102', subject_name: 'Programming', section: 'BSIT-2B' },
    { subject_code: 'IT101', subject_name: 'Computing', section: 'BSIT-1M' },
    { subject_code: 'IT102', subject_name: 'Programming', section: 'BSIT-2A' },
    { subject_code: 'IT102', subject_name: 'Programming', section: 'BSIT-2A' },
  ])
  assert.deepEqual(load.subjects.map(subject => subject.code), ['IT101', 'IT102'])
  assert.deepEqual(load.subjects[1].sections, ['BSIT-2A', 'BSIT-2B'])
  assert.equal(load.sections, 3)
  assert.deepEqual(professorTeachingLoadEmpty(professorTeachingLoad), { subjects: [], sections: 0 })
  const view = await read('src/modules/dashboard/ProfessorWebsiteDashboard.vue')
  assert.ok(view.indexOf('class="professor-teaching"') > view.indexOf('<WebsitePageHeading'), 'the teaching strip sits right after the name')
  assert.ok(view.includes('professor-institute-chip'))
  assert.ok(view.includes("query: { class: item.id }"), 'each class opens in Grade Entry')
})

function professorTeachingLoadEmpty(fn) { return fn(undefined) }

test('Grade Submission reads each track and files rejected rows first', async () => {
  const { submissionTrack, submissionBucket } = await import('../src/modules/grading/gradeSubmissionList.js')
  const rejected = submissionTrack({ status: 'returned', submitted_at: '2026-12-01T01:00:00Z', reviewed_at: '2026-12-02T01:00:00Z', return_reason: 'Recheck Quiz 2' }, 'Midterm')
  assert.equal(rejected.label, 'Rejected')
  assert.equal(rejected.tone, 'danger')
  assert.equal(rejected.reason, 'Recheck Quiz 2')
  assert.deepEqual(rejected.steps.map(step => step.label), ['Submitted', 'Rejected'])
  const notYet = submissionTrack({ status: 'draft', submitted_at: null }, 'Final grades')
  assert.equal(notYet.label, 'Not submitted')
  assert.equal(notYet.steps.length, 0)
  assert.equal(submissionTrack({ status: 'published', submitted_at: 'x', reviewed_at: 'y', published_at: 'z' }).label, 'Released to students')
  assert.equal(submissionBucket({ midterm: { status: 'published' }, final: { status: 'returned' } }), 'rejected')
  assert.equal(submissionBucket({ midterm: { status: 'published' }, final: { status: 'submitted' } }), 'waiting')
  assert.equal(submissionBucket({ midterm: { status: 'published' }, final: { status: 'draft' } }), 'released')
})
