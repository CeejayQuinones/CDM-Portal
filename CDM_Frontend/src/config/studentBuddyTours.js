const step = (selector, title, description) => ({ selector, title, description })

const enrollmentOverview = {
  title: 'Student Enrollment',
  message: 'Check your eligibility and current application. I can show you where to continue.',
  steps: [
    step('.enrollment-reference-header, .enrollment-workspace .page-header', 'Your enrollment page', 'This page shows the verified enrollment process for your account.'),
    step('.enrollment-status-card', 'Check eligibility', 'Review your academic readiness and the active term before starting an application.'),
    step('.enrollment-next-action', 'Continue here', 'Open your current application or start a new one when the enrollment period permits it.'),
    step('.enrollment-history', 'Review past applications', 'Previous applications and their statuses remain available here.'),
  ],
}

const academicRecord = (title, message, action) => ({
  title, message,
  steps: [
    step('.enrollment-workspace .page-header, .enrollment-workspace .website-module-header', title, 'This workspace shows only your verified academic records.'),
    step('.ui4-record-list, .enrollment-workspace .en-card', 'Choose an academic term', action),
  ],
})

const admission = {
  title: 'Admission',
  message: 'Review your verified application and next steps. I can walk you through this page.',
  steps: [
    step('#admission-page-title', 'Admission overview', 'Start with the status and instructions for your current application.'),
    step('.identity-card, .admission-home-content', 'Your application', 'Review the verified application details and any next action shown below.'),
  ],
}

const tours = {
  'student-dashboard': {
    title: 'Student Dashboard',
    message: 'Welcome! Your status and academic shortcuts are here. Want a quick tour?',
    steps: [
      step('.student-enrollment-hero, .guide-hero', 'Your next enrollment step', 'Check your current enrollment status and the next authorized action.'),
      step('.student-dashboard-stat-grid, .guide-summary-grid', 'Academic summary', 'These cards summarize the verified information available for your account.'),
      step('.dashboard-action-grid, .workflow-grid', 'Open a service', 'Use these links to reach Enrollment, grades, documents, and other Student pages.'),
    ],
  },
  enrollment: enrollmentOverview,
  'enrollment-status': enrollmentOverview,
  'enrollment-subjects': academicRecord('My Subjects', 'View your approved subject loads and open a term for details.', 'Open an approved load to see its subjects. The Registrar controls the official record.'),
  'enrollment-schedule': academicRecord('My Schedule', 'Choose a finalized term to view its assigned class schedule.', 'Open a finalized term to see class days, times, rooms, and Professors when assigned.'),
  'enrollment-cor': academicRecord('Registration Documents', 'Choose a finalized term to view your official registration document.', 'Open a finalized term to view its registration document.'),
  'enrollment-my-petitions': {
    title: 'Subject Petitions',
    message: 'Request or track a back-subject petition here. I can explain the workflow.',
    steps: [
      step('.enrollment-workspace .page-header, .enrollment-workspace .website-module-header', 'Subject petitions', 'This page is for eligible back-subject requests and Registrar decisions.'),
      step('.enrollment-workspace', 'Review your requests', 'Check each petition status before sending another request for the same subject.'),
    ],
  },
  'enrollment-courses': {
    title: 'Courses Offered',
    message: 'Explore configured programs and their curricula. Want me to show you around?',
    steps: [
      step('.enrollment-catalog-workspace', 'Program catalog', 'Only programs currently configured by the school are shown here.'),
      step('.enrollment-program-grid', 'Explore a program', 'Open a program to review its published curriculum.'),
    ],
  },
  'enrollment-curriculum': {
    title: 'Program Curriculum',
    message: 'Review the subjects in this program. I can guide you through the curriculum.',
    steps: [
      step('.enrollment-curriculum-summary', 'Program details', 'Check the program and academic-year information first.'),
      step('.enrollment-curriculum-groups', 'Subjects by term', 'Browse the published subjects grouped by year and semester.'),
    ],
  },
  'enrollment-steps': {
    title: 'Enrollment Guide',
    message: 'This page explains the enrollment journey. Want a short walkthrough?',
    steps: [
      step('.enrollment-journey-card', 'Follow the stages', 'Read each stage in order to understand how enrollment becomes official.'),
      step('.enrollment-journey-actions', 'Continue', 'Use these links to explore courses or open your online enrollment.'),
    ],
  },
  grading: {
    title: 'My Grades',
    message: 'Only officially released grades appear here. I can show you how to review them.',
    steps: [
      step('.student-grade-summary', 'Term summary', 'Review your GWA and publication progress for the selected term.'),
      step('.student-term-filter', 'Choose a term', 'Select an academic year and semester, then view that term.'),
      step('.student-grade-table, .student-pending-grades', 'Read your results', 'Published grades are read-only. Unreleased subjects appear separately when available.'),
    ],
  },
  'student-document-requests': {
    title: 'Document Requests',
    message: 'Request a document or track an existing request. Want a quick tour?',
    steps: [
      step('.student-request-summary', 'Request summary', 'See your active requests, appointments, and released documents at a glance.'),
      step('.student-request-filter', 'Find a request', 'Search by request ID or document type, or filter by status.'),
      step('.student-requests-panel', 'Track progress', 'Open a request to review its status history and appointment details.'),
    ],
  },
  'student-document-appointments': {
    title: 'Document Requests',
    message: 'Appointments are tracked with your document requests. Want a quick tour?',
    steps: [
      step('.student-request-summary', 'Appointments at a glance', 'See the number of upcoming appointments associated with your requests.'),
      step('.student-requests-panel', 'Open a request', 'Review its appointment date and instructions in the request details.'),
    ],
  },
  admission,
  'student-admission-result': admission,
  'student-admission-recommendation': admission,
}

// The entrance exam is intentionally excluded: an overlay must not interrupt a timed attempt.
export function studentBuddyTourForRoute(routeName) {
  return tours[String(routeName || '')] || null
}
