# Extending the Abilities screen

The `Albert → Abilities` screen (a React admin app) exposes extension points so
add-ons — notably **Albert Premium Service** — can add UI to the detail fly-in and surface row
indicators, without Core depending on the add-on.

| Seam | Type | Where it runs |
|---|---|---|
| `albert.abilities.permissions_section` | JS filter (`@wordpress/hooks`) | The fly-in "Permissions" section (replace) |
| `albert.abilities.panel_sections` | JS filter (`@wordpress/hooks`) | The fly-in body (append generic sections) |
| `albert/abilities/payload_row` | PHP filter | Each row, as the screen payload is built |

The two JS seams need the add-on script enqueued on the abilities page; see
[Enqueuing the add-on script](#enqueuing-the-add-on-script).

---

## 1. Replace the Permissions section — `albert.abilities.permissions_section`

The fly-in renders one **Permissions** section. Free's default offers Albert Premium's advanced permissions; an
add-on can replace it with its own UI (this is how Premium adds the per-role/per-user rule builder).
The filter receives Free's default node and returns the node to render in its place; returning the
default unchanged keeps Free's behaviour.

```js
import { addFilter } from '@wordpress/hooks';
import { createElement } from '@wordpress/element';

addFilter(
	'albert.abilities.permissions_section',
	'albert-premium/permissions',
	( defaultNode, api ) =>
		createElement( PermissionsSection, {
			ability: api.ability,
			api,
			capabilityContent: api.capabilityContent,
		} )
);
```

- **`api`** — `{ ability, roles, capabilityContent, registerCloseGuard }`:
  - **`ability`** — the normalized row (see the shape under [payload_row](#3-surface-a-row-indicator--albertabilitiespayload_row)).
  - **`roles`** — `[ { value: <slug>, label } ]` for every site role (use for a role picker). For
    per-user pickers, query users via core REST `/wp/v2/users`.
  - **`capabilityContent`** — deprecated since 1.6.0. It held the guessed required-capability
    block; it now holds one neutral sentence so an add-on that still renders it shows no empty
    space. Don't use it in new code.
  - **`registerCloseGuard( fn )`** — see [Confirming on close](#confirming-on-close).

### Confirming on close

`registerCloseGuard( fn )` lets the section veto the fly-in's close to confirm unsaved/incomplete
state. Call it once (it returns a cleanup); `fn` runs on every close attempt (X, footer, Escape,
backdrop) and returns either `null` (close immediately) or a descriptor for a styled confirm dialog:

```js
const cleanup = api.registerCloseGuard( () => {
	if ( /* nothing to confirm */ ) {
		return null;
	}
	return {
		title: __( 'Unfinished custom rules', 'albert-premium' ),
		body: __( 'Nobody will be able to use this ability. Save it, or discard?', 'albert-premium' ),
		keepLabel: __( 'Save anyway', 'albert-premium' ),
		discardLabel: __( 'Discard', 'albert-premium' ),
		onKeep: () => persist(),   // optional; runs, then the fly-in closes
		onDiscard: () => {},        // optional; runs, then the fly-in closes
	};
} );
// return cleanup; from your effect
```

The guard reads current state, so back it with refs (not a stale closure). Dismissing the dialog
(its X) cancels the close and keeps the fly-in open.

### Saving

The section **auto-saves** on change (matching the instant-save Enabled toggle) via the add-on's own
REST route/option — there is no Save button. (Premium intentionally holds back an *incomplete*
selection and resolves it through the close guard above.)

---

## 2. Append a generic section — `albert.abilities.panel_sections`

For UI that isn't the Permissions section, append sections to the fly-in body. Each is rendered
inside an error boundary.

```js
addFilter(
	'albert.abilities.panel_sections',
	'my-addon/extra',
	( sections, ability, api ) => [
		...sections,
		{
			id: 'my-extra',
			priority: 10, // optional; ascending (default 10)
			render: ( { ability, api } ) => createElement( MySection, { ability, api } ),
		},
	]
);
```

- **`api`** — `{ ability, roles }`.
- Each entry is `{ id: string, priority?: number, render: ({ ability, api }) => Element }`.

### Enqueuing the add-on script

Enqueue on the abilities page hook, depending on Core's app bundle and `wp-hooks` so filters are
registered before the app renders:

```php
add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'albert_page_albert-abilities' !== $hook ) {
		return;
	}
	$asset = require PREMIUM_DIR . 'assets/build/js/permissions.asset.php';
	wp_enqueue_script(
		'albert-premium-permissions',
		PREMIUM_URL . 'assets/build/js/permissions.js',
		array_merge( $asset['dependencies'], [ 'albert-abilities-app', 'wp-hooks' ] ),
		$asset['version'],
		true
	);
} );
```

---

## 3. Surface a row indicator — `albert/abilities/payload_row`

Each ability is normalized into a row by `Albert\Admin\AbilitiesPayload`. This PHP filter runs on
every row, on **both** paths that build payload data: the bulk build (`AbilitiesPayload::build()`)
and the single-row rebuild returned after a toggle (`AbilitiesPayload::row()`).

Use it to **append** a `badges` entry — a generic, branding-free way to flag a row in the overview
cell and the fly-in header. Badges only label rows: there is no badge filter, and a `badges=`
query arg on the screen's URL is ignored.

```php
add_filter(
	'albert/abilities/payload_row',
	function ( array $row, \WP_Ability $ability ): array {
		// Append — never remove or overwrite Core keys.
		$row['badges'][] = [
			'id'    => 'custom-access',                                   // Required, stable.
			'label' => __( 'Custom access', 'albert-premium' ),          // Required; the pill text.
			'tone'  => 'info',                                           // Required; info | warning | neutral.
			'title' => __( 'This ability has a custom access rule.', 'albert-premium' ), // Optional; tooltip.
		];
		return $row;
	},
	10,
	2
);
```

- **`$row`** — `{ id, label, description, category, categoryLabel, source, sourceLabel,
  operation, enabled, isNew, newSince, capability, capabilityRoles, lastUsed, badges, deprecated, switch, skills, inputs, output, annotations }`.
  `isNew` (since 1.7.0) is true for an ability added after the toggles were saved that the owner
  has not reviewed yet; the screen lists it from the summary line's "new, to review" count and
  offers "Mark as reviewed" in the row menu and the ability's panel.
  `newSince` is the Unix time it was first seen, or `null`.
  `skills` (since 1.7.0) lists the skills sent along with the ability: `{ slug, title, source, enabled, own }`,
  where `own` marks the owner's skills, which the fly-in can link and unlink.
  `capability` and `capabilityRoles` are always `''` and `[]` since 1.6.0: a permission check is
  code, so no capability can be read from it. Both keys are deprecated and will be removed.
  `operation` is `read`, `write` or `destructive` (`delete` before 1.6.0).
  Free sets `badges` to `[]`, or (since 1.7.0) to one `deprecated` badge for an ability
  deprecated on this site. `deprecated` is then `{ since, replacement, message }`, else `null`;
  declare a deprecation with the `albert/abilities/deprecated` filter. `switch` (since 1.7.0) is
  where Switch leads, where the assistant could be pointed to the replacement: `{ to, toLabel }`,
  else `null`. The dialog fetches the rest from `GET albert/v1/abilities/switch?from=` when it opens:
  `{ to, toLabel, from: [{ id, label }], items, rulesNotCopied }`. `items` come from the PHP
  `albert/abilities/switch_items` filter (Free adds the skills it offers to link, ids `albert/skill:<slug>`, first); `rulesNotCopied` is `update`, `inactive` or `null`. `supplier`/`supplierLabel` are still present too, holding the
  same values as `source`/`sourceLabel` — deprecated since 1.4.0 in favour of the latter, kept for
  any add-on already reading them, and scheduled for removal in a future major version.
- **`operation`**: `read`, `write` or `destructive` (`delete` before 1.6.0), or (since 1.6.0) `undeclared` for an ability
  whose annotations set neither `readonly` nor `destructive`; before 1.6.0 such an ability came
  through as `write`. Treat an unknown value like `undeclared`, since new values may be added.
- **Badge shape** — `{ id, label, tone, title? }`; `tone` maps to the `albert-badge--{tone}` pill.
  Since 1.4.0 that pill is the shared `.albert-badge` primitive in
  `assets/css/albert-primitives.css` — there is one definition, not one per screen. Its size,
  radius and tone colours come from the design tokens, so a badge looks the same wherever it
  appears and follows the admin colour scheme. Do not restyle `.albert-badge` from an add-on
  stylesheet: add-on sheets load after the primitives, so any property you redeclare silently
  takes ownership from the primitive and the two drift apart. Add a modifier class instead.
- **Social contract** — add-ons may **append** keys to `$row` (and entries to `badges`) but must
  **not** remove or overwrite Core keys.

Core only ever talks about "badges", never "permissions" — a badge is a generic row indicator; what
it *means* is the add-on's concern.

---

## 4. The required capability (removed in 1.6.0)

The screen used to show a guessed "Required capability", which `albert/abilities/required_capability`
could correct. A permission check is code, so no capability can be read from it reliably. Since
1.6.0 the screen shows none and the filter is deprecated: hooking it triggers a deprecation notice
and has no effect.
