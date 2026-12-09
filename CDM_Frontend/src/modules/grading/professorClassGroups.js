import { academicInstitutes } from '../../config/publicHomepage.js'
import { INSTITUTE_COURSE_CODES } from './instituteGradeSheets.js'

const departmentCodes = new Map([
  ['institute of computer studies', 'ICS'],
  ['institute of teacher education', 'ITE'],
  ['institute of education', 'ITE'],
  ['institute of business education', 'IBE'],
  ['institute of business', 'IBE'],
])
const instituteOrder = academicInstitutes.map(institute => institute.code)
const naturalOrder = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' })

export function professorClassInstituteCode(classItem) {
  const department = String(classItem.institute || '').trim().toLowerCase()
  const directCode = department.toUpperCase()
  if (instituteOrder.includes(directCode)) return directCode
  if (departmentCodes.has(department)) return departmentCodes.get(department)
  if (department) return null

  const program = String(classItem.program || '').trim().toUpperCase()
  return Object.entries(INSTITUTE_COURSE_CODES)
    .find(([, codes]) => codes.includes(program))?.[0] || null
}

export function groupProfessorClasses(classItems, search = '') {
  const query = String(search).trim().toLowerCase()
  const groups = new Map()

  for (const classItem of classItems) {
    const code = professorClassInstituteCode(classItem)
    const institute = academicInstitutes.find(item => item.code === code)
    const searchable = [classItem.subject_code, classItem.subject_name, classItem.section,
      classItem.program, classItem.institute, code, institute?.name].join(' ').toLowerCase()
    if (query && !searchable.includes(query)) continue

    const key = code || 'UNASSIGNED'
    if (!groups.has(key)) groups.set(key, {
      code: key,
      name: institute?.name || 'Unassigned institute',
      classes: [],
    })
    groups.get(key).classes.push(classItem)
  }

  return [...groups.values()]
    .sort((a, b) => (instituteOrder.indexOf(a.code) < 0 ? 99 : instituteOrder.indexOf(a.code))
      - (instituteOrder.indexOf(b.code) < 0 ? 99 : instituteOrder.indexOf(b.code)))
    .map(group => ({
      ...group,
      classes: group.classes.sort((a, b) => Number(a.year_level || 99) - Number(b.year_level || 99)
        || naturalOrder.compare(String(a.section || ''), String(b.section || ''))
        || naturalOrder.compare(String(a.subject_code || ''), String(b.subject_code || ''))),
    }))
}

/** Counts for one institute card: classes, students, and how many sheets the Registrar rejected. */
export function professorInstituteSummary(group) {
  const classes = group?.classes || []
  return {
    classes: classes.length,
    students: classes.reduce((sum, item) => sum + Number(item.student_count || 0), 0),
    rejected: classes.filter(item => item.sheet_status === 'returned' || (item.midterm_status === 'returned' && !['submitted', 'approved', 'published'].includes(item.sheet_status))).length,
  }
}

/** Most classes one bundle PDF may hold; the backend refuses more (ProfessorGradesheetPdfService::BUNDLE_LIMIT). */
export const PDF_BUNDLE_LIMIT = 40

/**
 * Which classes go into a "download all" PDF: every class, or one institute's. Classes never opened have no
 * grade sheet yet, so they are counted as skipped instead of sent. The label names the file (ICS, ALL…).
 */
export function professorPdfBundle(classItems, instituteCode = '') {
  const groups = groupProfessorClasses(classItems || [], '')
  const chosen = instituteCode ? groups.filter(group => group.code === instituteCode) : groups
  const classes = chosen.flatMap(group => group.classes)
  const sheetIds = classes.map(item => item.sheet_id).filter(id => Number.isInteger(Number(id)) && Number(id) > 0).map(Number)
  return {
    label: instituteCode || 'ALL',
    title: instituteCode ? `${chosen[0]?.name || instituteCode} classes` : 'All of my classes',
    classes: classes.length,
    sheetIds,
    skipped: classes.length - sheetIds.length,
    tooMany: sheetIds.length > PDF_BUNDLE_LIMIT,
  }
}
