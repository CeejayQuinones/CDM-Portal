<script setup>
import { ref } from 'vue'
import GuidedTour from './GuidedTour.vue'

defineProps({
  id: { type: String, required: true },
  title: { type: String, required: true },
  instructions: { type: Array, required: true },
  steps: { type: Array, required: true },
  inline: { type: Boolean, default: false },
})

const tourOpen = ref(false)
</script>

<template>
  <aside class="how-to-use-guide" :class="{ 'how-to-use-guide--inline': inline }">
    <span tabindex="0" :aria-describedby="`${id}-tooltip`">How to use</span>
    <div :id="`${id}-tooltip`" class="how-to-use-guide__tooltip">
      <strong>{{ title }}</strong>
      <ol><li v-for="instruction in instructions" :key="instruction">{{ instruction }}</li></ol>
      <button type="button" @click="tourOpen = true">Start guided tour</button>
    </div>
  </aside>
  <GuidedTour v-model="tourOpen" :title="title" :steps="steps" />
</template>

<style scoped>
.how-to-use-guide{position:fixed;right:24px;bottom:20px;z-index:60;font-family:var(--cdm-font-sans,Arial,sans-serif)}
.how-to-use-guide--inline{position:relative;right:auto;bottom:auto;z-index:70;flex:none}
.how-to-use-guide>span{display:inline-block;padding:4px 0;border-bottom:1px dashed currentColor;color:var(--cdm-primary,#087443);cursor:help;font-size:12px;font-weight:700}
.how-to-use-guide>span:focus-visible{outline:2px solid var(--cdm-focus,#d9a430);outline-offset:3px}
.how-to-use-guide__tooltip{position:absolute;right:0;bottom:100%;box-sizing:border-box;width:min(340px,calc(100vw - 32px));max-height:calc(100vh - 90px);overflow-y:auto;padding:14px 16px;border:1px solid var(--cdm-border,#d5ded8);border-radius:10px;background:var(--cdm-surface,#fff);box-shadow:0 10px 30px rgb(0 0 0 / 18%);color:var(--cdm-text,#182720);font-size:12px;line-height:1.45;opacity:0;pointer-events:none;transform:translateY(4px);transition:opacity .16s ease,transform .16s ease,visibility .16s;visibility:hidden}
.how-to-use-guide__tooltip strong{font-size:13px}.how-to-use-guide__tooltip ol{margin:8px 0 0;padding-left:18px}.how-to-use-guide__tooltip li+li{margin-top:5px}
.how-to-use-guide__tooltip button{display:block;width:100%;min-height:34px;margin-top:12px;border:1px solid var(--cdm-primary,#087443);border-radius:7px;background:var(--cdm-primary,#087443);color:var(--cdm-on-primary,#fff);cursor:pointer;font:inherit;font-size:12px;font-weight:700}
.how-to-use-guide__tooltip button:focus-visible{outline:2px solid var(--cdm-focus,#d9a430);outline-offset:2px}
.how-to-use-guide--inline .how-to-use-guide__tooltip{top:calc(100% + 8px);bottom:auto}
.how-to-use-guide:is(:hover,:focus-within) .how-to-use-guide__tooltip{opacity:1;pointer-events:auto;transform:none;visibility:visible}
@media(max-width:680px){.how-to-use-guide{right:14px;bottom:14px}}
@media(prefers-reduced-motion:reduce){.how-to-use-guide__tooltip{transition:none}}
</style>
