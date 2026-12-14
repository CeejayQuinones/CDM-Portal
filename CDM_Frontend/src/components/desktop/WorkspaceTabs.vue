<script setup>
import { RouterLink } from 'vue-router'

defineProps({
  // [{ key, label, to }] — the pages of one workspace group, in order.
  tabs: { type: Array, required: true },
  active: { type: String, required: true },
  label: { type: String, default: 'Page sections' },
  // Optional counts shown beside a tab label, keyed by tab key.
  counts: { type: Object, default: () => ({}) },
})

// Line icons drawn like the sidebar's, one per kind of page.
const ICONS = Object.freeze({
  overview: 'M4 4h6v7H4zM14 4h6v4h-6zM14 12h6v8h-6zM4 15h6v5H4z',
  students: 'M16 20v-1.5a3.5 3.5 0 0 0-3.5-3.5h-5A3.5 3.5 0 0 0 4 18.5V20M10 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM20 20v-1.5a3.5 3.5 0 0 0-2.5-3.35M15.5 4.15a3.5 3.5 0 0 1 0 6.7',
  applicants: 'M16 20v-1.5a3.5 3.5 0 0 0-3.5-3.5h-5A3.5 3.5 0 0 0 4 18.5V20M10 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM19 8v6M16 11h6',
  requirements: 'M9 4h6v3H9zM15 5.5h2.5A1.5 1.5 0 0 1 19 7v12.5a1.5 1.5 0 0 1-1.5 1.5h-11A1.5 1.5 0 0 1 5 19.5V7a1.5 1.5 0 0 1 1.5-1.5H9M8.5 14l2.5 2.5 4.5-5',
  visits: 'M4 21h16M6 21V5a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v16M14 12.5h.01M9 8h2',
  'professor-accounts': 'M16 20v-1.5a3.5 3.5 0 0 0-3.5-3.5h-5A3.5 3.5 0 0 0 4 18.5V20M10 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM18 8v6M15 11h6',
  'registrar-accounts': 'M16 20v-1.5a3.5 3.5 0 0 0-3.5-3.5h-5A3.5 3.5 0 0 0 4 18.5V20M10 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM18 8v6M15 11h6',
  notices: 'M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4',
  logs: 'M4 12a8 8 0 1 0 2.35-5.65L4 8.7M4 4v4.7h4.7M12 8v4l3 2',
  grades: 'M4 19.5V5.5A1.5 1.5 0 0 1 5.5 4H19v13H5.5A1.5 1.5 0 0 0 4 18.5 1.5 1.5 0 0 0 5.5 20H19M8 8h7M8 11.5h5',
  requests: 'M7 3h7l4 4v14H7zM14 3v5h5M10 12h5M10 16h5',
  applications: 'M7 3h7l4 4v14H7zM14 3v5h5M10 12h5M10 16h5',
  submissions: 'M12 15V4M8 8l4-4 4 4M5 15v4a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-4',
  appointments: 'M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zM4 10h16M8 3v4M16 3v4M9 15l2 2 4-4',
  history: 'M4 12a8 8 0 1 0 2.35-5.65L4 8.7M4 4v4.7h4.7M12 8v4l3 2',
  results: 'M9 12l2 2 4-4M12 3l7 3v5c0 4.5-3 8-7 10-4-2-7-5.5-7-10V6z',
  programs: 'M3 9l9-5 9 5-9 5zM7 11.5V16c0 1.5 2.5 3 5 3s5-1.5 5-3v-4.5',
  exams: 'M9 4h6v3H9zM15 5.5h2.5A1.5 1.5 0 0 1 19 7v12.5a1.5 1.5 0 0 1-1.5 1.5h-11A1.5 1.5 0 0 1 5 19.5V7a1.5 1.5 0 0 1 1.5-1.5H9M9 12h6M9 16h4',
  questions: 'M9.1 9a3 3 0 0 1 5.8 1c0 2-3 2.5-3 4.5M12 18h.01M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z',
  originals: 'M4 7l2-3h12l2 3M4 7v12a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V7M4 7h16M10 11h4',
  records: 'M4 6h16M4 12h16M4 18h10',
  subjects: 'M4 19.5V5.5A1.5 1.5 0 0 1 5.5 4H19v13H5.5A1.5 1.5 0 0 0 4 18.5 1.5 1.5 0 0 0 5.5 20H19',
  sections: 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
  scheduling: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 3',
  periods: 'M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zM4 10h16M8 3v4M16 3v4',
  configuration: 'M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0M14 4v4M8 10v4M16 16v4',
  physical: 'M4 4h16v6H4zM4 14h16v6H4zM10 7h4M10 17h4',
  import: 'M12 4v11M8 11l4 4 4-4M5 15v4a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-4',
  reports: 'M5 20V10M12 20V4M19 20v-7',
})
const iconFor = (key) => ICONS[key] || 'M5 5h14v14H5z'
</script>

<template>
  <nav class="workspace-tabs" :aria-label="label">
    <RouterLink
      v-for="tab in tabs"
      :key="tab.key"
      :to="tab.to"
      class="workspace-tab"
      :class="{ 'is-active': active === tab.key }"
      :aria-current="active === tab.key ? 'page' : undefined"
      :data-tab="tab.key"
    >
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="iconFor(tab.key)" stroke-linecap="round" stroke-linejoin="round" /></svg>
      <span>{{ tab.label }}</span>
      <span v-if="Number(counts[tab.key])" class="workspace-tab-count" :aria-label="`${counts[tab.key]} open`">{{ Number(counts[tab.key]).toLocaleString() }}</span>
    </RouterLink>
  </nav>
</template>

<style scoped>
/* Bound in the same deep-green cover as the sidebar, so the tabs read as part of the app's navigation:
   cream labels with line icons, a soft highlight on hover, and the sidebar's gold marker under the open task. */
.workspace-tabs {
  --tabs-binding: var(--ledger-binding, #10392a);
  --tabs-deep: var(--ledger-binding-deep, #0b2c1f);
  --tabs-ink: var(--ledger-binding-ink, #ece6d5);
  --tabs-hover: var(--ledger-binding-hover, rgb(255 255 255 / 7%));
  --tabs-gold: var(--ledger-gold, #b2873a);
  display: flex;
  flex-wrap: wrap;
  align-items: stretch;
  gap: 2px;
  margin: 0 0 6px;
  padding: 6px 10px 0;
  border-radius: 8px;
  background: var(--tabs-binding);
  border-bottom: 1px solid color-mix(in srgb, var(--tabs-deep) 70%, black);
  box-shadow: 0 6px 14px rgb(4 20 13 / 14%);
}
.workspace-tab {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 9px;
  min-height: 44px;
  padding: 8px 16px 10px;
  border-radius: 6px 6px 0 0;
  color: color-mix(in srgb, var(--tabs-ink) 82%, transparent);
  font-size: .87rem;
  font-weight: 500;
  text-decoration: none;
  white-space: nowrap;
}
.workspace-tab > svg { flex: 0 0 17px; width: 17px; height: 17px; opacity: .75; }
.workspace-tab:hover { background: var(--tabs-hover); color: var(--tabs-ink); }
.workspace-tab:hover > svg { opacity: 1; }
.workspace-tab:focus-visible { outline: 2px solid var(--tabs-gold); outline-offset: -2px; }
.workspace-tab.is-active { background: rgb(255 255 255 / 9%); color: #fff; font-weight: 650; }
.workspace-tab.is-active > svg { opacity: 1; color: var(--tabs-gold); }
/* The sidebar's gold marker, laid along the bottom edge of the open tab. */
.workspace-tab.is-active::after {
  content: '';
  position: absolute;
  left: 12px;
  right: 12px;
  bottom: 0;
  height: 3px;
  border-radius: 2px 2px 0 0;
  background: var(--tabs-gold);
}
.workspace-tab + .workspace-tab::before {
  content: '';
  position: absolute;
  left: -2px;
  top: 14px;
  bottom: 14px;
  width: 1px;
  background: rgb(255 255 255 / 9%);
}
.workspace-tab.is-active::before, .workspace-tab.is-active + .workspace-tab::before { display: none; }
/* Same gold count pill as the sidebar's pending badges. */
.workspace-tab-count {
  min-width: 20px;
  padding: 3px 6px;
  border-radius: 999px;
  background: var(--tabs-gold);
  color: #1b1606;
  font-size: .72rem;
  font-variant-numeric: tabular-nums;
  font-weight: 800;
  line-height: 1;
  text-align: center;
}
@media (max-width: 720px) { .workspace-tab { flex: 1 1 auto; justify-content: center; padding-inline: 12px; } }
@media (prefers-reduced-motion: no-preference) { .workspace-tab { transition: color .15s ease, background-color .15s ease; } }
@media print { .workspace-tabs { display: none; } }
</style>

<style>
/* Desktop app: the band runs edge to edge along the top of the workspace, continuing the sidebar,
   and stays in view while the page scrolls. */
html.cdm-desktop-client .workspace-tabs {
  position: sticky;
  top: -26px;
  z-index: 5;
  margin: -26px calc(-1 * clamp(18px, 2.4vw, 36px)) 20px;
  padding-inline: clamp(12px, 1.6vw, 26px);
  border-radius: 0;
}
@media (max-width: 1040px) {
  html.cdm-desktop-client .workspace-tabs { top: -18px; margin: -18px -18px 16px; }
}
</style>
