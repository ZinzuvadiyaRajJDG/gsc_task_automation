# Bug report

All items below were found during Days 1-3 and are **fixed and covered by a test or a browser re-check** unless marked open.

| # | Severity | Found by | Problem | Fix | Status |
| --- | --- | --- | --- | --- | --- |
| 1 | High | Tests | Date validator compared a float day-difference to an int, so valid 7-day ranges could be rejected | Cast to int | Fixed, tested |
| 2 | High | Tests | Performance tables threw a SQL error on MariaDB (aggregate aliases used in HAVING/ORDER expressions) | Aggregate in a derived table; filter/sort on plain columns | Fixed, tested |
| 3 | High | Tests | GSC Performance page returned 500 whenever a stored run existed (`$data += [...]` did not overwrite null totals/daily) | Assign keys explicitly | Fixed, tested |
| 4 | Medium | Tests | After connecting, the client's cached connection relation was stale | `setRelation` after connect | Fixed, tested |
| 5 | Medium | Browser | Pages overflowed at 375 px: absolutely positioned hidden labels inside table scroll areas, non-wrapping card header, segmented control | `position: relative` on scroll wrappers, wrap header, scrollable control | Fixed, re-checked on 12 pages |
| 6 | Low | Browser | Stray vertical scrollbar on tab strips | `overflow-y: hidden` | Fixed |
| 7 | Low | Review | Local filesystem disk could serve files via a framework route | `serve => false` | Fixed |
| 8 | Low | Review | No baseline security headers | Added middleware + test | Fixed |
| 9 | Test-only | Tests | Fake GSC data did not cover less than the total, so the anonymised-coverage gap was never exercised | Rescaled the fake's daily totals | Fixed |
| 10 | Test-only | Tests | Gemini tests re-faked HTTP without resetting, so earlier stubs won | Reset the HTTP factory | Fixed |
| 11 | High | Tests | Opportunity detection query failed on MariaDB: UNSIGNED BIGINT columns subtracted below zero ("value is out of range") | `CAST(... AS SIGNED)` on every aggregate; regression test (Δ-clicks sort in `GscPerformanceTest`, detection tests) | Fixed, tested |
| 12 | Test-only | Tests | `FakeGscTransport` generated date-dependent rows, so tests could fail depending on the day they ran | Deterministic one-period rows | Fixed |
| 13 | High | Tests | `task_uid` (varchar 20) overflowed with the temporary UUID used before the real `TSK-nnnnn` id is assigned | Temporary id `TMP-` + 14 random chars | Fixed, tested |
| 14 | High | Tests + browser | A Blade directive glued to a word (`data@if(...)`, `@endif@if(...)`, `@else(...)`) is silently skipped, leaving an unmatched `@endif` and a 500 on the task page (happened twice) | Fixed the three spots; added `test_every_blade_view_compiles_to_valid_php`, which compiles every view and rejects directives glued to words | Fixed, guarded by test |
| 15 | Medium | Browser | The task page claimed every task was "drafted by AI (Gemini)", including synthetic fixture tasks with no AI request | The claim now appears only when an AI request id is stored; otherwise "no AI request is recorded"; the activity text follows the same rule | Fixed |
| 16 | Low | Browser | Card title "Review &amp; execution" showed a literal `&amp;` (component attributes are escaped) | Renamed "Review and execution" | Fixed |
| 17 | Low | Browser | A long client name wrapped to six lines in table cells, making rows very tall | Truncate with full name in the tooltip | Fixed |
| 18 | Low | Review | `x-field` textarea emitted `rows` twice (default plus caller), so the caller's value was ignored | Component reads `rows` from the attribute bag | Fixed |
| 19 | Test-only | Tests | Day 1 test still expected Opportunities/Tasks/etc. to be "Not available yet" placeholders | Updated to the two remaining placeholders (Automation, Activity Logs) and added the new pages to the every-page-renders test | Fixed |

### Day 3 findings (all fixed and covered by a test or re-check unless noted)

| # | Severity | Found by | Problem | Fix | Status |
| --- | --- | --- | --- | --- | --- |
| 20 | High | Tests | The GSC failure kind was lost ("collection failed" became "transient"), so a revoked credential would have been retried | Stored in `stats.failure_kind` and rethrown with the kind | Fixed, tested |
| 21 | High | Tests | A transient failure of the "total" dataset was classified permanent "invalid" | Raises a transient `GscException`; retry resumes at fetching | Fixed, tested |
| 22 | High | Tests | An app-wide missing credential flipped every client's connection to "error" | Only `auth`/`permission` failures change a connection's status | Fixed, tested |
| 23 | High | Tests | Saved timestamps were shifted by 5.5 h (converted with `->utc()` before saving; Laravel formats in its own timezone) | Convert to `config('app.timezone')` | Fixed, tested |
| 24 | High | Review | `runInBackground(false)` on the scheduler entry actually enabled background mode | Removed | Fixed |
| 25 | Medium | Tests | Generating-stage loop stopped early (same stage and second looked like no progress) | Progress signature includes pending-generation count; tolerates two repeats | Fixed, tested |
| 26 | Medium | Tests | Manual retry after revoked credentials failed instead of reporting a clean state | Connection check moved before any (re)fetch | Fixed, tested |
| 27 | High | SecurityTest | The new CSP would have blocked two inline handlers (`onchange` on the analysis form, `onclick` on the GSC settings page) | Replaced with `data-` attributes handled in `resources/js/app.js` | Fixed, guarded by test |
| 28 | Test-only | Tests | Pipeline and validator use the real clock, so scheduled-date tests depended on the day they ran | Tests use `travelTo()` | Fixed |
| 29 | Test-only | Tests | An "interrupted run" test reused a completed run (task cap reached) | Test builds a fresh stuck run | Fixed |
| 30 | High | Package verification | Release zip entries used backslashes (Windows PowerShell 5.1 `Compress-Archive`), which extract as literal `dir\file` names on Linux | The script writes the zip itself with forward slashes; checked by script | Fixed |
| 31 | High | Package boot test | After pruning dev packages, `vendor/composer/installed.json` still listed them, so the app crashed on boot ("`Laravel\Pail\PailServiceProvider` not found") | Script rewrites `installed.json` to production packages and the safety check fails the build if a dev package remains | Fixed, boot-tested |
| 32 | Medium | Package verification | `docs/screenshots` (about 20 images) was included in the zip | Excluded; checked by script | Fixed |
| 33 | Tooling | Verification | `composer install --no-dev` / `composer audit` crash on a PHP 8.5 workstation; two simultaneous test runs corrupt each other (shared test database) | Documented workarounds; run suites one at a time | **Open (environment)** |

## Environment issue (not an application bug) - OPEN

The shared XAMPP MariaDB on port 3306 became unresponsive during a migration (a stuck `ALTER TABLE` with foreign keys blocked other queries). It was **not** killed because it is shared. The project therefore uses a private MariaDB on 127.0.0.1:3307. Restarting XAMPP's MySQL from the XAMPP control panel should clear the original problem; until then use `scripts/start-local-db.ps1`.

## Known limitations (accepted so far)

* Content-Security-Policy added in Day 3; it still allows inline *styles* (`style-src 'unsafe-inline'`). Other residual security items: SECURITY_REPORT.
* Failure notices are in-app only (no e-mail).
* Provider `Retry-After` is honoured for Gemini; the Google client library does not expose it for Search Console, so GSC retries use exponential backoff.
* Nothing has been verified against live Google, live Gemini or a real cPanel host (see DEVELOPMENT_PROGRESS).
* Query×page associations are optional and off by default (larger request).
* GSC `dataState=all` data for the newest days can still change; the app flags such periods as incomplete rather than hiding them.
* Gemini behaviour is unverified live; response validation is strict, so a real model may need prompt or limit tuning (a rejected response is recorded as a failed draft and can be retried, never shown as a task).
* Opportunity list shows findings from every analysis; use the *Analysis* link or run filter to look at one cycle. The dashboard counts only each client's latest finished analysis.
* Task state `edited` keeps the review status "edited" after approval (the execution status carries "approved"); both are shown together as "Approved".
