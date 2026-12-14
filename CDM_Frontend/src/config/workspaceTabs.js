import { ROLES, ROUTE_ROLES } from './accessControl.js'
import { REGISTRAR_OPERATION_TABS } from '../modules/registrar-operations/registrarOperationsTabs.js'

// Desktop workspace tab groups. Pages that belong to one job share a single sidebar entry, and the
// tab bar at the top of the page switches between them. Every page keeps its own route, so links,
// bookmarks and notifications still open the exact page.

const tab = (key, label, routeName, options = {}) => Object.freeze({
  key,
  label,
  to: options.to || { name: routeName },
  path: options.path,
  routes: options.routes || [routeName],
  query: options.query,
  roles: options.roles || ROUTE_ROLES[routeName] || [],
  matches: options.matches,
})

const STUDENT_RECORDS_TABS = ['students', 'grades']
const studentRecordsTab = (route) => {
  if (['student-details', 'student-documents'].includes(String(route.name))) return 'students'
  const value = String(route.query?.tab || '')
  return STUDENT_RECORDS_TABS.includes(value) ? value : 'overview'
}
const recordsTab = (key, label, roles) => tab(key, label, 'student-management', {
  to: key === 'overview' ? { name: 'student-management' } : { name: 'student-management', query: { tab: key } },
  path: key === 'overview' ? '/student-management' : `/student-management?tab=${key}`,
  routes: ['student-management', 'student-details', 'student-documents'],
  roles,
  matches: (route) => ['student-management', 'student-details', 'student-documents'].includes(String(route.name)) && studentRecordsTab(route) === key,
})
const gradingTab = (key, label, view) => tab(key, label, 'grading', {
  to: { name: 'grading', query: view === 'configuration' ? { view, config: 'scales' } : { view } },
  path: view === 'configuration' ? '/grading?view=configuration&config=scales' : `/grading?view=${view}`,
  roles: [ROLES.REGISTRAR_STAFF, ROLES.ADMIN],
  matches: (route) => route.name === 'grading' && String(route.query?.view || '') === view,
})

export const WORKSPACE_TAB_GROUPS = Object.freeze([
  {
    key: 'registrar-operations', label: 'Registrar Operations', module: 'registrar-operations',
    tabs: REGISTRAR_OPERATION_TABS.map((item) => tab(item.key, item.label, item.name)),
  },
  {
    key: 'document-requests-desk', label: 'Requests', module: 'document-requests-menu',
    tabs: [
      tab('requests', 'Document Requests', 'registrar-document-requests'),
      tab('appointments', "Today's Appointments", 'registrar-document-appointments'),
      tab('history', 'History', 'registrar-document-request-history'),
    ],
  },
  {
    key: 'admission-applicants', label: 'Applicants', module: 'admission-menu',
    tabs: [
      tab('applicants', 'Applicants', 'registrar-admissions'),
      tab('results', 'Results', 'registrar-admission-results', { routes: ['registrar-admission-results', 'registrar-admission-review'] }),
      tab('history', 'Admission History', 'registrar-admission-history'),
    ],
  },
  {
    key: 'admission-setup', label: 'Exam Setup', module: 'admission-menu',
    tabs: [
      tab('programs', 'Programs', 'admin-admission-programs'),
      tab('exams', 'Exams', 'admin-admission-exams', { routes: ['admin-admission-exams', 'admin-admission-cycles'] }),
      tab('questions', 'Exam Questions', 'admin-admission-questions'),
    ],
  },
  {
    key: 'enrollment-applications-desk', label: 'Applications', module: 'enrollment',
    tabs: [
      tab('applications', 'Applications', 'enrollment-applications'),
      tab('originals', 'Original Documents', 'enrollment-originals'),
      tab('records', 'Enrollment Records', 'enrollment-records'),
    ],
  },
  {
    key: 'enrollment-classes', label: 'Subjects & Sections', module: 'enrollment',
    tabs: [
      tab('subjects', 'Subjects', 'enrollment-subject-management'),
      tab('sections', 'Sections', 'enrollment-sections'),
      tab('scheduling', 'Scheduling', 'enrollment-scheduling'),
    ],
  },
  {
    key: 'grading-setup', label: 'Grading Setup', module: 'grading',
    tabs: [
      gradingTab('periods', 'Grade Periods', 'periods'),
      gradingTab('configuration', 'Grading Configuration', 'configuration'),
    ],
  },
  {
    key: 'student-records', label: 'Student Records', module: 'student-management-menu',
    tabs: [
      recordsTab('overview', 'Overview', ROUTE_ROLES['student-management']),
      recordsTab('students', 'Students', ROUTE_ROLES['student-management']),
      recordsTab('grades', 'Previous Grades', [ROLES.REGISTRAR_STAFF]),
    ],
  },
  {
    key: 'records-files', label: 'Files & Reports', module: 'student-management-menu',
    tabs: [
      tab('submissions', 'Document Submissions', 'document-submissions'),
      tab('physical', 'Physical Records', 'physical-records'),
      tab('import', 'Import Roster', 'student-roster-import'),
      tab('reports', 'Reports', 'student-record-reports'),
    ],
  },
].map((group) => Object.freeze({ ...group, tabs: Object.freeze(group.tabs) })))

export const tabMatchesRoute = (item, route) => (item.matches
  ? item.matches(route)
  : item.routes.includes(String(route.name)) && Object.entries(item.query || {}).every(([key, value]) => String(route.query?.[key] ?? '') === String(value)))

export const visibleGroupTabs = (group, role) => group.tabs.filter((item) => item.roles.includes(role))

// The group and open tab for the current page, or null when the page is not part of a group
// (or the role would only see one tab, where a tab bar adds nothing).
export function workspaceTabsForRoute(route, role) {
  for (const group of WORKSPACE_TAB_GROUPS) {
    const tabs = visibleGroupTabs(group, role)
    const active = tabs.find((item) => tabMatchesRoute(item, route))
    if (active && tabs.length > 1) return { group, tabs, active: active.key }
  }
  return null
}

// Which group a sidebar destination (route name + query) belongs to.
export function workspaceGroupForDestination(destination) {
  const [path, query = ''] = String(destination.path || '').split('?')
  const route = { name: destination.name, path, query: Object.fromEntries(new URLSearchParams(query)) }
  if (destination.name === 'grading-periods') route.name = 'grading'
  if (destination.name === 'grading-configuration') route.name = 'grading'
  return WORKSPACE_TAB_GROUPS.find((group) => group.tabs.some((item) => tabMatchesRoute(item, route))) || null
}
