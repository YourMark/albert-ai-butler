---
paths:
  - "assets/src/abilities/**"
  - "assets/src/shared/data-views/**"
  - "src/Admin/AbilitiesPage.php"
  - "src/Admin/AbilitiesPayload.php"
  - "src/Admin/Rest/**"
  - "src/Core/AbilitiesRegistry.php"
  - "docs/extending-the-abilities-screen.md"
---

# Abilities screen

A React app (`assets/src/abilities/`, built to `assets/build/` with `npm run build`) on Albert's own data views in `assets/src/shared/data-views/`. `AbilitiesPage` renders only the mount point; data comes over REST from `Admin\Rest\AbilitiesController`. Toggles save instantly. A missing build shows a notice instead of mounting.

- The data views mirror the `@wordpress/dataviews` contract (same props, `fields`, `view`, `filterSortAndPaginate`) so the screens can move back to DataViews by swapping one import once WordPress ships it as a public script. Do not rename a prop or key; add only what a screen uses. Its `/wp` build bundled a private copy of `@wordpress/components` (2 MB), which is why it was replaced.
- The data views ship once: webpack puts `assets/src/shared/` and bundled vendor code in the shared `dataviews` chunk (with `runtimeChunk: 'single'`), enqueued with `assets/css/admin-data-views.css` as `albert-dataviews` by `AbstractReactPage` for any screen whose `needs_dataviews_css()` is true. A new data-views screen adds its entry to `dataviewsEntries` in `webpack.config.js` too, or it bundles its own copy. Logic tests: `npm run test:js`.

- Rows come from `AbilitiesPayload`, through `albert/abilities/payload_row` on both `build()` and `row()`. Add-ons append keys (notably `badges`) and never remove or overwrite core keys. Core only ever says "badges", never "permissions".
- Switch (`Core\AbilitySwitch`, `GET`/`POST abilities/switch`) moves the owner from deprecated abilities to their replacement. The server works out the replacement and the group from `Deprecations::declared()`; the client never sends a target. The dialog fetches the offer when it opens, never trusting the row's copy from page load, and a choice the client does not send counts as unticked. Nothing moves on its own: a replacement that starts off (`CoreAbilityOverlap::off_by_default()`) stays off until the owner switches, and add-ons copy their settings only on `albert/abilities/switched`. Undo switches the replacement back off (unless it was on before), then on again only what the server reported switched off. It copies nothing back: rules copied to a replacement that stays on keep applying, and the snackbar says so.
- JS seams: `albert.abilities.permissions_section` and `albert.abilities.panel_sections`. Contract: `docs/extending-the-abilities-screen.md`; change it together with the code.
- Source labels come from `AbilitiesRegistry::get_sources()` (`albert/abilities/sources`); an unknown prefix is prettified. The old names stay working: `get_suppliers()` is a deprecated wrapper, `albert/abilities/suppliers` still applies first via `apply_filters_deprecated()`, and rows still carry `supplier` / `supplierLabel`. Do not remove them.
