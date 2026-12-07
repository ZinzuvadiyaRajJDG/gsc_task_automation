# User guide (Days 1-3)

## Signing in
Open the application URL and sign in with the email and password an administrator gave you. There is no public sign-up. After five failed attempts in a minute you must wait before trying again. Deactivated accounts cannot sign in.

## Roles
* **Administrator** - sees every client, manages users and settings (Google Search Console, Gemini), connects properties.
* **Team member** - sees only the clients assigned to them; can view the dashboard and GSC Performance for those clients and fetch data; cannot change settings or users.

## Dashboard
Shows client counts, how many Search Console properties are connected, the time of the latest data fetch, and - for the selected client - clicks, impressions, CTR and average position for the latest collected week against the previous week, a daily chart and recent activity. If nothing has been collected it says so; numbers are never invented. Pick a client with the selector in the header.

## Clients (administrators)
Add a client with its name and website. Edit, deactivate or re-activate it, switch automation on/off (used from Day 3), and assign team members. A client that has collected data cannot be deleted; deactivate it instead. **Connect Search Console** from the client page (see below).

## Connecting Search Console
1. An administrator saves either a service-account key or an OAuth client in *Settings → GSC Integration* (never share keys by chat or email).
2. Service account: add the service-account email as a user of the client's Search Console property.  OAuth: click *Connect* on the client page and approve read-only access with a Google account that can see the property.
3. On the client page choose the property from the list Google returns and press *Test connection*. Statuses: Connected, Not connected, Error, Access revoked.

## GSC Performance
1. Choose the client (header), the two periods and the search type. Defaults are the latest two complete seven-day weeks (Search Console dates are in Pacific time, final data lags about two days). Periods must be exactly seven days each, not overlap, and the previous period must come first.
2. **Fetch data** collects from Google and stores a snapshot; **View stored data** shows what was already collected for exactly those dates.
3. Read the cards (property totals vs previous), the daily chart, and the **Pages / Queries** tables. A dash "-" means Search Console returned no row for that period - it is *not* zero. Use search, minimum impressions, presence filters (new, missing, both) and column sorting. **Export CSV** downloads the stored data with its dates and run details.
4. Open *Data gaps and completeness notes* to see anything incomplete: non-final days, anonymised queries (query rows normally add up to less than the property total), row caps, or datasets that failed. Do not finalise conclusions from data flagged incomplete.

## Settings (administrators)
* **General** - organisation name and timezone (default Asia/Kolkata).
* **GSC Integration** - service account or OAuth client.
* **Google Gemini** - API key, model ID, limits. *Test connection* shows "Connected" only after a real successful request. Save the model ID exactly as listed in Google AI Studio.
* **User Management** - create users, assign role, deactivate.

## SEO Rules (administrators)
*Settings → SEO Rules* controls what counts as an opportunity. The numbers are **starting values, not universal SEO standards**; adjust them to the client.
* Choose **Global defaults** or **Override for: client**. A client override stores only the values you change; everything else follows the global rules. Badges show whether a value is the built-in default, set globally or a client override.
* Rules: minimum previous clicks, minimum clicks lost, decline %, minimum query impressions, maximum CTR %, position range, minimum page impressions, impression growth %, tasks per cycle (never more than 3), which categories are detected, and **business-critical URLs** (the only thing that raises a page's importance).
* Invalid values are refused with a message. *Restore built-in defaults* (or *Remove client overrides*) resets them. Every change is kept in the history panel.
* Each analysis saves a copy of the rules it used, so changing rules never rewrites past results.

## Running an analysis (Run Now)
1. *Analysis History → Run analysis* (or the dashboard button). Pick the client, search type and the two seven-day periods (defaults: the latest two complete weeks). Tick *Use the stored snapshot* to avoid a new Google request.
2. The next page shows the real stages: fetching, validating, comparing, detecting, generating task drafts. Each stage shows what actually happened and how long it took. Keep the page open; if the connection drops, press **Continue**. If you click Run twice, you are taken to the run already in progress.
3. Results: *Completed*, *Partially completed* (for example Gemini is not configured or some drafts failed; the evidence is kept) or *Failed* (the failed stage and its reason are shown). **Retry** resumes only what failed, up to three times.
4. Finding **zero** opportunities is a valid outcome, not an error.

## SEO Opportunities
A list of deterministic findings. By default the app looks for four kinds: **Page not indexed or blocked** and **Structured data errors** (it asks Google's URL Inspection about the most visible pages of each client, so these tasks can appear before Google's notification emails; Google's answer is its last known state, not a live crawl, so the first step of the task is to confirm the current state), **Keyword close to page 1** (a keyword ranking at positions 11-30 with real impressions; the task explains how to move it into the top 10) and **Page losing visibility** (a page that had steady impressions and now has fewer impressions, fewer clicks and a worse average position; the task is a diagnose-and-recover plan). *Meaningful click decline*, *High impressions, low CTR* and *Growing impressions* are still available: tick them under *Settings → SEO Rules → Enabled categories*. *Indexing check - pages per analysis* (default 20) controls how many pages Google is asked about each run; Google allows about 2,000 such checks per day per site, and results are reused for 24 hours. Filter by client, category, priority, status or date, and search by page or query. Open a finding to see the evidence table (previous, current, change), the priority score with its arithmetic, any pages confirmed for a query, and the task (if any). Administrators and assigned team members can press **Generate task draft** for a finding that has none (it still respects the three-per-cycle limit and the duplicate checks). Numbers on this page come from Search Console data, never from AI; "n/a" means a percentage cannot be calculated (previous value zero or missing).

## Tasks and review
Each analysis drafts at most three tasks. A task is **Pending review** until a person acts:
* **Accept task** - approves it for execution. **Request changes** (comment required) leaves it pending with your note. **Reject** (reason required) closes it; the same issue can be drafted again later.
* **Save edits** changes the text; the task becomes *Edited - awaiting approval* and needs **Approve edited task**. The original AI draft is always preserved and viewable.
* Approved tasks can be **Started** and **Completed**. Administrators can **Reopen** a rejected or completed task if no equivalent open task exists.
* **Assign** to a person with access to the client. **Copy details** and **Copy link** put a plain-text summary or the task address on your clipboard.
* The AI drafts; it never approves. Every decision is recorded with who and when in *Review history* and *Activity*.
* **Delete task** (administrators only, on the task page or the bin icon in the task list) removes a task permanently, with its review history and activity. The finding it came from goes back to *Detected*, so a new task can be generated for it.
A repeated analysis does not create a duplicate of an open task; it adds a note to the existing task's activity.

## Reports
*Reports* lists each analysis cycle with live counts (accepted, edited, rejected, pending), duplicates skipped and server time. Use **Time** on a row to enter *manual review*, *AI-assisted total* and *human review* minutes (leave blank if not measured). **Time saved = manual − AI-assisted**, and the percentage is saved ÷ manual; if either value is missing, or manual is 0, it shows "n/a". Compare any two cycles, or **Export CSV** (includes task links).

## Dashboard
Beyond Day 1's client and data cards it now shows **Keywords close to page 1** (top five, with current and previous position and impressions) and **Pages losing visibility** (top five, with impressions, clicks and position before and after), opportunity counts by category and priority (from each client's latest finished analysis), task counts by state, recent analyses and tasks, and quick actions: add client, run analysis, view opportunities, review pending tasks. The Automation card shows whether weekly runs are on, whether the host's cron is **Healthy** (a real tick was recorded recently), the next run and the last success.

## Clearing a client's data (administrators) - *Settings → Client Data*
Choose a client to see how many tasks, opportunities, analyses and Search Console fetches are stored. **Clear data** deletes that client's tasks and SEO opportunities; with *Also delete analysis history and stored Search Console data* ticked (the default) it also deletes its analyses and fetched data, for a completely fresh search. Type the client name to confirm. The client, its Search Console connection, users, rule overrides and the audit logs are kept. It is refused while an analysis or fetch is running for that client. Afterwards press **Run analysis**.

## Weekly automation (administrators) - *Settings → Automation*
The app can run the analysis for every automation-enabled client once a week, without anyone pressing a button. It needs **one cPanel cron job** calling `schedule:run` (the page shows the exact line with a copy button; ask your host for the PHP 8.3 path). No browser needs to be open.

1. **Turn it on** per client (*Clients → client → Automation* toggle) and globally (*Settings → Automation → Enabled*). Defaults: Monday 09:00 Asia/Kolkata, Friday-Thursday weeks, up to 3 tasks per client, retry on (3 attempts, 60 minutes apart). Change the day, time, timezone, comparison method, task cap and retry options and press **Save**. Enabling it never triggers a slot that has already passed; the next run is the next scheduled one.
2. **Which dates?** By default the latest completed Friday-Thursday week against the one before it. On Monday 7 Dec 2026 that is 27 Nov-3 Dec compared with 20-26 Nov. Google's dates are Pacific time and the newest days can change, so the app first checks the data is final. If it is not, the cycle shows **Waiting for Data** and tries again with the **same** periods; after six days it fails with a reason instead of waiting forever.
3. **Status cards:** *Cron health* is "Healthy" only if the host's cron actually ran recently, "Stale" if it stopped, and "No cron heartbeat yet" if it has never been seen (for example before the cron job is added). *Next run*, *Last run* and *Last success* come from recorded events.
4. **Buttons:** **Run Now** creates the cycles for the latest scheduled weeks for every automation-enabled client straight away (never duplicating existing ones) and works on them for a short time in your request; **anything unfinished continues on the next cron tick, so Run Now still needs the cron job to finish large jobs**. The weekly run itself starts on the first tick at or after the scheduled time, so it can start up to one cron interval late. For a single client on specific dates use *Analysis → Run analysis*. **Test Scheduler** checks that the scheduling code works but does **not** prove the cron job exists (health ignores it). **View Logs** opens Activity Logs filtered to automation.
5. **Cycles table:** each client and week shows Completed, Partial (for example Gemini is not configured or some drafts failed; evidence is kept), Waiting for Data, Retry scheduled (with the time), Failed (with the reason) or Skipped. **Retry** re-runs a failed or partial cycle safely: it never creates duplicate tasks.
6. **What is retried:** temporary problems (network, timeouts, rate limits, server errors, data not final yet) with growing delays and a limit. **Not retried:** revoked or invalid credentials, an unavailable Gemini model, missing configuration. Those fail once, say why, and wait for a person to fix the setting and press Retry.
7. Automation **never approves tasks**; it only prepares drafts for the usual review.
8. Failure notices are on-screen only (this page, the Dashboard, Activity Logs). Nobody is e-mailed, so check the Dashboard card after each expected run.

## Activity Logs
*Activity Logs* shows what the app did and who did it: logins, settings changes, analyses, Gemini requests, tasks and automation ticks. Use the search box and filters (client, area, status, user, dates). Administrators see everything; team members see their own actions and events for their clients. Secrets and tokens are never written; text that looks like a key is masked. Old rows are removed automatically (heartbeats after 14 days, everything else after about 180 days).

## Where things are not live yet
Real Search Console data, real Gemini output and the host cron have not been verified by the developers yet (they need your credentials and hosting). Until then the pages work, but figures you see come from your own connections once you make them, and the Automation page and dashboard card will say **No cron heartbeat yet** until the first real cron tick is recorded.
