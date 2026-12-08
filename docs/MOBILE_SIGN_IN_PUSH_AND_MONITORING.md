# Fingerprint sign-in, push notifications and System health

Three additions from December 2026. Fingerprint sign-in and System health work as soon as they are
deployed. Push notifications stay off until the Firebase steps below are done.

## Fingerprint sign-in (Android app)

- After a password, Google or email-code sign-in in the Android app, the app offers once to turn on
  fingerprint sign-in. It can also be turned on or off in **Settings › Security**.
- The phone keeps a random device key in Android's encrypted secure storage and releases it only
  after a **strong (class 3) biometric** check. The fingerprint never leaves the phone.
- The server stores only a SHA-256 hash of the key (`trusted_devices` table). A key signs in without
  the email code because it already stands for "this phone + its owner's fingerprint".
- Keys are revoked when the password is changed or reset, the account is activated/deactivated, the
  role changes at enrollment finalization, the user removes the phone (Settings › Security on the
  Website or the app), or the phone is unused for 90 days. At most 5 phones per account.
- Registrar Staff and Admin accounts cannot use it (they are Desktop-only).
- Endpoints: `POST /api/auth/devices`, `GET /api/auth/devices`, `DELETE /api/auth/devices/{id}`
  (signed in), `POST /api/auth/devices/sign-in` (rate limited).

## Push notifications (Android app)

What is sent:

- Every enrollment notice that appears in the bell (including original-document hand-in sessions).
- Document request approved or not approved ("Document updates" switch in Settings › Notifications).
- At 5:00 PM (Manila), a reminder for the next day's document claim appointments and hand-in
  sessions (`push:send-reminders`, "Appointment reminders" switch).

Tapping a notification opens the related screen. Signing out removes the phone for that account.

### Turning it on

1. **Create the Firebase project.** In the Firebase console, add a project (Google Analytics is not
   needed). Use the school's Google account.
2. **Add the Android app** with package name `edu.cdm.portal`. Download `google-services.json` and
   put it at `CDM_Frontend/android/app/google-services.json`. The file is git-ignored on purpose:
   the repository is public.
3. **Build the app with push on:** add `VITE_PUSH_ENABLED=true` to the mobile build environment
   (for example `CDM_Frontend/.env.mobile`), then `npm run mobile:sync` and build the signed APK as
   usual. Do not set this flag without step 2: the app would crash when it registers.
4. **Server key.** In Firebase: Project settings › Service accounts › Generate new private key. Copy
   the JSON to the server outside the app folder and make it readable only by the web user:

   ```bash
   sudo mkdir -p /etc/cdm-portal
   sudo mv firebase-service-account.json /etc/cdm-portal/
   sudo chown root:www-data /etc/cdm-portal/firebase-service-account.json
   sudo chmod 640 /etc/cdm-portal/firebase-service-account.json
   ```

5. **Server settings** in `backend/.env`:

   ```dotenv
   FCM_PROJECT_ID=<the Firebase project id>
   FCM_CREDENTIALS=/etc/cdm-portal/firebase-service-account.json
   ```

   Then `php artisan optimize` and `php artisan queue:restart`. Sends are queued, so the queue worker
   (`cdm-portal-queue.service`) must be running; reminders need the scheduler timer.

6. **Check:** sign in on the phone, allow notifications, then run
   `php artisan push:send-reminders --date=<a date with a confirmed appointment>`.

Both Google endpoints used (`oauth2.googleapis.com`, `fcm.googleapis.com`) are reachable over IPv6.

## System health (built-in error monitoring)

- Unexpected server errors (not validation errors, 4xx responses or sign-in failures) and crashes in
  the Website, Desktop app and Android app are stored in `error_events`, one row per kind of error
  with a count, first/last seen and number of affected users.
- Admins see them in the Desktop app under **System Health** and can mark them fixed. Each new kind
  of error, and a fixed one that comes back, sends one e-mail to every active Admin (at most 10 an
  hour).
- Personal data is masked before storing: SQL is kept without its values, and e-mail addresses,
  numbers of 4+ digits, tokens and query strings are replaced. Nothing is sent to a third party.
- App reports go to `POST /api/client-errors` (10 a minute per address). Reporting is off in local
  development and the offline demo. Turn the whole feature off with `ERROR_MONITOR_ENABLED=false`.
