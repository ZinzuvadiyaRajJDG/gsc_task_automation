# QA checklist (Days 1-3)

Legend: **PASS** = executed and observed · **BLOCKED** = needs live Google/Gemini access that has not been provided · **NOT RUN** = not executed. Automated results are from `php artisan test` on 2026-12-04 (231/231 passed after Day 2; Day 1 was 117/117). "Test double" means Google was simulated: it proves our logic only.

## Authentication & users
| Check | Result |
| --- | --- |
| Login success/failure, generic error text, redirect to dashboard | PASS (automated) |
| Login throttling (5 attempts/min per email+IP) | PASS (automated) |
| Inactive user cannot sign in / is signed out | PASS (automated) |
| Logout, session regeneration, CSRF on POST | PASS (automated) |
| Member cannot reach Settings/Users (403); admin can | PASS (automated) |
| Admin cannot demote/deactivate the last active admin | PASS (automated) |
| Security headers present | PASS (automated) |

## Clients
| Check | Result |
| --- | --- |
| Create/edit/validate (URL, unique host), status toggle, automation toggle | PASS (automated) |
| Members see only assigned clients; direct URL to another client = 403/404 | PASS (automated) |
| Client with history cannot be deleted (FK RESTRICT) | PASS (automated) |
| Do Better Inc. seeded, property unlinked | PASS (seen in app) |

## GSC integration & collection (test double)
| Check | Result |
| --- | --- |
| Service-account JSON validated, stored encrypted, never rendered | PASS (automated) |
| OAuth: state validated, read-only scope, refresh token encrypted | PASS (automated) |
| Property list, permission level, select/save property | PASS (automated, test double) |
| Collect totals/daily/pages/queries; pagination; row cap recorded as gap | PASS (automated, test double) |
| Retry only on quota/transient; auth/permission failures mark connection | PASS (automated, test double) |
| Concurrent fetch blocked by DB lock; stale lock (>15 min) recovered | PASS (automated) |
| Non-final dates flagged as incomplete; anonymised-query gap recorded | PASS (automated, test double) |
| Date rules: 7+7 days, equal length, non-overlapping, previous before current, no future, ≤16 months | PASS (automated) |

## GSC Performance page
| Check | Result |
| --- | --- |
| Totals equal stored property rows; deltas correct | PASS (automated) |
| Missing period shows "-" not 0; presence filters | PASS (automated) |
| Sort (whitelisted), search (LIKE-escaped), min impressions, pagination | PASS (automated) |
| SQL-injection-style input harmless | PASS (automated) |
| CSV export matches stored data, includes metadata, neutralises formulas | PASS (automated) |
| Google failure surfaced to the user, no data shown | PASS (automated) |
| Visual layout with synthetic fixture (1440/1280/375 px) | PASS (inspection) - fixture is NOT real data |
| Real Do Better Inc. data matches the Search Console UI | **BLOCKED** |

## Dashboard
| Check | Result |
| --- | --- |
| Counts reconcile with DB; honest empty states; member isolation | PASS (automated) |
| Layout vs supplied design | PASS (inspection) |

## Settings / Gemini
| Check | Result |
| --- | --- |
| Gemini key encrypted, masked (last 4), not logged, kept when field left blank | PASS (automated) |
| Model ID validated (no free text injection); no default model | PASS (automated) |
| "Connected" never shown without a successful response; failure modes (400/403/404/429/timeout/missing method) | PASS (automated, HTTP faked) |
| Real Gemini request succeeds with a real key + verified model | **BLOCKED** |

## Responsive / UX (in-app browser)
| Check | Result |
| --- | --- |
| No horizontal page overflow at 375 px on 12 pages | PASS |
| Mobile drawer opens; header usable; tables scroll inside their cards | PASS |
| Console errors on checked pages | PASS (none after fixes) |
| Keyboard-only walkthrough, screen reader, 1024/768 px visual pass of every page | NOT RUN |

## Day 2 - analysis, rules, opportunities (Google/Gemini simulated unless stated)
| Check | Result |
| --- | --- |
| CTR %, pct change undefined at zero/missing, pp for CTR, position sign and 0.05 epsilon | PASS (automated) |
| Each category fires exactly at its threshold and not just below (clicks, decline %, impressions, CTR, position range, growth) | PASS (automated) |
| Missing current/previous rows are never treated as zero; reported as "not evaluated" gaps | PASS (automated) |
| Per-type cap of 200 with truncation gap | PASS (automated) |
| Query finding gets a related page only from collected query×page rows | PASS (automated) |
| Rules: validation (ranges, max task limit 3), global save/restore, client override stores only differences, history, snapshot on each run | PASS (automated) |
| Rules page admin-only (member 403) | PASS (automated) |
| Priority score components, High/Medium/Low thresholds, incomplete-period penalty, critical URLs only source of importance, repeatable tie-break | PASS (automated) |
| Opportunities page: filters, search (wildcards literal), sorting, pagination, detail, escaping of hostile text, client isolation (list and direct URL) | PASS (automated) |
| Gemini request: header auth (never URL), JSON schema output, only verified facts sent, no secrets logged, retries/backoff bounded, daily budget, data-use acknowledgement required | PASS (automated, HTTP faked) |
| Gemini response validation: schema, id match, sanitising, URL allow-list, numbers traceable to facts, no live-review claims, no competitor claims | PASS (automated, HTTP faked) |
| Task generation: max 3 per client per cycle, zero is valid, AI failure keeps evidence and marks drafts failed/pending, retry limited to 3 | PASS (automated) |
| Duplicate prevention: repeat runs, concurrent creation (DB unique key), rejected issue can be re-drafted, reopen blocked when an equivalent open task exists | PASS (automated) |
| Run Now: stages advance from server state; double click returns the active run; stale lock released; failed stage shows the real error and can be retried; member cannot run for other clients | PASS (automated) |
| Task review: accept, edit (original preserved), approve edited, request changes, reject needs reason, start, complete, admin-only reopen, state skipping and double submits refused | PASS (automated) |
| Task assignment limited to people with client access | PASS (automated) |
| Reports: live accepted/edited/rejected/pending counts, time-saved arithmetic, n/a when data is missing, compare cycles, CSV safe against formula injection, isolation | PASS (automated) |
| Dashboard counts match the database; honest "automation not available" card | PASS (automated + browser) |
| Every Blade view compiles; no directive glued to a word | PASS (automated) |
| Browser: no horizontal overflow at 1440/1024/768/375 px on the 10 Day 2 pages | PASS (scripted measurement in the in-app browser) |
| Browser: Run Now end-to-end on the synthetic fixture; task edit/approve controls; rules page; dashboard | PASS (fixture data, **not real**) |
| Keyboard-only walkthrough, screen reader, other browsers | NOT RUN |

### Day 2 live checks (all **BLOCKED** until credentials exist)
1. Real Gemini call with the configured model: valid structured response, token counts logged, key absent from logs and pages.
2. Confirm free-tier availability, data-use terms and quotas before sending Do Better's data; tick the acknowledgement on the Gemini settings page.
3. Run an analysis for Do Better Inc.: 23-29 Nov 2026 vs 16-22 Nov 2026. Verify totals, then spot-check at least three findings by hand against the Search Console UI.
4. Confirm every generated task cites only numbers present in its evidence table and names no invented URL or cause.
5. Run the same analysis twice: no second open task; evidence note appears on the existing one.
6. Enter manual / AI-assisted minutes for the cycle and confirm Reports shows the expected saving.

## Day 3 - automation, logs, security, packaging (Google/Gemini/clock simulated unless stated)

Totals 2026-12-04: **298/298** Unit+Feature, **3/3** Performance. Result key: PASS = automated test and/or observed in the local browser; BLOCKED = needs access.

| Area | Check | Result |
| --- | --- | --- |
| Dates | Mon 7 Dec 2026 → 27 Nov-3 Dec vs 20-26 Nov; month/year/leap-day boundaries; calendar date follows the scheduling timezone, not UTC; the Monday-Sunday and rolling methods | PASS |
| Dates | Finality uses GSC freshness (`first_incomplete_date`) and Pacific time, not row absence; non-final → "Waiting for Data" retrying the *same* periods; expiry after 144 h | PASS |
| Idempotency | Same slot ticked twice / two overlapping ticks → one cycle per client and period set; existing run adopted, no duplicate run/task | PASS |
| Isolation | One client failing (credentials, data) does not stop the others; only active, automation-enabled clients are scheduled (a client with no connection gets a `skipped` cycle in code) | PASS |
| Budget | 8 clients, 5 s budget → 2 ticks, no client starved | PASS (Performance) |
| Enabling | Enabling automation or moving the schedule never fires a past slot (baseline) | PASS |
| Retry | Retryable (network/timeout/429/5xx/non-final) → backoff, bounded attempts; permanent (revoked/invalid credentials, Gemini 403/404, config) → failed, no retry loop; retry off → no automatic retry; manual Retry works and creates no duplicates | PASS (test double) |
| Gemini failure classes | 403, 404, 429 (+Retry-After), timeout, blocked/empty, invalid JSON → no task is created, evidence kept | PASS (test double) |
| Heartbeat | Cron-sourced tick recorded; "Healthy" only within 3x cron interval; "unknown" if never; Test Scheduler is not cron evidence | PASS; local `schedule:run` observed, **host cron BLOCKED** |
| Automation page | Save with validation errors, Run Now, Test Scheduler, View Logs, per-client toggles, cron template; 1440/1024/768/375 without overflow | PASS (browser, FIXTURE client) |
| Activity Logs | Search/filters, member scoping, sanitised context, pagination, retention pruning, 100k rows fast | PASS |
| Security | CSP + headers, no inline scripts/handlers, route auth, admin-only routes, CSRF, client isolation, secret redaction, `.env` rules, session cookie flags | PASS (16 tests); real-host response **BLOCKED** |
| Performance | Synthetic 240k-row dataset and 100k logs (numbers in DEVELOPMENT_PROGRESS) | PASS (local, synthetic) |
| Package | Release zip: no secrets/tests/dev packages, forward-slash paths, boots from a fresh extraction | PASS (PHP 8.5, in-memory DB); **PHP 8.3 / host BLOCKED** |
| Screenshots | 20 PNGs, 0 overflow, 0 console errors | PASS (local fixture) |
| Not run | Keyboard-only walkthrough, screen reader, other browsers, third-party pen test | NOT RUN |

### Day 3 live checks (all **BLOCKED** until access exists)
1. Deploy per DEPLOYMENT_GUIDE §3; run the verification list in step 7 (files not exposed, HTTPS, cookies, headers).
2. Add the cron entry; confirm the health card turns Healthy from a real host tick within the cron interval.
3. Connect Do Better Inc.; enable automation for it; on the first real Monday slot confirm the periods shown are the intended Fri-Thu weeks, the run completes or fails honestly, and Activity Logs tells the story.
4. Revoke the service-account access on Google's side and confirm the next cycle fails permanently without looping.
5. Run for two consecutive weeks and compare the second cycle's "previous" week with the first cycle's "current" week.
6. Check the host's actual limits (time, memory) against a real-size tick.

## Live checks to run once credentials exist (all **BLOCKED** today)
1. Connect Do Better Inc.; property list returns the expected property and permission level.
2. Fetch 23-29 Nov 2026 vs 16-22 Nov 2026 (web). Compare property clicks/impressions/CTR/position with the Search Console UI (same dates, Pacific time, same search type).
3. Confirm page and query row counts, and whether truncation or anonymised-query gaps are reported.
4. Revoke access on Google's side and confirm the app shows a clear "access revoked" state.
5. Gemini: Test connection with the real key/model; confirm a bad model ID is rejected clearly.
