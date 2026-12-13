import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import {
  collectColumnLabelChanges,
  createColumnLabelDrafts,
  validateColumnLabels,
} from '../src/modules/grading/gradeColumnManagement.js'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')
const assessments = [
  { id: 1, label: 'Quiz 1', category: 'Quiz', max_score: 20 },
  { id: 2, label: 'Activity 1', category: 'Activity', max_score: 50 },
]

test('column label drafts preserve identity and report only renamed assessments', () => {
  const drafts = createColumnLabelDrafts(assessments)
  assert.deepEqual(drafts, { 1: 'Quiz 1', 2: 'Activity 1' })
  assert.deepEqual(collectColumnLabelChanges(assessments, drafts), [])

  drafts[1] = '  Preliminary Quiz  '
  assert.deepEqual(collectColumnLabelChanges(assessments, drafts), [
    { assessment: assessments[0], label: 'Preliminary Quiz' },
  ])
})

test('column labels are required, bounded, and unique without case sensitivity', () => {
  assert.equal(validateColumnLabels(assessments, { 1: '', 2: 'Activity 1' })[1], 'A column label is required.')
  assert.equal(validateColumnLabels(assessments, { 1: 'x'.repeat(81), 2: 'Activity 1' })[1], 'Use 80 characters or fewer.')

  const duplicateErrors = validateColumnLabels(assessments, { 1: 'Final Quiz', 2: ' final quiz ' })
  assert.equal(duplicateErrors[1], 'Column labels must be unique in this grading period.')
  assert.equal(duplicateErrors[2], 'Column labels must be unique in this grading period.')
})

test('website grade sheet has separate score and column workflows', async () => {
  const [view, service] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/gradingService.js'),
  ])

  assert.match(view, /Edit Columns/)
  assert.match(view, /Save column changes/)
  assert.match(view, /@click="saveAllScores"/)
  assert.match(view, /Save changes/)
  assert.match(view, /gradingService\.updateAssessment\(workspace\.value\.sheet\.id,assessment\.id,\{period:assessment\.period,label,category:assessment\.category,max_score:assessment\.max_score,display_order:assessment\.display_order,version:assessment\.version\}\)/)
  assert.match(service, /updateAssessment: \(sheet, id, payload\) => apiClient\.put/)
})

test('assessment removal is confirmed, archival, and protects pending score work', async () => {
  const view = await read('src/modules/grading/GradingView.vue')

  assert.match(view, /Remove Assessment Column/)
  assert.match(view, /Existing student scores remain stored and are not deleted/)
  assert.match(view, /Save or discard pending score changes before removing an assessment column/)
  assert.match(view, /Save or discard pending score changes before editing assessment columns/)
  assert.match(view, /Save or cancel column label changes before removing an assessment column/)
  assert.match(view, /gradingService\.assessmentStatus\(workspace\.value\.sheet\.id,assessment\.id,\{version:assessment\.version,status:'archived'\}\)/)
  assert.match(view, /await openClass\(workspace\.value\.class\)/)
})

test('borderless score cells retain accessible focus and keyboard editing', async () => {
  const [view, styles] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /<template v-for="column in gradeTableModel\.periodColumns"/)
  assert.match(view, /column\.scoreIndex/)
  assert.match(view, /@keydown="handleScoreKeydown"/)
  assert.match(view, /if\(event\.key==='Enter'\)[\s\S]*moveScoreSelection\(1,0\)/)
  assert.match(view, /:disabled="!editable\|\|editingColumns\|\|recoveryPending"/)
  assert.match(view, /:aria-label="`\$\{column\.assessment\.label\} score for/)
  assert.match(styles, /\.website-professor-grading \.grade-score-cell input \{[\s\S]*border: 0 !important;[\s\S]*border-radius: 0 !important;[\s\S]*box-shadow: none !important;/)
  assert.match(styles, /\.website-professor-grading \.grade-score-cell\.is-active \{[\s\S]*inset 0 0 0 2px var\(--accent\)/)
})

test('column management remains website-only and legacy clients retain their branch', async () => {
  const view = await read('src/modules/grading/GradingView.vue')

  assert.match(view, /<template v-if="isWebsitePresentation">/)
  assert.match(view, /<template v-else><section class="grading-window"/)
  assert.match(view, /isWebsitePresentation\?assessments\.value\.filter/)
  assert.match(view, /class="column-action-trigger"/)
  assert.match(view, /@click="requestAssessmentArchive\(column\.assessment,\$event\)"/)
  assert.doesNotMatch(view, /column-remove-picker/)
})

test('category archive is password-confirmed and columns remain removable when narrow', async () => {
  const [view, service, styles] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/gradingService.js'),
    read('src/modules/grading/grading.css'),
  ])
  assert.match(view, /Archive Category/)
  assert.match(view, /autocomplete="current-password"/)
  assert.match(view, /First archive its assessment columns/)
  assert.match(view, /class="grade-category-action"/)
  assert.match(view, /<button v-if="editingColumns&&!ASSESSMENT_CATEGORIES\.includes\(group\.label\)" type="button" class="grade-category-action"/)
  assert.match(view, /<span v-else :title="group\.label">\{\{group\.label\}\}<\/span>/)
  assert.match(view, /@click="openCategoryActions\(group\.label,\$event\)"/)
  assert.match(view, /if\(ASSESSMENT_CATEGORIES\.includes\(category\)\)return/)
  assert.match(view, /<div v-if="editingColumns" class="grading-toolbar-actions column-edit-actions">[\s\S]*?class="grade-utility-button grade-archive-category-action"/)
  assert.match(view, /aria-label="Archive a custom category" aria-describedby="grade-archive-category-help"/)
  assert.match(view, /class="grade-utility-tooltip" role="tooltip"><strong>Archive custom category<\/strong>/)
  assert.match(view, /@click="openArchiveCategoryPicker\(\$event\)"/)
  assert.match(view, /if\(!editingColumns\.value\|\|!customCategories\.value\.length\)return/)
  assert.match(view, /modal==='archive-categories'/)
  assert.match(view, /v-for="category in customCategories"/)
  assert.match(view, /grade-category-action-list grade-category-archive-list/)
  assert.match(styles, /\.grade-category-archive-list button:hover:not\(:disabled\),[\s\S]*?box-shadow: inset 0 0 0 1px var\(--accent\);/)
  assert.match(styles, /\.column-edit-controls \{[\s\S]*?gap: \.5rem;/)
  assert.match(view, /class="grade-category-archive-choice"/)
  assert.match(view, /categoryActionAssessments/)
  assert.match(view, /Restore \{\{category\}\}/)
  assert.match(view, /Select an assessment column to remove/)
  assert.match(styles, /\.column-label-editor \{[\s\S]*grid-template-columns: minmax\(0, 1fr\)/)
  assert.match(styles, /\.column-action-trigger \{[\s\S]*position: absolute;[\s\S]*right: 0;/)
  assert.match(service, /archiveCategory:.*categories\/archive/)
})
