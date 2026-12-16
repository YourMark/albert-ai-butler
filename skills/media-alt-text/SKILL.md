---
name: media-alt-text
description: How to write alt text for each place an image is used, based on what the image does there, and what to do when you have not seen it. Read this before setting alt text on any image.
metadata:
  version: "1"
  title: "Image descriptions"
  used_when: "When it adds or changes the description of an image."
  abilities: "albert/update-image-alt albert/update-media albert/view-image"
---

# Alt text, one place at a time

Give each place its own alt text, never one text for all.

1. Call `albert/view-media` with `include_usage: true`. `used_in_more: true`: say there are more.
2. For each place, the first that fits:
   - A `link`: say where it leads.
   - It tells something `heading`, `before`, `after` and `caption` do not: say that, in the
     language of the page.
   - Otherwise: `decorative: true`.
3. Keep alt text that already does this. An empty alt may be on purpose even without
   `decorative: true`.
4. Save with `albert/update-image-alt`, the images of one post in one call.

- `kind: featured_image` or `gallery_shortcode`: these show the media library alt; set it with
  `albert/update-media`. It is one text for all such places, so describe the image itself; step 2's
  link and decorative rules do not apply. It changes no image already in a post.
- Any other place with a `note` cannot be changed with `albert/update-image-alt`: tell the person
  what the note says.
- `shared: true`: the text shows in more than one place; write one that fits each.
- `alt_applies_to`: one text goes to that many images. If they are different images, tell the
  person to give the pattern's images different names.
- `missing_alt_text` in `albert/find-media` checks only the media library: judge the places.
- Many images: small batches. Say what changed per page; list what you left and why.

## Look before you describe

Look at each image with the `albert-view-image` tool, called as a tool of its own, and
describe only what you see. No picture came back, or the tool is not there: say so, ask what
it shows, and save only what the person confirmed. Never make up people, colours or text.
