# API integration

## Google Search Console (Search Analytics API)

* **Scope:** `https://www.googleapis.com/auth/webmasters.readonly` only. The app never modifies Search Console.
* **Auth options** (admin chooses in *Settings → GSC Integration*):
  1. **Service account** (recommended for unattended weekly runs). JSON key uploaded once, stored encrypted. The service-account email must be added as a user on each client's Search Console property.
  2. **OAuth 2.0 (web application client).** Redirect URI shown on the settings page (`/gsc/oauth/callback`). Offline access; refresh token encrypted. If the consent screen is in "Testing" mode Google expires refresh tokens after 7 days - publish the consent screen (or use an internal Workspace app) before relying on automation.
* **Property listing:** `sites.list`; the app only accepts a property Google actually returned for those credentials and rejects unverified permission levels.
* **Collection:** `searchanalytics.query` per period and dataset:
  * totals (no dimensions), `date`, `page`, `query`, and optionally `query,page`;
  * `dataState=all`; the response metadata `first_incomplete_date` marks non-final days;
  * pages of up to 25,000 rows (`startRow` paging); a hard cap of 50,000 rows per dataset - hitting it is recorded as a data gap;
  * search type configurable (web default; image, video, news, discover, googleNews).
* **Dates:** Search Console reports in Pacific time. Ranges are validated in `America/Los_Angeles`, final data lags 2 days, data older than 16 months is refused. Default periods are the latest two complete 7-day windows. Example test selection: 23-29 Nov 2026 vs 16-22 Nov 2026.
* **Errors:** quota/transient errors are retried with bounded backoff (`config/gsc.php → retry_backoff_ms`); 401/403 mark the connection revoked or errored and are not retried; one failed dataset makes a run *partial* while other datasets are kept.
* **CTR** is stored as the fraction Google returns; the UI formats it as a percentage.
* **Never inferred:** a row absent from the API response is "no data returned", not zero.
* **Live status: not exercised.** All Google behaviour is verified against `FakeGscTransport` only.

CLI: `php artisan analysis:run {clientId} [--current-start= --current-end= --previous-start= --previous-end= --stored --query-pages --trigger=manual|scheduled]` runs the same pipeline as *Run Now*.

CLI: `php artisan gsc:fetch {clientId} [--current-start= --current-end= --previous-start= --previous-end= --search-type=web --query-pages]`

### URL Inspection API (indexing and structured-data checks)
* **Call:** `urlInspection.index.inspect` for one URL of the property, using the same read-only scope and credentials. It returns Google's last known index status (coverage state, robots.txt, fetch state, canonicals, last crawl) and structured-data (rich result / merchant listing) results. It is Google's stored view, **not a live crawl**.
* **When:** during the *detecting* stage, only if *Page not indexed or blocked* or *Structured data errors* is enabled. The most visible pages of the snapshot are asked about (business-critical URLs first), at most *Indexing check - pages per analysis* (default 20) per run.
* **Limits and safety:** Google allows about 2,000 inspections per day per site. Results are reused for 24 hours, a 45-second budget per step protects shared hosting, and quota / permission / repeated errors stop the step and are recorded as a data gap. A failure here never fails the analysis.

## Google Gemini (Developer API / Google AI Studio)

Only the Gemini Developer API is used (no OpenAI, no ClickUp). Implemented in `app/Services/Gemini/`.

* **Configuration** (*Settings → Google Gemini*): API key (encrypted, masked), model ID (free text validated against a safe pattern, **no default and never hard-coded**), timeout, max retries, max output tokens, daily request limit, enable switch, and a **data-use acknowledgement**. Environment fallbacks: `GEMINI_*` (`GEMINI_DAILY_REQUEST_LIMIT`, default 60).
* **Readiness gate** (`GeminiConfig::notReadyReason()`): generation is refused unless Gemini is enabled, a key and model are saved, and an administrator has ticked the acknowledgement that free-tier availability, data-use terms and quotas were checked. The reason is shown to the user; evidence and opportunities are still kept.
* **Test connection**: `GET {base}/models/{model}` with the key in the `x-goog-api-key` header (never in the URL); "Connected" appears only after a real successful response that supports `generateContent`.
* **Task generation request**: `POST {base}/models/{model}:generateContent`, header auth only, `responseMimeType=application/json` with a `responseJsonSchema`, `maxOutputTokens` from settings. The prompt treats all supplied text as untrusted data.
* **What is sent**: client name and website, the finished priority and reasoning, the opportunity (type, page/query, periods), the verified current/previous metrics and changes, confirmed related pages, known data gaps. **Never**: keys, other clients' data, raw rows beyond the finding.
* **What Gemini does**: explains the finding in plain language, proposes investigations and actions a person can carry out, says how to verify the result with Search Console, and notes data gaps. **What it must not do**: invent metrics, URLs, page-query associations or causes; claim it reviewed a live page; change or restate priority; approve a task; mention competitors.
* **Response contract**: `opportunity_id`, `task_title`, `finding`, `opportunity_explanation`, `proposed_actions[]` (1-8 strings), `verification_method`, `data_gap_notes`.
* **Validation** (`GeminiResponseValidator`): required fields and types, length limits, `opportunity_id` must match, markup stripped (output is also escaped when rendered), URLs must come from the supplied facts, every number with a percentage/decimal or value ≥ 100 must be traceable to the supplied facts (supplied values may be rounded), live-review phrases rejected, competitor mentions rejected. Failures are classified (`not_ready, limit, auth, model, quota, timeout, server, blocked, incomplete, empty, invalid`); an invalid response is logged and **never** becomes a task.
* **Reliability**: bounded retries with backoff (`gemini.retry_backoff_ms`) for timeouts, 5xx and 429; an auth/model/quota/limit failure stops the remaining drafts for that run (they stay *pending* and can be retried); a transient failure on one finding does not block the others.
* **Budget and reuse**: per-day request cap enforced before any call; each call writes one `ai_request_logs` row (status, tokens, duration, sanitised error, never prompts with secrets); a valid response is cached by `request_hash` and reused instead of calling again.
* **Live status: NOT exercised.** All of the above is verified with `Http::fake`. No real request has been made, no model ID has been confirmed, and the free-tier / data-use / quota facts have not been verified. A passing automated test is **not** evidence that Gemini accepts the request.

## Automation, failure classification and retries (Day 3)

Scheduler: cPanel cron → `php artisan schedule:run` → `seo:tick` (every minute; the host may call less often) → `AutomationEngine::tick()`. Each tick records a heartbeat, dispatches the latest due weekly slot once, then advances open cycles within `AUTOMATION_TICK_BUDGET_SECONDS` (default 40). The same `AnalysisPipeline` runs the work, so fetching, validation, detection and drafting are identical to *Run Now*.

**Dates.** Default window = the latest Friday-Thursday week strictly before the scheduling-timezone date vs the preceding week (Mon 7 Dec 2026 → 27 Nov-3 Dec vs 20-26 Nov). Alternatives: Monday-Sunday, rolling latest-final 7 days. GSC dates are interpreted in `GSC_REPORTING_TIMEZONE` (America/Los_Angeles) with a `GSC_MIN_LAG_DAYS` (2) lag; the scheduling timezone is separate (default Asia/Kolkata).

**Finality.** Before and after fetching, the periods are checked against the latest final reporting date and against `first_incomplete_date` returned by Search Analytics (`dataState=all`). Missing rows never mean "final". Non-final → `waiting_for_data` (same periods retried with backoff; fails after 144 h).

| Failure | Kind | Treatment |
| --- | --- | --- |
| Network error, timeout, 5xx, GSC quota/rate limit, data not final yet | transient | Retry with exponential backoff (retry interval x 2^(attempt-1), capped at 24 h) up to the configured attempts (defaults: 3 attempts, 60 minutes); resumes at the failed stage |
| Google 401/403 on a client's credentials, revoked access | permanent (`auth`/`permission`) | Client connection marked revoked/error; cycle failed; no automatic retry; manual retry after reconnecting |
| No app-wide key/OAuth configured, invalid configuration | permanent (`config`) | Cycle failed; **does not** change each client's connection status |
| Gemini 403 (invalid key), 404 (model not found), blocked/empty/invalid JSON | permanent / validation failure | Remaining drafts stop for auth/model errors; detected opportunities kept; no task created from an invalid response; manual retry after fixing |
| Gemini 429 / timeout / 5xx | transient | Bounded in-request retries (honouring `Retry-After`/`retryDelay` up to 60 s; longer waits are left to the next scheduled attempt), then `retry_wait` |

Retries never create duplicates: cycles are unique per client and period set, an existing run for the same periods is adopted, and tasks are unique per open issue. GSC `Retry-After` is not exposed by the Google client library, so GSC retries rely on the backoff schedule.

Commands: `seo:tick [--source=cron|test|cli] [--no-dispatch]`, `seo:weekly-analysis [--client=ID] [--budget=SECONDS] [--force]`, `seo:prune-logs [--dry-run]`. No web endpoint can trigger the scheduler or an analysis without an authenticated session.

**Live status: NOT exercised.** Retry/classification logic is verified with simulated Google and Gemini responses and a controlled clock. No real provider error, rate limit or quota response has been observed.

## Out of scope

No OpenAI, no ClickUp, no GA4.
