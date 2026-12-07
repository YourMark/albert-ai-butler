# Notification center: the simple version

This folder is a complete assignment for a coding agent working in the Albert plugin repository. All paths are relative to this folder.

| File | What it is |
|---|---|
| `ASSIGNMENT.md` | This file: the assignment and the spec. |
| `reference.html` | The target, working. Open with `?state=busy`, `open`, `ignored`, `calm` or `calm-open`. |
| `screenshots/` | The target states. `00-current-build.png` is the build today. |

The page chrome in `reference.html` is a rough stand-in. The status card, the "Needs your attention" card, the bell and the notification panel are the design. For those four, build what `reference.html` shows: its markup, class names, CSS and behaviour. Do not design anything yourself and do not add anything that is not in this file.

## Scope

The notification center and the "Needs your attention" card show two kinds of item and nothing else:

- **Problems** (errors): something is broken.
- **Warnings**: something needs a decision.

A warning can be dismissed. A problem cannot; it disappears when it is fixed.

Everything else goes. Remove it from the build, including its code, strings, styles and tests:

- The "New in Albert" group, news items, their registration and their expiry.
- The neutral dot on the bell and the "seen" state.
- The changelog link on Settings, if it was added.
- "Read more", "Show more", "Ignore" and "Keep them off" text links, the arrows after links, the cross in the panel header, the card footer and "View all notifications".

This may be extended later. Do not prepare for that now.

## Steps

1. Read the repository's `CLAUDE.md`, this file, `reference.html` in all five states and every screenshot.
2. Read the current card, panel, bell and dismiss code.
3. If this folder is not in the repository, move it to `docs/design/notification-center/`. Remove older design folders for this feature, or replace their content with a pointer to this one.
4. Build. Stop and ask only if an add-on hook has to change in a breaking way.
5. Check every point under "Done when" and report what passes, what you assumed and what did not fit the code.

## Where each item shows

| Item | Status card | "Needs your attention" card | Notification panel |
|---|---|---|---|
| Problem that stops assistants connecting | Yes | No | Yes |
| Any other problem | No | Yes | Yes |
| Warning | No | Yes | Yes |

The panel lists problems first, then warnings.

## The item (card and panel use the same component)

```
[icon]  Title ................................................ [x]
        One sentence of explanation
        [ One action button ] ........................... since 1 Dec
```

Take the markup from `item()` in `reference.html` and the CSS from the block headed "Albert notifications".

- **Icon.** Filled circle with "!" for a problem (danger colour). Outlined triangle with "!" for a warning (warning colour). The title also starts with hidden text: "Problem: " or "Warning: ".
- **Title.** One sentence, weight 600.
- **Explanation.** Optional, always visible, muted.
- **Action.** Optional, at most one. WordPress's small secondary button, the same one as "Copy" in "Try asking your assistant". The `.albert-attention__button` rules in the reference only mirror it. A verb phrase, no arrow, no icon.
- **Date.** Optional. Plain faint text at the end of the button row, in a `time` element with `datetime` and the exact date in `title`.
- **Cross.** Only on warnings that are dismissible. Top right of the item, 28px, `aria-label="Dismiss: {title}"`, `title="Dismiss"`. It is the only cross in the card and the panel. In the DOM it is the last element of the item, after the action.
- Every combination must render cleanly: no explanation, no action, no date, no cross.
- The layout is the same at every width.

## Dismissing

Clicking the cross replaces the row in place with one line on the sunken surface: a check icon, "Dismissed. I'll bring it up again only if something changes.", and an "Undo" text button at the end.

- Focus moves to "Undo" and the sentence is announced with `wp.a11y.speak()`.
- "Undo" restores the item, returns focus to its cross and announces "Restored."
- The line stays until the next page load.
- The count in the card, the count in the panel and the bell badge update at once, in both directions.
- Keep the storage and return rules as they are built now. Do not change them in this task.

## The card on the Dashboard

- Header: "Needs your attention" and a count pill. The pill is hidden when no items are left.
- A list of items. No footer.
- Empty state: check icon, "Nothing needs your attention", "Everything is in order, and I'll mention it here when something comes up."

## The status card

When assistants can't connect, it shows the problem's title, its explanation and its action as the same small button at the end. Otherwise it stays as it is.

## The panel

- Opens under the bell. 420px wide, never wider than the viewport minus 24px. Its height is limited to the viewport and the list scrolls.
- Header: "Notifications", a count pill, and a text button "Close".
- One list of items. No groups, no headings inside the list.
- Empty: "Nothing needs your attention."
- It floats above the cards, so it uses a stronger shadow than Albert's two tokens (see `.albert-notifications`). Add it as one overlay shadow token.
- Opening, closing, Escape, click outside and focus return stay as built.

## The bell

| Situation | Badge |
|---|---|
| At least one problem | Danger colour, number of problems plus warnings |
| Warnings only | Warning colour, number of warnings |
| Nothing | No badge |

The number equals the count in the panel header. Accessible name: "Notifications", followed by what applies, for example "Notifications, 1 problem, 3 warnings". No counter in the WordPress admin menu.

## Accessibility (WCAG 2.2 AA), checked on the reference

| Point | Requirement | Reference |
|---|---|---|
| Text contrast | 4.5:1 | Muted text 5.5:1 on white, 5.3:1 on the sunken surface. Dates 4.9:1. Button text 5.6:1. |
| Badge number | 4.5:1 | White on danger 6.3:1, white on warning 5.4:1. |
| Icons, cross, button border | 3:1 | 4.9:1 to 6.3:1. |
| Focus order | Follows meaning | Per item: action, then cross. In the panel: Close, then the items. |
| Focus visible | Always | 2px outline in the admin theme colour, 2px offset. |
| Target size | 24px minimum | Cross, buttons, "Close" and "Undo" are 28px. |
| Names | Say what they act on | "Dismiss: {title}", "Undo: {title}", "Close", the bell with its counts. |
| Level | Never colour alone | Icon shape plus hidden text. The bell's colour is repeated in its name. |
| Reflow | No horizontal scroll at 320px | Button labels may wrap. |
| Motion | None under `prefers-reduced-motion: reduce` | Only colour transitions. |
| Semantics | In the markup | `section` + `h2` for the card, `h2` in the panel, `ul`/`li`, `time[datetime]`, `aria-expanded` and `aria-controls` on the bell. |

Measure contrast again in the plugin on the real tokens.

## Other rules

- One text size, 13px / 20px. Only the card and panel titles are 14px. No uppercase, no coloured stripes, no tinted rows apart from the dismissed line.
- Albert's tokens, with the one new overlay shadow. Logical properties for spacing and position.
- All strings translatable with translator comments for placeholders. Output escaped late. Capability and nonce checks unchanged.
- PHPCS, PHPStan level 7, tests. Hook names as `albert/{module}/{action}`.

## Strings

| Where | String |
|---|---|
| Card | "Needs your attention", "Nothing needs your attention", "Everything is in order, and I'll mention it here when something comes up." |
| Panel | "Notifications", "Close", "Nothing needs your attention." |
| Counts | "%d item" / "%d items" |
| Cross | "Dismiss: %s" (accessible name), "Dismiss" (tooltip) |
| After dismissing | "Dismissed. I'll bring it up again only if something changes.", "Undo", "Undo: %s" (accessible name), "Restored." (announcement) |
| Hidden level text | "Problem: ", "Warning: " |
| Bell | "Notifications", "%d problem" / "%d problems", "%d warning" / "%d warnings" |

Remove every string that is no longer used.

## Done when

- The Dashboard matches `01`, `03` and `04`. The panel matches `02`, `05` and `06`. The card matches `07`.
- In a narrow column the card matches `08` and the panel matches `09`.
- The card and the panel contain only problems and warnings.
- Nothing from the removal list under "Scope" is left in the interface or the code.
- Keyboard: the action gets focus before the cross, focus is always visible, the cross hands focus to "Undo" and back, Escape closes the panel.
- A screen reader hears the level, the title, the action and the result of dismissing and undoing.
- An add-on item with any mix of optional parts renders correctly in the card and the panel.
- Every row of the accessibility table holds in the plugin.
- PHPCS, PHPStan level 7 and the tests pass.
