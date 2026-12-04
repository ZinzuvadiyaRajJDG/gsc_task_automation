# Handover - end of Day 3 (2026-12-04)

## State in one paragraph
Days 1-3 are complete in code. The automated suites are green (298 Unit/Feature + 3 Performance). The weekly automation engine, Automation Settings, retry/failure handling, Activity Logs, security hardening (CSP etc.) and a verified cPanel release package exist. **Nothing has been run against real Google Search Console or real Gemini, no real weekly run has happened, and nothing has been deployed** - hosting access, Do Better credentials, a Gemini key and deployment approval have not been provided. Screens were exercised in the in-app browser with a clearly labelled synthetic FIXTURE client; 20 real screenshots are in `docs/screenshots/`. **Pilot readiness: not ready until the blocked items below are done.**

## How to run
See README.md. Short version: start the private DB (`scripts/start-local-db.ps1`), `php artisan migrate --seed --seeder=LocalDevSeeder`, optionally `php artisan db:seed --class=DevFixtureSeeder`, `npm run build`, `php artisan serve`, then `php artisan test --testsuite=Unit,Feature` (and `--testsuite=Performance` separately; never two test runs at once, they share one database). Local logins come from `.env` (`LOCAL_ADMIN_EMAIL`, `LOCAL_ADMIN_PASSWORD`). Run an analysis without the browser: `php artisan analysis:run {clientId} --stored`. Simulate what cron does: `php artisan schedule:run`.

## Code map
Day 2 (unchanged):
* `app/Services/Analysis/` - `Comparison`, `RuleSet`, `OpportunityDetector`, `PriorityScorer`, `AnalysisPipeline` (the stage machine shared by Run Now, the CLI and the scheduler).
* `app/Services/Gemini/`, `app/Services/Tasks/`, `app/Services/Reports/TimeSavings.php`, controllers/policies/views for opportunities, analysis, tasks, reports; `Models/Concerns/ClientScoped` (client isolation).

Day 3 additions:
* `app/Services/Automation/AutomationEngine.php` - the whole schedule brain: `tick()` (heartbeat → dispatch the latest due slot → process due cycles within a time budget), `saveSettings`, `health`, `latestSlot/nextSlot`, `processCycle`/`finalise` (retry, backoff, waiting-for-data, permanent failures), `retryCycle`, `runNow`.
* `app/Services/Automation/WeeklyWindowSelector.php` - which two 7-day periods to compare, and `finalityProblem()` (is that data final in Pacific time?).
* `app/Models/AutomationCycle.php` - one row per client per slot per period set (unique key = idempotency); statuses pending, running, waiting_for_data, retry_wait, completed, partial, failed, skipped.
* `app/Console/Commands/` - `SeoTickCommand` (`seo:tick`), `WeeklyAnalysisCommand` (`seo:weekly-analysis`), `PruneLogsCommand` (`seo:prune-logs`). `routes/console.php` registers `seo:tick` (every minute, no overlap) and `seo:prune-logs` (03:30). The host needs one cron line: `schedule:run`.
* `config/automation.php` - cron interval, tick budget, wait expiry, backoff cap, retention, methods.
* `app/Http/Controllers/AutomationController.php`, `ActivityLogController.php`; views `settings/automation.blade.php`, `logs/index.blade.php`.
* `app/Http/Middleware/SecurityHeaders.php` (CSP + headers); root `.htaccess` and hardened `public/.htaccess`.
* `app/Exceptions/DataNotFinalException.php`; `GscCollector`/`AnalysisPipeline` store `failure_kind`, `permanent`, `first_incomplete_date`; `GeminiException` carries `retryAfter`.
* `scripts/build-release.ps1` (package), `scripts/capture-screenshots.mjs` (local screenshots).
* Tests: `AutomationEngineTest`, `Day3UiTest`, `FailureHandlingTest`, `SecurityTest`, `tests/Performance/LargeDatasetTest`.
* Migrations: `2026_12_06_100001_day3_automation_support` (cycles table, heartbeat columns), `2026_12_06_100002_day3_performance_indexes`.

## BLOCKED items - what is needed from the owner (never paste secrets in chat)
1. **Do Better Inc. Search Console access** (Step 38): upload a service-account JSON in *Settings → GSC Integration* with its email added as a user on the property, **or** save an OAuth client there and click Connect; plus the exact property identifier (`sc-domain:…` or URL prefix).
2. **Gemini** (Step 38): API key from Google AI Studio in *Settings → Google Gemini*, the exact current Flash model ID, then *Test connection*. **Before real client data goes to Gemini:** confirm free-tier availability, data-use terms and quotas, then tick the acknowledgement. Do not enable paid billing without approval.
3. **Hosting** (Steps 39-42): cPanel access, target (sub)domain, empty MySQL/MariaDB database and user, the PHP 8.3 CLI path, and **your explicit approval to deploy**. Then follow DEPLOYMENT_GUIDE §3 and record only what is actually observed.
4. After deployment: the first real run (Monday 09:00 IST by default) and two real weekly cycles are recorded in DEVELOPMENT_PROGRESS **only when they have happened**.

## Decisions for the owner
1. **Failure notices are in-app only.** Nobody is e-mailed. Decide whether a mail account and recipients should be set up.
2. Default schedule is Monday 09:00 Asia/Kolkata with Friday-Thursday windows (matches the brief's example). Change in Settings → Automation if you prefer another day/method.
3. Review the default rule thresholds with the first real data; they are starting values, not SEO standards.
4. Confirm the host's real PHP version (development ran on 8.5.9). Re-run `composer audit` on a PHP 8.3 machine (it crashes on 8.5).
5. Optional hardening listed in SECURITY_REPORT (drop `style-src 'unsafe-inline'`, explicit `$fillable`, two-factor login).
6. The timezone dropdown on the Automation page lists every PHP timezone; trim it if you want a short list.
7. **XAMPP MySQL on 3306 is wedged**; the project uses its private instance on 3307.
8. **No git commit has been made** (the repository has zero commits). `.env`, `.local-db/` and `build/` are git-ignored. Review `git status` before the first commit.

## Things that must stay true
* Never present fixture, test-double or placeholder data as real. Fixture rows are labelled FIXTURE.
* Never store a secret in git, logs, the browser or chat; keep the `encrypted` casts and `ActivityLogger` redaction.
* Absent GSC rows are "no data", not zero. Undefined percentages are "n/a". Data finality comes from GSC's own freshness, not from the absence of rows.
* "Connected" (GSC or Gemini) and "Healthy" (cron) appear only after real evidence (a successful call, a recorded cron tick). "Test Scheduler" is never cron evidence.
* Gemini model ID stays configurable. Gemini never invents numbers, URLs, associations or causes, never sets priority, never approves a task. Its output is validated and rendered escaped.
* A task is never created without a validated draft; at most 3 per client per cycle; one open task per issue (DB-enforced); retries and re-runs never create duplicates.
* Task approval is a person's action recorded with who and when. Automation never approves.
* Permanent credential failures are never retried in a loop.
* Nothing goes to production without explicit approval.

## Out of scope (by agreement)
ClickUp, OpenAI, GA4 and other integrations beyond Search Console and Gemini.
