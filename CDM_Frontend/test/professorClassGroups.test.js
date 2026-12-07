import assert from 'node:assert/strict'
import test from 'node:test'
import { groupProfessorClasses, professorClassInstituteCode } from '../src/modules/grading/professorClassGroups.js'

const classItem = (id, program, institute, section, subject_code, year_level = 1) => ({
  id, program, institute, section, subject_code, subject_name: subject_code,
  year_level,
})

test('professor classes follow the authoritative department, then known program codes', () => {
  assert.equal(professorClassInstituteCode(classItem(1, 'BSBA', 'Institute of Computer Studies', '1A', 'IT101')), 'ICS')
  assert.equal(professorClassInstituteCode(classItem(2, 'BSED', 'Institute of Teacher Education', '1A', 'ED101')), 'ITE')
  assert.equal(professorClassInstituteCode(classItem(3, 'BSBA', 'Institute of Business Education', '1A', 'BA101')), 'IBE')
  assert.equal(professorClassInstituteCode(classItem(4, 'BSCS', '', '1A', 'CS101')), 'ICS')
  assert.equal(professorClassInstituteCode(classItem(5, 'UNKNOWN', '', '1A', 'XX101')), null)
  assert.equal(professorClassInstituteCode(classItem(6, 'BSIT', 'Another institute', '1A', 'IT101')), null)
})

test('professor class groups retain every assignment and sort sections naturally', () => {
  const classes = [
    classItem(1, 'BSBA', '', '1A', 'BA101'),
    classItem(2, 'BSIT', '', '2B', 'IT201', 2),
    classItem(3, 'UNKNOWN', '', '1A', 'XX101'),
    classItem(4, 'BSIT', '', '1B', 'IT102'),
    classItem(5, 'BSIT', '', '1A', 'IT101'),
    classItem(6, 'BSED', '', '1A', 'ED101'),
  ]
  const groups = groupProfessorClasses(classes)
  assert.deepEqual(groups.map(group => group.code), ['ICS', 'ITE', 'IBE', 'UNASSIGNED'])
  assert.deepEqual(groups[0].classes.map(item => item.id), [5, 4, 2])
  assert.deepEqual(groups.flatMap(group => group.classes.map(item => item.id)).sort(), [1, 2, 3, 4, 5, 6])
  assert.deepEqual(groupProfessorClasses(classes, 'ics').map(group => group.code), ['ICS'])
  assert.deepEqual(groupProfessorClasses(classes, 'BA101').map(group => group.code), ['IBE'])
  assert.deepEqual(groupProfessorClasses(classes, 'not offered'), [])
})
