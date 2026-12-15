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

**Classic menus** show in a classic theme's locations, **navigation menus** in a block theme.
Old classic menus often remain after a switch to a block theme; changing them changes nothing
visitors see.

## Find it first

Start with `albert/find-menus`:

- `visible` and `shown_in` say whether visitors see a menu, and where. Change only a visible
  menu, unless the person asked for that one knowing it is not shown.
- `header` says what a block theme's header shows:
  - `type: block`: a navigation menu. With `fallback: true` the header names none and shows the
    newest, so publishing a new menu would replace it.
  - `type: inline`: links in the template. Albert cannot change those; point to Appearance > Editor.
  - `type: none` with `fallback: true`: WordPress builds the menu on first view, from the classic
    menu `summary` names, or else from the pages.
- On a classic theme `header` is always `none`: look at `shown_in`.

Then read the items with `albert/view-menu`.

## Change it

- A classic menu item is `menu_item_id`, its new parent `parent_item_id`. A navigation menu item
  is `menu_type: "block"`, `menu_id` and `path` such as `[1, 0]`, its new parent `parent_path`
  (`[]` is the top level).
- **Paths shift after every change.** Take the next one from the result's `items`.
- Link to a page, post or category by `object_id`, not as a `custom` link, so it follows when the
  address changes.
- Items marked `automatic` come from a list of every page. Changing one turns it into separate
  links, and new pages no longer appear by themselves: tell the person.
- A search box or other block in a navigation menu can be moved or removed, not changed.
- `albert/create-menu` and `albert/assign-menu-location` are for classic themes only.

## Afterwards

When the result has `visible: false` or a `notice`, tell the person. Say which menu you changed
and where it appears, so they can check it.
