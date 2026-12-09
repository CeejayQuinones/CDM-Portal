<script setup>
import CDMSeal from '../../components/website/CDMSeal.vue'
import { computed } from 'vue'
import { institutionProfile } from '../../config/publicHomepage.js'
import { gradeScaleRows } from './gradeScaleRows.js'

const props = defineProps({
  classContext: { type: Object, required: true },
  currentPeriod: { type: String, required: true },
  periodState: { type: Object, required: true },
  sheetStatus: { type: String, required: true },
  studentCount: { type: Number, required: true },
  formatDate: { type: Function, required: true },
  gradeScales: { type: Array, default: () => [] },
})
const scaleRows = computed(() => gradeScaleRows(props.gradeScales))
</script>

<template>
  <section class="registrar-sheet-header" aria-labelledby="registrar-gradesheet-title">
    <div class="registrar-sheet-institution">
      <CDMSeal class="registrar-sheet-seal" />
      <div class="registrar-sheet-name">
        <span>{{institutionProfile.location}}</span>
        <strong>{{institutionProfile.name}}</strong>
        <small>Academic grade-entry workspace</small>
      </div>
      <div class="registrar-sheet-identification">
        <span>Professor working copy</span>
        <h2 id="registrar-gradesheet-title">GRADESHEET</h2>
        <small>Not an officially released record</small>
      </div>
    </div>

    <!-- Class details fill the whole height beside the vertical Grading System table: three full rows
         (class, subject, and this period's status), so no empty block is left under them. -->
    <div class="registrar-sheet-body" :class="{'has-grade-scale':scaleRows.length}">
      <dl class="registrar-sheet-academic-fields">
        <div><dt>Course / Program</dt><dd>{{classContext.program}}</dd></div>
        <div><dt>Year and Section</dt><dd>Year {{classContext.year_level}} · {{classContext.section}}</dd></div>
        <div><dt>Semester</dt><dd>{{classContext.semester}}</dd></div>
        <div><dt>Academic Year</dt><dd>{{classContext.academic_year}}</dd></div>
        <div><dt>Institute</dt><dd>{{classContext.institute||'—'}}</dd></div>
        <div><dt>Subject Code</dt><dd>{{classContext.subject_code}}</dd></div>
        <div class="registrar-sheet-field-wide"><dt>Subject Description</dt><dd>{{classContext.subject_name}}</dd></div>
        <div><dt>Total Units</dt><dd>{{classContext.units}}</dd></div>
        <div class="registrar-sheet-status-field"><dt>Current period</dt><dd>{{currentPeriod==='final'?'Final Grade':currentPeriod}}</dd></div>
        <div class="registrar-sheet-status-field"><dt>Period status</dt><dd>{{periodState.state}}</dd></div>
        <div class="registrar-sheet-status-field"><dt>{{periodState.state==='Upcoming'?'Opens':'Deadline'}}</dt><dd>{{formatDate(periodState.state==='Upcoming'?periodState.opens_at:periodState.deadline)}}</dd></div>
        <div class="registrar-sheet-status-field"><dt>Students</dt><dd>{{studentCount}}</dd></div>
        <div class="registrar-sheet-status-field"><dt>Sheet status</dt><dd>{{sheetStatus}}</dd></div>
      </dl>

      <aside v-if="scaleRows.length" class="registrar-sheet-scale" aria-labelledby="registrar-grading-system-title">
        <h3 id="registrar-grading-system-title">Grading System</h3>
        <table>
          <thead><tr><th scope="col">Range %</th><th scope="col">Grade</th><th scope="col">Remarks</th></tr></thead>
          <tbody>
            <tr v-for="row in scaleRows" :key="row.range" :data-tone="row.tone">
              <td>{{row.range}}</td><td class="registrar-sheet-scale-grade">{{row.grade}}</td>
              <td v-if="row.span" :rowspan="row.span" class="registrar-sheet-scale-remark" :data-tone="row.tone">{{row.remark}}</td>
            </tr>
          </tbody>
        </table>
      </aside>
    </div>

    <p class="registrar-sheet-note"><strong>Entry note:</strong> Scores remain draft changes until Save changes succeeds. Submit Midterm and Final grades to the Registrar with the buttons below; Grade Submission lists what you sent.</p>
  </section>
</template>
