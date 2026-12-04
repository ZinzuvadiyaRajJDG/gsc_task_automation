# Deployment guide - cPanel shared hosting

**Status (2026-12-04): NOTHING HAS BEEN DEPLOYED.** A release package has been built and verified locally (Step 39). Hosting inspection (39), deployment (40), host cron (41) and live testing (42) are **BLOCKED**: no hosting access or deployment approval has been given. Production deployment must not happen without the owner's explicit approval.

## Target

cPanel shared hosting, **PHP 8.3**, MySQL/MariaDB, **no persistent worker, no Redis, no Node on the server**. All scheduled work runs from one cPanel Cron entry. The application has been developed and tested on PHP 8.5.9 locally (platform pinned to 8.3.0 in `composer.json`); it has **never been run on PHP 8.3 or on the real host**. Treat the first deployment as the first real compatibility test.

## 1. Build the release package (local machine)

```powershell
powershell -ExecutionPolicy Bypass -File scripts\build-release.ps1
```

Add `-SkipAssets` to reuse the existing `public\build`. The script never uploads anything. It writes to `build\` (git-ignored):

* `seo-intelligence-<timestamp>.zip` - application code, compiled assets (`public/build`), **production Composer packages only** (the 33 `packages-dev` entries of `composer.lock` are removed and `vendor/composer/installed.json` is rewritten without them, so package discovery cannot reference a missing dev provider);
* `...zip.sha256` and `...zip.manifest.txt` (every file in the package).

**Excluded:** `.env` and any `.env.*` except `.env.example`, `.git`, `.claude`, `.local-db`, `node_modules`, `tests`, `phpunit.xml`, `docs/` (all documentation and screenshots), `README.md`, logs, caches, sessions, compiled views, `public/hot`, the dev/fixture seeders (`DevFixtureSeeder`, `LocalDevSeeder`), the local helper scripts, `package*.json`, `vite.config.js`, `CLAUDE.md`, `AGENTS.md`.

The script fails the build if any of those patterns, any `*.log`/`*.pem`/`*.key`/`auth.json`, or a dev package in `installed.json` slips in. Zip entries use forward slashes (Windows PowerShell's `Compress-Archive` writes backslashes, which break on Linux hosts, so the script writes the archive itself).

**Verification performed on the package built 2026-12-04** (`seo-intelligence-20261204-162803.zip`, 8.7 MB, 6,899 entries, SHA-256 `1d8ac02ec0e35e90c4167136e921408f9d81324dfa6f7f92e77366a607b9e787`; the file lives in the git-ignored `build\` folder on the developer machine and has not been uploaded anywhere; rebuild it whenever code changes):

* no backslash entry names; no unexpected files; no secret patterns (`AIza…`, private-key headers, `APP_KEY=base64:…`, `"private_key"`) in any non-vendor file;
* all required files present (`artisan`, `public/index.php`, `public/.htaccess`, root `.htaccess`, `public/build/manifest.json`, `.env.example`, `bootstrap/app.php`, `database/seeders/DatabaseSeeder.php`, writable-directory placeholders);
* extracted into an empty folder and booted with throw-away environment variables: `php artisan --version` → Laravel 13.45.0; `schedule:list` shows `seo:tick` (every minute) and `seo:prune-logs` (03:30); the three `seo:` commands are registered; 65 routes load; PHPUnit and Laravel Pail are absent.

That boot test ran on **PHP 8.5.9**, not 8.3, and with an in-memory database: it proves the package is self-contained, not that it works on your host.

Why the script does not run `composer install --no-dev`: Composer 2 crashes on PHP 8.5 workstations (its download and removal steps; the same bug breaks `composer audit` there). On a PHP 8.3 machine `composer install --no-dev --optimize-autoloader` is the standard alternative and produces the equivalent result.

## 2. Before uploading (needs the owner)

Collect (never in chat; enter them on the server yourself):

* cPanel login or at least File Manager/Terminal + MySQL Databases + Cron Jobs access, the domain/subdomain to use, and which PHP version selector option gives **PHP 8.3** (and its CLI path for cron, e.g. `/opt/cpanel/ea-php83/root/usr/bin/php` or `/usr/local/bin/php`);
* an empty MySQL/MariaDB database, user and password;
* confirmation that the host allows the PHP extensions Laravel needs (`mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath` or equivalent, `fileinfo`, `curl`) and an adequate `max_execution_time` (60 s or more is comfortable for the Gemini step; the engine itself works in bounded steps and does not need long requests);
* written approval to deploy.

## 3. First deployment

Layout that keeps source and secrets out of the web root (preferred):

```
/home/USER/seo-app/        <- extract the zip here (artisan, app, vendor, storage, .env ...)
/home/USER/public_html/    <- or the subdomain's folder: point it at /home/USER/seo-app/public
```

1. In cPanel set the (sub)domain's **document root to `.../seo-app/public`**. If the host cannot change the document root, extract into the web root instead: the root `.htaccess` blocks dotfiles (`.env`), `vendor/`, `storage/`, `app/`, `config/`, `database/`, `routes/`, `bootstrap/`, `docs/` and `artisan`, and rewrites everything else into `public/`. It is a safety net, not a substitute for a correct document root; **verify with step 7**.
2. Upload and extract the zip. Make sure `storage/` and `bootstrap/cache/` (and their subfolders) are writable by the PHP user (usually 755/775).
3. Create `.env` from `.env.example` on the server and fill in:
   * `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, `APP_TIMEZONE=Asia/Kolkata`, `GSC_REPORTING_TIMEZONE=America/Los_Angeles`;
   * `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`;
   * `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database` (no worker is needed; nothing is queued);
   * `LOG_STACK=daily`, `LOG_DAILY_DAYS=14`, `LOG_LEVEL=warning`;
   * leave `LOCAL_ADMIN_*` empty; `GEMINI_*` can stay empty and be entered in the UI.
4. From the app folder (SSH/Terminal, using the PHP 8.3 CLI binary):

   ```sh
   php artisan key:generate --force
   php artisan migrate --force
   php artisan db:seed --force            # creates the Do Better Inc. client and automation defaults; creates NO users
   php artisan app:create-admin           # prompts for name, email and password
   php artisan storage:link               # only if you later need public storage (not required today)
   php artisan config:cache && php artisan route:cache && php artisan view:cache
   ```

   Back up the database before every future `migrate`. If you change `.env` later, run `php artisan config:cache` again (or `config:clear`).
5. Sign in, then in **Settings** upload the Search Console service-account key (or connect OAuth), set the Gemini key and model, run both *Test connection* buttons, and tick the Gemini data-use acknowledgement only after the free-tier/data-use/quota check (see DEVELOPMENT_PROGRESS).
6. **Cron (Step 41).** In cPanel → Cron Jobs add **one** entry (the Automation page shows this template with the real `artisan` path and a copy button; its PHP binary, `/usr/local/bin/php`, is only a placeholder: replace it with the PHP 8.3 CLI path your host documents):

   ```
   */5 * * * * /opt/cpanel/ea-php83/root/usr/bin/php /home/USER/seo-app/artisan schedule:run >> /dev/null 2>&1
   ```

   Use `* * * * *` if the host allows a one-minute interval. `AUTOMATION_CRON_INTERVAL_MINUTES` (default 5) must match what you configure: the health card is "Healthy" only when a real cron tick has been recorded within three times that interval. Nothing else is needed: `schedule:run` runs `seo:tick` (heartbeat, weekly dispatch, bounded processing of open cycles) and the nightly `seo:prune-logs`. There is no web-callable cron URL by design.
7. **Verify the deployment** (all of these should be true before telling anyone it is live):
   * `https://host/.env`, `/storage/logs/laravel.log`, `/vendor/autoload.php`, `/composer.json`, `/artisan`, `/app/Models/User.php` all return 403/404;
   * HTTP redirects to HTTPS; the session cookie is `Secure`; the response carries the CSP, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`;
   * login works, wrong password is throttled, a member cannot open Settings or Users;
   * *Settings → Automation → Test Scheduler* works and the cron health card changes from "No cron heartbeat yet" to **Healthy** after the first real cron tick (the "Test Scheduler" button deliberately does **not** count as cron evidence);
   * a real analysis for Do Better Inc. (Run Now) reaches *Completed* or an honestly explained *Partial*;
   * `storage/logs` has no secrets and no stack traces visible to visitors.
8. Record the result in DEVELOPMENT_PROGRESS (Steps 40-42) only if you actually observed it.

## 4. Updating

1. Build a new package, back up the database and the `.env`, put the site in maintenance (`php artisan down`), extract over the app folder (never overwrite `.env` or `storage/app`), `php artisan migrate --force`, `php artisan config:cache route:cache view:cache`, `php artisan up`, repeat the verification list.
2. **Rollback:** restore the previous package folder and the pre-migration database backup. Migrations are forward-only; do not run `migrate:rollback` on production data without a backup. GSC snapshots are immutable, so re-running a collection never overwrites history.

## 5. Maintenance

* **Logs:** Laravel logs rotate daily (14 days kept). Activity logs are pruned nightly (`seo:prune-logs`): heartbeat rows after 14 days, everything else after `LOG_RETENTION_DAYS` (default 180). `php artisan seo:prune-logs --dry-run` shows what would go.
* **Backups:** daily database dump from cPanel; keep `.env` backed up separately (it holds `APP_KEY`; **losing it makes stored service-account keys and tokens unreadable**).
* **Health:** Settings → Automation (cron heartbeat, last/next run, failed cycles) and the Dashboard automation card.
* **Failure notices are in-app only** (Automation page, Activity Logs, Dashboard). There is no e-mail alert; adding one needs a mail account and an owner decision.
* **Rotating a credential:** replace it in Settings (Gemini/GSC); the old value is overwritten. Rotate `APP_KEY` only with a plan to re-enter every stored secret.

## 6. Local development database (Windows / XAMPP)

The shared XAMPP MariaDB wedged during development, so the project uses a private instance:

* config: `.local-db/my.ini` (port 3307, data in `.local-db/data`, git-ignored)
* start: `powershell -File scripts/start-local-db.ps1`
* `.env` → `DB_PORT=3307`, user `root`, no password (local only); `phpunit.xml` uses the `gsc_task_automation_test` database on the same instance. Do not run two test runs at the same time: they share that database.

To re-create it from scratch: `C:\xampp\mysql\bin\mysql_install_db.exe --datadir=<repo>\.local-db\data`, add a `my.ini` with `port=3307`, `bind-address=127.0.0.1`, `datadir`, then create both databases and run the migrations.
