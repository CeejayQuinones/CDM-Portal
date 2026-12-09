<script setup>
// Professor home: name, then the institutes, subjects and sections they handle this term; the counts that need
// attention; every class grouped by institute (each opens in Grade Entry); and where submitted grades stand.
import WebsiteActivityPanel from '../../components/website/WebsiteActivityPanel.vue'
import WebsitePageHeading from '../../components/website/WebsitePageHeading.vue'
import WebsiteQuickAction from '../../components/website/WebsiteQuickAction.vue'
import WebsiteWorkspace from '../../components/website/WebsiteWorkspace.vue'
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { isRouteOnClient } from '../../config/clientPlatform'
import { gradeSheetStatus } from '../grading/gradeSheetStatus.js'
import { groupProfessorClasses } from '../grading/professorClassGroups.js'
import { professorTeachingLoad } from './professorTeachingLoad.js'
import './websiteDashboard.css'

const props = defineProps({ dashboard: { type: Object, required: true }, loading: Boolean, error: { type: String, default: '' } })
defineEmits(['retry'])
const router = useRouter()
const classes = computed(() => props.dashboard.classes || [])
const institutes = computed(() => groupProfessorClasses(classes.value, ''))
const load = computed(() => professorTeachingLoad(classes.value))
const rejected = computed(() => (props.dashboard.grade_sheets || []).filter(sheet => gradeSheetStatus(sheet).tone === 'danger'))
const stats = computed(() => [
  { key: 'classes', label: 'Classes', value: props.dashboard.summary?.assigned_classes ?? 0, note: 'This term' },
  { key: 'students', label: 'Students', value: props.dashboard.summary?.students ?? 0, note: 'Across your classes' },
  { key: 'work', label: 'Needs grading', value: props.dashboard.summary?.grade_sheets_needing_work ?? 0, note: 'Not yet submitted' },
  { key: 'submitted', label: 'Waiting for review', value: props.dashboard.summary?.submitted_grade_sheets ?? 0, note: 'With the Registrar' },
  { key: 'rejected', label: 'Rejected', value: props.dashboard.summary?.rejected_grade_sheets ?? 0, note: 'Returned by the Registrar' },
])
const actions = [
  { title: 'Grade Entry', description: 'Enter scores and submit Midterm and Final grades.', to: { name: 'grading' } },
  { title: 'Grade Submission', description: 'See what you submitted and the Registrar’s decisions.', to: { name: 'grading-submission' } },
  { title: 'Assigned classes', description: 'Sections, schedules and class lists.', to: { name: 'enrollment-teaching' } },
  { title: 'Settings', description: 'Account details and appearance.', to: { name: 'professor-settings' } },
].filter(action => isRouteOnClient(router.resolve(action.to)))
const greeting = computed(() => { const hour = new Date().getHours(); return hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening' })
const plural = (count, word) => `${count} ${count === 1 ? word : word.endsWith('s') ? `${word}es` : `${word}s`}`
</script>

<template>
  <WebsiteWorkspace labelledby="professor-workspace-title" class="professor-home">
    <WebsitePageHeading eyebrow="Professor workspace" :title="loading ? 'Teaching workspace' : `${greeting}, ${dashboard.identity?.name || 'Professor'}`">
      <template #actions>
        <RouterLink class="dashboard-primary-action" :to="{ name: 'grading' }">Open Grade Entry</RouterLink>
      </template>
    </WebsitePageHeading>
    <div v-if="error" class="dashboard-error" role="alert"><span>{{ error }}</span><button type="button" @click="$emit('retry')">Try again</button></div>

    <!-- Right after the name: institutes, then the subjects and sections handled this term. -->
    <section class="professor-teaching" aria-labelledby="professor-workspace-title">
      <h2 id="professor-workspace-title" class="professor-visually-hidden">What you teach this term</h2>
      <div class="professor-teaching-meta">
        <span v-for="group in institutes" :key="group.code" class="professor-institute-chip" :data-institute="group.code">{{ group.name }}</span>
        <span v-if="!loading && !institutes.length" class="professor-institute-chip">{{ dashboard.identity?.department || 'No institute yet' }}</span>
        <span class="professor-teaching-id">Faculty ID {{ loading ? '—' : dashboard.identity?.faculty_id || 'not set' }}</span>
      </div>
      <p v-if="loading" class="professor-teaching-summary">Loading your classes…</p>
      <template v-else-if="load.subjects.length">
        <p class="professor-teaching-summary">You handle <strong>{{ plural(load.subjects.length, 'subject') }}</strong> in <strong>{{ plural(load.sections, 'section') }}</strong> · {{ plural(dashboard.summary?.students ?? 0, 'student') }}</p>
        <ul class="professor-subject-list" aria-label="Subjects and sections">
          <li v-for="subject in load.subjects" :key="subject.code"><strong>{{ subject.code }}</strong><span>{{ subject.name }}</span><em>{{ subject.sections.join(' · ') }}</em></li>
        </ul>
      </template>
      <p v-else class="professor-teaching-summary">No classes have been assigned to you yet. They appear here once Scheduling assigns them.</p>
    </section>

    <section class="professor-stat-row" aria-label="Your grading at a glance">
      <article v-for="stat in stats" :key="stat.key" :data-stat="stat.key" :data-alert="stat.key === 'rejected' && stat.value > 0 ? 'true' : null">
        <span>{{ stat.label }}</span><strong>{{ loading ? '—' : stat.value }}</strong><small>{{ stat.note }}</small>
      </article>
    </section>

    <div class="professor-home-grid">
      <section class="professor-class-panel" aria-labelledby="professor-classes-title">
        <header><div><p>This term</p><h2 id="professor-classes-title">My classes</h2></div><RouterLink :to="{ name: 'grading' }">All in Grade Entry →</RouterLink></header>
        <p v-if="loading" class="professor-panel-empty">Loading classes…</p>
        <p v-else-if="!classes.length" class="professor-panel-empty">No classes yet.</p>
        <div v-for="group in institutes" v-else :key="group.code" class="professor-class-institute" :data-institute="group.code">
          <h3><span aria-hidden="true">{{ group.code === 'UNASSIGNED' ? '?' : group.code }}</span>{{ group.name }}<small>{{ plural(group.classes.length, 'class') }}</small></h3>
          <ul>
            <li v-for="item in group.classes" :key="item.id">
              <RouterLink :to="{ name: 'grading', query: { class: item.id } }" :data-tone="gradeSheetStatus(item).tone">
                <span class="professor-class-name"><strong>{{ item.subject_code }}</strong>{{ item.subject_name }}</span>
                <span class="professor-class-section">{{ item.section }} · {{ plural(item.student_count || 0, 'student') }}</span>
                <span class="professor-class-status">{{ gradeSheetStatus(item).label }}</span>
              </RouterLink>
            </li>
          </ul>
        </div>
      </section>

      <aside class="professor-side">
        <section v-if="!loading && rejected.length" class="professor-attention" aria-labelledby="professor-attention-title">
          <h2 id="professor-attention-title">Needs your attention</h2>
          <ul>
            <li v-for="sheet in rejected" :key="sheet.id">
              <strong>{{ sheet.subject_code }} · {{ sheet.section }}</strong>
              <span>{{ gradeSheetStatus(sheet).label }}<template v-if="gradeSheetStatus(sheet).reason">: {{ gradeSheetStatus(sheet).reason }}</template></span>
            </li>
          </ul>
          <RouterLink :to="{ name: 'grading-submission' }">Review in Grade Submission →</RouterLink>
        </section>
        <WebsiteActivityPanel title="Grade submission status" eyebrow="Rejected first" :empty="loading ? 'Loading grade sheets…' : 'No grade sheets yet. They appear once you open a class in Grade Entry.'">
          <template v-if="!loading && dashboard.grade_sheets?.length">
            <ul class="professor-sheet-status-list">
              <li v-for="sheet in dashboard.grade_sheets" :key="sheet.id" :data-tone="gradeSheetStatus(sheet).tone"><div><strong>{{ sheet.subject_code }} · {{ sheet.section }}</strong><small>{{ gradeSheetStatus(sheet).detail }}</small></div><span class="professor-sheet-badge">{{ gradeSheetStatus(sheet).label }}</span></li>
            </ul>
          </template>
        </WebsiteActivityPanel>
      </aside>
    </div>

    <nav class="dashboard-action-grid professor-actions" aria-label="Professor shortcuts"><WebsiteQuickAction v-for="action in actions" :key="action.title" v-bind="action" /></nav>
  </WebsiteWorkspace>
</template>

<style scoped>
.professor-visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
/* Teaching strip directly under the name. */
.professor-teaching { margin: -12px 0 22px; display: grid; gap: 12px; }
.professor-teaching-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.professor-institute-chip { --chip: var(--website-emerald); display: inline-flex; align-items: center; gap: 7px; padding: 6px 12px 6px 10px; border: 1px solid color-mix(in srgb, var(--chip) 45%, transparent); border-radius: 999px; background: color-mix(in srgb, var(--chip) 13%, var(--website-card)); color: var(--website-ink); font-size: 13px; font-weight: 750; }
.professor-institute-chip::before { content: ''; width: 9px; height: 9px; border-radius: 50%; background: var(--chip); }
.professor-institute-chip[data-institute='ICS'], .professor-class-institute[data-institute='ICS'] { --chip: #e8741c; }
.professor-institute-chip[data-institute='ITE'], .professor-class-institute[data-institute='ITE'] { --chip: #1f63c6; }
.professor-institute-chip[data-institute='IBE'], .professor-class-institute[data-institute='IBE'] { --chip: #e2b100; }
.professor-teaching-id { color: var(--website-muted); font-size: 13px; font-weight: 650; }
.professor-teaching-summary { margin: 0; color: var(--website-muted); font-size: 14px; }
.professor-teaching-summary strong { color: var(--website-ink); }
.professor-subject-list { display: flex; flex-wrap: wrap; gap: 8px; margin: 0; padding: 0; list-style: none; }
.professor-subject-list li { display: inline-flex; flex-wrap: wrap; align-items: baseline; gap: 4px 8px; max-width: 100%; padding: 8px 12px; border: 1px solid var(--website-border); border-radius: 12px; background: var(--website-card); font-size: 13px; }
.professor-subject-list strong { color: var(--website-emerald); }
.professor-subject-list span { color: var(--website-ink); font-weight: 650; }
.professor-subject-list em { color: var(--website-muted); font-style: normal; font-size: 12px; }

/* Counts. */
.professor-stat-row { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; margin-bottom: 22px; }
.professor-stat-row article { display: grid; gap: 4px; padding: 16px 18px; border: 1px solid var(--website-border); border-top: 4px solid var(--stat, var(--website-emerald)); border-radius: 16px; background: var(--website-card); box-shadow: var(--website-shadow); }
.professor-stat-row [data-stat='classes'] { --stat: var(--website-gold); }
.professor-stat-row [data-stat='work'] { --stat: var(--website-info); }
.professor-stat-row [data-stat='submitted'] { --stat: var(--website-warning); }
.professor-stat-row [data-stat='rejected'] { --stat: var(--website-danger); }
.professor-stat-row [data-alert='true'] { background: color-mix(in srgb, var(--website-danger) 8%, var(--website-card)); border-color: var(--website-danger-border); }
.professor-stat-row span { color: var(--website-muted); font-size: 12px; font-weight: 750; letter-spacing: .02em; text-transform: uppercase; }
.professor-stat-row strong { color: var(--website-ink); font-size: 30px; line-height: 1.1; letter-spacing: -.02em; }
.professor-stat-row [data-alert='true'] strong { color: var(--website-danger); }
.professor-stat-row small { color: var(--website-muted); font-size: 12px; }

/* Classes by institute + side panels. */
.professor-home-grid { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(300px, 1fr); gap: 18px; align-items: start; margin-bottom: 22px; }
.professor-class-panel, .professor-attention { padding: 18px 20px; border: 1px solid var(--website-border); border-radius: 18px; background: var(--website-card); box-shadow: var(--website-shadow); }
.professor-class-panel > header { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; margin-bottom: 6px; }
.professor-class-panel > header p { margin: 0 0 4px; color: var(--website-emerald); font-size: 11px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
.professor-class-panel > header h2, .professor-attention h2 { margin: 0; color: var(--website-ink); font-size: 19px; }
.professor-class-panel > header a, .professor-attention > a { color: var(--website-emerald); font-size: 13px; font-weight: 750; text-decoration: none; }
.professor-panel-empty { color: var(--website-muted); font-size: 14px; }
.professor-class-institute { --chip: var(--website-emerald); margin-top: 14px; }
.professor-class-institute h3 { display: flex; align-items: center; gap: 9px; margin: 0 0 8px; color: var(--website-ink); font-size: 14px; }
.professor-class-institute h3 span { display: grid; place-items: center; min-width: 38px; height: 24px; padding: 0 6px; border-radius: 7px; background: var(--chip); color: #fff; font-size: 11px; font-weight: 850; letter-spacing: .04em; }
.professor-class-institute[data-institute='IBE'] h3 span { color: #2b2100; }
.professor-class-institute h3 small { margin-left: auto; color: var(--website-muted); font-size: 12px; font-weight: 650; }
.professor-class-institute ul { display: grid; gap: 6px; margin: 0; padding: 0; list-style: none; }
.professor-class-institute a { --tone: var(--website-muted); display: grid; grid-template-columns: minmax(0, 1fr) auto auto; align-items: center; gap: 4px 14px; padding: 10px 12px; border: 1px solid var(--website-border); border-left: 4px solid color-mix(in srgb, var(--chip) 70%, transparent); border-radius: 11px; color: var(--website-ink); text-decoration: none; transition: background-color 120ms ease, border-color 120ms ease; }
.professor-class-institute a:hover { background: color-mix(in srgb, var(--website-hover) 55%, var(--website-card)); border-color: var(--website-border-strong); }
.professor-class-institute a:focus-visible { outline: 3px solid var(--website-focus); outline-offset: 2px; }
.professor-class-institute a[data-tone='danger'] { --tone: var(--website-danger); }
.professor-class-institute a[data-tone='pending'] { --tone: var(--website-warning); }
.professor-class-institute a[data-tone='success'] { --tone: var(--website-success); }
.professor-class-name { display: flex; gap: 8px; min-width: 0; font-size: 13px; font-weight: 650; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.professor-class-name strong { color: var(--website-emerald); font-weight: 850; }
.professor-class-section { color: var(--website-muted); font-size: 12px; white-space: nowrap; }
.professor-class-status { padding: 3px 10px; border-radius: 999px; background: color-mix(in srgb, var(--tone) 14%, transparent); color: var(--tone); font-size: 11px; font-weight: 800; white-space: nowrap; }
.professor-side { display: grid; gap: 18px; }
.professor-attention { border-color: var(--website-danger-border); background: color-mix(in srgb, var(--website-danger) 6%, var(--website-card)); }
.professor-attention h2 { color: var(--website-danger); font-size: 16px; }
.professor-attention ul { display: grid; gap: 8px; margin: 10px 0 12px; padding: 0; list-style: none; }
.professor-attention li { display: grid; gap: 2px; font-size: 13px; }
.professor-attention li strong { color: var(--website-ink); }
.professor-attention li span { color: var(--website-danger); }
.professor-sheet-status-list { display: grid; gap: 8px; list-style: none; margin: 0; max-height: 360px; overflow: auto; padding: 0; }
.professor-sheet-status-list li { align-items: center; border: 1px solid var(--website-border); border-left: 4px solid var(--sheet-tone, var(--website-border)); border-radius: 10px; display: flex; gap: 12px; justify-content: space-between; padding: 10px 12px; }
.professor-sheet-status-list li div { display: grid; gap: 2px; min-width: 0; }
.professor-sheet-status-list strong { color: var(--website-ink); font-size: 13px; }
.professor-sheet-status-list small { color: var(--website-muted); font-size: 12px; }
.professor-sheet-badge { background: color-mix(in srgb, var(--sheet-tone, #64748b) 14%, transparent); border-radius: 999px; color: var(--sheet-tone, #475569); flex: none; font-size: 11px; font-weight: 800; padding: 4px 10px; }
.professor-sheet-status-list [data-tone="danger"] { --sheet-tone: var(--website-danger); }
.professor-sheet-status-list [data-tone="pending"] { --sheet-tone: var(--website-warning); }
.professor-sheet-status-list [data-tone="success"] { --sheet-tone: var(--website-success); }
.professor-actions { grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr)); }

@media (max-width: 1200px) { .professor-stat-row { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 980px) { .professor-home-grid { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 620px) {
  .professor-teaching { margin-top: 0; }
  .professor-stat-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .professor-class-institute a { grid-template-columns: minmax(0, 1fr) auto; }
  .professor-class-name { flex-wrap: wrap; column-gap: 6px; row-gap: 0; white-space: normal; overflow: visible; }
  .professor-class-section { grid-column: 1; grid-row: 2; }
  .professor-class-status { grid-column: 2; grid-row: 1 / span 2; }
}
@media (prefers-reduced-motion: reduce) { .professor-class-institute a { transition: none; } }
</style>
