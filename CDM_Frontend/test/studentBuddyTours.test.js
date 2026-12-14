import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

import { ROUTE_ROLES } from '../src/config/accessControl.js'
import { studentBuddyTourForRoute } from '../src/config/studentBuddyTours.js'

const read = path => readFile(new URL(`../${path}`, import.meta.url), 'utf8')

test('each safe Student page has a specific, optional Buddy tour', () => {
  const excluded = new Set(['home', 'settings', 'student-admission-exam'])
  for (const [routeName, roles] of Object.entries(ROUTE_ROLES)) {
    if (!roles.includes('Student') || excluded.has(routeName)) continue
    const tour = studentBuddyTourForRoute(routeName)
    assert.ok(tour, `missing tour for ${routeName}`)
    assert.ok(tour.title && tour.message, routeName)
    assert.ok(tour.steps.length >= 2, routeName)
    assert.ok(tour.steps.every(step => step.title && step.description), routeName)
  }
  assert.equal(studentBuddyTourForRoute('student-admission-exam'), null)
  assert.equal(studentBuddyTourForRoute('registrar-dashboard'), null)
})

test('Buddy greets every Student page change and offers the existing guided tour', async () => {
  const [buddy, proactive] = await Promise.all([
    read('src/components/CDMBuddy.vue'),
    read('src/composables/useBuddyProactive.js'),
  ])
  assert.match(buddy, /pageKey = computed\(\(\) => buddyVisible\.value && authStore\.currentRole === 'Student' \? route\.path : moduleKey\.value\)/)
  assert.match(buddy, /repeatOnNavigation: computed\(\(\) => authStore\.currentRole === 'Student'\)/)
  assert.match(proactive, /watch\(pageKey, \(page, previous\) =>/)
  assert.match(proactive, /!unref\(repeatOnNavigation\)/)
  assert.match(buddy, /Start page tour/)
  assert.match(buddy, /<GuidedTour v-if="studentTour" v-model="tourOpen"/)
  assert.match(buddy, /if \(!studentTour\.value\) return/)
})
