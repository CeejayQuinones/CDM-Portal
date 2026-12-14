<script setup>
// Grade Submission: a read-only list of what this Professor has sent to the Registrar (Midterm and Final grades),
// with dates and where each stands. Submitting happens on Grade Entry (Submit to Registrar sends both together).
import { computed, onMounted, ref } from 'vue'
import WebsiteLoadingState from '../../components/website/WebsiteLoadingState.vue'
import HowToUseGuide from '../../components/HowToUseGuide.vue'
import { gradingError, gradingService } from './gradingService'
import { submissionBucket, submissionTracks } from './gradeSubmissionList.js'
import './grading.css'

const loading = ref(true), error = ref(''), submissions = ref([]), filter = ref('all'), search = ref('')
const guideInstructions = [
  'See the Midterm and Final submissions already sent to the Registrar and their review status.',
  'Filter by status or search for a subject, section, or program.',
  'Open a class in Grade Entry to inspect it or correct grades the Registrar returned.',
]
const guideSteps = [
  { selector: '.grade-entry-header', title: 'Submission history', description: 'This page tracks what you have sent. Submit grades from Grade Entry.' },
  { selector: '.submission-list-toolbar', title: 'Filter and search', description: 'Select a review status or search for a class. Filters appear once you have submissions.' },
  { selector: '.submission-card', title: 'Review each submission', description: 'Read the Midterm and Final timelines, the Registrar decision, and any reason for a return.' },
  { selector: '.submission-card-open', title: 'Open Grade Entry', description: 'Inspect a submitted class or correct a rejected sheet in Grade Entry.' },
]
const FILTERS = [
  { key: 'all', label: 'All' },
  { key: 'waiting', label: 'Waiting for review' },
  { key: 'rejected', label: 'Rejected' },
  { key: 'approved', label: 'Approved' },
  { key: 'released', label: 'Released' },
]
const counts = computed(() => Object.fromEntries(FILTERS.map(item => [item.key, item.key === 'all' ? submissions.value.length : submissions.value.filter(row => submissionBucket(row) === item.key).length])))
const visible = computed(() => {
  const query = search.value.trim().toLowerCase()
  return submissions.value.filter(row => (filter.value === 'all' || submissionBucket(row) === filter.value)
    && (!query || [row.subject_code, row.subject_name, row.section, row.program, row.institute].join(' ').toLowerCase().includes(query)))
})
const fmt = value => value ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : ''

async function load() {
  loading.value = true
  error.value = ''
  try { submissions.value = await gradingService.submissions() } catch (exception) { error.value = gradingError(exception) } finally { loading.value = false }
}
onMounted(load)
</script>

<template>
  <main class="grading-page website-professor-grading grade-submission-page grade-submission-list-page">
    <header class="grade-entry-header">
      <div>
        <RouterLink class="grading-back" :to="{ name: 'grading' }">← Return to My Classes</RouterLink>
        <div class="grade-submission-title">
          <p class="grading-eyebrow">Professor grading</p>
          <h1>GRADE SUBMISSION</h1>
          <p>Everything you have sent to the Registrar, with where it stands. Submit grades from Grade Entry.</p>
        </div>
      </div>
      <nav class="grade-workflow-nav" aria-label="Professor grading workflow">
        <RouterLink :to="{ name: 'grading' }">Grade Entry</RouterLink>
        <span aria-current="page">Grade Submission</span>
      </nav>
    </header>

    <p v-if="error" class="grading-alert error" role="alert">{{ error }} <button type="button" class="grading-button secondary" @click="load">Try again</button></p>
    <WebsiteLoadingState v-if="loading" label="Loading your submissions" />

    <template v-else-if="!error">
      <section v-if="!submissions.length" class="grading-state">
        <strong>Nothing submitted yet</strong>
        <span>When you submit the Midterm and Final grades from Grade Entry, they are listed here with the Registrar's decision.</span>
        <RouterLink class="grading-button primary submission-empty-action" :to="{ name: 'grading' }">Go to Grade Entry</RouterLink>
      </section>

      <template v-else>
        <section class="submission-list-toolbar" aria-label="Filter submissions">
          <div class="submission-filter-chips" role="group" aria-label="Show">
            <button v-for="item in FILTERS" :key="item.key" type="button" :data-filter="item.key" :aria-pressed="filter === item.key ? 'true' : 'false'" @click="filter = item.key">{{ item.label }} <span>{{ counts[item.key] }}</span></button>
          </div>
          <label><span class="grading-visually-hidden">Search submissions</span><input v-model="search" type="search" placeholder="Search subject, section or program"></label>
        </section>

        <p v-if="!visible.length" class="submission-list-empty">No submissions match this filter.</p>
        <ul v-else class="submission-list" aria-label="Your submissions">
          <li v-for="row in visible" :key="row.id" class="submission-card" :data-bucket="submissionBucket(row)">
            <div class="submission-card-class">
              <p>{{ row.subject_code }} · {{ row.section }}</p>
              <h2>{{ row.subject_name }}</h2>
              <span>{{ [row.program, row.institute, [row.academic_year, row.semester].filter(Boolean).join(' · ')].filter(Boolean).join(' · ') }}</span>
            </div>
            <div class="submission-card-tracks">
              <div v-for="track in submissionTracks(row)" :key="track.title" class="submission-track" :data-tone="track.tone">
                <div class="submission-track-head"><strong>{{ track.title }}</strong><span class="submission-track-badge">{{ track.label }}</span></div>
                <dl v-if="track.steps.length"><div v-for="step in track.steps" :key="step.label"><dt>{{ step.label }}</dt><dd>{{ fmt(step.at) }}</dd></div></dl>
                <p v-else class="submission-track-none">Not submitted yet.</p>
                <p v-if="track.note" class="submission-track-note">{{ track.note }}</p>
                <p v-if="track.reason" class="submission-track-reason"><strong>Registrar's reason:</strong> {{ track.reason }}</p>
              </div>
            </div>
            <RouterLink class="submission-card-open" :to="{ name: 'grading', query: { class: row.class_id } }">{{ submissionBucket(row) === 'rejected' ? 'Correct in Grade Entry' : 'Open in Grade Entry' }} <span aria-hidden="true">→</span></RouterLink>
          </li>
        </ul>
      </template>
    </template>
    <HowToUseGuide id="professor-grade-submission-guide" title="Grade submission history" :instructions="guideInstructions" :steps="guideSteps" />
  </main>
</template>
