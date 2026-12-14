import test from 'node:test'
import assert from 'node:assert/strict'
import { NAVIGATION_ITEMS, ROLES } from '../src/config/accessControl.js'
import { WORKSPACE_TAB_GROUPS, workspaceGroupForDestination, workspaceTabsForRoute } from '../src/config/workspaceTabs.js'
import { destinationBadge, destinationContainsDesktopRoute, desktopModuleForRoute, desktopModulesFromMenu } from '../src/config/desktopNavigation.js'

const route = (name, query = {}, path = '') => ({ name, path, fullPath: path, query })
const menuFor = (role) => NAVIGATION_ITEMS
  .filter((item) => !item.roles || item.roles.includes(role))
  .map((item) => ({ ...item, children: item.children?.filter((child) => !child.roles || child.roles.includes(role)).filter((child) => !child.platforms || child.platforms.includes('desktop')) }))
const registrarModules = () => desktopModulesFromMenu(menuFor(ROLES.REGISTRAR_STAFF))
const labels = (module) => module.destinations.map((destination) => destination.label)

test('Subjects, Sections and Scheduling share one sidebar entry with a tab for each', () => {
  const enrollment = registrarModules().find((module) => module.name === 'enrollment')
  const classes = enrollment.destinations.find((destination) => destination.name === 'enrollment-classes')
  assert.equal(classes.label, 'Subjects & Sections')
  assert.deepEqual(classes.members.map((member) => member.name).sort(), ['enrollment-scheduling', 'enrollment-sections', 'enrollment-subject-management'])
  for (const name of ['enrollment-sections', 'enrollment-subject-management', 'enrollment-scheduling', 'enrollment-originals', 'enrollment-records']) {
    assert.ok(!enrollment.destinations.some((destination) => destination.name === name), `${name} has no separate sidebar entry`)
  }
  assert.ok(labels(enrollment).includes('Applications'))
  // Pages outside a group keep their own entry.
  assert.ok(enrollment.destinations.some((destination) => destination.name === 'enrollment-petitions'))
  assert.ok(enrollment.destinations.some((destination) => destination.name === 'enrollment-periods'))

  const tabs = workspaceTabsForRoute(route('enrollment-sections', {}, '/enrollment/sections'), ROLES.REGISTRAR_STAFF)
  assert.equal(tabs.group.key, 'enrollment-classes')
  assert.deepEqual(tabs.tabs.map((item) => item.label), ['Subjects', 'Sections', 'Scheduling'])
  assert.equal(tabs.active, 'sections')
  assert.equal(destinationContainsDesktopRoute(classes, route('enrollment-scheduling', {}, '/enrollment/scheduling')), true)
  assert.equal(desktopModuleForRoute(registrarModules(), route('enrollment-scheduling', {}, '/enrollment/scheduling')).name, 'enrollment')
})

test('every grouped module collapses into fewer sidebar entries for the Registrar', () => {
  const modules = Object.fromEntries(registrarModules().map((module) => [module.name, module]))
  const names = (key) => modules[key].destinations.map((destination) => destination.name)
  assert.ok(names('document-requests-menu').includes('document-requests-desk'))
  assert.ok(names('enrollment').includes('enrollment-applications-desk'))
  assert.ok(names('grading').includes('grading-setup'))
  assert.ok(names('student-management-menu').includes('records-files'))
  for (const merged of ['registrar-document-appointments', 'registrar-document-request-history', 'enrollment-originals', 'enrollment-records', 'grading-periods', 'grading-configuration', 'physical-records', 'student-record-reports']) {
    assert.ok(!Object.values(modules).some((module) => module.destinations.some((destination) => destination.name === merged)), merged)
  }
})

test('the tab bar marks the open page, including query-based Grading pages and record details', () => {
  assert.equal(workspaceTabsForRoute(route('grading', { view: 'configuration', config: 'releases' }), ROLES.REGISTRAR_STAFF).active, 'configuration')
  assert.equal(workspaceTabsForRoute(route('grading', { view: 'periods' }), ROLES.REGISTRAR_STAFF).active, 'periods')
  assert.equal(workspaceTabsForRoute(route('grading', { view: 'dashboard' }), ROLES.REGISTRAR_STAFF), null)
  assert.equal(workspaceTabsForRoute(route('student-details'), ROLES.REGISTRAR_STAFF).active, 'students')
  assert.equal(workspaceTabsForRoute(route('registrar-account-visits'), ROLES.REGISTRAR_STAFF).active, 'visits')
  assert.equal(workspaceTabsForRoute(route('registrar-admission-review'), ROLES.REGISTRAR_STAFF)?.active, 'results')
  assert.equal(workspaceTabsForRoute(route('registrar-dashboard'), ROLES.REGISTRAR_STAFF), null)
  // Students never see a workspace tab bar.
  assert.equal(workspaceTabsForRoute(route('enrollment-sections'), ROLES.STUDENT), null)
})

test('tabs follow each role\'s route access', () => {
  for (const group of WORKSPACE_TAB_GROUPS) {
    for (const item of group.tabs) assert.ok(item.roles.length, `${group.key}/${item.key} has roles`)
  }
  const admin = workspaceTabsForRoute(route('student-management'), ROLES.ADMIN)
  assert.deepEqual(admin.tabs.map((item) => item.key), ['overview', 'students'])
  const registrarOperations = workspaceTabsForRoute(route('registrar-logs'), ROLES.REGISTRAR_STAFF)
  assert.equal(registrarOperations.group.key, 'registrar-operations')
  assert.deepEqual(registrarOperations.tabs.map((item) => item.key), ['requirements', 'visits', 'professor-accounts', 'notices', 'logs'])
  assert.equal(registrarOperations.active, 'logs')
  const adminOperations = workspaceTabsForRoute(route('registrar-management'), ROLES.ADMIN)
  assert.deepEqual(adminOperations.tabs.map((item) => item.key), ['requirements', 'registrar-accounts', 'notices'])
  assert.equal(adminOperations.active, 'registrar-accounts')
})

test('sidebar destinations resolve to their group and merged entries add up their badges', () => {
  assert.equal(workspaceGroupForDestination({ name: 'grading-periods', path: '/grading?view=periods' }).key, 'grading-setup')
  assert.equal(workspaceGroupForDestination({ name: 'enrollment-scheduling', path: '/enrollment/scheduling' }).key, 'enrollment-classes')
  assert.equal(workspaceGroupForDestination({ name: 'enrollment-petitions', path: '/enrollment/petitions' }), null)
  const merged = { name: 'x', members: [{ name: 'a' }, { name: 'b' }] }
  assert.equal(destinationBadge(merged, { a: 2, b: 3 }), 5)
  assert.equal(destinationBadge({ name: 'enrollment-petitions' }, { 'enrollment-petitions': 4 }), 4)
})
