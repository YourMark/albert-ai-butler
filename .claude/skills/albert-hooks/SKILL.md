---
name: albert-hooks
description: Albert's public extension surface. Every albert/* action and filter, the admin asset and menu contracts, and the agent-context model. Use when adding, changing, renaming or deprecating a hook, or when building or reviewing an add-on against Albert.
---

# Hooks and extension reference

## Registering and observing abilities

Albert provides hooks for addon plugins or themes to register custom abilities, add admin pages, and observe ability execution.

### Registering Custom Abilities (`albert/abilities/register`)

**Action**: Fires after built-in abilities are added to the manager, on `wp_abilities_api_init` (since 1.6.0; `init` before). A request that never reads the abilities registry, such as a plain frontend view, never fires it. Addons (or themes via `functions.php`) hook here to register their own abilities by extending `BaseAbility` directly, the same pattern built-in abilities use.

```php
// In an addon plugin or theme functions.php:
add_action( 'albert/abilities/register', function ( $manager ) {
    $manager->add_ability( new MyCustomAbility() );
} );
```

The `$manager` parameter is the `AbilitiesManager` instance. Custom abilities extend `Albert\Abstracts\BaseAbility` and implement `execute()` and `check_permission()`. They flow through the same admin UI, enabled/disabled toggle, and `guarded_execute()` pipeline as built-in abilities.

This works from any context that adds the callback before the Abilities API initialises (at the earliest, during `init`):
- **Addon plugins**: The recommended approach for distributing abilities.
- **Theme `functions.php`**: Works because themes load before `init`.
- **Must-use plugins**: Also supported.

### Execution Hooks

All execution hooks are wrapped in try/catch: observer errors never break ability execution.

**`albert/abilities/before_execute`** (action): Fires before any ability executes. Useful for logging, rate limiting, or audit trails.

```php
add_action( 'albert/abilities/before_execute', function ( string $ability_id, array $args, int $user_id ) {
    // Log, validate, track, etc.
}, 10, 3 );
```

**`albert/abilities/before_execute/{ability_id}`** (action): Fires before a specific ability executes. The ability ID is appended to the hook name (e.g. `albert/abilities/before_execute/albert/create-post`).

```php
add_action( 'albert/abilities/before_execute/albert/create-post', function ( array $args, int $user_id ) {
    // Runs only before the albert/create-post ability.
}, 10, 2 );
```

**`albert/abilities/after_execute`** (action): Fires after any of Albert's own abilities executes, from inside its callback (before core validates the output). Receives the result (array or WP_Error).

```php
add_action( 'albert/abilities/after_execute', function ( string $ability_id, array $args, $result, int $user_id ) {
    // Log result, send notifications, etc.
}, 10, 4 );
```

**`albert/abilities/after_execute/{ability_id}`** (action): Fires after a specific ability executes. The ability ID is appended to the hook name (e.g. `albert/abilities/after_execute/albert/woo-find-products`).

```php
add_action( 'albert/abilities/after_execute/albert/create-post', function ( array $args, $result, int $user_id ) {
    // Runs only after the albert/create-post ability.
}, 10, 3 );
```

### Admin Submenu Pages (`albert/admin/submenu_pages`)

**Filter**: Addon plugins can add pages to the Albert admin menu. Fires at `admin_menu` priority 15 (after abilities pages, before Settings at priority 20).

```php
add_filter( 'albert/admin/submenu_pages', function ( array $pages ) {
    $pages[] = [
        'slug'       => 'my-addon-settings',  // Required.
        'callback'   => 'render_my_page',      // Required, callable.
        'page_title' => 'My Addon',            // Optional (defaults to slug).
        'menu_title' => 'My Addon',            // Optional (defaults to slug).
        'capability' => 'manage_options',       // Optional (default: manage_options).
        'position'   => 100,                   // Optional (default: 100).
    ];
    return $pages;
} );
```

## Hook table

All hooks follow `albert/{location}/{hook_name}` convention:

| Hook | Type | Purpose |
|------|------|---------|
| `albert/abilities/register` | action | Register custom abilities |
| `albert/context/enabled` | filter | Whether Albert sends any context with the discovery response |
| `albert/context/instructions` | filter | The site owner's context instructions, set in code to manage a fleet |
| `albert/context/sections` | filter | Which auto-detected sections are included, keyed by section |
| `albert/context/site` | filter | The assembled site context array, before it is rendered to the wire text. Add, drop or rewrite a section; unrecognised sections render generically. The untrusted-data framing is deliberately outside this array and cannot be filtered away |
| `albert/context/skills` | filter | The skills index entries, after preconditions have been applied |
| `albert/skills/registry` | filter | Register a skill: `slug`, `summary`, and either `file` or `body`, plus optional `requires` / `when` preconditions, `abilities` (the ability ids it belongs to) and `priority`. For people: `title`, `used_when` (one sentence) and `changed` (what the latest text changed) |
| `albert/skills/ability_links` | filter | `( string[] $slugs, string $ability_id, int $user_id )`: the skills that come with an ability's `get-ability-info`. Unavailable slugs are dropped after it, then the budget applies |
| `albert/skills/served` | action | `( string $slug, string $route, int $user_id, array $context )` when a skill reaches an assistant; `$route` is `index`, `get_skill`, `ability_info`, `prompt` or `native`; `$context` holds `client_id`, `client_name`, `digest` (sha256 of the text served) |
| `albert/skills/available` | filter | `( bool $available, Skill $skill, int $user_id, ?array $connection ): bool`. Narrows which skills a user and connection are offered, everywhere: index, `get-skill`, prompts, ability info and native. Asked only about skills Albert offers; can never add one |
| `albert/skills/conditions` | filter | Add a precondition skills may name in `requires`: `slug => [ check, requirement, active ]`. Adds only; Albert's cannot be replaced, and an undefined one fails closed |
| `albert/skills/templates` | filter | `( array $templates ): array`. Starting texts under "Add skill": `id => [ title, description, used_when, body ]`. A template is not a skill until the owner saves it |
| `albert/skills/editable` | filter | `( true\|string $editable, Skill $skill, int $user_id ): true\|string`. Return a reason to refuse edits to a skill on the Skills screen: name, sentence, text and links. Never asked by the on/off switch |
| `albert/skills/changed` | action | `( string $slug, string $what, int $user_id )` after the owner changed a skill; `$what` is `created`, `saved`, `customised`, `reset`, `switched_on`, `switched_off` or `deleted` |
| `albert/skills/files` | filter | Deprecated 1.7.0, notice when hooked. Starts from the bundled files at their 1.6.0 paths; removing one withholds that skill, extra files join the registry without `requires` |
| `albert/skills/native` | filter | `( bool $enabled, int $user_id, ?array $connection )`. Default true: clients on MCP 2026-07-28 get skills natively through `io.modelcontextprotocol/skills` (`skills/list`, `skills/get`, `skill://` files). False leaves them on the index and `get-skill` like every other client |
| `albert/abilities/payload_row` | filter | Augment a normalized ability row before it reaches the Abilities screen (e.g. append `badges`). Fires on both the bulk build and single-row paths. See `docs/extending-the-abilities-screen.md` |
| `albert/abilities/switch_items` | filter | `( array $items, list<string> $from_ids, string $to_id )`, @since 1.7.0. Checkboxes for the Switch dialog, which moves the owner from deprecated abilities to their replacement. Each item is `{ id, label, ability, detail, copy, checked, manual: list<string> }`; `manual` lists what cannot be carried over, shown under "Set these by hand" as one line led by `ability` (the label of the ability those rules belong to, optional). `copy` false (default true) means nothing can be carried over: the item shows as a note, not a checkbox, and its choice is always false. Free adds one per skill linked to an ability in the group and not to the replacement (`albert/skill:<slug>`, before add-ons' items): a ticked checkbox for the owner's own skills, which `albert/abilities/switched` links to the replacement (old links stay), a note for the rest. Albert Premium adds one per ability with rules. Read when the dialog opens (`GET albert/v1/abilities/switch`) and again on the switch. Premium rules in the group with a Premium that does not copy them (before 1.2.0, or inactive) make the dialog say so. See `Core\AbilitySwitch` |
| `albert/abilities/switched` | action | `( list<string> $from_ids, string $to_id, array<string, bool> $choices )`, @since 1.7.0. The owner switched: `$to_id` is on, every id in `$from_ids` off. `$choices` holds each `switch_items` checkbox by its `id`: false where the request left it out or the item has `copy` false, so nothing the owner did not see is copied. Fires only from `POST albert/v1/abilities/switch` (`manage_options`, never over a connection). Undo on the screen puts the switches back and fires nothing |
| `albert/abilities/switch_failures` | filter | `( list<string> $failed, list<string> $from_ids, string $to_id, array<string, bool> $choices )`, @since 1.7.0. Asked right after `albert/abilities/switched`: add the `id` of each ticked item that did not carry over, and the screen names it to the owner. A listener of `switched` that throws makes the switch fail: the switches go back as they were |
| `albert/abilities/environment_policy` | filter | `( string $policy, string $environment )`, @since 1.6.0. The ability policy for this site's `WP_ENVIRONMENT_TYPE`: `toggles` (default), `read-write` (switch on every ability that declares itself read or write, not destructive) or `all`. Widens `AbilitiesState::effective()` without writing the toggles, except View Image, and core's queries while Albert Premium rules on the abilities they replace are not on them; safe mode still holds. Not called when the `ALBERT_ENVIRONMENT_ABILITIES` constant (environment type => policy) names this environment. The environment comes from `wp_get_environment_type()`, so Bedrock's `WP_ENV` works, and a value outside core's four types reads as `production`. An unknown policy from either source is ignored with a `_doing_it_wrong()` |
| `albert/abilities/deprecated` | filter | `( array<string, Deprecation> $deprecations )`, @since 1.7.0. Deprecated abilities keyed by id, each an `Albert\Core\Deprecation` (replacement, since, optional condition, `announce_blocked` to tell the owner where that condition does not hold, `extended`, optional `covers` with `per_user`, optional `ready`). Albert's own declare theirs with `BaseAbility::deprecation()`. Nothing is deprecated while the replacement is not registered. The owner sees one where it applies; the assistant is pointed to the replacement only where it is registered and switched on. Switch (`albert/v1/abilities/switch`) moves the owner over. See `Core\Deprecation` |
| `albert/abilities/deprecation_notice_interval` | filter | `( int $seconds, string $ability_id )`, @since 1.7.0. How long a connection goes between two notes about the same deprecated ability in a call's result. Default 30 days; 0 notes every call |
| `albert/core_overlap/prefer_core` | filter | `( bool $prefer_core, string $albert_id, string $core_id )`, @since 1.7.0. Whether Albert's ability is deprecated in favour of a core ability (e.g. `core/users-query` over `albert/view-user` and `albert/find-users`, `core/content-query` over the posts and pages abilities). Default true; for View User not asked on a network. Albert's stays registered either way, and nothing switches on its own. See `Core\CoreAbilityOverlap` |
| `albert/abilities/required_capability` | filter | Deprecated in 1.6.0, no effect: the Abilities screen no longer shows a capability |
| `albert/abilities/before_execute` | action | Before any ability runs |
| `BaseAbility::$sensitive_output_keys` | property | Not a hook, but part of the ability contract (1.4.0). Top-level result keys holding a credential. The caller receives them intact; every `after_execute` observer is handed a copy with them replaced by `[redacted]`. Observers are loggers (Albert's own writes a DB row, Premium captures the whole success payload), so a short-lived secret would otherwise outlive its own expiry in plaintext. Masks rather than drops, so a log still records the field was returned. Top-level keys only |
| `albert/abilities/after_execute` | action | After any Albert ability runs (not other plugins'); the log uses `ExecutionObserver` instead |
| `albert/abilities/before_execute/{id}` | action | Before a specific ability |
| `albert/abilities/after_execute/{id}` | action | After a specific ability |
| `albert/abilities/invoked` | action | Relayed from WP 7.1's `wp_ability_invoked`. Fires for EVERY invocation whatever the outcome (denied, invalid, short-circuited) and for abilities Albert does not own, which is wider than `after_execute` can see. Inert below 7.1; ask `WpCompat::supports_execution_lifecycle()`. Observer Throwables are swallowed |
| `albert/safe_mode/high_risk_abilities` | filter | Ability ids safe mode always holds, whatever their annotation. Add-ons append their own high-risk surface |
| `albert/safe_mode/exempt_abilities` | filter | Ability ids safe mode never holds. Wins over the high-risk list: naming an ability here is a statement about *this* site, where the risk list is a general default. A filter and not a checkbox on purpose, a deliberate act by somebody who went looking beats a click next to the thing protecting them. Excuses staging only: permissions still run and `ConnectionGuard` still refuses control-option writes |
| `albert/safe_mode/should_hold` | filter | `( bool $hold, string $ability, array $input, int $user_id )`, since 1.6.0. Hold a call on its input, after Albert's annotation and risk axes have decided. Can add a hold, never release one: the result is OR-ed with Albert's own decision. Not called when safe mode is off or the ability is exempt |
| `albert/safe_mode/high_risk_options` | filter | Option names treated as high-risk to *write*, so the call is held for approval. Distinct from `protected_options`, which are refused outright |
| `albert/safe_mode/protected_options` | filter | Albert's own gate-controlling options, refused over a connection rather than held. Approving "turn safe mode off" is self-defeating, so there is no coherent way to consent to it |
| `albert/safe_mode/retention_days` | filter | How long a decided action is kept before deletion (default 30). These rows hold each call's captured input, so keeping them forever keeps request payloads in every backup |
| `albert/safe_mode/display_input` | filter | The staged input as the approvals screen prints it, after known secret-looking keys are masked. **Display only**: the stored input is untouched, because approval replays the real call. Equally, it is a convenience and not a control, it catches the key names it knows and nothing else |
| `albert/approvals/view_capability` | filter | Capability needed to *reach* the approvals screen (default `albert_connect`: administrators and the people on the allowed list). The coarse gate only: who may decide what stays ownership plus the ability's own permission check, so loosening this hands nobody a decision they could not already make. Deliberately not `read`, which would put an Approvals item in every subscriber's menu pointing at a permanently empty screen |
| `albert/safe_mode/held` | action | A destructive call was held. One per genuinely new hold; a de-duped retry does not re-fire |
| `albert/safe_mode/approved` | action | A person approved a held call |
| `albert/safe_mode/rejected` | action | A person rejected a held call. The ability never ran |
| `albert/safe_mode/expired` | action | A held call lapsed without a decision |
| `albert/safe_mode/abandoned` | action | An approved run never reported back. It may or may not have completed |
| `albert/safe_mode/option_write_blocked` | action | `( string $option, string $operation )`. An assistant's write (`write`) or delete (`delete`) of one of Albert's control options was refused, under any spelling the database treats as that option |
| `albert/safe_mode/skill_write_blocked` | action | `( string $operation )`. An assistant's write (`write`) or delete (`delete`) of an owner skill or its revisions was refused. `option_write_blocked` keeps naming options only |
| `albert/safe_mode/option_restored` | action | `( string $option, bool $restored )`. A control option was changed outside the option API during an assistant request (a plugin's own SQL) and was put back; `$restored` is false when it could not be put back or checked |
| `albert/admin/submenu_pages` | filter | Add addon admin pages |
| `albert/abilities_icons` | filter | Customize category icons |
| `albert/developer_mode` | filter | Toggle developer mode |
| `albert/logging/enabled` | filter | Disable Free's ability log (Premium uses this) |
| `albert/logging/outcome` | filter | `( string $status, string $ability_name, WP_Error $error ): string`, fired only for a failed invocation. Return `success`, `warning` or `error` to correct how Albert classified a third-party code; any other value is ignored. How Albert classifies: `.claude/rules/logging.md` and `Logging\Outcome` |
| `albert/blocks/read_block_limit` | filter | Default top-level blocks per read window (default 200; 0 = unlimited) |
| `albert/blocks/read_max_bytes` | filter | Per-field byte cap on read text representations (default 50000) |
| `albert/media/upload_link_max_bytes` | filter | Default byte cap for a media upload link when a caller doesn't request one; accepts an int, a float, or a php.ini-shorthand string (`"10M"`, `"2G"`) via `wp_convert_hr_to_bytes()`, clamped to `MAX_SETTABLE_MB` (2 GB); return `null` to defer to the `albert_upload_link_max_mb` option/default (10 MB). See `UploadLinkService::get_default_max_bytes_filter_state()`. Not deprecated. Since 1.4.0 `Settings\Overrides` bridges it onto the generic settings chain, so the Settings screen renders the field read-only and names this filter while it is active; the limit *enforced* still comes from here in exact bytes, not the megabyte figure the screen shows |
| `albert/media/usage` | filter | `( array $placements, int $attachment_id )`. Since 1.7.0. Where a media file is used, as `albert/view-media` lists it, before the limit. An added place, or one of Albert's it changed, needs a readable `post_id`, a `kind` and a non-empty `note` (without them: dropped, with `_doing_it_wrong()`); Albert fills `post_type`, `title`, `status`, `shared` from the post and strips `occurrence` and `override`, so `albert/update-image-alt` changes only places Albert found. See `Media\MediaUsage::of()` |
| `albert/allowed_users/added` | action | `( int $user_id, ?int $expires_at )`. Since 1.6.0. A person was added to the allowed list, from the Connections screen, `wp albert allowed-users add` or `AllowedUsers::add()`. `$expires_at` is when the invitation lapses if unused, null for never. Fires only once the change is saved. Albert never adds anyone on its own |
| `albert/allowed_users/removed` | action | `( int $user_id )`. Since 1.6.0. A person was removed from the allowed list: by the screen, `wp albert allowed-users remove`, `AllowedUsers::remove()`, the expiry sweep or the user being deleted. Fires only when they were on it and the change is saved. Their tokens may not be revoked yet when it fires; callers revoke after |
| `albert/connections/allowed_user_capability` | filter | The capability a user must hold to be offered in the Connections screen's allowed-users picker and, since 1.6.0, to be added at all, by the screen or `wp albert allowed-users add` (default `''`, everyone, since 1.7.0; `edit_posts` before). Never decides who may authorise: that stays the stored `albert_allowed_users` list. See `Admin\Connections::allowed_user_capability()` |
| `albert/mcp/adapter_notice` | filter | The message `discover-abilities` asks the assistant to pass on while the MCP Adapter plugin is missing or inactive, sent only to users who can act on it. Return `''` to send none |
| `albert/mcp/hide_unauthorized_tools` | filter | Hide MCP tools the connected user can't execute from `tools/list`, so discovery matches what's callable (default true; false = list all, deny on call). Since 1.7.0 also `discover-abilities` and its "did you mean" suggestions |
| `albert/mcp/ability_visible` | filter | Whether `discover-abilities` lists an ability for the connected user. Default: its permission check passes without input. Return true for a check that needs input to answer; execute still decides. Args: `$visible`, `$ability_name`, `$user_id` |
| `albert/dashboard/stats` | filter | Append tiles to the Dashboard's stat row. A tile is `[ 'label' => string, 'value' => string, 'meta' => string, 'indicator' => string ]`; `label` and `value` are escaped as text, `meta` is `wp_kses`'d down to `<a href>`, and `indicator` names a status dot (`strict`/`balanced`/`off`) rather than passing markup. Free contributes three (abilities, connections, privacy) and the grid is auto-fit, so an add-on tile becomes a fourth rather than overflowing a fixed row. See `Dashboard::render_stat_row()` |
| `albert/dashboard/attention` | filter | Append findings to the Dashboard's "Needs your attention" card. Keep to the rule the built-in checks follow: a standing condition or a pending automatic action, never a restatement of the activity log, and never a setting the owner chose deliberately. Items disappear on their own when the condition clears. Since 1.7.0 items come in two kinds (`Admin\Dashboard\Placement`), shown in the card and the notification panel. `danger` is a problem, gone when fixed; with `'blocks_connections' => true` it is listed first in the card and the panel, and the status card shows its title. Every other tone, `info` and none included, is a warning: something to decide. `'dismissible' => true` gives an item a cross; Albert's own problems never set it, but it is honoured on any tone, as in 1.6.0. Dismissing is site-wide and holds until the item's `fingerprint` (optional string; default a hash of title and detail) changes. Always pass one: the default covers translated text, so it differs per language. `tone_label` is accepted but not shown. See `Admin\Dashboard\Attention` |
| `albert/dashboard/suggestions` | filter | Register example prompts for the "Try asking your assistant" card. Each names the ability ids it `requires` and is shown only when every one is enabled, so the card never suggests something that would fail. See `Admin\Dashboard\Suggestions` |
| `albert/dashboard/recommendations` | filter | Register an add-on Albert may recommend. Shown only when `host_symbol` exists and `addon_symbol` does not, so a site is never sold what it already owns or told about a plugin it does not run. One at a time, and never something the Dashboard already pitches elsewhere: Premium is deliberately absent because the activity card owns that story. Carry an `inactive_detail` for the installed-but-off wording. See `Admin\Dashboard\Recommendations` |
| `albert/privacy/mode` | filter | Override the active PII privacy mode (`strict`/`balanced`/`off`); return `null` to defer to the `albert_privacy_mode` option/default (`balanced`). See `PrivacyMode::resolve()`. Not deprecated. Since 1.4.0 it resolves through `Settings\Value`, which also makes the Settings screen show the mode as owned by code instead of offering an editable control that saves nothing |
| `albert/privacy/allow_email_search` | filter | `( bool $allowed, string $mode, string $ability )`, @since 1.7.0. Whether a user search (`albert/find-users`, and `where.search` on `core/users-query` through Albert's MCP layer) may match email addresses partially, as in 1.6.0. Default true only with privacy mode off; on Balanced an address then matches only whole, on Strict not at all. See `Privacy\UserSearch` |
| `albert/settings/value/{option_name}` | filter | The value in force for one setting, ahead of the stored option; return `null` to defer. A constant named after the option in upper case (`ALBERT_PRIVACY_MODE`) beats it. An overridden setting renders read-only on the Settings screen with a note naming the source. See `Settings\Value` and `docs/settings-api.md` |
| `albert/settings/value_source/{option_name}` | filter | The hook or constant name reported on screen as the source of an override. For code answering the value filter on another hook's behalf, so an owner is shown the hook they actually wrote |
| `albert/settings/validator/{option_name}` | filter | Returns `fn( $value ): bool` deciding whether an override of this setting is usable. One rejected is skipped and resolution falls through to the next layer. Declared against the OPTION, never at a call site: the Settings screen and the code reading the setting both consult it, and that is what stops the screen locking a field to a value the site is not using. See `Settings\Validators` |
| `albert/privacy/pii_fields` | filter | Extend the anonymiser's PII allow-list, grouped by rule (`email`/`phone`/`name`/`postcode`/`empty`/`strip`/`redact`, their `context_*` variants that apply only on a person record, and `person_markers`). Applies to Albert's own abilities and to `PiiPolicy::redact()`; other plugins' abilities start from the narrow `Anonymizer::essential_fields()` instead. A returned category REPLACES that category: read the incoming value and append to extend. See `Anonymizer` |
| `albert/privacy/personal_keys` | filter | `( $keys, $ability_name, $pass )`: the keys masked in one ability's result on a connected call, grouped by rule as `pii_fields`. Albert's own (`albert/`) abilities and, since 1.7.0, the people in `core/users-query`, `core/content-query` (its `author`) and `core/get-user-info` start from the full filtered list; every other ability from email, phone, IP address, password hash and token keys only. For those three core abilities it runs more than once: `person` (full list) for the people and for what Albert's MCP layer adds, `generic` (short list) for the whole result. Return the map to add keys or rules for one ability. See `ConnectedResultRedactor` |
| `albert/privacy/payment_keys` | filter | Register payment/card keys hard-removed from every result at any depth and in every mode. Shape `[ 'keys' => [], 'prefixes' => [] ]`; empty in Free (add-ons own gateway keys). See `Anonymizer` |
| `albert/privacy/reveal_capability` | filter | Capability a `reveal_personal_data` request needs on Balanced. On a connected call the default is `read`, so whoever may run the ability may reveal; return a stricter capability to raise that floor. In `PiiPolicy::redact()` it defaults to `manage_options` and applies only when the caller passes no `reveal_capability` option. See `PiiPolicy` |
| `albert/activated` | action | Plugin activated |
| `albert/deactivated` | action | Plugin deactivated |

## Admin asset and menu contracts (1.4.0+)

Add-ons that render a screen under the Albert menu, or extend one, depend on
these published handles and constants. All are part of the public contract.

| Handle / constant | What it is |
|---|---|
| `albert-tokens` (`Admin\Assets::TOKENS_HANDLE`) | The design tokens. Colour, spacing, type, radius, motion. |
| `albert-primitives` (`Admin\Assets::PRIMITIVES_HANDLE`) | The shared components. Depends on the tokens, so naming this one alone is enough. |
| `albert-abilities-app`, `albert-skills-app`, `albert-context-app` | Each React screen's script. Depend on `albert-abilities-app` to run before the Abilities screen renders (the JS seams below). |
| `albert-dataviews` (`Admin\Assets::DATAVIEWS_HANDLE`, 1.6.0+) | Script and stylesheet: Albert's shared data views (the table, grid and list behind Abilities and Skills), loaded ahead of those screens' scripts. Built on `wp-components`; it replaced the bundled @wordpress/dataviews and keeps its contract. The script is a chunk of Albert's webpack build that runs only under the `albert-runtime` script, so an add-on cannot import from it; depend on the screen script instead. The stylesheet handle predates 1.6.0. |
| `Admin\Menu::POSITION_*` | `admin_menu` priorities that fix submenu order. Add-ons use `POSITION_ADDONS` or later so a future core screen cannot be pushed below third-party entries. |

```php
// In an add-on. Literal strings, not the class constants, so an older Albert
// without those classes cannot fatal the add-on.
wp_enqueue_style( 'my-screen', $url, [ 'albert-primitives' ], $version );
```

Naming a handle that does not exist is not a soft failure: WordPress drops the
dependent stylesheet from the queue entirely. That is the intended degradation
for an add-on running against an Albert too old to have the tokens: the screen
falls back to core admin styling rather than rendering half-painted. Do **not**
express the same requirement as a plugin-wide version floor; `ALBERT_VERSION`
reads the *previous* release on `development` (version bumps happen only in
release branches), so a floor naming the upcoming version stops the add-on
booting against the very branch it is developed against.

Albert renders its page navigation on every screen under its menu, add-on pages
included, and enqueues the primitives there itself, so an add-on page is
styled whether or not it declares the dependency. Declare it anyway; that is
what guarantees load order for the add-on's own stylesheet.

The bell and its panel are rendered with the page. A screen that resolves an
item without a reload says so (1.7.0+), and the bell, its name and the panel
follow; where the notification script is not loaded nothing listens:

```js
document.dispatchEvent(
	new CustomEvent( 'albert:notification', {
		detail: { id: 'my-addon-item', resolved: true }, // false shows it again
	} )
);
```

An `id` also matches the ids that start with it and a colon.

Full token and primitive reference: `docs/design-system.md`.

## Agent context

Filters run on the structured array; the wire text and the Context screen's preview are both built from `Payload::segments()`. The rules are in `.claude/rules/agent-context.md`.

JS (client-side) seams for the Abilities screen (`@wordpress/hooks` filters):
`albert.abilities.permissions_section` replaces the fly-in's Permissions section (its `api` exposes
`capabilityContent` to reuse and `registerCloseGuard` to confirm before close), and
`albert.abilities.panel_sections` appends generic sections. Full contract for every Abilities-screen
seam: `docs/extending-the-abilities-screen.md`.
