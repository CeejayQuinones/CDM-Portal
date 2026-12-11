<script setup>
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { apiClient } from '../services/apiClient'

// "Forgot password?" on the website. The server sends a 6-digit code to the email on record and never says
// whether the account exists (PasswordResetService), so this screen does not either.
const props = defineProps({ identifier: { type: String, default: '' } })
const emit = defineEmits(['close', 'reset'])
const form = reactive({ identifier: props.identifier.trim(), code: '', password: '', password_confirmation: '' })
const step = ref(1)
const busy = ref(false)
const error = ref('')
const message = ref('')
const done = ref(false)
const expiresInMinutes = ref(10)
const waitSeconds = ref(0)
let timer = null

const canResend = computed(() => waitSeconds.value <= 0 && !busy.value)
const errorText = (requestError) => Object.values(requestError.response?.data?.errors || {}).flat()[0]
  || requestError.response?.data?.message || 'Something went wrong. Please try again.'

function startWait(seconds) {
  clearInterval(timer)
  waitSeconds.value = seconds
  timer = setInterval(() => {
    waitSeconds.value -= 1
    if (waitSeconds.value <= 0) clearInterval(timer)
  }, 1000)
}
onBeforeUnmount(() => clearInterval(timer))

async function sendCode() {
  if (busy.value) return
  error.value = ''
  if (!form.identifier.trim()) {
    error.value = 'Enter your student number, professor email or username.'
    return
  }
  busy.value = true
  try {
    const { data } = await apiClient.post('/password/forgot', { identifier: form.identifier.trim() })
    message.value = data.message
    expiresInMinutes.value = data.data?.expires_in_minutes || 10
    startWait(data.data?.resend_after_seconds || 60)
    step.value = 2
  } catch (requestError) {
    error.value = errorText(requestError)
  } finally {
    busy.value = false
  }
}

async function resetPassword() {
  if (busy.value) return
  error.value = ''
  if (form.password.length < 8) {
    error.value = 'Your new password needs at least 8 characters.'
    return
  }
  if (form.password !== form.password_confirmation) {
    error.value = 'The two passwords do not match.'
    return
  }
  busy.value = true
  try {
    const { data } = await apiClient.post('/password/reset', {
      identifier: form.identifier.trim(),
      code: form.code.trim(),
      password: form.password,
      password_confirmation: form.password_confirmation,
    })
    message.value = data.message
    done.value = true
    emit('reset', form.identifier.trim())
  } catch (requestError) {
    error.value = errorText(requestError)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="reset-backdrop" @click.self="emit('close')">
    <section class="reset-dialog" role="dialog" aria-modal="true" aria-labelledby="reset-title">
      <header><div><small>Account access</small><h2 id="reset-title">Forgot your password?</h2></div><button type="button" aria-label="Close" @click="emit('close')">×</button></header>
      <p class="reset-intro">We email a 6-digit code to the address on your account. Enter it here with a new password.</p>
      <ol v-if="!done" class="reset-steps"><li :class="{ active: step === 1 }">Your account</li><li :class="{ active: step === 2 }">Code and new password</li></ol>
      <p v-if="error" class="reset-error" role="alert">{{ error }}</p>
      <p v-if="message" class="reset-message" role="status">{{ message }}</p>

      <div v-if="done" class="reset-done">
        <p>You have been signed out on every device. Sign in again with your new password.</p>
        <button class="reset-primary" type="button" @click="emit('close')">Back to sign in</button>
      </div>
      <form v-else-if="step === 1" @submit.prevent="sendCode">
        <label>Student number, professor email or username<input v-model="form.identifier" autocomplete="username" maxlength="255" required /></label>
        <button class="reset-primary" type="submit" :disabled="busy">{{ busy ? 'Sending…' : 'Send code' }}</button>
      </form>
      <form v-else @submit.prevent="resetPassword">
        <label>6-digit code from your email<input v-model.trim="form.code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required /><small>The code works for {{ expiresInMinutes }} minutes. Check Spam or Promotions if you cannot find it.</small></label>
        <label>New password<input v-model="form.password" type="password" autocomplete="new-password" minlength="8" required /><small>At least 8 characters.</small></label>
        <label>Confirm new password<input v-model="form.password_confirmation" type="password" autocomplete="new-password" minlength="8" required /></label>
        <button class="reset-primary" type="submit" :disabled="busy">{{ busy ? 'Saving…' : 'Change password' }}</button>
        <div class="reset-secondary">
          <button type="button" :disabled="!canResend" @click="sendCode">{{ waitSeconds > 0 ? `Send a new code in ${waitSeconds}s` : 'Send a new code' }}</button>
          <button type="button" @click="step = 1; message = ''; error = ''">Use a different account</button>
        </div>
      </form>

      <aside class="reset-help">
        <strong>No code arriving?</strong>
        <p>Codes go only to the email the school has on record, and only for active accounts. First-time students and alumni should use "Activate student or alumni account" instead. Otherwise visit the Office of the Registrar with your school ID. <RouterLink to="/sign-in-help" @click="emit('close')">How to sign in</RouterLink></p>
      </aside>
    </section>
  </div>
</template>

<style scoped>
.reset-backdrop { position: fixed; inset: 0; z-index: 1000; display: grid; place-items: center; padding: 16px; background: #071913b8; }
.reset-dialog { width: min(100%, 500px); max-height: calc(100vh - 32px); overflow: auto; padding: 24px; border: 1px solid #c8ded2; border-radius: 16px; background: #fff; color: #142a23; box-shadow: 0 20px 55px #0003; }
header { display: flex; align-items: start; justify-content: space-between; gap: 12px; }
header small { color: #006f53; font-weight: 700; text-transform: uppercase; letter-spacing: .08em; }
h2 { margin: 4px 0 0; font-size: 1.4rem; }
header button { border: 1px solid #d5e2da; border-radius: 8px; background: #fff; font-size: 1.4rem; line-height: 1; padding: 5px 10px; cursor: pointer; }
.reset-intro { color: #52655d; line-height: 1.5; }
.reset-steps { display: flex; gap: 7px; list-style: none; padding: 0; margin: 18px 0; }
.reset-steps li { flex: 1; padding: 8px; border-radius: 8px; background: #eef3ef; text-align: center; font-size: .78rem; font-weight: 700; color: #64756c; }
.reset-steps .active { background: #d9f0e4; color: #006f53; }
form { display: grid; gap: 14px; }
label { display: grid; gap: 6px; font-weight: 700; font-size: .86rem; }
label small { font-weight: 400; color: #5f7268; }
input { width: 100%; min-height: 42px; border: 1px solid #bbcfc2; border-radius: 8px; padding: 9px 11px; font: inherit; color: #142a23; background: #fff; }
button { min-height: 40px; border: 1px solid #bfd5c6; border-radius: 8px; background: #fff; color: #075c43; font-weight: 700; cursor: pointer; }
button:disabled { cursor: not-allowed; opacity: .6; }
.reset-primary { background: #087654; color: #fff; border-color: #087654; }
.reset-secondary { display: flex; flex-wrap: wrap; gap: 8px; }
.reset-secondary button { flex: 1 1 180px; }
.reset-done { display: grid; gap: 12px; }
.reset-done p { margin: 0; color: #2f4239; line-height: 1.5; }
.reset-help { margin-top: 20px; padding: 14px; border-radius: 10px; background: #f3f7f4; font-size: .82rem; line-height: 1.45; }
.reset-help p { margin: 6px 0 0; }
.reset-help a { color: #075c43; font-weight: 800; }
.reset-error, .reset-message { padding: 10px 12px; border-radius: 8px; font-size: .84rem; }
.reset-error { background: #fff0ed; color: #a02d1d; }
.reset-message { background: #e8f7ee; color: #086343; }
@media (max-width: 420px) { .reset-dialog { padding: 18px; } }
</style>
