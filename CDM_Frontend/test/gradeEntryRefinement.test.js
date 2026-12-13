import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('grouped grade headers reserve readable widths and expose stable group boundaries', async () => {
  const [view, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /<colgroup>/)
  assert.match(view, /v-for="column in gradeTableModel\.columns"/)
  assert.match(view, /:colspan="group\.columns\.length"/)
  assert.match(view, /:data-group-start="column\.groupStart\|\|undefined"/)
  assert.match(css, /The colgroup and gradeTableModel are the sole source/)
  assert.match(css, /table-layout: fixed;/)
  assert.match(css, /\[data-group-start='true'\][\s\S]*border-left: 2px solid/)
  assert.match(css, /thead tr:first-child th \{[\s\S]*height: 46px;/)
  assert.match(css, /thead tr:nth-child\(2\) th \{[\s\S]*height: 64px;/)
})

test('student identity, score, total, and result columns use balanced spreadsheet proportions', async () => {
  const model = await read('src/modules/grading/gradeTableModel.js')
  const css = await read('src/modules/grading/grading.css')

  for (const declaration of [
    'sequence: 34',
    'studentNumber: 92',
    'studentName: 164',
    'assessment: 80',
    'rawTotal: 80',
    'result: 86',
    'remarks: 104',
  ]) assert.match(model, new RegExp(declaration))
  assert.match(css, /\.registrar-inspired-grid th,[\s\S]*height: 40px;/)
  assert.doesNotMatch(model, /stickyLeft|sticky:/)
  assert.doesNotMatch(css, /--grade-sticky-left/)
})

test('website toolbar keeps assessment and Excel actions visible while grouping secondary tools', async () => {
  const [view, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /class="grading-button primary grade-add-action"[^>]*>[\s\S]*?<strong>Add Assessment<\/strong>/)
  assert.match(view, /class="grading-button secondary workbook-launch grade-excel-action"/)
  assert.doesNotMatch(view, /<small>New score column<\/small>|<small>Workbook mode<\/small>/)
  assert.match(view, /class="grading-toolbar-actions grade-command-strip"/)
  assert.match(view, /class="grade-entry-tools-menu"/)
  assert.match(view, /aria-label="More grade sheet tools"/)
  assert.match(view, /class="grade-entry-tools-dropdown"[\s\S]*<strong>Edit Columns<\/strong>/)
  assert.match(view, /aria-controls="grading-criteria-panel" :aria-expanded="criteriaOpen" @click="toggleCriteria\(\);closeGradeToolsMenu\(\)"/)
  assert.doesNotMatch(view, /Bulk Entry|bulk-assessments/)
  assert.match(css, /\.website-professor-grading \.grade-sheet-toolbar \.grade-command-strip \{[\s\S]*min-height: 60px;/)
  assert.match(css, /\.website-professor-grading \.grade-entry-tools-dropdown \{/)
  assert.match(css, /@media \(max-width: 1180px\)[\s\S]*\.website-professor-grading \.grade-sheet-toolbar[\s\S]*grid-template-columns: minmax\(0, 1fr\);/)
  assert.match(css, /@media \(max-width: 620px\)[\s\S]*\.website-professor-grading \.grade-command-caption \{ display: none; \}/)
  assert.match(css, /@media \(max-width: 820px\)[\s\S]*\.website-professor-grading \.grade-sheet-toolbar[\s\S]*grid-template-columns: 1fr;/)
})

test('period sign separates open Midterm entry from later combined Registrar submission', async () => {
  const [view, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /v-if="!\['Open','Late access'\]\.includes\(submissionWindow\)" class="grade-entry-window-sign"/)
  assert.match(view, /<b>Midterm entry<\/b>/)
  assert.match(view, /<b>Finals entry<\/b>/)
  assert.match(view, /<b>Registrar submission<\/b>/)
  assert.match(view, /Registrar submission opens with Finals on/)
  assert.match(view, /Midterm score entry follows its own window/)
  assert.match(view, /tabindex="0" aria-describedby="midterm-entry-info"/)
  assert.match(view, /tabindex="0" aria-describedby="finals-entry-info"/)
  assert.match(view, /tabindex="0" aria-describedby="registrar-submission-info"/)
  assert.match(view, /<span id="registrar-submission-info" class="grade-entry-status-tooltip" role="tooltip">\{\{submissionWindowInfo\}\}<\/span>/)
  assert.match(view, /v-if="finalBlockNote&&\['Open','Late access'\]\.includes\(submissionWindow\)"/)
  assert.match(css, /\.grade-entry-window-sign \[data-state='Open'\] strong/)
  assert.match(css, /\.grade-entry-window-sign > span:hover \.grade-entry-status-tooltip/)
  assert.match(css, /\.grade-entry-window-sign > span:focus-visible \.grade-entry-status-tooltip/)
})

test('disabled Add Assessment explains period and draft blockers on hover or focus', async () => {
  const [view, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /const addAssessmentDisabledReason=computed/)
  assert.match(view, /grade entry opens \$\{fmt\(periodState\.value\.opens_at\)\}/)
  assert.match(view, /class="grade-add-action-wrap" :tabindex="addAssessmentDisabledReason\?0:-1"/)
  assert.match(view, /:disabled="!editable\|\|recoveryPending\|\|dirtyScoreCount"/)
  assert.match(view, /v-if="addAssessmentDisabledReason" class="grade-utility-tooltip"/)
  assert.match(css, /\.grade-add-action-wrap:hover \.grade-utility-tooltip/)
  assert.match(css, /\.grade-add-action-wrap:focus-visible \.grade-utility-tooltip/)
})

test('save strip distinguishes saved, dirty, and invalid score states without changing save behavior', async () => {
  const [view, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /:data-state="invalidScoreCount\?'invalid':dirtyScoreCount\?'dirty':'saved'"/)
  assert.match(view, /dirtyScoreCount\.value===1\?'score':'changes'/)
  assert.match(view, /All score changes are saved\./)
  assert.match(view, /class="grade-save-actions"/)
  assert.match(view, /<button v-if="dirtyScoreCount&&!editingColumns"[^>]*@click="discardScoreChanges"/)
  assert.match(view, /<button v-if="dirtyScoreCount&&!editingColumns"[^>]*@click="saveAllScores"/)
  assert.match(view, /class="grading-button secondary grade-sheet-fullscreen-toggle"/)
  assert.match(view, /@click="discardScoreChanges"/)
  assert.match(view, /@click="saveAllScores"/)
  assert.match(css, /\.grade-sheet-savebar\[data-state='dirty'\]/)
  assert.match(css, /\.grade-sheet-savebar\[data-state='invalid'\]/)
})

test('criteria remains editable without resizing the spreadsheet', async () => {
  const [view, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /v-for="item in criteriaRows"/)
  assert.match(view, /item\.maximum_score/)
  assert.match(view, /item\.weight\.weight_percentage/)
  assert.match(view, /@click="saveWeights"/)
  assert.match(css, /\.website-professor-grading \.grade-entry-workspace-grid \{[^}]*grid-template-columns: minmax\(0, 1fr\);/)
  assert.match(css, /\.website-professor-grading \.grade-entry-workspace-grid \.grade-entry-criteria \{[^}]*position: absolute;/)
})

test('refinement stays inside the website Professor grading presentation', async () => {
  const [view, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /isWebsitePresentation&&professor/)
  assert.match(view, /<template v-else><section class="grading-window"/)
  assert.match(css, /\.website-professor-grading \.grade-sheet-toolbar/)
  assert.match(css, /\.website-professor-grading \.grade-entry-sheet \.grade-sheet-scroll/)
})
