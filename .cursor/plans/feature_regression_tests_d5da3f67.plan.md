---
name: Feature Regression Tests (2.6.0 vs 2.5.4)
overview: Differential feature regression pass on wpplugins-build.dev.bowo.io proving every 2.5.4 feature still works in 2.6.0 and every behaviour change is intended, with the suite kept in tests/regression/.
todos:
  - id: prereqs-version-and-packaging
    content: "Bump Version/DLM__VERSION to 2.6.0-rc.1 (cache busting for the 405 toggle break) and add .gitattributes export-ignore for /tests, /.cursor, /.wordpress-org"
    status: completed
  - id: harness
    content: "Build tests/regression/: lib (snapshot/restore, expect, fingerprint), scenarios, fixtures, run-snippet.py, diff.py, intended-differences.json, browser-checklist.md, README"
    status: completed
  - id: snapshot-s0
    content: "Restore the true 2.5.4 baseline from this morning's /tmp backups, then take snapshot S0 (wp-config, log dir, DLM options, plugin zip, cron) with a verified restore routine"
    status: completed
  - id: run-a-254
    content: "Run A: install 2.5.4 from git archive HEAD, run R1-R16 (R15 last), save results/A, restore S0"
    status: completed
  - id: run-b-260
    content: "Run B: install the working copy (exercising R16 warm-cache upgrade), run R1-R18, save results/B, restore S0 data keeping B installed"
    status: completed
  - id: diff-and-fix
    content: "Diff A vs B against intended-differences.json; fix any regression on develop, redeploy and re-run affected scenarios"
    status: completed
  - id: report
    content: "Confirm the final state matches S0 apart from the intended migration, update todos and report results"
    status: completed
isProject: false
---

# Feature Regression Test Plan: DLM 2.6.0 (develop) vs 2.5.4

## Context
To-do 8 (`verify-all-fixes`) checked the security fixes: lint, PHPCompatibility, the security suite, endpoint abuse cases and the upgrade migration. It did **not** check every 2.5.4 feature for breakage. Clear Log, the dashboard widget, the editor view mode, auto-refresh polling, the SCRIPT_DEBUG and JS-logging toggles, DataTables filtering and the deactivate/reactivate cycle were never run on a real site. The one UI pass it did run found a real break: toggles fail with 405 after an upgrade, because the asset version stays `?ver=2.5.4` and browsers keep the old `admin.js`.

Goal: prove that every 2.5.4 feature still works in 2.6.0, and that every behaviour change is an intended one.

User decisions:
- Tests run on the **dev site only** (wpplugins-build.dev.bowo.io), with snapshot and restore.
- Results are **differential against 2.5.4**.
- The suite is **kept in the repo** under `tests/regression/`.

## Approach
- **Runner tools:**
  - PHP scenarios run through MCP `mcp-toolkit/conductor`. Snippets are built from the repo files; nothing is executed from the server's MCP sandbox, because its loader runs those files on every request.
  - UI scenarios run through Claude in Chrome on the logged-in admin session.
  - Anonymous checks use curl.
- **Differential run:** the same scenarios run twice on the dev site, A then B. Each run writes a JSON "fingerprint" per scenario locally, and `diff.py` compares A and B against an allowlist of intended differences.
  - **Run A:** 2.5.4, from `git archive HEAD`.
  - **Run B:** the working copy.
- **Safety:** the site is restored to snapshot **S0** before each run and at the end. Destructive scenarios run last within each run.

## Step 0: Prerequisites
1. Bump `Version:` and `DLM__VERSION` to `2.6.0-rc.1` in `debug-log-manager.php`. This busts asset caches and fixes the 405 toggle break; 2.6.0 final, the README stable tag and the changelog stay for the release branch.
2. Add `.gitattributes` entries so `git archive` and release builds leave out dev files: `/tests export-ignore`, `/.cursor export-ignore` and `/.wordpress-org export-ignore`.

## Step 1: Snapshot S0 and the restore routine (`tests/regression/lib/snapshot.php`)
- S0 goes in `/tmp/dlm-regression-<ts>/`, with mode 0600, outside the webroot. It holds:
  - `wp-config.php`
  - every file in `uploads/debug-log-manager/`, with names and perms
  - all `debug_log_manager*` and `dlm_*` options, with their autoload values
  - a zip of the plugin directory
  - the `dlm_trim_debug_log` cron entry
- **Before S0:** restore the pre-deployment state from this morning's `/tmp/*-20261215-115158-c8d7c64349b7*` backups, so S0 is the true 2.5.4 baseline. That means the old log name, the old WP_DEBUG_LOG and no `dlm_version`.
- **The restore routine:**
  - writes wp-config only after a `token_get_all(…, TOKEN_PARSE)` check
  - restores the log directory
  - restores the options and cron entry
  - checks that md5 hashes match S0
- Shared helpers live in `tests/regression/lib/`: `expect()`, a JSON fingerprint writer and normalisers that strip timestamps and nonces.
- `tests/regression/run-snippet.py <scenario>` concatenates `lib/*.php` + the scenario into a conductor payload.

## Step 2: Scenario matrix (each one runs in A and B unless marked)
| # | Area | How | Fingerprint / expectation |
|---|---|---|---|
| R1 | Main page | Chrome loads Tools → DLM | Renders; no console errors; header, sticky bar, path, file size, wp-config status (hidden div); admin notices suppressed; DLM footer text and version |
| R2 | Log viewer | Chrome + DataTables API | Page size 10, pagination, search box, Type filter (each option filters correctly), column order, occurrence counts, last-occurrence times in the site timezone, empty-table text |
| R3 | Parser (differential) | Conductor, `pre_option_debug_log_manager_file_path` → copies of **(a)** the real 36 MB log and **(b)** a fixture corpus in `tests/regression/fixtures/*.log` | Per entry: type, normalised details, occurrences, last time. A vs B differences only where allowlisted. Timing recorded |
| R4 | Error-source links | Chrome clicks a core, a plugin and a theme link | Core: GitHub URL for the WP version + `#L`. Plugin and theme: editor opens on the right file |
| R5 | Editor view mode | Chrome on plugin-editor.php and theme-editor.php | "View Plugins/Themes" banner; Save hidden; **Enable Editing** restores edit mode; no editor scripts load without `edit_plugins` |
| R6 | Toggle Error Logging | Chrome: disable, then enable; SCRIPT_DEBUG-modification on, then off | Status text and date; the five managed constants in wp-config; full wp-config diff (nothing else changes); admin bar icon appears and disappears; auto-refresh turns off on disable |
| R7 | Import on enable | Conductor seeds `WP_DEBUG_LOG=true` + `wp-content/debug.log` (and a custom path), then Chrome enables logging | Entries copied into the DLM log. Source deletion follows the rules (2.6.0 only deletes inside WP_CONTENT_DIR/ABSPATH) |
| R8 | Auto-refresh | Chrome on; conductor `error_log('[DLM regression] …')` | A new row appears within ~6 s without reload; stops after toggling off; the setting persists across reload |
| R9 | JS error logging toggle | Chrome off, then on; throw an error in wp-admin, in logged-in frontend and on anonymous `/about/` (excluded from maintenance mode) | Off: no requests or entries. On: one entry each (prefix and format are an allowlisted diff) |
| R10 | Disable WP file editor | Chrome, with logging disabled (the section only shows then) | `DISALLOW_FILE_EDIT` true; editor menus gone; toast |
| R11 | Clear Log | Chrome | Log file 0 bytes; table empty; size updates; toast. The log is restored from S0 afterwards |
| R12 | Dashboard widget | Chrome dashboard; conductor renders the callback as admin and as a non-admin via `wp_set_current_user` (no new accounts) | 5 latest entries + link; hidden for non-admins |
| R13 | Admin bar, menu, action links | Chrome (admin + frontend); conductor capability checks; curl anonymous | Icon only when logging is enabled and not on the DLM page; Tools submenu; action links on Plugins |
| R14 | Log trimmer + cron | Conductor: oversized copy via filter, `do_action('dlm_trim_debug_log')` | Size ≤ cap, notice line first, cut at an entry boundary, cron still scheduled |
| R15 | Lifecycle | Plugins screen: deactivate, then reactivate. **B only:** uninstall, then reinstall | Constants removed/kept (B keeps `DISALLOW_FILE_EDIT=true`), status, cron, same log file reused; uninstall removes options + dir only |
| R16 | Upgrade with warm cache | Load the DLM page on A, install B, use the page **without** a hard reload | All toggles work (guards the `?ver` fix) |
| R17 | Performance | Chrome navigation timing + timed `get_latest_entries` on the 36 MB log | B no more than 20 % slower than A |
| R18 | Health (whole run) | Log grep + console + Plugin Check (AI off) | Zero PHP notices from `debug-log-manager/`; zero DLM console errors; no new PCP findings vs A |

Not covered here: Multisite. The dev site is single-site; Multisite was verified on the local scratch install in to-do 8.

## Intended differences (`tests/regression/intended-differences.json`)
Any A/B difference outside this list fails the run:
- **JS error entries:**
  - prefix `[DLM JS]` (legacy `JavaScript Error:` lines still classified as JavaScript)
  - query strings stripped from page URLs
  - per-page and rate-limit caps
- **Parser:** non-UTC timestamps always split (no toggle); a leading fragment becomes its own entry; log text escaped; the `<hr />` stack-frame split only on fatals; link URLs encoded, with `rel="noopener noreferrer"`.
- **Log file:** name `{host}_{32hex}_debug.log` at 0640, plus `.htaccess`, `web.config` and the `dlm_version` option.
- **Admin AJAX:** POST only, with per-action nonces and JSON error codes.
- **Trimmer:** the trim notice timestamp is UTC.
- **Deactivation:** keeps a user-set `DISALLOW_FILE_EDIT=true`; settings are kept; `uninstall.php` is new.
- **UI:** the non-UTC toggle is removed; the display path is ABSPATH-relative.

## Step 3: Execution order
1. Steps 0–1 (local edits, S0).
2. **Run A:**
   1. Install 2.5.4.
   2. Run R1–R14 and R16 setup, then R15, saving to `results/A/`.
   3. Restore S0.
3. **Run B:**
   1. Install the working copy, which also exercises R16.
   2. Run R1–R15, saving to `results/B/`.
   3. Restore S0 data, keeping B installed and migrated.
4. `python3 tests/regression/diff.py results/A results/B`: fail on any non-allowlisted difference or any B-only failure.
5. Fix any regressions on `develop`, redeploy B, and re-run the affected scenarios.

## Files to add
- `tests/regression/`:
  - `README.md` (how to run)
  - `browser-checklist.md` (the Chrome steps for R1, R2, R4–R11, R16, R17)
  - `lib/` (snapshot, assertions, fingerprint)
  - `scenarios/r03-parser.php`, `r07-import.php`, `r12-widget.php`, `r13-caps.php`, `r14-trim.php`, `r15-lifecycle.php` …
  - `fixtures/*.log`: PHP fatal with stack trace, warnings, notices, deprecated, database, JSON dump, legacy JS, non-UTC, leading fragment, markup
  - `run-snippet.py`, `diff.py`, `intended-differences.json`
- `.gitignore`: `tests/regression/results/`.
- `.gitattributes` as in Step 0.
- **Reused from earlier work:** the scratch `dlm-tests.php` / `dlm-remote-tests.php` patterns, `Debug_Log::get_processed_entries_array()`, `get_log_file_path()`, `get_log_directory()`, `Log_Trimmer::trim_log_file()`, and the `WP_Config_Transformer` subclass trick for config copies.

## Risks and permissions
- These steps run PHP on the dev site that rewrites `wp-config.php`, the log, options and the installed plugin version. Auto mode blocked this earlier; approving this plan authorises it, though a permission rule for the wpplugins-build conductor may still be needed.
- Run A briefly reinstates 2.5.4 with its old, publicly downloadable log name, as before this morning.
- ASE maintenance mode stays on. Anonymous tests use the excluded `/about/` URL, and its bypass key is never used or echoed.
- Clear Log has no confirmation dialog in either version, so clicks are deliberate and the log is restored from S0.

## Verification
- `diff.py` exits 0 and the report lists all 18 scenarios passing for B, with only allowlisted A/B differences.
- After the final restore, the md5 hashes of the S0 data files and options match, except the intended B migration (new log name, WP_DEBUG_LOG, `dlm_version`).
- The `.cursor` plan todos are updated, with a summary of failures and fixes posted in chat.

## Results (2026-12-15)
- `r03-parser diff`: 44/0. 11 sources; every entry pairs exactly after two normalisers (core-file label, legacy JS type) or matches a source-scoped rule (fixture-02 full fatal message, fixture-05 dumps, fixture-08 leading fragment, 3 disk-full lines in the real log).
- `z-diff`: 2/0. 28 results compared, 0 unexpected differences, 0 B-side failures; 36 documented rules matched. B-only results all pass (r03 diff, r15 uninstall, r16, r18 pre, r19 x4).
- Plugin Check: 65 → 36 items (25 → 21 errors); no new code families apart from intended direct file calls and the rc stable tag.
- Performance: median TTFB 2103 → 2075 ms, real-log parse 2.71 → 1.02 s.

### Regressions found and fixed on develop
1. Trimmer read the whole log into memory (OOM at 512M on a 384 MB cap): streamed.
2. Stray-log merge could delete a file PHP was still writing (recreated 0644): 60 s quiet window, list of strays.
3. 2.5.4 leftovers (constants kept, options deleted): WP_DEBUG_LOG kept naming an untracked 0644 log and status showed disabled. Repoint, adopt the orphan, reconcile status.
4. Fix 3 made 2.6 rewrite wp-config.php when run against foreign options (Plugin Check runtime tables, a database-only restore). Orphan adoption now only takes pre-2.6 names. r19 `foreign-options` reproduces it (failed before, passes after); a real Plugin Check run left wp-config.php unchanged.
5. Classifier: a message starting with a known prefix keeps that type (a database error quoting "PHP Notice" was typed as a notice).
6. New global names prefixed (`debug_log_manager_uninstall*`, `debug_log_manager_js_error_log_client_ip`).


## Alternate Changelog Descriptions

Three alternatives for the 2.6.0 changelog, covering the fixes and behaviour changes found or confirmed by this regression pass. They complement the security entry in `security_audit_remediation_plan_c35ee8da.plan.md` and can follow it in the same release.

### Option A: Short changelog entry

* Fixed: Upgrading from 2.5.4 or earlier now cleans up the debug constants and log files older versions left behind, auto-trimming no longer runs out of memory on large logs, and the log viewer shows the correct WordPress core file path, working source links for `file.php:123` locations, full fatal error messages and intact `print_r()` dumps. Log parsing is about 2.5 times faster, and settings toggles respond immediately.

### Option B: Plain-language, for site owners

* Fixed: If you deactivated and reactivated Debug Log Manager in an earlier version, PHP could keep writing errors to an old log file that the plugin no longer tracked or protected, while the page showed logging as disabled. Updating to 2.6.0 now points logging back at the protected log, merges the old file into it and shows the real logging status.
* Fixed: Automatic trimming of a very large debug log could stop with an out-of-memory error. The log is now trimmed piece by piece.
* Fixed: The log viewer labelled every WordPress core file as `/wp-admin/`, built broken editor links for locations written as `file.php:123`, cut some fatal error messages short and split `print_r()` output into separate entries. Errors are also typed more accurately: a database error that quotes another error's text keeps the Database type.
* Changed: Enabling logging now adds an existing debug.log to the Debug Log Manager log instead of replacing it, and also imports a custom `WP_DEBUG_LOG` path. Deactivating the plugin keeps your settings; deleting it removes them.
* Improved: The log page parses large logs about 2.5 times faster, and switching settings no longer re-reads the whole log.

### Option C: Technical, for release notes and the commit body

* Fixes and behaviour changes verified by a differential regression run against 2.5.4 (dev site, real 36 MB log plus fixtures):
  * **Upgrade from 2.5.4 leftovers:** 2.5.4 kept `WP_DEBUG`/`WP_DEBUG_LOG` in `wp-config.php` on deactivation but deleted its options, so reactivation created a new log while PHP kept writing to an untracked file at 0644. `run_upgrade()` now repoints `WP_DEBUG_LOG` to the live log when it names the migrated file or a pre-2.6 log in the log directory, sets the old files to 0640 and queues them (`dlm_stray_log_path`, a list) for `dlm_merge_stray_log`, and reports logging as enabled when `wp-config.php` shows it is.
  * **Foreign options guard:** a log with a current-format name in `wp-config.php` that the stored options do not match is left alone, so running against options that are not the site's own (a database-only restore, Plugin Check's runtime tables) never rewrites the shared `wp-config.php`.
  * **Stray-log merge:** files written to in the last 60 s are skipped and retried after 5 minutes, so a request still holding the old `wp-config.php` cannot recreate a deleted file at 0644. Deactivation forces the merge and clears the event.
  * **Trimmer:** `trim_log_file()` streams the log and cuts at an entry boundary found in the file, instead of reading it into memory (2.5.4 died at a 512 MB memory limit with a 384 MB cap).
  * **Parser display:** core file labels use the real directory (2.5.4 replaced `wp-includes` with `wp-admin`); `file.php:N` locations get a working editor link; fatal messages are no longer cut at the first ` in /path`; `print_r()` dumps and `[WORD]` text are no longer split or stripped; text before the first timestamp becomes its own entry. Parsing the real log took 1.02 s (2.5.4: 2.71 s).
  * **Classification:** a known prefix at the start of a message decides its type before any substring match.
  * **Import on enable:** an existing log is appended to the DLM log, and a quoted custom `WP_DEBUG_LOG` path is now imported (2.5.4 compared the quoted value and never matched).
  * **Naming:** new global functions and the new client-IP filter use the `debug_log_manager_` prefix (`debug_log_manager_js_error_log_client_ip`); `dlm_js_error_log_skip_origin_check` keeps its released name.
