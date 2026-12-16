---
name: block-editor
description: How to read and write WordPress block-editor content with Albert's structured block format. Read this before creating or editing posts and pages.
metadata:
  version: "1"
  title: "Block editor"
  used_when: "When it creates or edits posts and pages."
  requires: "block_editor"
  abilities: "albert/create-post albert/update-post albert/create-page albert/update-page albert/add-post-block albert/edit-post-block albert/add-page-block albert/edit-page-block albert/create-pattern albert/update-pattern"
---

# Writing WordPress content through Albert

Content is made of blocks. Send Albert block specs in `blocks` and it writes the markup. What
one ability needs is in its own `instructions` (`get-ability-info`); this guide covers what
they share.

## Read first

Read with `albert/view-post` or `albert/view-page`, or where those are switched off with
`core/content-query` and `"include": ["blocks", "editor"]`, and check `editor`:

- `"block"`: write `blocks`, as below.
- `"classic"`: send HTML in `content`. `blocks` and the block abilities are refused there.
  `has_blocks` only says what is stored now; `editor` decides.

`format` is always an array: `["blocks"]` to edit, `["content"]` for the exact stored markup,
`["plaintext"]` or `["markdown"]` to read, `["html"]` for what a visitor sees.

A large post comes in parts. While `_meta.truncated` is `true`, read on with `offset` set to
`_meta.next_offset`. Without a `next_offset` a text was cut short: ask for a smaller `limit` or
one format. With `core/content-query`, pass `"block_window": {}`; each post then carries
`block_window` with the keys of `_meta`. Read on one post at a time, with its id in `where.ids` and
`"block_window": { "offset": <next_offset> }`. Never rewrite a whole post from one part of it.

## Choose the smallest change

| To do | Use |
|---|---|
| Fix a word, price or link | `albert/replace-post-text`, with `search` copied from a `["content"]` read |
| Change one or a few blocks | `albert/edit-post-block`; several in one call with `edits` |
| Add, remove or move a block | `albert/add-post-block`, `albert/remove-post-block`, `albert/move-post-block` |
| Write a new post, or rewrite most of one | `albert/create-post`, `albert/update-post` |
| Copy a whole post | Read `["content"]`, send that string as `content` |

Pages have the same abilities with `page` in the name. `update-*` replaces the whole body; the
block abilities leave every other block exactly as it is.

## A block spec

`name`, `attributes` and, for containers, `innerBlocks`:

```json
[
  { "name": "core/heading", "attributes": { "level": 2, "content": "Opening hours" } },
  { "name": "core/paragraph", "attributes": { "content": "Open <strong>daily</strong>. <a href=\"https://example.com/contact/\">Contact us</a>." } },
  { "name": "core/image", "attributes": { "id": 123, "url": "https://example.com/wp-content/uploads/shop.jpg", "alt": "The shop from the street" } },
  { "name": "core/list", "attributes": { "ordered": true }, "innerBlocks": [
    { "name": "core/list-item", "attributes": { "content": "First item" } }
  ] },
  { "name": "core/buttons", "innerBlocks": [
    { "name": "core/button", "attributes": { "text": "Read more", "url": "https://example.com/about/" } }
  ] },
  { "name": "core/columns", "innerBlocks": [
    { "name": "core/column", "innerBlocks": [ { "name": "core/paragraph", "attributes": { "content": "Left" } } ] },
    { "name": "core/column", "innerBlocks": [ { "name": "core/paragraph", "attributes": { "content": "Right" } } ] }
  ] }
]
```

- **Names:** only those `albert/list-block-types` returns for this `post_type`. For HTML no block
  covers, use `core/html` with the markup in its `html` attribute.
- **Attributes:** the block's own (`albert/get-block-type`), its supports (colour, typography,
  spacing, border, `align`, `anchor`, `className`), and `lock`, `metadata`, `layout`. Any other
  is refused.
- **Centring text:** `"style": { "typography": { "textAlign": "center" } }`, for headings and
  paragraphs alike. `align` is the width and place of the block (`wide`, `full`), not its text.
- **Text** (`content`, a button's `text`, a quote's `citation`) may hold inline HTML.

## Blocks you read carry `html`

A block read without inner blocks has its saved markup in `html`: its text, links and image
source are only there.

- Not changing a block: send it back with its `html` as it was.
- Changing its text, link or image: change it inside `html`. An attribute that says something
  else than the `html` is refused.
- Changing a setting (level, alignment, colour, size): leave `html` out and send all its
  attributes, text included. Old `html` beside a new setting makes the block invalid.
- Cover, Media & Text, File, Verse and most plugin blocks are accepted only with their `html`.
  To copy one that holds other blocks, use the `["content"]` markup.

## Images and links

- `core/image` needs the `id` and `url` of a file in the media library: `albert/find-media`.
  Keep those of existing images unless asked for another image.
- Write `alt` for what the image does in that place; change it later with
  `albert/update-image-alt`.
- A link is a URL. For a page on this site use the `permalink` a read returns (`link` in
  `core/content-query`'s `fields`); never guess one.

## Patterns

Before building a section, a full page, a Cover or Media & Text, look for a ready-made one with
`albert/find-patterns`.

- **Place it as it is:** `albert/add-post-block` with the pattern's `name` as `pattern`. For a new
  page: create it, then add the pattern without `path` and `position`.
- **Change it first:** read it with `albert/view-pattern` and send the changed markup as `content`,
  or as a block's `html`.
- A **synced** pattern is placed as a reference: editing the pattern changes every page that
  shows it. `source: registered` patterns come from the theme or a plugin and are read-only.
- Save a layout worth reusing with `albert/create-pattern`; `synced: true` only when every copy
  must change together.

## When a write reports a problem

- `block_validation_failed`: nothing was saved. The message names the block; fix it and retry.
- `block_issues`: saved, with warnings. Read them and fix what matters.
