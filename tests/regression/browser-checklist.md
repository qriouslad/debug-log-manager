# Run checklist (one run = A or B)

`C(x, step)` = conductor call of scenario `x` with that step; `REC(label)` =
`x-record` with the browser result. Record `DLMR_SINCE` (UTC) at the start.
Run every step with logging **enabled** at the start (S0 state).

Before step 5, make sure the browser runs the installed version's JS: both
builds may have been served under the same `?ver=`. Compare
`fetch(src, {cache: 'force-cache'})` with `fetch(src, {cache: 'reload'})` for
every DLM asset on the page (the `reload` fetch also refreshes the cache).

| # | Step | How |
|---|---|---|
| 1 | State at start | `C(x-state, state)` label `start` |
| 2 | R3 parser | `C(r03-parser, parse)` |
| 3 | R12/R13 surfaces, logging on | `C(r12-r13-surfaces)` label `on` |
| 4 | R14 trimmer | `C(r14-trim)` |
| 5 | R1/R2 main page | Load Tools → Debug Log Manager, run `browser/probe-main-page.js`, `REC(r01-r02-main-page)`. Read console errors. |
| 6 | R4 source links | Open one plugin-editor and one theme-editor link from the table: the right file is selected. Core link: GitHub URL for the site's WP version with `#L<line>`. `REC(r04-links)` |
| 7 | R5 editor view mode | plugin-editor.php and theme-editor.php: "View …" banner, Save hidden; **Enable Editing** → "Edit …", Save visible. `REC(r05-editor)` |
| 8 | R8 auto-refresh | Toggle on → `C(x-state, log-line)` label `autorefresh` → marker row appears within ~6 s without reload → toggle off → reload keeps it off. `REC(r08-autorefresh)` |
| 9 | R9 JS logging | Toggle off → throw in wp-admin and on the frontend: no request, no entry. Toggle on → one entry each. Anonymous: fetch `/about/`, POST the error with the page's nonce + Origin. `REC(r09-js-logging)` |
| 10 | R6 toggle logging off | Click the switch. `C(x-state, state)` label `logging-off`; admin bar icon gone (`C(r12-r13-surfaces)` label `off`) |
| 11 | R10 disable file editor | Click **Disable** in the section shown while logging is off. `C(x-state, state)` label `editor-disabled`. `REC(r10-file-editor)` |
| 11b | R18 health (before the log is overwritten or cleared) | `C(r18-health)` label `pre` with `DLMR_SINCE` |
| 12 | R7 import (default) | `C(r07-import, seed-default)` → enable logging in the UI → `C(r07-import, check)` label… → disable logging |
| 13 | R7 import (custom) | `C(r07-import, seed-custom)` → enable → `C(r07-import, check)` → `C(r07-import, cleanup)` |
| 14 | R6 SCRIPT_DEBUG | Toggle "Do not modify SCRIPT_DEBUG" on, disable + enable logging, `C(x-state)` label `script-debug-off`; toggle back |
| 15 | R11 Clear Log | Click **Clear Log**: table empty, size 0, toast. `C(x-state)` label `cleared` |
| 16 | R15 lifecycle | `C(r15-lifecycle, deactivate)`, `C(r15-lifecycle, activate)`; B only: `C(s01-snapshot, restore)`, deactivate, `uninstall`, then restore + activate |
| 17 | R17 performance | Navigation timing of the DLM page (3 loads, median) + timed `get_latest_entries`. `REC(r17-performance)` |
| 18 | R18 health | `C(r18-health)` with `DLMR_SINCE`; note wp-config.php's md5 and mtime, run Plugin Check (AI off), `REC(r18-plugin-check)`, then check wp-config.php is unchanged (Plugin Check's runtime checks load every active plugin against temporary tables). |
| 18b | R19 legacy leftovers (B only) | `C(r19-legacy-leftovers, deactivated)`, `reactivated`, `inactive`, `foreign-options`. Each step starts from S0. |
| 19 | Restore | `C(s01-snapshot, restore)`. After the next page load (the 2.6 upgrade), wait 30 s and merge any 0644 log the restore race recreated into the live log, then delete it. |

R16 (upgrade with a warm browser cache) happens at the start of run B: the
DLM page from run A is still cached; after installing B, use the switches
without a hard reload.
