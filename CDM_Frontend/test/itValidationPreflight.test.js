import test from 'node:test'
import assert from 'node:assert/strict'
import { validateItValidationTargets } from '../scripts/it-validation-preflight.mjs'

const testTargets = {
  IT_VALIDATION_WEB_URL: 'https://it-validation.cdm.example.edu',
  IT_VALIDATION_API_URL: 'https://api-it-validation.cdm.example.edu',
  IT_VALIDATION_DB_DATABASE: 'cdm_it_validation',
  VITE_API_BASE_URL: 'https://api-it-validation.cdm.example.edu/api',
  VITE_DESKTOP_API_BASE_URL: 'https://api-it-validation.cdm.example.edu/api',
  VITE_ANDROID_APK_URL: 'none',
}

test('IT validation accepts matching separate test targets for each client', () => {
  for (const platform of ['web', 'mobile', 'desktop']) {
    assert.equal(validateItValidationTargets(testTargets, platform).database, 'cdm_it_validation')
  }
})

test('IT validation rejects the existing Website, API, and database', () => {
  for (const changes of [
    { IT_VALIDATION_WEB_URL: 'https://cdm-portal.pages.dev' },
    { IT_VALIDATION_API_URL: 'https://api.cdmportal.xyz' },
    { IT_VALIDATION_DB_DATABASE: 'cdm_portal' },
  ]) {
    assert.throws(() => validateItValidationTargets({ ...testTargets, ...changes }), /must not use|separate test database/)
  }
})

test('IT validation rejects a client pointed at a different API', () => {
  assert.throws(() => validateItValidationTargets({ ...testTargets, VITE_API_BASE_URL: 'https://api.cdmportal.xyz/api' }), /must equal the test API/)
  assert.throws(() => validateItValidationTargets({ ...testTargets, VITE_DESKTOP_API_BASE_URL: 'https://api.cdmportal.xyz/api' }, 'desktop'), /must equal the test API/)
})

test('IT validation rejects placeholders and missing configuration', () => {
  assert.throws(() => validateItValidationTargets({ ...testTargets, IT_VALIDATION_API_URL: 'https://api.example.invalid' }), /non-placeholder test hostname/)
  assert.throws(() => validateItValidationTargets({}, 'web'), /required/)
})

test('the test Website must say which Android APK it offers, never the live one', () => {
  const { VITE_ANDROID_APK_URL, ...withoutChoice } = testTargets
  assert.throws(() => validateItValidationTargets(withoutChoice, 'web'), /VITE_ANDROID_APK_URL is required/)
  // Mobile and desktop builds do not show the website download button.
  assert.equal(validateItValidationTargets(withoutChoice, 'mobile').platform, 'mobile')
  assert.equal(validateItValidationTargets({ ...testTargets, VITE_ANDROID_APK_URL: 'https://files.cdm.example.edu/it/CDM-Portal-it.apk' }, 'web').platform, 'web')
  for (const url of ['https://cdm-portal.pages.dev/downloads/CDM-Portal.apk', 'https://api.cdmportal.xyz/CDM-Portal.apk']) {
    assert.throws(() => validateItValidationTargets({ ...testTargets, VITE_ANDROID_APK_URL: url }, 'web'), /must not point at the live site/)
  }
  assert.throws(() => validateItValidationTargets({ ...testTargets, VITE_ANDROID_APK_URL: 'http://files.cdm.example.edu/a.apk' }, 'web'), /HTTPS/)
})

test('live preview and branch addresses are refused for the test APK too', () => {
  for (const url of ['https://main.cdm-portal.pages.dev/downloads/CDM-Portal.apk', 'https://3f2a9c1b.cdm-portal.pages.dev/CDM-Portal.apk', 'https://cdmportal.xyz/app.apk', 'https://files.cdmportal.xyz/app.apk']) {
    assert.throws(() => validateItValidationTargets({ ...testTargets, VITE_ANDROID_APK_URL: url }, 'web'), /must not point at the live site/, url)
  }
  // A look-alike that only ends with the same letters is a different site.
  assert.equal(validateItValidationTargets({ ...testTargets, VITE_ANDROID_APK_URL: 'https://notcdmportal.xyz.example.edu/a.apk' }, 'web').platform, 'web')
})
