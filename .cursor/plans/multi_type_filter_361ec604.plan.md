---
name: Multi-select error type filter
overview: Replace the single error type dropdown with a checkbox list so any set of types (e.g. PHP Notice + PHP Deprecated) can be hidden in the log viewer, saved per user in user meta. Viewer only; debug.log is unchanged.
todos:
  - id: types-helpers
    content: Add get_error_types() and get_hidden_error_types() + HIDDEN_TYPES_META to class-debug-log.php
    status: completed
  - id: filter-markup
    content: Replace the <select> in get_entries_datatable() with a toggle button + checkbox panel (Show all / Hide all / Only)
    status: completed
  - id: ajax-save
    content: Add save_error_type_filter() AJAX handler, register it in bootstrap.php, add nonce + strings to dlmVars
    status: completed
  - id: js-filter
    content: Extend dlmRequest with extra data; exact-label ext.search over hidden set; panel open/close; debounced save
    status: completed
  - id: css
    content: Style the filter wrapper, button and dropdown panel in admin.css
    status: completed
  - id: uninstall
    content: Delete dlm_hidden_error_types user meta in uninstall.php
    status: completed
  - id: probe
    content: Update tests/regression/browser/probe-main-page.js to support both select and checkbox UIs
    status: completed
  - id: verify
    content: php -l, manual browser checks (hide Notice+Deprecated, reload, auto-refresh, per-user), run probe
    status: in_progress
isProject: false
---

# Multi-select error type filter (show/hide each type)

## Context
The log viewer's type filter is a single `<select>` ("All Types" or one type). Users want to hide some types (e.g. PHP Notice + PHP Deprecated) while seeing all others. Decided with user:
- **Viewer only**: nothing changes in what PHP writes to debug.log.
- **Saved per user** in user meta, so the choice survives reloads and devices.

## Approach

### 1. Single source of type keys/labels — `classes/class-debug-log.php`
- Add `public static function get_error_types()` returning `key => translated label` for: fatal, warning, notice, deprecated, parse, exception, database, js, other (labels identical to those in `classify_message()` ~L1490–1507).
- Add `const HIDDEN_TYPES_META = 'dlm_hidden_error_types';` and `public static function get_hidden_error_types()` → `get_user_meta( get_current_user_id(), …, true )`, intersected with known keys (empty array by default = all shown). Store **hidden** keys so any future type shows by default; store **keys** not labels so a locale change does not break it.

### 2. Replace the `<select>` in `get_entries_datatable()` (~L1952–1965)
- Wrapper `<div id="errorTypeFilter" class="dlm-error-type-filter">` holding:
  - `<button type="button" class="button dlm-type-filter-toggle" aria-expanded="false" aria-controls="dlm-type-filter-panel">` with a label span ("All Types" / "7 of 9 Types").
  - Panel `#dlm-type-filter-panel` (hidden): "Show all" / "Hide all" links, then one row per type: `<label><input type="checkbox" value="{key}" data-label="{label}" checked?> {label}</label>` plus a small "Only" link (keeps the old "pick one type" workflow).
- Checked state rendered server-side from `get_hidden_error_types()` so the first draw is already filtered (no flash).

### 3. AJAX save — `classes/class-debug-log.php` + `bootstrap.php`
- New `public function save_error_type_filter()`: `verify_admin_ajax_request( 'dlm_save_error_type_filter' )`; read `$_POST['hidden']` (array, `wp_unslash` + `sanitize_key`), `array_intersect` with `array_keys( get_error_types() )`; empty → `delete_user_meta`, else `update_user_meta`; `wp_send_json_success()`.
- Register `add_action( 'wp_ajax_save_error_type_filter', … )` next to the others (bootstrap.php ~L123–132).
- `wp_localize_script` (bootstrap.php ~L488): add nonce `saveErrorTypeFilter`, plus `typeFilter` strings: `allTypes`, `someTypes` ("%1$s of %2$s Types"), `noTypes`.

### 4. JS — `assets/js/admin.js`
- `dlmRequest( action, nonceKey, extraData )`: merge optional `extraData` into `data`.
- Replace the `ext.search` callback (~L338–347): build a `Set` of hidden labels from unchecked boxes' `data-label`; row passes when `! hidden.has( data[errorTypeIndex].trim() )` (exact match instead of the current `includes`).
- On checkbox change / Show all / Hide all / Only: update the button label, `debugLogTable.draw()`, and debounce (≈400 ms) a `dlmRequest( 'save_error_type_filter', 'saveErrorTypeFilter', { hidden: [...] } )`; on failure call `dlmShowError`.
- Toggle the panel on button click; close on outside click and Escape; keep `aria-expanded` in sync.
- Still append `#errorTypeFilter` into `#debug-log_filter` (existing L327). Auto-refresh keeps working because `getLatestEntries()` redraws through the same search hook.

### 5. CSS — `assets/css/admin.css` (~L295)
- Replace `select.dlm-error-type-filter` rule with styles for the wrapper (`position: relative; display: inline-block; margin-left: 6px`), button (min-height 40px, match the current look), and an absolutely positioned panel (white, border, shadow, z-index above the table, one checkbox per line, "Only" link shown on row hover/focus).

### 6. Uninstall — `uninstall.php`
- After the options cleanup, once (user meta is network-wide): `delete_metadata( 'user', 0, 'dlm_hidden_error_types', '', true );`.

### 7. Regression probe — `tests/regression/browser/probe-main-page.js` (~L59–74)
- Support both UIs: if `#errorTypeFilter` is a `<select>` keep the current path (2.5.4 baseline); else for each checkbox use "Only", check every visible row's type equals its label, then "Show all" and confirm the row count is back to total. Record results keyed by label so A/B output lines up; add an `intended-differences.json` rule if `type_filter_options` differs in shape.

## Out of scope
The dashboard widget (latest 5 entries) stays unfiltered.

## Verification
1. `php -l` on changed PHP files.
2. On a local WP site with DLM active and a log that has Notice/Deprecated entries: uncheck PHP Notice + PHP Deprecated, and only the other types stay visible. The info line shows "(filtered from N total entries)".
3. Reload the page: the selection is kept. Log in as a second admin: they see all types.
4. Turn on auto-refresh, add a notice to the log: it stays hidden.
5. Try "Only" / "Show all" / "Hide all", Escape and outside click. With the browser devtools Network panel, confirm one debounced POST with the nonce, and that a forged `hidden[]=evil` value is dropped.
6. Run the browser probe (`tests/regression/browser/probe-main-page.js`) and confirm it passes.

## Alternate Changelog Descriptions

Three alternatives for the 2.6.0 changelog entry for this feature, including the follow-up visual fixes (`multi_type_filter_visual_fixes_a9425d94.plan.md`, `type_filter_checkmarks_b455e593.plan.md`). They can sit next to the entries in `feature_regression_tests_d5da3f67.plan.md` and `security_audit_remediation_plan_c35ee8da.plan.md` in the same release.

### Option A: Short changelog entry

* Added: The error type filter on the log page is now a checkbox list, so you can show or hide each type separately, for example hide PHP Notice and PHP Deprecated and keep everything else. Each user's choice is saved. Props to [@REPORTER](https://wordpress.org/support/users/REPORTER/) for [suggesting](https://wordpress.org/support/topic/TOPIC/) this.

### Option B: Plain-language, for site owners

* Added: Choose which error types to show. The "All Types" dropdown on the log page now opens a list with a checkbox for each type (PHP Fatal, Warning, Notice, Deprecated, Parse, Exception, Database, JavaScript and Other). Untick the types you don't want to see, or use "Show all", "Hide all", or "Only" next to a type to see just that one. The button shows how many types are visible (for example "7 of 9 Types") and turns blue while some are hidden.
* Your choice is remembered after a reload and on other devices, and each admin has their own. Auto-refresh respects it too.
* This only changes what the log page shows: hidden types are still written to the log file, and you can show them again at any time.

### Option C: Technical, for release notes and the commit body

* Log viewer error type filter: a checkbox list replaces the single-select `#errorTypeFilter` (which offered one type or all):
  * **Types:** `Debug_Log::get_error_types()` is the single key => label list (`fatal`, `warning`, `notice`, `deprecated`, `parse`, `exception`, `database`, `js`, `other`). The DataTables `ext.search` hook does an exact label match on the Type column (it used to be a substring match) and only runs for `#debug-log`.
  * **Per-user persistence:** the hidden type *keys* go in user meta `dlm_hidden_error_types`. Storing hidden types means new types show by default; storing keys means a locale change keeps the choice. They are saved through the new `wp_ajax_save_error_type_filter` action (POST, capability and `dlm_save_error_type_filter` nonce checks via `verify_admin_ajax_request()`), debounced 400 ms, and unknown keys are dropped. The initial checked state is rendered server-side, so the first draw is already filtered. Uninstall deletes the meta for all users.
  * **UI:** the toggle button uses WP core's `<select>` chevron and gets `dlm-type-filter-active` (colour `var(--wp-admin-theme-color, #2271b1)`) while types are hidden. The panel has Show all / Hide all / per-type Only, and closes on an outside click and Escape with `aria-expanded` kept in sync. The filter's checkboxes override the plugin's global switch rule `input[type="checkbox"] { display: none }`, and set their own fill and white tick because WP 7.x draws a white tick on `--wp-admin-theme-color`, which is unset without an admin colour scheme.
  * **JS:** `dlmRequest()` takes an optional `extraData` argument.
  * **Viewer only:** what PHP writes to the log is unchanged. The dashboard widget is not filtered.
  * **Regression suite:** `probe-main-page.js` supports both the 2.5.4 select and the checkbox list with the same recorded shape, and adds a check that hiding Notice + Deprecated keeps the rest (`type-filter-multi-select` in `intended-differences.json`).
