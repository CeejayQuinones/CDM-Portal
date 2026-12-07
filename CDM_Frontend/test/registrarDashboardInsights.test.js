import assert from 'node:assert/strict'
import test from 'node:test'
import { QUEUES, focusSentence, formatSlot, groupQueues, waitText } from '../src/modules/registrar-dashboard/registrarDashboardPresentation.js'

const NOW = Date.parse('2026-12-07T10:00:00Z')

test('queues are grouped by area, empty ones collapse into one "clear" line, and every queue links somewhere', () => {
  const areas = groupQueues([
    { key: 'document_requests_to_review', area: 'documents', count: 12, overdue: 4, oldest_at: '2026-11-30T10:00:00Z' },
    { key: 'document_requests_in_process', area: 'documents', count: 0 },
    { key: 'grade_sheets_to_review', area: 'grading', count: 0 },
    { key: 'grades_to_release', area: 'grading', count: 0 },
    { key: 'unknown_queue', area: 'grading', count: 9 },
  ])
  assert.deepEqual(areas.map((area) => area.key), ['documents', 'grading'])
  assert.equal(areas[0].open.length, 1)
  assert.equal(areas[0].total, 12)
  assert.deepEqual(areas[0].clear, ['Approved, being prepared'])
  assert.equal(areas[1].total, 0, 'unknown queues are ignored')
  for (const queue of Object.values(QUEUES)) assert.ok(queue.to?.name && queue.label && queue.hint)
  assert.deepEqual(QUEUES.grade_sheets_to_review.to, { name: 'grading', query: { view: 'reviews' } })
})

test('waiting time and overdue counts are spelled out', () => {
  assert.equal(waitText({ count: 12, overdue: 4, oldest_at: '2026-11-30T10:00:00Z' }, NOW), 'oldest waiting 7 days · 4 past 3 days')
  assert.equal(waitText({ count: 1, overdue: 0, oldest_at: '2026-12-07T08:00:00Z' }, NOW), 'oldest from today')
  assert.equal(waitText({ count: 0, oldest_at: null }, NOW), '')
  assert.equal(formatSlot('13:30'), '1:30 PM')
  assert.equal(formatSlot(null), 'Time not set', 'midnight placeholders never show as 12:00 AM')
})

test('the header sentence says what matters most, from real counts only', () => {
  assert.equal(focusSentence({
    agenda: { students: 3, done: 1, items: [{ kind: 'appointment' }, { kind: 'visit' }] },
    queues: [{ key: 'document_requests_to_review', overdue: 8998 }],
    tomorrow: { not_ready: 2 },
  }), '2 students still to serve at the counter today, 1 account visit today, 8,998 document requests past the 3-day review target, 2 documents for tomorrow not approved yet.')
  assert.match(focusSentence({ agenda: { items: [] }, queues: [], tomorrow: {} }), /^Nothing urgent/)
})
