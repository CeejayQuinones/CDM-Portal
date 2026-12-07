import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { effectScope, nextTick, ref } from 'vue'
import { PETITION_BADGE_MIN_INTERVAL_MS, badgeText, usePetitionBadge } from '../src/composables/usePetitionBadge.js'
import { PETITIONS_SUMMARY_API, PETITION_STATUSES, filtersFromQuery, statusLabel, withdrawPetitionUrl, reopenPetitionUrl } from '../src/modules/enrollment/petitions.js'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('petition vocabulary covers withdrawn requests and the new endpoints', () => {
  assert.deepEqual(PETITION_STATUSES.map(item => item.value), ['pending', 'endorsed', 'declined', 'withdrawn'])
  assert.equal(statusLabel('pending'), 'Waiting for review')
  assert.equal(statusLabel('withdrawn'), 'Withdrawn')
  assert.equal(filtersFromQuery({ status: 'withdrawn' }).status, 'withdrawn')
  assert.equal(withdrawPetitionUrl(7), '/enrollment/academic/petitions/mine/7/withdraw')
  assert.equal(reopenPetitionUrl(7), '/enrollment/academic/petitions/7/reopen')
})

test('the staff badge counts pending petitions, refreshes on change, and stays quiet on errors', async () => {
  let clock = 1_000_000
  let pending = 3
  let fail = false
  const calls = []
  const client = { get: async url => { calls.push(url); if (fail) throw new Error('offline'); return { data: { data: { pending } } } } }
  const enabled = ref(true)
  const path = ref('/a')
  const scope = effectScope()
  const { badges, refresh } = scope.run(() => usePetitionBadge(enabled, path, { client, now: () => clock }))

  await refresh({ force: true })
  assert.deepEqual(badges.value, { 'enrollment-petitions': 3 })
  assert.deepEqual(calls, [PETITIONS_SUMMARY_API])

  // Moving between pages does not ask again within the minimum interval.
  path.value = '/b'; await nextTick(); await Promise.resolve()
  assert.equal(calls.length, 1)
  clock += PETITION_BADGE_MIN_INTERVAL_MS
  pending = 0
  path.value = '/c'; await nextTick(); await new Promise(resolve => setTimeout(resolve))
  assert.equal(calls.length, 2)
  assert.deepEqual(badges.value, {})

  fail = true
  await refresh({ force: true })
  assert.deepEqual(badges.value, {})

  enabled.value = false; await nextTick()
  assert.deepEqual(badges.value, {})
  scope.stop()
  assert.equal(badgeText(7), '7')
  assert.equal(badgeText(140), '99+')
})

test('staff can reopen a decision, see activity, export, and jump to the class', async () => {
  const queue = await read('src/modules/enrollment/EnrollmentPetitionQueue.vue')
  assert.match(queue, /<HistoryExportMenu :endpoint="PETITIONS_EXPORT_API" :params="exportParams"/)
  assert.match(queue, /apiClient\.patch\(reopenPetitionUrl\(reviewingId\.value\), \{ reason: reopenReason\.value\.trim\(\) \}\)/)
  assert.match(queue, /:disabled="saving \|\| Boolean\(petition\.added_class\)"/)
  assert.match(queue, /emit\('open-classes', petition\)/)
  assert.match(queue, /petition\.activity\?\.length/)
  assert.equal((queue.match(/announcePetitionChange\(\)/g) || []).length, 2)
  const view = await read('src/modules/enrollment/EnrollmentPetitionsView.vue')
  assert.match(view, /@open-classes="openClasses"/)
  assert.match(view, /<EnrollmentBackSubjectWorkbench v-else :focus="classFocus" \/>/)
})

test('students can withdraw a pending request (with a confirm step) and send a closed one again', async () => {
  const page = await read('src/modules/enrollment/EnrollmentPetitions.vue')
  assert.match(page, /if \(confirmWithdraw\.value !== petition\.id\) \{ confirmWithdraw\.value = petition\.id; return \}/)
  assert.match(page, /apiClient\.patch\(withdrawPetitionUrl\(petition\.id\)\)/)
  assert.match(page, /const canSendAgain = petition =>/)
  assert.match(page, /send\(petition\.subject_id, petition\.petition_type, againReason\.value\)/)
  assert.match(page, /label: 'Added to a class'/)
})

test('the class workbench handles retakes and openings', async () => {
  const workbench = await read('src/modules/enrollment/EnrollmentBackSubjectWorkbench.vue')
  assert.match(workbench, /petition_type: groupType\.value \|\| undefined/)
  assert.match(workbench, /'Endorse retake' : 'Endorse opening'/)
  assert.match(workbench, /watch\(\(\) => props\.focus, openFocus\)/)
})

test('the desktop menus show the pending count with a spoken label', async () => {
  const shell = await read('src/layouts/DesktopAppShell.vue')
  assert.match(shell, /usePetitionBadge\(petitionsInMenu/)
  for (const file of ['src/components/desktop/DesktopPrimaryRail.vue', 'src/components/desktop/DesktopContextPanel.vue']) {
    const source = await read(file)
    assert.match(source, /class="desktop-nav-badge"/)
    assert.match(source, /<span class="desktop-nav-badge-label"> pending<\/span>/)
  }
})
