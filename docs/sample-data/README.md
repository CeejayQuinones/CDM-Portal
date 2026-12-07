# Synthetic CSV examples

These are fictional records for a disposable local test database. Do not import them into production. Change the student numbers if they already exist in your test database. Course `BSIT`, curriculum `BSIT-2026`, academic year `2026-2027`, semester `First Semester`, and subjects `IT101`/`IT102` must exist in that database.

| File | Where to use it | Result |
| --- | --- | --- |
| `student-roster-example.csv` | Registrar → Student Records → roster import | Preview, then confirm to create two **inactive** student records. Confirming is a database write. |
| `legacy-students-example.csv` | `legacy:inspect`, `legacy:stage`, `legacy:match`, `legacy:preflight` with `--entity=students` | Staging/review only; **no accounts** are created. |
| `legacy-grades-example.csv` | Legacy commands with `--entity=grades`, or small-file “Import previous grades” | Legacy staging alone creates no grades. The small-file import can save verified grades **only after preview and confirmation**. |
| `legacy-grades-for-bulk-example.csv` | Bulk Access migration after `legacy-students-example.csv` is committed | References the two students in that bulk student file. Commit creates verified, student-visible grades. |

The legacy grades reference the two students in the roster example. To see their grade rows reach `ready` in preflight, first confirm the roster example in a disposable local database, then stage/match/preflight the grades example. If those students do not exist yet, the grade preflight correctly reports `student_not_imported`. `ready` is a dry-run result, not approval or a live import. The historical-grades browser importer accepts this CSV as well as `.xlsx`, but requires existing students and an explicit official result/source reference.

For a bulk-only rehearsal, stage and commit `legacy-students-example.csv` first; then use `legacy-grades-for-bulk-example.csv`. Do not upload the same grades through both the small-file importer and the bulk path, because duplicate official results are rejected.

From `backend/`, the read-only first step is:

```bash
php artisan legacy:inspect ../docs/sample-data/legacy-students-example.csv --entity=students
php artisan legacy:inspect ../docs/sample-data/legacy-grades-example.csv --entity=grades
```

Only if you intentionally want to write **staging tables in a disposable local database**, run the following after applying migrations there:

```bash
php artisan legacy:stage ../docs/sample-data/legacy-students-example.csv --entity=students --operator=local-demo
php artisan legacy:stage ../docs/sample-data/legacy-grades-example.csv --entity=grades --operator=local-demo
php artisan legacy:match BATCH_ID
php artisan legacy:preflight BATCH_ID
```

Use the batch ID printed by each `legacy:stage` command. Match and preflight each batch separately. A completed file cannot be staged twice unchanged; changing a file creates a new snapshot. When all rows are ready, a Registrar can approve the reconciled batch in Student Records → Import roster → Access migration. A server operator may then run `php artisan legacy:commit BATCH_ID --checksum=SHA256` on the approved batch. **This last command writes official records**; do not use it on a shared or production database for a demo.
