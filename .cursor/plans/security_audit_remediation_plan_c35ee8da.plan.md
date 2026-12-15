---
name: Security Audit Remediation Plan
overview: Comprehensive security audit remediation plan for Debug Log Manager (v2.5.4) addressing High, Medium, and Low severity findings across log parsing, rate limiting, Multisite access control, file path confinement, admin AJAX security, wp-config.php handling, and output/file hardening.
todos:
  - id: parser-log-injection-dos
    content: "Harden log parser in classes/class-debug-log.php and classes/class-log-trimmer.php (line-start timestamp splitting, fix [DLM JS] classification regression, anchored timezone parsing, O(1) deduplication, stack-trace-only # breaks)"
    status: completed
  - id: harden-log-js-errors
    content: Harden log_js_errors() and sanitize_log_field() in classes/class-debug-log.php (POST-only, 16KB body cap, IP-only + global rate limiting, scalar field validation, Origin/Referer for all non-admins, multi-pass tag stripping)
    status: completed
  - id: access-control-multisite
    content: Fix access control in bootstrap.php and classes/class-debug-log.php (Multisite manage_network_options capability helper, replace role checks, fix is_dlm() substring bypass, guard admin_scripts and create_main_page)
    status: completed
  - id: log-storage-path-confinement
    content: Harden log directory/file handling across classes/class-activation.php, classes/class-debug-log.php, classes/class-log-trimmer.php, and bootstrap.php (.htaccess/web.config, CSPRNG log & temp filenames, path confinement, symlink/size checks on migration)
    status: completed
  - id: admin-ajax-post-json
    content: Migrate all 8 admin AJAX handlers and assets/js/admin.js to POST-only with action-scoped nonces and wp_send_json_success()/wp_send_json_error()
    status: completed
  - id: wp-config-and-deactivation
    content: Harden classes/class-wp-config-transformer.php (preg_replace_callback backslash fix, identifier validation, false on undetectable path, remove print_r, try/catch in callers) and clean up DLM-managed constants in classes/class-deactivation.php
    status: completed
  - id: guards-autoloader-escaping
    content: Add ABSPATH direct-access guards to all PHP files, tighten dlm_autoloader() classmap in debug-log-manager.php, and fix residual escaping, URL encoding, rel=noopener noreferrer, and malformed span tags
    status: completed
  - id: verify-all-fixes
    content: Verify all fixes via php -l, CLI security regression suite, and WordPress admin/frontend checks
    status: completed
isProject: false
---

# Debug Log Manager Security Audit and Remediation Plan

## Scope and Decisions

This plan covers all security vulnerabilities and hardening gaps identified in the full codebase audit of Debug Log Manager v2.5.4 across [debug-log-manager.php](debug-log-manager.php), [bootstrap.php](bootstrap.php), [classes/](classes/), and [assets/js/](assets/js/).

- **Confirmed product decisions:**
  - Keep the current `DISALLOW_FILE_EDIT` toggle behavior unchanged (still harden `WP_Config_Transformer` error handling and validation around it).
  - Disable DLM-managed `wp-config.php` debug constants on plugin deactivation when Error Logging is enabled so logging does not run unbounded without the trimmer cron.
  - Keep `wp_ajax_nopriv_log_js_errors` for anonymous frontend JS error logging (per prior decision), while closing the discovered parser, rate-limit, DoS, and input-validation bypasses.
  - Keep current gitflow workflow on the `develop` branch.

## High-Level Attack Surface and Remediation Map

```mermaid
flowchart TD
    subgraph publicSurface [Public and Unauthenticated Surface]
        PublicJS["public.js window.onerror"] -->|"POST JSON"| LogJsAjax["log_js_errors()"]
        LogJsAjax -->|"1. Method + 16KB cap + IP/Global rate limit"| Sanitize["sanitize_log_field()"]
        Sanitize -->|"2. Scalar check + Origin/Referer + multi-pass strip"| LogFile["uploads/debug-log-manager/random_debug.log"]
        HttpClient["Direct HTTP Request"] -->|"Blocked by .htaccess / web.config / index.php"| LogFile
    end

    subgraph adminSurface [Admin and Multisite Surface]
        AdminUser["Admin / Super Admin"] -->|"Strict screen + capability check"| AdminPage["Tools -> Debug Log Manager"]
        AdminPage -->|"POST + scoped nonces + wp_send_json"| AdminAjax["8 Admin AJAX Handlers"]
        AdminAjax -->|"Path confinement check"| LogFile
        AdminAjax -->|"preg_replace_callback + try/catch"| WpConfig["wp-config.php"]
        LogFile -->|"Line-start timestamp split + O(1) dedupe + escape"| Parser["get_processed_entries()"]
    end
```

---

## Findings and Concrete Fixes

### 1. Fix CVE-2026-9016 Log Injection Regression and Entry-Splitting Bypass (High)

**Files:** [classes/class-debug-log.php](classes/class-debug-log.php), [classes/class-log-trimmer.php](classes/class-log-trimmer.php)

- **Root causes:**
  - Line 506 `preg_replace( "/\\[([a-zA-Z\\s\\-]+)\\]/", '$1', $log )` strips the square brackets from `[DLM JS]`, turning it into `DLM JS`. Line 1578 (`strpos( $error, '[DLM JS]' )`) never matches, so JS errors fall through and can be misclassified as `PHP Fatal`, `PHP Warning`, `Database`, or `Other`.
  - Line 525 `explode( "[", $log )` splits on any `[` character. Because `sanitize_log_field()` allows `[` and `]`, an unauthenticated visitor can embed a fake timestamp prefix inside a JS error field and forge standalone entries with arbitrary timestamps and error types.
  - Lines 1382-1386 run `str_replace( 'UTC]', 'UTC]@@@', $line )` across the entire line (and rebuild a 420-item timezone array inside the `foreach` loop), allowing a timezone string inside a message to truncate the entry and causing severe CPU amplification.
  - Lines 1684-1696 run `array_search( ..., array_column( $errors_master_list, 'details' ) )` twice per entry (quadratic time complexity), enabling a log flood to time out `/wp-admin/` via the Dashboard widget.

- **Fixes:**
  - In `get_processed_entries()` ([classes/class-debug-log.php](classes/class-debug-log.php)):
    - Replace `explode( "[", $log )`, the line-506 bracket-stripper, the `^\` / `^"` / `:^` / `^internal function^` placeholder hacks, and the 420-item per-line timezone arrays with a **line-start timestamp boundary split**:
      - When `process_non_utc_timezones` is `'enabled'`, split on `/\r?\n(?=\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]\r\n]+\])/` and parse each entry with `^\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [^\]\r\n]+)\]\s*(.*)$/s`.
      - When `'disabled'`, restrict the timestamp timezone pattern to `UTC`.
    - Because `sanitize_log_field()` strips `\r`, `\n`, control characters, and Unicode line separators, browser-submitted fields can never start a new line or forge a timestamp boundary.
    - Check JS classification at the **start** of the message body (`0 === strpos( $error, self::JS_LOG_PREFIX )` or `0 === strpos( $error, 'JavaScript Error: ' )`) before PHP/DB checks; keep a legacy fallback for `0 === strpos( $error, 'DLM JS ' )` only if needed, or strip `[DLM JS] ` cleanly without stripping brackets globally.
    - Replace the `array_search( ..., array_column( ... ) )` loop with an O(1) hash map keyed by `md5( $trimmed_details )`, returning `array_values( $errors_master_list )`.
    - Hoist `get_plugins()` outside the per-line loop (lazy-loaded once, requiring `wp-admin/includes/plugin.php` if not loaded).
  - In `Log_Trimmer::find_entry_boundary_offset()` ([classes/class-log-trimmer.php](classes/class-log-trimmer.php)):
    - Anchor boundary detection to line starts (`/(?:^|\n)\[\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} /`) so log trimming cannot slice mid-line on a date string inside a message.

### 2. Harden `log_js_errors()` Against Rate-Limit Bypass, `wp_options` DoS, and Malformed Inputs (High)

**Files:** [classes/class-debug-log.php](classes/class-debug-log.php)

- **Root causes:**
  - `check_js_error_rate_limit()` (line 2255) hashes `REMOTE_ADDR . HTTP_USER_AGENT`. Rotating `User-Agent` bypasses the 30 req/60s cap and inserts two new transient rows into `wp_options` per unique `User-Agent`.
  - Line 2280 calls unbounded `file_get_contents( 'php://input' )` and `json_decode()` before checking request size, HTTP method, or rate limits.
  - Line 2298 skips `validate_request_origin()` whenever `is_user_logged_in()` is true (e.g., Subscriber accounts).
  - Line 2158 casts non-string JSON values via `(string) $value`; sending JSON arrays triggers PHP `Array to string conversion` warnings directly into `debug.log`.
  - Line 2172 runs the kses-tag regex once, allowing nested constructs to survive write-time stripping (though neutralized on render).

- **Fixes:**
  - Enforce `POST` (`'POST' !== strtoupper( $_SERVER['REQUEST_METHOD'] ?? '' )` -> `wp_die( '', '', 405 )`).
  - Bound body reads to 16 KB (`file_get_contents( 'php://input', false, null, 0, 16385 )`; reject if `strlen( $raw_body ) > 16384` with HTTP `413`).
  - Fix `check_js_error_rate_limit()`:
    - Key per-IP rate limit strictly on `md5( $ip )` (using `REMOTE_ADDR` only; remove `HTTP_USER_AGENT`).
    - Add a site-wide global rate limit transient (`dlm_js_log_global`, e.g., `JS_LOG_GLOBAL_RATE_LIMIT = 300` per 60s window) to cap total log writes and `wp_options` churn even across rotating IPs.
    - Store `array( 'count' => ..., 'expires' => ... )` so the window expiration does not slide indefinitely.
    - Run rate limit early (right after `is_js_error_logging_enabled()`, HTTP method check, and body-size check, before `json_decode()`).
  - Verify `is_string( $request['nonce'] )` before `wp_verify_nonce( $request['nonce'], DLM__SLUG )`.
  - Enforce `validate_request_origin()` on all non-admin requests (both logged-out and logged-in non-admin users), and require `Debug_Log_Manager::current_user_can_manage()` when `'wp-admin' === $request_type`.
  - Reject requests where `message`, `script`, `lineNo`, `columnNo`, or optional `pageUrl` is non-scalar (`! is_scalar( ... )`), preventing PHP array-to-string warnings.
  - In `sanitize_log_field()`: loop the kses-tag regex until stable (max 5 passes), guard every `preg_replace()` return with `is_string()`, and normalize `lineNo`/`columnNo` to digits when numeric.

### 3. Fix Multisite Privilege Escalation, `is_dlm()` Bypass, and Capability Checks (High / Medium)

**Files:** [bootstrap.php](bootstrap.php), [classes/class-debug-log.php](classes/class-debug-log.php)

- **Root causes:**
  - `manage_options` and `in_array( 'administrator', $roles )` allow Multisite subsite administrators to modify the shared network `wp-config.php` and view PHP/DB errors from all other subsites.
  - `is_dlm()` (line 147) uses `strpos( $_SERVER['REQUEST_URI'], 'tools.php?page=' . DLM__SLUG ) !== false`, so any logged-in Subscriber visiting `/wp-admin/profile.php?tools.php?page=debug-log-manager` triggers `admin_scripts()` without a capability check, exposing plugin config and a nonce (and writing `debug_log_manager_autorefresh` if unset).
  - `create_main_page()` has no in-callback capability check.

- **Fixes:**
  - Add centralized static helpers on `Debug_Log_Manager` in [bootstrap.php](bootstrap.php):
    - `get_required_capability()`: returns `is_multisite() ? 'manage_network_options' : 'manage_options'`.
    - `current_user_can_manage()`: returns `current_user_can( self::get_required_capability() )`.
  - Replace all `manage_options` and `in_array( 'administrator', ... )` checks in `register_admin_menu()`, `create_main_page()`, `admin_bar_icon()`, `add_dashboard_widget()`, `admin_scripts()`, `plugin_editor_scripts()`, `theme_editor_scripts()`, and all admin AJAX handlers + `wp-admin` branch of `log_js_errors()` with `get_required_capability()` / `current_user_can_manage()`.
  - Fix `is_dlm()`: check `is_admin() && isset( $pagenow ) && 'tools.php' === $pagenow && isset( $_GET['page'] ) && DLM__SLUG === sanitize_key( wp_unslash( $_GET['page'] ) )`.
  - Hook `admin_scripts( $hook_suffix )` directly via `admin_enqueue_scripts`, returning immediately unless `'tools_page_' . DLM__SLUG === $hook_suffix && self::current_user_can_manage()`.
  - Also guard `plugin_editor_scripts()` / `theme_editor_scripts()` with `is_admin()` and `current_user_can( 'edit_plugins' )` / `current_user_can( 'edit_themes' )`.

### 4. Harden Log Storage, Directory Access Rules, CSPRNG Filenames, Path Confinement, and Temp Files (High / Medium)

**Files:** [classes/class-activation.php](classes/class-activation.php), [classes/class-debug-log.php](classes/class-debug-log.php), [classes/class-log-trimmer.php](classes/class-log-trimmer.php), [bootstrap.php](bootstrap.php)

- **Root causes:**
  - `wp-content/uploads/debug-log-manager/` only creates `index.php` (no `.htaccess` or `web.config` to deny direct HTTP downloads).
  - `Activation::activate()` uses `$_SERVER['SERVER_NAME']` (unvalidated/untrusted) and `date( 'YmdHi' ) . rand( 12345678, 87654321 )` (weak PRNG).
  - `Log_Trimmer::trim_log_file()` writes the full log to a predictable public path (`dlm-trim-temp.log`).
  - `debug_log_manager_file_path` is passed directly to `file_put_contents()`, `fopen()`, `filesize()`, and `rename()` without confining it to `uploads/debug-log-manager/*.log`.
  - `toggle_debugging()` resolves symlinks with `unlink( realpath( WP_CONTENT_DIR . '/debug.log' ) )`, evaluates `(bool) 'false'` as `true`, and copies/deletes custom `WP_DEBUG_LOG` paths without validation or memory bounds.

- **Fixes:**
  - Create shared log-path security methods on `Debug_Log` (or a small dedicated `Log_Path` / helper on `Debug_Log` used by `Activation`, `Log_Trimmer`, `Debug_Log`, and `bootstrap.php`):
    - `get_log_directory()`: returns `wp_normalize_path( trailingslashit( wp_upload_dir()['basedir'] ) . 'debug-log-manager' )`.
    - `ensure_log_directory_protected()`: calls `wp_mkdir_p()`, creates `index.php`, `.htaccess` (Apache 2.4 `<IfModule mod_authz_core.c> Require all denied </IfModule>` + Apache 2.2 `Deny from all`), and IIS `web.config` denying direct access. Call this on activation AND defensively in `get_status()` / `toggle_debugging()` so upgraded sites receive protection automatically.
    - `generate_log_file_path()`: derives domain prefix from `wp_parse_url( home_url(), PHP_URL_HOST )` filtered with `preg_replace( '/[^a-zA-Z0-9]/', '', $host )` (fallback `'site'`), appends 32-char CSPRNG token via `bin2hex( random_bytes( 16 ) )` (with `wp_generate_password( 32, false, false )` fallback), ending in `_debug.log`.
    - `is_valid_log_file_path( $path )`: confirms `$path` is a non-empty string, has no `..` traversal, ends in `.log`, is not a symlink (`! is_link( $path )`), and its parent directory `realpath()` strictly matches `realpath( self::get_log_directory() )`.
  - Enforce `is_valid_log_file_path()` before every read, write, truncate, `filesize()`, and trim in `create_main_page()`, `toggle_debugging()`, `get_processed_entries()`, `clear_log()`, and `Log_Trimmer`. Set restrictive permissions (`@chmod( $path, 0640 )`) when creating log files.
  - In `Log_Trimmer::trim_log_file()` ([classes/class-log-trimmer.php](classes/class-log-trimmer.php)):
    - Use a CSPRNG hidden temp name `'.dlm-trim-' . bin2hex( random_bytes( 16 ) ) . '.tmp'`, write with `LOCK_EX`, `@chmod( $temp_path, 0640 )`, verify `! is_link( $path )`, and always unlink `$temp_path` on write or rename failure.
  - In `toggle_debugging()` ([classes/class-debug-log.php](classes/class-debug-log.php)):
    - Fix `(bool) 'false'` handling: check `'true' === strtolower( trim( $wp_debug_log_const ) )` vs `'false'`; do not copy/delete when `'false'`.
    - For default `WP_CONTENT_DIR . '/debug.log'` and custom `WP_DEBUG_LOG` string paths (unquoted cleanly): verify `! is_link()`, regular `.log` file inside `ABSPATH` or `WP_CONTENT_DIR`, copy bounded tail chunk via `Log_Trimmer::read_tail_chunk( $src, $log_trimmer->get_max_log_size_bytes() )` to prevent memory exhaustion, and use `wp_delete_file()` only after copy succeeds.
  - Replace `$_SERVER['DOCUMENT_ROOT']` stripping in [bootstrap.php](bootstrap.php) (line 246) and [classes/class-debug-log.php](classes/class-debug-log.php) (line 229) with `ABSPATH` stripping (and `is_file()` guard before `filesize()`).

### 5. Harden Admin AJAX Endpoints (POST-Only, Scoped Nonces, Proper JSON Responses) (Medium)

**Files:** [classes/class-debug-log.php](classes/class-debug-log.php), [bootstrap.php](bootstrap.php), [assets/js/admin.js](assets/js/admin.js)

- **Root causes:**
  - All 8 admin AJAX calls in `assets/js/admin.js` default to HTTP `GET`, leaking the single shared admin nonce (`dlm-app{user_id}`) in query strings, server logs, and browser history, and mutating server state on `GET`.
  - Handlers use `$_REQUEST['nonce']` without `isset()` or `wp_unslash()`, output raw `echo json_encode()` with `Content-Type: text/html` (leaving HTML-in-JSON rendered as HTML if navigated to directly), and leave `$data` undefined in `get_latest_entries()` on nonce failure.

- **Fixes:**
  - Add a shared `verify_admin_ajax_request( $nonce_action )` helper in [classes/class-debug-log.php](classes/class-debug-log.php) that:
    - Enforces HTTP `POST` (`wp_send_json_error( ..., 405 )`).
    - Checks `Debug_Log_Manager::current_user_can_manage()` (`wp_send_json_error( ..., 403 )`).
    - Verifies `$_POST['nonce']` via `isset( $_POST['nonce'] )` + `wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), $nonce_action )` (`wp_send_json_error( ..., 403 )`).
  - Pass per-action nonces in `dlmVars.nonces` from [bootstrap.php](bootstrap.php) (`toggleDebugging`, `toggleAutorefresh`, `getLatestEntries`, `clearLog`, `disableWpFileEditor`, `toggleJsErrorLogging`, `toggleScriptDebugMod`, `toggleProcessNonUtcTimezones`).
  - Return all 8 admin AJAX responses via `wp_send_json_success( $data )` / `wp_send_json_error()` (sets `Content-Type: application/json; charset=utf-8` and terminates cleanly).
  - Update [assets/js/admin.js](assets/js/admin.js) to send `method: 'POST'`, pass the matching action nonce from `dlmVars.nonces`, read `response.success` / `response.data`, and remove the `data.slice(0, -1)` + `JSON.parse()` workaround.

### 6. Harden `WP_Config_Transformer` and Deactivation Cleanup (Medium)

**Files:** [classes/class-wp-config-transformer.php](classes/class-wp-config-transformer.php), [classes/class-debug-log.php](classes/class-debug-log.php), [classes/class-deactivation.php](classes/class-deactivation.php)

- **Root causes:**
  - `WP_Config_Transformer::update()` (line 320) uses `preg_replace()` escaping only `$` and not `\`; backslashes in values collapse, breaking Windows paths or producing an unclosed string literal in `wp-config.php`.
  - `wpconfig_file( 'path' )` returns `'Undetectable.'` instead of `false`, which callers pass directly to `file_get_contents()` / `file_put_contents()`.
  - `add()` leaves `$anchor` undefined if neither `"Happy publishing"` nor `"Happy blogging"` is present.
  - Dead code `configs( 'print_r' )` dumps all `wp-config.php` constants (including `DB_PASSWORD` and salts).
  - `toggle_debugging()` updates the plugin option before `wp-config.php` writes succeed and has no `try/catch`.
  - `Deactivation::deactivate()` clears the `dlm_trim_debug_log` cron and deletes `debug_log_manager_file_path` while leaving `WP_DEBUG`, `WP_DEBUG_LOG`, `WP_DEBUG_DISPLAY`, `SCRIPT_DEBUG`, and `DISALLOW_FILE_EDIT` active in `wp-config.php`.

- **Fixes:**
  - In [classes/class-wp-config-transformer.php](classes/class-wp-config-transformer.php):
    - Replace `preg_replace()` string replacement in `update()` with `preg_replace_callback()` so `\` and `$` in values are never interpreted as backreferences, and validate `is_string( $contents )` before `save()`.
    - Validate `$name` (`/^[A-Za-z_][A-Za-z0-9_]*$/`) and `$type` (`'constant'` or `'variable'`) in `add()`, `update()`, `remove()`, and `normalize()`.
    - Return `false` (not `'Undetectable.'`) from `wpconfig_file( 'path' )` when not found; validate `is_string( $path ) && is_readable( $path )` / `is_writable( $path )` and throw clean `\Exception`s on failure.
    - Initialize `$anchor = ''` in `add()` and throw an `\Exception` if no placement anchor is found.
    - Remove the dead `configs( 'print_r' )` branch.
    - Escape `$location`, `$file`, and `$writeability` in `wpconfig_file( 'status' )` (and omit the full server path or use `esc_html( basename( $file ) )`).
  - In `toggle_debugging()` and `disable_wp_file_editor()` ([classes/class-debug-log.php](classes/class-debug-log.php)):
    - Wrap `wp-config.php` operations in `try/catch ( \Exception $e )`, perform `wp-config.php` writes **before** persisting the updated `debug_log_manager` status option, and return `wp_send_json_error()` on failure.
  - In [classes/class-deactivation.php](classes/class-deactivation.php):
    - Before deleting options, check if `debug_log_manager` status is `'enabled'`. If so, instantiate `WP_Config_Transformer` inside a `try/catch` and remove DLM-managed constants (`WP_DEBUG`, `WP_DEBUG_LOG`, `WP_DEBUG_DISPLAY`, `DISALLOW_FILE_EDIT`, and `SCRIPT_DEBUG` if `debug_log_manager_modify_script_debug` is `'enabled'`). Always proceed to clear options and `wp_clear_scheduled_hook( 'dlm_trim_debug_log' )`.

### 7. Direct-Access Guards, Autoloader Hardening, Output Escaping, and Client Hygiene (Low)

**Files:** [debug-log-manager.php](debug-log-manager.php), [bootstrap.php](bootstrap.php), [classes/class-activation.php](classes/class-activation.php), [classes/class-deactivation.php](classes/class-deactivation.php), [classes/class-debug-log.php](classes/class-debug-log.php), [classes/class-log-trimmer.php](classes/class-log-trimmer.php), [classes/class-wp-config-transformer.php](classes/class-wp-config-transformer.php), [assets/js/admin.js](assets/js/admin.js)

- Add `if ( ! defined( 'ABSPATH' ) ) { exit; }` to all 6 PHP files currently missing it (`bootstrap.php` and all 5 files in `classes/`).
- Replace `strpos( $class_name, $namespace )` in `dlm_autoloader()` ([debug-log-manager.php](debug-log-manager.php)) with an explicit static classmap array mapping the 5 `DLM\Classes\*` classes to their exact files.
- Output escaping & HTML hygiene in [classes/class-debug-log.php](classes/class-debug-log.php) and [bootstrap.php](bootstrap.php):
  - Extract a shared `format_entries_for_ajax( $errors_master_list )` helper and escape `$error['type']`, `$localized_timestamp`, and `_n()` text with `esc_html()`.
  - Fix the malformed `<span>` closing tag to `</span>` across all 4 table/AJAX row templates.
  - Escape `File` and `Line` labels with `esc_html__()`.
  - Parse file paths and line numbers safely before HTML escaping, build `theme-editor.php`, `plugin-editor.php`, and GitHub viewer URLs with `add_query_arg()` / `rawurlencode()` / `absint( $error_file_line )` / `esc_url()`, and escape display values (`$error_file_path_final`, `$error_file_line`) with `esc_html()`.
  - Restrict `#` -> `<hr />#` replacement in PHP Fatal entries to actual stack-trace frame prefixes (`/#(\d+)\s/` after `Stack trace:`) instead of replacing every `#` in the message.
  - Replace `esc_html( get_dashboard_url() )` (line 1956) and relative `tools.php?page=...` in `action_links()` with `esc_url( admin_url( 'tools.php?page=' . DLM__SLUG ) )`.
  - Add `rel="noopener noreferrer"` to all `target="_blank"` links in [classes/class-debug-log.php](classes/class-debug-log.php) and [bootstrap.php](bootstrap.php).
  - Escape localized toast strings in [bootstrap.php](bootstrap.php) with `esc_html__()` (since `jquery.toast` renders text via `.html()`), pass default arrays to `get_option( 'debug_log_manager', $default_value )` in `get_status()`, and declare explicit script dependencies (`array( 'jquery', 'dlm-jsticky', 'dlm-datatables', 'dlm-toast' )`) on `dlm-app`.
  - In [assets/js/admin.js](assets/js/admin.js), use `$('#dlm-log-file-size').text(dataObject.size)` instead of `.prepend()`, and handle `response.success === false` error states cleanly.
- **Follow-up note (not part of this patch unless requested):** Bundled [assets/js/datatables.min.js](assets/js/datatables.min.js) is v1.12.1 (2022); consider upgrading DataTables in a separate UI-tested release.

---

## Verification Plan

- **PHP syntax & static checks:** Run `php -l` on every modified PHP file and run Plugin Check (PCP) / PHPCS checks if available on the test site.
- **Automated PHP CLI security regression suite:** Verify in PHP CLI:
  - `[DLM JS]` log lines classify as `JavaScript` (not `Other` or `PHP Fatal`), even when message text contains `PHP Fatal error:` or `[15-Dec-2026 10:00:00 UTC] PHP Fatal error:`.
  - Legacy `JavaScript Error:` lines, multi-line PHP Fatal stack traces, non-UTC timezone entries, `[WARNING]` bracket prefixes, and `error_log( json_encode( [...] ) )` `<pre>` dumps still parse cleanly.
  - Entries containing `UTC]` mid-message are not truncated.
  - 10,000 distinct log lines parse in milliseconds (no quadratic hang).
  - `sanitize_log_field()` handles nested `< < a >a ...>` constructs and rejects non-scalar inputs without emitting PHP warnings.
  - `WP_Config_Transformer::update()` preserves Windows backslashes and trailing backslashes without syntax breakout.
  - `is_valid_log_file_path()` rejects `..`, `.php`, paths outside `uploads/debug-log-manager/`, and symlinks.
- **WordPress end-to-end tests:**
  - Verify `.htaccess`, `web.config`, and `index.php` are created in `wp-content/uploads/debug-log-manager/` and new log files use 32-char CSPRNG names.
  - Verify `Log_Trimmer::trim_log_file()` never creates `dlm-trim-temp.log`.
  - Verify all 8 admin AJAX actions reject `GET` (405), missing/wrong nonces (403), and non-admin users (403), return `application/json`, and work cleanly in the Tools -> Debug Log Manager UI.
  - Verify `is_dlm()` returns `false` on `/wp-admin/profile.php?tools.php?page=debug-log-manager` and no scripts/nonces load for Subscribers.
  - Verify `log_js_errors` rejects `GET` (405), oversized bodies > 16 KB (413), non-scalar fields, and rotating `User-Agent` floods from the same IP (429 after 30 requests, only 1 per-IP transient key in `wp_options`).
  - Verify deactivating the plugin while Error Logging is enabled cleanly removes DLM-managed constants from `wp-config.php`.

---

## Alternate Changelog Descriptions

### Option A: Short changelog entry

* Security: Comprehensive security hardening release. Fixed a `[DLM JS]` log-classification regression and entry-splitting bypass in the log parser, tightened `log_js_errors` rate limiting and payload validation, restricted Multisite access to Super Admins, added `.htaccess` and `web.config` protection with CSPRNG filenames and path confinement for log files, switched admin AJAX calls to `POST` with scoped nonces and JSON responses, hardened `wp-config.php` updates and deactivation cleanup, and added direct-access guards and output escaping across the plugin.

### Option B: Plain-language, for site owners

* Security: Hardened Debug Log Manager across log storage, error reporting, and admin controls. Debug log files now use stronger random filenames, block direct web downloads on Apache and IIS via `.htaccess` and `web.config`, and use random temporary filenames while auto-trimming. Fixed issues where specially crafted frontend JavaScript error reports could bypass rate limits, spoof PHP error entries, or slow down the admin dashboard. Restricted access on WordPress Multisite networks to Super Admins, switched admin actions to secure POST requests with per-action nonces, hardened `wp-config.php` editing, and ensured DLM debug constants are cleanly removed from `wp-config.php` if the plugin is deactivated while logging is still on.

### Option C: Technical, for release notes and advisories

* Security: Comprehensive audit remediation across log parsing, AJAX endpoints, access control, and file operations:
  * **Log parser & CVE-2026-9016 hardening:** Replaced `[`-based log splitting and global bracket stripping (which stripped brackets from `[DLM JS]` and broke JS classification) with line-start timestamp splitting, anchored timezone parsing, and O(1) hash-based deduplication.
  * **Public `log_js_errors` hardening:** Enforced `POST`, capped request bodies at 16 KB, removed `HTTP_USER_AGENT` from the rate-limit transient key (preventing rate-limit bypass and `wp_options` transient flooding), added a site-wide rate cap, enforced Origin/Referer validation for all non-admin requests, rejected non-scalar JSON values, and looped tag stripping.
  * **Access control & Multisite:** Restricted UI and AJAX access to `manage_network_options` on Multisite (replacing role-name checks), fixed `is_dlm()` `REQUEST_URI` substring bypass, and added explicit capability checks on callbacks and script enqueues.
  * **Log storage & path confinement:** Added `.htaccess` and `web.config` rules, 128-bit CSPRNG log and trim-temp filenames, `home_url()` host derivation, strict `uploads/debug-log-manager/*.log` path confinement, symlink checks, and bounded copying when migrating existing `debug.log` files.
  * **Admin AJAX & `wp-config.php`:** Migrated all 8 admin AJAX handlers to `POST`-only with action-scoped nonces and `wp_send_json_*()`, fixed `WP_Config_Transformer::update()` backslash handling via `preg_replace_callback()`, removed dead `configs('print_r')`, added `try/catch` around config writes, and disabled DLM-managed debug constants on deactivation.
  * **General hardening:** Added `ABSPATH` direct-access guards to all PHP files, switched `dlm_autoloader()` to an explicit classmap, and tightened URL/HTML escaping and `rel="noopener noreferrer"` attributes.
