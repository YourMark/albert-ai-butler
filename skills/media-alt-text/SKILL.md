---
name: media-alt-text
description: How to write alt text for each place an image is used, based on what the image does there, and what to do when you have not seen it. Read this before setting alt text on any image.
metadata:
  version: "1"
  title: "Image descriptions"
  used_when: "When it adds or changes the description of an image."
  abilities: "albert/update-image-alt albert/update-media"
---

# Alt text, one place at a time

Give each place its own alt text, never one text for all.

1. Call `albert/view-media` with `include_usage: true`. `used_in_more: true`: say there are more.
2. For each place, the first that fits:
   - A `link`: say where it leads.
   - It tells something `heading`, `before`, `after` and `caption` do not: say that, in the
     language of the page.
   - Otherwise: `decorative: true`.
3. Keep alt text that already does this. Only Image blocks and classic content record
   `decorative`; elsewhere an empty alt may be on purpose.
4. Save with `albert/update-image-alt`, the images of one post in one call.

- A place with a `note` cannot be changed with `albert/update-image-alt`: tell the person what
  the note says.
- `shared: true`: write alt text that fits every place the pattern is used.
- `kind: featured_image`: set the media library alt with `albert/update-media`. It changes no
  image already in a post.
- `missing_alt_text` in `albert/find-media` checks only the media library: judge the places.
- Many images: small batches. Say what changed per page; list what you left and why.

## If you have not seen the image

Say you cannot see it. Ask what it shows, or offer drafts marked as guesses. Save only what the
person confirmed. Never make up people, colours or text.
