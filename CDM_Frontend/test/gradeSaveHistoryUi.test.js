import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('Professor grade entry has audited save history without the live-preview banner', async () => {
  const [view, service, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/gradingService.js'),
    read('src/modules/grading/grading.css'),
  ])

  assert.doesNotMatch(view, /Live preview · results update as you type/)
  assert.match(view, /<details class="grade-save-history">/)
  assert.match(view, /restoreSavedScores\(entry\)/)
  assert.match(view, /dirtyScoreCount\|\|editingColumns\|\|recoveryPending/)
  assert.match(service, /score-history/)
  assert.match(view, /<Transition name="criteria-drop">/)
  assert.doesNotMatch(view, /criteriaPanel\.value\?\.scrollIntoView/)
  assert.doesNotMatch(view, /is-criteria-collapsed/)
  assert.match(view, /focus\(\{preventScroll:true\}\)/)
  assert.match(css, /\.criteria-drop-enter-from/)
  assert.match(css, /clip-path: inset\(0 0 100% 0\)/)
  assert.doesNotMatch(css, /grading-criteria-reveal/)
  assert.match(css, /prefers-reduced-motion: reduce/)
})

test('Draft recovery, save history, and tools align as icon controls in the toolbar', async () => {
  const [view, css] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
  ])

  assert.match(view, /class="grade-sheet-utilities"/)
  assert.match(view, /grade-excel-action"[\s\S]*class="grade-sheet-utilities"[\s\S]*class="grade-entry-tools-menu"/)
  assert.match(view, /class="grade-recovery-option" :data-active="recoveryEnabled"/)
  assert.match(view, /:checked="recoveryEnabled" :aria-label=/)
  assert.match(view, /aria-describedby="grade-recovery-help" @change="toggleRecovery"/)
  assert.match(view, /class="grade-recovery-check"/)
  assert.match(view, /class="grade-history-count" aria-hidden="true">{{scoreSaveHistory\.entries\.length}}/)
  assert.match(view, /aria-describedby="grade-history-help"/)
  assert.match(view, /class="grading-button secondary grade-more-tools" aria-label="More grade sheet tools" aria-describedby="grade-tools-help"/)
  assert.match(view, /id="grade-tools-help" class="grade-utility-tooltip"/)
  assert.doesNotMatch(view, /<span>Tools<\/span>|grade-tools-caret/)
  assert.match(view, /class="grade-utility-tooltip" role="tooltip"/)
  assert.doesNotMatch(view, /On for this account/)
  assert.match(css, /\.grade-utility-button:hover \.grade-utility-tooltip/)
  assert.match(css, /\.grade-utility-button:focus-within \.grade-utility-tooltip/)
  assert.match(css, /\.grade-more-tools:hover \.grade-utility-tooltip/)
  assert.match(css, /\.grade-utility-tooltip \{[^}]*white-space: normal;/)
  assert.match(css, /\.grade-sheet-utilities \{[^}]*align-items: center;[^}]*margin-left: auto;/)
  assert.match(css, /\.grade-save-history-content \{[^}]*position: absolute;/)
})

test('recovered drafts open above the save bar without covering the top navigation', async () => {
  const [view, css, topbar] = await Promise.all([
    read('src/modules/grading/GradingView.vue'),
    read('src/modules/grading/grading.css'),
    read('src/components/website/WebsiteTopbar.vue'),
  ])

  assert.match(view, /<details v-if="recoveryCandidate" class="grade-recovery-review">/)
  assert.match(view, /class="grade-recovery-found grade-recovery-review-content"/)
  assert.doesNotMatch(view, /<section v-if="recoveryCandidate" class="grade-recovery-found"/)
  assert.match(css, /\.grade-recovery-review \.grade-recovery-review-content \{[^}]*position: absolute;/)
  assert.match(css, /\.website-professor-grading \.grade-sheet-toolbar \{[^}]*position: relative;[^}]*z-index: 25;/)
  assert.match(css, /\.website-professor-grading \.grade-entry-sheet \.grade-sheet-savebar \{[^}]*z-index: 20;/)
  assert.match(topbar, /\.website-topbar \{[^}]*z-index: 30;/)
})
