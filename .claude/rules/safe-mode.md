---
paths:
  - "src/SafeMode/**"
  - "src/Execution/**"
  - "src/Admin/Approvals.php"
  - "assets/js/admin-approvals.js"
  - "src/Cron/PendingActionSweep.php"
  - "tests/**/SafeMode/**"
  - "tests/**/Execution/**"
---

# Safe mode

Holds destructive assistant calls until a person approves them in Albert > Approvals. On by default: a safety default that ships off protects nobody.

## The gate
- `Interceptor` binds WordPress 7.1's `wp_pre_execute_ability`, which fires before validation, the permission check and the callback.
- Only calls with an Albert connection (`ConnectionContext`) are held. WP-CLI, direct PHP and other plugins pass. Never describe safe mode as general write protection.
- One MCP `tools/call` fires `wp_pre_execute_ability` twice (the adapter's `execute-ability` wrapper, then the real ability). `Execution\InterceptorDecision` says which firing is real; anything else on that hook must use it too.
- The queue holds the input as captured, before core normalises it. Docblocks say "captured", not "resolved".

## What is held (any one is enough)
1. The annotation: `destructive !== false`. Never `=== true`: an undeclared ability must be held, or the gate becomes fail-open. This is wider than the Destructive chip, which only shows what an ability declares.
   - One release, `Gate::is_trash_only()`: `albert/delete-post`, `albert/delete-page`, `albert/delete-pattern` and `albert/delete-comment` are not held on this axis when `force` is absent or exactly `false`. Trash is core's undo, and core's REST delete refuses rather than purges when the site has no trash. A literal list, not a declaration, so a third party cannot release itself. Axes 2 and 3 still apply.
2. `RiskPolicy`: Albert's high-risk abilities by name, and any call (third-party too) that grants an administrator-capability role or writes a high-risk option. A `readonly` ability's `role` is a filter, not a grant, so the role check skips it. The option lookup ignores bare `name` and `key`; they are ordinary words.
   - Two of those names are released while Revert covers the call (below). The input rules still apply.
3. An add-on, through `albert/safe_mode/should_hold`. It runs after both axes and is OR-ed with them, so it can add a hold but never release one, and it is not asked when safe mode is off or the ability is exempt.

## Released because Revert covers it
`Gate::revert_covers()` lifts the name hold from a call the change journal records and Revert puts back. Owners approve less, and what they approve is what cannot be undone.
- A literal list, like `is_trash_only()`, so a third party cannot release itself. An entry joins only with an end-to-end test over a connection (`RevertCoversTest`, direct and through `execute-ability`): run unheld, recorded, reverted and verified, and a person's edit in between stays.
- Only while the journal can record the call: a window is open, its recorder has not failed (`Recorder::is_failed()`), and both journal tables exist. The window writes its entry lazily, so the tables are checked at the gate. Otherwise the name hold stands.
- The gate decides before the call runs, so it cannot promise the record. A recording that fails after release leaves the change unrecorded; the failure counter (the notice on Albert > Changes) is the signal. A call past `Recorder::MAX_CALL_BYTES` or `MAX_ITEMS` is recorded as unrevertable.
- `albert/restore-revision`: title, content, excerpt and revisioned meta, and core keeps the revision. Tested on posts, password-protected posts, posts with a featured image, `wp_template`, `wp_navigation` and `wp_global_styles`.
- `albert/moderate-comment` with `status` exactly `hold`, or `spam` unless Akismet is active (it reports spam to its service as it happens, which no revert takes back). `approved` stays held: it publishes a visitor's text at once. One call sets one status for all its ids, so a batch is held or released as a whole. Trash is `albert/delete-comment`, released by `is_trash_only()`.
- `wp_set_comment_status()` fires no hook before its write, so `QueryMonitor` takes the comment's before-image from that query shape. Without it the change is a direct write and the entry cannot be reverted.
- `albert/safe_mode/revert_covers` is AND-ed: a site can keep a released call held, never release one. `albert/safe_mode/should_hold` still runs and can hold a released call too.
- The Abilities screen keeps both on the Destructive chip (the environment policy reads the same answer) and says in its tooltip when they are not held.
- Still held: deletes with `force`, `delete-term`, `delete-media`, users, `reply-to-comment`, high-risk options.

## Exempt abilities
- `albert/safe_mode/exempt_abilities` lets an ability through ungated: neither axis nor `albert/safe_mode/should_hold` is asked for it.
- `albert/revert-change` is exempt by default (`Gate::DEFAULT_EXEMPT`). It only takes out what the same connection put in, never forced past a person's edit, so holding it would make an owner approve undoing a mistake. A site removes it from the filter's list to hold it again.

## Option tiers
| Tier | Options | Behaviour |
|---|---|---|
| 1. Albert's controls | `albert_safe_mode`, `albert_safe_mode_ttl_minutes`, `albert_disabled_abilities`, `albert_allowed_users`, `albert_privacy_mode`, OAuth keys | Refused by `ConnectionGuard`, never approvable |
| 2. High-risk WordPress | `siteurl`, `home`, `admin_email`, `default_role`, `users_can_register`, `template`, `stylesheet`, `active_plugins`, `blog_public`, `permalink_structure` | Held |
| 3. Everything else | | Passes |

- Tier 1 is only for self-defeating writes: approving "turn safe mode off" destroys the thing asking. `siteurl` is dangerous but not circular, so it is held, not refused.
- Match names the way the database does (`OptionNames`, which asks MySQL under the column's collation). A collation ignores case, accents, width and invisible characters, so `albért_safe_mode` writes the real row. No PHP normalisation reproduces that; `OptionNamesTest` checks the matcher against real lookups.
- Over a connection, every WordPress route to a tier 1 option is refused before it writes: updates keep the stored value, deletes fail at `delete_option()`'s row lookup (so no cache says "deleted"), and an add under another spelling is dropped at the `query` filter. When the database cannot compare names, the write is refused. Only the OAuth keys may be created (they are minted lazily); any other control option is created only at its secure default (`ConnectionGuard::SECURE_DEFAULT`), an add-on's not at all. A call naming one is refused before staging. An approved run keeps its connection, so the guard still applies.
- A write around the option API (`$wpdb`, `REPLACE`) is undone by `OptionRestorer` after the ability, the tool call or the request ends. It cannot see SQL with a run-time table name, or undo anything if the process is killed.
- Refusals fire `albert/safe_mode/option_write_blocked` and log as `warning`; a restore logs as `error`, because the change was briefly real.

## Deciding and running
- An administrator decides any row; anyone else only their own, and only while the ability's `check_permissions()` still passes for them, checked at decision time. Approve and reject share that check. This is not four-eyes review; never call it that.
- Approval runs the captured input server-side as the requester, never the approver. An `ApprovalTicket` bound to that ability and input (10 s) lets the one run past the gate.
- `Repository::claim()` is a conditional UPDATE, so one row cannot run twice. A single-process test proves the clause, not atomicity; name tests accordingly.
- The fingerprint sorts keys at every depth (models reorder JSON keys between retries) but keeps list order (two orders are two calls).
- A hold logs as `warning` via `Outcome::HELD_CODE`, on its own branch, not in `POLICY_CODES`: those are final, a hold is undecided. Logging holds as errors is what gets a safety feature switched off.
- A successful run stores no payload; only an error's code and message. `InputPresenter` masks secrets for display only; it is not a control.

## Storage and settings
- `albert_pending_actions`, UTC. `PendingActionSweep` expires lapsed rows, fails claims stale for an hour, and deletes decided rows after 30 days. Without it a lapsed row stays `pending` and drops out of both lists.
- `albert_safe_mode` and `albert_safe_mode_ttl_minutes` (default 60, 5 minutes to a week) go through `Settings\Value`. The window is short because approving an old `update-post` overwrites later edits. `Gate::means_off()` accepts booleans, for `define( 'ALBERT_SAFE_MODE', false )`.
