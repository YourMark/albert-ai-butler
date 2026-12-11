---
name: menus
description: How to find the menu visitors actually see, and change it without editing an unused one. Read this before changing any menu.
metadata:
  version: "1"
  title: "Menus"
  used_when: "When it changes a menu."
  abilities: "albert/add-menu-item albert/update-menu-item albert/move-menu-item albert/remove-menu-item"
---

# Changing the menu visitors see

A site can hold two kinds of menu. **Classic menus** are shown in the locations of a classic
theme. **Navigation menus** are shown by a block theme. A site that moved to a block theme
often still has its old classic menus, and changing those changes nothing a visitor sees.

## Find it first

Start with `albert/find-menus`:

- `visible` and `shown_in` say whether visitors see a menu, and where. Change only a menu that is
  visible, unless the person asked for that one knowing it is not shown, or is about to show it.
- `header` says what a block theme's header shows:
  - `type: block`: a navigation menu. With `fallback: true` the header names none and shows the
    newest one, so publishing a new menu would replace it.
  - `type: inline`: links in the template itself. Albert cannot change those; point the person to
    Appearance > Editor.
  - `type: none` with `fallback: true`: WordPress makes the menu when the header is first shown,
    from the classic menu `summary` names, or else from the pages.
- On a classic theme `header` is always `none`: look at `shown_in`.

Then read the items with `albert/view-menu`: its `id` as `menu_id`, and `menu_type` `classic` or
`block`.

## Change it

| | Classic menu | Navigation menu |
|---|---|---|
| The item | `menu_item_id` | `menu_type: "block"`, `menu_id` and `path`, such as `[1, 0]` |
| A new parent | `parent_item_id` | `parent_path`; `[]` is the top level |

- **Paths shift after every change.** Take the next one from the `items` in the result, not from
  an earlier read.
- Link to a page, post or category by its id (`post_type` or `taxonomy` with `object_id`), not as
  a `custom` link: it then follows when the address changes.
- Removing an item moves its sub-items up a level.
- Items marked `automatic` come from a page list that shows every page. Changing one turns the
  list into separate links, and new pages no longer appear by themselves: tell the person.
- A search box or other block in a navigation menu can be moved or removed, not changed.
- `albert/create-menu` and `albert/assign-menu-location` are for classic themes only; a block
  theme's header does not read them. `previous_menu` in the result undoes a location change.

## Afterwards

When the result has `visible: false` or a `notice`, tell the person in plain words. Say which
menu you changed and where it appears, so they can check it.
