<script setup>
import StatusToast from '../../components/StatusToast.vue'
// Student "Subject petitions" page (Enrollment → Petitions).
// One place for back subjects: where each was failed, what happens next, the class once added,
// a one-step retake request, requests to open an unoffered subject, and a tracked history.
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { apiClient } from '../../services/apiClient'
import { safeError } from './enrollment'
import { MY_PETITIONS_API, isRetake, termName, withdrawPetitionUrl } from './petitions'

const workspace = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const retakeOpen = ref(null)
const retakeReason = ref('')
const openingOpen = ref(false)
const opening = ref({ subjectId: '', reason: '' })
const historyFilter = ref('all')
const confirmWithdraw = ref(null)
const againOpen = ref(null)
const againReason = ref('')
let requestSequence = 0

const period = computed(() => workspace.value?.period || null)
const student = computed(() => workspace.value?.student || null)
const backSubjects = computed(() => workspace.value?.back_subjects || [])
const petitions = computed(() => workspace.value?.petitions || [])
const openingSubjects = computed(() => workspace.value?.subjects || [])
const retakeableIds = computed(() => new Set((workspace.value?.retake_subjects || []).map(subject => subject.id)))
const openingIds = computed(() => new Set(openingSubjects.value.map(subject => subject.id)))
const CLOSED_STATUSES = ['declined', 'withdrawn']
const STATUS_CHIP = {
  pending: { label: 'Waiting', tone: 'wait' },
  endorsed: { label: 'Endorsed', tone: 'good' },
  declined: { label: 'Declined', tone: 'bad' },
  withdrawn: { label: 'Withdrawn', tone: 'muted' },
}
/** A declined or withdrawn request for the open term can be sent again while the subject is still requestable. */
const canSendAgain = petition => Boolean(period.value) && Number(petition.enrollment_period_id) === Number(period.value.id)
  && CLOSED_STATUSES.includes(petition.status)
  && (isRetake(petition) ? retakeableIds.value.has(petition.subject_id) : openingIds.value.has(petition.subject_id))

/** One state per back subject, in the order a Student moves through them. */
function backState(subject) {
  const petition = subject.petition
  if (subject.currently_enrolled) return { key: 'in-class', label: 'In class this term', tone: 'good' }
  if (subject.offered_this_term) return { key: 'offered', label: 'Offered this term', tone: 'info', hint: petition?.status === 'pending'
    ? 'A section is open, so you can choose it when you enroll. Your retake request is still waiting for review.'
    : 'Choose it when you enroll. If the section is full, ask the Registrar.' }
  if (petition?.status === 'pending') return { key: 'pending', label: 'Waiting for review', tone: 'wait', hint: 'The Registrar checks your failed grade before deciding.' }
  if (petition?.status === 'endorsed') return { key: 'endorsed', label: 'Retake endorsed', tone: 'good', hint: 'The Registrar will add you to a class once it is published. You will get a notice.' }
  if (petition?.status === 'declined') return { key: 'declined', label: 'Request declined', tone: 'bad', canRequest: retakeableIds.value.has(subject.id), hint: petition.review_note ? `Registrar: ${petition.review_note}` : 'Contact the Registrar if you need more details.' }
  if (retakeableIds.value.has(subject.id)) return { key: 'available', label: 'You can request a retake', tone: 'action', canRequest: true, hint: petition?.status === 'withdrawn' ? 'You withdrew your earlier request. You can send a new one.' : '' }
  return { key: 'closed', label: 'Not open for requests', tone: 'muted', hint: 'Retake requests open with the next enrollment term.' }
}

const counts = computed(() => {
  const states = backSubjects.value.map(subject => backState(subject).key)
  return {
    back: backSubjects.value.length,
    available: states.filter(key => key === 'available').length,
    waiting: petitions.value.filter(petition => petition.status === 'pending').length,
    inClass: states.filter(key => key === 'in-class').length,
  }
})

const nextStep = computed(() => {
  if (!workspace.value) return null
  if (!period.value) return { tone: 'muted', text: 'No enrollment term is open for petitions right now. Your back subjects stay listed here.' }
  if (counts.value.available) return { tone: 'action', text: `You can request a retake for ${counts.value.available} back ${counts.value.available === 1 ? 'subject' : 'subjects'}. Choose “Request retake” on the subject.` }
  if (counts.value.waiting) return { tone: 'wait', text: `${counts.value.waiting} ${counts.value.waiting === 1 ? 'request is' : 'requests are'} waiting for the Registrar. You will get a notice when it is reviewed.` }
  if (backSubjects.value.some(subject => backState(subject).key === 'endorsed')) return { tone: 'good', text: 'Your retake is endorsed. The Registrar adds you to a class once its schedule is published.' }
  if (counts.value.inClass) return { tone: 'good', text: 'Your back subject is in your class schedule for this term.', link: true }
  if (!backSubjects.value.length) return { tone: 'good', text: 'You have no back subjects. Nothing to do here unless you need a subject that is not offered.' }
  return null
})

const historyTabs = computed(() => [
  { value: 'all', label: 'All', count: petitions.value.length },
  { value: 'pending', label: 'Waiting', count: petitions.value.filter(item => item.status === 'pending').length },
  { value: 'endorsed', label: 'Endorsed', count: petitions.value.filter(item => item.status === 'endorsed').length },
  { value: 'declined', label: 'Declined', count: petitions.value.filter(item => item.status === 'declined').length },
  { value: 'withdrawn', label: 'Withdrawn', count: petitions.value.filter(item => item.status === 'withdrawn').length },
].filter(tab => tab.value === 'all' || tab.count))
const visiblePetitions = computed(() => historyFilter.value === 'all' ? petitions.value : petitions.value.filter(item => item.status === historyFilter.value))

const dateText = value => value ? new Date(value).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) : ''
const curriculumLine = subject => [`Year ${subject.year_level}`, subject.semester?.semester_name, subject.units != null ? `${Number(subject.units)} units` : null].filter(Boolean).join(' · ')
const meetingText = meeting => `${meeting.day.slice(0, 3)} ${meeting.start_time}–${meeting.end_time}${meeting.room ? ` · ${meeting.room}` : ''}`
const subjectOption = subject => `${subject.subject_code} — ${subject.subject_name} (Year ${subject.year_level}${subject.semester?.semester_name ? ` · ${subject.semester.semester_name}` : ''})`

/** Progress for one petition: submitted → reviewed → added to a class. */
function steps(petition) {
  const submitted = { label: petition.resubmissions ? 'Sent again' : 'Submitted', done: true, detail: dateText(petition.submitted_at || petition.created_at) }
  if (petition.status === 'withdrawn') return [submitted, { label: 'Withdrawn', done: true, bad: true, detail: dateText(petition.updated_at) }]
  const reviewed = petition.status !== 'pending'
  const declined = petition.status === 'declined'
  const last = {
    label: 'Added to a class',
    done: Boolean(petition.enrolled_this_term),
    detail: petition.current_class?.section || (!isRetake(petition) && petition.offered_this_term ? 'A section is open' : ''),
  }
  return [
    submitted,
    { label: declined ? 'Declined' : reviewed ? 'Endorsed' : 'Registrar review', done: reviewed, bad: declined, detail: reviewed ? dateText(petition.reviewed_at) : 'In progress' },
    ...(declined ? [] : [last]),
  ]
}

async function load() {
  const sequence = ++requestSequence
  loading.value = true
  error.value = ''
  try {
    const response = await apiClient.get(MY_PETITIONS_API)
    if (sequence === requestSequence) workspace.value = response.data.data
  } catch (cause) {
    if (sequence === requestSequence) error.value = safeError(cause)
  } finally {
    if (sequence === requestSequence) loading.value = false
  }
}

async function startRetake(subject) {
  retakeOpen.value = retakeOpen.value === subject.id ? null : subject.id
  retakeReason.value = ''
  notice.value = ''
  await nextTick()
  if (retakeOpen.value) document.getElementById?.(`retake-reason-${subject.id}`)?.focus?.()
}

async function send(subjectId, type, reason) {
  if (!subjectId || saving.value) return false
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    await apiClient.post(MY_PETITIONS_API, { subject_id: Number(subjectId), petition_type: type, reason: reason.trim() || null })
    notice.value = type === 'retake'
      ? 'Retake request sent. The Registrar will review your failed grade; this does not enroll you yet.'
      : 'Request sent. The Registrar will decide whether a section can be opened; this does not enroll you.'
    await load()
    return true
  } catch (cause) {
    error.value = safeError(cause)
    return false
  } finally {
    saving.value = false
  }
}

async function submitRetake(subject) {
  if (await send(subject.id, 'retake', retakeReason.value)) { retakeOpen.value = null; retakeReason.value = '' }
}

async function withdraw(petition) {
  if (saving.value) return
  if (confirmWithdraw.value !== petition.id) { confirmWithdraw.value = petition.id; return }
  saving.value = true
  error.value = ''
  notice.value = ''
  try {
    await apiClient.patch(withdrawPetitionUrl(petition.id))
    notice.value = `Your ${petition.subject?.subject_code || ''} request was withdrawn. You can send it again while the term is open.`
    confirmWithdraw.value = null
    await load()
  } catch (cause) {
    error.value = safeError(cause)
  } finally {
    saving.value = false
  }
}

async function startAgain(petition) {
  againOpen.value = againOpen.value === petition.id ? null : petition.id
  againReason.value = petition.reason || ''
  notice.value = ''
  await nextTick()
  if (againOpen.value) document.getElementById?.(`again-reason-${petition.id}`)?.focus?.()
}

async function submitAgain(petition) {
  if (await send(petition.subject_id, petition.petition_type, againReason.value)) { againOpen.value = null; againReason.value = '' }
}

async function submitOpening() {
  if (await send(opening.value.subjectId, 'opening', opening.value.reason)) { opening.value = { subjectId: '', reason: '' }; openingOpen.value = false }
}

onMounted(load)
onBeforeUnmount(() => { requestSequence++ })
</script>

<template>
  <section class="sp" aria-label="Subject petitions">
    <div class="sp-context">
      <dl>
        <div><dt>Program</dt><dd>{{ student?.program_code || student?.program || '—' }}<small v-if="student?.curriculum"> · {{ student.curriculum }}</small></dd></div>
        <div><dt>Petition term</dt><dd>{{ period ? termName(period) : 'Closed' }}</dd></div>
        <div><dt>Back subjects</dt><dd>{{ counts.back }}</dd></div>
        <div><dt>Waiting for review</dt><dd>{{ counts.waiting }}</dd></div>
        <div><dt>In class</dt><dd>{{ counts.inClass }}</dd></div>
      </dl>
      <button type="button" class="sp-quiet" :disabled="loading" @click="load">{{ loading ? 'Refreshing…' : 'Refresh' }}</button>
    </div>

    <p v-if="error" class="sp-message is-bad" role="alert">{{ error }}</p>
    <StatusToast v-model="notice" />
    <p v-if="loading && !workspace" class="sp-muted" role="status">Loading your petitions…</p>

    <template v-if="workspace">
      <p v-if="nextStep" class="sp-next" :class="`is-${nextStep.tone}`">
        <strong>Next step</strong>
        <span>{{ nextStep.text }}</span>
        <RouterLink v-if="nextStep.link" to="/enrollment/schedule">Open My Schedule →</RouterLink>
      </p>

      <section class="sp-card" aria-labelledby="sp-back-title">
        <header class="sp-card-head">
          <div>
            <h2 id="sp-back-title">Back subjects</h2>
            <p>Failed subjects from your official record that you have not passed since.</p>
          </div>
        </header>
        <p v-if="!backSubjects.length" class="sp-empty">No failed subjects appear in your official record. If a result is missing, contact the Registrar.</p>
        <ul v-else class="sp-back-list">
          <li v-for="subject in backSubjects" :key="subject.id" class="sp-back" :data-state="backState(subject).key">
            <div class="sp-back-subject">
              <strong>{{ subject.subject_code }}</strong>
              <span>{{ subject.subject_name }}</span>
              <small>{{ curriculumLine(subject) }}</small>
            </div>
            <div class="sp-back-failed">
              <span class="sp-label">Failed</span>
              <template v-if="subject.failed_result">
                <strong>{{ subject.failed_result.grade || '—' }}</strong>
                <small>{{ subject.failed_result.term }}<template v-if="subject.failed_result.source === 'verified_historical'"> · verified record</template></small>
              </template>
              <small v-else>Official record</small>
            </div>
            <div class="sp-back-status">
              <span class="sp-chip" :class="`is-${backState(subject).tone}`">{{ backState(subject).label }}</span>
              <p v-if="backState(subject).hint" class="sp-hint">{{ backState(subject).hint }}</p>
              <div v-if="subject.current_class" class="sp-class">
                <span><b>{{ subject.current_class.section }}</b><template v-if="subject.current_class.professor"> · {{ subject.current_class.professor }}</template></span>
                <span v-for="meeting in subject.current_class.meetings" :key="meeting.day">{{ meetingText(meeting) }}</span>
                <span v-if="!subject.current_class.meetings.length">Time and room to be announced</span>
                <RouterLink :to="`/enrollment/schedule?record=${subject.current_class.enrollment_id}`">View in My Schedule →</RouterLink>
              </div>
              <button v-if="backState(subject).canRequest" type="button" class="sp-primary" :aria-expanded="retakeOpen === subject.id ? 'true' : 'false'" :aria-controls="`retake-form-${subject.id}`" @click="startRetake(subject)">{{ retakeOpen === subject.id ? 'Cancel' : backState(subject).key === 'declined' ? 'Request again' : 'Request retake' }}</button>
            </div>
            <form v-if="retakeOpen === subject.id" :id="`retake-form-${subject.id}`" class="sp-inline-form" @submit.prevent="submitRetake(subject)">
              <label :for="`retake-reason-${subject.id}`">Note for the Registrar <span>(optional)</span></label>
              <textarea :id="`retake-reason-${subject.id}`" v-model="retakeReason" rows="2" maxlength="1000" placeholder="e.g. I want to retake it this term to stay on track" />
              <p class="sp-hint">Sending a request does not enroll you or reserve a seat. The Registrar reviews your failed grade, then adds you to a class.</p>
              <div class="sp-actions">
                <button type="button" class="sp-quiet" @click="retakeOpen = null">Cancel</button>
                <button type="submit" class="sp-primary" :disabled="saving">{{ saving ? 'Sending…' : `Send retake request for ${subject.subject_code}` }}</button>
              </div>
            </form>
          </li>
        </ul>
      </section>

      <section class="sp-card" aria-labelledby="sp-history-title">
        <header class="sp-card-head">
          <div>
            <h2 id="sp-history-title">My requests</h2>
            <p>Every request you sent, with the Registrar’s decision and what happened after. You can withdraw a request until it is reviewed.</p>
          </div>
          <div v-if="petitions.length" class="sp-tabs" role="group" aria-label="Filter requests">
            <button v-for="tab in historyTabs" :key="tab.value" type="button" :aria-pressed="historyFilter === tab.value ? 'true' : 'false'" @click="historyFilter = tab.value">{{ tab.label }} <span>{{ tab.count }}</span></button>
          </div>
        </header>
        <p v-if="!petitions.length" class="sp-empty">You have not sent a request yet.</p>
        <p v-else-if="!visiblePetitions.length" class="sp-empty">No requests in this group.</p>
        <ul v-else class="sp-history">
          <li v-for="petition in visiblePetitions" :key="petition.id" class="sp-request">
            <div class="sp-request-head">
              <div>
                <strong>{{ petition.subject?.subject_code }} — {{ petition.subject?.subject_name }}</strong>
                <small>{{ isRetake(petition) ? 'Retake a failed subject' : 'Open an unoffered subject' }} · {{ termName(petition.period) }}</small>
              </div>
              <span class="sp-chip" :class="`is-${STATUS_CHIP[petition.status]?.tone || 'muted'}`">{{ STATUS_CHIP[petition.status]?.label || petition.status }}</span>
            </div>
            <ol class="sp-steps" :aria-label="`Progress of ${petition.subject?.subject_code}`">
              <li v-for="step in steps(petition)" :key="step.label" :class="{ 'is-done': step.done, 'is-bad': step.bad }">
                <span class="sp-dot" aria-hidden="true" />
                <span>{{ step.label }}<span class="sp-visually-hidden">{{ step.done ? ' (done)' : ' (not yet)' }}</span></span>
                <small v-if="step.detail">{{ step.detail }}</small>
              </li>
            </ol>
            <p v-if="petition.reason" class="sp-quote"><span>Your note</span>{{ petition.reason }}</p>
            <p v-if="petition.review_note" class="sp-quote"><span>Registrar</span>{{ petition.review_note }}</p>
            <div v-if="petition.status === 'pending' || canSendAgain(petition)" class="sp-actions sp-request-actions">
              <template v-if="petition.status === 'pending'">
                <span v-if="confirmWithdraw === petition.id" class="sp-hint" role="status">Withdraw this request? The Registrar will no longer review it.</span>
                <button v-if="confirmWithdraw === petition.id" type="button" class="sp-quiet" :disabled="saving" @click="confirmWithdraw = null">Keep request</button>
                <button type="button" :class="confirmWithdraw === petition.id ? 'sp-danger' : 'sp-quiet'" :disabled="saving" @click="withdraw(petition)">{{ confirmWithdraw === petition.id ? 'Yes, withdraw' : 'Withdraw request' }}</button>
              </template>
              <button v-else type="button" class="sp-quiet" :aria-expanded="againOpen === petition.id ? 'true' : 'false'" :aria-controls="`again-form-${petition.id}`" @click="startAgain(petition)">{{ againOpen === petition.id ? 'Cancel' : 'Send request again' }}</button>
            </div>
            <form v-if="againOpen === petition.id" :id="`again-form-${petition.id}`" class="sp-inline-form" @submit.prevent="submitAgain(petition)">
              <label :for="`again-reason-${petition.id}`">Note for the Registrar <span>(optional)</span></label>
              <textarea :id="`again-reason-${petition.id}`" v-model="againReason" rows="2" maxlength="1000" placeholder="Add anything that changed since the last decision" />
              <div class="sp-actions">
                <button type="button" class="sp-quiet" @click="againOpen = null">Cancel</button>
                <button type="submit" class="sp-primary" :disabled="saving">{{ saving ? 'Sending…' : `Send ${petition.subject?.subject_code || 'request'} again` }}</button>
              </div>
            </form>
          </li>
        </ul>
      </section>

      <section class="sp-card sp-opening" aria-labelledby="sp-opening-title">
        <header class="sp-card-head">
          <div>
            <h2 id="sp-opening-title">Need a subject that isn’t offered?</h2>
            <p>Ask the Registrar to open a subject from your curriculum that has no section this term. Failed subjects use “Request retake” above.</p>
          </div>
          <button type="button" class="sp-quiet" :disabled="!period" :aria-expanded="openingOpen ? 'true' : 'false'" aria-controls="sp-opening-form" @click="openingOpen = !openingOpen">{{ openingOpen ? 'Close' : 'Request a subject' }}</button>
        </header>
        <form v-if="openingOpen" id="sp-opening-form" class="sp-inline-form" @submit.prevent="submitOpening">
          <label for="sp-opening-subject">Subject</label>
          <select id="sp-opening-subject" v-model="opening.subjectId" required>
            <option value="">{{ openingSubjects.length ? 'Choose a subject from your curriculum' : 'No unoffered subjects available' }}</option>
            <option v-for="subject in openingSubjects" :key="subject.id" :value="subject.id">{{ subjectOption(subject) }}</option>
          </select>
          <label for="sp-opening-reason">Why you need it <span>(optional)</span></label>
          <textarea id="sp-opening-reason" v-model="opening.reason" rows="2" maxlength="1000" placeholder="e.g. Needed to graduate on time" />
          <div class="sp-actions">
            <button type="submit" class="sp-primary" :disabled="saving || !opening.subjectId">{{ saving ? 'Sending…' : 'Send request' }}</button>
          </div>
        </form>
      </section>
    </template>
  </section>
</template>

<style scoped>
.sp { --sp-ink: var(--website-ink, var(--text-primary, #14241b)); --sp-muted: var(--website-muted, var(--text-secondary, #5b6a61)); --sp-line: var(--website-border, var(--color-border, #dbe3dd)); --sp-card: var(--website-card, var(--surface-1, #fff)); --sp-soft: var(--website-surface-soft, var(--website-hover, #f4f7f5)); --sp-accent: var(--accent, #0b6b45); --sp-on-accent: var(--text-on-accent, #fff); --sp-good: var(--website-success, #12713f); --sp-warn: var(--website-warning, #8a5a00); --sp-bad: var(--website-danger, #b3261e); --sp-info: var(--website-info, #1d5c9c);
  display: grid; gap: 16px; margin: 16px 0; color: var(--sp-ink); }
.sp :is(h2, p, ul, ol, dl, dd) { margin: 0; }
.sp :is(ul, ol) { list-style: none; padding: 0; }
.sp-context { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 14px 18px; border: 1px solid var(--sp-line); border-radius: 12px; background: var(--sp-card); }
.sp-context dl { display: flex; flex-wrap: wrap; gap: 10px 28px; }
.sp-context dt { color: var(--sp-muted); font-size: 12px; }
.sp-context dd { font-weight: 700; font-variant-numeric: tabular-nums; }
.sp-context dd small { color: var(--sp-muted); font-weight: 500; }
.sp-message { padding: 10px 14px; border-radius: 10px; border: 1px solid currentColor; font-size: 14px; }
.sp-message.is-good { color: var(--sp-good); } .sp-message.is-bad { color: var(--sp-bad); }
.sp-next { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 12px; padding: 12px 16px; border-left: 4px solid var(--sp-accent); border-radius: 0 10px 10px 0; background: var(--sp-soft); font-size: 14px; }
.sp-next strong { text-transform: uppercase; letter-spacing: .06em; font-size: 12px; color: var(--sp-accent); }
.sp-next.is-wait { border-left-color: var(--sp-warn); } .sp-next.is-wait strong { color: var(--sp-warn); }
.sp-next.is-muted { border-left-color: var(--sp-line); }
.sp-next a, .sp-class a { color: var(--sp-accent); font-weight: 700; }
.sp-card { border: 1px solid var(--sp-line); border-radius: 14px; background: var(--sp-card); overflow: hidden; }
.sp-card-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 18px 20px 14px; border-bottom: 1px solid var(--sp-line); }
.sp-card-head > div:first-child { flex: 1 1 18rem; min-width: 0; }
.sp-card-head > button { flex: none; }
.sp-card-head h2 { font-size: 18px; }
.sp-card-head p { margin-top: 4px; color: var(--sp-muted); font-size: 14px; max-width: 64ch; }
.sp-empty, .sp-muted { padding: 18px 20px; color: var(--sp-muted); font-size: 14px; }
.sp-back { display: grid; grid-template-columns: minmax(0, 1.3fr) minmax(0, .8fr) minmax(0, 1.4fr); gap: 16px; padding: 16px 20px; border-bottom: 1px solid var(--sp-line); }
.sp-back:last-child { border-bottom: 0; }
.sp-back[data-state='available'] { box-shadow: inset 3px 0 0 var(--sp-accent); }
.sp-back-subject, .sp-back-failed, .sp-back-status { display: grid; align-content: start; gap: 3px; min-width: 0; }
.sp-back-subject strong { font-size: 15px; } .sp-back-subject span { font-size: 14px; }
.sp-back small, .sp-request small { color: var(--sp-muted); font-size: 12px; }
.sp-label { color: var(--sp-muted); font-size: 12px; }
.sp-back-failed strong { font-size: 16px; color: var(--sp-bad); font-variant-numeric: tabular-nums; }
.sp-back-status { justify-items: start; gap: 6px; }
.sp-chip { display: inline-flex; flex: none; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; white-space: nowrap; font-size: 12px; font-weight: 700; color: var(--sp-muted); background: color-mix(in srgb, currentColor 10%, transparent); }
.sp-chip::before { content: ''; width: 7px; height: 7px; border-radius: 50%; background: currentColor; }
.sp-chip.is-good { color: var(--sp-good); } .sp-chip.is-wait { color: var(--sp-warn); } .sp-chip.is-bad { color: var(--sp-bad); }
.sp-chip.is-info { color: var(--sp-info); } .sp-chip.is-action { color: var(--sp-accent); }
.sp-hint { color: var(--sp-muted); font-size: 13px; }
.sp-class { display: grid; gap: 2px; width: 100%; padding: 10px 12px; border: 1px solid var(--sp-line); border-radius: 10px; background: var(--sp-soft); font-size: 13px; }
.sp-inline-form { grid-column: 1 / -1; display: grid; gap: 8px; padding: 14px; border: 1px solid var(--sp-line); border-radius: 10px; background: var(--sp-soft); }
.sp-opening .sp-inline-form { margin: 16px 20px 20px; }
.sp-inline-form label { font-weight: 700; font-size: 13px; } .sp-inline-form label span { color: var(--sp-muted); font-weight: 500; }
.sp :is(textarea, select) { width: 100%; box-sizing: border-box; padding: 9px 11px; border: 1px solid var(--sp-line); border-radius: 8px; background: var(--website-input, var(--sp-card)); color: inherit; font: inherit; font-size: 14px; }
.sp-actions { display: flex; justify-content: flex-end; gap: 8px; flex-wrap: wrap; }
.sp button { min-height: 38px; padding: 0 14px; white-space: nowrap; border-radius: 8px; border: 1px solid var(--sp-line); background: var(--sp-card); color: inherit; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; }
.sp button:disabled { opacity: .55; cursor: not-allowed; }
.sp button.sp-primary { border-color: var(--sp-accent); background: var(--sp-accent); color: var(--sp-on-accent); }
.sp button.sp-danger { border-color: var(--sp-bad); color: var(--sp-bad); }
.sp-request-actions { align-items: center; }
.sp-request-actions .sp-hint { margin-right: auto; }
.sp button:focus-visible, .sp :is(a, textarea, select):focus-visible { outline: 2px solid var(--sp-accent); outline-offset: 2px; }
.sp-tabs { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 6px; flex: 0 1 auto; }
.sp-tabs button { min-height: 32px; padding: 0 10px; border-radius: 999px; font-size: 13px; }
.sp-tabs button span { color: var(--sp-muted); font-variant-numeric: tabular-nums; }
.sp-tabs button[aria-pressed='true'] { border-color: var(--sp-accent); color: var(--sp-accent); }
.sp-request { display: grid; gap: 12px; padding: 16px 20px; border-bottom: 1px solid var(--sp-line); }
.sp-request:last-child { border-bottom: 0; }
.sp-request-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
.sp-request-head > div { display: grid; gap: 2px; min-width: 0; }
.sp-steps { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: 8px; }
.sp-steps li { position: relative; display: grid; gap: 2px; padding-top: 18px; font-size: 13px; color: var(--sp-muted); }
.sp-steps li::before { content: ''; position: absolute; top: 5px; left: 12px; right: -8px; height: 2px; background: var(--sp-line); }
.sp-steps li:last-child::before { display: none; }
.sp-steps li.is-done::before { background: var(--sp-good); }
.sp-dot { position: absolute; top: 0; left: 0; width: 12px; height: 12px; border-radius: 50%; border: 2px solid var(--sp-line); background: var(--sp-card); box-sizing: border-box; }
.sp-steps li.is-done { color: var(--sp-ink); font-weight: 600; }
.sp-steps li.is-done .sp-dot { border-color: var(--sp-good); background: var(--sp-good); }
.sp-steps li.is-bad .sp-dot { border-color: var(--sp-bad); background: var(--sp-bad); }
.sp-steps small { font-weight: 400; }
.sp-quote { display: grid; gap: 2px; padding: 8px 12px; border-radius: 8px; background: var(--sp-soft); font-size: 13px; }
.sp-quote span { color: var(--sp-muted); font-size: 12px; font-weight: 700; }
.sp-visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
@media (max-width: 860px) {
  /* Leave room to scroll the last buttons clear of the floating CDM Buddy button. */
  .sp { padding-bottom: 96px; }
  .sp-back { grid-template-columns: minmax(0, 1fr) auto; }
  .sp-back-status { grid-column: 1 / -1; }
}
@media (max-width: 560px) {
  .sp-context { align-items: stretch; flex-direction: column; }
  .sp-card-head { flex-direction: column; }
  .sp-card-head > div:first-child { flex: none; width: 100%; }
  .sp-tabs { justify-content: flex-start; }
  .sp-request-head { flex-direction: column; gap: 6px; }
  .sp-actions { justify-content: stretch; }
  .sp-actions > button { flex: 1 1 auto; }
  .sp-request-actions .sp-hint { flex-basis: 100%; }
  .sp-back { grid-template-columns: 1fr; }
  .sp-steps { grid-auto-flow: row; }
  .sp-steps li::before { display: none; }
}
</style>
