import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('Grade Entry follows the compact reference layout with real grouped assessment data', async () => {
  const [view, styles] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, />GRADE ENTRY</)
  assert.match(view, /class="grade-sheet-toolbar"/)
  assert.match(view, /<strong>Add Assessment<\/strong>/)
  assert.match(view, /class="grade-entry-tools-menu"/)
  assert.match(view, /<strong>Edit Columns<\/strong>/)
  assert.doesNotMatch(view, /Bulk Entry|bulk-assessments/)
  assert.match(view, /\{\{criteriaOpen\?'Hide criteria':'Show criteria'\}\}/)
  assert.match(view, /criteriaOpen=ref\(false\)/)
  assert.match(view, /buildGradeTableModel/)
  assert.match(view, /:colspan="group\.columns\.length"/)
  assert.match(view, /class="grade-entry-workspace-grid"/)
  assert.match(view, /class="grade-entry-sheet"/)
  assert.match(view, /class="grade-entry-criteria"/)
  assert.match(styles, /\.website-professor-grading \.grade-entry-workspace-grid \{[^}]*grid-template-columns: minmax\(0, 1fr\);[^}]*position: relative;/)
  assert.match(styles, /\.website-professor-grading \.grade-entry-workspace-grid \.grade-entry-criteria \{[^}]*position: absolute;/)
  assert.match(view, /v-show="criteriaOpen" id="grading-criteria-panel"/)
  assert.match(view, /aria-label="Close grading criteria" @click="closeCriteria"/)
  assert.match(view, /aria-controls="grading-criteria-panel" :aria-expanded="criteriaOpen" @click="toggleCriteria\(\);closeGradeToolsMenu\(\)"/)
})

test('Grade Entry preserves score validation, one save action, column management, and navigation protection', async () => {
  const view = await read('src/modules/grading/GradingView.vue')

  assert.match(view, /@click="saveAllScores"/)
  assert.match(view, /clearSavedScoreBatch/)
  assert.match(view, /remain.*unsaved/)
  assert.match(view, /@click="requestAssessmentArchive/)
  assert.match(view, /onBeforeRouteLeave/)
  assert.match(view, /unsaved score changes/)
  assert.match(view, /Save or discard pending score changes before opening Grade Submission/)
})

test('Grade Submission is website-only and Professor-only', async () => {
  const [router, access] = await Promise.all([
    read('src/router/index.js'),
    read('src/config/accessControl.js'),
  ])

  assert.match(router, /path: 'grading\/submission'[\s\S]*name: 'grading-submission'[\s\S]*roles: ROUTE_ROLES\['grading-submission'\][\s\S]*platforms: \['web'\]/)
  assert.match(access, /'grading-submission': \[ROLES\.PROFESSOR\]/)
  assert.match(access, /activeRoutes: \['grading-submission'\]/)
})

test('Final grades show Registrar-controlled weights read-only and retain submission confirmation', async () => {
  const [view, submission, service] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/ProfessorGradeSubmissionView.vue'),
    read('src/modules/grading/gradingService.js'),
  ])

  assert.match(view, /gradingService\.readiness/)
  assert.doesNotMatch(view, /gradingService\.saveFinalWeights|v-model\.number="workspace\.sheet\.(?:midterm|finals)_weight"/)
  assert.match(view, /:value="workspace\.sheet\.midterm_weight" type="text" readonly/)
  assert.match(view, /:value="workspace\.sheet\.finals_weight" type="text" readonly/)
  assert.match(view, /saveRegistrarFinalWeights/)
  assert.match(view, /Final grade weights/)
  assert.match(view, /gradingService\.submit\(/)
  assert.match(view, /window\.confirm/)
  assert.match(view, /Show what is missing/)
  assert.match(view, /Final Grade =/)
  assert.match(service, /updateFinalWeightConfiguration: \(payload\) => apiClient\.put/)
  assert.doesNotMatch(service, /saveFinalWeights:/)
  assert.match(service, /submit: \(sheet, version\) => apiClient\.post/)
  assert.match(service, /submissions: \(\) => apiClient\.get\('\/grading\/submissions'\)/)
  assert.match(view, /late_submission_extension\?\.is_active/)
  assert.match(view, /Registrar-authorized late access/)
  assert.match(view, /\['Open','Late access'\]\.includes\(submissionWindow\.value\)/)
  assert.match(submission, /Registrar's reason/)
})

test('Grading 3.0 uses semantic tokens and contained responsive overflow', async () => {
  const styles = await read('src/modules/grading/grading.css')

  assert.match(styles, /\.grouped-grade-sheet thead th \{[\s\S]*var\(--accent-soft\)[\s\S]*var\(--bg-surface\)/)
  assert.match(styles, /\.grade-entry-sheet \{[\s\S]*min-width: 0;/)
  assert.match(styles, /\.grade-sheet-scroll \{[\s\S]*overflow: auto;/)
  assert.match(styles, /@media \(max-width: 840px\)[\s\S]*\.grade-entry-workspace-grid \{[\s\S]*grid-template-columns: minmax\(0, 1fr\)/)
  assert.match(styles, /@media \(max-width: 390px\)/)
})
