# Development plan

Source: `SEO_Automation_Master_Prompt.docx` (3 days, 44 steps). Status as of 2026-12-04.

## Day 1 - Foundation, UI and Google Search Console  (code complete; live Google verification BLOCKED)

| Step | Title | Status |
| --- | --- | --- |
| 1 | Verify the development environment | Done (PHP 8.5.9, Composer 2.11.3, Node, MariaDB; see HANDOVER for the XAMPP DB issue) |
| 2 | Laravel setup (Laravel 13, platform pinned to PHP 8.3, timezone Asia/Kolkata) | Done |
| 3 | Database architecture (all tables for Days 1-3) | Done, migrated, tested |
| 4 | Authentication and user management | Done, tested |
| 5 | Application UI foundation (matches the supplied dashboard design) | Done; checked in the in-app browser at 1440/1280/375 px |
| 6 | Client management (Do Better Inc. seeded) | Done, tested |
| 7 | Google Search Console integration | Code done; **live test BLOCKED** (no credentials) |
| 8 | Source data collection | Code done; tested with test double; **live BLOCKED** |
| 9 | Date range management | Done, tested |
| 10 | GSC Performance page | Done, tested; visual QA with labelled fixture data only |
| 11 | Day 1 dashboard | Done, tested |
| Gate | Day 1 completion gate | See DEVELOPMENT_PROGRESS |

## Day 2 - SEO analysis, Gemini Flash and task management  (code complete; live Gemini / real data BLOCKED)

| Step | Title | Status |
| --- | --- | --- |
| 12 | Review Day 1 | Done; one SQL bug fixed (BUG_REPORT #11) |
| 13 | Deterministic comparison engine | Done, tested |
| 14 | Opportunity detection | Done, tested (test-double data) |
| 15 | Configurable SEO rules | Done, tested |
| 16 | Priority assignment | Done, tested; documented in PRIORITY_SCORING.md |
| 17 | SEO Opportunities page | Done, tested, browser-checked on fixture |
| 18-20 | Gemini integration, responsibilities, structured response | Done; tested with HTTP faked; **live BLOCKED** |
| 21 | Automatic task generation (max 3, zero valid) | Done, tested |
| 22 | Duplicate prevention | Done, tested (DB-level unique open key) |
| 23-24 | Tasks module and task detail | Done, tested, browser-checked |
| 25 | Human review / approval | Done, tested |
| 26 | Run Now (real stages) | Done, tested, browser-checked end to end on the fixture |
| 27 | Analysis History | Done, tested |
| 28 | Pilot time tracking and Reports | Done, tested |
| 29 | Dashboard update | Done, tested, browser-checked |
| Gate | Day 2 completion gate | See DEVELOPMENT_PROGRESS (real Do Better data and live Gemini **BLOCKED**) |

## Day 3 - Automation, security, final QA and cPanel deployment  (code complete; deployment and live verification BLOCKED)

| Step | Item | State |
| --- | --- | --- |
| 30 | Weekly automation engine | Done, tested (test double) |
| 31 | Automatic dates + finality | Done, tested |
| 32 | Automation Settings | Done, tested, browser-checked |
| 33 | Retry and failure handling | Done, tested (test double) |
| 34 | Activity Logs | Done, tested, browser-checked |
| 35 | Security review | Done; residual risks in SECURITY_REPORT |
| 36 | Performance | Measured on synthetic data (DEVELOPMENT_PROGRESS) |
| 37 | Full QA | Automated + local browser done; live BLOCKED |
| 38 | Real Do Better end-to-end | **BLOCKED** (credentials) |
| 39 | cPanel deployment prep | Package built and verified; hosting inspection **BLOCKED** |
| 40-42 | Deploy, cron, live test | **BLOCKED** (access + explicit approval) |
| 43 | UI/UX review with real screenshots | Done (local fixture) |
| 44 | Final regression | 298 + 3 passing |
| 55-56 | Acceptance and handover | Documents delivered; pilot not ready until BLOCKED items clear |

## Architectural decisions

* **Snapshots, not overwrites.** Every fetch is a `gsc_fetch_runs` row with its own data rows, so analyses are reproducible and history is never mutated.
* **Transport interface** (`GscTransport`): real `GoogleGscTransport` (Google SDK, trimmed to Search Console) and a test double. Business logic never talks to Google directly.
* **Honest gaps.** Missing rows are `NULL`/"-", never zero. Anonymised-query coverage, truncation at the row cap, non-final dates and failed datasets are recorded in `data_gaps` and shown to the user.
* **Pacific-time finality.** GSC dates are Pacific; the app displays in Asia/Kolkata but validates date ranges in America/Los_Angeles with a 2-day lag.
* **cPanel-friendly.** DB sessions, DB lock instead of Redis, database queue not required on Day 1; scheduled work will use cPanel Cron.
* **Gemini model ID is configuration**, not code, and is never assumed valid until the Test connection succeeds.
* **One pipeline, three entry points.** `AnalysisPipeline` (queued → fetching → validating → comparing → detecting → generating → done) is used by Run Now, the `analysis:run` command and (Day 3) the weekly cron. Each `advance()` does one bounded unit of work under an atomic lock, so it fits shared hosting (no queue worker) and survives a closed browser.
* **Deterministic first, AI second.** SQL + PHP decide what is an opportunity and its priority. Gemini only words the explanation and suggested actions, from verified facts, and its output is validated before it can become a task.
* **People approve.** Tasks are created *Pending review*; only an authenticated person can accept, edit, reject or complete. Edits never overwrite the stored AI draft.
* **Duplicates are prevented by the database** (unique `open_key`), not only by checks.
* **Rules are snapshotted per run** so past analyses stay explainable.
