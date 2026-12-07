<script setup>
import { nextTick, ref } from 'vue'
import EnrollmentPetitionQueue from './EnrollmentPetitionQueue.vue'
import EnrollmentBackSubjectWorkbench from './EnrollmentBackSubjectWorkbench.vue'
import './enrollment.css'
import './registrarEnrollmentComplete.css'
const activeTab = ref('requests')
const classFocus = ref(null)
function openClasses(petition) {
  classFocus.value = petition
  switchTab('back')
}
async function switchTab(tab) {
  activeTab.value = tab
  await nextTick()
  document.getElementById(`petitions-tab-${tab}`)?.focus()
}
</script>

<template>
  <section class="enrollment-workspace en-staff-modern en-petitions-workspace">
    <header class="en-modern-header">
      <div>
        <p>Enrollment management</p>
        <h1>Subject petitions</h1>
        <span>Review requests, then add endorsed students to a class.</span>
      </div>
    </header>
    <div class="en-petitions-tabs" role="tablist" aria-label="Petition workspaces">
      <button id="petitions-tab-requests" type="button" role="tab" aria-controls="petitions-panel" :aria-selected="activeTab === 'requests' ? 'true' : 'false'" :tabindex="activeTab === 'requests' ? 0 : -1" @click="activeTab = 'requests'" @keydown.right.prevent="switchTab('back')" @keydown.left.prevent="switchTab('back')">Requests</button>
      <button id="petitions-tab-back" type="button" role="tab" aria-controls="petitions-panel" :aria-selected="activeTab === 'back' ? 'true' : 'false'" :tabindex="activeTab === 'back' ? 0 : -1" @click="activeTab = 'back'" @keydown.right.prevent="switchTab('requests')" @keydown.left.prevent="switchTab('requests')">Petition classes</button>
    </div>
    <div id="petitions-panel" role="tabpanel" :aria-labelledby="activeTab === 'back' ? 'petitions-tab-back' : 'petitions-tab-requests'">
      <EnrollmentPetitionQueue v-if="activeTab === 'requests'" @open-classes="openClasses" />
      <EnrollmentBackSubjectWorkbench v-else :focus="classFocus" />
    </div>
  </section>
</template>

<style scoped>
.en-petitions-workspace { max-width: 1280px; margin-inline: auto; }
.en-petitions-workspace > .en-modern-header { display:flex; align-items:flex-end; justify-content:space-between; gap:20px; }
.en-petitions-workspace > .en-modern-header p { color:var(--accent,#075f43); font-size:.72rem; font-weight:800; letter-spacing:.08em; text-transform:uppercase; margin:0 0 4px; }
.en-petitions-workspace > .en-modern-header h1 { margin:0; font-size:clamp(1.4rem,2.2vw,1.8rem); }
.en-petitions-workspace > .en-modern-header span { display:block; margin-top:4px; color:var(--text-secondary,#66766c); }
.en-petitions-tabs { display:flex; gap:4px; margin-top:12px; border-bottom:1px solid var(--color-border,#d9e2dc); }
.en-petitions-tabs [role=tab] { min-height:38px; padding:8px 16px; border:1px solid transparent; border-bottom:0; border-radius:8px 8px 0 0; margin-bottom:-1px; background:transparent; color:var(--text-secondary,#66766c); cursor:pointer; font:inherit; font-weight:650; }
.en-petitions-tabs [role=tab]:hover { color:var(--text-primary,#172b22); }
.en-petitions-tabs [role=tab][aria-selected=true] { border-color:var(--color-border,#d9e2dc); background:var(--surface-1,#fff); color:var(--accent,#075f43); }
.en-petitions-tabs [role=tab]:focus-visible { outline:2px solid var(--accent,#075f43); outline-offset:-2px; }
@media (max-width: 640px) { .en-petitions-workspace > .en-modern-header { display:block; } }
</style>
