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
  assert.match(view, /@click="requestAssessmentArchive\(column\.assessment,\$event\)"/)
  assert.match(view, /onBeforeRouteLeave/)
  assert.match(view, /unsaved score changes/)
  assert.match(view, /Save or discard pending score changes before opening Grade Submission/)
})

test('the website grade sheet expands as one scrolling page with a smooth, accessible exit', async () => {
  const [view, styles] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /<section ref="gradeEntrySheet" class="grade-entry-sheet" :class="\{'is-expanded':scoreSheetFullscreen\}"/)
  assert.match(view, /<RegistrarGradesheetHeader v-if="isWebsitePresentation&&!scoreSheetFullscreen"/)
  assert.match(view, /<section ref="gradeEntrySheet" class="grade-entry-sheet"[^>]*>\s*<RegistrarGradesheetHeader v-if="scoreSheetFullscreen" class="grade-fullscreen-header"/)
  assert.match(view, /class="grade-fullscreen-header"[^>]*:class-context="workspace\.class"[^>]*:grade-scales="workspace\.grade_scales\|\|\[\]"/)
  assert.match(view, /class="grading-button secondary grade-sheet-fullscreen-toggle" :aria-label="scoreSheetFullscreen\?'Exit full screen table':'Full screen table'" :aria-pressed="scoreSheetFullscreen"/)
  const saveActions = view.slice(view.indexOf('<div class="grade-save-actions">'), view.indexOf('</div>', view.indexOf('<div class="grade-save-actions">')))
  assert.ok(saveActions.indexOf('@click="saveAllScores"') < saveActions.indexOf('class="grading-button secondary grade-sheet-fullscreen-toggle"'))
  assert.match(view, /<svg v-if="scoreSheetFullscreen"[\s\S]*<svg v-else[\s\S]*id="grade-fullscreen-help" class="grade-utility-tooltip"/)
  assert.match(view, /sheet\.animate\(frames,\{duration:280,easing:'cubic-bezier\(\.22,1,\.36,1\)'/)
  assert.match(view, /prefers-reduced-motion: reduce/)
  assert.match(view, /document\.addEventListener\('keydown',closeExpandedGradeSheetOnEscape\)/)
  assert.match(view, /restoreGradeSheetPageScroll\(\)/)
  assert.doesNotMatch(view, /requestFullscreen|exitFullscreen/)
  assert.match(styles, /\.grade-entry-sheet\.is-expanded \{[^}]*height: 100dvh;[^}]*overflow-y: auto;[^}]*position: fixed;/)
  assert.match(styles, /\.grade-entry-sheet\.is-expanded \.grade-sheet-scroll \{[^}]*max-height: none;[^}]*overflow-x: auto;[^}]*overflow-y: hidden;/)
  assert.match(styles, /\.grade-entry-sheet\.is-expanded \.grade-fullscreen-header \{[^}]*max-height: none;[^}]*overflow: hidden;/)
  assert.match(styles, /\.grade-sheet-fullscreen-toggle:hover \.grade-utility-tooltip/)
  assert.match(styles, /\.website-professor-grading \.grade-entry-sheet \.grade-sheet-savebar \{[^}]*position: relative;[^}]*z-index: 20;/)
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
  const [view, submission, service, styles] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/ProfessorGradeSubmissionView.vue'),
    read('src/modules/grading/gradingService.js'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /gradingService\.readiness/)
  assert.doesNotMatch(view, /gradingService\.saveFinalWeights|v-model\.number="workspace\.sheet\.(?:midterm|finals)_weight"/)
  assert.match(view, /<output class="grade-final-weight-value">\{\{ workspace\.sheet\.midterm_weight \}\}<\/output>/)
  assert.match(view, /<output class="grade-final-weight-value">\{\{ workspace\.sheet\.finals_weight \}\}<\/output>/)
  const professorFinalWeights = view.match(/<div class="grade-final-weights".*?<\/div>/)?.[0]
  assert.ok(professorFinalWeights)
  assert.doesNotMatch(professorFinalWeights, /<input/)
  const periodToolbar = view.match(/<div v-if="isWebsitePresentation" class="grade-period-toolbar"[\s\S]*?<\/div>\s*<nav v-else/)?.[0]
  assert.ok(periodToolbar)
  assert.match(periodToolbar, /<nav class="grading-tabs"/)
  assert.match(periodToolbar, /class="grade-final-weights"/)
  assert.match(periodToolbar, /v-if="activePeriod==='final'" class="grading-button primary grade-pdf-action"/)
  assert.doesNotMatch(periodToolbar, /Set by the Registrar · read-only|<input/)
  assert.doesNotMatch(view, /class="grading-button secondary grade-pdf-action"/)
  assert.match(styles, /\.grade-period-toolbar \{[^}]*border: 1px solid var\(--border-strong\);[^}]*display: grid;[^}]*grid-template-columns:/)
  assert.match(styles, /\.grade-final-weights \{[^}]*flex-wrap: nowrap;/)
  assert.doesNotMatch(styles, /\.grade-final-weight-value \{[^}]*border:/)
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
