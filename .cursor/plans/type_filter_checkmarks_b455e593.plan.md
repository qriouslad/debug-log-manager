---
name: Type filter checkmarks
overview: Checked filter boxes show no tick because WP 7.2 draws a white tick on var(--wp-admin-theme-color), which is unset on this page. Add a fallback fill and tick in the filter's CSS, and use the same colour for the active button.
todos:
  - id: fallback-fill
    content: Add :checked background/border var(--wp-admin-theme-color, #2271b1) for .dlm-type-filter-item checkboxes
    status: completed
  - id: tick
    content: Add the white "Yes" SVG ::before tick with core sizing for those checkboxes
    status: completed
  - id: button-color
    content: Use var(--wp-admin-theme-color, #2271b1) in the active toggle button
    status: completed
  - id: verify
    content: Hard refresh; checked boxes blue with tick; scheme switch; switches unchanged
    status: in_progress
isProject: false
---

# Error type filter: make checked boxes visible

## Context
The filter panel's checkboxes now appear, but checked and unchecked boxes look the same: no tick (screenshot 4). Ticking does work, since unchecked types turn grey and the button reads "8 of 9 Types". Only the drawing is wrong.

Cause: in WP 7.2 `wp-admin/css/forms.css` draws a checked box as a **white** tick (`input[type="checkbox"]:checked::before`, an SVG with fill `#ffffff`) on a fill of `var(--wp-admin-theme-color)`. That variable is set only by `body.admin-color-<scheme>` rules in `wp-includes/css/dist/base-styles/admin-schemes.css`. On this page it is not set (a custom or missing admin colour scheme), so the fill is transparent: a white tick on a white box.

Goal: checked boxes always show a tick on a blue fill, whatever the admin colour scheme.

## Approach — `assets/css/admin.css` (filter section, after the rule that shows `.dlm-type-filter-item input[type="checkbox"]`)

1. Give checked boxes a fallback fill:
   ```css
   .dlm-type-filter-item input[type="checkbox"]:checked {
       background: var(--wp-admin-theme-color, #2271b1);
       border-color: var(--wp-admin-theme-color, #2271b1);
   }
   ```
   This is more specific than core's `input[type="checkbox"]:checked`. Core's white tick (`::before`) is kept, so it looks like a native WP checkbox and follows the user's colour scheme when one is set.
2. For older WP (before the white-tick design, which drew a blue dashicon tick on a white box), add a tick that stays visible either way: set `.dlm-type-filter-item input[type="checkbox"]:checked::before` to the same white "Yes" SVG core uses (copy the data URI from forms.css), with core's size and margins (`width/height: 1.3125rem; margin: -0.1875rem 0 0 -0.25rem; float: left`).
3. Use the same variable for the active button so it matches the boxes and the scheme: replace the fixed `#2271b1` in `.dlm-type-filter-toggle.dlm-type-filter-active` (`color`, `border-color`, `box-shadow`) with `var(--wp-admin-theme-color, #2271b1)`. The chevron SVG keeps the fixed `#2271b1`, because a data URI can't read CSS variables.

No PHP or JS changes.

## Verification
1. Hard refresh Tools → Debug Log Manager, open the type filter. Checked types show a blue box with a white tick, unchecked ones an empty box with grey text.
2. Untick and re-tick a type: the box toggles at once. Show all / Hide all / Only update every box.
3. Users → Profile: switch the admin colour scheme (e.g. Modern). The boxes and active button follow it. With no scheme they use #2271b1.
4. In devtools, `getComputedStyle(document.querySelector('.dlm-type-filter-item input:checked')).backgroundColor` is not transparent.
5. The Error Logging and Auto-Refresh switches look unchanged.
