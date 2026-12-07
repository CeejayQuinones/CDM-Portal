import assert from 'node:assert/strict'
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import test, { mock } from 'node:test'
import { dismissToast, holdToast, releaseToast, showToast, toastDuration, toasts } from '../src/services/toast.js'

const clear = () => [...toasts].forEach((toast) => dismissToast(toast.id))

test('a confirmation fades by itself, restarts instead of stacking, and waits while hovered', () => {
  mock.timers.enable({ apis: ['setTimeout'] })
  try {
    clear()
    showToast('Grading scale saved. It covers every grade from 0 to 100.')
    assert.equal(toasts.length, 1)
    mock.timers.tick(toastDuration('Grading scale saved. It covers every grade from 0 to 100.'))
    assert.equal(toasts.length, 0, 'gone without any click')

    showToast('Saved.')
    showToast('Saved.')
    assert.equal(toasts.length, 1, 'the same message is not shown twice')

    holdToast(toasts[0].id)
    mock.timers.tick(60000)
    assert.equal(toasts.length, 1, 'stays while the pointer is on it')
    releaseToast(toasts[0].id)
    mock.timers.tick(2000)
    assert.equal(toasts.length, 0)

    for (const text of ['one', 'two', 'three', 'four']) showToast(text)
    assert.deepEqual(toasts.map((toast) => toast.text), ['two', 'three', 'four'], 'at most three at once')
    assert.equal(showToast('   '), null)
  } finally {
    clear()
    mock.timers.reset()
  }
})

test('toasts float over the page, and screens no longer render inline success boxes', () => {
  const src = fileURLToPath(new URL('../src/', import.meta.url))
  const read = (path) => readFileSync(join(src, path), 'utf8')
  assert.match(read('App.vue'), /<ToastHost \/>/)
  assert.match(read('components/ToastHost.vue'), /\.toast-host\{position:fixed;/)
  const files = []
  ;(function walk(dir) { for (const name of readdirSync(dir)) { const path = join(dir, name); if (statSync(path).isDirectory()) walk(path); else if (path.endsWith('.vue')) files.push(path) } })(src)
  const inline = /<p v-if="(notice|success|saved|reviewSuccess)"[^>]*role="status"/
  const offenders = files.filter((file) => inline.test(readFileSync(file, 'utf8'))).map((file) => file.slice(src.length))
  assert.deepEqual(offenders, [])
  assert.match(read('modules/grading/GradingScaleManager.vue'), /<StatusToast v-model="notice" \/>/)
  // The workbook steps still read this flag, so the toast must not clear it.
  assert.match(read('modules/grading/GradingView.vue'), /<StatusToast :model-value="workbookDownloaded"/)
})
