<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { portalSealUrl as logoUrl } from '../config/portalSeal'
import { clientPlatform } from '../config/clientPlatform'

// "How to sign in" for every kind of account. Keep these steps in step with the real sign-in rules:
// AuthenticationService (what each role types), AuthController::login (who gets an email code),
// ClientPlatformAccessService (which app each role may use), StudentAccountActivation.vue and
// PasswordResetService (the website "Forgot password?" flow).
// The desktop app is for Registrar staff only, so it shows only their part; the website and the
// Android app show every other part and never the Registrar's.
const LAST_UPDATED = 'December 11, 2026'
const WEBSITE = 'cdmportal.xyz'

const groups = [
  {
    id: 'students',
    title: 'Students',
    lead: 'For students whose account is already active.',
    where: ['Website', 'Android app'],
    needs: [
      'Your student number',
      'Your CDM Portal password',
      'Access to the email address the school has on record (a code is sent there)',
    ],
    steps: [
      `Open ${WEBSITE} or the CDM Portal Android app and go to Sign in.`,
      'Type your student number in the first box, then your password, and press Sign in.',
      'Open your email. Type the 6-digit code you received and press Verify.',
    ],
    notes: [
      'Tick "Remember my student number" to have it filled in next time on that device.',
      '"Continue with Google" works if your Google email is the same email on your CDM Portal account. You still get the email code.',
      'On the Android app you can turn on fingerprint sign-in after you sign in. Only do this on your own phone.',
      'Never activated your account? Follow "First time: activate your account" below.',
    ],
  },
  {
    id: 'activate',
    title: 'First time: activate your account',
    lead: 'For students and alumni signing in for the very first time.',
    where: ['Website only'],
    needs: [
      'Your student number',
      'The email address you gave the school at enrollment',
      'A new password of at least 8 characters',
    ],
    steps: [
      `Go to ${WEBSITE}, open Sign in and choose "Activate student or alumni account".`,
      'Type your student number and the email you used at enrollment, then press "Send verification code".',
      'Open that email. Type the 6-digit code and press "Verify email".',
      'Choose your password, type it again to confirm, and press "Activate account".',
      'Sign in with your student number and new password (see "Students" above).',
    ],
    notes: [
      'No code arriving? Your account may not be ready yet, or the email does not match your school record. For your privacy the page does not say which.',
      'Lost access to that email, or it was typed wrong at enrollment? On the same screen choose "Request a visit". You get a reference by email; bring your physical school ID to the Registrar on the visit date.',
      'An account can only be activated once. If it is already active, sign in normally.',
    ],
  },
  {
    id: 'applicants',
    title: 'Applicants (Guest accounts)',
    lead: 'For people applying to CDM who are not yet students.',
    where: ['Website', 'Android app'],
    needs: [
      'An email address you can open (a code is sent there)',
      'Your name, birth date and gender',
      'Your address and contact number',
      'A username and a password of at least 8 characters that you choose',
    ],
    steps: [
      `Open ${WEBSITE} or the Android app, go to Sign in and choose "Create a Guest account".`,
      'Fill in your personal information, then your address and contact number.',
      'Type your email and press send. Enter the 6-digit code from your inbox to verify it.',
      'Choose a username and password, and agree to the Terms & Conditions and Privacy Policy.',
      'Review your details and create the account.',
      'From then on, sign in with your username and password, then the 6-digit code sent to your email.',
    ],
    notes: [
      'Pick a username you will remember. You need it, not your email, to sign in.',
      'When your enrollment is approved, the same account becomes a student account. From then on, sign in with your student number instead of your username.',
    ],
  },
  {
    id: 'professors',
    title: 'Professors',
    lead: 'For faculty entering and submitting grades.',
    where: ['Website only'],
    needs: [
      'The school email address the Registrar registered for you',
      'Your CDM Portal password (the first one comes from the Registrar)',
    ],
    steps: [
      `Open ${WEBSITE} on a computer or phone browser and go to Sign in.`,
      'Type your school email in the first box, then your password, and press Sign in. No email code is needed.',
    ],
    notes: [
      'The Android app and the desktop app do not accept professor accounts. Use the website, even on a phone.',
      '"Continue with Google" works if your Google account uses the same email the Registrar registered.',
      'Change your password any time in Settings after you sign in.',
    ],
  },
  {
    id: 'forgot',
    title: 'Forgot your password',
    lead: 'For students, applicants and professors whose account is active.',
    where: ['Website only'],
    needs: [
      'What you type in the first box when you sign in: student number, professor email, or username',
      'Access to the email address on your account (a code is sent there)',
      'A new password of at least 8 characters',
    ],
    steps: [
      `Go to ${WEBSITE}, open Sign in and choose "Forgot password?" under the password box.`,
      'Type your student number, professor email, or username, and press "Send code".',
      'Open your email. Type the 6-digit code, then your new password twice, and press "Change password".',
      'Sign in with your new password.',
    ],
    notes: [
      'The code works for 10 minutes. You can ask for a new code after 1 minute. After 5 wrong tries, ask for a new code.',
      'Changing your password signs you out on every device, including the Android app. Sign in again with the new password.',
      'Using the Android app? Open the website in your phone browser to reset your password, then sign in on the app.',
      'No code arriving? Check Spam. If the account is not active yet (first-time students: see "First time: activate your account") or you no longer have that email, visit the Office of the Registrar with your school ID.',
    ],
  },
  {
    id: 'registrar',
    title: 'Registrar staff and administrators',
    lead: 'For the Office of the Registrar.',
    where: ['Desktop app only'],
    needs: [
      'The CDM Portal desktop app installed on your office computer',
      'Your username and password from the system administrator',
    ],
    steps: [
      'Open the CDM Portal desktop app.',
      'Type your username and password and press Sign in. No email code is needed.',
    ],
    notes: [
      'The website and the Android app do not accept Registrar or administrator accounts.',
      'No email code is used on the desktop app, so keep your password private and lock the computer when you leave it.',
      'Forgot your password? The desktop app has no reset link. Ask the system administrator to reset it.',
      'When installing, Windows may show "Windows protected your PC". Choose "More info", then "Run anyway", only for the installer you received from the system administrator.',
    ],
  },
]

const codeFacts = [
  'The code has 6 digits and works for 5 minutes.',
  'Only the newest code works. Asking for a new one cancels the old one.',
  'You can ask for a new code after 1 minute.',
  'After 5 wrong tries, start signing in again to get a new code.',
  'Cannot find it? Check your Spam or Promotions folder, and make sure you are opening the email address the school has on record.',
]

const troubles = [
  ['"Invalid credentials"', 'Check what you typed in the first box: students use their student number, professors their school email, applicants and staff their username. Passwords are case-sensitive.'],
  ['"This account cannot use this application" or "available only through…"', 'You are using the wrong app for your account. Students and applicants: website or Android app. Professors: website. Registrar staff: desktop app.'],
  ['"This account is not active"', 'Your account is switched off or not yet activated. First-time students and alumni: follow "First time: activate your account". Otherwise contact the Office of the Registrar.'],
  ['Forgot your password', 'On the website choose "Forgot password?" under the password box (see "Forgot your password" above). If you cannot open the email on your account, visit the Office of the Registrar with your school ID.'],
  ['You were signed out by itself', 'For your safety the website signs you out after a while without activity, and the Android app after a day. Just sign in again.'],
]

const desktopTroubles = [
  ['"Invalid credentials"', 'Type your username, not your email, and check your password. Passwords are case-sensitive; check Caps Lock.'],
  ['"This account cannot use this application"', 'The desktop app accepts only Registrar staff and administrator accounts. Students, applicants and professors use the website.'],
  ['"This account is not active"', 'Your account is switched off. Ask the system administrator to turn it back on.'],
  ['Forgot your password', 'Ask the system administrator to reset it. Change it in Settings after you sign in.'],
  ['The app cannot connect', 'Check the office internet connection, then close and reopen the app. If it still fails, tell the system administrator.'],
]

const isDesktop = clientPlatform === 'desktop'
const visibleGroups = computed(() => groups.filter((group) => (group.id === 'registrar') === isDesktop))
const visibleTroubles = isDesktop ? desktopTroubles : troubles
const intro = isDesktop
  ? 'How Registrar staff and administrators sign in to the CDM Portal desktop app.'
  : 'Find who you are below to see where to sign in, what you need, and the steps. Each part prints on its own page, so the Registrar can post or hand out only the part people need.'

// The site uses hash routing, so a plain href="#students" would be read as a page address and
// send people back to sign in. Scroll to the section instead.
function showSection(id) {
  document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

function printGuide() {
  window.print()
}
</script>

<template>
  <main class="help-page" :class="{ 'website-help-page': clientPlatform === 'web' }">
    <header><RouterLink to="/login" class="brand"><img :src="logoUrl" alt="" width="1254" height="1254" /><span><strong>Colegio de Montalban</strong><small>CDM Portal</small></span></RouterLink><RouterLink to="/login" class="back">← Back to sign in</RouterLink></header>
    <section class="help-hero"><p>CDM Portal help</p><h1>How to sign in</h1><span>Last updated: {{ LAST_UPDATED }}</span></section>

    <article class="help-content">
      <div class="help-intro">
        <p>{{ intro }}</p>
        <button type="button" class="help-print" @click="printGuide">Print this guide</button>
      </div>

      <nav v-if="!isDesktop" class="help-chooser" aria-label="Choose who you are">
        <button v-for="group in visibleGroups" :key="group.id" type="button" @click="showSection(group.id)">{{ group.title }}</button>
        <button type="button" @click="showSection('email-code')">The email code</button>
        <button type="button" @click="showSection('trouble')">Trouble signing in</button>
      </nav>

      <section v-for="group in visibleGroups" :id="group.id" :key="group.id" class="help-group" :aria-labelledby="`${group.id}-title`">
        <p class="help-print-brand" aria-hidden="true">CDM Portal · How to sign in</p>
        <div class="help-group-head">
          <div>
            <h2 :id="`${group.id}-title`">{{ group.title }}</h2>
            <p>{{ group.lead }}</p>
          </div>
          <ul class="help-where" aria-label="Where to sign in"><li v-for="place in group.where" :key="place">{{ place }}</li></ul>
        </div>
        <div class="help-group-body">
          <div class="help-needs">
            <h3>What you need</h3>
            <ul><li v-for="item in group.needs" :key="item">{{ item }}</li></ul>
          </div>
          <div class="help-steps">
            <h3>Steps</h3>
            <ol><li v-for="step in group.steps" :key="step">{{ step }}</li></ol>
          </div>
        </div>
        <div v-if="group.notes.length" class="help-notes">
          <h3>Good to know</h3>
          <ul><li v-for="note in group.notes" :key="note">{{ note }}</li></ul>
        </div>
      </section>

      <section v-if="!isDesktop" id="email-code" class="help-group" aria-labelledby="email-code-title">
        <p class="help-print-brand" aria-hidden="true">CDM Portal · How to sign in</p>
        <div class="help-group-head"><div><h2 id="email-code-title">The email code</h2><p>Students and applicants get a 6-digit code by email each time they sign in on the website or the Android app.</p></div></div>
        <ul class="help-plain"><li v-for="fact in codeFacts" :key="fact">{{ fact }}</li></ul>
      </section>

      <section id="trouble" class="help-group" aria-labelledby="trouble-title">
        <p class="help-print-brand" aria-hidden="true">CDM Portal · How to sign in</p>
        <div class="help-group-head"><div><h2 id="trouble-title">Trouble signing in</h2><p>What a message means and what to do.</p></div></div>
        <dl class="help-trouble"><template v-for="[problem, answer] in visibleTroubles" :key="problem"><dt>{{ problem }}</dt><dd>{{ answer }}</dd></template></dl>
        <p v-if="isDesktop" class="help-contact">Still stuck? Contact the system administrator. Never share your password with anyone.</p>
        <p v-else class="help-contact">Still stuck? Visit the Office of the Registrar, Colegio de Montalban, Rodriguez, Rizal. Bring your school ID. Never share your password or email code with anyone, including staff.</p>
      </section>

      <div class="help-action">
        <p>Ready to sign in?</p>
        <div><RouterLink to="/terms" class="secondary">Terms & Conditions</RouterLink><RouterLink to="/login">Go to sign in</RouterLink></div>
      </div>
    </article>
    <footer>© 2026 Colegio de Montalban · CDM Portal</footer>
  </main>
</template>

<style scoped>
.help-page { min-height: 100vh; background: #f4f7f4; color: #25362c; }
.help-page > header { height: 78px; background: #fff; display: flex; align-items: center; justify-content: space-between; padding: 0 max(24px, calc((100% - 1050px) / 2)); border-bottom: 1px solid #e1e8e3; }
.brand { display: flex; align-items: center; gap: 11px; }
.brand img { width: 44px; height: 44px; aspect-ratio: 1; object-fit: contain; }
.brand strong { display: block; color: #165b38; font-family: Georgia, serif; font-size: .9rem; text-transform: uppercase; }
.brand small { display: block; color: #89948e; font-size: .6rem; font-weight: 800; letter-spacing: .16em; }
.back { color: #176c42; font-size: .8rem; font-weight: 800; white-space: nowrap; }
.help-hero { background: linear-gradient(120deg, #064729, #117347); color: #fff; padding: 60px max(24px, calc((100% - 900px) / 2)); }
.help-hero p { margin: 0; color: #e8cc56; font-size: .7rem; font-weight: 900; letter-spacing: .17em; text-transform: uppercase; }
.help-hero h1 { margin: 13px 0 10px; font-family: Georgia, serif; font-size: clamp(2.4rem, 6vw, 4rem); font-weight: 500; }
.help-hero span { color: rgba(255, 255, 255, .62); font-size: .76rem; }
.help-content { width: min(900px, calc(100% - 40px)); margin: 36px auto 70px; }
.help-intro { display: flex; align-items: center; justify-content: space-between; gap: 18px; }
.help-intro p { margin: 0; color: #596860; font-size: .98rem; line-height: 1.7; }
.help-print { flex: none; border: 1px solid #176c42; border-radius: 8px; background: #fff; color: #176c42; cursor: pointer; font: inherit; font-size: .82rem; font-weight: 800; padding: 10px 16px; }
.help-print:hover { background: #eaf4ee; }
.help-chooser { display: flex; flex-wrap: wrap; gap: 8px; margin: 24px 0 8px; }
.help-chooser button { border: 1px solid #cfdcd3; border-radius: 999px; background: #fff; color: #176c42; cursor: pointer; font: inherit; font-size: .82rem; font-weight: 800; padding: 8px 14px; }
.help-chooser button:hover { border-color: #176c42; }
.help-chooser button:focus-visible, .help-print:focus-visible { outline: 2px solid #d5af2e; outline-offset: 2px; }
.help-group { scroll-margin-top: 16px; margin-top: 22px; border: 1px solid #dce4de; border-radius: 14px; background: #fff; padding: 24px 26px; }
.help-print-brand { display: none; }
.help-group-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; border-bottom: 1px solid #e6ece8; padding-bottom: 14px; }
.help-group h2 { margin: 0 0 4px; color: #17482f; font-family: Georgia, serif; font-size: 1.4rem; }
.help-group-head p { margin: 0; color: #66746c; font-size: .9rem; line-height: 1.6; }
.help-where { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 6px; margin: 0; padding: 0; list-style: none; }
.help-group .help-where li + li { margin-top: 0; }
.help-where li { border-radius: 999px; background: #fff6d6; color: #6f5608; font-size: .74rem; font-weight: 850; padding: 5px 11px; white-space: nowrap; }
.help-group-body { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); gap: 26px; margin-top: 18px; }
.help-group h3 { margin: 0 0 8px; color: #b28e17; font-size: .72rem; font-weight: 900; letter-spacing: .13em; text-transform: uppercase; }
.help-group ul, .help-group ol { margin: 0; padding-left: 1.15rem; color: #3f4f46; font-size: .9rem; line-height: 1.65; }
.help-group li + li { margin-top: 6px; }
.help-steps ol { counter-reset: step; list-style: none; padding-left: 0; }
.help-steps li { counter-increment: step; position: relative; padding-left: 38px; min-height: 28px; }
.help-steps li::before { content: counter(step); position: absolute; left: 0; top: 0; display: grid; place-items: center; width: 26px; height: 26px; border-radius: 50%; background: #0b5a34; color: #fff; font-size: .78rem; font-weight: 900; }
.help-notes { margin-top: 18px; border-radius: 10px; background: #f1f7f3; padding: 14px 16px; }
.help-plain { margin-top: 16px !important; }
.help-trouble { margin: 16px 0 0; }
.help-trouble dt { color: #17482f; font-size: .92rem; font-weight: 850; }
.help-trouble dd { margin: 4px 0 14px; color: #3f4f46; font-size: .9rem; line-height: 1.65; }
.help-contact { margin: 6px 0 0; border-left: 4px solid #d5af2e; border-radius: 0 10px 10px 0; background: #fff9df; color: #5f5536; font-size: .86rem; line-height: 1.6; padding: 12px 15px; }
.help-action { margin-top: 30px; border-radius: 12px; background: #0b5a34; color: #fff; padding: 22px 24px; display: flex; align-items: center; justify-content: space-between; gap: 20px; }
.help-action p { margin: 0; }
.help-action > div { display: flex; flex-wrap: wrap; gap: 10px; }
.help-action a { border-radius: 7px; background: #efd052; color: #133e29; padding: 11px 17px; font-size: .78rem; font-weight: 850; }
.help-action a.secondary { background: transparent; border: 1px solid rgba(255, 255, 255, .45); color: #fff; }
.help-page > footer { background: #052e1b; color: rgba(255, 255, 255, .5); padding: 20px; text-align: center; font-size: .7rem; }

@media (max-width: 700px) {
  .help-page > header { height: 68px; }
  .brand strong { font-size: .75rem; }
  .help-hero { padding-block: 44px; }
  .help-intro { flex-direction: column; align-items: stretch; }
  .help-group { padding: 20px 18px; }
  .help-group-head { flex-direction: column; }
  .help-where { justify-content: flex-start; }
  .help-group-body { grid-template-columns: 1fr; gap: 18px; }
  .help-action { flex-direction: column; align-items: stretch; }
  .help-action > div { flex-direction: column; }
  .help-action a { text-align: center; }
}

/* Printing: one section per A4 page, with a small title line, and none of the page furniture. */
@media print {
  @page { size: A4; margin: 16mm 15mm; }
  .help-page > header, .help-hero, .help-intro, .help-chooser, .help-action, .help-page > footer { display: none; }
  .help-page { background: #fff; }
  .help-content { width: auto; margin: 0; }
  .help-group { margin: 0; border: 0; border-radius: 0; padding: 0; break-after: page; }
  .help-group:last-of-type { break-after: auto; }
  .help-print-brand { display: block; margin: 0 0 10px; color: #59695f; font-size: 9pt; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
  .help-group h2 { font-size: 22pt; }
  .help-group ul, .help-group ol, .help-trouble dd { font-size: 11.5pt; }
  .help-where li { border: 1px solid #b69326; }
  .help-steps li::before, .help-where li, .help-notes, .help-contact { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .help-group-body { grid-template-columns: 1fr; gap: 16px; }
}
</style>
