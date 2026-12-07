# Priority scoring and opportunity rules

Everything on this page is **deterministic**: the same stored Search Console snapshot and the same rule snapshot always produce the same opportunities, scores and ranking. Gemini never sees raw data beyond the verified facts, never changes a score, and never approves a task.

## Comparison formulas (`app/Services/Analysis/Comparison.php`)

| Measure | Formula | Notes |
| --- | --- | --- |
| CTR % | clicks ÷ impressions × 100 | Computed from clicks and impressions, not averaged from Google's rounded `ctr` |
| Percentage change | (current − previous) ÷ previous × 100 | **Undefined (null)** when previous is 0 or the row is missing; shown as "n/a", never 0 % or ∞ |
| Absolute change | current − previous | |
| CTR change | current CTR % − previous CTR % | In **percentage points** (pp) |
| Position change | current − previous | **Negative is an improvement** (lower position number = higher ranking). Differences under 0.05 are "unchanged" |
| Row states | `normal`, `new`, `no_current`, `no_previous`, `inactive` | A row missing in one period is "no data", **never** treated as zero |

## Detection rules (defaults in `config/seo.php`; editable in *Settings → SEO Rules*)

These are **starting values, not universal SEO standards**. Administrators can change them globally or per client.

| Rule | Default | Meaning |
| --- | --- | --- |
| `enabled_categories` | indexing, structured data, keyword ranking, page decline | Which categories are detected. Click decline, low CTR and growing impressions are optional |
| `inspect_max_pages` | 20 | How many of the most visible pages Google is asked about (URL Inspection) per analysis for the two indexing categories |
| `rank_position_min` / `rank_position_max` | 11 / 30 | Keywords whose current average position is in this range are ranking opportunities |
| `rank_min_impressions` | 30 | Current impressions a keyword needs to become a ranking opportunity |
| `page_decline_min_prev_impressions` | 100 | Previous-period impressions a page needs (it was regularly visible) |
| `page_decline_pct` | 20 | Minimum percentage drop in page impressions |
| `page_decline_min_position_drop` | 1 | Minimum worsening of the page's average position, in places |
| `min_previous_clicks` | 5 | A page/query needs at least this many clicks in the previous period before a decline is evaluated (avoids noise) |
| `min_clicks_lost` | 2 | Absolute clicks that must be lost |
| `decline_pct` | 20 | Minimum percentage decline |
| `min_query_impressions` | 50 | Current impressions a query needs before its CTR is judged |
| `max_ctr_pct` | 0.5 | Queries with CTR **below** this are "low CTR" |
| `position_min` / `position_max` | 1 / 20 | Low-CTR queries only count when their average position is in this range |
| `min_page_impressions` | 200 | Current impressions a page needs to be considered for growth |
| `impression_growth_pct` | 20 | Minimum impression growth |
| `task_limit` | 3 (max 3) | Maximum tasks drafted per client per cycle. The hard ceiling `analysis.hard_task_cap = 3` applies regardless of settings |
| `critical_urls` | none | Business-critical URLs (the **only** source of page importance) |

### Categories

On by default:

* **Page not indexed or blocked** (`indexing_issue`) — page: Google URL Inspection reports a problem for one of the most visible pages (404 or 5xx, blocked by robots.txt or noindex, soft 404, access denied, "crawled / discovered - currently not indexed", duplicate or a canonical Google overrode). Normal exclusions (redirects, alternate pages with a proper canonical) are **not** findings. The result is Google's last known state, not a live crawl, and is only used for 72 hours.
* **Structured data errors** (`markup_issue`) — page: URL Inspection reports **error**-severity structured-data issues (rich results, merchant listings). Warnings alone are not findings.

* **Keyword close to page 1** (`ranking_opportunity`) — query: current average position between `rank_position_min` and `rank_position_max` (inclusive) and current impressions ≥ `rank_min_impressions`. The task asks for actions to move the keyword into the top 10. The previous position is shown when it exists.
* **Page losing visibility** (`page_decline`) — page: previous impressions ≥ `page_decline_min_prev_impressions`, impressions down ≥ `page_decline_pct`, clicks lower than before, **and** average position worse by ≥ `page_decline_min_position_drop`. Only two periods are compared, so "regular impressions" means a meaningful previous-period volume, not a long-term trend. A page with no current row is a data gap, not a decline.

Optional:

1. **Meaningful click decline** — page or query: previous clicks ≥ `min_previous_clicks`, clicks lost ≥ `min_clicks_lost`, and decline ≥ `decline_pct`. A page/query that matched the previous-click threshold but has no current row is reported as a data gap ("not evaluated"), not as a decline to zero.
2. **High impressions, low CTR** — query: current impressions ≥ `min_query_impressions`, CTR < `max_ctr_pct`, average position within the configured range. Low CTR alone does **not** prove a metadata problem and the text says so.
3. **Growing impressions** — page: current impressions ≥ `min_page_impressions` and growth ≥ `impression_growth_pct`. Pages with no previous impressions have undefined growth and are reported as a gap, not flagged.

Each type is capped at 200 findings per analysis (a truncation gap is recorded if more matched). SQL selects candidates; every candidate is **re-verified in PHP** with the same formulas before it is stored.

A query finding names a related page **only** when query×page rows were collected and the association exists in the data; otherwise no page is attached.

### Rules, history and reproducibility

* Global rules live in `seo_rules` with `scope_key = 'global'`; client overrides use the client's id and store **only the values that differ**.
* Every change is recorded in `seo_rule_changes` (who, which rule, old → new).
* Each analysis stores the full effective rules in `analysis_runs.rules_snapshot`, so editing rules later never changes how a past analysis is explained.
* *Restore built-in defaults* (global) or *Remove client overrides* (client) resets values and records the change.

## Priority score (`app/Services/Analysis/PriorityScorer.php`)

```
score = 100 × reliability × (0.35·impact + 0.25·magnitude + 0.15·position + 0.25·importance)
```

| Component | indexing / structured data | keyword to page 1 | page decline | click decline | low CTR | growing impressions |
| --- | --- | --- | --- | --- | --- | --- |
| **impact** (0–1, log-scaled) | the larger of the two periods' impressions, scale 5000 | current impressions, scale 5000 | impressions lost, scale 5000 | clicks lost, scale 100 | current impressions, scale 5000 | impressions gained, scale 5000 |
| **magnitude** (0–1) | severity of what Google reports: hard errors (404, 5xx, robots.txt, noindex) 1.0, down to 0.6 | closeness to page 1 within the ranking range (position 11 = 1.0) | % impression drop ÷ 100 | % decline ÷ 100 | shortfall below the CTR threshold | % growth ÷ 100 |
| **position** (0–1) | indexing: impressions already falling (down ≥ 20% 1.0, down 0.7, flat or up 0.3); structured data: closeness to the top of the results (position 1–30) | momentum: improving 1.0, steady or unknown 0.5, worsening 0.3 | places lost: ≥ 5 → 1.0, ≥ 2 → 0.6, else 0.3 | how much the average position worsened (diagnostic only) | closer to the top of the target range = more actionable | same as low CTR |
| **importance** (0 or 1) | 1 only if the URL (or confirmed related page) is on the administrator's critical list | same | same | same | same | same |
| **reliability** | 1.0, or **0.8** if the source period is flagged incomplete | | | | | |

Thresholds: **High ≥ 50**, **Medium ≥ 30**, otherwise Low (`config/seo.php → priority`).

Importance is **never inferred** from URL text (for example "/pricing/"); commercial value is not available from Search Console and is not scored.

Ranking and task selection tie-break (fully repeatable): score ↓, impact value ↓, category order (page decline, keyword to page 1, click decline, low CTR, growth), entity A→Z. The top-ranked findings fill the task limit.

The score and its arithmetic are stored as `priority_score` and `priority_reason` and shown on the opportunity page.
