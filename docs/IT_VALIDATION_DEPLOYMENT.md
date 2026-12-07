# IT validation deployment (test only)

This is a test release for Colegio de Montalban IT validation and presentation, not approval for production or real student data. Use synthetic or explicitly approved test records. Do not point the test clients or backend at the production API or database.

## Current preparation status (2026-12-07)

- Local frontend tests passed 640/640 (plus the checks added on this date); the backend SQLite suite passed all 74 test files (666 tests) after updating `laravel/framework` to 13.45.0 and the Symfony 7.4 patch releases. `composer audit` reports no advisories.
- Website, Android, and Desktop renderer production builds succeeded locally.
- `npm audit` still reports Electron 39 (out of support, high advisory) and build-time-only advisories from electron-builder's `tar`/`glob`/`minimatch`. Upgrade Electron before building Desktop installers for testers.
- Migrations up to `2026_12_07_000007` run on MySQL/MariaDB locally. A new test database needs `php artisan migrate --force` (see §3).
- No deployment, migration, or production change has been made by this preparation. The local generated artifacts are not approved test-release artifacts.

The current Cloudflare Pages Website `https://cdm-portal.pages.dev`, GCE VM `cdm-portal-server`, API `https://api.cdmportal.xyz`, and MySQL database `cdm_portal` are **out of scope** for this release. No separate test hosts or database have been provisioned yet. Do not upload the locally generated `dist/`, `dist-mobile/`, or Desktop package: their existing local build variables may point to the live API. The operator will provision the test infrastructure manually; this document does not authorize changes to the live project, VM, DNS, or database.

## 1. Infrastructure the operator must provision

1. Create a **new Cloudflare Pages project** for IT validation, connected only to an approved release branch/revision. Do not change the existing Pages project. Set the project root directory to `CDM_Frontend`, build command to `npm ci && npm run it:web:build`, output directory to `dist`, and project build variables `NODE_VERSION=24` and `SKIP_DEPENDENCY_INSTALL=1` (the command performs its own locked install). Restrict automatic branch deployments so an ordinary push to `main` does not silently publish test changes. Record the resulting exact HTTPS Pages origin; do not assume an example hostname is available. Cloudflare's [Git integration](https://developers.cloudflare.com/pages/get-started/git-integration/), [build configuration](https://developers.cloudflare.com/pages/configuration/build-configuration/), [build-image variables](https://developers.cloudflare.com/pages/configuration/build-image/), and [branch controls](https://developers.cloudflare.com/pages/configuration/branch-build-controls/) document these settings.
2. Create a **new GCE backend VM** (or a separately isolated backend deployment), not a deployment to `cdm-portal-server`. Use a new HTTPS API hostname/certificate, a dedicated service account and firewall rules, supported PHP/Composer/runtime dependencies, persistent application storage, a queue worker, a scheduler, logs, and a named operator. Avoid copying a production VM disk image because it can carry production `.env`, database files, or user data. Restrict administrative access; Google documents [VM creation](https://cloud.google.com/compute/docs/instances/create-start-instance) and [SSH access controls](https://cloud.google.com/compute/docs/connect/ssh-best-practices/network-access).
3. On that test environment, provision an **isolated MySQL-compatible database**, for example `cdm_portal_it_validation`, with a test-only account authorized only for that database. Do not replicate or import `cdm_portal` by default. Use synthetic records; any approved data copy requires a separate anonymization and consent plan. The exact engine/version must be checked against the repository's MariaDB CI gate and the deployed PHP driver.
4. Prepare the **test backend configuration** by merging [the test overlay](it-validation-backend.env.example) with `backend/.env.example` on the new VM, replacing all placeholders. Generate a **new** `APP_KEY` on that test VM after confirming it is isolated; never rotate, copy, or expose the live key. Set `APP_ENV=production`, `APP_DEBUG=false`, test-only `APP_URL`, `FRONTEND_URL`, MySQL credentials, explicit CORS, secure persistent sessions, SMTP usable for OTP, queue/cache/storage, and test-only OAuth callback/credentials if needed. `backend/.env.example` still defaults to the live database name, so do not deploy it unchanged. Do not store runtime secrets in Git, Cloudflare Pages build variables, or a client bundle.

**Human verification (removed 2026-12-07):** the portal no longer uses Cloudflare Turnstile anywhere. Guest registration, student account activation and Registrar-visit requests rely on their request limits and the e-mailed codes. Each signed-out form has its own limit, counted per account (username, e-mail or student number) with a looser cap per network address, so testers sharing one campus network do not lock each other out (see `registerPublicFormLimits()` in `backend/app/Providers/AppServiceProvider.php`); no `TURNSTILE_*` or `VITE_TURNSTILE_SITE_KEY` variables are needed, and the Content Security Policy no longer allows Cloudflare scripts or frames.

The new API must allow the exact Pages Website origin. This release includes Android and Desktop, so also assess their origins: the Android WebView uses `https://localhost`, and the packaged Electron renderer uses `Origin: null`. `null` is a broad CORS allowance, not a unique desktop identity; retain the application's authentication/authorization controls and do not treat CORS as authentication. Use the explicit `CORS_ALLOWED_ORIGINS` list in the test overlay only after confirming the actual origins on installed test clients. Do not copy the development-origin list wholesale.

### Settings testers will notice first

| Setting | Why it matters |
| --- | --- |
| `FRONTEND_URL` | Registrar-visit e-mails link to `FRONTEND_URL/#/login?visit=…`. A wrong value sends students to a dead page. |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Sign-in codes, activation codes and visit e-mails. If these are blank, requests still succeed but nobody receives a code. |
| `CORS_ALLOWED_ORIGINS` | Must list the test Website origin exactly (scheme + host, no trailing slash), plus `https://localhost` for Android and `null` for Desktop. |
| `QUEUE_CONNECTION=database` | Legacy-record uploads are processed by queued jobs (see the worker below). |
| `TRUSTED_PROXIES` | Behind a tunnel, Cloudflare or a load balancer, list the proxy IPs/CIDRs. Otherwise every tester appears to come from the proxy address and they share the per-address sign-in limit. |
| `VITE_API_BASE_URL` / `VITE_DESKTOP_API_BASE_URL` (client builds) | Production builds refuse to run without an HTTPS, non-development API URL. |
| `VITE_ANDROID_APK_URL` (website build) | The "Download for Android" button. The APK is not in Git, and a copy left on a developer PC is built for the **live** API. Set `none` to hide the button, or the HTTPS address of an APK built for the test API. `npm run it:web:build` refuses to build without it. |

### Server prerequisites on the new VM

PHP 8.3 with the extensions the code uses (Ubuntu package names):

```bash
sudo apt install php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-zip php8.3-gd php8.3-intl php8.3-curl php8.3-bcmath
```

**Upload limits.** The defaults (Nginx 1 MB, PHP 2 MB per file / 8 MB per request) reject ordinary enrollment documents, grade-sheet workbooks and the up-to-100 MB MS Access export. Testers would see a generic upload failure.

- Nginx, in the API `server` block: `client_max_body_size 110m;`
- PHP-FPM (`/etc/php/8.3/fpm/php.ini`): `upload_max_filesize = 100M`, `post_max_size = 110M`, `memory_limit = 512M`, `max_execution_time = 300`
- For long PDF/Excel exports, raise `fastcgi_read_timeout 300;` in Nginx to match.
- Then `sudo systemctl restart php8.3-fpm && sudo systemctl reload nginx`.
- If the API hostname is proxied by Cloudflare (orange cloud) or a Cloudflare Tunnel, Cloudflare itself caps a request at 100 MB on Free/Pro plans and answers larger ones with a 413 that testers see as a generic failure. Keep legacy files under about 95 MB (split by school year), or serve the API hostname DNS-only.

**Files and photos.** Run once from `backend/`. Run **every** `php artisan` command on this server as the web user (`sudo -u www-data php artisan …`). They write logs, cache and `bootstrap/cache`, and a file created by another user would stop the website and the worker from writing there.

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo -u www-data php artisan storage:link   # profile photos are served from /storage; without it they show as broken images
```

Make sure Nginx serves `/storage` from `backend/public` (the standard Laravel `root .../backend/public;` does this). If `storage:link` cannot create `public/storage`, run `sudo chown www-data public` first, or run it once with `sudo` and then `sudo chown -h www-data:www-data public/storage`.

### Background worker and scheduler (both required)

Without a **queue worker**, legacy-record uploads stay "queued" forever. Without the **scheduler**, scheduled grade releases, expired admission finalising and document-request no-show cancelling never run. Replace `/var/www/cdm-portal/backend` and `www-data` with the VM's real path and web user.

Queue worker as a systemd service, `/etc/systemd/system/cdm-portal-queue.service`:

```ini
[Unit]
Description=CDM Portal queue worker
After=network.target mysql.service

[Service]
User=www-data
WorkingDirectory=/var/www/cdm-portal/backend
ExecStart=/usr/bin/php artisan queue:work --tries=1 --timeout=3600 --sleep=2 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now cdm-portal-queue
# After every deployment, so the worker loads the new code:
sudo -u www-data php artisan queue:restart
```

Scheduler, one line in the web user's crontab (`sudo crontab -u www-data -e`), on **one** machine only:

```cron
* * * * * cd /var/www/cdm-portal/backend && php artisan schedule:run >> /dev/null 2>&1
```

Check both with `systemctl status cdm-portal-queue` and `php artisan schedule:list`.

Use [MySQL's backup and restore guidance](https://dev.mysql.com/doc/refman/8.4/en/using-mysqldump.html) for the *test* database. No dump, migration, or audit in this plan should target the existing live database.

## 2. Configure each test client build

After provisioning, set these non-secret release-build variables in the **new Pages project** and in each native-package build environment (not in the existing Pages project):

```text
IT_VALIDATION_WEB_URL=https://<provisioned-test-website-origin>
IT_VALIDATION_API_URL=https://<provisioned-test-api-origin>
IT_VALIDATION_DB_DATABASE=<provisioned-test-database-name>
VITE_API_BASE_URL=https://<provisioned-test-api-origin>/api
VITE_DESKTOP_API_BASE_URL=https://<provisioned-test-api-origin>/api
VITE_ANDROID_APK_URL=none
```

`VITE_ANDROID_APK_URL` (website build only): `none` hides the "Download for Android" button. To offer the app instead, set the HTTPS address of a signed APK built with `npm run it:mobile:build` against the test API.

Use the **actual** Pages/API origins, without trailing paths on the `IT_VALIDATION_*_URL` variables; `VITE_*_API_BASE_URL` must end in `/api`. `IT_VALIDATION_DB_DATABASE` is a non-secret build assertion, **not** a database connection setting. Vite mode files currently contain the live API URL; the explicit build-environment `VITE_*` values must override them. Check the generated assets for the exact test API before distribution, and stop if the live API appears. Do not put DB credentials, SMTP credentials, or an `APP_KEY` in `VITE_*` variables.

Run `npm run it:check` in `CDM_Frontend`, then `npm run it:web:build`, `npm run it:mobile:build`, and `npm run it:desktop:renderer` as needed. Each IT build script checks that the Website, API, and database names are separate from the existing deployment and that its client points to the declared test API. The check does **not** create infrastructure, inspect the backend's actual DB connection, or prove a host is reachable. Do not use the ordinary `npm run build`/`mobile:build`/`desktop:build` scripts as a substitute for this test-target check.

## 3. Release source and hold points

1. Review the complete worktree and make an approved, immutable release commit. Do not deploy a mixture of the current branch and uncommitted files. Exclude local `.env` files, generated `dist*` and `release/` outputs, the nested `CDM-Portal-Desktop/` copy, and local recovery/data files.
2. Run the `Release technical gates` workflow on that exact revision. The frontend test and renderer jobs, Android native debug build, disposable Windows Desktop installer build, MariaDB migration/test job, and dependency audits must be reviewed individually. A renderer build alone does not prove the native app works. CI's synthetic API endpoint and unsigned packages are build checks, not deployable IT-validation artifacts.
3. Record the test Website origin, test API origin, test VM identity, test database host/name, release commit, and rollback owner. Review `docs/PRODUCTION_DEPLOYMENT_RUNBOOK.md` for backup/restore and migration safety; never use `migrate:fresh` or `migrate:refresh` on a persistent database.
4. On the **new test VM only**, confirm the machine identity and that the effective `APP_URL` and `FRONTEND_URL` are the test URLs. Verify the database host and name from the effective Laravel configuration and a read-only `SELECT DATABASE()` query. The connected database must be `cdm_portal_it_validation` (or the approved alternate), never `cdm_portal`. Do this before any migration, seed, or `php artisan optimize`/config cache. If the target is wrong or ambiguous, stop.

   ```bash
   php artisan tinker --execute="dump(config('app.url'), config('app.frontend_url'), config('database.connections.mysql.host'), config('database.connections.mysql.database'), DB::select('SELECT DATABASE() AS selected_database, @@hostname AS server_hostname'));"
   ```

   This prints only target identity/configuration, not DB passwords. It is a read-only query, but must still be run on the new test VM, never the live VM.
5. Run `php artisan portal:production-audit --json`, `php artisan migrate:status`, and `php artisan migrate --pretend` on the test backend. On a new empty database, note that the audit may report missing tables until migrations run. Inspect pending migration SQL, especially appointment, scheduling, and legacy-import tables. Before *subsequent* migrations, create and restore-test a backup of the test database. Use `php artisan migrate --force` only after the operator confirms the exact test target. If initial test accounts are needed, use the bootstrap procedure in `docs/PRODUCTION_DEPLOYMENT_RUNBOOK.md` with **test-only** credentials; disable bootstrap and remove plaintext passwords afterward.

## 4. Platform checks

| Platform | Build and delivery | IT validation checks |
| --- | --- | --- |
| Website/PWA | Run `npm run it:web:build`, then deploy `dist/` to the test Website origin. | Login/OTP, role access, navigation, scheduling, grading, student records, document appointments, PWA update, and API/CORS failures in the browser console. |
| Desktop | Run `npm run it:desktop:win:build` on a connected Windows build host with the test API variables and a trusted signing identity. It checks the target, builds NSIS, rejects an incomplete installer, and verifies both Windows signatures. A renderer build is not an installer. | Registrar/Admin login, local file import/export, scheduling and grading workflows, restart/update, and API/CORS failures. |
| Android | Run `npm run it:mobile:build`, then `npx cap sync android` and compile a **signed release** APK with Java/Android SDK and the four `CDM_ANDROID_*` signing values. CI's debug APK uses a synthetic API and is **not** the distributable test package. | Install on a physical device, login/OTP, navigation, document upload/download/share, reconnect behavior, and API/CORS failures. |

The Website and Desktop renderer builds both write to `CDM_Frontend/dist/`; build them in separate workspaces or rebuild Website last before uploading `dist/`. Android uses `dist-mobile/`. Do not distribute an unsigned test package as a production release.

**Native app identity hold:** Android's Gradle `applicationId` and Electron's `appId`/product name are currently the normal CDM Portal identities. A test APK/installer can therefore conflict with an installed normal app. Until separate test package IDs and branding are intentionally implemented and validated, install the native test packages only on clean/dedicated validation devices or after the operator explicitly handles an existing installation and its local data. Do not tell validators that the packages can coexist with a production installation.

Windows installer integrity, code signing, and Android release signing are covered in [Desktop and Android installation trust](APP_INSTALLATION_TRUST.md). The existing local Windows `.exe` is incomplete and must not be distributed.

## 5. Go/no-go and recovery

Hold the rollout if the release commit is incomplete, the database target/backup is unverified, a required CI gate fails, or a client cannot reach the test API. Confirm IT accepts any known dependency-audit exception before distributing a test Desktop installer. After deployment, use named test accounts to smoke-test each platform and record device/browser, revision, timestamp, result, and issue owner. Revert the Website/Desktop/Android test artifact to the last verified version if needed; prefer a forward fix for additive database migrations rather than an automatic schema rollback.

Provisioning handoff: the operator should return the exact new Pages Website origin, test API origin, test VM identity, test DB host/name (no password), and the approved release commit. Only then can target-specific builds, CORS verification, CI review, and installed-client smoke tests close this release gate.
