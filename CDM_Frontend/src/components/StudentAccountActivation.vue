<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { apiClient } from '../services/apiClient'
import { VISIT_STATUS, formatVisitDate, formatVisitTime, isVisitReference, rememberVisitReference, savedVisitReference, schoolDate } from '../utils/accountVisit'

const props = defineProps({ visitReference: { type: String, default: '' } })
const emit = defineEmits(['close', 'activated'])
const form = reactive({ student_number: '', email: '', code: '', password: '', password_confirmation: '' })
const step = ref(1)
const busy = ref(false)
const error = ref('')
const message = ref('')
const token = ref('')
// '' = activation steps, 'request' = new visit form, 'status' = look up / show a visit.
const visitMode = ref('')
const visit = reactive({ full_name: '', contact_email: '', preferred_date: '', preferred_time: 'morning' })
const referenceInput = ref(savedVisitReference())
const visitStatus = ref(null)
// The Registrar needs a day's notice; "tomorrow" is the school's (Manila) date, not the device's.
const tomorrow = schoolDate(new Date(), 1)
const statusInfo = computed(() => VISIT_STATUS[visitStatus.value?.status] || null)

watch(() => [form.student_number, form.email], () => {
  token.value = ''
  if (step.value > 1) step.value = 1
})

const details = () => ({ student_number: form.student_number.trim(), email: form.email.trim().toLowerCase() })
const errorText = (requestError) => Object.values(requestError.response?.data?.errors || {}).flat()[0]
  || requestError.response?.data?.message || 'Please try again.'

async function sendCode() {
  if (busy.value) return
  error.value = ''
  if (!form.student_number.trim() || !form.email.trim()) {
    error.value = 'Enter your student number and the email on your enrollment record.'
    return
  }
  busy.value = true
  try {
    const { data } = await apiClient.post('/student-account/send-code', details())
    message.value = data.message
    step.value = 2
  } catch (requestError) {
    error.value = errorText(requestError)
  } finally {
    busy.value = false
  }
}

async function verifyCode() {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const { data } = await apiClient.post('/student-account/verify-code', { ...details(), code: form.code.trim() })
    token.value = data.data.verification_token
    step.value = 3
    message.value = 'Email verified. Set your password; your student number will be your sign-in ID.'
  } catch (requestError) {
    error.value = errorText(requestError)
  } finally {
    busy.value = false
  }
}

async function activate() {
  if (busy.value || !token.value) return
  busy.value = true
  error.value = ''
  try {
    await apiClient.post('/student-account/activate', {
      ...details(), verification_token: token.value,
      password: form.password,
      password_confirmation: form.password_confirmation,
    })
    emit('activated')
  } catch (requestError) {
    error.value = errorText(requestError)
  } finally {
    busy.value = false
  }
}

function openVisit(mode) {
  visitMode.value = mode
  error.value = ''
  message.value = ''
}

function showVisit(data) {
  visitStatus.value = data
  referenceInput.value = data.reference
  rememberVisitReference(data.reference)
  visitMode.value = 'status'
}

async function requestVisit() {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const { data } = await apiClient.post('/student-account/visit-requests', {
      student_number: form.student_number.trim(), ...visit,
    })
    showVisit(data.data)
    message.value = data.message
  } catch (requestError) {
    error.value = errorText(requestError)
  } finally {
    busy.value = false
  }
}

async function checkVisit(reference = referenceInput.value) {
  if (busy.value) return
  error.value = ''
  message.value = ''
  const value = String(reference || '').trim().toLowerCase()
  if (!isVisitReference(value)) {
    error.value = 'Enter the full reference from your email, for example 3f2a9c1b-….'
    return
  }
  busy.value = true
  try {
    const { data } = await apiClient.get(`/student-account/visit-requests/${value}`)
    showVisit(data.data)
  } catch (requestError) {
    error.value = requestError.response?.status === 404 ? 'No visit request has that reference. Check the email we sent you.' : errorText(requestError)
    if (requestError.response?.status === 404 && value === savedVisitReference()) rememberVisitReference('')
  } finally {
    busy.value = false
  }
}

function forgetVisit() {
  rememberVisitReference('')
  visitStatus.value = null
  referenceInput.value = ''
  openVisit('request')
}

onMounted(() => {
  if (props.visitReference) {
    visitMode.value = 'status'
    checkVisit(props.visitReference)
  }
})
</script>

<template>
  <div class="activation-backdrop" @click.self="emit('close')">
    <section class="activation-dialog" role="dialog" aria-modal="true" aria-labelledby="activation-title">
      <header><div><small>Student and alumni access</small><h2 id="activation-title">Activate your school record</h2></div><button type="button" aria-label="Close" @click="emit('close')">×</button></header>
      <p class="activation-intro">Use the student number and email recorded during enrollment. Your grades and documents remain private until activation is complete.</p>
      <ol v-if="!visitMode" class="activation-steps"><li :class="{ active: step === 1 }">Record</li><li :class="{ active: step === 2 }">Email code</li><li :class="{ active: step === 3 }">Account</li></ol>
      <p v-if="error" class="activation-error" role="alert">{{ error }}</p>
      <p v-if="message" class="activation-message" role="status">{{ message }}</p>
      <form v-if="visitMode === 'request'" @submit.prevent="requestVisit">
        <p>Request a Registrar visit if your enrollment email is wrong or no longer accessible. This request does not change your account or confirm a time.</p>
        <label>Student number<input v-model.trim="form.student_number" autocomplete="off" maxlength="20" required /></label>
        <label>Full name on school ID<input v-model.trim="visit.full_name" maxlength="200" required /></label>
        <label>Contact email for the visit<input v-model.trim="visit.contact_email" type="email" required /><small>We e-mail your reference and every update here, because you cannot sign in yet.</small></label>
        <label>Preferred date<input v-model="visit.preferred_date" type="date" :min="tomorrow" required /></label>
        <label>Preferred time<select v-model="visit.preferred_time"><option value="morning">Morning</option><option value="afternoon">Afternoon</option></select></label>
        <button class="activation-primary" type="submit" :disabled="busy">{{ busy ? 'Requesting…' : 'Request Registrar visit' }}</button>
        <button type="button" @click="openVisit('status')">I already have a reference</button>
        <button type="button" @click="openVisit('')">Back to activation</button>
      </form>
      <div v-else-if="visitMode === 'status'" class="activation-visit-status">
        <template v-if="visitStatus">
          <div class="visit-state" :class="`visit-state--${statusInfo?.tone}`">
            <small>Visit status</small><strong>{{ statusInfo?.label || visitStatus.status }}</strong>
            <p>{{ statusInfo?.text }}</p>
            <p v-if="visitStatus.status === 'declined' && visitStatus.decline_reason"><b>Reason:</b> {{ visitStatus.decline_reason }}</p>
            <p v-if="visitStatus.status === 'requested'">You asked for {{ formatVisitDate(visitStatus.preferred_date) }}, {{ formatVisitTime(visitStatus.preferred_time).toLowerCase() }}.</p>
          </div>
          <section v-if="visitStatus.status === 'scheduled'" class="visit-pass" :class="{ 'visit-pass--today': visitStatus.is_today }" aria-label="Visit pass">
            <p v-if="visitStatus.is_today" class="visit-pass__today">Your visit is today</p>
            <small>Show this to the Registrar</small>
            <strong class="visit-pass__name">{{ visitStatus.full_name }}</strong>
            <dl>
              <div><dt>Student number</dt><dd>{{ visitStatus.student_number }}</dd></div>
              <div><dt>Visit</dt><dd>{{ formatVisitDate(visitStatus.scheduled_date) }}<br>{{ formatVisitTime(visitStatus.scheduled_time) }}</dd></div>
            </dl>
            <p class="visit-pass__code"><span>Code</span>{{ visitStatus.short_code }}</p>
            <p class="visit-pass__note">Bring your physical school ID. The pass alone is not proof of identity.</p>
          </section>
          <p class="visit-reference">Reference: <code>{{ visitStatus.reference }}</code></p>
          <div class="visit-actions">
            <button type="button" :disabled="busy" @click="checkVisit(visitStatus.reference)">{{ busy ? 'Checking…' : 'Refresh status' }}</button>
            <button v-if="visitStatus.status === 'resolved'" type="button" class="activation-primary" @click="form.student_number = visitStatus.student_number; openVisit('')">Continue to activation</button>
            <button v-if="['declined', 'expired'].includes(visitStatus.status)" type="button" @click="forgetVisit">Request a new visit</button>
            <button type="button" @click="openVisit('')">Back to activation</button>
          </div>
        </template>
        <form v-else @submit.prevent="checkVisit()">
          <p>Enter the reference from the email we sent when you requested the visit. The link in that email opens this page directly.</p>
          <label>Visit reference<input v-model.trim="referenceInput" autocomplete="off" spellcheck="false" placeholder="e.g. 3f2a9c1b-0d4e-…" required /></label>
          <button class="activation-primary" type="submit" :disabled="busy">{{ busy ? 'Checking…' : 'Check visit status' }}</button>
          <button type="button" @click="openVisit('request')">Request a new visit</button>
          <button type="button" @click="openVisit('')">Back to activation</button>
        </form>
      </div>
      <form v-else-if="step === 1" @submit.prevent="sendCode">
        <label>Student number<input v-model.trim="form.student_number" autocomplete="off" maxlength="20" required placeholder="e.g. 26-00001" /></label>
        <label>Email used at enrollment<input v-model.trim="form.email" type="email" autocomplete="email" required placeholder="name@gmail.com" /></label>
        <button class="activation-primary" type="submit" :disabled="busy">{{ busy ? 'Checking…' : 'Send verification code' }}</button>
      </form>
      <form v-else-if="step === 2" @submit.prevent="verifyCode">
        <label>Six-digit email code<input v-model.trim="form.code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required /></label>
        <button class="activation-primary" type="submit" :disabled="busy">{{ busy ? 'Verifying…' : 'Verify email' }}</button>
        <button type="button" @click="step = 1">Change details or resend</button>
      </form>
      <form v-else @submit.prevent="activate">
        <p>Sign in with student number {{ form.student_number }} after activation.</p>
        <label>Password<input v-model="form.password" type="password" autocomplete="new-password" minlength="8" required /></label>
        <label>Confirm password<input v-model="form.password_confirmation" type="password" autocomplete="new-password" minlength="8" required /></label>
        <button class="activation-primary" type="submit" :disabled="busy">{{ busy ? 'Activating…' : 'Activate account' }}</button>
      </form>
      <aside class="activation-help"><strong>Lost access to that email?</strong><p>Request a Registrar visit, then bring your physical school ID. Staff will confirm your name and student number before correcting the recorded email. Then return here to verify the new address.</p><div class="visit-actions"><button type="button" @click="openVisit('request')">Request a visit</button><button type="button" @click="openVisit('status')">Check my visit</button></div></aside>
    </section>
  </div>
</template>

<style scoped>
.activation-backdrop{position:fixed;inset:0;z-index:1000;display:grid;place-items:center;padding:16px;background:#071913b8}
.activation-visit-status{display:grid;gap:10px}.activation-visit-status p{margin:0;overflow-wrap:anywhere}.activation-visit-status button,.activation-help button{justify-self:start;min-height:36px;padding:7px 12px;border:1px solid #a9cabb;border-radius:7px;background:#fff;color:#086343;font-weight:700;cursor:pointer}.activation-help .visit-actions{margin-top:10px}
.visit-actions{display:flex;flex-wrap:wrap;gap:8px}.visit-actions .activation-primary{background:#087654;color:#fff;border-color:#087654}
label small{font-weight:400;color:#5f7268}
.visit-state{padding:12px 14px;border-radius:10px;border:1px solid #d5e2da;background:#f6f9f7}.visit-state small{display:block;color:#5f7268;font-size:.72rem;text-transform:uppercase;letter-spacing:.08em;font-weight:700}.visit-state strong{font-size:1.1rem}.visit-state p{margin-top:6px!important;font-size:.86rem;line-height:1.45}.visit-state--ready{border-color:#87c6a8;background:#e8f7ee}.visit-state--done{border-color:#87c6a8;background:#eef8f2}.visit-state--stopped{border-color:#f0c2b8;background:#fff4f1}.visit-state--pending{border-color:#ecd59a;background:#fffaeb}
.visit-pass{display:grid;gap:8px;padding:18px;border:2px dashed #087654;border-radius:14px;background:#fff;text-align:center}.visit-pass>small{color:#087654;font-weight:800;text-transform:uppercase;letter-spacing:.1em}.visit-pass__name{font-size:1.35rem}.visit-pass dl{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:0}.visit-pass dl div{padding:8px;border-radius:8px;background:#f3f7f4}.visit-pass dt{font-size:.7rem;color:#5f7268;text-transform:uppercase;letter-spacing:.06em}.visit-pass dd{margin:2px 0 0;font-weight:800}.visit-pass__code{margin:0;font:800 2rem/1.1 ui-monospace,Consolas,monospace;letter-spacing:.14em;color:#063f2d}.visit-pass__code span{display:block;font-size:.7rem;font-weight:700;line-height:1.4;font-family:inherit;letter-spacing:.1em;color:#5f7268;text-transform:uppercase}.visit-pass__note{margin:0;font-size:.78rem;color:#5f7268}
.visit-pass--today{border-style:solid;border-color:#d08a00;box-shadow:0 0 0 4px #fff1c9}.visit-pass__today{margin:-4px 0 0!important;padding:6px 10px;border-radius:999px;background:#d08a00;color:#fff;font-weight:800;justify-self:center}
.visit-reference{font-size:.78rem;color:#5f7268}.visit-reference code{overflow-wrap:anywhere}
@media(max-width:420px){.visit-pass dl{grid-template-columns:1fr}.activation-dialog{padding:18px}}select{width:100%;min-height:42px;border:1px solid #bbcfc2;border-radius:8px;background:#fff;padding:8px 10px}
.activation-dialog{width:min(100%,520px);max-height:calc(100vh - 32px);overflow:auto;padding:24px;border:1px solid #c8ded2;border-radius:16px;background:#fff;color:#142a23;box-shadow:0 20px 55px #0003}
header{display:flex;align-items:start;justify-content:space-between;gap:12px}header small{color:#006f53;font-weight:700;text-transform:uppercase;letter-spacing:.08em}h2{margin:4px 0 0;font-size:1.4rem}header button{border:1px solid #d5e2da;border-radius:8px;background:#fff;font-size:1.4rem;line-height:1;padding:5px 10px}.activation-intro{color:#52655d;line-height:1.5}.activation-steps{display:flex;gap:7px;list-style:none;padding:0;margin:18px 0}.activation-steps li{flex:1;padding:8px;border-radius:8px;background:#eef3ef;text-align:center;font-size:.78rem;font-weight:700;color:#64756c}.activation-steps .active{background:#d9f0e4;color:#006f53}form{display:grid;gap:14px}label{display:grid;gap:6px;font-weight:700;font-size:.86rem}input{width:100%;min-height:42px;border:1px solid #bbcfc2;border-radius:8px;padding:9px 11px;font:inherit;color:#142a23;background:#fff}form button{min-height:40px;border:1px solid #bfd5c6;border-radius:8px;background:#fff;color:#075c43;font-weight:700;cursor:pointer}.activation-primary{background:#087654;color:#fff;border-color:#087654}.activation-help{margin-top:20px;padding:14px;border-radius:10px;background:#f3f7f4;font-size:.82rem;line-height:1.45}.activation-help p{margin:6px 0 0}.activation-error,.activation-message{padding:10px 12px;border-radius:8px;font-size:.84rem}.activation-error{background:#fff0ed;color:#a02d1d}.activation-message{background:#e8f7ee;color:#086343}
</style>
