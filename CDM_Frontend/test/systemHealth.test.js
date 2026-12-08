import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'
import { currentRoutePath, reportFor, reportKey, shouldReport } from '../src/utils/errorReportRules.js'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')

test('API failures, cancelled requests and browser noise are not reported', () => {
  assert.equal(shouldReport({ isAxiosError: true, message: 'Request failed with status code 500' }), false)
  assert.equal(shouldReport({ response: { status: 422 }, message: 'x' }), false)
  assert.equal(shouldReport({ name: 'CanceledError', message: 'canceled' }), false)
  assert.equal(shouldReport(new Error('ResizeObserver loop completed with undelivered notifications.')), false)
  assert.equal(shouldReport('Script error.'), false)
  assert.equal(shouldReport(null), false)
  assert.equal(shouldReport(new TypeError("Cannot read properties of undefined (reading 'name')")), true)
})

test('reports carry the page route without its query', () => {
  assert.equal(currentRoutePath({ hash: '#/document-requests?status=approved', pathname: '/' }), '/document-requests')
  assert.equal(currentRoutePath({ hash: '', pathname: '/index.html' }), '/index.html')
  const error = new TypeError('boom')
  const report = reportFor(error, { hash: '#/enrollment', pathname: '/' }, '0.1.0')
  assert.equal(report.name, 'TypeError')
  assert.equal(report.message, 'boom')
  assert.equal(report.path, '/enrollment')
  assert.equal(report.app_version, '0.1.0')
  assert.match(report.stack, /TypeError: boom/)
  assert.equal(reportFor('plain text', { hash: '#/x' }).message, 'plain text')
  assert.equal(reportKey(report), reportKey(reportFor(error, { hash: '#/other' })))
})

test('every app installs the reporter, which stays off locally and in the demo', () => {
  assert.match(read('../src/main.js'), /installErrorReporting\(app\)/)
  const service = read('../src/services/errorReporting.js')
  assert.match(service, /import\.meta\.env\?\.DEV/)
  assert.match(service, /apiClient\.post\('\/client-errors'/)
  assert.match(service, /MAX_REPORTS_PER_PAGE_LOAD/)
})

test('System health is an Admin-only Desktop page', () => {
  const access = read('../src/config/accessControl.js')
  assert.match(access, /'system-health': \[ROLES\.ADMIN\]/)
  assert.match(access, /name: 'system-health',\s+label: 'System Health',\s+path: '\/admin\/system-health'/)
  assert.match(read('../src/router/index.js'), /path: 'admin\/system-health', name: 'system-health', component: AdminSystemHealthView, meta: \{ title: 'System Health', roles: ROUTE_ROLES\['system-health'\], platforms: \['desktop'\] \}/)
  const view = read('../src/modules/dashboard/AdminSystemHealthView.vue')
  const { descriptor, errors } = parse(view, { filename: 'AdminSystemHealthView.vue' })
  assert.deepEqual(errors, [])
  const script = compileScript(descriptor, { id: 'system-health' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'AdminSystemHealthView.vue', id: 'system-health', compilerOptions: { bindingMetadata: script.bindings } }).errors, [])
  assert.match(view, /apiClient\.get\('\/admin\/system-health\/errors'/)
  assert.match(view, /\/admin\/system-health\/errors\/\$\{item\.id\}\/\$\{resolved \? 'resolve' : 'reopen'\}/)
})
