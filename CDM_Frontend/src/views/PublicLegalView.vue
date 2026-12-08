<script setup>
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { portalSealUrl as logoUrl } from '../config/portalSeal'
import { clientPlatform } from '../config/clientPlatform'

const route = useRoute()
const isPrivacy = computed(() => route.name === 'privacy')
const LAST_UPDATED = 'December 8, 2026'

// Each section is [heading, paragraph or list of points]. Keep these in step with what the portal
// actually does; the Privacy Policy names every outside service that receives personal data.
const terms = [
  ['About CDM Portal', 'CDM Portal is the online records and services system of Colegio de Montalban, Rodriguez, Rizal. It is available as a website, a Windows desktop app for staff, and an Android app. These terms apply to all three.'],
  ['Your account', [
    'Guest accounts are for applicants. Student, Professor, Registrar and Administrator accounts are created or approved by the school.',
    'Keep your password, email sign-in codes and claim codes to yourself. You are responsible for what is done with your account.',
    'Tell the Office of the Registrar right away if you think someone else has used your account.',
    'The school may suspend or close an account that is misused, or that no longer belongs to a current applicant, student or employee.',
  ]],
  ['Signing in', [
    'Sign-in may ask for a one-time code sent to your email address. Codes expire after a few minutes and can be used only once.',
    'You may sign in with a Google account that is linked to your CDM Portal account.',
    'On the Android app you may turn on fingerprint sign-in. Only turn it on for a phone that is yours: anyone whose fingerprint is saved on that phone can then open your account. Remove a phone in Settings › Security if you lose it or give it away.',
    'For your safety, sessions end on their own: after a period without activity on the website, and after a day on the Android app.',
  ]],
  ['Acceptable use', [
    'Use the portal only for school, academic and Registrar purposes.',
    'Do not try to reach records that are not yours, get around security checks, overload the service, or pretend to be someone else.',
    'Do not upload files that are false, altered, harmful or that belong to another person.',
  ]],
  ['Accurate information', 'Give complete and truthful information in applications, enrollment forms, requests and uploaded documents. Submitting false information or altered documents may lead to the request being refused, the account being suspended, and action under school policies.'],
  ['Enrollment and admission', [
    'Submitting an application does not guarantee admission or enrollment. Applications are reviewed by authorized school staff.',
    'Your Official Registration Form (OVRF) from the portal is not official until the Registrar verifies it, it is signed, and it carries the official school stamp.',
    'Original documents must be handed in at the Registrar when asked. Enrollment may stay incomplete until they are received.',
  ]],
  ['Document requests and appointments', [
    'Approved requests are claimed in person on the appointment date, using your claim code.',
    'If you miss your appointment, the request is cancelled automatically the next day and you will need to request the document again.',
    'Processing times and requirements follow the Registrar\'s rules and may change.',
  ]],
  ['Notifications', 'The portal and the Android app send updates about your requests, enrollment, admission and school announcements. They are a convenience: always check the portal for the current status, and do not rely on a notification arriving. You can turn notifications off in your phone\'s settings and choose some types in Settings.'],
  ['Availability', 'The school works to keep the portal running but does not promise it will always be available or free of errors. Access may be paused for maintenance, security or other operational reasons.'],
  ['Changes to these terms', 'These terms may be updated as the portal changes. The date at the top shows the latest version. Continuing to use the portal after a change means you accept the updated terms.'],
  ['Questions', 'Questions about these terms or your account can be brought to the Office of the Registrar, Colegio de Montalban, Rodriguez, Rizal.'],
]

const privacy = [
  ['Who is responsible', 'Colegio de Montalban, through its Office of the Registrar, decides how personal data in CDM Portal is used. The portal follows the Data Privacy Act of 2012 (Republic Act No. 10173) and its rules.'],
  ['What we collect', [
    'Identity and contact details: name, birth date, gender, civil status, nationality, address, email address, contact number and profile photo.',
    'School records: student or applicant number, program, enrollment and schedules, grades, academic standing, admission application and exam results.',
    'Documents you upload or hand in, such as birth certificates, report cards, transcripts and certificates, and the Registrar\'s checks on them.',
    'Requests and appointments: the documents you request, appointment dates and their status.',
    'Account and security records: sign-in history, the device type and IP address used, and records of what staff change in your records.',
  ]],
  ['Why we use it', [
    'To create and protect your account and confirm it is you when you sign in.',
    'To process admission, enrollment, grades, document requests and other Registrar services.',
    'To send you updates and reminders about those services and school announcements.',
    'To keep accurate school records as required by school policy and education regulations.',
    'To find and fix problems in the portal and keep it secure.',
  ]],
  ['Fingerprint sign-in', 'Your fingerprint never leaves your phone and is never sent to the school. The phone only confirms to the app that it recognised you. The portal keeps a random device key for that phone, its model name and when it was last used. The key stops working after 90 days without use, when you change or reset your password, or when you remove the phone in Settings › Security.'],
  ['Notifications on your phone', 'The Android app uses Google Firebase Cloud Messaging to deliver notifications. To do this, your phone gets a delivery code from Google that the portal stores with your account, and the text of each notification passes through Google\'s service. Notifications contain short updates, never grades, passwords or uploaded documents. The delivery code is deleted when you sign out or uninstall the app.'],
  ['Error reports', 'When something goes wrong in the website or app, a short technical report is sent to the portal so administrators can fix it. Email addresses, codes, long numbers and similar details are removed from these reports before they are saved.'],
  ['Who can see your information', [
    'You, for your own records.',
    'Authorized school staff, only as their role requires. For example, professors see the classes they teach, and Registrar staff handle records and requests.',
    'Google, only for signing in with Google (if you use it) and for delivering phone notifications, as described above.',
    'Government agencies, when the law requires it.',
  ]],
  ['Other services', 'The school email service sends your sign-in codes and request emails. Campus weather on the dashboard comes from Open-Meteo, using the campus location only, never yours. The portal does not sell personal data or use it for advertising.'],
  ['On your device', 'The website and apps save some things on your device so they keep working: your sign-in session, the username you chose to remember, your display settings, and, on the Android app, the protected fingerprint sign-in key. Signing out removes your session.'],
  ['How long we keep it', [
    'School records such as enrollment, grades and transcripts are kept as long as school policy and education regulations require.',
    'Email sign-in codes expire within minutes. Unused fingerprint sign-in keys expire after 90 days.',
    'Security and error records are kept only as long as needed to protect and fix the portal.',
  ]],
  ['How we protect it', 'Passwords are stored in a form that cannot be read back. Connections are encrypted. Uploaded documents are kept in protected storage that only authorized staff can open. Important changes to records are logged.'],
  ['Your rights', [
    'Under the Data Privacy Act you may ask what personal data the school holds about you and get a copy.',
    'You may ask for wrong or incomplete data to be corrected.',
    'You may object to, or ask to limit, uses of your data that are not required for your schooling.',
    'You may ask for data to be deleted where the school is not required to keep it. Official school records may need to be kept.',
    'You may complain to the National Privacy Commission.',
  ]],
  ['Contact', 'For privacy questions or requests, contact the Office of the Registrar, Colegio de Montalban, Rodriguez, Rizal, who will refer you to the school\'s Data Protection Officer.'],
  ['Changes to this policy', 'This policy will be updated when the portal changes how it uses personal data. The date at the top shows the latest version.'],
]
</script>

<template>
  <main class="legal-page" :class="{ 'website-legal-page': clientPlatform === 'web' }">
    <header><RouterLink to="/login" class="brand"><img :src="logoUrl" alt="" width="1254" height="1254" /><span><strong>Colegio de Montalban</strong><small>CDM Portal</small></span></RouterLink><RouterLink to="/login" class="back">← Back to homepage</RouterLink></header>
    <section class="legal-hero"><p>CDM Portal</p><h1>{{ isPrivacy ? 'Privacy Policy' : 'Terms & Conditions' }}</h1><span>Last updated: {{ LAST_UPDATED }}</span></section>
    <article class="legal-content">
      <p class="intro">{{ isPrivacy
        ? 'This policy explains what personal information CDM Portal collects, why, who can see it, and the choices and rights you have. It covers the website, the desktop app and the Android app.'
        : 'These terms apply when you create or use a CDM Portal account on the website, the desktop app or the Android app. Please read them together with the Privacy Policy.' }}</p>
      <nav class="legal-toc" aria-label="On this page">
        <strong>On this page</strong>
        <ol><li v-for="(item, index) in (isPrivacy ? privacy : terms)" :key="item[0]"><a :href="`#section-${index + 1}`">{{ item[0] }}</a></li></ol>
      </nav>
      <section v-for="(item, index) in (isPrivacy ? privacy : terms)" :id="`section-${index + 1}`" :key="item[0]">
        <span>{{ String(index + 1).padStart(2, '0') }}</span>
        <div>
          <h2>{{ item[0] }}</h2>
          <ul v-if="Array.isArray(item[1])"><li v-for="point in item[1]" :key="point">{{ point }}</li></ul>
          <p v-else>{{ item[1] }}</p>
        </div>
      </section>
      <p class="review-note">Prepared by the CDM Portal project team for Colegio de Montalban. The school may revise this page after its formal review.</p>
      <div class="legal-action">
        <p>{{ isPrivacy ? 'Also read the Terms & Conditions.' : 'Also read the Privacy Policy.' }}</p>
        <div><RouterLink :to="isPrivacy ? '/terms' : '/privacy'" class="secondary">{{ isPrivacy ? 'Terms & Conditions' : 'Privacy Policy' }}</RouterLink><RouterLink to="/login">Return to CDM Portal</RouterLink></div>
      </div>
    </article>
    <footer>© 2026 Colegio de Montalban · CDM Portal</footer>
  </main>
</template>

<style scoped>
.legal-page{min-height:100vh;background:#f4f7f4;color:#25362c}.legal-page>header{height:78px;background:#fff;display:flex;align-items:center;justify-content:space-between;padding:0 max(24px,calc((100% - 1050px)/2));border-bottom:1px solid #e1e8e3}.brand{display:flex;align-items:center;gap:11px}.brand img{width:44px;height:44px}.brand strong{display:block;color:#165b38;font-family:Georgia,serif;font-size:.9rem;text-transform:uppercase}.brand small{display:block;color:#89948e;font-size:.6rem;font-weight:800;letter-spacing:.16em}.back{color:#176c42;font-size:.8rem;font-weight:800}.legal-hero{background:linear-gradient(120deg,#064729,#117347);color:#fff;padding:70px max(24px,calc((100% - 900px)/2))}.legal-hero p{margin:0;color:#e8cc56;font-size:.7rem;font-weight:900;letter-spacing:.17em;text-transform:uppercase}.legal-hero h1{margin:13px 0 10px;font-family:Georgia,serif;font-size:clamp(2.5rem,6vw,4.3rem);font-weight:500}.legal-hero span{color:rgba(255,255,255,.58);font-size:.76rem}.legal-content{width:min(900px,calc(100% - 40px));margin:45px auto 75px}.draft-notice{border-left:4px solid #d5af2e;background:#fff9df;border-radius:0 10px 10px 0;padding:16px 19px}.draft-notice strong{color:#755c09;font-size:.82rem}.draft-notice p{margin:5px 0 0;color:#776f55;font-size:.8rem;line-height:1.6}.intro{margin:35px 0;color:#596860;font-size:1rem;line-height:1.75}.legal-content>section{display:grid;grid-template-columns:45px 1fr;gap:16px;border-top:1px solid #dce4de;padding:25px 0}.legal-content>section>span{color:#b28e17;font-family:Georgia,serif;font-size:1.1rem}.legal-content h2{margin:0 0 8px;color:#17482f;font-family:Georgia,serif;font-size:1.25rem}.legal-content section p{margin:0;color:#66746c;font-size:.88rem;line-height:1.7}.legal-action{margin-top:30px;border-radius:12px;background:#0b5a34;color:#fff;padding:24px;display:flex;align-items:center;justify-content:space-between;gap:20px}.legal-action p{margin:0}.legal-action a{border-radius:7px;background:#efd052;color:#133e29;padding:11px 17px;font-size:.78rem;font-weight:850}.legal-page>footer{background:#052e1b;color:rgba(255,255,255,.5);padding:20px;text-align:center;font-size:.7rem}@media(max-width:600px){.legal-page>header{height:68px}.brand strong{font-size:.75rem}.back{font-size:0;width:34px}.back::after{content:'←';font-size:1.2rem}.legal-hero{padding-block:52px}.legal-action{align-items:stretch;flex-direction:column}.legal-action a{text-align:center}}
</style>

<style scoped>
.website-legal-page .brand img { aspect-ratio: 1; object-fit: contain; object-position: center; }
</style>

<style scoped>
.legal-content ul { margin: 0; padding-left: 1.1rem; color: #66746c; font-size: .88rem; line-height: 1.7; }
.legal-content li + li { margin-top: 6px; }
.legal-content > section { scroll-margin-top: 20px; }
.legal-toc { margin: 0 0 30px; border: 1px solid #dce4de; border-radius: 12px; background: #fff; padding: 18px 20px; }
.legal-toc strong { color: #17482f; font-size: .78rem; letter-spacing: .08em; text-transform: uppercase; }
.legal-toc ol { columns: 2; column-gap: 28px; margin: 10px 0 0; padding-left: 1.2rem; color: #b28e17; font-size: .85rem; line-height: 1.9; }
.legal-toc a { color: #176c42; font-weight: 700; }
.review-note { margin: 26px 0 0; color: #7b877f; font-size: .78rem; line-height: 1.6; }
.legal-action > div { display: flex; flex-wrap: wrap; gap: 10px; }
.legal-action a.secondary { background: transparent; border: 1px solid rgba(255,255,255,.45); color: #fff; }
@media (max-width: 600px) { .legal-toc ol { columns: 1; } .legal-action > div { flex-direction: column; } }
@media print {
  .legal-page > header, .legal-toc, .legal-action, .legal-page > footer { display: none; }
  .legal-page { background: #fff; }
  .legal-hero { background: none; color: #17482f; padding: 0 0 12px; }
  .legal-hero p, .legal-hero span { color: #59695f; }
  .legal-content { width: auto; margin: 0; }
  .legal-content > section { break-inside: avoid; }
}
</style>
