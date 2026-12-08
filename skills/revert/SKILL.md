---
name: revert
description: How to undo your own changes with Albert, and how to say what came back and what stayed. Read this before promising to undo anything.
metadata:
  abilities: "albert/find-changes albert/revert-change"
---

# Undoing your own changes

Albert records what you change through this connection, so you can put it back. You can only
revert your own changes, made through this connection, as the same user, while Albert still keeps
them: on a standard site, until three later conversations have changed the same page, post or
setting. The site owner can revert anything from Albert > Changes.

## Always look first

1. Call `albert/find-changes`. It lists your changes, this chat first, newest first, and for each
   one what reverting would do: `back` (everything comes back), `partial`, `stays` or `cannot`.
2. Pick the change the person means. "Undo that" means your last change; if you are not sure
   which change they mean, ask.
3. For anything but a plain `back`, call `albert/revert-change` with `dry_run: true` and tell the
   person what will come back and what will stay before you revert.

## What stays, and why

Revert never overwrites what a person changed. Each part comes back only if it is still exactly
as you left it. Read the `reason` of every part that stays:

- `changed_since`: someone edited it after you. It stays as they left it.
- `later_change`: you or another assistant changed it again later. Revert that later change first.
- `already_back`: it is already as it was.
- `blocks_unmatched`: the page was rearranged too much to tell your blocks from a person's.
- `screen_only`: settings, accounts and other people's things are reverted by the owner in
  Albert > Changes. Give them the `screen_link`.
- `expired`, `revision_gone`, `too_large`, `interrupted`: Albert no longer has, or never had,
  what it would need. Say so plainly.

Page content is reverted block by block: your blocks come out, blocks a person changed or added
stay.

## Saying what happened

- Report the `outcome` honestly. Never say "undone" for a `partial` revert: say which parts came
  back and which stayed, and why.
- If `verified` is false, name the parts in `differences` and ask the person to check them.
- Pass on every `notes` message, such as no recovery revision because revisions are off.
- A post you created goes to the trash, not away for good, so the revert itself can be undone.
- There is no way to force a part back. If the person wants a part back that a person changed
  since, they can do it themselves, or edit it with the normal abilities.
