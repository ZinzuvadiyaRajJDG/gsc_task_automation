# Development progress

Last updated 2026-12-04. Days 1, 2 and 3 are complete **in code, automated tests, local browser QA and a verified release package**. **Not done and BLOCKED on access/approval:** live Google Search Console and Gemini verification, the real Do Better end-to-end run (Step 38), hosting inspection and deployment (39-42). No credentials, hosting access or deployment approval have been provided. **Nothing has been deployed.**

## Day 3 completion gate (Steps 30-44, 55-56)

Legend as below. "Test double" = Google/Gemini/the clock simulated; it proves our logic, **not** that the live service or the real host works.

| Step | Gate item | Result | Evidence |
| --- | --- | --- | --- |
| 30 | Weekly engine: `seo:weekly-analysis`, Scheduler, reuses `AnalysisPipeline` | PASS (test double) | `AutomationEngineTest` (28). One cron entry → `schedule:run` → `seo:tick`. Per-client independence (one client's failure does not stop others), bounded work per tick (40 s budget), idempotent (unique cycle per client + 4 period dates; a slot never dispatches twice; an existing run for the same periods is adopted, not duplicated) |
| 31 | Automatic dates | PASS (test double clock) | Slot Mon 7 Dec 2026 → current 27 Nov-3 Dec vs previous 20-26 Nov (tested). Finality is checked against GSC's own freshness (`first_incomplete_date`) and the Pacific-time lag, **not** by row absence. "Waiting for Data" retries the *same* periods and expires after 144 h. Scheduling timezone (default Asia/Kolkata) is independent of the GSC reporting timezone |
| 32 | Automation Settings page | PASS | `Day3UiTest` (15) + browser: enable/disable, day, time, timezone, method, task cap, retry on/off/attempts/interval, per-client toggles (Clients page), next/last run, heartbeat and health computed from recorded evidence (never from "enabled"), Save, Run Now, Test Scheduler (not counted as cron evidence), View Logs, cron command template with copy button |
| 33 | Retry and failure handling | PASS (test double) | `AutomationEngineTest`, `FailureHandlingTest` (9). Exponential bounded backoff; only retryable errors (network, timeout, 429/5xx, non-final data) are retried; revoked/invalid credentials, Gemini 403/404 and invalid configuration are permanent (no retry loop; the run is marked failed with a reason; detected opportunities are kept); manual Retry; no duplicate tasks after retries; Retry-After honoured for Gemini within bounds (Google's client library does not expose it for GSC) |
| 34 | Activity Logs | PASS | Search + filters (client, event group/exact, status, user, dates), sanitised context (re-sanitised on display), members limited to their own scope, retention/rotation (`seo:prune-logs`, Laravel daily log, 14 days) |
| 35 | Security review | PASS with documented residual risks | [SECURITY_REPORT](SECURITY_REPORT.md): CSP added, 16 security tests, `npm audit` clean, PHP packages checked against the Packagist advisory API (Composer's own `audit` crashes on PHP 8.5) |
| 36 | Performance | PASS on **synthetic local data** | See "Performance" below. Not a production measurement |
| 37 | Full QA | PASS (automated + local browser); live **BLOCKED** | 298 Unit/Feature + 3 Performance tests; browser QA on 12 pages x widths 1440/768/375 (+1024 on Automation) |
| 38 | Real end-to-end with authorised Do Better data | **BLOCKED** | No GSC credentials or property access, no Gemini key/model, no confirmed free-tier/data-use terms. No real Do Better figure, opportunity or task exists |
| 39 | cPanel deployment preparation | Package: **PASS** · hosting inspection: **BLOCKED** | `scripts/build-release.ps1` → verified zip (DEPLOYMENT_GUIDE §1). The authorised hosting was never inspected (no access given), so PHP 8.3/extension/limit compatibility is **unknown** |
| 40 | Deploy to cPanel | **BLOCKED** | No hosting access, no deployment approval |
| 41 | Host cron | **BLOCKED** | Not deployed. (A local `php artisan schedule:run` recorded a heartbeat on this PC; that is not host cron) |
| 42 | Live deployed test | **BLOCKED** | Not deployed |
| 43 | UI/UX review with real screenshots | PASS (local, labelled fixture) | 20 real PNGs + `manifest.json` in `docs/screenshots/` (login, dashboard, clients, GSC performance, opportunities, tasks, task details, analysis history, reports, general settings, automation, activity logs at 1440; dashboard, automation, logs, tasks at 768 and 375). Measured: **0 horizontal overflow, 0 console errors**. Captured from the local dev app with the FIXTURE client, not the production site; the keyboard-only and screen-reader passes were not done |
| 44 | Final regression | PASS | 2026-12-04: **298/298** Unit+Feature (2,068 assertions) and **3/3** Performance (38 assertions), run sequentially. See "Unresolved issues" |
| 55-56 | Acceptance and handover | Delivered as documents | This file, [SECURITY_REPORT](SECURITY_REPORT.md), [DEPLOYMENT_GUIDE](DEPLOYMENT_GUIDE.md), [USER_GUIDE](USER_GUIDE.md), [HANDOVER](HANDOVER.md), [API_INTEGRATION](API_INTEGRATION.md), [QA_CHECKLIST](QA_CHECKLIST.md), [BUG_REPORT](BUG_REPORT.md). **Pilot readiness: not ready for a real pilot until the BLOCKED items are done** |

### Automation evidence (what was and was not actually observed)

| Claim | Status |
| --- | --- |
| The scheduler runs the weekly slot on the right date/time and periods | **Test double**: the clock is moved to Monday 2026-12-07 09:00 Asia/Kolkata; GSC and Gemini are simulated |
| `schedule:run` records a cron heartbeat and the page shows "Healthy" | **Observed locally** with a real `php artisan schedule:run` on this PC. This is **not** evidence that a cPanel cron job works |
| Run Now / a scheduled cycle on the FIXTURE client fails honestly when no GSC key is configured | **Observed** in the browser: cycle #1 "failed - No service account key is configured", visible in the cycles table and Activity Logs |
| A real Monday run happened | **No.** Today is Friday 2026-12-04; nothing is deployed or enabled in production. The first possible real slot is Monday 2026-12-07 09:00 IST *if* the app is deployed, cron is configured, a client is connected and Automation is enabled |
| Two real weekly cycles completed | **No.** Cannot be recorded until two real weekly runs occur |
| Background execution without a browser | Designed to work from cron only (no queue worker, no open page). Proven in tests by calling the same tick; **not** proven on a host |

### Performance (synthetic data, local machine, PHP 8.5, MariaDB 127.0.0.1:3307, 2026-12-04)

3 clients x (20,000 pages + 20,000 queries) x 2 periods = 240,000 rows seeded in 17.9 s.

| Measurement | Result |
| --- | --- |
| Analysis (detect on 40k+40k rows) per client | 7.5-8.9 s, peak 62-72 MB |
| List pages (opportunities, analysis, tasks, reports, dashboard) | 0.02-0.13 s |
| GSC performance page, 20k grouped rows (pages / queries tab) | ~1.6 s; search filter 0.28 s |
| 8 clients scheduled, 5 s tick budget | finished in 2 ticks, one analysis per client, peak 80 MB |
| Activity Logs with 100,000 rows | pages 0.04-0.29 s; deep page 500 in 0.10 s |
| Pruning 100,000 rows | 9.5 s |

Caveats: a fast desktop with a local database, not shared hosting (expect slower, with CPU/memory/time limits unknown until the host is inspected). Detection on this data produced 800 opportunities per client and ended "partial" because Gemini is not configured. The 5-minute cron cadence plus the bounded tick design is what keeps work within shared-hosting limits; whether the real host's limits permit it is untested.

### Unresolved issues (disclosed)

* All BLOCKED rows above.
* No failure e-mail (in-app notices only), no two-factor login, `style-src 'unsafe-inline'`, `$guarded = []` on two models: see SECURITY_REPORT.
* The timezone select on the Automation page lists every PHP zone (long).
* Composer 2 crashes on PHP 8.5 (`audit`, `install --no-dev`), so those were worked around, not run as designed; repeat them on a PHP 8.3 machine.
* The software is **not** claimed to be defect-free. It is tested against simulated providers only.

## Day 2 completion gate (Steps 12-29)

Legend: **PASS** executed and observed · **PASS (test double)** logic proven with Google/Gemini simulated, *not* live verification · **BLOCKED** needs access that has not been provided.

| Step | Gate item | Result | Evidence |
| --- | --- | --- | --- |
| 12 | Day 1 reviewed; regressions found | PASS | Unsigned-subtraction SQL bug in the entity query fixed (see BUG_REPORT #11); suite re-run |
| 13 | Deterministic comparison engine | PASS | `ComparisonTest` (7): pct undefined at zero/missing, pp for CTR, position sign, states |
| 14 | Opportunity detection (3 categories) | PASS (test double data) | `OpportunityDetectionTest` (20): boundary values at each threshold, missing rows not zero, gaps, per-type cap, related page only when confirmed |
| 15 | Configurable SEO rules | PASS | Validation, global + client override, restore defaults, history, per-run snapshot (`OpportunityDetectionTest`, `Day2UiTest`) |
| 16 | Priority assignment | PASS | Documented in PRIORITY_SCORING.md; boundary + tie-break tests; critical URLs only source of importance |
| 17 | SEO Opportunities page | PASS | List with summary counts, filters (client/category/priority/status/dates/search), sorting, pagination, detail with evidence; client isolation tested |
| 18-20 | Gemini integration, responsibilities, structured response | PASS (test double) / **BLOCKED (live)** | `GeminiGenerationTest` (41). Header auth, JSON schema output, bounded retries, daily budget, validation (schema, ids, URL allow-list, numbers traceable to facts, live-review/competitor phrases), caching by request hash. **No real Gemini request has been made; model ID not verified** |
| 21 | Automatic task generation (max 3, zero valid) | PASS (test double) | `AnalysisPipelineTest` (24): cap, zero opportunities, partial AI failure keeps evidence |
| 22 | Duplicate prevention | PASS | Unique `open_key`; repeat run attaches evidence to the open task; concurrent creation handled by the DB constraint |
| 23-24 | Tasks module, task detail | PASS | List (summary cards, filters, sort), detail (header, evidence, analysis, execution, review, activity, copy details / copy link); `Day2UiTest` |
| 25 | Human review / approval | PASS | accept, edit (original AI text preserved, explicit approval still required), request changes, reject (reason required, frees the issue), start, complete, admin-only reopen; stale-state and double-click rejected server-side |
| 26 | Run Now | PASS (test double) | Real stage tracker driven by the server (no simulated progress); duplicate click opens the active run; stale-lock release; retry resumes the failed stage; CLI `analysis:run` uses the same pipeline |
| 27 | Analysis History | PASS | Filters, duration, status, AI status, gaps/errors, rules snapshot, totals, opportunities, tasks, Gemini requests, activity |
| 28 | Pilot time tracking and Reports | PASS | Manual / AI-assisted / human minutes; saved = manual − AI-assisted, % = saved ÷ manual; null (n/a) when manual is missing or ≤ 0; live task counts; compare two cycles; CSV export with task links and formula-injection protection |
| 29 | Dashboard update | PASS | Real opportunity counts by category and priority (latest finished analysis per client), task states, recent analyses/tasks, quick actions, honest "Automation: not available yet" |
| Gate | Real Do Better data, 23-29 Nov 2026 vs 16-22 Nov 2026 | **BLOCKED** | Do Better Inc.'s Search Console property is not linked; no Google credentials were provided. No real differences, opportunities or tasks exist for this client |
| Gate | Real Gemini call, source-backed tasks from real output | **BLOCKED** | No API key / verified model ID. Free-tier availability, data-use terms and quotas not yet confirmed (required before sending real client data) |
| Gate | Day 1 + Day 2 regression | PASS | See below |

### Automated suite

`php artisan test` on 2026-12-04: **231 tests, 231 passed, 0 failed** (Day 1: 117; Day 2 added 114). Google and Gemini are always simulated in tests.

### Browser QA (in-app browser, local dev server, synthetic fixture)

* Widths 1440, 1024, 768 and 375 px: **no unintended horizontal page overflow** on Dashboard, Opportunities (list + detail), Analysis (history, create, detail), Tasks (list + detail), Reports and SEO Rules (a scripted check measured every page at each width; wide tables scroll inside their cards).
* Executed in the browser: Run Now on the fixture client (all five stages rendered from server state, ended "Partially completed" because Gemini is not configured, with that reason shown), task edit → "Edited · awaiting approval" → approve button, rules page, dashboard sections.
* The data used is **synthetic** (test double) and every fixture client/task is labelled `FIXTURE`. Task text in the fixture is hand-written placeholder text, **not Gemini output**; the task page says no AI request is recorded for such tasks.
* Not covered: screen-reader testing, keyboard-only walkthrough, other browsers.

## What is NOT verified (be careful with these claims)

* No real Google Search Console request has ever been made. Request shape, paging, quota behaviour and real row volumes are verified against a test double and Google's documentation only.
* No real Gemini request has been made; no model ID has been chosen or verified; free-tier terms, data-use terms and quotas have not been confirmed.
* The Gemini output validator was tested with simulated responses; real model behaviour (refusals, truncation, unexpected JSON) is unknown until a live test.
* No cPanel / PHP 8.3 runtime test (developed on PHP 8.5.9; dependencies resolve for 8.3). The release package was boot-tested locally on PHP 8.5.9 only. Hosting was never inspected.
* No host cron has ever run; no real scheduled Monday run or weekly cycle has occurred (see "Automation evidence").
* Detection thresholds are sensible defaults, not validated against Do Better's real traffic. Review them with the first real data.
* Time-saving figures depend on people entering honest minutes; none have been entered.

## What is needed from the project owner to unblock live verification

1. **Search Console access**: a service-account JSON uploaded in *Settings → GSC Integration* with the service-account email added as a user on Do Better Inc.'s property, **or** an OAuth client saved there and the owner clicking Connect. Never send keys in chat.
2. **Gemini**: an API key from Google AI Studio entered in *Settings → Google Gemini*, the exact current Flash model ID from AI Studio, then *Test connection*. Before enabling real client data: confirm free-tier availability, the data-use terms (tick the acknowledgement on that page) and quotas. Do **not** enable paid billing without approval.
3. Do Better Inc.'s exact property identifier (domain `sc-domain:…` or URL-prefix).

4. **Hosting (Steps 39-42)**: cPanel access (File Manager/Terminal, MySQL Databases, Cron Jobs, PHP selector), the target (sub)domain, an empty database + user, the PHP 8.3 CLI path, and your **explicit written approval to deploy**. Enter the credentials yourself on the server; do not send them in chat.

When (1) is available, run the live checks in QA_CHECKLIST.md ("Live checks").

## Late Day 1 changes (kept for reference)

* Performance table query aggregates in a derived table; controller assigns totals/daily explicitly; mobile overflow fixes; filesystem `serve` route disabled; baseline security headers added. No CSP at that time (added in Day 3).
