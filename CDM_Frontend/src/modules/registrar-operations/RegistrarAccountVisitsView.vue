<script setup>
import StudentAccountVisitQueue from '../student-management/StudentAccountVisitQueue.vue'
</script>

<template>
  <div class="registrar-operations-page">
    <header class="operations-heading">
      <p>Registrar Operations</p>
      <h1>Account Visits</h1>
      <span>Help students who need an in-person identity check to regain account access.</span>
    </header>
    <StudentAccountVisitQueue start-open />
  </div>
</template>

<style scoped>
.registrar-operations-page{display:grid;gap:14px;min-width:0}
.operations-heading p{color:var(--color-dartmouth-green);font-size:.72rem;font-weight:800;letter-spacing:.08em;margin:0;text-transform:uppercase}
.operations-heading h1{color:var(--color-eerie-black);font-size:1.55rem;margin:3px 0}
.operations-heading span{color:var(--color-muted);font-size:.86rem}
</style>
