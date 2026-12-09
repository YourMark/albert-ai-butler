---
name: safe-changes
description: Which deletes on this site can be undone, what to do when a change is held for approval, and why masked values are never written back. Read this before any update or delete.
metadata:
  title: "Safe changes"
  used_when: "Before it updates or deletes anything."
  abilities: "albert/update-post albert/update-page albert/update-media albert/update-term albert/update-pattern albert/update-menu-item albert/update-user albert/delete-post albert/delete-page albert/delete-media albert/delete-comment albert/delete-term albert/delete-pattern albert/delete-menu albert/delete-user"
---

# Changing a live site safely

Every change you make is live at once, for every visitor. This is what Albert does with
deletes, held changes and personal data.

## Trash first

Posts, pages, patterns and comments go to the trash unless you send `force`. The trash is
the undo: the person can restore from wp-admin. Do not send `force` unless the person asked
for a permanent delete in those words.

Media files, terms, menus and users have no trash. Their delete is permanent. Before you
delete one, say what depends on it: a deleted image leaves broken images in posts, a deleted
category is taken off every post that had it, a deleted user hands their posts to someone else.

## Held is not done

On many sites, safe mode holds deletes and other risky changes until a person approves them
in wp-admin. The error you get says so. Beyond what it says:

- Do not reach the same result another way, such as emptying a post instead of deleting it.
  The hold is the site owner's choice.
- Do not do the next steps that depend on it. Say what you will do once it is approved.

## Personal data

Some results come back masked, such as `j***@e***.com` or a name replaced by a number. A
masked value is a stand-in, not the real value. Never write one back into a field.
