import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import test from 'node:test'
import { EXPORT_FORMATS, downloadHistoryExport, exportErrorMessage, filenameFrom } from '../src/services/historyExport.js'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')

test('every desktop history screen offers PDF, Excel and CSV through the shared Export menu', () => {
  assert.deepEqual(EXPORT_FORMATS.map(format => format.value), ['pdf', 'xlsx', 'csv'])
  const screens = {
    '../src/modules/document-request/RegistrarDocumentRequestHistoryView.vue': '/registrar/document-requests/history/export',
    '../src/modules/admission/AdmissionRegistrarView.vue': '/admission/registrar/history/export',
    '../src/modules/student-management/DocumentSubmissionsView.vue': '/registrar/document-submissions/export',
    '../src/modules/student-management/StudentAcademicHistory.vue': '/students/${studentId}/history/export',
    '../src/modules/grading/StudentGradeHistoryView.vue': '/grading/staff/students/${selectedStudent.id}/export',
  }
  for (const [path, endpoint] of Object.entries(screens)) {
    const source = read(path)
    assert.match(source, /import HistoryExportMenu from '\.\.\/\.\.\/components\/HistoryExportMenu\.vue'/, path)
    assert.ok(source.includes(endpoint), `${path} exports from ${endpoint}`)
  }
  // The old CSV-only grade buttons are gone.
  assert.doesNotMatch(read('../src/modules/grading/StudentGradeHistoryView.vue'), /Export CSV/)
  assert.doesNotMatch(read('../src/modules/student-management/StudentAcademicHistory.vue'), /Export CSV/)
})

test('exports send the screen filters without paging', () => {
  const requests = read('../src/modules/document-request/RegistrarDocumentRequestHistoryView.vue')
  const exportParams = requests.slice(requests.indexOf('const exportParams'), requests.indexOf('async function refresh'))
  assert.match(exportParams, /request_status/)
  assert.match(exportParams, /search/)
  assert.doesNotMatch(exportParams, /page/)
  const submissions = read('../src/modules/student-management/DocumentSubmissionsView.vue')
  assert.match(submissions, /const exportParams = \(\) => Object\.fromEntries\(Object\.entries\(\{ \.\.\.filters \}\)/)
})

test('the export menu is keyboard friendly and reports progress and errors', () => {
  const menu = read('../src/components/HistoryExportMenu.vue')
  assert.match(menu, /aria-haspopup="menu"/)
  assert.match(menu, /role="menuitem"/)
  assert.match(menu, /ArrowDown/)
  assert.match(menu, /Escape/)
  assert.match(menu, /role="alert"/)
  assert.match(menu, /role="status"/)
  assert.match(menu, /includes the first/)
})

test('file names come from the server and fall back by format', () => {
  assert.equal(filenameFrom('attachment; filename="admission-history-20261206-101500.pdf"'), 'admission-history-20261206-101500.pdf')
  assert.equal(filenameFrom("attachment; filename*=UTF-8''grade%20summary.xlsx"), 'grade summary.xlsx')
  assert.equal(filenameFrom(undefined), '')
})

test('a download asks for a blob with the chosen format and a long timeout, then saves it', async () => {
  let request
  let saved
  const client = {
    get: async (url, options) => {
      request = { url, options }
      return { data: 'file-bytes', headers: { 'content-disposition': 'attachment; filename="document-submissions-1.xlsx"', 'x-export-truncated': '20000' } }
    },
  }
  const result = await downloadHistoryExport('/registrar/document-submissions/export', 'xlsx', { state: 'pending' }, {
    client,
    save: (blob, name) => { saved = { blob, name } },
  })
  assert.equal(request.url, '/registrar/document-submissions/export')
  assert.deepEqual(request.options.params, { state: 'pending', format: 'xlsx' })
  assert.equal(request.options.responseType, 'blob')
  assert.ok(request.options.timeout >= 120_000)
  assert.deepEqual(saved, { blob: 'file-bytes', name: 'document-submissions-1.xlsx' })
  assert.deepEqual(result, { filename: 'document-submissions-1.xlsx', truncatedAt: 20000 })
})

test('server error messages are read out of blob replies', async () => {
  const blob = new Blob([JSON.stringify({ message: 'The selected format is invalid.' })], { type: 'application/json' })
  assert.equal(await exportErrorMessage({ response: { data: blob } }), 'The selected format is invalid.')
  assert.equal(await exportErrorMessage({ code: 'ECONNABORTED' }), 'The export took too long. Narrow the filters and try again.')
  assert.equal(await exportErrorMessage({}), 'The file could not be prepared. Please try again.')
})
