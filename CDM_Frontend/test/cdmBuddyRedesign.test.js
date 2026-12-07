import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { BUDDY_SHORTCUTS, buddyLinkLabel } from '../src/config/buddyModuleGuidance.js'

const buddy = await readFile(new URL('../src/components/CDMBuddy.vue', import.meta.url), 'utf8')

test('Buddy buttons say where a notice goes', () => {
  assert.equal(buddyLinkLabel('/enrollment/schedule?record=12'), 'Open My Schedule')
  assert.equal(buddyLinkLabel('/enrollment/my-petitions'), 'Open Petitions')
  assert.equal(buddyLinkLabel('/enrollment/status'), 'Open Enrollment')
  assert.equal(buddyLinkLabel('/settings'), 'Open Settings')
  assert.equal(buddyLinkLabel('/enrollment-other'), 'Open related page')
  assert.match(buddy, /\{\{ linkLabel \}\}/)
})

test('the card has a header, a numbered pager in both directions, and quick links only the role may open', () => {
  assert.match(buddy, /<strong>CDM Buddy<\/strong>/)
  assert.match(buddy, /aria-label="Show previous CDM Buddy notice"/)
  assert.match(buddy, /`\$\{selected\.value \+ 1\} of \$\{displayNotices\.value\.length\}`/)
  assert.match(buddy, /router\.resolve\(item\.to\)\.meta\?\.roles\?\.includes\(role\)/)
  assert.match(buddy, /item\.to === route\.path/)
  for (const role of ['Student', 'Guest']) assert.ok(BUDDY_SHORTCUTS[role].length >= 3, role)
})

test('the mascot shows an update count, a sleeping face, and readable buttons in dark mode', () => {
  assert.match(buddy, /class="buddy-badge"/)
  assert.match(buddy, /Open CDM Buddy\$\{updates\}\. Drag to reposition\./)
  assert.match(buddy, /\.dock-right \.buddy-badge \{ left: -4px; right: auto; \}/)
  assert.match(buddy, /aria-label="Smiling green mountain explorer mascot"/)
  assert.match(buddy, /\.sleeping \.mascot-eyes \{[^}]*scaleY\(\.14\)/)
  assert.match(buddy, /\.primary-action \{[^}]*color: var\(--website-on-primary, #fff\)/)
  assert.doesNotMatch(buddy, /\.primary-action \{[^}]*color: #fff/)
})

test('on Android and phone-width screens the card is a compact sheet beside the mascot', () => {
  assert.match(buddy, /clientPlatform === 'mobile' \|\| narrowScreen\.value/)
  assert.match(buddy, /:style="sheetStyle"/)
  assert.match(buddy, /58dvh/)
  assert.match(buddy, /\.buddy-card\.compact \{[^}]*position: fixed;/)
  assert.match(buddy, /\.buddy-card\.compact \.buddy-shortcuts \{[^}]*overflow-x: auto/)
})

test('the mascot has two arms: the left one hangs down and only rises to wave', () => {
  assert.equal((buddy.match(/stroke="#e9b288"/g) || []).length, 2)
  assert.match(buddy, /<path d="M71 79 L84 91" stroke="#e9b288"/)
  assert.match(buddy, /class="mascot-wave-arm"><path d="M29 79 L16 93"/)
  assert.match(buddy, /\.mascot-wave-arm \{ transform-box: view-box; transform-origin: 29px 79px; \}/)
  assert.match(buddy, /@keyframes buddy-wave \{ 0%, 100% \{ transform: rotate\(0\); \}/)
})
