# CDM Portal performance maintenance

## Development diagnostics

Development builds and production builds made with `--mode demo` expose a data-safe monitor at
`window.__CDM_PERFORMANCE__`. Call `window.__CDM_PERFORMANCE__.snapshot()` in developer tools to inspect:

- application mount and route-settle durations;
- request count, status, duration, and response byte estimate;
- the slowest request and largest response on the current route;
- duplicate identical requests within one second; and
- IndexedDB operation/table duration and returned record count.

Query values, numeric path identifiers, request bodies, headers, credentials, tokens, and response contents are not
logged. API operations over 500 ms and IndexedDB operations over 100 ms are warnings. The monitor is inactive in a
normal production build and has no UI panel.

## Development targets

- Offline or cached page: under 1 second.
- Ordinary local/LAN API request: 300–500 ms.
- Route transition with data already available: 200–300 ms.
- No duplicate initial requests.
- No unpaginated large dynamic datasets.

These are diagnostic budgets. They must not be met by delaying requests, faking loading state, weakening backend
authority, or caching dynamic workflow state.

## September 2026 baseline and changes

The local profiling dataset contained 5,001 students, 25,003 document requests, and 10,005 appointments. Before the
pass, the production entry JavaScript was 420.61 kB (131.29 kB gzip) and the global CSS was 687.14 kB (99.64 kB gzip).
All route components were eagerly imported.

After route code splitting, the production entry JavaScript is 201.63 kB (73.83 kB gzip) and global CSS is 2.58 kB
(1.06 kB gzip); page-specific code and styles load with the selected route. Student Management now starts with one
request instead of two: the 38,129-byte bulk-options response is fetched only after a student is selected. Active
document types use a five-minute in-memory cache that is invalidated by registrar document-type mutations.

The IndexedDB schema is version 2. Student, request, appointment, physical-record, and blocked-date indexes support
the demo's observed lookup patterns. Student demo hydration uses student-scoped indexed reads, and ID allocation uses
a reverse primary-key cursor instead of `getAll()` plus a maximum scan. Existing seed data is version-marked without
clearing or reseeding user-created records.

No MySQL indexes were added. `EXPLAIN` on the main registrar request and appointment queue shapes selected the existing
`doc_requests_updated_id_idx` and `appointments_updated_id_idx` indexes and estimated only 20 and 50 scanned index rows,
respectively. Adding status/order variants would have been redundant for the observed queries.

## December 2026: slow local pages on Windows

Measured on the Windows development machine (project on a 7200 rpm hard disk, XAMPP MariaDB 10.4, Laragon PHP 8.3):

| Cause | Before | After | Fix |
|---|---|---|---|
| PHP OPcache was off, so every request recompiled Laravel | ~0.75 s per request, even `/up` | ~0.07 s | Laragon `php.ini`: `zend_extension=opcache`, `opcache.enable=1`, `opcache.enable_cli=1` (needed by `php artisan serve`), `memory_consumption=256`, `max_accelerated_files=20000`, `revalidate_freq=0` so code edits apply at once |
| `php artisan serve` handles one request at a time on Windows | 6 parallel calls finished one after another (3.8 s) | each call is ~10× shorter, so the queue clears quickly | Machine setup only. For many parallel users, serve `backend/public` through Laragon Apache/Nginx instead |
| MariaDB InnoDB buffer pool was 16 MB for a 142 MB database | constant disk reads | the whole database stays in memory | `C:\xampp\mysql\bin\my.ini`: `innodb_buffer_pool_size=1G`, `tmp_table_size=64M`, `max_heap_table_size=64M`, `innodb_flush_log_at_trx_commit=2` (development only: up to ~1 s of commits can be lost if Windows crashes) |
| Document Submissions log ran its full UNION three times | 1.5 s | 0.13 s | `DocumentSubmissionLog` counts and summarises each source separately, sorts and cuts each source before the UNION, and loads reviewer names and remarks (TEXT) only for the shown rows |
| Vite compiled each screen from the hard disk on its first visit | 6.5 s to load every screen cold, 1.5 s warm | screens are compiled in the background when `npm run dev` starts | `server.warmup.clientFiles` in `vite.config.js` |

Backups of the edited machine files: `php.ini.bak-2026-12-07` (next to Laragon's `php.ini`) and `my.ini.bak-2026-12-07` (next to XAMPP's `my.ini`). After changing either file, restart `php artisan serve` / the queue worker, or the `mysql` Windows service.
