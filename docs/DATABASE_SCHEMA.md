# Database schema (Days 1-3)

MySQL/MariaDB, InnoDB, utf8mb4. Generated from the live migrated database on 2026-12-04; migrations in `database/migrations` are the source of truth.

Tables marked *Day 2/3* exist now so foreign keys and history rules are stable, but are not used yet.

**Integrity rules:** foreign keys from `gsc_*` and analysis tables use RESTRICT (history cannot be silently deleted); `clients.website_host` unique; `seo_tasks.open_key` unique (NULL when closed); `seo_rules(scope_key, rule_key)` unique; CTR is stored as a fraction exactly as returned by Google (0.0494 = 4.94%).

## `activity_logs`

Audit events; context is redacted of secrets before storage.

Columns: `id`, `user_id`, `client_id`, `event`, `status`, `subject_type`, `subject_id`, `description`, `context`, `ip_address`, `created_at`

Indexes:
* index `activity_logs_client_id_foreign` (client_id)
* index `activity_logs_created_at_index` (created_at)
* index `activity_logs_event_index` (event)
* index `activity_logs_status_index` (status)
* index `activity_logs_subject_type_subject_id_index` (subject_type,subject_id)
* index `activity_logs_user_id_foreign` (user_id)

## `ai_request_logs`

Day 2: Gemini request metadata (no prompts with secrets).

Columns: `id`, `provider`, `model`, `client_id`, `analysis_run_id`, `seo_opportunity_id`, `purpose`, `request_hash`, `status`, `generation_status`, `retry_count`, `input_tokens`, `output_tokens`, `duration_ms`, `error_message`, `requested_at`, `responded_at`, `created_at`, `updated_at`

Indexes:
* index `ai_request_logs_analysis_run_id_foreign` (analysis_run_id)
* index `ai_request_logs_client_id_foreign` (client_id)
* index `ai_request_logs_request_hash_index` (request_hash)
* index `ai_request_logs_seo_opportunity_id_foreign` (seo_opportunity_id)
* index `ai_request_logs_status_index` (status)

## `analysis_runs`

Day 2: one analysis cycle (stub created Day 1 so FKs exist).

Columns: `id`, `client_id`, `user_id`, `trigger`, `current_start`, `current_end`, `previous_start`, `previous_end`, `search_type`, `status`, `stage`, `gsc_status`, `ai_status`, `opportunities_count`, `tasks_generated`, `duplicates_skipped`, `rules_snapshot`, `data_gaps`, `error_summary`, `idempotency_key`, `started_at`, `finished_at`, `created_at`, `updated_at`

Indexes:
* index `analysis_runs_client_id_current_start_current_end_index` (client_id,current_start,current_end)
* UNIQUE `analysis_runs_idempotency_key_unique` (idempotency_key)
* index `analysis_runs_status_index` (status)
* index `analysis_runs_user_id_foreign` (user_id)

## `application_settings`

Key/value settings; `is_encrypted` values are encrypted with the app key.

Columns: `id`, `key`, `value`, `is_encrypted`, `updated_by`, `created_at`, `updated_at`

Indexes:
* UNIQUE `application_settings_key_unique` (key)
* index `application_settings_updated_by_foreign` (updated_by)

## `automation_settings`

Weekly schedule configuration (defaults seeded: Monday 09:00, `friday_thursday`, task cap 3, retry on, 3 attempts, 60 minutes). Heartbeat columns were added in Day 3 (see below).

Columns: `id`, `enabled`, `run_day`, `run_time`, `timezone`, `comparison_method`, `task_cap`, `retry_enabled`, `retry_attempts`, `retry_interval_minutes`, `last_scheduled_at`, `last_success_at`, `last_failure_at`, `last_heartbeat_at`, `created_at`, `updated_at`

## `clients`

Client sites. Delete is blocked by FK RESTRICT once history exists.

Columns: `id`, `name`, `website_url`, `website_host`, `gsc_property`, `status`, `automation_enabled`, `notes`, `last_data_fetch_at`, `last_analysis_at`, `created_by`, `created_at`, `updated_at`

Indexes:
* index `clients_created_by_foreign` (created_by)
* UNIQUE `clients_name_unique` (name)
* index `clients_status_index` (status)
* UNIQUE `clients_website_host_unique` (website_host)

## `client_user`

Pivot: which members may see which clients.

Columns: `id`, `client_id`, `user_id`, `created_at`, `updated_at`

Indexes:
* UNIQUE `client_user_client_id_user_id_unique` (client_id,user_id)
* index `client_user_user_id_foreign` (user_id)

## `gsc_connections`

One Search Console connection per client (service account or OAuth). Tokens encrypted.

Columns: `id`, `client_id`, `auth_type`, `status`, `property_identifier`, `permission_level`, `google_account_email`, `refresh_token`, `access_token`, `access_token_expires_at`, `scopes`, `connected_at`, `last_tested_at`, `last_test_ok`, `last_error`, `created_at`, `updated_at`

Indexes:
* UNIQUE `gsc_connections_client_id_unique` (client_id)
* index `gsc_connections_status_index` (status)

## `gsc_fetch_runs`

One row per collection attempt = immutable snapshot. `active_key` (unique, nullable) is the DB-persisted lock.

Columns: `id`, `client_id`, `gsc_connection_id`, `analysis_run_id`, `user_id`, `trigger`, `property_identifier`, `search_type`, `current_start`, `current_end`, `previous_start`, `previous_end`, `status`, `active_key`, `data_state`, `request_config`, `completeness`, `data_gaps`, `stats`, `error_message`, `started_at`, `finished_at`, `created_at`, `updated_at`

Indexes:
* UNIQUE `gsc_fetch_runs_active_key_unique` (active_key)
* index `gsc_fetch_runs_analysis_run_id_foreign` (analysis_run_id)
* index `gsc_fetch_runs_gsc_connection_id_foreign` (gsc_connection_id)
* index `gsc_fetch_runs_lookup` (client_id,search_type,current_start,current_end,previous_start,previous_end)
* index `gsc_fetch_runs_status_index` (status)
* index `gsc_fetch_runs_user_id_foreign` (user_id)

## `gsc_page_data`

Per-page rows per period (unique per run+period+page_hash).

Columns: `id`, `client_id`, `gsc_fetch_run_id`, `analysis_run_id`, `property_identifier`, `search_type`, `period`, `start_date`, `end_date`, `page`, `page_hash`, `clicks`, `impressions`, `ctr`, `position`, `fetched_at`, `created_at`, `updated_at`

Indexes:
* index `gsc_page_data_analysis_run_id_foreign` (analysis_run_id)
* index `gsc_page_data_client_id_start_date_end_date_index` (client_id,start_date,end_date)
* index `gsc_page_data_gsc_fetch_run_id_page_hash_index` (gsc_fetch_run_id,page_hash)
* UNIQUE `gsc_page_unique` (gsc_fetch_run_id,period,page_hash)

## `gsc_property_data`

Property totals and daily rows. Absent rows are never stored as zero.

Columns: `id`, `client_id`, `gsc_fetch_run_id`, `analysis_run_id`, `property_identifier`, `search_type`, `period`, `granularity`, `row_key`, `data_date`, `start_date`, `end_date`, `clicks`, `impressions`, `ctr`, `position`, `is_incomplete`, `fetched_at`, `created_at`, `updated_at`

Indexes:
* index `gsc_property_data_analysis_run_id_foreign` (analysis_run_id)
* index `gsc_property_data_client_id_start_date_end_date_index` (client_id,start_date,end_date)
* UNIQUE `gsc_property_unique` (gsc_fetch_run_id,period,granularity,row_key)

## `gsc_query_data`

Per-query rows per period; `page_hash` = "" for query-only rows, set for query x page rows.

Columns: `id`, `client_id`, `gsc_fetch_run_id`, `analysis_run_id`, `property_identifier`, `search_type`, `period`, `start_date`, `end_date`, `query`, `query_hash`, `page`, `page_hash`, `clicks`, `impressions`, `ctr`, `position`, `fetched_at`, `created_at`, `updated_at`

Indexes:
* index `gsc_query_data_analysis_run_id_foreign` (analysis_run_id)
* index `gsc_query_data_client_id_start_date_end_date_index` (client_id,start_date,end_date)
* index `gsc_query_data_gsc_fetch_run_id_query_hash_index` (gsc_fetch_run_id,query_hash)
* UNIQUE `gsc_query_unique` (gsc_fetch_run_id,period,query_hash,page_hash)

## `seo_opportunities`

Day 2: deterministic findings.

Columns: `id`, `client_id`, `analysis_run_id`, `type`, `entity_type`, `entity`, `entity_hash`, `related_page`, `current_metrics`, `previous_metrics`, `changes`, `priority`, `priority_score`, `priority_reason`, `detection_reason`, `evidence`, `status`, `dedupe_key`, `current_start`, `current_end`, `previous_start`, `previous_end`, `created_at`, `updated_at`

Indexes:
* UNIQUE `seo_opportunities_analysis_run_id_dedupe_key_unique` (analysis_run_id,dedupe_key)
* index `seo_opportunities_client_id_foreign` (client_id)
* index `seo_opportunities_priority_index` (priority)
* index `seo_opportunities_status_index` (status)
* index `seo_opportunities_type_index` (type)

## `seo_rules`

Day 2: configurable thresholds (unique per scope+rule).

Columns: `id`, `client_id`, `scope_key`, `rule_key`, `value`, `updated_by`, `created_at`, `updated_at`

Indexes:
* index `seo_rules_client_id_foreign` (client_id)
* UNIQUE `seo_rules_scope_key_rule_key_unique` (scope_key,rule_key)
* index `seo_rules_updated_by_foreign` (updated_by)

## `seo_rule_changes`

Day 2: rule change history.

Columns: `id`, `seo_rule_id`, `scope_key`, `rule_key`, `old_value`, `new_value`, `changed_by`, `created_at`

Indexes:
* index `seo_rule_changes_changed_by_foreign` (changed_by)
* index `seo_rule_changes_seo_rule_id_foreign` (seo_rule_id)

## `seo_tasks`

Day 2: tasks; `open_key` unique prevents duplicate open tasks.

Columns: `id`, `task_uid`, `client_id`, `analysis_run_id`, `seo_opportunity_id`, `title`, `type`, `priority`, `url`, `query`, `current_start`, `current_end`, `previous_start`, `previous_end`, `metrics`, `finding`, `explanation`, `proposed_actions`, `verification_method`, `data_gaps`, `original_ai_content`, `assigned_to`, `review_status`, `execution_status`, `canonical_key`, `open_key`, `idempotency_key`, `generated_at`, `completed_at`, `created_at`, `updated_at`

Indexes:
* index `seo_tasks_analysis_run_id_foreign` (analysis_run_id)
* index `seo_tasks_assigned_to_foreign` (assigned_to)
* index `seo_tasks_canonical_key_index` (canonical_key)
* index `seo_tasks_client_id_foreign` (client_id)
* index `seo_tasks_execution_status_index` (execution_status)
* UNIQUE `seo_tasks_idempotency_key_unique` (idempotency_key)
* UNIQUE `seo_tasks_open_key_unique` (open_key)
* index `seo_tasks_priority_index` (priority)
* index `seo_tasks_review_status_index` (review_status)
* index `seo_tasks_seo_opportunity_id_foreign` (seo_opportunity_id)
* UNIQUE `seo_tasks_task_uid_unique` (task_uid)

## `task_activity_logs`

Day 2: per-task audit trail.

Columns: `id`, `seo_task_id`, `user_id`, `event`, `description`, `meta`, `created_at`

Indexes:
* index `task_activity_logs_seo_task_id_foreign` (seo_task_id)
* index `task_activity_logs_user_id_foreign` (user_id)

## `task_reviews`

Day 2: human approve/edit/reject decisions.

Columns: `id`, `seo_task_id`, `reviewer_id`, `decision`, `comments`, `original_content`, `modified_content`, `decided_at`, `created_at`, `updated_at`

Indexes:
* index `task_reviews_reviewer_id_foreign` (reviewer_id)
* index `task_reviews_seo_task_id_foreign` (seo_task_id)

## `time_tracking`

Day 2: pilot time measurements.

Columns: `id`, `client_id`, `analysis_run_id`, `user_id`, `cycle_label`, `manual_review_minutes`, `ai_assisted_review_minutes`, `server_execution_seconds`, `human_review_minutes`, `opportunities_detected`, `tasks_generated`, `tasks_accepted`, `tasks_edited`, `tasks_rejected`, `tasks_pending`, `duplicates_skipped`, `data_gaps`, `notes`, `created_at`, `updated_at`

Indexes:
* index `time_tracking_analysis_run_id_foreign` (analysis_run_id)
* index `time_tracking_client_id_foreign` (client_id)
* index `time_tracking_user_id_foreign` (user_id)

## `users`

Staff accounts; `role` = admin|member, `is_active` enforced on every request.

Columns: `id`, `name`, `email`, `email_verified_at`, `password`, `role`, `is_active`, `last_login_at`, `remember_token`, `created_at`, `updated_at`

Indexes:
* UNIQUE `users_email_unique` (email)
* index `users_role_index` (role)

---

## Day 2 additions (migration `2026_12_05_100001_day2_analysis_support_columns`)

| Table | Added | Purpose |
| --- | --- | --- |
| `analysis_runs` | `gsc_fetch_run_id`, `active_key` (unique, nullable), `summary` (json), `options` (json), `retry_count`, `heartbeat_at` | Link to the snapshot analysed; **`active_key = client-{id}` while a run is active** so only one analysis per client can run (set to NULL when finished; stale after 30 min without heartbeat); real per-stage records (`summary.stages`), totals comparison and outcome; run options (`use_stored`, `include_query_pages`); retry accounting |
| `seo_opportunities` | `rank`, `generation_status`, `generation_attempts`, `generation_error`, `skip_reason`, `covered_by_task_id` | Priority rank within the run; Gemini generation state (`pending/generated/failed/covered`), attempts (max 3) and last sanitised error; why a finding has no task; the open task that already covers it |
| `ai_request_logs` | `response_payload` (json) | Valid, validated responses cached and reused by `request_hash` (no secrets are stored) |
| `seo_tasks` | `approved_by`, `approved_at`, `started_at`, `edit_request` | Human approval trail; execution timing; latest "request changes" note |
| `time_tracking` | unique `analysis_run_id` | One time-tracking row per analysis cycle |

Key constraints and conventions

* `seo_opportunities.dedupe_key = sha1(client | type | entity_type | entity_hash)`; unique per run.
* `seo_tasks.open_key` (unique, nullable) equals the opportunity `dedupe_key` while the task is open (pending, accepted/edited, in progress) and is set to NULL on rejection or completion. This is the database-level duplicate guard. `idempotency_key = sha1('task|opportunity|{id}')`.
* `seo_tasks.original_ai_content` (json) is written once and never modified; human edits go into the task columns and each change is recorded in `task_reviews` (`original_content` / `modified_content`).
* `seo_tasks.review_status`: `pending | accepted | edited | rejected`; `execution_status`: `not_started | approved | in_progress | completed`.
* `seo_rules.scope_key` is `global` or the client id; `seo_rule_changes` is the append-only change history.
* All metric columns that are UNSIGNED must be cast to SIGNED before subtraction in SQL.
* `task_uid` is `TSK-00001`-style, assigned inside the creating transaction.

---

## Day 3 additions (migrations `2026_12_06_100001_day3_automation_support`, `2026_12_06_100002_day3_performance_indexes`)

### `automation_settings` - new columns

| Column | Purpose |
| --- | --- |
| `last_slot_at` | The scheduled occurrence most recently dispatched. Set when automation is enabled or the schedule moves, so a slot that is already in the past never fires |
| `last_cron_heartbeat_at` | Last tick whose source was `cron`. **Only this drives the "Healthy/Stale" health state.** Test, CLI and web ticks do not update it |
| `last_tick_source` | `cron`, `test`, `cli` or `web` (most recent tick of any kind) |
| `last_heartbeat_logged_at` | Throttles heartbeat activity-log rows to about one per hour |

### `automation_cycles` (new)

One row per client per intended comparison: the idempotency anchor for scheduled analyses.

Columns: `id`, `client_id` (FK, cascade), `current_start`, `current_end`, `previous_start`, `previous_end`, `method`, `slot_at`, `status` (`pending | running | waiting_for_data | retry_wait | completed | partial | failed | skipped`, indexed), `source` (`cron`, `web`, `cli`), `reason` (text, sanitised), `failure_kind`, `permanent` (bool; true = not retried automatically), `attempts`, `next_attempt_at` (indexed), `last_attempt_at`, `finished_at`, `analysis_run_id` (FK, null on delete), `created_at`, `updated_at`.

Unique key `automation_cycle_unique (client_id, current_start, current_end, previous_start, previous_end)`: the same weeks for the same client can never produce two cycles, so ticks, retries, catch-ups and Run Now cannot duplicate work. A retry re-uses the row and its (adopted) `analysis_run`.

### `gsc_url_inspections` (migration `2026_12_07_144354_create_gsc_url_inspections_table`)

Latest Google URL Inspection result per client page (one row per `client_id` + `url_hash`; rows are overwritten by newer inspections).

| Column | Type | Notes |
| --- | --- | --- |
| `client_id` | FK clients, cascade | |
| `property_identifier`, `url`, `url_hash` | varchar / text / char(40) | `url_hash = sha1(url)`, the same hash as `gsc_page_data.page_hash` |
| `verdict`, `coverage_state`, `indexing_state`, `robots_txt_state`, `page_fetch_state` | varchar | As returned by Google (`PASS`/`FAIL`/`NEUTRAL`, "Crawled - currently not indexed", ...) |
| `last_crawl_at` | timestamp null | Google's last crawl of the page |
| `google_canonical`, `user_canonical` | text null | |
| `rich_verdict`, `rich_items` | varchar / json | Structured-data verdict and detected items with their issues |
| `inspected_at` | datetime | Results older than 72 hours are never used for findings |

### Other additions

| Table | Added | Purpose |
| --- | --- | --- |
| `seo_opportunities` | `generation_error_kind` (varchar 20) | Class of the last Gemini failure (`quota`, `timeout`, `server`, `auth`, `model`, `invalid`, ...), used to decide whether a partial cycle is worth retrying |
| `ai_request_logs` | index `ai_logs_purpose_requested_idx (purpose, requested_at)` | Daily-budget check on every generation attempt |
| `activity_logs` | indexes `activity_event_created_idx (event, created_at)`, `activity_client_created_idx (client_id, created_at)` | Log viewer filters and pruning |

Failure information for an analysis run is also kept in `analysis_runs.summary` (`failure_kind`, `permanent`, `first_incomplete_date`) and `failed_stage` (`fetching` for non-final data and retryable GSC errors).

Retention: `seo:prune-logs` deletes heartbeat activity rows older than 14 days and all other activity rows older than `LOG_RETENTION_DAYS` (180). Fetch snapshots and analysis data are not pruned.
