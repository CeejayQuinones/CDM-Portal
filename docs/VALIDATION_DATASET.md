# Large IT-validation dataset (local or isolated test database only)

`LargeDatasetSeeder` is opt-in and refuses `APP_ENV=production`. It is not part
of `DatabaseSeeder` and must never be pointed at the deployed Google Cloud
`cdm_portal` database. A database named `cdm_portal` is refused by default;
the disposable local database with that name can be used only with an explicit,
one-command host confirmation and `APP_ENV=local`. Confirm the configured
database name and host before running it.

On a fresh, separate test database, apply migrations and the normal reference
and local account seeds first, then run the large fixture:

```sh
cd backend
php artisan migrate
php artisan db:seed
php artisan db:seed --class=LargeDatasetSeeder
```

For the already migrated and normally seeded **disposable local** `cdm_portal`
database at `DB_HOST=172.25.48.1`, confirm it is not a tunnel to Google Cloud,
then run only the large seeder (no second `migrate:fresh`):

```sh
cd backend
VALIDATION_ALLOW_LOCAL_CDM_PORTAL_HOST=172.25.48.1 php artisan db:seed --class=LargeDatasetSeeder
```

The confirmation applies only to that command and must match the configured
`DB_HOST`. It is not needed for a separately named validation database. The
deployed database must never use this opt-in.

The fixture uses the nine *prototype* program codes in the reference
[ENROLLMENT `constants.ts`](https://github.com/ayumiswift16-ux/ENROLLMENT/blob/main/src/constants.ts).
They are not registrar-approved. The existing BSIT course is reused; the other
eight are created only by this opt-in seeder and have `[TEST]` in their names.

| Prototype code | Institute | Duration |
| --- | --- | --- |
| BSIT, BSCPE | ICS | 4 years |
| BEEd Gen, BECEd, BECEd SCI, BTLED-ICT | ITE | 4 years |
| BSBA HRM, BS ENTREP | IBE | 4 years |
| TCP | ITE | 1 year |

The normal four-course reference seeder is unchanged, so a test database seeded
with both has those four regular entries plus eight marked prototype entries.
The fixture creates 5,000 synthetic student identities across these nine
prototype programs and the ICS, ITE, and IBE institutes. Degree programs span
four year levels; TCP spans one. It adds 132 sample subjects (four per program
and year) plus three unoffered petition subjects, 132 professors, current-term sections and class meetings, application
states, and thousands of finalized
student class loads. A few students remain in draft/submitted/approved states or
are inactive/on leave to test those screens. It also creates 15,000 student
documents, 25,000 document requests, 10,000 appointments, and physical-record
locations for all 5,000 students. Schedule entries include published and draft
examples. Sample subject codes start with `VAL`; they are **not** approved
curriculum data.

Petition scenarios include 15 requests across ICS, ITE, and IBE: nine to open
an unoffered subject and six to retake a failed subject. Each type has pending,
endorsed, and declined examples. Six retake requests have a verified, synthetic
prior-term failure recorded in historical grades. Student `25-00001` also has a
verified failure in `VALIT102` with **no petition yet**, so you can test a new
retake submission. Two additional grade records
(one passed, one not yet verified) are controls that should **not** appear as
retake choices. Endorsed petitions do not create classes or enroll students.
These examples are owned by the validation fixture and are removed on its next
successful rebuild or cleanup.

Every generated Student and Professor account signs in with the password
`pass1234`. To use a different one, set `VALIDATION_DATA_PASSWORD` (at least 8
characters) *before* seeding. The seeder refuses production, so these known
passwords exist only in local and test data. Students sign in with their student
numbers; professors with their generated usernames (`val.fac.001`, `val.fac.002`,
and so on) or emails (`faculty001@example.test`, `faculty002@example.test`, and so on). To receive
the mail yourself, set `VALIDATION_DATA_EMAIL` in your local `.env` to an inbox you own: generated
accounts and the development accounts (`ken`, `admin`, `registrar1`, `professor1`) then get unique
`+tag` addresses of that inbox, and `student1` uses it as is. Keep real addresses out of the
repository. Generated `example.test` email addresses cannot receive mail; route SMTP to a local
mail-capture server such as Mailpit to inspect login verification codes. The
login flow deliberately rejects Laravel's `log` and `array` mail transports.
Do not set a real SMTP sender for this fixture or publish the shared test
password.

The petition examples use students among those first 33 sign-in samples. To
find their current student numbers and request types on the **local test DB**:

```sql
SELECT s.student_number, c.course_code, p.petition_type, p.status,
       sub.subject_code
FROM enrollment_subject_petitions AS p
JOIN students AS s ON s.id = p.student_id
JOIN courses AS c ON c.id = s.course_id
JOIN subjects AS sub ON sub.id = p.subject_id
ORDER BY c.course_code, s.student_number, p.petition_type;
```

Sign in as a listed Student and open Enrollment → Subjects to view their own
requests. In the Registrar workspace, open Enrollment → Petitions and search
by student number or subject, or filter by status, type, program, and term.
Pending examples can be reviewed; the
endorsed and declined examples demonstrate the read-only decision history.

To test a **new retake submission** on the local website, sign in as student
`25-00001`, open Enrollment → Subjects → Subject petitions, choose **Retake a
failed subject**, select `VALIT102`, and send the petition. It should appear as
pending. In the Registrar Desktop Enrollment → Petitions page, filter
to **Retake** and **Pending**, review the new request, and endorse or decline
it. Refresh the student's page to see the decision. The submission must not
automatically create a section, schedule, or enrollment. In an untouched
fixture, the student's `example.test` address requires a local SMTP mail
catcher for the website verification code; the normal Gmail SMTP setting
cannot deliver to it. The disposable local database currently has a temporary
one-inbox Gmail plus-address override for student accounts. This override and
any manual password changes are reset by the next fixture rebuild. Do not
publish the recipient address or use this shared-inbox setup in a deployed
environment.

Every generated row is tracked in `generated_data_records` under
`school-demo-v2`. Running the seeder first attempts to remove tracked
`school-demo-v1` and `school-demo-v2` fixture records, then builds the new data.
External workflow records can protect a generated identity; in that case cleanup
retains it, and the rebuild now refuses to proceed. Cleanup and regeneration
share one transaction: a conflict or other failure rolls back the entire rebuild
instead of leaving a partially removed fixture. Existing untracked cabinet codes
also cause a refusal before cleanup. This protection cannot restore rows removed
by an earlier failed run; use a backup if those old generated rows are needed.
Do not rerun it after testers begin adding data without reviewing what would be removed. To
clean up tracked fixture rows explicitly, run:

```sh
php artisan db:seed --class=LargeDatasetCleanupSeeder
```

For a local database named `cdm_portal`, prefix the cleanup command with the
same `VALIDATION_ALLOW_LOCAL_CDM_PORTAL_HOST=172.25.48.1` confirmation after
checking its host. Cleanup refuses production and preserves untracked records. It also retains
fixture identities with external references instead of deleting their activity.
