<script setup>
import { ref, watch } from 'vue'
import { apiClient } from '../../services/apiClient'
import { gradingService } from '../grading/gradingService'
import HistoryExportMenu from '../../components/HistoryExportMenu.vue'

const props = defineProps({ studentId: { type: Number, required: true } })
const data = ref(null)
const error = ref('')
const tab = ref('overview')
const grades = ref(null)
const gradeError = ref('')
const gradeLoading = ref(false)
const gradeYear = ref('')
const gradeSemester = ref('')
let request = 0
async function loadHistory(id = props.studentId) {
  const current = ++request
  data.value = null
  error.value = ''
  grades.value = null
  gradeError.value = ''
  try {
    const response = await apiClient.get(`/students/${id}/history`)
    if (current === request) {
      data.value = response.data.data
      try {
        const gradeResponse = await gradingService.staffStudentGrades(id)
        if (current === request) {
          grades.value = gradeResponse
          gradeYear.value = String(gradeResponse.selected_term?.academic_year_id || '')
          gradeSemester.value = String(gradeResponse.selected_term?.semester_id || '')
        }
      } catch {
        if (current === request) gradeError.value = 'Unable to load published grades.'
      }
    }
  } catch {
    if (current === request) error.value = 'Unable to load academic history.'
  }
}
watch(() => props.studentId, loadHistory, { immediate: true })
const label = value => String(value || 'Not available').replaceAll('_', ' ').replace(/\b\w/g, c => c.toUpperCase())
async function loadGrades(){gradeLoading.value=true;gradeError.value='';try{grades.value=await gradingService.staffStudentGrades(props.studentId,{academic_year_id:gradeYear.value||undefined,semester_id:gradeSemester.value||undefined});gradeYear.value=String(grades.value.selected_term?.academic_year_id||'');gradeSemester.value=String(grades.value.selected_term?.semester_id||'')}catch(e){gradeError.value=e.response?.data?.message||'Unable to load published grades.'}finally{gradeLoading.value=false}}
const gradeExportParams=()=>({academic_year_id:gradeYear.value||undefined,semester_id:gradeSemester.value||undefined})
defineExpose({ showRecordActivity: () => { tab.value = 'record activity' } })
</script>

<template>
  <section class="record-card" aria-label="Connected academic history">
    <div class="academic-history-heading">
      <h2>Admission and Enrollment</h2>
      <HistoryExportMenu label="Export history" :endpoint="`/students/${studentId}/history/export`" :disabled="!data" />
    </div>
    <p v-if="error" role="alert">{{ error }} <button type="button" @click="loadHistory()">Retry</button></p>
    <p v-else-if="!data">Loading connected history…</p>
    <template v-else>
      <nav class="history-tabs" aria-label="Academic record sections">
        <button v-for="item in ['overview', 'admission', 'enrollment', 'academic history', 'grades', 'record activity']" :key="item" type="button" :aria-current="tab === item ? 'page' : undefined" @click="tab = item">{{ label(item) }}</button>
      </nav>
      <div v-if="tab === 'overview'" class="information-grid">
        <div><strong>Student number</strong><p>{{ data.overview.student_number }}</p></div>
        <div><strong>Course</strong><p>{{ data.overview.course || 'Not available' }}</p></div>
        <div><strong>Curriculum</strong><p>{{ data.overview.curriculum || 'Not available' }}</p></div>
        <div><strong>Year level</strong><p>{{ data.overview.year_level ? `Year ${data.overview.year_level}` : 'Not available' }}</p></div>
        <div><strong>{{ data.overview.section_state === 'official' ? 'Current Section' : data.overview.section_state === 'assigned_pending_finalization' ? 'Assigned Section' : 'Section' }}</strong><p>{{ data.overview.section || 'Not assigned' }}{{ data.overview.section_state === 'assigned_pending_finalization' ? ' · Pending finalization' : '' }}</p></div>
        <div><strong>Academic status</strong><p>{{ label(data.overview.academic_status) }}</p></div>
        <div><strong>Entry classification</strong><p>{{ data.entry_classification }}</p></div>
        <div><strong>Admission record</strong><p>{{ data.admission ? 'Available' : 'No linked Admission record' }}</p></div>
        <div><strong>Enrollment applications</strong><p>{{ data.applications.length }}</p></div>
        <div><strong>Academic terms</strong><p>{{ data.academic_history.length }}</p></div>
      </div>
      <div v-else-if="tab === 'admission'">
        <p v-if="!data.admission">No linked Admission record. This does not imply an unsuccessful application.</p>
        <dl v-else class="information-grid">
          <div><dt>Applicant number</dt><dd>{{ data.admission.applicant_number }}</dd></div>
          <div><dt>Cycle</dt><dd>{{ data.admission.cycle }} · {{ data.admission.cycle_year }}</dd></div>
          <div><dt>Application</dt><dd>{{ label(data.admission.status) }}</dd></div>
          <div><dt>Exam attempt / result</dt><dd>{{ data.admission.exam_attempt || '—' }} · {{ data.admission.result }}</dd></div>
          <div><dt>Recommendation</dt><dd>{{ label(data.admission.recommendation) }}</dd></div>
          <div><dt>Accepted Course</dt><dd>{{ data.admission.accepted_course || '—' }}</dd></div>
          <div><dt>Decision</dt><dd>{{ label(data.admission.decision) }}</dd></div>
          <div><dt>Converted</dt><dd>{{ data.admission.converted_at || '—' }}</dd></div>
        </dl>
      </div>
      <div v-else-if="tab === 'enrollment'">
        <p v-if="!data.applications.length">No Enrollment application is linked.</p>
        <article v-for="application in data.applications" :key="application.id" class="history-entry">
          <h3>{{ application.academic_year }} · {{ application.semester }}</h3>
          <p>{{ label(application.classification) }} · {{ label(application.status) }} · {{ application.section || 'Section unassigned' }}</p>
          <p>Course: {{ application.course }} · Finalized: {{ application.finalized_at || 'Not finalized' }}</p>
          <p v-if="application.subjects.length">{{ application.subjects.map(subject => subject.code).join(', ') }} · {{ application.total_units }} units</p>
        </article>
      </div>
      <div v-else-if="tab === 'academic history'">
        <p v-if="!data.academic_history.length">No academic enrollment history is available.</p>
        <article v-for="term in data.academic_history" :key="term.id" class="history-entry">
          <h3>{{ term.academic_year }} · {{ term.semester }}</h3>
          <p>{{ term.section }} · {{ label(term.status) }} · {{ term.total_units }} units</p>
          <p v-if="term.subjects.length">{{ term.subjects.map(subject => subject.code).join(', ') }}</p>
        </article>
      </div>
      <div v-else-if="tab === 'grades'" class="registrar-grade-history">
        <div class="grade-history-heading"><div><h3>Published Academic Grades</h3><p>Official released submission snapshots only.</p></div><HistoryExportMenu :endpoint="`/grading/staff/students/${studentId}/export`" :params="gradeExportParams" :disabled="!grades?.grades?.length && !grades?.historical_grades?.length" /></div>
        <p v-if="gradeError" role="alert">{{gradeError}} <button type="button" :disabled="gradeLoading" @click="loadGrades">Retry</button></p>
        <form v-if="grades?.terms?.length" class="grade-history-filter" @submit.prevent="loadGrades"><label>Academic Year<select v-model="gradeYear"><option v-for="term in grades.terms" :key="`year-${term.academic_year_id}`" :value="term.academic_year_id">{{term.academic_year}}</option></select></label><label>Semester<select v-model="gradeSemester"><option v-for="term in grades.terms.filter(item=>String(item.academic_year_id)===String(gradeYear))" :key="term.semester_id" :value="term.semester_id">{{term.semester}}</option></select></label><button type="submit">View Term</button></form>
        <p v-if="gradeLoading">Loading published grades…</p>
        <p v-else-if="!grades?.grades?.length">No CDM-published grades for this term. {{ grades?.historical_grades?.length ? `${grades.historical_grades.length} verified previous grade(s) appear below.` : 'There are no verified previous grades for this term either.' }}</p>
        <template v-else><p><strong>{{label(grades.summary.completion)}}</strong> · {{grades.summary.published_subjects}} / {{grades.summary.expected_subjects}} subjects · {{grades.summary.total_units}} units · GWA this term: <strong>{{grades.summary.gwa.available?grades.summary.gwa.value:grades.summary.gwa.message}}</strong><template v-if="grades.summary.cumulative_gwa"> · Cumulative GWA: <strong>{{grades.summary.cumulative_gwa.available?grades.summary.cumulative_gwa.value:grades.summary.cumulative_gwa.message}}</strong></template></p><div class="grade-history-table"><table><thead><tr><th>Subject</th><th>Professor</th><th>Section</th><th>Units</th><th>Midterm</th><th>Finals</th><th>Final Grade</th><th>Grade Point</th><th>Remarks</th><th>Published</th></tr></thead><tbody><tr v-for="grade in grades.grades" :key="grade.grade_sheet_id"><td><strong>{{grade.subject_code}}</strong><small>{{grade.subject_name}}</small></td><td>{{grade.professor}}</td><td>{{grade.section}}</td><td>{{grade.units}}</td><td>{{grade.midterm_grade}}</td><td>{{grade.finals_grade}}</td><td><strong>{{grade.final_grade}}</strong></td><td>{{grade.grade_point??'N/A'}}</td><td>{{grade.remarks??'Not configured'}}</td><td>{{grade.published_at?new Date(grade.published_at).toLocaleDateString():'—'}}</td></tr></tbody></table></div></template>
        <section class="previous-grades" aria-label="Verified previous grades">
          <h3>Previous grades <small v-if="grades?.historical_grades?.length">({{ grades.historical_grades.length }})</small></h3>
          <p>Registrar-verified grades imported from earlier records. These are separate from published CDM grade sheets.</p>
          <p v-if="gradeLoading">Loading previous grades…</p>
          <p v-else-if="!grades?.historical_grades?.length">No verified previous grades for this term.</p>
          <div v-else class="grade-history-table"><table><thead><tr><th>Subject</th><th>Final grade</th><th>Official result</th><th>Credited units</th><th>Source reference</th></tr></thead><tbody><tr v-for="record in grades.historical_grades" :key="record.id"><td><strong>{{ record.subject_code }}</strong><small>{{ record.subject_name }}</small></td><td>{{ record.final_grade }}</td><td>{{ record.official_result }}</td><td>{{ record.credited_units }}</td><td>{{ record.source_reference }}</td></tr></tbody></table></div>
        </section>
      </div>
      <div v-else>
        <p v-if="!data.record_activity?.length">No Student Records activity has been recorded.</p>
        <article v-for="activity in data.record_activity" :key="activity.id" class="history-entry">
          <h3>{{ label(activity.action) }}</h3>
          <p>{{ activity.occurred_at ? new Date(activity.occurred_at).toLocaleString() : 'Date unavailable' }} · {{ activity.staff_name || 'Staff unavailable' }} · {{ activity.staff_role || 'Role unavailable' }}</p>
          <p v-if="activity.metadata?.changed_fields?.length">Fields: {{ activity.metadata.changed_fields.map(label).join(', ') }}</p>
        </article>
      </div>
    </template>
  </section>
</template>

<style scoped>
.history-tabs { display: flex; flex-wrap: wrap; gap: .5rem; margin: 1rem 0; }
.history-tabs button { border: 1px solid var(--border-strong, var(--color-dartmouth-green)); border-radius: .5rem; background: var(--surface-2, transparent); color: var(--tab-inactive, var(--color-dartmouth-green)); padding: .45rem .7rem; cursor: pointer; }
.history-tabs button[aria-current="page"] { background: var(--accent); color: var(--text-on-accent); }
.history-entry { padding: .75rem 0; border-top: 1px solid #ddd; }
.grade-history-heading { align-items: center; display: flex; justify-content: space-between; gap: 1rem; }
.grade-history-heading h3,.grade-history-heading p { margin: .25rem 0; }
.grade-history-filter { display: flex; flex-wrap: wrap; gap: .75rem; margin: 1rem 0; }
.grade-history-filter label { display: grid; gap: .25rem; }
.grade-history-filter select,.grade-history-filter button,.grade-history-heading button { background: var(--surface-primary,#fff); border: 1px solid var(--border-color,#ccd5df); border-radius: .5rem; color: inherit; padding: .55rem .7rem; }
.grade-history-table { overflow: auto; }
.grade-history-table table { border-collapse: collapse; min-width: 850px; width: 100%; }
.grade-history-table th,.grade-history-table td { border-bottom: 1px solid var(--border-color,#ddd); padding: .6rem; text-align: left; }
.grade-history-table small { color: var(--text-secondary,#667085); display: block; }
.previous-grades { margin-top: 1.5rem; padding-top: 1rem; border-top: 1px solid var(--border-color,#ddd); }
.previous-grades h3 { margin: 0; }
.previous-grades p { margin: .4rem 0 1rem; }
.previous-grades table { min-width: 600px; }
.academic-history-heading { align-items: center; display: flex; flex-wrap: wrap; gap: 12px; justify-content: space-between; }
.academic-history-heading h2 { margin: 0; }
.information-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: 2rem; margin: 0; }
.information-grid > div { min-width: 0; padding: .8rem 0; border-bottom: 1px solid var(--sp-border, var(--border-color, #ddd)); }
.information-grid strong, .information-grid dt { display: block; color: var(--sp-muted, var(--text-secondary, #667085)); font-size: .78rem; font-weight: 700; }
.information-grid p, .information-grid dd { margin: .3rem 0 0; color: var(--sp-ink, inherit); font-size: .94rem; line-height: 1.4; overflow-wrap: anywhere; }
@media (max-width: 700px) {
  .information-grid { grid-template-columns: minmax(0, 1fr); }
}
</style>
