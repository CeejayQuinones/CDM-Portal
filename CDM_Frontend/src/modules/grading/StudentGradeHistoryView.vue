<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { clientPlatform } from '../../config/clientPlatform'
import { gradingError, gradingService } from './gradingService'
import HistoryExportMenu from '../../components/HistoryExportMenu.vue'
import './grading.css'

const route = useRoute()
const router = useRouter()
const students = ref([])
const courses = ref([])
const loading = ref(true)
const detailLoading = ref(false)
const error = ref('')
const selectedStudent = ref(null)
const grades = ref(null)
const gradeYear = ref('')
const gradeSemester = ref('')
const filters = reactive({ search: '', course: '', year_level: '', section: '' })
const pagination = reactive({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0 })

const semesters = computed(() =>
  (grades.value?.terms || []).filter((term) => String(term.academic_year_id) === String(gradeYear.value)),
)
const resultLabel = computed(() =>
  pagination.total ? `${pagination.from}–${pagination.to} of ${pagination.total} students` : '0 students',
)
const label = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
const formatDate = (value) => value ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(new Date(value)) : '—'

async function loadStudents(page = 1) {
  loading.value = true
  error.value = ''
  try {
    const response = await gradingService.students({ ...filters, page })
    students.value = response.data
    Object.assign(pagination, response.meta)
  } catch (requestError) {
    students.value = []
    error.value = gradingError(requestError)
  } finally {
    loading.value = false
  }
}

async function loadOptions() {
  try {
    const options = await gradingService.studentOptions()
    courses.value = options.courses || []
  } catch {
    courses.value = []
  }
}

function resetFilters() {
  Object.assign(filters, { search: '', course: '', year_level: '', section: '' })
  loadStudents(1)
}

function changeYear() {
  gradeSemester.value = String(semesters.value[0]?.semester_id || '')
}

async function openStudent(student, preserveTerm = false) {
  selectedStudent.value = student
  detailLoading.value = true
  error.value = ''
  try {
    const params = preserveTerm
      ? { academic_year_id: gradeYear.value || undefined, semester_id: gradeSemester.value || undefined }
      : {}
    grades.value = await gradingService.staffStudentGrades(student.id, params)
    gradeYear.value = String(grades.value.selected_term?.academic_year_id || '')
    gradeSemester.value = String(grades.value.selected_term?.semester_id || '')
  } catch (requestError) {
    grades.value = null
    error.value = gradingError(requestError)
  } finally {
    detailLoading.value = false
  }
}

function closeStudent() {
  selectedStudent.value = null
  grades.value = null
  gradeYear.value = ''
  gradeSemester.value = ''
}

// The grade summary for the selected term, as PDF, Excel or CSV.
const gradeExportParams = () => ({
  academic_year_id: gradeYear.value || undefined,
  semester_id: gradeSemester.value || undefined,
})

// "All grades": every student's grades in one list, with the directory filters plus term,
// subject, result and source. The export uses the filters applied by the last search.
const view = ref(route.query.view === 'all' ? 'all' : 'students')
const allFilters = reactive({ academic_year_id: '', semester_id: '', subject: '', result: '', source: '' })
const allRows = ref([])
const allLoading = ref(false)
const allLoaded = ref(false)
const allMeta = reactive({ current_page: 1, last_page: 1, total: 0, from: 0, to: 0, students: 0 })
const termOptions = ref({ academic_years: [], semesters: [] })
const appliedAllFilters = ref({})
const allResultLabel = computed(() => allMeta.total
  ? `${allMeta.from.toLocaleString()}–${allMeta.to.toLocaleString()} of ${allMeta.total.toLocaleString()} grades · ${allMeta.students.toLocaleString()} ${allMeta.students === 1 ? 'student' : 'students'}`
  : '0 grades')
const compact = (values) => Object.fromEntries(Object.entries(values).filter(([, value]) => value !== '' && value !== null && value !== undefined))

async function loadAllGrades(page = 1) {
  allLoading.value = true
  error.value = ''
  appliedAllFilters.value = compact({ ...filters, ...allFilters })
  try {
    const response = await gradingService.allGrades({ ...appliedAllFilters.value, page })
    allRows.value = response.data
    Object.assign(allMeta, response.meta)
    termOptions.value = response.options || termOptions.value
    allLoaded.value = true
  } catch (requestError) {
    allRows.value = []
    error.value = gradingError(requestError)
  } finally {
    allLoading.value = false
  }
}

function resetAllFilters() {
  Object.assign(filters, { search: '', course: '', year_level: '', section: '' })
  Object.assign(allFilters, { academic_year_id: '', semester_id: '', subject: '', result: '', source: '' })
  loadAllGrades(1)
}

function switchView(next) {
  if (view.value === next) return
  view.value = next
  closeStudent()
  router.replace({ query: { ...route.query, view: next === 'all' ? 'all' : undefined } })
  if (next === 'all' && !allLoaded.value) loadAllGrades(1)
  if (next === 'students') loadStudents(1)
}

function openStudentFromGrade(row) {
  view.value = 'students'
  router.replace({ query: { ...route.query, view: undefined } })
  openStudent({ id: row.student_id, full_name: row.student_name, student_number: row.student_number, course: { code: row.program } })
}

const resultTone = (result) => ({ passed: 'approved', failed: 'rejected', incomplete: 'pending' }[String(result || '').toLowerCase()] || 'draft')

onMounted(() => Promise.all([view.value === 'all' ? loadAllGrades() : loadStudents(), loadOptions()]))
</script>

<template>
  <main class="grading-page grade-history-page">
    <header class="grading-hero">
      <div>
        <p class="grading-eyebrow">Official academic records</p>
        <h1>Student Grade History</h1>
        <p>Review published CDM grade sheets and verified grades imported from earlier records.</p>
      </div>
    </header>

    <p v-if="error" class="grading-alert error" role="alert">{{ error }}</p>

    <nav v-if="!selectedStudent" :class="[clientPlatform === 'desktop' ? 'registrar-configuration-tabs' : 'grading-tabs', 'grade-history-views']" aria-label="Grade history view">
      <button type="button" :class="{ active: view === 'students' }" :aria-current="view === 'students' ? 'page' : undefined" @click="switchView('students')">By student</button>
      <button type="button" :class="{ active: view === 'all' }" :aria-current="view === 'all' ? 'page' : undefined" @click="switchView('all')">All grades</button>
    </nav>

    <template v-if="!selectedStudent && view === 'all'">
      <form class="grading-review-filters grade-history-directory-filters grade-history-all-filters" @submit.prevent="loadAllGrades(1)">
        <label class="grade-history-search">Student name / number
          <input v-model.trim="filters.search" type="search" placeholder="Search student name or number">
        </label>
        <label>Program
          <select v-model="filters.course">
            <option value="">All programs</option>
            <option v-for="course in courses" :key="course.id" :value="course.id">{{ course.course_code }} — {{ course.course_name }}</option>
          </select>
        </label>
        <label>Year Level
          <select v-model="filters.year_level">
            <option value="">All year levels</option>
            <option v-for="level in 4" :key="level" :value="level">Year {{ level }}</option>
          </select>
        </label>
        <label>Section<input v-model.trim="filters.section" placeholder="Section name"></label>
        <label>Academic Year
          <select v-model="allFilters.academic_year_id">
            <option value="">All years</option>
            <option v-for="year in termOptions.academic_years" :key="year.id" :value="year.id">{{ year.school_year }}</option>
          </select>
        </label>
        <label>Semester
          <select v-model="allFilters.semester_id">
            <option value="">All semesters</option>
            <option v-for="semester in termOptions.semesters" :key="semester.id" :value="semester.id">{{ semester.semester_name }}</option>
          </select>
        </label>
        <label>Subject<input v-model.trim="allFilters.subject" placeholder="Code or name"></label>
        <label>Result
          <select v-model="allFilters.result">
            <option value="">All results</option>
            <option value="passed">Passed</option>
            <option value="failed">Failed</option>
            <option value="incomplete">Incomplete</option>
          </select>
        </label>
        <label>Source
          <select v-model="allFilters.source">
            <option value="">All sources</option>
            <option value="cdm">CDM grade sheets only</option>
            <option value="previous">Previous records only</option>
          </select>
        </label>
        <div class="grade-history-filter-actions">
          <button class="grading-button primary" :disabled="allLoading">Search</button>
          <button class="grading-button secondary" type="button" :disabled="allLoading" @click="resetAllFilters">Reset</button>
        </div>
      </form>

      <section class="grade-history-directory" aria-live="polite">
        <header class="grade-history-all-header">
          <strong>{{ allLoading ? 'Loading grades…' : allResultLabel }}</strong>
          <HistoryExportMenu endpoint="/grading/staff/grades/export" :params="() => appliedAllFilters" :disabled="allLoading || !allMeta.total" />
        </header>
        <div v-if="allLoading && !allRows.length" class="grading-skeleton grade-history-list-skeleton" aria-label="Loading grades">
          <span v-for="item in 5" :key="item" class="grading-skeleton-line"></span>
        </div>
        <div v-else-if="!allRows.length" class="grading-state">
          <strong>No grades match</strong>
          <span>Published CDM grade sheets and verified previous records appear here. Try other filters.</span>
        </div>
        <div v-else class="grading-table-wrap grade-history-directory-table grade-history-all-table">
          <table>
            <thead><tr><th>Student</th><th>Program</th><th>Term</th><th>Subject</th><th>Units</th><th>Final Grade</th><th>Grade Point</th><th>Result</th><th>Source</th></tr></thead>
            <tbody>
              <tr v-for="row in allRows" :key="row.id">
                <td><button class="grade-history-student-link" type="button" :title="`Open ${row.student_name}'s grade history`" @click="openStudentFromGrade(row)"><strong>{{ row.student_name }}</strong><small>{{ row.student_number }}</small></button></td>
                <td>{{ row.program || '—' }}<small v-if="row.year_level">Year {{ row.year_level }}<template v-if="row.section"> · {{ row.section }}</template></small></td>
                <td>{{ row.academic_year || '—' }}<small>{{ row.semester }}</small></td>
                <td><strong>{{ row.subject_code }}</strong><small>{{ row.subject_name }}</small></td>
                <td>{{ row.units }}</td>
                <td><strong>{{ row.final_grade ?? '—' }}</strong></td>
                <td>{{ row.grade_point ?? '—' }}</td>
                <td><span class="status-badge" :data-status="resultTone(row.result)">{{ row.result || 'Not set' }}</span></td>
                <td>{{ row.source === 'cdm' ? 'Grade sheet' : 'Previous record' }}<small v-if="row.source === 'cdm' ? row.professor : row.reference">{{ row.source === 'cdm' ? row.professor : row.reference }}</small></td>
              </tr>
            </tbody>
          </table>
        </div>
        <footer v-if="allMeta.last_page > 1" class="grade-history-pagination">
          <button type="button" :disabled="allLoading || allMeta.current_page <= 1" @click="loadAllGrades(allMeta.current_page - 1)">Previous</button>
          <span>Page {{ allMeta.current_page }} of {{ allMeta.last_page }}</span>
          <button type="button" :disabled="allLoading || allMeta.current_page >= allMeta.last_page" @click="loadAllGrades(allMeta.current_page + 1)">Next</button>
        </footer>
      </section>
    </template>

    <template v-else-if="!selectedStudent">
      <form class="grading-review-filters grade-history-directory-filters" @submit.prevent="loadStudents(1)">
        <label class="grade-history-search">Student name / number
          <input v-model.trim="filters.search" type="search" placeholder="Search student name or number">
        </label>
        <label>Program
          <select v-model="filters.course">
            <option value="">All programs</option>
            <option v-for="course in courses" :key="course.id" :value="course.id">
              {{ course.course_code }} — {{ course.course_name }}
            </option>
          </select>
        </label>
        <label>Year Level
          <select v-model="filters.year_level">
            <option value="">All year levels</option>
            <option v-for="level in 4" :key="level" :value="level">Year {{ level }}</option>
          </select>
        </label>
        <label>Section
          <input v-model.trim="filters.section" placeholder="Section name">
        </label>
        <div class="grade-history-filter-actions">
          <button class="grading-button primary" :disabled="loading">Search</button>
          <button class="grading-button secondary" type="button" :disabled="loading" @click="resetFilters">Reset</button>
        </div>
      </form>

      <section class="grade-history-directory" aria-live="polite">
        <header><strong>{{ loading ? 'Loading students…' : resultLabel }}</strong></header>
        <div v-if="loading" class="grading-skeleton grade-history-list-skeleton" aria-label="Loading student grade history">
          <span v-for="item in 5" :key="item" class="grading-skeleton-line"></span>
        </div>
        <div v-else-if="!students.length" class="grading-state">
          <strong>No matching students</strong>
          <span>Try changing the student, program, year-level, or section filters.</span>
        </div>
        <div v-else class="grading-table-wrap grade-history-directory-table">
          <table>
            <thead><tr><th>Student Number</th><th>Student Name</th><th>Program</th><th>Year Level</th><th>Current / Latest Section</th><th>Action</th></tr></thead>
            <tbody>
              <tr v-for="student in students" :key="student.id">
                <td>{{ student.student_number }}</td>
                <td><strong>{{ student.full_name }}</strong></td>
                <td>{{ student.current_enrollment?.course?.code || student.course?.code || 'Not assigned' }}</td>
                <td>Year {{ student.current_enrollment?.year_level || student.year_level }}</td>
                <td>{{ student.current_section || 'Not assigned' }}</td>
                <td><button class="grade-history-open" type="button" @click="openStudent(student)">View Grades</button></td>
              </tr>
            </tbody>
          </table>
        </div>
        <footer v-if="pagination.last_page > 1" class="grade-history-pagination">
          <button type="button" :disabled="loading || pagination.current_page <= 1" @click="loadStudents(pagination.current_page - 1)">Previous</button>
          <span>Page {{ pagination.current_page }} of {{ pagination.last_page }}</span>
          <button type="button" :disabled="loading || pagination.current_page >= pagination.last_page" @click="loadStudents(pagination.current_page + 1)">Next</button>
        </footer>
      </section>
    </template>

    <template v-else>
      <button class="grading-back" type="button" @click="closeStudent">← Back to student search</button>
      <section class="grade-history-student-heading">
        <div>
          <p class="grading-eyebrow">Academic grade history</p>
          <h2>{{ selectedStudent.full_name }}</h2>
          <p>{{ selectedStudent.student_number }} · {{ selectedStudent.current_enrollment?.course?.code || selectedStudent.course?.code || 'Program not assigned' }}</p>
        </div>
        <HistoryExportMenu
          :endpoint="`/grading/staff/students/${selectedStudent.id}/export`"
          :params="gradeExportParams"
          :disabled="!grades?.grades?.length && !grades?.historical_grades?.length"
        />
      </section>

      <form v-if="grades?.terms?.length" class="grading-review-filters student-term-filter" @submit.prevent="openStudent(selectedStudent, true)">
        <label>Academic Year
          <select v-model="gradeYear" @change="changeYear">
            <option v-for="term in grades.terms" :key="`year-${term.academic_year_id}`" :value="term.academic_year_id">{{ term.academic_year }}</option>
          </select>
        </label>
        <label>Semester
          <select v-model="gradeSemester">
            <option v-for="term in semesters" :key="term.semester_id" :value="term.semester_id">{{ term.semester }}</option>
          </select>
        </label>
        <button class="grading-button primary" :disabled="detailLoading">View Term</button>
      </form>

      <div v-if="detailLoading" class="grading-state">Loading published grades…</div>
      <div v-else-if="!grades?.grades?.length" class="grading-state">
        <strong>No published grades</strong>
        <span>No CDM-published grades for this term. {{ grades?.historical_grades?.length ? `${grades.historical_grades.length} verified previous grade(s) appear below.` : 'There are no verified previous grades for this term either.' }}</span>
      </div>
      <template v-else>
        <section class="grading-summary grade-history-summary">
          <div><small>Academic Year</small><strong>{{ grades.selected_term?.academic_year }}</strong></div>
          <div><small>Semester</small><strong>{{ grades.selected_term?.semester }}</strong></div>
          <div><small>Published / Enrolled</small><strong>{{ grades.summary.published_subjects }} / {{ grades.summary.expected_subjects }}</strong></div>
          <div><small>Completion</small><strong>{{ label(grades.summary.completion) }}</strong></div>
        </section>
        <div class="grading-table-wrap grade-history-detail-table">
          <table>
            <thead><tr><th>Subject Code</th><th>Subject Name</th><th>Units</th><th>Professor</th><th>Section</th><th>Midterm</th><th>Finals</th><th>Final Grade</th><th>Grade Point</th><th>Remarks</th><th>Published At</th></tr></thead>
            <tbody>
              <tr v-for="grade in grades.grades" :key="grade.grade_sheet_id">
                <td><strong>{{ grade.subject_code }}</strong></td><td>{{ grade.subject_name }}</td><td>{{ grade.units }}</td><td>{{ grade.professor }}</td><td>{{ grade.section }}</td><td>{{ grade.midterm_grade }}</td><td>{{ grade.finals_grade }}</td><td><strong>{{ grade.final_grade }}</strong></td><td>{{ grade.grade_point ?? 'N/A' }}</td><td>{{ grade.remarks ?? 'Not configured' }}</td><td>{{ formatDate(grade.published_at) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </template>
      <section class="grade-history-previous" aria-label="Verified previous grades">
        <div>
          <p class="grading-eyebrow">Registrar-verified records</p>
          <h3>Previous grades <small v-if="grades?.historical_grades?.length">({{ grades.historical_grades.length }})</small></h3>
          <p>Imported grades are separate from CDM-published professor grade sheets.</p>
        </div>
        <p v-if="detailLoading">Loading previous grades…</p>
        <p v-else-if="!grades?.historical_grades?.length">No verified previous grades for this term.</p>
        <div v-else class="grading-table-wrap grade-history-detail-table">
          <table>
            <thead><tr><th>Subject</th><th>Final grade</th><th>Official result</th><th>Credited units</th><th>Source reference</th></tr></thead>
            <tbody><tr v-for="record in grades.historical_grades" :key="record.id"><td><strong>{{ record.subject_code }}</strong><br>{{ record.subject_name }}</td><td>{{ record.final_grade }}</td><td>{{ record.official_result }}</td><td>{{ record.credited_units }}</td><td>{{ record.source_reference }}</td></tr></tbody>
          </table>
        </div>
      </section>
    </template>
  </main>
</template>

<style scoped>
.grade-history-previous { display: grid; gap: 12px; margin-top: 20px; padding: 20px; border: 1px solid var(--color-border, #dce4e0); border-radius: 16px; background: var(--color-surface, #fff); }
.grade-history-previous h3, .grade-history-previous p { margin: 0; }
.grade-history-previous table { min-width: 580px; }
.grade-history-views { margin-bottom: 14px; }
.grade-history-all-filters { grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); }
.grade-history-all-filters .grade-history-filter-actions { align-self: end; }
.grade-history-all-header { align-items: center; display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; }
.grade-history-all-table table { min-width: 980px; }
.grade-history-all-table td small { color: var(--ledger-muted, var(--color-muted, #646960)); display: block; font-size: .78rem; margin-top: 2px; }
/* A name that opens the student's history: plain text, not a boxed button (desktop buttons are boxed globally). */
.grade-history-all-table td .grade-history-student-link { all: unset; box-sizing: border-box; cursor: pointer; display: grid; gap: 2px; text-align: left; }
.grade-history-all-table td .grade-history-student-link:focus-visible { border-radius: 3px; outline: 2px solid var(--ledger-green, #0e5e3d); outline-offset: 3px; }
.grade-history-student-link:hover strong { color: var(--ledger-green, var(--color-dartmouth-green, #0e5e3d)); text-decoration: underline; text-underline-offset: 3px; }
</style>
