<script setup>
import StatusToast from '../../components/StatusToast.vue'
// Registrar Staff / Admin queue for subject petitions (Enrollment → Petitions).
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { apiClient } from '../../services/apiClient'
import HistoryExportMenu from '../../components/HistoryExportMenu.vue'
import { safeError } from './enrollment'
import { PETITIONS_API, PETITIONS_EXPORT_API, PETITION_STATUSES, PETITION_TYPES, REOPEN_REASON_MIN, announcePetitionChange, filtersFromQuery, isRetake, petitionTypeLabel, reopenPetitionUrl, reviewPetitionUrl, statusLabel, studentName, termName } from './petitions'

const emit = defineEmits(['open-classes'])

const route = useRoute()
const defaultFilters = () => ({ search: '', status: 'pending', petition_type: '', course_id: '', period_id: '', sort: 'oldest' })
const initialFilters = { ...defaultFilters(), ...filtersFromQuery(route.query) }

const queue = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const page = ref(1)
const draftFilters = ref({ ...initialFilters })
const appliedFilters = ref({ ...initialFilters })
const filterOptions = ref({ courses: [], periods: [] })
const counts = ref({ pending: 0, endorsed: 0, declined: 0, withdrawn: 0 })
const reviewingId = ref(null)
const reviewNote = ref('')
const reviewError = ref('')
const reopenOpen = ref(false)
const reopenReason = ref('')
let requestSequence = 0
let searchTimer

const statusOptions = computed(() => [
  ...PETITION_STATUSES.map(item => ({ ...item, count: counts.value[item.value] || 0 })),
  { value: '', label: 'All requests', count: PETITION_STATUSES.reduce((total, item) => total + (counts.value[item.value] || 0), 0) },
])
const advancedFilterCount = computed(() => {
  const { petition_type, course_id, period_id, sort } = draftFilters.value
  return [petition_type, course_id, period_id, sort === 'newest'].filter(Boolean).length
})
const hasActiveFilters = computed(() => Boolean(draftFilters.value.search.trim() || draftFilters.value.status !== 'pending' || advancedFilterCount.value))
const isOpen = petition => reviewingId.value === petition.id
// The status badge is redundant when the list is already filtered to that status.
const showStatusBadge = petition => appliedFilters.value.status === '' || petition.status !== appliedFilters.value.status
const submittedAt = value => value ? new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : ''
const reviewerName = petition => [petition.reviewer?.profile?.first_name, petition.reviewer?.profile?.last_name].filter(Boolean).join(' ') || petition.reviewer?.username || ''
const reopenReady = computed(() => reopenReason.value.trim().length >= REOPEN_REASON_MIN)
// The export uses the filters already applied to the list, never half-typed ones.
const exportParams = () => Object.fromEntries(Object.entries(appliedFilters.value).filter(([, value]) => value !== '' && value != null))

async function load() {
  const sequence = ++requestSequence
  loading.value = true
  error.value = ''
  try {
    const response = await apiClient.get(PETITIONS_API, { params: { page: page.value, ...appliedFilters.value } })
    if (sequence !== requestSequence) return
    queue.value = response.data.data
    filterOptions.value = response.data.filters || filterOptions.value
    counts.value = response.data.counts || counts.value
    // Keep the open review only if that petition is still on this page.
    if (reviewingId.value && !queue.value.data.some(petition => petition.id === reviewingId.value)) closeReview()
  } catch (cause) {
    if (sequence === requestSequence) error.value = safeError(cause)
  } finally {
    if (sequence === requestSequence) loading.value = false
  }
}

function applyFilters() {
  clearTimeout(searchTimer)
  appliedFilters.value = { ...draftFilters.value, search: draftFilters.value.search.trim() }
  page.value = 1
  closeReview()
  load()
}
function queueSearch() {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(applyFilters, 300)
}
function resetFilters() {
  draftFilters.value = defaultFilters()
  applyFilters()
}
function goToPage(next) {
  page.value = next
  load()
}

function closeReview() {
  reviewingId.value = null
  reviewNote.value = ''
  reviewError.value = ''
  reopenOpen.value = false
  reopenReason.value = ''
}
async function toggleReview(petition) {
  if (saving.value) return
  const wasOpen = isOpen(petition)
  closeReview()
  if (wasOpen) return
  reviewingId.value = petition.id
  await nextTick()
  document.getElementById?.(`petition-review-${petition.id}`)?.scrollIntoView?.({ block: 'nearest', behavior: 'smooth' })
}
async function decide(decision) {
  if (!reviewingId.value || saving.value) return
  saving.value = true
  notice.value = ''
  reviewError.value = ''
  try {
    await apiClient.patch(reviewPetitionUrl(reviewingId.value), { decision, review_note: reviewNote.value.trim() || null })
    notice.value = decision === 'endorsed'
      ? 'Petition endorsed. Open Petition classes to set up a class and add the student.'
      : 'Petition declined. The student can send it again this term.'
    closeReview()
    announcePetitionChange()
    await load()
  } catch (cause) {
    reviewError.value = safeError(cause)
  } finally {
    saving.value = false
  }
}

async function reopen() {
  if (!reviewingId.value || saving.value || !reopenReady.value) return
  saving.value = true
  notice.value = ''
  reviewError.value = ''
  try {
    await apiClient.patch(reopenPetitionUrl(reviewingId.value), { reason: reopenReason.value.trim() })
    notice.value = 'Petition reopened. It is waiting for review again, and the student was notified.'
    closeReview()
    announcePetitionChange()
    await load()
  } catch (cause) {
    reviewError.value = safeError(cause)
  } finally {
    saving.value = false
  }
}

onMounted(load)
onBeforeUnmount(() => { clearTimeout(searchTimer); requestSequence++ })
</script>

<template>
  <section class="en-card en-petitions en-petitions--staff" aria-label="Subject petitions">
    <p v-if="error" class="en-petitions-error" role="alert">{{ error }}</p>
    <StatusToast v-model="notice" />
    <p v-if="loading && !queue" role="status">Loading petitions…</p>

    <template v-if="queue">
      <div class="en-petitions-toolbar">
        <label class="en-petitions-search">Search petitions
          <input v-model="draftFilters.search" type="search" maxlength="100" placeholder="Student or subject" autocomplete="off" @input="queueSearch" @keyup.enter="applyFilters">
        </label>
        <label class="en-petitions-status">Status
          <select v-model="draftFilters.status" @change="applyFilters">
            <option v-for="item in statusOptions" :key="item.label" :value="item.value">{{ item.label }} ({{ item.count }})</option>
          </select>
        </label>
        <button v-if="hasActiveFilters" type="button" class="en-petitions-clear" :disabled="loading" @click="resetFilters">Clear</button>
      </div>

      <details class="en-petitions-more">
        <summary>More filters <span v-if="advancedFilterCount">{{ advancedFilterCount }}</span></summary>
        <div class="en-petitions-more-grid">
          <label>Request type
            <select v-model="draftFilters.petition_type" @change="applyFilters">
              <option value="">All types</option>
              <option v-for="item in PETITION_TYPES" :key="item.value" :value="item.value">{{ item.label }}</option>
            </select>
          </label>
          <label>Program
            <select v-model="draftFilters.course_id" @change="applyFilters">
              <option value="">All programs</option>
              <option v-for="course in filterOptions.courses" :key="course.id" :value="course.id">{{ course.course_code }} — {{ course.course_name }}</option>
            </select>
          </label>
          <label>Academic term
            <select v-model="draftFilters.period_id" @change="applyFilters">
              <option value="">All terms</option>
              <option v-for="period in filterOptions.periods" :key="period.id" :value="period.id">{{ termName(period) }}</option>
            </select>
          </label>
          <label>Order
            <select v-model="draftFilters.sort" @change="applyFilters">
              <option value="oldest">Oldest first</option>
              <option value="newest">Newest first</option>
            </select>
          </label>
        </div>
      </details>

      <div class="en-petitions-results">
        <strong>{{ queue.total }} {{ queue.total === 1 ? 'request' : 'requests' }}</strong>
        <div class="en-petitions-results-actions">
          <button type="button" class="en-petitions-refresh" :disabled="loading" @click="load">Refresh</button>
          <HistoryExportMenu :endpoint="PETITIONS_EXPORT_API" :params="exportParams" :disabled="loading || !queue.total" />
        </div>
      </div>
      <p v-if="!queue.data.length" class="en-petitions-muted en-petitions-empty">No requests match. Try a different search or status.</p>

      <div v-for="petition in queue.data" :key="petition.id" class="en-petitions-entry">
        <button
          type="button"
          class="en-petitions-row-trigger"
          :aria-controls="isOpen(petition) ? `petition-review-${petition.id}` : undefined"
          :aria-expanded="isOpen(petition)"
          :aria-label="`${isOpen(petition) ? 'Close' : 'Open'} ${petition.subject?.subject_code || 'subject'} petition for ${petition.student?.student_number || 'student'}`"
          @click="toggleReview(petition)"
        >
          <span class="en-petitions-row-copy">
            <span><strong>{{ petition.subject?.subject_code }}</strong> · {{ petition.subject?.subject_name }}</span>
            <small>{{ studentName(petition.student) }} · {{ petition.student?.student_number }}<template v-if="petition.student?.course?.course_code"> · {{ petition.student.course.course_code }}</template></small>
          </span>
          <span class="en-petitions-row-end">
            <span v-if="petition.resubmissions" class="en-petitions-again">Sent again</span>
            <span v-if="showStatusBadge(petition)" class="en-badge" :data-status="petition.status">{{ statusLabel(petition.status) }}</span>
            <span aria-hidden="true" class="en-petitions-chevron">{{ isOpen(petition) ? '−' : '+' }}</span>
          </span>
        </button>

        <div v-if="isOpen(petition)" :id="`petition-review-${petition.id}`" class="en-petitions-review" role="region" :aria-label="`Details for ${petition.subject?.subject_code || 'subject'} petition`">
          <p class="en-petitions-detail-meta">
            {{ petitionTypeLabel(petition) }} · {{ termName(petition.period) }}<template v-if="petition.submitted_at || petition.created_at"> · Submitted {{ submittedAt(petition.submitted_at || petition.created_at) }}</template><template v-if="petition.resubmissions"> · Sent again {{ petition.resubmissions }} {{ petition.resubmissions === 1 ? 'time' : 'times' }}</template>
          </p>
          <p v-if="petition.reason"><strong>Student's reason:</strong> {{ petition.reason }}</p>
          <p v-if="isRetake(petition)">Evidence: {{ petition.failure_source_type === 'verified_historical' ? 'Registrar-verified historical grade' : 'Recorded enrollment result' }}</p>
          <p v-if="petition.review_note"><strong>Review note:</strong> {{ petition.review_note }}</p>
          <p v-if="petition.reviewed_at"><strong>Decided:</strong> {{ submittedAt(petition.reviewed_at) }}<template v-if="reviewerName(petition)"> by {{ reviewerName(petition) }}</template></p>
          <p v-if="petition.added_class" class="en-petitions-class">In class {{ petition.added_class.section || '' }} through this petition.</p>

          <details v-if="petition.activity?.length" class="en-petitions-activity">
            <summary>Activity ({{ petition.activity.length }})</summary>
            <ol>
              <li v-for="(event, index) in petition.activity" :key="index">
                <strong>{{ event.label }}</strong>
                <span>{{ submittedAt(event.at) }}<template v-if="event.actor"> · {{ event.actor }}</template></span>
              </li>
            </ol>
          </details>

          <p v-if="reviewError" class="en-petitions-error" role="alert">{{ reviewError }}</p>
          <template v-if="petition.status === 'pending'">
            <p class="en-petitions-caution">Endorsing does not enroll the student. After endorsing, set up a class and add the student in Petition classes.</p>
            <label>Review note (optional)
              <textarea v-model="reviewNote" maxlength="1000" rows="2" :disabled="saving" />
            </label>
            <div class="en-petitions-actions">
              <button type="button" :disabled="saving" @click="decide('declined')">Decline</button>
              <button type="button" class="en-petitions-primary" :disabled="saving" @click="decide('endorsed')">Endorse request</button>
            </div>
          </template>
          <template v-else-if="petition.status === 'endorsed' || petition.status === 'declined'">
            <div class="en-petitions-actions">
              <button v-if="petition.status === 'endorsed'" type="button" class="en-petitions-primary" @click="emit('open-classes', petition)">Open Petition classes</button>
              <button type="button" :aria-expanded="reopenOpen ? 'true' : 'false'" :aria-controls="`petition-reopen-${petition.id}`" :disabled="saving || Boolean(petition.added_class)" @click="reopenOpen = !reopenOpen">{{ reopenOpen ? 'Cancel reopen' : 'Reopen for review' }}</button>
            </div>
            <p v-if="petition.added_class" class="en-petitions-caution">To reopen, first drop the subject in Petition classes.</p>
            <form v-if="reopenOpen" :id="`petition-reopen-${petition.id}`" class="en-petitions-reopen" @submit.prevent="reopen">
              <label>Why reopen? (shown to the student)
                <textarea v-model="reopenReason" maxlength="1000" rows="2" :minlength="REOPEN_REASON_MIN" required :disabled="saving" placeholder="e.g. Grade record was corrected" />
              </label>
              <small v-if="reopenReason.trim() && !reopenReady" class="en-petitions-muted">Write at least {{ REOPEN_REASON_MIN }} characters.</small>
              <div class="en-petitions-actions">
                <button type="submit" class="en-petitions-primary" :disabled="saving || !reopenReady">Reopen petition</button>
              </div>
            </form>
          </template>
          <p v-else-if="petition.status === 'withdrawn'" class="en-petitions-caution">The student withdrew this request. Only the student can send it again.</p>
        </div>
      </div>

      <div v-if="queue.last_page > 1" class="en-petitions-pages">
        <button type="button" :disabled="page <= 1 || loading" @click="goToPage(page - 1)">Previous</button>
        <span>Page {{ page }} of {{ queue.last_page }}</span>
        <button type="button" :disabled="page >= queue.last_page || loading" @click="goToPage(page + 1)">Next</button>
      </div>
    </template>
  </section>
</template>

<style scoped src="./petitions.css"></style>
