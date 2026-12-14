import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import {
  destinationContainsDesktopRoute,
  desktopModuleContainsRoute,
  desktopModuleForRoute,
  desktopModulesFromMenu,
} from '../src/config/desktopNavigation.js'
import { NAVIGATION_ITEMS } from '../src/config/accessControl.js'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

const registrarMenu = [
  { name: 'registrar-dashboard', label: 'Registrar Dashboard', path: '/registrar-dashboard' },
  {
    name: 'enrollment',
    label: 'Enrollment',
    children: [
      { name: 'enrollment-applications', label: 'Applications', path: '/enrollment/applications' },
      { name: 'enrollment-petitions', label: 'Petitions', path: '/enrollment/petitions' },
    ],
  },
  {
    name: 'student-management-menu',
    label: 'Student Management',
    children: [
      { name: 'student-management', label: 'Students', path: '/student-management', activeRoutes: ['student-details'] },
      { name: 'physical-records', label: 'Physical Records', path: '/student-management/physical-records' },
    ],
  },
]

test('desktop modules derive only from authorized navigation and retain stable routes', () => {
  const modules = desktopModulesFromMenu(registrarMenu)
  assert.deepEqual(modules.map(module => module.label), ['Overview', 'Enrollment', 'Students'])
  assert.equal(modules[1].destinations[1].path, '/enrollment/petitions')
  assert.equal(desktopModuleContainsRoute(modules[2], { name: 'student-details', path: '/student-management/41' }), true)
  assert.equal(desktopModuleForRoute(modules, { name: 'enrollment-petitions', path: '/enrollment/petitions' }).name, 'enrollment')
})

test('Grading highlights only the current query destination while other accordion routes still match', () => {
  const grading = NAVIGATION_ITEMS.find(item => item.name === 'grading')
  const [module] = desktopModulesFromMenu([{ ...grading, children: grading.children.filter(child => ['grading-dashboard', 'grading-periods', 'grading-configuration', 'grading-professors', 'grading-student-history'].includes(child.name)) }])
  for (const [view, expected] of [
    ['dashboard', 'grading-dashboard'],
    ['periods', 'grading-setup'],
    ['configuration', 'grading-setup'],
  ]) {
    const route = { name: 'grading', path: '/grading', fullPath: `/grading?view=${view}`, query: { view, config: view === 'configuration' ? 'releases' : undefined } }
    assert.deepEqual(module.destinations.filter(destination => destinationContainsDesktopRoute(destination, route)).map(destination => destination.name), [expected])
  }
  const history = { name: 'grading-student-history', path: '/grading/student-history', fullPath: '/grading/student-history', query: {} }
  assert.deepEqual(module.destinations.filter(destination => destinationContainsDesktopRoute(destination, history)).map(destination => destination.name), ['grading-student-history'])
  // Professor Repository links to Account Management's page and never claims it for Grading.
  const repository = module.destinations.find(destination => destination.name === 'grading-professors')
  assert.equal(repository.path, '/registrar/professors')
  assert.equal(repository.shortcut, true)
  const professors = { name: 'professor-management', path: '/registrar/professors', fullPath: '/registrar/professors', query: {} }
  assert.equal(desktopModuleContainsRoute(module, professors), false)
  const enrollment = desktopModulesFromMenu(registrarMenu)[1]
  assert.equal(desktopModuleContainsRoute(enrollment, { name: 'enrollment-petitions', path: '/enrollment/petitions', fullPath: '/enrollment/petitions', query: {} }), true)
})

test('Electron shares the labeled staff sidebar while retaining contextual fallback navigation', async () => {
  const [layout, shell, rail, panel, header] = await Promise.all([
    read('src/layouts/DashboardLayout.vue'),
    read('src/layouts/DesktopAppShell.vue'),
    read('src/components/desktop/DesktopPrimaryRail.vue'),
    read('src/components/desktop/DesktopContextPanel.vue'),
    read('src/components/desktop/DesktopContextHeader.vue'),
  ])

  assert.match(layout, /<DesktopAppShell v-else-if="isDesktopPresentation"/)
  assert.match(shell, /DesktopPrimaryRail/)
  assert.match(shell, /DesktopContextPanel/)
  assert.match(shell, /DesktopContextHeader/)
  assert.match(shell, /activeModule.*desktopModuleForRoute/)
  assert.match(shell, /hasContextPanel.*destinations\.length/)
  assert.match(shell, /event\.key === 'Escape'/)
  assert.match(shell, /class="desktop-context-overlay"/)
  assert.match(shell, /Transition name="desktop-context-float"/)
  assert.match(shell, /activeModule\.value\?\.name === module\.name && modulePanelOpen\.value/)
  assert.match(shell, /module\.destinations\.length === 1/)
  assert.match(shell, /closeModuleNavigation/)
  assert.match(shell, /openModuleNavigation/)
  assert.match(shell, /focusModuleButton/)
  assert.match(shell, /focusPanel/)
  assert.match(shell, /hasContextPanel && !modulePanelOpen/)
  assert.doesNotMatch(shell, /has-context-panel/)
  assert.match(shell, /watch\(\(\) => route\.fullPath/)
  assert.doesNotMatch(shell, /<Sidebar/)
  assert.doesNotMatch(shell, /<Navbar/)
  assert.match(rail, /aria-label="Primary workspace navigation"/)
  assert.match(rail, /desktop-rail-tooltip/)
  assert.match(rail, /:aria-label="`\$\{staffLabel\} workspace navigation`"/)
  assert.match(rail, /class="registrar-sidebar-section">Workspace</)
  assert.match(rail, /module\.destinations\.length === 1/)
  assert.match(rail, /:aria-expanded="expandedModule === module\.name"/)
  assert.match(rail, /drawerOpen/)
  assert.match(shell, /\['Registrar Staff', 'Admin'\]\.includes\(auth\.currentRole\)/)
  assert.match(shell, /!registrarRail && activeModule && hasContextPanel && modulePanelOpen/)
  assert.match(panel, /id="desktop-module-navigation"/)
  assert.match(panel, /aria-current="active\(destination, route\) \? 'page'/)
  assert.match(panel, /aria-label="Close module navigation"/)
  assert.match(panel, /@click="\$emit\('close'\)"/)
  assert.match(panel, /defineExpose\(\{ focusPanel:/)
  assert.match(header, /Authenticated|desktop-header-account|auth\.currentRole/)
  assert.match(header, /aria-label="Open module navigation"/)
  assert.match(header, /defineExpose\(\{ focusModuleButton:/)
})

test('Registrar sidebar uses authorized destinations, direct links, and a permanent desktop width', async () => {
  const modules = desktopModulesFromMenu(registrarMenu)
  assert.equal(modules[0].destinations.length, 1)
  assert.equal(modules[1].destinations.length, 2)
  assert.equal(modules[2].destinations.length, 2)
  const [rail, style] = await Promise.all([
    read('src/components/desktop/DesktopPrimaryRail.vue'),
    read('src/assets/styles/desktop-ledger.css'),
  ])
  assert.match(rail, /v-if="module\.destinations\.length === 1"/)
  assert.match(rail, /destinationContainsDesktopRoute\(destination, route\)/)
  assert.match(rail, /:aria-current="destinationActive\(destination\) \? 'page'/)
  assert.match(style, /\.desktop-workspace-shell\.registrar-workspace \{[^}]*grid-template-columns: 252px/)
  assert.match(style, /\.desktop-workspace-shell \{[^}]*grid-template-columns: var\(--desk-rail-width\)/)
  assert.match(style, /@media \(max-width: 1100px\)/)
})

test('Registrar dashboard is an operational queue and no longer renders Quick Actions cards', async () => {
  const dashboard = await read('src/modules/registrar-dashboard/RegistrarDashboardView.vue')
  const template = dashboard.slice(dashboard.indexOf('<template>'), dashboard.lastIndexOf('</template>'))

  // Replaced by the work-first overview (2026-12-07): the counter agenda, tomorrow, the week and every queue.
  assert.match(template, /Today at the counter/)
  assert.match(template, /Tomorrow/)
  assert.match(template, /Last 7 days/)
  assert.match(template, /Work queues/)
  assert.match(template, /Recent activity/)
  assert.match(template, /v-for="queue in area\.open"/)
  assert.doesNotMatch(template, /operations-metric-strip|Total Students/)
  assert.match(template, /@click="loadDashboard"/)
  assert.match(template, /Refresh dashboard/)
  assert.doesNotMatch(template, /Quick Actions/)
  assert.doesNotMatch(template, /quick-action/)
})

test('Student and Enrollment Records retain their real workflows in denser desktop workspaces', async () => {
  const [students, enrollment, style] = await Promise.all([
    read('src/modules/student-management/StudentRecordsView.vue'),
    read('src/modules/enrollment/EnrollmentAcademicStaff.vue'),
    read('src/assets/styles/desktop-ledger.css'),
  ])

  assert.match(students, /class="student-records-workspace"/)
  assert.match(students, /role="search"/)
  assert.match(students, /advanced-student-filters/)
  assert.match(students, /class="bulk-toolbar"/)
  assert.match(students, /viewStudent\(student\.id\)/)
  assert.match(enrollment, /filters\s*=\s*ref\(\{\s*search:/)
  assert.match(enrollment, /View COR/)
  assert.match(enrollment, /Page \{\{ page \}\} of \{\{ data\.last_page \}\}/)
  // The directory is sized to 7 student rows, or 15 once there are more than 7.
  assert.match(students, /class="table-wrap directory-scroll" :style="directoryStyle"/)
  assert.match(students, /'--directory-rows': students\.value\.length > 7 \? 15 : 7/)
  assert.match(students, /height: calc\(var\(--directory-rows, 7\) \* var\(--directory-row-height, 61px\) \+ var\(--directory-head-height, 44px\) \+ 2px\)/)
  assert.match(style, /enrollment-workspace > \.en-table/)
})

test('ledger shell keeps resize behavior, themes, print, and platform isolation explicit', async () => {
  const [style, shell, website] = await Promise.all([
    read('src/assets/styles/desktop-ledger.css'),
    read('src/layouts/DesktopAppShell.vue'),
    read('src/layouts/WebsiteAppShell.vue'),
  ])

  for (const token of ['paper', 'sheet', 'rule', 'ink', 'green', 'gold', 'binding', 'serif']) {
    assert.match(style, new RegExp(`--ledger-${token}:`))
  }
  for (const token of ['rail-width', 'panel-width']) assert.match(style, new RegExp(`--desk-${token}:`))
  assert.match(style, /html\.cdm-desktop-client:root\[data-student-theme='dark'\]/)
  assert.match(style, /html\.cdm-desktop-client:root\[data-student-theme='system'\]/)
  assert.match(style, /@media \(max-width: 1040px\)/)
  assert.match(style, /@media \(prefers-reduced-motion: reduce\)/)
  assert.match(style, /@media print/)
  assert.match(style, /desktop-context-float-enter-active/)
  assert.match(style, /transform: translateX\(-100%\)/)
  assert.match(style, /transition: opacity 200ms ease-out/)
  assert.doesNotMatch(style, /desktop-workspace-shell\.has-context-panel/)
  assert.match(shell, /desktop-ledger\.css/)
  assert.doesNotMatch(website, /desktop-ledger/)
})
