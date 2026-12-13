<script setup>
import { computed } from 'vue'

/**
 * A thin line beside a long grade table with a marker for each student that needs attention, placed
 * by position from the first row (top) to the last (bottom): yellow = score error, red = failed,
 * green = highlighted. Clicking a marker scrolls to that student.
 */
const props = defineProps({
  rows: { type: Array, default: () => [] }, // [{ id, index, label, kinds: ['error'|'failed'|'highlighted'] }]
  total: { type: Number, default: 0 },
  scroller: { type: Object, default: null }, // the scrolling element that contains rows with data-row-id
})

const KIND_ORDER = ['error', 'failed', 'highlighted']
const KIND_LABEL = { error: 'Score error', failed: 'Failed', highlighted: 'Highlighted' }
// Set inline: the Grading page styles every button (.grading-page button), which would otherwise win.
const KIND_COLOR = { error: '#e0a800', failed: 'var(--danger, #c62828)', highlighted: 'var(--success, #1b8a4b)' }

const marks = computed(() => props.rows.map((row) => ({
  ...row,
  kind: KIND_ORDER.find((kind) => row.kinds.includes(kind)),
  top: props.total ? ((row.index + 0.5) / props.total) * 100 : 0,
  title: `${row.index + 1}. ${row.label}: ${row.kinds.map((kind) => KIND_LABEL[kind]).join(', ')}`,
})))

function jump(row) {
  const element = props.scroller
  const target = element?.querySelector(`[data-row-id="${CSS.escape(String(row.id))}"]`)
  if (!element || !target) return
  target.scrollIntoView({
    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
    block: 'center',
    inline: 'nearest',
  })
}
</script>

<template>
  <nav class="row-markers-track" aria-label="Students with score errors, failed grades or highlights">
    <button v-for="mark in marks" :key="mark.id" type="button" class="row-marker" :data-kind="mark.kind"
      :style="{ top: `${mark.top}%`, background: KIND_COLOR[mark.kind], border: 'none', borderRadius: '3px', boxShadow: 'none', padding: 0, minHeight: 0, minWidth: 0 }" :title="mark.title" :aria-label="`Go to ${mark.title}`" @click="jump(mark)" />
  </nav>
</template>

<style scoped>
.row-markers-track{position:relative;width:12px;margin-right:8px;min-height:120px}
.row-markers-track::before{content:'';position:absolute;top:0;bottom:0;left:5px;width:2px;border-radius:1px;background:var(--border-color)}
.row-marker{position:absolute;left:0;width:12px;height:6px;margin-top:-3px;padding:0;border:0;border-radius:3px;cursor:pointer}
.row-marker:hover,.row-marker:focus-visible{height:10px;margin-top:-5px;outline:2px solid var(--text-primary);outline-offset:1px;z-index:1}
</style>
