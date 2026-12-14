import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const view = read('../src/modules/grading/GradingView.vue')
const service = read('../src/modules/grading/gradingService.js')
const student = read('../src/modules/grading/StudentGradesView.vue')

test('the Registrar reviews Midterm and Final grades together: no separate Midterm review panel', () => {
  assert.doesNotMatch(view, /MidtermReviewPanel/)
  assert.match(view, /<template v-else-if="staffTab==='reviews'"><section class="grading-summary registrar-review-summary">/)
  for (const call of ['submitMidterm', 'midterms:', 'reviewMidterm', 'publishMidterm']) assert.doesNotMatch(service, new RegExp(call))
})

test('Professors send Midterm and Final grades together with one button, and nothing locks the Midterm on its own', () => {
  for (const name of ['midtermLocked', 'canSubmitMidterm', 'submitMidterm', 'midtermStatusLabel', 'midtermMissingNote', 'midtermWindowNote']) assert.doesNotMatch(view, new RegExp(`\\b${name}\\b`), name)
  assert.match(view, /@click="submitSheet">\{\{workspace\.sheet\.status==='returned'\?'Resubmit Grades':'Submit to Registrar'\}\}<\/button>/)
  assert.match(view, /<strong>Midterm &amp; Final grades<\/strong>/)
  assert.match(view, /Submit'\} the Midterm and Final grades to the Registrar together\?/)
  assert.match(view, /const editable=computed\(\(\)=>!saving\.value&&\['draft','returned'\]\.includes\(workspace\.value\?\.sheet\?\.status\)&&\(/)
  const { descriptor, errors } = parse(view, { filename: 'GradingView.vue' })
  assert.deepEqual(errors, [])
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'GradingView.vue', id: 'grading-view' }).errors, [])
})

test('the Registrar sets one submission deadline for both periods', () => {
  assert.doesNotMatch(view, /<span>Midterm deadline<\/span>/)
  assert.match(view, /<span>Submission deadline<\/span><input v-model="periodForm\.finals_deadline"/)
  assert.match(view, /midterm_deadline:apiDate\(periodForm\.value\.finals_deadline\)/)
})

test('Students see a published Midterm grade beside subjects without final grades', () => {
  assert.match(student, /<span v-if="item\.midterm" class="pending-midterm">Midterm <strong>\{\{item\.midterm\.grade\}\}<\/strong>/)
})

test('Professors can highlight a student row by clicking it and clear it by clicking again', () => {
  assert.match(view, /function toggleRowHighlight\(event,id\)\{if\(event\.target\.closest\('\.grade-score-cell,input,button,select,textarea,a,label/)
  assert.match(view, /<tr v-for="\(s,i\) in roster"[^>]*:class="\{'is-row-highlighted':isRowHighlighted\(s\.enrollment_subject_id\)\}"[^>]*@click="toggleRowHighlight\(\$event,s\.enrollment_subject_id\)">/)
  assert.match(view, /'is-row-highlighted':isRowHighlighted\(result\.enrollment_subject_id\)/)
  assert.match(view, /watch\(\(\)=>workspace\.value\?\.sheet\?\.id,\(\)=>\{highlightedRows\.value=new Set\(\)\}\)/)
})

test('row highlight and submission helpers are real script bindings, not text inside a comment', () => {
  const { descriptor } = parse(view, { filename: 'GradingView.vue' })
  const { bindings } = compileScript(descriptor, { id: 'grading-view-bindings' })
  for (const name of ['highlightedRows', 'isRowHighlighted', 'toggleRowHighlight', 'submitSheet', 'finalStatusLabel', 'finalBlockNote', 'classSummary', 'scaleManager', 'reloadScales']) {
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
  assert.match(markers, /target\.scrollIntoView\(\{/)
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
  for (const fn of ['addAssessment', 'toggle', 'saveWeights', 'archiveAssessment']) {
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
  assert.match(view, /const canChangeZeroPolicy=computed\(\(\)=>[^\n]*\['draft','returned'\]\.includes\(workspace\.value\?\.sheet\?\.status\)\)/)
  assert.match(view, /<small v-if="!\['draft','returned'\]\.includes\(workspace\.sheet\?\.status\)" class="grade-zero-policy-note">Locked after the grades are submitted\.<\/small>/)
  assert.match(view, /await gradingService\.zeroPolicy\(sheet\.id,policy,sheet\.version\);await refreshWorkspace\(\)/)
  assert.match(view, /<small v-if="periodPreviewFor\(s\)\.failed" class="grade-zero-failed"/)
  const { descriptor } = parse(view, { filename: 'GradingView.vue' })
  const { bindings } = compileScript(descriptor, { id: 'grading-view-zero' })
  for (const name of ['zeroPolicyOptions', 'currentZeroPolicy', 'canChangeZeroPolicy', 'setZeroPolicy', 'zeroPolicyFlyout']) assert.ok(bindings[name], name)
})

test('website and Android professors submit from Grade Entry, not only the desktop app', () => {
  // Professors use the website or Android, so the submit bar must not sit only in the desktop-only readiness bar.
  assert.match(view, /<section v-if="isWebsitePresentation" class="grade-entry-midterm grade-entry-final-submit" aria-label="Submit grades to the Registrar">/)
  const start = view.indexOf('class="grade-entry-midterm grade-entry-final-submit"')
  const bar = view.slice(start, view.indexOf('</section>', start))
  // Disabled (with the reason shown) while the server would refuse, or while unsaved edits would be lost.
  assert.match(bar, /:disabled="saving\|\|!canSubmit\|\|Boolean\(finalBlockNote\)" @click="submitSheet"/)
  assert.match(bar, /\{\{finalBlockNote\}\}/)
  assert.match(bar, /\{\{finalStatusLabel\}\}/)
  // The click itself also refuses unsaved score edits: grades are sent from saved scores.
  assert.match(view, /async function submitSheet\(\)\{if\(!workspace\.value\|\|saving\.value\)return;if\(editingColumns\.value\)\{[^}]*\}if\(recoveryPending\.value\)\{[^}]*\}if\(dirtyScoreCount\.value\)\{error\.value='Save or discard pending score changes before submitting\. Grades are sent from saved scores\.'/)
  // Only one desktop button too.
  assert.match(view, /\{\{workspace\.sheet\.status==='returned'\?'Resubmit Grades':'Submit to Registrar'\}\}<\/button><\/div><\/section>/)
})

test('Grade Submission shows one combined row per class, and an older separate Midterm only as history', async () => {
  const { submissionTracks, submissionBucket } = await import('../src/modules/grading/gradeSubmissionList.js')
  const combined = { midterm: { status: null }, final: { status: 'submitted', submitted_at: '2026-12-10T08:00:00Z' } }
  assert.deepEqual(submissionTracks(combined).map((track) => [track.title, track.label]), [['Midterm & Final grades', 'Waiting for review']])
  assert.equal(submissionBucket(combined), 'waiting')
  // A Midterm sent on its own before the change stays listed, but the combined submission decides the filter.
  const older = { midterm: { status: 'returned', submitted_at: '2026-12-01T08:00:00Z', return_reason: 'Recheck' }, final: { status: 'approved', submitted_at: '2026-12-10T08:00:00Z' } }
  assert.deepEqual(submissionTracks(older).map((track) => track.title), ['Midterm & Final grades', 'Earlier Midterm (sent on its own)'])
  assert.equal(submissionBucket(older), 'approved')
  assert.equal(submissionBucket({ midterm: { status: 'returned', submitted_at: 'x' }, final: { status: 'draft' } }), 'rejected')
})

test('an older Midterm still waiting is not counted as waiting, and tells the professor to send it with the Final grades', async () => {
  const { submissionTracks, submissionBucket } = await import('../src/modules/grading/gradeSubmissionList.js')
  const row = { midterm: { status: 'submitted', submitted_at: '2026-12-07T08:00:00Z' }, final: { status: 'draft' } }
  const earlier = submissionTracks(row)[1]
  assert.equal(earlier.label, 'Not reviewed')
  assert.match(earlier.note, /together with the Final grades/)
  assert.equal(submissionBucket(row), 'not-sent')
  assert.equal(submissionBucket({ ...row, final: { status: 'submitted', submitted_at: 'x' } }), 'waiting')
})

test('the Final Grade tab follows the Finals window, and phone toolbars wrap so actions never overlap', async () => {
  const { readFileSync } = await import('node:fs')
  const view = readFileSync(new URL('../src/modules/grading/GradingView.vue', import.meta.url), 'utf8')
  assert.match(view, /activePeriod\.value==='final'\?'finals':activePeriod\.value/)
  const css = readFileSync(new URL('../src/modules/grading/grading.css', import.meta.url), 'utf8')
  const phone = css.slice(css.indexOf('@media (max-width: 620px)'))
  assert.match(phone, /grade-command-strip \{ flex-wrap: wrap;/)
  assert.match(phone, /\.grade-excel-action \{ flex: 1 1 calc\(50% - 1px\)/)
  assert.doesNotMatch(phone, /\.grade-sheet-toolbar \.grade-pdf-action/)
})
