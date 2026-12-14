<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  title: { type: String, required: true },
  steps: { type: Array, required: true },
})
const emit = defineEmits(['update:modelValue'])
const stepIndex = ref(0)
const panel = ref(null)
const highlight = ref(null)
const panelPosition = ref({ top: '50%', left: '50%', transform: 'translate(-50%, -50%)' })
const step = computed(() => props.steps[stepIndex.value])
const mask = computed(() => {
  if (!highlight.value) return []
  const { top, bottom, left, right, height } = highlight.value
  return [
    { top: 0, left: 0, right: 0, height: `${top}px` },
    { top: `${bottom}px`, left: 0, right: 0, bottom: 0 },
    { top: `${top}px`, left: 0, width: `${left}px`, height: `${height}px` },
    { top: `${top}px`, left: `${right}px`, right: 0, height: `${height}px` },
  ]
})
let returnFocus = null
let frame = 0

function close() { emit('update:modelValue', false) }
function next() {
  if (stepIndex.value >= props.steps.length - 1) close()
  else stepIndex.value += 1
}
function previous() { if (stepIndex.value > 0) stepIndex.value -= 1 }

function updatePosition() {
  frame = 0
  if (!props.modelValue) return
  const target = step.value?.selector ? document.querySelector(step.value.selector) : null
  if (!target || !target.getClientRects().length) {
    highlight.value = null
    panelPosition.value = { top: '50%', left: '50%', transform: 'translate(-50%, -50%)' }
    return
  }

  const bounds = target.getBoundingClientRect()
  const viewportWidth = window.innerWidth
  const viewportHeight = window.innerHeight
  const top = Math.max(8, Math.min(viewportHeight - 16, bounds.top - 6))
  const bottom = Math.max(top + 8, Math.min(viewportHeight - 8, bounds.bottom + 6))
  const left = Math.max(8, Math.min(viewportWidth - 16, bounds.left - 6))
  const right = Math.max(left + 8, Math.min(viewportWidth - 8, bounds.right + 6))
  highlight.value = { top, bottom, left, right, width: right - left, height: bottom - top }

  const card = panel.value?.getBoundingClientRect()
  const cardWidth = card?.width || Math.min(370, viewportWidth - 24)
  const cardHeight = card?.height || 260
  const cardLeft = Math.max(12, Math.min(viewportWidth - cardWidth - 12, left))
  const below = bottom + 14
  const above = top - cardHeight - 14
  const cardTop = below + cardHeight <= viewportHeight - 12
    ? below
    : above >= 12 ? above : Math.max(12, viewportHeight - cardHeight - 12)
  panelPosition.value = { top: `${cardTop}px`, left: `${cardLeft}px`, transform: 'none' }
}

function schedulePosition() {
  if (frame) return
  frame = requestAnimationFrame(updatePosition)
}

async function revealStep() {
  await nextTick()
  const target = step.value?.selector ? document.querySelector(step.value.selector) : null
  target?.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'auto' })
  schedulePosition()
}

function handleKeydown(event) {
  if (event.key === 'Escape') {
    event.preventDefault()
    close()
    return
  }
  if (event.key !== 'Tab' || !panel.value) return
  const buttons = [...panel.value.querySelectorAll('button:not(:disabled)')]
  if (!buttons.length) return
  const first = buttons[0]
  const last = buttons[buttons.length - 1]
  if (event.shiftKey && (document.activeElement === first || !panel.value.contains(document.activeElement))) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && (document.activeElement === last || !panel.value.contains(document.activeElement))) {
    event.preventDefault()
    first.focus()
  }
}

function removeListeners() {
  window.removeEventListener('keydown', handleKeydown, true)
  window.removeEventListener('scroll', schedulePosition, true)
  window.removeEventListener('resize', schedulePosition)
  if (frame) cancelAnimationFrame(frame)
  frame = 0
}

watch(() => props.modelValue, async open => {
  if (!open) {
    removeListeners()
    highlight.value = null
    await nextTick()
    if (returnFocus?.isConnected) returnFocus.focus()
    returnFocus = null
    return
  }
  returnFocus = document.activeElement
  stepIndex.value = 0
  window.addEventListener('keydown', handleKeydown, true)
  window.addEventListener('scroll', schedulePosition, true)
  window.addEventListener('resize', schedulePosition)
  await revealStep()
  await nextTick()
  panel.value?.querySelector('[data-tour-next]')?.focus()
})
watch(stepIndex, revealStep)
onBeforeUnmount(removeListeners)
</script>

<template>
  <Teleport to="body">
    <div v-if="modelValue && step" class="guided-tour-layer">
      <div v-if="!highlight" class="guided-tour-shade guided-tour-shade--full"></div>
      <template v-else>
        <div v-for="(piece, index) in mask" :key="index" class="guided-tour-shade" :style="piece"></div>
        <div class="guided-tour-spotlight" :style="{ top: `${highlight.top}px`, left: `${highlight.left}px`, width: `${highlight.width}px`, height: `${highlight.height}px` }"></div>
      </template>
      <section ref="panel" class="guided-tour-card" :style="panelPosition" role="dialog" aria-modal="true" aria-labelledby="guided-tour-heading" aria-describedby="guided-tour-description">
        <div class="guided-tour-topline"><span>{{ title }}</span><span>Step {{ stepIndex + 1 }} of {{ steps.length }}</span></div>
        <h2 id="guided-tour-heading">{{ step.title }}</h2>
        <p id="guided-tour-description" aria-live="polite">{{ step.description }}</p>
        <ul v-if="step.details?.length"><li v-for="detail in step.details" :key="detail">{{ detail }}</li></ul>
        <div class="guided-tour-progress" aria-hidden="true"><span v-for="(_, index) in steps" :key="index" :class="{ current: index === stepIndex }"></span></div>
        <footer><button type="button" class="guided-tour-skip" @click="close">Skip tour</button><div><button type="button" class="guided-tour-back" :disabled="stepIndex === 0" @click="previous">Back</button><button type="button" class="guided-tour-next" data-tour-next @click="next">{{ stepIndex === steps.length - 1 ? 'Finish' : 'Next' }}</button></div></footer>
      </section>
    </div>
  </Teleport>
</template>

<style scoped>
.guided-tour-layer{position:fixed;inset:0;z-index:2000;pointer-events:none;font-family:var(--cdm-font-sans,Arial,sans-serif)}
.guided-tour-shade{position:fixed;background:rgb(6 22 17 / 68%);pointer-events:auto}
.guided-tour-shade--full{inset:0}
.guided-tour-spotlight{position:fixed;border:2px solid #f1c756;border-radius:10px;box-shadow:0 0 0 3px rgb(255 255 255 / 65%),0 0 22px rgb(241 199 86 / 35%);pointer-events:auto;transition:top .18s ease,left .18s ease,width .18s ease,height .18s ease}
.guided-tour-card{position:fixed;z-index:1;box-sizing:border-box;width:min(370px,calc(100vw - 24px));max-height:calc(100vh - 24px);overflow-y:auto;padding:17px 18px;border:1px solid var(--cdm-border,#d5ded8);border-radius:12px;background:var(--cdm-surface,#fff);box-shadow:0 20px 50px rgb(0 0 0 / 30%);color:var(--cdm-text,#182720);pointer-events:auto}
.guided-tour-topline{display:flex;justify-content:space-between;gap:12px;color:var(--cdm-primary,#087443);font-size:11px;font-weight:800;letter-spacing:.04em;text-transform:uppercase}
.guided-tour-topline span:last-child{color:var(--cdm-text-muted,#68786f);white-space:nowrap}
.guided-tour-card h2{margin:12px 0 6px;font-size:19px;line-height:1.2}
.guided-tour-card p,.guided-tour-card li{color:var(--cdm-text-secondary,#35463d);font-size:13px;line-height:1.5}
.guided-tour-card p{margin:0}.guided-tour-card ul{margin:10px 0 0;padding-left:19px}.guided-tour-card li+li{margin-top:5px}
.guided-tour-progress{display:flex;gap:4px;margin:16px 0 13px}.guided-tour-progress span{flex:1;height:3px;border-radius:999px;background:var(--cdm-border,#d5ded8)}.guided-tour-progress span.current{background:var(--cdm-primary,#087443)}
.guided-tour-card footer,.guided-tour-card footer>div{display:flex;align-items:center;gap:7px}.guided-tour-card footer{justify-content:space-between}.guided-tour-card button{min-height:34px;padding:6px 10px;border:1px solid var(--cdm-border,#d5ded8);border-radius:7px;background:var(--cdm-surface,#fff);color:var(--cdm-text,#182720);cursor:pointer;font:inherit;font-size:12px;font-weight:750}.guided-tour-card button:hover:not(:disabled){border-color:var(--cdm-primary,#087443)}.guided-tour-card button:focus-visible{outline:2px solid var(--cdm-focus,#d9a430);outline-offset:2px}.guided-tour-card button:disabled{cursor:default;opacity:.45}.guided-tour-card .guided-tour-skip{border-color:transparent;color:var(--cdm-text-muted,#68786f)}.guided-tour-card .guided-tour-next{min-width:64px;border-color:var(--cdm-primary,#087443);background:var(--cdm-primary,#087443);color:var(--cdm-on-primary,#fff)}
@media(max-width:480px){.guided-tour-card{left:12px!important;top:auto!important;bottom:12px;transform:none!important;max-height:min(45vh,330px)}.guided-tour-card h2{font-size:17px}}
@media(prefers-reduced-motion:reduce){.guided-tour-spotlight{transition:none}}
</style>
