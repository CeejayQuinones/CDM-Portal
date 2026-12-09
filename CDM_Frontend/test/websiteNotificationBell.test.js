import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { build } from 'esbuild'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { mkdtemp, rm } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import path from 'node:path'

const read = file => readFile(new URL(`../${file}`, import.meta.url), 'utf8')

async function helpers() {
  const dir = await mkdtemp(path.join(tmpdir(), 'bell-'))
  const outfile = path.join(dir, 'helpers.mjs')
  await build({ entryPoints: [fileURLToPath(new URL('../src/config/enrollmentNotifications.js', import.meta.url))], bundle: true, platform: 'node', format: 'esm', outfile, logLevel: 'silent' })
  const module = await import(pathToFileURL(outfile))
  return { module, cleanup: () => rm(dir, { recursive: true, force: true }) }
}

test('each notification opens the page that shows it, for Students and Professors', async () => {
  const { module, cleanup } = await helpers()
  try {
    const { notificationMeta, notificationAge } = module
    assert.deepEqual(notificationMeta({ data: { event: 'back_subject_add', reference_id: 42 } }, 'Student'), { title: 'Subject added to your load', link: '/enrollment/schedule?record=42', tone: 'good' })
    assert.equal(notificationMeta({ data: { event: 'petition_reviewed' } }, 'Student').link, '/enrollment/my-petitions')
    assert.equal(notificationMeta({ data: { event: 'schedule_published' } }, 'Professor').link, '/enrollment/teaching')
    assert.equal(notificationMeta({ data: { event: 'back_subject_roster_changed' } }, 'Professor').title, 'Class list changed')
    // A returned (rejected) grade sheet opens that class in Grading.
    assert.deepEqual(notificationMeta({ data: { event: 'grade_sheet_returned', reference_id: 9 } }, 'Professor'), { title: 'Final grades returned', link: '/grading?class=9', tone: 'warn' })
    assert.equal(notificationMeta({ data: { event: 'midterm_returned', reference_id: 9 } }, 'Professor').title, 'Midterm grades returned')
    assert.equal(notificationMeta({ data: { event: 'midterm_returned' } }, 'Professor').link, '/grading')
    assert.equal(notificationMeta({ data: { event: 'something_new' } }, 'Student').link, '/enrollment/status')
    const now = Date.parse('2026-12-06T12:00:00Z')
    assert.equal(notificationAge('2026-12-06T11:59:40Z', now), 'Just now')
    assert.equal(notificationAge('2026-12-06T11:15:00Z', now), '45 min ago')
    assert.equal(notificationAge('2026-12-06T09:00:00Z', now), '3 h ago')
    assert.equal(notificationAge('2026-12-05T10:00:00Z', now), 'Yesterday')
  } finally { await cleanup() }
})

test('the topbar shows the bell only for Student and Professor accounts and keeps one popover open', async () => {
  const [topbar, bell, view, student] = await Promise.all([
    read('src/components/website/WebsiteTopbar.vue'),
    read('src/components/website/WebsiteNotificationBell.vue'),
    read('src/modules/enrollment/EnrollmentAcademicView.vue'),
    read('src/modules/enrollment/EnrollmentStudent.vue'),
  ])
  assert.match(topbar, /<WebsiteNotificationBell v-if="showNotifications" v-model:open="notificationsOpen" :role="role" \/>/)
  assert.match(topbar, /NOTIFICATION_ROLES\.includes\(props\.role\)/)
  assert.match(topbar, /watch\(notificationsOpen, open => \{[\s\S]{0,80}closeSearch\(false\)/)
  // Badge, all/unread, mark one or all as read, older pages, and a periodic count refresh.
  assert.match(bell, /:aria-label="label"/)
  assert.match(bell, /class="bell-badge"/)
  assert.match(bell, /setFilter\('unread'\)/)
  assert.match(bell, /`\$\{API\}\/read-all`/)
  assert.match(bell, /Show older notifications/)
  assert.match(bell, /setInterval\(refreshCount, REFRESH_MS\)/)
  assert.match(bell, /event\.key === 'Escape'/)
  // The old in-page "Enrollment updates" panel is gone.
  assert.doesNotMatch(view + student, /EnrollmentNotices/)
})
