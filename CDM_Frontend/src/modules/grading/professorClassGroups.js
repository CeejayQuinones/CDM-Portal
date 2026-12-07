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
