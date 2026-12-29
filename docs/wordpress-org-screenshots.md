# WordPress.org listing assets

Everything in this folder is deployed to the plugin's SVN `assets/` directory by
`.github/workflows/plugin-assets.yml` on a push to `main`, and by `release.yml`
as part of a tagged release.

This is the only folder that is deployed. A second `.wordpress.org/` (with a
dot) existed until 1.4.0, holding a stale copy of the same four screenshots. It
was created before the deploy action was added, the action requires the
hyphenated name, and nothing ever read the dotted one. It has been deleted.

## Files

| File | Screen |
|---|---|
| `icon-256x256.png` | Plugin icon |
| `screenshot-1.jpg` | Dashboard |
| `screenshot-2.jpg` | Connections |
| `screenshot-3.jpg` | Abilities |
| `screenshot-4.jpg` | Abilities, the review list for new ones |
| `screenshot-5.jpg` | Approvals, with a review open |
| `screenshot-6.jpg` | Notifications, opened on the Skills screen |
| `screenshot-7.jpg` | Skills |
| `screenshot-8.jpg` | Context |

Captions live in `readme.txt` under `== Screenshots ==`, one line per file, in
this order. WordPress.org pairs them by position, so adding a screenshot means
adding a caption in the same place.

## Conventions

- **1280x960, 4:3, JPG at quality 85.** WordPress.org mandates no size. What it
  does say is that wide, short screenshots are hard to read at the directory's
  thumbnail size, which is why these are 4:3 rather than the 3840x1320 the
  pre-1.4.0 set used. JPG keeps each file around 200KB against a 10MB cap.
- **Lowercase filenames**, numbered from 1 with no gaps. Uppercase does not work.
- **Full admin chrome included.** The WordPress sidebar shows where Albert lives,
  which is worth more than the width it costs.
- There is no retina or 2x convention for screenshots. That exists for icons and
  banners only.

## Retaking them

Use a headless browser with a 1280x960 viewport, so nothing needs resizing.

- **Made-up data only.** An invented company on `https://www.example.com`, with invented people on
  `@example.com` addresses. Never a real name, email address or site. The current set shows the
  ceramics studio Willow & Wren.
- **A clean site.** Only Albert and the MCP Adapter plugin, admin in English, avatars off, no notices.
- **Let Albert fill the screens.** Connect a few assistants and have them do some work, so activity and
  approvals are real output.
- **Nothing that looks broken.** No failed actions, and warnings only on screenshots 4 and 6. One blocked
  delete is fine: it shows safe mode.
- The Abilities screen is searched for "post", so Write and Destructive both show.

Last retaken for 1.7.0.
