<script setup>
import { computed, ref, useId, watch } from 'vue'

const props = defineProps({
  currentPage: {
    type: Number,
    required: true,
  },
  lastPage: {
    type: Number,
    required: true,
  },
  busy: {
    type: Boolean,
    default: false,
  },
  total: {
    type: Number,
    default: null,
  },
  totalLabel: {
    type: String,
    default: 'records',
  },
  ariaLabel: {
    type: String,
    default: 'Pagination',
  },
})

const emit = defineEmits(['page-change'])
const pageInputId = useId()
const validationId = `${pageInputId}-validation`
const pageDraft = ref('')
const validationMessage = ref('')

const hasPreviousPage = computed(() => props.currentPage > 1)
const hasNextPage = computed(() => props.currentPage < props.lastPage)
const formattedTotal = computed(() =>
  props.total === null ? null : new Intl.NumberFormat('en-PH').format(props.total),
)

watch(
  [() => props.currentPage, () => props.lastPage],
  ([currentPage]) => {
    pageDraft.value = String(currentPage)
    validationMessage.value = ''
  },
  { immediate: true },
)

function emitPageChange(page) {
  validationMessage.value = ''

  if (props.busy || !Number.isSafeInteger(page) || page < 1 || page > props.lastPage || page === props.currentPage)
    return

  emit('page-change', page)
}

function submitPage() {
  const value = String(pageDraft.value ?? '').trim()

  if (!value) {
    validationMessage.value = 'Enter a page number.'
    return
  }

  if (!/^\d+$/.test(value)) {
    validationMessage.value = 'Enter a whole page number.'
    return
  }

  const page = Number(value)

  if (!Number.isSafeInteger(page)) {
    validationMessage.value = 'Enter a valid page number.'
    return
  }

  if (page < 1 || page > props.lastPage) {
    validationMessage.value = `Enter a page from 1 to ${props.lastPage}.`
    return
  }

  if (page === props.currentPage) {
    validationMessage.value = ''
    pageDraft.value = String(props.currentPage)
    return
  }

  emitPageChange(page)
}
</script>

<template>
  <nav v-if="lastPage > 1" class="pagination-controls" :aria-label="ariaLabel">
    <p class="page-summary" aria-live="polite">
      Page <strong>{{ currentPage }}</strong> of {{ lastPage }}<span v-if="formattedTotal !== null"> · {{ formattedTotal }} {{ totalLabel }}</span>
    </p>

    <div class="page-actions">
      <form class="page-jump" novalidate @submit.prevent="submitPage">
        <label :for="pageInputId">Go to page</label>
        <input
          :id="pageInputId"
          v-model="pageDraft"
          type="number"
          inputmode="numeric"
          min="1"
          :max="lastPage"
          step="1"
          :disabled="busy"
          :aria-invalid="validationMessage ? 'true' : 'false'"
          :aria-describedby="validationMessage ? validationId : undefined"
          @input="validationMessage = ''"
        />
        <button class="go-button" type="submit" :disabled="busy">Go</button>
        <small v-if="validationMessage" :id="validationId" class="validation-message" role="alert">
          {{ validationMessage }}
        </small>
      </form>

      <div class="page-steps">
        <button
          class="page-button"
          type="button"
          :disabled="busy || !hasPreviousPage"
          aria-label="Go to previous page"
          @click="emitPageChange(currentPage - 1)"
        >
          <span aria-hidden="true">‹</span> Previous
        </button>
        <button
          class="page-button"
          type="button"
          :disabled="busy || !hasNextPage"
          aria-label="Go to next page"
          @click="emitPageChange(currentPage + 1)"
        >
          Next <span aria-hidden="true">›</span>
        </button>
      </div>
    </div>
  </nav>
</template>

<style scoped>
/* One quiet row: where you are on the left, how to move on the right. Every control shares one height. */
.pagination-controls {
  --pager-height: 36px;
  --pager-accent: var(--accent, var(--color-dartmouth-green, #0e5e3d));
  --pager-line: var(--border-strong, var(--color-border, #c9c0ac));
  --pager-surface: var(--bg-surface, #fff);
  --pager-ink: var(--text-primary, var(--color-eerie-black, #1c2620));
  --pager-muted: var(--text-secondary, var(--color-muted, #646960));
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 10px 20px;
  justify-content: space-between;
  margin-top: 16px;
}

.page-summary {
  color: var(--pager-muted);
  font-size: 0.84rem;
  font-variant-numeric: tabular-nums;
  margin: 0;
}

.page-summary strong {
  color: var(--pager-ink);
  font-weight: 650;
}

.page-actions {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 10px 16px;
  margin-left: auto;
}

.page-jump {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin: 0;
}

.page-jump label {
  color: var(--pager-muted);
  font-size: 0.8rem;
  font-weight: 500;
  margin: 0;
}

.page-jump input {
  appearance: textfield;
  background: var(--pager-surface);
  border: 1px solid var(--pager-line);
  border-radius: 4px;
  box-sizing: border-box;
  color: var(--pager-ink);
  font: inherit;
  font-size: 0.86rem;
  font-variant-numeric: tabular-nums;
  height: var(--pager-height);
  min-height: 0;
  padding: 0 6px;
  text-align: center;
  width: 58px;
}

.page-jump input::-webkit-inner-spin-button,
.page-jump input::-webkit-outer-spin-button {
  appearance: none;
  margin: 0;
}

.page-jump input[aria-invalid='true'] {
  border-color: var(--danger, #a5362c);
}

.page-steps {
  display: inline-flex;
}

.page-button,
.go-button {
  align-items: center;
  background: var(--pager-surface);
  border: 1px solid var(--pager-line);
  box-sizing: border-box;
  color: var(--pager-ink);
  cursor: pointer;
  display: inline-flex;
  font: inherit;
  font-size: 0.84rem;
  font-weight: 600;
  gap: 6px;
  height: var(--pager-height);
  justify-content: center;
  line-height: 1;
  min-height: 0;
  padding: 0 12px;
  transition: background-color 120ms ease, border-color 120ms ease, color 120ms ease;
}

.go-button {
  border-radius: 4px;
  min-width: 44px;
}

/* Previous and Next read as one segmented control. */
.page-steps .page-button:first-child {
  border-radius: 4px 0 0 4px;
}

.page-steps .page-button + .page-button {
  border-left-width: 0;
  border-radius: 0 4px 4px 0;
}

.page-button span {
  font-size: 1.1rem;
  line-height: 0;
  margin-top: -2px;
}

.page-button:not(:disabled):hover,
.go-button:not(:disabled):hover {
  border-color: var(--pager-accent);
  color: var(--pager-accent);
}

.page-steps .page-button + .page-button:not(:disabled):hover {
  box-shadow: inset 1px 0 0 var(--pager-accent);
}

.page-button:focus-visible,
.go-button:focus-visible,
.page-jump input:focus-visible {
  outline: 2px solid var(--pager-accent);
  outline-offset: 2px;
  position: relative;
}

.page-button:disabled,
.go-button:disabled {
  color: var(--pager-muted);
  cursor: not-allowed;
  opacity: 0.55;
}

.validation-message {
  color: var(--danger, #a5362c);
  flex-basis: 100%;
  font-size: 0.76rem;
  line-height: 1.3;
  text-align: right;
}

@media (max-width: 620px) {
  .pagination-controls,
  .page-actions {
    align-items: stretch;
    flex-direction: column;
    margin-left: 0;
    width: 100%;
  }

  .page-summary {
    text-align: center;
  }

  .page-jump {
    justify-content: center;
  }

  .page-steps {
    display: grid;
    grid-template-columns: 1fr 1fr;
  }

  .validation-message {
    text-align: center;
  }
}

@media (prefers-reduced-motion: reduce) {
  .page-button,
  .go-button {
    transition: none;
  }
}
</style>
