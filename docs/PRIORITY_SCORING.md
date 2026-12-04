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
| `min_previous_clicks` | 5 | A page/query needs at least this many clicks in the previous period before a decline is evaluated (avoids noise) |
| `min_clicks_lost` | 2 | Absolute clicks that must be lost |
| `decline_pct` | 20 | Minimum percentage decline |
| `min_query_impressions` | 50 | Current impressions a query needs before its CTR is judged |
| `max_ctr_pct` | 0.5 | Queries with CTR **below** this are "low CTR" |
| `position_min` / `position_max` | 1 / 20 | Low-CTR queries only count when their average position is in this range |
| `min_page_impressions` | 200 | Current impressions a page needs to be considered for growth |
| `impression_growth_pct` | 20 | Minimum impression growth |
| `task_limit` | 3 (max 3) | Maximum tasks drafted per client per cycle. The hard ceiling `analysis.hard_task_cap = 3` applies regardless of settings |
| `enabled_categories` | all three | Which of the three categories are detected |
| `critical_urls` | none | Business-critical URLs (the **only** source of page importance) |

### Categories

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

| Component | click decline | low CTR | growing impressions |
| --- | --- | --- | --- |
| **impact** (0–1, log-scaled) | clicks lost, scale 100 | current impressions, scale 5000 | impressions gained, scale 5000 |
| **magnitude** (0–1) | % decline ÷ 100 | shortfall below the CTR threshold | % growth ÷ 100 |
| **position** (0–1) | how much the average position worsened (diagnostic only) | closer to the top of the target range = more actionable | same as low CTR |
| **importance** (0 or 1) | 1 only if the URL (or confirmed related page) is on the administrator's critical list | same | same |
| **reliability** | 1.0, or **0.8** if the source period is flagged incomplete | | |

Thresholds: **High ≥ 50**, **Medium ≥ 30**, otherwise Low (`config/seo.php → priority`).

Importance is **never inferred** from URL text (for example "/pricing/"); commercial value is not available from Search Console and is not scored.

Ranking and task selection tie-break (fully repeatable): score ↓, impact value ↓, category order (click decline, low CTR, growth), entity A→Z. The top-ranked findings fill the task limit.

The score and its arithmetic are stored as `priority_score` and `priority_reason` and shown on the opportunity page.
