import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const view = readFileSync(new URL('../src/modules/grading/GradingView.vue', import.meta.url), 'utf8')
const service = readFileSync(new URL('../src/modules/grading/gradingService.js', import.meta.url), 'utf8')
const css = readFileSync(new URL('../src/modules/grading/grading.css', import.meta.url), 'utf8')
const releasePanel = readFileSync(new URL('../src/modules/grading/GradeReleasePanel.vue', import.meta.url), 'utf8')

test('Professor Phase 2 workflow exposes readiness, submission, locks, return, and resubmission', () => {
  for (const text of ['Submission readiness', 'Submit to Registrar', 'Resubmit Grades', 'Registrar feedback:', 'Final Grade', 'Set by the Registrar']) assert.match(view, new RegExp(text, 'i'))
  assert.match(view, /\['draft','returned'\]/)
  assert.match(view, /readiness\?\.errors/)
  assert.match(service, /\/readiness/)
  assert.match(service, /\/submit/)
})

test('Professor submission readiness separates grade completeness from the Finals submission window', () => {
  for (const text of ['Grade data:', 'Complete', 'Incomplete', 'Submission window:', 'Not Open', 'Open', 'Closed']) assert.match(view, new RegExp(text, 'i'))
  assert.match(view, /workspace\.value\?\.schedule\?\.finals_state\?\.state/)
  assert.match(view, /readiness\.value\?\.ready&&\['Open','Late access'\]\.includes\(submissionWindow\.value\)/)
  assert.match(view, /:disabled="saving\|\|!canSubmit"/)
})

test('Registrar Phase 2 workflow exposes review, approve, return, and release scheduling', () => {
  for (const text of ['Grade Sheets', 'Pending Review', 'Review Grade Sheet', 'Approve', 'Reject &amp; Return', 'Release &amp; Schedule', 'GradeReleasePanel', 'releaseNow']) assert.match(view, new RegExp(text, 'i'))
  for (const text of ['Schedule grade release', 'Programs to release', 'Approved grade sheets', 'Release now']) assert.match(releasePanel, new RegExp(text, 'i'))
  for (const endpoint of ['/grading/reviews', '/grading/releases', '/approve', '/return', '/execute']) assert.match(service, new RegExp(endpoint.replaceAll('/', '\\/')))
  assert.match(view, /No submitted grade sheets match the current filters\./)
  assert.match(releasePanel, /No approved grade sheets match this term and these programs\./)
})

test('grade review is compact, responsive, and displays capitalized status without a duplicate returned alert', () => {
  assert.match(view, /'grade-review-modal':modal==='review'/)
  assert.match(view, /gradeStatusLabel\(reviewSheet\.status\)/)
  assert.match(view, /class="grading-table-wrap grade-review-table"/)
  assert.doesNotMatch(view, /class="grading-alert error"><strong>Returned:/)
  assert.match(css, /\.grade-review-modal \.grade-review-table table\s*\{[^}]*min-width: 0;/)
  assert.match(css, /\.grade-review-modal \.grade-review-table td::before/)
})

test('Registrar and Admin grading management exposes authoritative scale configuration', () => {
  for (const text of ['Grading Scale', 'Add Row', 'Minimum Grade', 'Maximum Grade', 'Grade Point', 'Remark', 'Activate', 'Deactivate', 'Add Grading Scale Range']) assert.match(view, new RegExp(text, 'i'))
  assert.match(view, /modal==='scale'/)
  assert.match(view, /scaleErrors\.min_percentage/)
  assert.match(view, /v-model="scaleForm\.grade_point"/)
  assert.match(view, /Select grade point/)
  for (const endpoint of ['/grading/scales', '/status']) assert.match(service, new RegExp(endpoint.replaceAll('/', '\\/')))
  assert.match(view, /v-if="!professor&&!isDesktopPresentation" class="grading-tabs"/)
})

test('review and release surfaces preserve semantic dark mode and responsive behavior', () => {
  assert.match(css, /var\(--bg-surface/)
  assert.match(css, /grading-review-filters/)
  assert.match(css, /grading-release-form/)
  assert.match(css, /@media/)
})
