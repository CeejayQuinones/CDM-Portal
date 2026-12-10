import { ROLES, ROUTE_ROLES } from '../../config/accessControl.js'

// The tasks that live inside the Student Records page, one tab each, the overview first.
// Pages that already have their own sidebar entry (Document Submissions, Physical Records,
// Import roster, Reports) stay in the sidebar and are not repeated here.
export const STUDENT_RECORD_TABS = Object.freeze([
  { key: 'overview', label: 'Overview', description: 'What needs your attention in student records today.', roles: ROUTE_ROLES['student-management'] },
  { key: 'students', label: 'Students', description: 'Find a student and open their record.', roles: ROUTE_ROLES['student-management'] },
  { key: 'requirements', label: 'Requirements', description: 'Documents each student still has to submit or hand in.', roles: ROUTE_ROLES['student-management'] },
  { key: 'visits', label: 'Account Visits', description: 'Students who lost access to their email and are coming to the counter.', roles: [ROLES.REGISTRAR_STAFF] },
  { key: 'grades', label: 'Previous Grades', description: 'Bring in grades from another school, the old system or the Registrar archive.', roles: [ROLES.REGISTRAR_STAFF] },
].map((tab) => Object.freeze({ ...tab, to: tab.key === 'overview' ? { name: 'student-management' } : { name: 'student-management', query: { tab: tab.key } } })))

export function studentRecordTabs(role) {
  return STUDENT_RECORD_TABS.filter((tab) => tab.roles.includes(role))
}

// The tab named by ?tab=, falling back to the overview for unknown or forbidden values.
export function studentRecordsPageTab(value, role) {
  const tab = STUDENT_RECORD_TABS.find((item) => item.key === value && item.key !== 'overview' && item.roles.includes(role))
  return tab?.key || 'overview'
}
