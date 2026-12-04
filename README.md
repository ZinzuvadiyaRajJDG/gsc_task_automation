# SEO Intelligence - Task Automation (GSC → Gemini → reviewed SEO tasks)

Laravel 13 application that collects Google Search Console (GSC) data per client, compares two seven-day periods, and (from Day 2) turns the evidence into reviewable SEO tasks. Target runtime: **cPanel shared hosting, PHP 8.3** (no persistent Node/Redis/queue worker; scheduling by cPanel Cron).

**Current status: Days 1-3 complete in code (298 Unit/Feature + 3 Performance tests passing, browser QA with a labelled synthetic fixture, verified release package). NOT verified live: Google Search Console, Gemini, a real weekly run. NOT deployed: hosting inspection, deployment, host cron and live testing are BLOCKED on access and approval - see [DEVELOPMENT_PROGRESS](docs/DEVELOPMENT_PROGRESS.md).**

## What exists

| Area | State |
| --- | --- |
| Auth, roles (admin / member), user management, throttled login | Implemented, tested |
| Client management (Do Better Inc. seeded; property not yet linked) | Implemented, tested |
| GSC integration, source data collection, date ranges, GSC Performance page | Implemented; **live Google calls BLOCKED** (needs credentials) |
| Deterministic comparison, opportunity detection (3 categories), priority scoring | Implemented, tested ([PRIORITY_SCORING](docs/PRIORITY_SCORING.md)) |
| SEO Rules (global defaults + client overrides, history, per-run snapshot) | Implemented, tested (Settings → SEO Rules, admin only) |
| SEO Opportunities page | Implemented, tested |
| Gemini integration (structured output, validation, budget, retries) | Implemented, tested with HTTP faked; **live Gemini call BLOCKED** (needs API key + verified model ID) |
| Task generation (max 3 per client per cycle), duplicate prevention | Implemented, tested |
| Tasks module + human review/approval workflow | Implemented, tested |
| Run Now (real stage tracker), Analysis History, `analysis:run` CLI | Implemented, tested |
| Reports (pilot time tracking, CSV export), dashboard update | Implemented, tested |
| Weekly automation engine (`seo:tick`, `seo:weekly-analysis`), automatic Friday-Thursday dates, finality check, retry/backoff, Automation Settings page | Implemented, tested with simulated Google/Gemini/clock; **no host cron has ever run** |
| Activity Logs (search, filters, sanitised, retention/pruning) | Implemented, tested |
| Security hardening (CSP, headers, throttling, audit) | Done; see [SECURITY_REPORT](docs/SECURITY_REPORT.md) for remaining risks |
| cPanel release package (`scripts/build-release.ps1`) | Built and verified locally; **not deployed** |

## Requirements

* PHP 8.3+ (developed on 8.5.9; `composer.json` pins the platform to 8.3.0 so dependencies stay cPanel-compatible)
* MySQL/MariaDB, Composer 2, Node 20+ (build only - not needed on the server)

## Local setup (Windows / XAMPP)

```powershell
composer install
npm install
copy .env.example .env          # then edit DB_*, set LOCAL_ADMIN_PASSWORD for local use
php artisan key:generate
powershell -File scripts/start-local-db.ps1   # private MariaDB on 3307 (see DEPLOYMENT_GUIDE)
php artisan migrate --seed --seeder=LocalDevSeeder
npm run build
php artisan serve                # http://127.0.0.1:8000
```

`LocalDevSeeder` only runs when `APP_ENV=local`; it creates `admin@seo-tool.test` and `member@seo-tool.test` using the password you put in `.env` (`LOCAL_ADMIN_PASSWORD`). Nothing is hard-coded. In production create the first admin with `php artisan app:create-admin` (prompts for the password).

### Optional: visual-QA fixture

`php artisan db:seed --class=DevFixtureSeeder` (local only) adds one client labelled **FIXTURE - synthetic demo data (not real)** with generated numbers, runs the real detection pipeline on them, and creates up to three **placeholder** tasks (hand-written text, not Gemini output) so the review screens can be inspected. It is never real Google or Gemini data.

## Tests

```powershell
php artisan test --testsuite=Unit,Feature   # about 70 s
php artisan test --testsuite=Performance    # about 80 s; seeds 240k rows, prints timings
```

Run the suites one at a time: they share the `gsc_task_automation_test` database. Result (2026-12-04): **298 passed, 0 failed** (Unit + Feature) and **3 passed** (Performance). Google is replaced by a test double (`tests/Support/FakeGscTransport.php`) and Gemini by `Http::fake`; that proves our logic, **not** that the live APIs work.

Run an analysis from the command line (same pipeline as *Run Now*): `php artisan analysis:run {clientId} --stored`.

Automation from the command line: `php artisan schedule:run` (what cron calls), `php artisan seo:tick --source=cron`, `php artisan seo:weekly-analysis [--client=ID] [--force]`, `php artisan seo:prune-logs [--dry-run]`.

Release package (does not upload anything): `powershell -ExecutionPolicy Bypass -File scripts\build-release.ps1`. Screenshots of the local app: `node scripts/capture-screenshots.mjs http://localhost:8001 docs/screenshots` (local URLs only).

## Documentation

[DEVELOPMENT_PLAN](docs/DEVELOPMENT_PLAN.md) · [DEVELOPMENT_PROGRESS](docs/DEVELOPMENT_PROGRESS.md) · [QA_CHECKLIST](docs/QA_CHECKLIST.md) · [BUG_REPORT](docs/BUG_REPORT.md) · [DATABASE_SCHEMA](docs/DATABASE_SCHEMA.md) · [API_INTEGRATION](docs/API_INTEGRATION.md) · [DEPLOYMENT_GUIDE](docs/DEPLOYMENT_GUIDE.md) · [USER_GUIDE](docs/USER_GUIDE.md) · [PRIORITY_SCORING](docs/PRIORITY_SCORING.md) · [SECURITY_REPORT](docs/SECURITY_REPORT.md) · [HANDOVER](docs/HANDOVER.md)

## Security rules in force

No secrets in git, logs or the browser. Service-account keys, OAuth secrets/tokens and the Gemini key are encrypted at rest (Laravel `Crypt`) and shown masked. Activity logs redact sensitive keys. Never paste credentials into chat; upload them through Settings.

AI output is untrusted: it is validated, stripped of markup, rendered escaped, and can never set priority or approve a task. Only people approve tasks.
