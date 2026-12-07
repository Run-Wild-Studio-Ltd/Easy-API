# Release Notes for Easy API


## 6.2.13 - 2026-12-07

- Fixed handler-only parent imports (such as dynamic prices) sending the literal `{{ Id }}` placeholder to the API during scheduled runs. Direct imports now fetch each configured parent, substitute its identifier, and log per-parent fetch/handler outcomes and an aggregate tally.
- Shared parent selection between direct imports and Feed Me-backed imports, and routed unmapped CLI feeds through the detailed direct-import path.
- Scheduled direct imports now run as separate queue jobs with a four-hour default TTR (overridable via `queueTtr`), so hundreds of parent requests cannot outlive the scheduler's short queue reservation.

## 6.2.12 - 2026-12-07

- Added grouped Easy API logs for direct imports: fetch results and record counts, handler execution and failures, canonical element creates/updates, and an end-of-run tally. Craft's automatic drafts and revisions are excluded from the tally.
- Feed Me-backed imports now record brief start, finish, and failure messages in Easy API with a pointer to Feed Me's detailed item logs.
- Direct CLI and scheduled imports now surface fetch/handler failures instead of treating them as successful runs.

## 6.2.11 - 2026-12-07

-Fixed queued runs of APIs that use a `postImportHandler`: `JobQueueHelper` now applies the same field-mapping check as the web/console controllers, so APIs whose linked Feed Me feed has no field mapping (e.g. dynamic prices, related products, order updates) take the direct handler path instead of pushing a `FeedImport` job that fails with "Field mapping not setup."

-Hardened the scheduler job: each API in the queue run is now wrapped in its own try/catch so one failing API no longer aborts the rest, and the self-rescheduling `JobQueueHelper` is pushed in a `finally` block so the nightly schedule survives exceptions instead of dying mid-run and sitting as a failed queue task.

## 6.2.10 - 2026-12-02

-Automatic queue draining without a dedicated listener: Easy API now re-seeds the self-rescheduling `JobQueueHelper` job if it is missing from the queue table (e.g. after the queue was cleared), and injects Craft's own `queue/run` ping into HTML responses whenever jobs are due — not just when a job was pushed mid-request. Previously a delayed scheduler job could sit indefinitely on low-traffic sites because nothing triggered a queue run at its scheduled time.

## 6.2.9 - 2026-11-26

-When an API has a `postImportHandler` configured, the handler now owns the import exclusively: Easy API invokes it with the fetched data as before, but hands Feed Me an empty payload so no elements are created through the field mapping. Previously both ran, so feeds with handlers (e.g. user/contact imports) produced duplicate elements — Feed Me created elements from the mapping while the handler created its own. If the handler is missing/not callable, Feed Me import proceeds unchanged as a fallback.

## 6.2.8 - 2026-11-26

-Fixed the detached queue runner spawn under mod_php: `PHP_BINARY` resolves to the Apache binary on `php:-apache` containers, so `easyapi/apis/run-queue` silently failed to execute. `_phpCliBinary()` now falls back to the PHP CLI in `PHP_BINDIR` for any non-CLI SAPI.

## 6.2.7 - 2026-11-24

-Fixed a Twig error on the settings page: the `sleepTime` field used a `numberField` form macro that doesn't exist in Craft CMS. It now uses `textField` with `type: 'number'`, matching Craft core conventions.

## 6.2.6 - 2026-11-23

-Added an optional daily run time for the job queue (`jobQueueTime`, HH:MM 24h — CP → Easy API → Settings or `config/easyapi.php`). When set, APIs run once per day at/after that time instead of every `jobQueueInterval` minutes. Includes catch-up behaviour: if the queue worker was down at the scheduled time, feeds still run once it comes back. Interval scheduling is unchanged when unset.

## 6.2.5 - 2026-11-23

-Added a `sleepTime` setting (CP → Easy API → Settings, or `config/easyapi.php`): seconds to sleep after each feed element is processed, throttling imports that upload many images/assets so they don't spike server resources. Overridable per API via `apiOptions.<apiId>.sleepTime`. Implemented by listening to Feed Me's `EVENT_STEP_AFTER_ELEMENT_SAVE`, so it only affects Easy API-backed feeds.

## 6.2.4 - 2026-11-23

-Prevented concurrent queue drains from CP "Run" actions: each run previously spawned a detached `queue/run` process that drains the entire queue, so repeated runs (or rapid clicks) created parallel workers executing heavy feed imports simultaneously and could exhaust the server. Spawns now go through `easyapi/apis/run-queue`, which holds a non-blocking file lock — extra spawns exit immediately while the active runner keeps draining.

-Added `spawnQueueRunner` config option (default `true`). Set to `false` on environments with a dedicated queue listener (e.g. Docker `queue/listen`) so only that single worker ever processes jobs.

## 6.2.3 - 2026-11-18

-Fixed OAuth2 requests still failing with 401 after 6.2.2: `getAuthValue()` returned a bare `Bearer <token>` string, which was sent as a header line with no `Authorization:` name and dropped by cURL. It now returns a complete `Authorization: Bearer <token>` header line, matching the contract used by the basic/none auth types.

## 6.2.2 - 2026-11-16

-Fixed auth headers never being sent on feed/API requests: `getAuthValue()` returns an array of header lines, but `getRawData()` concatenated it into a single `Authorization:` header — requests went out as `Authorization: Array` and every authenticated call failed with 401.

-All auth-derived headers are now redacted in the logged cURL command (not just `Authorization:`), so custom-parameter keys (e.g. `X-Api-Key`) don't leak into logs.

-Fixed fetch errors surfacing as `Unknown error` in Feed Me — the real error (`HTTP 401`, cURL failure, etc.) is now reported.

## 6.2.1 - 2026-11-09

-Added missing migration for the postImportHandler column (fixes index page crash on installs upgraded from older versions).

## 4.4.3 - 2024-05-22

-Resolved issue where Feed Me functions were not being called correctly.

## 5.0.3 - 2024-05-27

-Upgraded code for Craft 5.

## 5.1.2 - 2024-07-09

-Added OAuth logic.
-Added API Pagination logic.
-Moved Feed Me event functions to their own class.

## 5.1.5 - 2024-07-23

-Added custom authorization fields to basic authorization.

## 6.1.2 - 2024-07-24

-Creation of a unified version that supports both Craft 5 and Craft 4.
-Add version_compare to twig.

## 6.1.3 - 2024-07-31

-Resolve error when using only custom parameters in basic auth.

## 6.1.4 - 2024-08-12

-Resolve issue when duplicating API it wasn't creating a new Feed.
-Changed Feed Me Feed naming to use the Plugin Name as set in General Settings as the suffix.

## 6.2 - 2026-06-17

-Add orders entry type
-Add post API Feed Import Handler
-Add oAuth 2
-Cache OAuth/OAuth2 access tokens for their lifetime instead of requesting one per API call; credentials are no longer written to logs
-Add bounded cURL connect/transfer timeouts and surface cURL errors instead of "HTTP 0"
-Merge parent element API responses once after the loop instead of per-iteration; failed parent requests are now logged and skipped
-Queue API runs via a detached `queue/run` process so clicking Run API no longer waits on the import (requires a PHP CLI binary and `exec`/`popen`)
-Prevent Feed Me's job description from eagerly fetching the entire feed during `Queue::push()`
-Default Feed Me import jobs to a queue TTR of 14400 seconds (overridable via `config/feed-me.php`)
-Sample the first 5 parent elements on Feed Me setup screens instead of running the full parent loop
-Add `easyapi/apis/run-direct` console command to run an API directly in the console