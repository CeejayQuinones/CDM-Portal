import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { compileScript, parse } from '@vue/compiler-sfc'

const read = (path) => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('Student Grade History can show every student’s grades and export exactly that list', async () => {
  const [view, service] = await Promise.all([
    read('src/modules/grading/StudentGradeHistoryView.vue'),
    read('src/modules/grading/gradingService.js'),
  ])
  const { descriptor, errors } = parse(view, { filename: 'StudentGradeHistoryView.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'grade-history', inlineTemplate: true })

  assert.match(service, /allGrades: \(params = \{\}\) => apiClient\.get\('\/grading\/staff\/grades', \{ params \}\)/)
  // A switch between the per-student directory and the all-grades list, remembered in the link.
  assert.match(view, />By student<\/button>/)
  assert.match(view, />All grades<\/button>/)
  assert.match(view, /route\.query\.view === 'all'/)
  // Term, subject, result and source filters on top of the directory filters.
  for (const field of ['academic_year_id', 'semester_id', 'subject', 'result', 'source']) {
    assert.match(view, new RegExp(`v-model(\\.trim)?="allFilters\\.${field}"`))
  }
  // The export goes to the file endpoint (not the JSON list) with the filters of the last search,
  // not half-typed ones.
  assert.match(view, /<HistoryExportMenu endpoint="\/grading\/staff\/grades\/export" :params="\(\) => appliedAllFilters"/)
  assert.doesNotMatch(view, /<HistoryExportMenu endpoint="\/grading\/staff\/grades" /)
  assert.match(view, /appliedAllFilters\.value = compact\(\{ \.\.\.filters, \.\.\.allFilters \}\)/)
  // A row opens that student's full history.
  assert.match(view, /@click="openStudentFromGrade\(row\)"/)
})
