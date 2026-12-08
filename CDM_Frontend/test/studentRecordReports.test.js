import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const view = read('../src/modules/student-management/StudentRecordReportsView.vue')
const access = read('../src/config/accessControl.js')
const router = read('../src/router/index.js')

test('Student Record Reports navigation and route are restricted to Registrar and Admin', () => {
  assert.match(access, /'student-record-reports': \[ROLES\.REGISTRAR_STAFF, ROLES\.ADMIN\]/)
  assert.match(access, /label: 'Reports',[\s\S]*path: '\/student-management\/reports'/)
  assert.match(router, /name: 'student-record-reports'/)
  assert.match(router, /roles: ROUTE_ROLES\['student-record-reports'\]/)
})

test('report workspace provides selector, filters, summary, export, and print actions', () => {
  for (const report of ['Student Master List', 'Student Academic Summary', 'Physical Records Status', 'Student Record Activity Summary']) {
    assert.match(view, new RegExp(report))
  }
  for (const state of ['Loading report...', 'No records match the selected filters.', 'Unable to load report.', 'Retry']) {
    assert.match(view, new RegExp(state.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
  }
  assert.match(view, /apiClient\.get\(`\/student-record-reports\/\$\{reportType\.value\}`/)
  assert.match(view, /responseType: 'blob'/)
  assert.match(view, /class="export-menu"/)
  assert.match(view, />Export<\/summary>/)
  assert.match(view, /'Preparing CSV…' : 'CSV'/)
  assert.match(view, /'Preparing Excel…' : 'Excel'/)
  assert.match(view, /'Preparing PDF…' : 'PDF'/)
  assert.match(view, /export\/\$\{format\}/)
  assert.match(view, /exporting === 'excel'/)
  assert.match(view, /exporting === 'pdf'/)
  assert.match(view, /window\.print\(\)/)
  assert.match(view, /summaryCards/)
  assert.match(view, /resetFilters/)
})

test('print, dark theme, and responsive rules keep reports usable in Electron sizes', () => {
  assert.match(view, /@media print/)
  assert.match(view, /\.no-print\{display:none!important\}/)
  assert.match(view, /Colegio de Montalban/)
  assert.match(view, /Registrar Office/)
  assert.match(view, /var\(--bg-surface/)
  assert.match(view, /overflow:auto/)
  assert.match(view, /@media\(max-width:1180px\)/)
  assert.match(view, /@media\(max-width:700px\)/)
  assert.match(view, /More filters/)
})

test('Document Request Summary has its own filters, columns, and labelled bar lists', () => {
  assert.match(view, /'document-requests'/)
  assert.match(view, /Document Request Summary/)
  assert.match(view, /v-model="filters\.request_status"/)
  assert.match(view, /v-model="filters\.document_type_id"/)
  assert.match(view, /<label v-if="!usesDates"><span>Academic year<\/span>/)
  assert.match(view, /<th>Days to release<\/th>/)
  assert.match(view, /aria-label="Document request trends"/)
  // Every bar also shows its value as text, so nothing relies on bar length alone.
  assert.match(view, /<strong>\{\{ month\.total \}\}<\/strong>/)
  assert.match(view, /<strong>\{\{ item\.total \}\}<\/strong>/)
  assert.match(view, /completed: 'Released'/)
})
