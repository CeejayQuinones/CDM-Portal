import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const panel = read('../src/modules/grading/MidtermReviewPanel.vue')
const view = read('../src/modules/grading/GradingView.vue')
const service = read('../src/modules/grading/gradingService.js')
const student = read('../src/modules/grading/StudentGradesView.vue')

test('Registrar Midterm review compiles, sits on the grade review tab and uses step-up for every action', () => {
  const { descriptor, errors } = parse(panel, { filename: 'MidtermReviewPanel.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'midterm-review' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'MidtermReviewPanel.vue', id: 'midterm-review' }).errors, [])
  assert.match(view, /<template v-else-if="staffTab==='reviews'"><MidtermReviewPanel \/>/)
  assert.match(panel, /await runWithStepUp\(request\)/)
  assert.match(panel, /:disabled="busy \|\| reason\.trim\(\)\.length < 3" @click="returnMidterm\(sheet\)"/)
})

test('Professors submit the Midterm separately and Midterm cells lock once submitted', () => {
  assert.match(service, /submitMidterm: \(sheet, version\) => apiClient\.post\(`\/grading\/sheets\/\$\{sheet\}\/midterm\/submit`/)
  assert.match(view, /const midtermLocked=computed\(\(\)=>\['submitted','approved','published'\]\.includes\(workspace\.value\?\.sheet\?\.midterm_status\)\)/)
  assert.match(view, /!\(activePeriod\.value==='midterm'&&midtermLocked\.value\)/)
  assert.match(view, /@click="submitMidterm"/)
  const { descriptor, errors } = parse(view, { filename: 'GradingView.vue' })
  assert.deepEqual(errors, [])
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'GradingView.vue', id: 'grading-view' }).errors, [])
})

test('Students see a published Midterm grade beside subjects without final grades', () => {
  assert.match(student, /<span v-if="item\.midterm" class="pending-midterm">Midterm <strong>\{\{item\.midterm\.grade\}\}<\/strong>/)
})

test('Professors can highlight a student row by clicking it and clear it by clicking again', () => {
  assert.match(view, /function toggleRowHighlight\(event,id\)\{if\(event\.target\.closest\('input,button,select,textarea,a,label/)
  assert.match(view, /<tr v-for="\(s,i\) in roster"[^>]*:class="\{'is-row-highlighted':isRowHighlighted\(s\.enrollment_subject_id\)\}"[^>]*@click="toggleRowHighlight\(\$event,s\.enrollment_subject_id\)">/)
  assert.match(view, /'is-row-highlighted':isRowHighlighted\(result\.enrollment_subject_id\)/)
  assert.match(view, /watch\(\(\)=>workspace\.value\?\.sheet\?\.id,\(\)=>\{highlightedRows\.value=new Set\(\)\}\)/)
})

test('row highlight and Midterm helpers are real script bindings, not text inside a comment', () => {
  const { descriptor } = parse(view, { filename: 'GradingView.vue' })
  const { bindings } = compileScript(descriptor, { id: 'grading-view-bindings' })
  for (const name of ['highlightedRows', 'isRowHighlighted', 'toggleRowHighlight', 'midtermLocked', 'canSubmitMidterm', 'midtermStatusLabel', 'submitMidterm', 'classSummary', 'scaleManager', 'reloadScales']) {
    assert.ok(bindings[name], `${name} must be defined in <script setup>`)
  }
})

test('a marker bar beside both grade tables shows highlighted, error and failed rows and jumps to them', () => {
  const markers = read('../src/modules/grading/GradeRowMarkers.vue')
  const { descriptor, errors } = parse(markers, { filename: 'GradeRowMarkers.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'row-markers' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'GradeRowMarkers.vue', id: 'row-markers' }).errors, [])
  assert.match(markers, /querySelector\(`\[data-row-id="\$\{CSS\.escape\(String\(row\.id\)\)\}"\]`\)/)
  assert.match(view, /<GradeRowMarkers :rows="scoreRowMarkers" :total="roster\.length" :scroller="gradeSheetScroller" \/>/)
  assert.match(view, /<GradeRowMarkers :rows="finalRowMarkers" :total="finalGradeResults\.length" :scroller="finalTableScroller" \/>/)
  const { bindings } = compileScript(parse(view, { filename: 'GradingView.vue' }).descriptor, { id: 'grading-view-markers' })
  for (const name of ['scoreRowMarkers', 'finalRowMarkers', 'gradeSheetScroller', 'finalTableScroller', 'GradeRowMarkers']) assert.ok(bindings[name], `${name} must be defined`)
  const gradingView = parse(view, { filename: 'GradingView.vue' })
  assert.deepEqual(compileTemplate({ source: gradingView.descriptor.template.content, filename: 'GradingView.vue', id: 'grading-view-2' }).errors, [])
})

test('marker colours are set inline so the Grading page button style cannot hide them', () => {
  const markers = read('../src/modules/grading/GradeRowMarkers.vue')
  assert.match(markers, /const KIND_COLOR = \{ error: '#e0a800', failed: 'var\(--danger, #c62828\)', highlighted: 'var\(--success, #1b8a4b\)' \}/)
  assert.match(markers, /:style="\{ top: `\$\{mark\.top\}%`, background: KIND_COLOR\[mark\.kind\], border: 'none', borderRadius: '3px'/)
  assert.match(markers, /const KIND_ORDER = \['error', 'failed', 'highlighted'\]/) // a failed student shows red even when highlighted
})

test('adding, editing or removing an assessment refreshes the sheet in place, without the loading screen', () => {
  const refresh = view.match(/async function refreshWorkspace\(\)\{[^\n]*/)?.[0] || ''
  assert.ok(refresh, 'refreshWorkspace must exist')
  assert.doesNotMatch(refresh, /loading\.value=true|search\.value=''|highlightedRows/)
  for (const fn of ['addAssessment', 'toggle', 'saveWeights', 'saveFinalWeights', 'archiveAssessment']) {
    const body = view.split(/\r?\n/).find((line) => line.startsWith(`async function ${fn}(`)) || ''
    assert.match(body, /await refreshWorkspace\(\)/, `${fn} should refresh in place`)
    assert.doesNotMatch(body, /openClass\(workspace\.value\.class\)/, `${fn} should not reopen the class`)
  }
  const { bindings } = compileScript(parse(view, { filename: 'GradingView.vue' }).descriptor, { id: 'grading-view-refresh' })
  assert.ok(bindings.refreshWorkspace)
})

test('the Tools menu sets what a score of 0 means: Failed (default), INC or Normal, saved quietly', () => {
  assert.match(service, /zeroPolicy: \(sheet, zero_score_policy, version\) => apiClient\.put\(`\/grading\/sheets\/\$\{sheet\}\/zero-policy`, \{ zero_score_policy, version \}\)/)
  // One Tools item; hovering it opens a side panel with the three choices.
  assert.match(view, /<div class="grade-zero-policy-menu"[^>]*@mouseenter="zeroPolicyFlyout=true" @mouseleave="zeroPolicyFlyout=false"/)
  assert.match(view, /<strong>When a score is 0<\/strong>/)
  assert.match(view, /<div v-show="zeroPolicyFlyout" class="grade-zero-policy" role="radiogroup"/)
  assert.doesNotMatch(view, /id="zero-policy-heading"/)
  assert.match(view, /<button v-for="option in zeroPolicyOptions"[^>]*role="radio" :aria-checked="currentZeroPolicy===option\.value"[^>]*:disabled="!canChangeZeroPolicy" @click="setZeroPolicy\(option\.value\)">/)
  assert.match(view, /const zeroPolicyOptions=\[\{value:'failed',label:'Failed'[^\]]*\{value:'inc',label:'INC'[^\]]*\{value:'normal',label:'Normal number'/)
  assert.match(view, /const canChangeZeroPolicy=computed\(\(\)=>[^\n]*\['draft','returned'\]\.includes\(workspace\.value\?\.sheet\?\.status\)&&!midtermLocked\.value\)/)
  assert.match(view, /await gradingService\.zeroPolicy\(sheet\.id,policy,sheet\.version\);await refreshWorkspace\(\)/)
  assert.match(view, /<small v-if="periodPreviewFor\(s\)\.failed" class="grade-zero-failed"/)
  const { descriptor } = parse(view, { filename: 'GradingView.vue' })
  const { bindings } = compileScript(descriptor, { id: 'grading-view-zero' })
  for (const name of ['zeroPolicyOptions', 'currentZeroPolicy', 'canChangeZeroPolicy', 'setZeroPolicy', 'zeroPolicyFlyout']) assert.ok(bindings[name], name)
})

test('website and Android professors can submit the Midterm, not only the desktop app', () => {
  // Professors use the website or Android, so the Midterm button must not sit only in the desktop-only readiness bar.
  assert.match(view, /<section v-if="isWebsitePresentation&&\(midtermStatusLabel\|\|canSubmitMidterm\)" class="grade-entry-midterm"/)
  const bar = view.slice(view.indexOf('class="grade-entry-midterm"'), view.indexOf('</section>', view.indexOf('class="grade-entry-midterm"')))
  // Disabled (with the reason shown) while the server would refuse, or while unsaved edits would be lost.
  assert.match(bar, /<button v-if="canSubmitMidterm" type="button" class="grading-button primary" :disabled="saving\|\|Boolean\(midtermWindowNote\)\|\|Boolean\(dirtyScoreCount\)\|\|recoveryPending\|\|editingColumns\|\|Boolean\(midtermMissingNote\)" @click="submitMidterm">/)
  assert.match(bar, /\{\{midtermWindowNote\}\}/)
  // The click itself also refuses unsaved score edits: the Midterm is sent from saved scores.
  assert.match(view, /async function submitMidterm\(\)\{if\(!workspace\.value\)return;if\(editingColumns\.value\)\{[^}]*\}if\(recoveryPending\.value\)\{[^}]*\}if\(dirtyScoreCount\.value\)\{error\.value='Save or discard pending score changes before submitting the Midterm/)
  assert.match(bar, /\{\{midtermStatusLabel\}\}/)
})
