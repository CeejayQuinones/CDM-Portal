<script setup>
import { portalSealUrl } from '../../config/portalSeal'

defineProps({
  decorative: { type: Boolean, default: false },
})
</script>

<template>
  <img :src="portalSealUrl" :alt="decorative ? '' : 'Colegio de Montalban seal'" width="512" height="512" decoding="async" />
</template>

<style scoped>
img { display: block; aspect-ratio: 1; max-width: 100%; object-fit: contain; object-position: center; }
</style>
