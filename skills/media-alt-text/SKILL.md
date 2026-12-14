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

The same image can be decoration on one page, information on another and the name of a link
on a third. Never write one alt text and use it for every place.

1. Call `albert/view-media` with `include_usage: true`. `used_in` lists each place with the
   text around it. `used_in_more: true`: there are more places than listed, so say that.
2. Decide per place what the image does there, in this order:
   - It is a `link`: say where it leads, not what it looks like.
   - It tells something `heading`, `before`, `after` and `caption` do not: say that, in the
     language of the page. Not what the caption already says.
   - It only sets the mood, or repeats the text: `decorative: true`. Only Image blocks and
     classic content record that; elsewhere an empty `alt` may already be on purpose.
3. Leave an alt text that already does this. Write the others with `albert/update-image-alt`,
   the images of one post in one call.

A place with a `note` and no `occurrence` shows the file without an `<img>`, as a video or a
fixed cover background: it has no alt text to set.

`kind: featured_image` has no alt text of its own: themes show the media library's, set with
`albert/update-media`. That one is also only the start for new places; it changes no image
already in a post.

## Look before you describe

A file name, a title and the text around it tell what the image is for, not what it shows.
Look at each image you describe with the `albert-view-image` tool, called as a tool of its
own, and describe only what you see. No picture came back, or the tool is not there: say
so, ask what it shows, and save only what the person confirmed. Never make up people,
colours or text.

## Many images

`missing_alt_text` in `albert/find-media` checks only the media library. A file it lists can
be fine where it is used, and a file it leaves out can lack alt text in a post. Judge the
places. Work in small batches, say what you changed per page, and list what you left and why.
