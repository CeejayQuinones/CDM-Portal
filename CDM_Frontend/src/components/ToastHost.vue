<script setup>
import { clientPlatform } from '../config/clientPlatform'
import { dismissToast, holdToast, releaseToast, toasts } from '../services/toast'
</script>

<template>
  <div class="toast-host" :class="{ 'toast-host--app': clientPlatform === 'mobile' }" aria-live="polite" aria-atomic="false">
    <TransitionGroup name="toast">
      <button v-for="toast in toasts" :key="toast.id" type="button" class="toast" :class="`toast--${toast.tone}`"
        title="Dismiss" @click="dismissToast(toast.id)" @mouseenter="holdToast(toast.id)" @mouseleave="releaseToast(toast.id)">
        <svg v-if="toast.tone === 'success'" aria-hidden="true" viewBox="0 0 16 16"><path d="M3.5 8.5l3 3 6-7" /></svg>
        <svg v-else aria-hidden="true" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6.2" /><path d="M8 7.2v4M8 4.8v.1" /></svg>
        <span>{{ toast.text }}</span>
      </button>
    </TransitionGroup>
  </div>
</template>

<style scoped>
/* Floats over the page: nothing below moves when a toast appears or fades. */
.toast-host{position:fixed;left:50%;bottom:calc(env(safe-area-inset-bottom,0px) + 24px);transform:translateX(-50%);z-index:3000;display:grid;justify-items:center;gap:6px;width:max-content;max-width:calc(100vw - 32px);pointer-events:none}
.toast{pointer-events:auto;display:inline-flex;align-items:center;gap:8px;max-width:min(440px,calc(100vw - 32px));padding:8px 14px;border:0;border-radius:999px;background:rgba(18,36,28,.92);color:#f4fbf7;font-family:inherit;font-size:.84rem;font-weight:500;line-height:1.35;text-align:left;box-shadow:0 6px 20px rgba(0,0,0,.18);backdrop-filter:blur(6px);cursor:pointer}
.toast span{overflow-wrap:anywhere}
.toast svg{flex:none;width:15px;height:15px;fill:none;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
.toast--success svg{stroke:#6fe0a8}
.toast--info svg{stroke:#9cc9ff}
.toast-enter-active,.toast-leave-active{transition:opacity .25s ease,transform .25s ease}
.toast-enter-from,.toast-leave-to{opacity:0;transform:translateY(8px)}
.toast-leave-active{position:absolute}
@media (prefers-reduced-motion:reduce){.toast-enter-active,.toast-leave-active{transition:opacity .15s linear}.toast-enter-from,.toast-leave-to{transform:none}}
/* Clear the bottom tab bar in the Android app. */
.toast-host--app{bottom:calc(env(safe-area-inset-bottom,0px) + 84px)}
</style>
