---
name: Type filter visual fixes
overview: Show the type filter's checkboxes (a global switch rule hides them), grey out hidden types, mark the button when a filter is on, and replace the low-sitting dashicon caret with WP's own select chevron.
todos:
  - id: show-checkboxes
    content: Override the global input[type=checkbox] display:none inside .dlm-type-filter-item; flex-align label
    status: completed
  - id: grey-hidden
    content: Wrap label text in .dlm-type-filter-label; grey it when the checkbox is unchecked
    status: completed
  - id: caret
    content: Remove the dashicon span; use WP core's select chevron SVG as the toggle background
    status: completed
  - id: active-state
    content: Add dlm-type-filter-active on the toggle (PHP initial + JS refreshHiddenTypes) with a blue border/text
    status: completed
  - id: verify
    content: Lint, reload the page and check caret, checkboxes, greyed labels, active button, unchanged switches; run the browser probe
    status: in_progress
isProject: false
---

# Error type filter: visual fixes

## Context
The checkbox type filter is built: per-user hidden types in user meta, `save_error_type_filter` AJAX, filtering in `assets/js/admin.js`, regression probe updated. Testing it on a site showed two problems:
1. **No checkboxes in the panel.** A global rule meant for the on/off switches, `input[type="checkbox"] { display: none; }` in `assets/css/admin.css` (~L139), also hides the filter's checkboxes. The rows look like plain text, so you can't tell which types are shown.
2. **The caret sits too low.** The dashicon `::before` glyph is set by WP core's dashicons font rules, not by the 16px box we gave it, so it sits low in the button.

Goal: each type shows clearly whether it's shown, the button signals when a filter is on, and the caret lines up with the button text.

## Approach

### 1. Show the checkboxes — `assets/css/admin.css`
- Override the global hide only inside the panel (more specific selector, nothing else changes):
  `.dlm-type-filter-item input[type="checkbox"] { display: inline-block; margin: 0; }`. These get WP core's native admin checkbox look (blue tick).
- Make `.dlm-type-filter-item label` `display: flex; align-items: center; gap: 8px;` so box and text line up.

### 2. Grey out hidden types — `classes/class-debug-log.php` + CSS
- In `get_entries_datatable()`, wrap each label's text in `<span class="dlm-type-filter-label">`.
- CSS: `.dlm-type-filter-item input:not(:checked) + .dlm-type-filter-label { color: #8c8f94; }`. A span, not a `<label>`, follows the input, so the switch's `input + label` rules don't apply.

### 3. Fix the caret: use WP's own select chevron — markup + CSS
- Remove the `<span class="dashicons dashicons-arrow-down-alt2">` from the toggle button.
- Give `.dlm-type-filter-toggle` the same chevron WP core draws on `<select>` (the SVG data URI from wp-admin `forms.css`): `background: #fff url("data:image/svg+xml,…") no-repeat right 5px top 55%; background-size: 16px 16px; padding-right: 26px;`. It then sits centered and looks like the "Show 10 ▾" select beside it.
- Drop the `.dlm-type-filter-toggle .dashicons` rule and the `display: inline-flex`/`gap` that only served the icon (keep `min-height: 40px`, `line-height` matching).

### 4. Show on the button when a filter is on — PHP + JS + CSS
- Add class `dlm-type-filter-active` to the toggle when at least one type is hidden: set it server-side in `get_entries_datatable()` (`! empty( $hidden_types )`) and keep it in sync in `refreshHiddenTypes()` in `assets/js/admin.js` (`toggleClass( 'dlm-type-filter-active', shown < total )`).
- CSS: `.dlm-type-filter-active { border-color: #2271b1; color: #2271b1; box-shadow: 0 0 0 1px #2271b1; }` (WP admin blue). Button text stays "8 of 9 Types".

## Files
- `assets/css/admin.css`: filter section (~L295–372)
- `classes/class-debug-log.php`: `get_entries_datatable()` filter markup
- `assets/js/admin.js`: `refreshHiddenTypes()`

The regression probe needs no change: it uses `input[type="checkbox"]`, `data-label`, and the `.dlm-type-filter-*` buttons, which all stay.

## Verification
1. `php -l classes/class-debug-log.php`, `node --check assets/js/admin.js`.
2. Reload Tools → Debug Log Manager (hard refresh for the CSS):
   - The caret is vertically centered and matches the "Show 10" select.
   - Every type has a visible checkbox. Unchecking PHP Notice + PHP Deprecated greys their text, and the button turns blue and reads "7 of 9 Types".
   - Show all: every box is ticked, the button goes back to the grey "All Types". Only, Hide all and Escape still work.
   - The on/off switches (Error Logging, Auto-Refresh, settings) look the same as before.
3. Run `tests/regression/browser/probe-main-page.js` in the browser console. All type filter checks pass.
