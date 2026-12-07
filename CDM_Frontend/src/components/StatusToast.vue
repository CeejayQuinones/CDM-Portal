<script setup>
import { watch } from 'vue'
import { showToast } from '../services/toast'

// Drop-in for the old inline success boxes: <StatusToast v-model="notice" />.
// The message is shown as a floating toast and the model is cleared, so setting the same
// message again shows it again and nothing stays on the page.
const props = defineProps({
  modelValue: { type: [String, Boolean, Number], default: '' },
  // Fixed wording for flag-style models, e.g. <StatusToast v-model="downloaded" text="Download started." />.
  text: { type: String, default: '' },
  tone: { type: String, default: 'success' },
})
const emit = defineEmits(['update:modelValue'])

watch(() => props.modelValue, (value) => {
  if (!value) return
  showToast(props.text || String(value), { tone: props.tone })
  emit('update:modelValue', typeof value === 'boolean' ? false : '')
}, { immediate: true })
</script>

<template><!-- rendered by ToastHost --></template>
