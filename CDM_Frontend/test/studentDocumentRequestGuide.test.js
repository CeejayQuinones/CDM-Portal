import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

import {
  STUDENT_DOCUMENT_REQUEST_TOUR_EVENT,
  documentRequestGuideInstructions,
  documentRequestGuideSteps,
} from '../src/modules/document-request/studentDocumentRequestGuide.js'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('document request tour covers the entire form without submitting it', async () => {
  const view = await read('src/modules/document-request/StudentDocumentRequestView.vue')
  const guide = await read('src/components/HowToUseGuide.vue')
  const buddy = await read('src/components/CDMBuddy.vue')

  assert.equal(STUDENT_DOCUMENT_REQUEST_TOUR_EVENT, 'cdm:student-document-request-tour')
  assert.ok(documentRequestGuideInstructions.length >= 5)
  assert.ok(documentRequestGuideSteps.length >= 8)
  for (const selector of [
    '.request-composer-header', '.request-composer-progress', '.request-catalog',
    '.request-catalog-note', '.request-purpose-panel', '.student-request-cart',
    '.request-composer-footer',
  ]) {
    assert.ok(documentRequestGuideSteps.some(step => step.selector === selector), `missing ${selector}`)
    assert.ok(view.includes(`class="${selector.slice(1)}`) || view.includes(` ${selector.slice(1)}`), `unmatched ${selector}`)
  }
  assert.match(documentRequestGuideSteps.at(-1).description, /My Requests/)
  assert.match(view, /:before-start="prepareRequestTour"/)
  assert.match(view, /:start-event="STUDENT_DOCUMENT_REQUEST_TOUR_EVENT"/)
  assert.match(guide, /await props\.beforeStart\?\.\(\)/)
  assert.match(buddy, /window\.dispatchEvent\(new Event\(STUDENT_DOCUMENT_REQUEST_TOUR_EVENT\)\)/)
})
