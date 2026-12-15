# Feature regression suite (differential)

Proves that every feature of the previous release still works in the new one,
and that every behaviour change is intended. The same scenarios run on a test
site twice — **run A** with the previous release (2.5.4) and **run B** with the
new code — and `z-diff` compares the results against
`intended-differences.json`. Not shipped: `/tests` is `export-ignore`d.

The suite changes site state (wp-config.php, the log, options, the installed
plugin version). Only run it on a test site, and only after taking snapshot S0.

## Layout

| Path | What |
|---|---|
| `run.php` | Entry point, `require`d from a conductor snippet |
| `lib/` | Assertions, fingerprints, snapshot / restore |
| `scenarios/s00-baseline.php` | One-off: turn a site already upgraded to 2.6 back into a 2.5.4 baseline |
| `scenarios/s01-snapshot.php` | `take`, `restore`, `verify`, `state` for snapshot S0 |
| `scenarios/r03-parser.php` | `parse` (each run), `diff` (after both) — parser differential on the frozen real log + `fixtures/` |
| `scenarios/r07-import.php` | `seed-default`, `seed-custom`, `check`, `cleanup` — import of an existing debug log on enable |
| `scenarios/r12-r13-surfaces.php` | Menu, action link, admin bar icon, dashboard widget per role |
| `scenarios/r14-trim.php` | Trimmer through the cron hook, on an oversized copy |
| `scenarios/r15-lifecycle.php` | `deactivate`, `activate`, `uninstall` (B only) |
| `scenarios/r18-health.php` | PHP errors from DLM files since `DLMR_SINCE` |
| `scenarios/r19-legacy-leftovers.php` | B only: `deactivated`, `reactivated`, `inactive` (upgrades from the states 2.5.4 leaves behind) and `foreign-options` (2.6 running against options that are not the site's, as in Plugin Check's runtime tables, must not touch wp-config.php) |
| `scenarios/x-state.php` | `state` / `log-line` between UI steps |
| `scenarios/x-record.php` | Store a browser/curl fingerprint (`DLMR_PAYLOAD`, base64 JSON) |
| `scenarios/z-diff.php` | Compare run A with run B |
| `browser/` | Probes pasted into the browser tool |
| `browser-checklist.md` | The UI steps, in order |

## Setup on the test site (MCP Toolkit)

1. `python3 tests/regression/bundle.py` → `results/dlmr-harness.zip.b64`.
2. Upload it with `mcp-toolkit/node-content-save`, `content_encoding: base64`,
   path `wp-content/uploads/dlmr-harness.zip`. (Not the MCP sandbox: its loader
   runs the PHP files placed there.)
3. Unpack with `mcp-toolkit/conductor`:

   ```php
   $zip = WP_CONTENT_DIR . '/uploads/dlmr-harness.zip';
   $to  = '/tmp/dlm-regression/harness';
   if ( ! is_dir( $to ) ) { mkdir( $to, 0700, true ); }
   $z = new ZipArchive(); $z->open( $zip ); $z->extractTo( $to ); $z->close();
   unlink( $zip );
   return glob( $to . '/*' );
   ```

## Running a scenario

```php
define( 'DLMR_RUN', 'A' );                 // A = previous release, B = new code
define( 'DLMR_SCENARIO', 's01-snapshot' );
define( 'DLMR_STEP', 'state' );            // scenario specific
return require '/tmp/dlm-regression/harness/run.php';
```

Results are written to `/tmp/dlm-regression/results/<run>/` (0600) and returned.

## Order

1. Install the previous release. If the site was already upgraded, run
   `s00-baseline` (`plan`, then `apply`, with `DLMR_PREDEPLOY_CONFIG` set to the
   pre-upgrade wp-config.php copy).
2. `s01-snapshot` `take`.
3. Run A: `browser-checklist.md` from the top, with `DLMR_RUN` = `A`.
4. `s01-snapshot` `restore`, install the new code, run B the same way.
5. `r03-parser` `diff`, then `z-diff`. Both must pass: every A/B difference is
   either a passing check or matched by a documented rule in
   `intended-differences.json` (`state` for results, `parser` and
   `parser_normalize` for log entries, count rules with `max_count_delta`).
6. `s01-snapshot` `restore` (the new code then migrates S0 on its next request).

Log file names in results are reduced to their kind (`LIVE_LOG(random32)`,
`OTHER_LOG(legacy-digits)`, …): random log names never reach the results.

The restore deletes the live log while requests that read the previous
wp-config.php may still be running; PHP then recreates that file (0644, under
1 KB). That is a harness artifact (`restore-race-file`): merge it into the live
log and delete it once it is 30 s old.
