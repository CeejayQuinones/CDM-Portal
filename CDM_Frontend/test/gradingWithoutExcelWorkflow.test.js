import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'

const read = path => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8')

test('grading retains score entry and PDF download without the Excel workflow', () => {
  const view = read('src/modules/grading/GradingView.vue')
  const service = read('src/modules/grading/gradingService.js')
  const css = read('src/modules/grading/grading.css')

  assert.match(view, /Add Assessment/)
  assert.match(view, /saveAllScores/)
  assert.match(view, /downloadPdf/)
  assert.match(service, /exportPdf:/)
  assert.doesNotMatch(view, /Edit in Excel|excel-workflow|workbookPreview|exportWorkbook|applyWorkbook/)
  assert.doesNotMatch(service, /exportWorkbook|previewWorkbook|applyWorkbook/)
  assert.doesNotMatch(css, /grade-excel-action|workbook-workflow/)
})
