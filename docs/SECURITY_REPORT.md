# Security report (Day 3, Step 35)

Date: 2026-12-04. Scope: the application code in this repository, its dependencies, and the packaging/deployment configuration. **Not covered:** the real hosting environment (not inspected), TLS/WAF configuration, penetration testing by a third party, Google/Gemini account security. "No finding" below means no finding in the checks listed, not proof that none exists.

## Method

* Manual review of every route, controller, policy, raw SQL and `{!! !!}` use.
* Automated tests: `tests/Feature/SecurityTest.php` (16 tests: headers, CSP vs. inline script/handler use, route authentication and admin-only access, `.env`/log/key non-exposure, Blade escaping of stored AI/user text, redaction) plus the existing authentication, user-management and client-isolation tests. Suite on 2026-12-04: **298 passed** (Unit + Feature).
* Dependency audit: `npm audit` and the Packagist security-advisories API (see below).
* Package review: the release zip was scanned for secret patterns and unwanted files (see DEPLOYMENT_GUIDE §1).

## Results

| Area | Result |
| --- | --- |
| Authentication | Every route except `/login` requires a session. Passwords hashed (bcrypt, 12 rounds). Login throttled; authenticated group throttled at 240/min; expensive actions (Run Now, Test Scheduler, Gemini/GSC tests, fetch, analysis, generate) at 12/min. |
| Authorization | Settings, Automation, SEO Rules, users and client management are admin-only (middleware + tests). Members see only their assigned clients' data and, in Activity Logs, only their own actions and their clients' events. Task actions go through `SeoTaskPolicy`; stale-state and double submissions are rejected server-side. |
| Sessions / cookies | HttpOnly, SameSite=Lax, `Secure` when `SESSION_SECURE_COOKIE=true` (production template), DB sessions, encrypted (`SESSION_ENCRYPT=true`). |
| CSRF | Laravel CSRF on every state-changing web route. No cron or webhook endpoint exists, so there is nothing callable by URL to schedule or trigger work. |
| Secrets | GSC service-account key, OAuth tokens/secrets and the Gemini key are stored encrypted (`encrypted` casts), shown masked, never logged. `ActivityLogger` redacts sensitive keys and Activity Logs re-sanitises context on display. Error text from providers is sanitised before storage (`AIza…` keys etc.). `.env` is git-ignored and excluded from the release package. |
| Injection | Raw SQL uses bindings or whitelisted sort columns; user text is never concatenated. All `{!! !!}` uses are of already-escaped values. AI output is validated (schema, ids, URL allow-list, traceable numbers), stripped of markup and rendered escaped. CSV export neutralises formula injection. |
| Security headers | `Content-Security-Policy` (below), `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` (camera/microphone/geolocation off), `Cross-Origin-Opener-Policy: same-origin`, `Strict-Transport-Security` on HTTPS. |
| CSP | `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self' https://accounts.google.com`. The app has no inline scripts and no third-party assets; the test suite fails if an inline script or inline event handler is introduced. The Vite dev origin is added **only** while `public/hot` exists (never in the release package). In the in-app browser every build asset loaded under this CSP with no violations. |
| File exposure | `public/.htaccess` and the root `.htaccess` safety net deny dot-files, logs, backups, keys, lock/config files and the source directories. A test asserts that `.env` and key files are git-ignored and that the rules blocking them exist in `.htaccess`; it cannot prove what Apache returns. **The live response must be checked on the real host** (DEPLOYMENT_GUIDE §3 step 7). The filesystem `serve` route is disabled. |
| Logging | Daily rotation (14 days) for the Laravel log; activity logs pruned by retention (`seo:prune-logs`); no request bodies, keys or tokens are written. |
| Dependencies | `npm audit`: **0 vulnerabilities**. PHP: `composer audit` **crashes on the local PHP 8.5** (a Composer bug), so the 116 locked packages were checked against the Packagist advisory API with a small script: **no advisories matched the locked versions**. Caveat: the version-range matcher in that script is custom, not Composer's; re-run `composer audit` on a PHP 8.3 machine to confirm. |
| Production-only packages | The release package contains the 83 production packages; dev tooling (PHPUnit, Faker, Pint, Pail, Whoops, Mockery...) is not shipped. |

## Remaining risks and decisions (documented, not hidden)

1. **`style-src 'unsafe-inline'`.** The layout uses inline `style=""` attributes. Scripts remain strict, so this does not permit script injection, but it weakens style-injection defence. Removing it means moving those styles into CSS classes (cosmetic work, not done).
2. **Mass-assignment posture.** `AutomationSetting` and `ActivityLog` use `$guarded = []`. Every write path goes through validated controller/service code and nothing passes request data straight into them; switching to explicit `$fillable` lists is advisable hardening.
3. **No e-mail failure notifications.** Failures are visible in-app only (Automation page, Dashboard, Activity Logs). Nobody is told if nobody looks. Needs a mail account and an owner decision.
4. **Single-factor login.** No two-factor authentication and no self-service password reset or change. The first admin is created with `php artisan app:create-admin`; afterwards an administrator sets passwords in user management.
5. **Shared-hosting limits.** The app runs as the cPanel user; anything that user can read, the app can read. The `APP_KEY` in `.env` protects stored provider secrets: keep it out of backups that are shared.
6. **Not verified on the real host:** HTTPS enforcement/redirect, the `Secure` cookie flag, document-root placement, file permissions, the PHP version actually in use, any hosting-level WAF or ModSecurity interplay with the CSP/headers.
7. **Provider-side data handling.** Search Console figures for real clients are sent to Gemini. The application blocks Gemini for real client data until an administrator acknowledges the data-use terms, but **the free-tier and data-use terms themselves have not yet been checked by anyone** (see DEVELOPMENT_PROGRESS).
8. **No penetration test, no automated DAST scan** has been run.
