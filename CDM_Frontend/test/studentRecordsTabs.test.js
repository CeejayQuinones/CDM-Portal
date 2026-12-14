import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate, compileStyle } from '@vue/compiler-sfc'
import { NAVIGATION_ITEMS, ROLES } from '../src/config/accessControl.js'
import { WORKSPACE_TAB_GROUPS } from '../src/config/workspaceTabs.js'
import { STUDENT_RECORD_TABS, studentRecordTabs, studentRecordsPageTab } from '../src/modules/student-management/studentRecordsTabs.js'
import { registrarOperationTabs } from '../src/modules/registrar-operations/registrarOperationsTabs.js'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')
const records = read('../src/modules/student-management/StudentRecordsView.vue')
const tabBar = read('../src/components/desktop/WorkspaceTabs.vue')
const shell = read('../src/layouts/DesktopAppShell.vue')
const historical = read('../src/modules/student-management/HistoricalGradesPanel.vue')
const router = read('../src/router/index.js')

test('Student Records tabs hold only the tasks inside the page, Overview first', () => {
  assert.deepEqual(studentRecordTabs(ROLES.REGISTRAR_STAFF).map((tab) => tab.label), ['Overview', 'Students', 'Previous Grades'])
  assert.deepEqual(STUDENT_RECORD_TABS[0].to, { name: 'student-management' })
  assert.deepEqual(STUDENT_RECORD_TABS.find((tab) => tab.key === 'students').to, { name: 'student-management', query: { tab: 'students' } })
  // The shell's tab group mirrors the page's own tabs; files and reports sit in their own group.
  const group = WORKSPACE_TAB_GROUPS.find((item) => item.key === 'student-records')
  assert.deepEqual(group.tabs.map((tab) => tab.key), STUDENT_RECORD_TABS.map((tab) => tab.key))
  for (const sidebarPage of ['document-submissions', 'physical-records', 'student-roster-import', 'student-record-reports']) {
    assert.ok(!group.tabs.some((tab) => tab.routes.includes(sidebarPage)), sidebarPage)
  }
  assert.doesNotMatch(records, /<StudentRecordsTabs|<WorkspaceTabs/)
  assert.doesNotMatch(records, /setWorkspaceTabCounts/)
})

test('Admins only see the Student Records tabs their routes allow', () => {
  assert.deepEqual(studentRecordTabs(ROLES.ADMIN).map((tab) => tab.key), ['overview', 'students'])
  assert.deepEqual(studentRecordTabs(ROLES.STUDENT), [])
})

test('Registrar Operations is its own last module after Students with role-specific tabs', () => {
  const recordsMenu = NAVIGATION_ITEMS.find((item) => item.name === 'student-management-menu')
  const operations = NAVIGATION_ITEMS.find((item) => item.name === 'registrar-operations')
  assert.equal(recordsMenu.children[0].name, 'student-management')
  assert.ok(!recordsMenu.children.some((item) => item.name === 'registrar-operations'))
  assert.equal(NAVIGATION_ITEMS.indexOf(operations), NAVIGATION_ITEMS.indexOf(recordsMenu) + 1)
  assert.equal(NAVIGATION_ITEMS[NAVIGATION_ITEMS.indexOf(operations) + 1].name, 'settings')
  assert.equal(operations.icon, 'RO')
  assert.equal(operations.path, '/registrar/requirements')
  assert.deepEqual(operations.activeRoutes, [
    'registrar-requirements', 'registrar-account-visits', 'professor-management',
    'registrar-management', 'campus-notices', 'registrar-logs',
  ])
  assert.deepEqual(registrarOperationTabs(ROLES.ADMIN, 'desktop').map((item) => item.name), [
    'registrar-requirements', 'registrar-management', 'campus-notices',
  ])
  assert.deepEqual(registrarOperationTabs(ROLES.REGISTRAR_STAFF, 'web').map((item) => item.name), [
    'registrar-requirements', 'registrar-account-visits', 'professor-management', 'campus-notices',
  ])
  assert.deepEqual(registrarOperationTabs(ROLES.REGISTRAR_STAFF, 'desktop').map((item) => item.name), [
    'registrar-requirements', 'registrar-account-visits', 'professor-management', 'campus-notices', 'registrar-logs',
  ])
  for (const filename of ['RegistrarOperationsView.vue', 'RegistrarRequirementsView.vue', 'RegistrarAccountVisitsView.vue']) {
    const source = read(`../src/modules/registrar-operations/${filename}`)
    const { descriptor, errors } = parse(source, { filename })
    assert.deepEqual(errors, [])
    compileScript(descriptor, { id: filename })
    assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename, id: filename }).errors, [])
  }
  const operationsView = read('../src/modules/registrar-operations/RegistrarOperationsView.vue')
  assert.match(operationsView, /<WorkspaceTabs v-if="clientPlatform !== 'desktop'" :tabs="tabs" :active="activeTab"/)
  assert.doesNotMatch(operationsView, /class="registrar-tabs"/)
  assert.match(operationsView, /:is="activeView"/)
  const operationsGroup = WORKSPACE_TAB_GROUPS.find((item) => item.key === 'registrar-operations')
  assert.deepEqual(operationsGroup.tabs.map((tab) => tab.routes[0]), operations.activeRoutes)
  for (const name of operations.activeRoutes) assert.match(router, new RegExp(`name: '${name}', component: RegistrarOperationsView|name: '${name}',\\s*component: RegistrarOperationsView`))
  assert.match(router, /to\.query\.tab === 'requirements'[^\n]*name: 'registrar-requirements'/)
  assert.match(router, /to\.query\.tab === 'visits'[^\n]*name: 'registrar-account-visits'/)
})

test('an unknown or forbidden ?tab= falls back to the Overview', () => {
  assert.equal(studentRecordsPageTab(undefined, ROLES.REGISTRAR_STAFF), 'overview')
  assert.equal(studentRecordsPageTab('students', ROLES.REGISTRAR_STAFF), 'students')
  assert.equal(studentRecordsPageTab('grades', ROLES.REGISTRAR_STAFF), 'grades')
  assert.equal(studentRecordsPageTab('visits', ROLES.ADMIN), 'overview')
  assert.equal(studentRecordsPageTab('physical', ROLES.REGISTRAR_STAFF), 'overview')
  assert.equal(studentRecordsPageTab('nonsense', ROLES.REGISTRAR_STAFF), 'overview')
})

test('the shared tab bar is bound in the sidebar green with its gold marker, edge to edge on desktop', () => {
  assert.match(tabBar, /<nav class="workspace-tabs" :aria-label="label">/)
  assert.match(tabBar, /:aria-current="active === tab\.key \? 'page' : undefined"/)
  assert.match(tabBar, /--tabs-binding: var\(--ledger-binding, #10392a\);/)
  assert.match(tabBar, /\.workspace-tabs \{[^}]*background: var\(--tabs-binding\);/)
  assert.match(tabBar, /\.workspace-tab\.is-active::after \{[^}]*background: var\(--tabs-gold\);/)
  assert.match(tabBar, /\.workspace-tab-count \{[^}]*background: var\(--tabs-gold\);/)
  // Desktop-only rules sit in an unscoped block: scoped :global() would drop the rest of the selector.
  assert.match(tabBar, /<style>\r?\n[\s\S]*html\.cdm-desktop-client \.workspace-tabs \{[^}]*position: sticky;[^}]*margin: -26px calc\(-1 \* clamp\(18px, 2\.4vw, 36px\)\) 20px;/)
  const { descriptor } = parse(tabBar, { filename: 'WorkspaceTabs.vue' })
  compileScript(descriptor, { id: 'workspace-tabs-test' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'WorkspaceTabs.vue', id: 'workspace-tabs-test' }).errors, [])
  for (const style of descriptor.styles) assert.deepEqual(compileStyle({ source: style.content, id: 'data-v-tabs', scoped: style.scoped, filename: 'WorkspaceTabs.vue' }).errors, [])
  // The desktop shell draws it above every grouped page.
  assert.match(shell, /<main class="desktop-workspace-content">\r?\n\s+<WorkspaceTabs v-if="workspaceTabs" :tabs="workspaceTabs\.tabs" :active="workspaceTabs\.active"/)
})

test('each Student Records tab shows one task and the directory loads only when needed', () => {
  const { descriptor, errors } = parse(records, { filename: 'StudentRecordsView.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'student-records-tabs-test' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'StudentRecordsView.vue', id: 'student-records-tabs-test' }).errors, [])
  assert.match(records, /<section v-if="activeTab === 'overview'" class="student-records-overview"/)
  assert.doesNotMatch(records, /<StudentAccountVisitQueue/)
  assert.match(read('../src/modules/registrar-operations/RegistrarAccountVisitsView.vue'), /<StudentAccountVisitQueue start-open \/>/)
  assert.match(records, /if \(tab === 'students' && !studentsLoaded\) fetchStudents\(restoredPage, true\)/)
  assert.match(records, /if \(activeTab\.value === 'students'\) fetchStudents\(restoredPage, true\)/)
  assert.match(records, /showAttentionInStudents/)
})

test('Previous Grades explains when to use it and follows the app theme', () => {
  const { descriptor, errors } = parse(historical, { filename: 'HistoricalGradesPanel.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'historical-tab-test' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'HistoricalGradesPanel.vue', id: 'historical-tab-test' }).errors, [])
  assert.match(historical, /<ol v-if="!studentId" class="historical-flow"/)
  for (const step of ['Prepare the file', 'Check every row', 'Confirm and save']) assert.match(historical, new RegExp(step))
  assert.match(historical, /Only one student\?/)
  assert.doesNotMatch(historical, /linear-gradient/)
  // Every colour comes from a theme token; only rgb() shadows and the overlay remain literal.
  const style = descriptor.styles[0].content
  assert.match(style, /--hg-surface:var\(--ledger-sheet,/)
  assert.doesNotMatch(style.replace(/--hg-[a-z0-9-]+:var\([^;]*?\)(?=;|\})/g, ''), /#[0-9a-f]{3,6}\b/i)
})

test('the desktop app always opens on the dashboard', () => {
  assert.match(router, /let desktopStartPending = clientPlatform === 'desktop'/)
  assert.match(router, /if \(desktopStartPending\) \{\r?\n\s+desktopStartPending = false\r?\n\s+if \(to\.name !== 'home' && to\.path !== dashboardForRole\(authStore\.currentRole\)\) return landingForRole\(authStore\.currentRole\)/)
})

test('record and account-visit links land in their respective modules', () => {
  assert.match(read('../src/modules/student-management/StudentProfileView.vue'), /router\.push\(\{ name: 'student-management', query: \{ tab: 'students' \} \}\)/)
  assert.match(read('../src/modules/registrar-dashboard/RegistrarDashboardView.vue'), /\{ name: 'registrar-account-visits' \}/)
  assert.match(read('../src/modules/registrar-dashboard/registrarDashboardPresentation.js'), /visit_requests_to_schedule:[^\n]*name: 'registrar-account-visits'/)
  assert.match(read('../src/modules/student-management/StudentAccountVisitQueue.vue'), /const open = ref\(props\.startOpen\)/)
})

test('the student profile lists what to fix in plain words, each with a button that goes there', () => {
  const profile = read('../src/modules/student-management/StudentProfileView.vue')
  const { descriptor, errors } = parse(profile, { filename: 'StudentProfileView.vue' })
  assert.deepEqual(errors, [])
  compileScript(descriptor, { id: 'profile-redesign-test' })
  assert.deepEqual(compileTemplate({ source: descriptor.template.content, filename: 'StudentProfileView.vue', id: 'profile-redesign-test' }).errors, [])
  for (const key of ['birth_date', 'email', 'contact_number', 'address', 'physical_record_location', 'document_metadata', 'document_attention']) assert.match(profile, new RegExp(`${key}: '`))
  assert.match(profile, /if \(issue\.key === 'email'\) return \{ label: 'Open account'/)
  assert.match(profile, /openSection\('account', 'physical-record'\); startLocationEdit\(\)/)
  assert.match(profile, /<button type="button" @click="issue\.action\.run">\{\{ issue\.action\.label \}\} →<\/button>/)
  assert.match(profile, /<div v-if="editMode" class="profile-edit-bar"/)
  // Email and phone numbers are never re-capitalised.
  assert.match(profile, /\{\{ student\.profile\?\.email \|\| 'Not provided' \}\}/)
  assert.doesNotMatch(profile, /linear-gradient/)
})
