# Albert

![Requires PHP](https://img.shields.io/badge/Requires%20PHP-8.2+-blue)
![Requires WordPress](https://img.shields.io/badge/Requires%20WordPress-7.1+-blue)
![Tested up to](https://img.shields.io/badge/Tested%20up%20to-7.2-blue)
![License](https://img.shields.io/badge/License-GPL--2.0--or--later-green)

**The easiest, safest way to connect Claude, ChatGPT and other AI assistants to WordPress, built on WordPress's own MCP Adapter.**

## Safe by default

- **Deletions wait for you.** Safe mode is on from the start. Permanently deleting content, creating or changing a user account, or changing a key site setting waits for your approval, and the assistant cannot approve its own request. Ordinary edits to posts and pages go ahead without approval.
- **Signed in, never handed a password.** Assistants connect with OAuth: short-lived tokens you can revoke, and no password or API key ever given to an AI company.
- **No middleman.** Your assistant talks to your site directly. Albert has no servers of its own in between.
- **No tracking.** Albert sends nothing about your site or your usage anywhere.
- **Personal data hidden by default.** Whatever your assistant looks up, from any plugin, email addresses, phone numbers and IP addresses are masked. Albert's own user, customer and order tools mask names and postal addresses too. New sites start on Strict.

What Albert stores and for how long is listed under Privacy Policy in [readme.txt](readme.txt).

## Description

Connect your AI assistant to your site once, and it writes, edits and files your content directly, in real WordPress blocks, inside limits you set.

**The easiest and safest way to use the WordPress MCP Adapter.** The MCP Adapter is WordPress's own way for AI assistants to reach a site, and on its own it leaves setup, sign-in and permissions to you. Albert adds them:

- **Guided setup.** Click Connect an assistant, say where your site runs and which app you use, and Albert shows that app's exact steps, then tells you the moment the connection works. Sites that only run on your computer work too.
- **A proper sign-in.** OAuth 2.0 with short-lived tokens you can revoke.
- **You choose who may connect.** Only the people on your list can approve an assistant, and Send setup link emails them a link to the steps.
- **Approval before anything is deleted.** Safe mode holds permanent deletes, new or changed user accounts, and key settings until you approve them.
- **Skills.** Short guides that teach your assistant how you work. Albert brings its own, and you can write yours.
- **Real blocks, block patterns and your site's own context**, so the assistant's work fits your site.

## Works with your plugins

Albert is not limited to its own abilities. Plugins that offer abilities to AI assistants through the WordPress Abilities API show up on Albert's Abilities screen, where you choose which ones your assistant may use over the same connection. Many of the plugins you already run do:

**SEO**
- [Yoast SEO](https://wordpress.org/plugins/wordpress-seo/)
- [Rank Math SEO](https://wordpress.org/plugins/seo-by-rank-math/)
- [All in One SEO](https://wordpress.org/plugins/all-in-one-seo-pack/)
- [SEOPress](https://wordpress.org/plugins/wp-seopress/)
- [SiteSEO](https://wordpress.org/plugins/siteseo/)
- [SureRank](https://wordpress.org/plugins/surerank/)
- [Broken Link Checker by AIOSEO](https://wordpress.org/plugins/broken-link-checker-seo/)

**Forms**
- [Gravity Forms](https://www.gravityforms.com/)
- [WPForms](https://wordpress.org/plugins/wpforms-lite/)
- [Fluent Forms](https://wordpress.org/plugins/fluentform/)
- [Formidable Forms](https://wordpress.org/plugins/formidable/)

**Page builders**
- [Elementor](https://wordpress.org/plugins/elementor/)
- [Ultimate Addons for Elementor](https://wordpress.org/plugins/header-footer-elementor/)
- [Premium Addons for Elementor](https://wordpress.org/plugins/premium-addons-for-elementor/)
- [Page Builder by SiteOrigin](https://wordpress.org/plugins/siteorigin-panels/)
- [SiteOrigin Widgets Bundle](https://wordpress.org/plugins/so-widgets-bundle/)

**Custom fields**
- [Advanced Custom Fields (ACF)](https://wordpress.org/plugins/advanced-custom-fields/)
- [Secure Custom Fields](https://wordpress.org/plugins/secure-custom-fields/)
- [Meta Box](https://wordpress.org/plugins/meta-box/)

**E-commerce**
- [WooCommerce](https://wordpress.org/plugins/woocommerce/)
- [Cart Abandonment Recovery for WooCommerce](https://wordpress.org/plugins/woo-cart-abandonment-recovery/)

Want your assistant to manage orders, products, coupons and reports too? [Albert for WooCommerce](https://albertwp.com/add-ons/albert-for-woocommerce/) adds 21 store abilities on top of these.

**Search**
- [Search & Filter Pro](https://searchandfilter.com/)

**Analytics and tracking**
- [Koko Analytics Pro](https://www.kokoanalytics.com/)
- [PixelYourSite](https://wordpress.org/plugins/pixelyoursite/)

**Performance and media**
- [Imagify](https://wordpress.org/plugins/imagify/)
- [ShortPixel Image Optimizer](https://wordpress.org/plugins/shortpixel-image-optimiser/)
- [SpeedyCache](https://wordpress.org/plugins/speedycache/)

**Security, backups and activity**
- [Jetpack](https://wordpress.org/plugins/jetpack/)
- [Akismet Anti-spam](https://wordpress.org/plugins/akismet/)\*
- [BackWPup](https://wordpress.org/plugins/backwpup/)
- [Simple History](https://wordpress.org/plugins/simple-history/)
- [Disable Comments](https://wordpress.org/plugins/disable-comments/)

**Email**
- [GoSMTP](https://wordpress.org/plugins/gosmtp/)

\* Exposes its abilities to assistants only after you switch that on in the plugin's own settings.

What an assistant can do with each plugin is decided by that plugin. Albert adds the controls around it: you choose on the Abilities screen which abilities are switched on, and the assistant only ever acts as the WordPress user who approved the connection, with that user's permissions. [Albert Premium](https://albertwp.com/add-ons/premium-service/) adds per-role and per-user rules for every ability, these plugins' included. Missing a plugin you use? Its abilities appear on the Abilities screen as soon as it registers them.

## Requirements

- **WordPress**: 7.1 or higher
- **PHP**: 8.2 or higher (8.3+ recommended)
- **WooCommerce**: 11.0 or higher (if WooCommerce integration is used)
- **MySQL**: 8.0+ or MariaDB 10.5+
- **HTTPS**: required for OAuth
- **Permalinks**: any setting other than Plain

## Installation

### Via WordPress Plugin Directory

1. Install through the WordPress plugin directory
2. Activate the plugin through the 'Plugins' menu in WordPress

### Manual Installation

1. Download the plugin files
2. Upload the `albert-ai-butler` folder to `/wp-content/plugins/`
3. Activate the plugin through the 'Plugins' menu in WordPress

## Development

### Setup Development Environment

1. Clone this repository
2. Navigate to the plugin directory:
   ```bash
   cd wp-content/plugins/albert-ai-butler
   ```
3. Install dependencies:
   ```bash
   composer install
   ```

### Code Standards

This plugin follows WordPress Coding Standards. Check your code:

```bash
composer phpcs
```

Automatically fix code standards issues:

```bash
composer phpcbf
```

### Running Tests

```bash
composer test
```

The add-ons' suites run against this checkout with `bin/test-addon.sh <add-on folder> [unit|integration|all]`. CI does the same for every pull request (`.github/workflows/cross-plugin.yml`).

Block markup is checked in the real editor with `WP_CLI="herd php ~/bin/wp-cli.phar" npm run test:editor` (`WP_CLI` defaults to `wp`): it serializes `tests/Editor/cases.php` on the local site and requires `wp.blocks.parse()` to find every block valid.

## Architecture

The plugin uses a modern, modular architecture:

- **Singleton Pattern**: Main Plugin class ensures single instance
- **Hookable Interface**: Clean hook registration pattern
- **Component System**: Modular, extensible components
- **PSR-4 Autoloading**: Composer-based autoloading
- **Type Safety**: Full PHP type declarations

See `AGENTS.md` and `.claude/rules/` for architecture notes.

## License

This plugin is licensed under GPL v2 or later.

## Credits

Developed by Mark Jansen, Your Mark Media
Website: https://yourmark.nl

## Changelog

### 1.7.0

Your assistant learns how you work: write your own skills, let it look at an image, and get ready for the abilities WordPress 7.2 brings. This update also closes a way personal details of administrators could be looked up.

**Features**

- **Plugins.** Your assistant can list the installed plugins with their versions, which are active and which have an update waiting, using what WordPress already learned at its last update check. It also knows which versions of Albert and the MCP Adapter the site runs, so a bug report no longer needs a trip to the Plugins screen.
- Write your own skills in Albert > Skills, short guides your assistant reads for one kind of task: start with an empty page or from an example (House style, Page recipes, Hands off). Upload a skill as a single .md file in the Agent Skills format, or download any skill in the same format. A file never grants an assistant extra permissions.
- Edit any skill, also Albert's and an add-on's: its name, when it is used, its text and the abilities it is sent along with. Albert's own version stays available to go back to. When the maker updates a text you changed, choose theirs or keep yours.
- Albert's skills have a version number. When an update of Albert changes a skill whose text you edited, a warning says which skill and what changed, so you can keep your text or take Albert's. A skill you did not edit follows the update without a notification. A skill you edited says who edited it and when, and Compare shows your text beside Albert's with the differences marked.
- Switch any skill on or off from the Skills list, and see a short reason when a skill cannot be used now. Each skill keeps a history of the versions you saved.
- The Abilities screen shows the skills sent along with each ability, and lets you link or unlink your own skills there.
- Skills reach your assistant right before it uses the abilities they are about: a short guide comes in full, a longer one, such as the block editor guide, as a pointer to read it first.
- **Native skills.** Assistants that support MCP skills, such as Claude Code, now list and load Albert's skills as their own. Every other assistant gets the same skills as before.
- When a skill from your site contradicts a skill your assistant already has, it is told to do what you asked, or to ask you when the difference matters.
- A skill's page shows which of its abilities are switched off or not on this site, so you see why a skill is not offered.
- **Alt text for each place.** The same image can be decoration on one page, information on another and a link on a third. Your assistant now sees what surrounds the image in each place and gives each its own alt text, or marks it as decorative, without touching the rest of the page. That includes an image that has its own alt text in one use of a synced pattern. Where a place shows the media library's alt text, such as a featured image or a [gallery] shortcode, your assistant says so. A skill tells it how to choose, and to ask you what an image shows when it cannot look at it.
- **Your assistant can look at an image.** With View Image switched on, it sees the picture itself, so alt text describes what is really in it instead of what the file name suggests. The picture goes to your assistant's provider as it is, people in it included, so it is off until you switch it on. Camera data such as the location is removed first.

**Improvements**

- Updating a user, term or pattern without changing anything no longer reports a success: the result says nothing changed. For these and for posts and pages, your assistant is told up front which fields count as a change.
- Every skill your assistant can read as a prompt is also in its skills list, and a skill about abilities that are all switched off is no longer offered.
- When a change is held for your approval, your assistant is also told not to reach the same result another way, and to wait with the steps that depend on it.
- The block editor and menus guides are much shorter, so your assistant has more room for your question. The block editor guide now also says how to centre text, which assistants often got wrong.
- Context comes before Skills in the Albert menu: first what your assistant always knows, then the guides it reads for a task.
- Site Health > Info lists what each connected assistant reports about itself: its app and version, the protocol version it speaks and whether it supports skills.
- The connection guides match how each app connects today. ChatGPT now uses Add custom MCP server instead of Developer mode, which ChatGPT removed, and says which plans can add one. On a site that only runs on your computer, the ChatGPT desktop app has its own steps and can connect; only ChatGPT on the web and phone needs a public site. Claude uses its new Customize menu and warns when the site's address has its own port number.
- The Claude Desktop install file is much smaller, and so is Albert: it now carries Albert's own small connector instead of a general-purpose one. A file you installed before keeps working as it is. To switch, download the file again from Connections and install it: Claude Desktop asks you to approve the connection once, and after that it stays connected across restarts.
- Anyone on your site can be allowed to connect an assistant, also someone whose role cannot edit content, such as a custom read-only role. Search by name, email or ID finds everyone; before you type, only people who can edit content are suggested. When more people match than the list shows, it says so. The assistant of someone who does not work on the site, such as a customer, does not receive your site instructions, your skills or the versions of WordPress, PHP, WooCommerce and your theme.
- Your assistant only sees the abilities your account may run. Abilities it cannot run are left out of the list and of its suggestions. Asking about or running one by name still answers as before, with the reason it was refused.
- On WordPress 7.2, your assistant can get one tool per job: Switch moves you from Albert's View User and Find Users to WordPress's Query Users, and from Albert's post and page abilities to Query Content. Albert's keep working for anything that calls them by name. Nothing moves on its own.
- Privacy mode covers the user and content searches WordPress 7.2 adds: people's names, usernames, email addresses and websites are masked just as in Albert's own user search, and a post's author is masked too. WordPress's own "Get User Information" ability now masks the connected user's profile in the same way.
- The plugin download is about 800 KB smaller, and the Abilities and Skills screens load about 2 MB less code.
- New abilities stay on a review list until you switch them on or off, or mark them as reviewed to keep them off. The Abilities screen can list just those, with a count and Undo, and Needs your attention links there. The notice about new abilities on every admin screen is gone.
- At the start of a conversation, an administrator's assistant is told how many abilities await review and where to review them.
- When the endpoint address set in your site's code can't be used, Needs your attention names the address, says why (for example "it uses port 3000, which WordPress doesn't allow") and links to Connections, which gives the same reason, as does the address card on the Dashboard. Assistants still connect through the site's own address, so it is now a warning you can dismiss.
- The item about skills your assistant can't reach says which ability it switches on.
- Problems and warnings now have one home: a bell right after Albert's tabs opens a list of them on every Albert screen, problems first. Needs your attention on the Dashboard lists the same items in the same order, and when assistants can't connect, the status card says so in its heading. What you resolve on the Abilities or Skills screen leaves the bell and the list at once.
- The request to install the MCP Adapter plugin is in that list too, instead of in a separate notice above every Albert screen. The Plugins screen and Site Health still show it.
- From version 1.8.0, Albert no longer includes its own copy of the MCP Adapter, the part it uses to talk to AI assistants. Without the MCP Adapter plugin from WordPress.org, assistants cannot connect after that update. In this version everything keeps working. Until the plugin is active, the request to install it leads the warnings and names the version, and an administrator's assistant mentions it in the chat too.
- Every notification says how long ago it appeared, in WordPress's own words ("3 hours ago"). Albert notes when it first saw each one, and starts over when one goes and comes back.
- Notification buttons name what they do, without an article or a count: "Review new abilities", "Change permalinks", "Install and activate MCP Adapter". The count is in the title.
- Labels such as Deprecated and an ability's Read or Write follow its name on the same line, on the Abilities screen and in an ability's panel, instead of sitting above or below it.
- Dismissing a warning now hides it for the whole site until its state changes, for example when another ability arrives, instead of for one person for 90 days. A dismissal made before this update carries over to the whole site.
- On the review list, one bar above the abilities says how many new ones are off, with Mark all as reviewed. Select abilities and the same bar shows how many of the list you selected, the bulk actions as buttons and Clear selection. Every count in the Abilities summary line (registered, enabled, new) is a link that shows that list in place, and the one showing is plain text. The review list opens from the summary line, the Dashboard and notifications only; the toolbar's Status filter keeps All, Enabled and Disabled. When nothing matches, the list says which filters hide everything and offers Clear filters. Once nothing is left to review, the review list says so and offers Show all abilities.
- Buttons follow one order of importance across Albert. Actions repeated per item, such as a notification's button and Copy beside each prompt, and Enable all and Disable all are quieter text buttons; Switch it on in the Premium card is no longer a filled button.
- An ability you switch on or off on the review list, or in a list filtered by status, stays in view with its new state until you filter, sort or search again, so a slip can be seen and undone. Switching a new one back puts it back on the review list.
- A row marked as reviewed slides out of the review list and the rows below close the gap, so you can see which one went. With reduced motion switched on, it just goes.
- Once your site runs WordPress 7.2, which brings the replacements, deprecated abilities say so: a Deprecated badge on the Abilities screen with what replaces them, and one warning in the notification center for all of them. Your assistant is told only where it can use the replacement, at most once a month per connection. They keep working exactly as before until a future release removes them. The warning links to the Abilities screen's Deprecated filter, where each ability offers Switch to its replacement, in its row and its panel, or to switch it off. Dismissed, it comes back when another one is switched on again or a replacement becomes ready.
- From WordPress 7.2, View User is deprecated and will be removed in a future release. It keeps working until then. Your assistant is pointed to WordPress's Query Users, which returns everything View User does to anyone who may edit users, once Query Users is switched on (not on multisite). If your own skills or instructions name View User, change them to Query Users once your site runs WordPress 7.2.
- On WordPress 7.2, assistants connected through Albert can search WordPress's Query Users by name or username, and Query Content by text, by category or tag, and in the order they ask. Query Content can also return a post's blocks (with the addresses Albert's block editing takes), its text as Markdown, plain text or HTML, its categories and tags, featured image, template and other details, and read a long post in windows. Everything else on your site sees WordPress's abilities exactly as WordPress ships them.
- From WordPress 7.2, Find Users, Find Posts, Find Pages, View Post and View Page are deprecated and will be removed in a future release. They keep working until then. Your assistant is pointed to Query Users or Query Content, as Albert's connection extends them. Find Users only where Query Users shows the same (not for a site administrator on a network), and the post and page abilities once Query Content is switched on.
- Switch moves you from deprecated abilities to their replacement in one step. A dialog shows what switches on, what switches off (for Query Users that is View User and Find Users together) and, with Albert Premium, which permission rules it can copy and which to set by hand. It also offers to link your own skills on those abilities to the replacement, so your assistant keeps getting them. Undo puts the switches back; rules copied to a replacement that was already on stay, and so do skill links. On a single site, Switch turns View User and Find Users off for everyone, including roles Query Users shows less to, and the dialog says so. On a network, Find Users offers no Switch: turning it off would reach site administrators too. Nothing switches on its own: Query Content, and Query Users while Albert Premium has rules, stay off until you choose.
- Privacy mode now decides how a user search uses email addresses, in Find Users and Query Users. On Balanced an address only matches when it is complete, so "@gmail.com" lists nobody. On Strict a search with an @ finds nobody, and your assistant is told why. On both, where usernames are email addresses, part of one, such as "gmail.com", does not find them either. Off works as before.
- With Albert Premium 1.1.0 or later, a search term for users, customers or comments no longer ends up in its activity log, also when the call is refused.
- On a WooCommerce store, an order note that WooCommerce emails to the customer now waits for your approval in safe mode, because an email cannot be unsent. The approval shows the note and the order. A private note still goes through.
- Safe mode is ready for the settings writer WordPress is planning: when it arrives, a change to your site's settings through it waits for your approval.

**Fixes**

- A block sent with an alignment it does not offer, such as a centred paragraph through `align`, is refused with the right way to centre text, instead of being saved as a block the editor reports as broken.
- Assistants can connect on servers whose OpenSSL has no default configuration file, such as Local and many Windows setups. Before, sign-in failed with "Invalid key supplied".
- Another plugin's ability that declares its options in a common shorthand no longer stops Albert from working on the Balanced privacy setting.
- On the Abilities screen the toolbar, the selection bar, the rows and the footer start on one line, in every layout.
- Your assistant can use the HTML your posts allow in category, tag and other term descriptions, such as paragraphs, headings, lists and images, and renaming a term no longer removes HTML already in its description. Scripts and other unsafe code are removed, whoever is connected. WordPress itself still strips most of this HTML when someone edits the term in wp-admin, unless your site changed that.
- On a network, a user your assistant creates no longer also gets an email that their password was changed.
- Your assistant now finds every user your account may list. Before, Find Users left out people you may see but not edit, without saying so: a shop manager missed administrators and other staff, and a site administrator on a network saw only their own account.
- On a network, a site administrator now finds the site's users when choosing who may connect an assistant. Before, the search came up empty for anyone but a network administrator.
- On a WooCommerce store, someone you allowed who cannot edit content, such as a customer, can now open Albert's setup and approval links. Before, WooCommerce sent them to My Account.
- Searching users by the administrator role no longer waits for approval in safe mode. A search only finds people; it gives nobody a role.
- When the server cannot create the keys that sign sign-ins at all, administrators see why on Albert's screens and the Plugins screen, and the sign-in window says so instead of showing a library error.
- Assistants can connect to a site in a subdirectory, such as example.com/shop/, when the main site on that domain also runs Albert. Update Albert on the main site, then connect the assistant again.
- Every i-button looks and works the same on all of Albert's screens: the same light box, size and place. On phones the box stays on the screen.
- Marking an image as decorative while it still had alt text reported success, but screen readers kept reading the old text. The change is now refused with an error that points your assistant to `albert/update-image-alt`.
- The instructions for uploading media by link named a field that does not exist, so an assistant that followed them got an error.
- View Post and View Page gave the blocks of a window past the first block the wrong addresses, so editing one by its address could change another block. Addresses now count from the start of the post.
- On a phone, Albert's tabs no longer sit under the WordPress admin bar, so every tab can be tapped.
- On a WooCommerce store, Find Orders no longer fails as soon as the list reaches a refund. Refunds are no longer counted as orders.
- A Custom HTML block your assistant sends with its HTML in the block's own `content` field is saved, instead of reporting success and saving it empty.
- HTML your assistant sends as `content` keeps its words apart when the text wraps over several lines, and preformatted code keeps its line breaks and indentation.
- Editing a block with new markup for the blocks inside it now saves those, instead of keeping the old ones without saying so.
- Adding a citation to a quote puts it below the quoted text, not above it.
- Disconnecting your own assistant on the Connect screen also works when an administrator signed it out just before. Before, it reconnected within the hour.
- When your assistant sends wrong input, it is told which fields an ability accepts, and that an ability is switched off, also with version 0.7.2 or later of the MCP Adapter plugin.
- On a server whose database does not run in UTC, the times on the Connect and Connections screens and an ability's last use are right. Before, they were off by the time difference.
- Assistants that leave out the MCP protocol version after connecting no longer get an error: the bundled MCP Adapter is updated to 0.7.3.

**Security**

- Personal details only show to people who may edit that person: the login, email, first and last name, role and registration date in View User and Find Users, and the address and phone number too in View Customer and Find Customers on a WooCommerce store. Before, the assistant of a shop manager, or of a site administrator on a network, could look up an administrator. The display name, which your site shows under what someone writes, stays. Your own details still show, and so do buyers who do not work on the site.
- Someone who does not work on the site, such as a customer you let connect, gets posts and pages as your site shows them, not as they are stored. The stored text can hold what a membership plugin or a shortcode keeps from visitors.
- Searching customers on a WooCommerce store follows your privacy setting like searching users does: part of an email address no longer finds anyone on Balanced or Strict.
- Privacy mode now also masks personal data that another plugin's ability returns as objects, such as database rows.

**Developer**

- For a user who does not work on the site (`SiteContext::for_editors()`) and cannot edit the post, `albert/view-post`, `albert/view-page`, `albert/find-posts`, `albert/find-pages` and the content `include` adds to `core/content-query` hold the content through `the_content`, not the stored markup (`ProtectedContent::for_reader()`).
- `KeyManager::get_private_key()` and `get_public_key()` throw `Albert\OAuth\Server\KeyGenerationFailed` when the keys cannot be created, instead of returning an empty string. Albert's own callers catch it. Code that calls them directly should catch it too.
- Restoring a revision says up front what comes back (the title, content, excerpt and any fields the site keeps in revisions) and what stays as it is, so your assistant does not promise more.
- `albert/safe_mode/held` passes the stored hold, a `PendingAction` or null, as a second argument. Listeners that take one argument are unaffected.
- New ability `albert/update-image-alt` sets the alt text of one or more images in a post, each by `path` and `occurrence`, or marks them as decorative. It also covers Cover, Media & Text and classic content. `albert/view-media` with `include_usage` returns those places, each with its alt text, link, caption, heading and the text around it.
- New ability `albert/view-image` returns the image itself as an MCP image block, at most 1024 pixels on its longest side. It is its own tool, `albert-view-image`, beside the three meta-tools: through `execute-ability` an image would arrive as text, so that call is refused with the tool to use. It starts from an uncropped size WordPress already made when the original is larger, turns the picture upright, and always sends a new copy without camera data such as a location, as JPEG, PNG, GIF or WebP; an image kept only as AVIF or HEIC that the site cannot convert is refused by name. An environment policy does not switch it on.
- `albert/update-image-alt` also sets the alt text an image has in one use of a synced pattern (pattern overrides), addressed by `path` and the new `override` field. `albert/view-media` lists those places with `override`, places inside a synced pattern with `shared: true`, and `[gallery]` shortcodes as `gallery_shortcode`.
- New filter `albert/media/usage` lets an add-on add places to the `used_in` of `albert/view-media`, such as a product gallery. Albert keeps an added place only when it has a `note` and its post is one the user may read, and removes `occurrence` and `override`: `albert/update-image-alt` changes only places Albert found itself.
- Albert reports a result that fails validation with the error code WordPress itself uses: `ability_output_schema_mismatch` or `ability_output_rejected` from WordPress 7.3, `ability_invalid_output` before it. This applies to the activity log and to privacy mode's check of the unmasked result.
- Skills are Agent Skills folders, `skills/<name>/SKILL.md`, with Albert's own keys under `metadata`: `requires`, `abilities` (the abilities a skill belongs to), `priority`, and for people `title`, `used_when`, `changed` and `version`. `albert/skills/registry` takes the same keys. `SkillCheck::problems()` checks a skill file in an add-on's tests.
- New filter `albert/skills/conditions` lets an add-on add preconditions a skill can require.
- A skill file's summary may span several lines (`>`, `|` or an indented next line) and use escaped quotes, and a file that starts with a byte order mark is read.
- Deprecated: `albert/skills/files`. It still starts from Albert's own files, passed at their 1.6.0 paths (`skills/block-editor.md`), so removing or replacing one still works. Extra files now join the skills registry, so they are in the skills index as well as the prompts, and are offered as before, without their `requires`. Register skills through `albert/skills/registry` instead.
- New filter `albert/skills/available` lets an add-on withhold a skill from a user or connection. It can only narrow what Albert offers.
- Owner skills and edits of other skills are stored in a private `albert_skill` post type with revisions, and switched-off skills in `albert_disabled_skills`. Neither, nor a skill's revisions, can be written or deleted over an assistant connection, and the revision abilities treat a skill post as not found; uninstall removes both. A refused write fires `albert/safe_mode/skill_write_blocked`.
- New filters `albert/skills/templates` (add starting texts for new skills) and `albert/skills/editable` (refuse edits to a skill with a reason; never consulted by the on/off switch), and the action `albert/skills/changed` (slug, what changed, user) for every change the owner makes to a skill.
- Abilities screen rows carry `skills`, the skills sent along with that ability; the payload carries `ownSkills`.
- New filter `albert/skills/ability_links` and action `albert/skills/served`.
- New filter `albert/skills/native` turns native MCP skills (the `io.modelcontextprotocol/skills` extension, for clients on protocol 2026-07-28) off. They stand down by themselves when the MCP adapter serves the extension.
- Removed: the bundled mcp-remote build and its `tools/claude-desktop/` build project. The Claude Desktop bridge is now plain Node.js modules in `assets/claude-desktop/` with no dependencies, tested with `npm run test:bridge`. It keeps its sign-in in `~/.albert-ai-butler/claude-desktop/`. `ClaudeDesktopBundle::BRIDGE_VERSION` is deprecated: use `ClientSetupGuides::MCP_REMOTE_VERSION`.
- The root `/.well-known/oauth-authorization-server/<path>` and `/.well-known/oauth-protected-resource/<path>` URLs answer only for this site's own issuer or MCP endpoint path. Another Albert path on the domain, such as a subdirectory install, a subsite or `/nl/`, gets a 302 to the metadata route at that path. Anything else is a 404.
- Discovery on Albert's server, and the suggestions for an unknown name, leave out abilities the connected user may not run, checked without input. `get-ability-info` and `execute-ability` answer as in 1.6.0. Another plugin's ability whose check needs input to answer, such as WooCommerce's for one product or order, stays listed for someone who works on the site; `albert/mcp/ability_visible` can show it to others. Return false from `albert/mcp/hide_unauthorized_tools` to list everything, as before. See `Albert\MCP\PermittedAbilities`.
- On WordPress 7.2 single sites, `albert/view-user` stays registered with the same input, output shape and permission. Return false from `albert/core_overlap/prefer_core` to keep Albert's as the one to use. `core/content-query` is off for connections by default, and so is `core/users-query` while Albert Premium rules are stored for View User or Find Users; only the owner switches either on, by hand or with Switch. While Premium rules on an Albert ability are not on its core replacement (Switch copies them), the assistant is not pointed there: `CoreAbilityOverlap::premium_rules_stay_behind()`. See `Albert\Core\CoreAbilityOverlap`.
- For a user the caller may not edit (`edit_user`), `albert/view-user` and `albert/find-users` keep their output shape with the login, email, names, roles and registration date empty, and View User adds a `notice`. `albert/woo-view-customer` returns `customer_permission_denied` for someone who works on the site, and `albert/woo-find-customers` leaves them out, unless the caller may edit them. A caller who may not edit everyone searches users by display name and ID only, in `albert/find-users` and in `where.search` on `core/users-query`: a search by login or email would confirm what is withheld. Asking `albert/find-users` for a role of people who work on the site returns `role_permission_denied` to them. Find a customer by email with `albert/woo-find-customers`.
- `albert/connections/allowed_user_capability` defaults to `''` (every user) instead of `edit_posts`. It still decides who is found in the picker and who can be added, on the screen and through `wp albert allowed-users add`. Return `edit_posts` to keep the 1.6.0 behaviour. A callback that passes the default on now passes `''`. On a network, only someone on the site or a network administrator can be added, whatever the filter returns.
- For a user who can edit no posts, pages, products or orders and manages no categories, comments or settings (`SiteContext::for_editors()`), discovery leaves out the owner's instructions, the skills and the software versions, theme and editor, and skills are not sent with `get-ability-info` or listed as prompts. `albert/context/site` still runs last and can add to the context; its second argument holds every detected section.
- `albert/privacy/personal_keys` starts from the full key list for `core/users-query`, `core/content-query` and `core/get-user-info`, as for Albert's own abilities. For these it runs more than once, and a third argument says which list it filters: `person` (the full list, for the people and for what Albert's connection adds) or `generic` (the short list, for the whole result).
- The Abilities and Skills screens use Albert's own data views (the table, grid and list on Abilities, the search and paging on Skills), built on `wp-components`, instead of a bundled copy of `@wordpress/dataviews`. It takes the same `fields` and `view` objects. The `albert-dataviews` handles stay; the stylesheet is now `assets/css/admin-data-views.css`.
- Abilities screen rows carry `isNew` and `newSince`. New REST routes `abilities/reviewed` and `abilities/unreviewed`. The review list is the `albert_abilities_to_review` option, which a connection cannot write. `AbilitiesManager::render_new_abilities_notice()` is deprecated and does nothing.
- The Abilities screen no longer has a badge filter. Badges from `albert/abilities/payload_row` still label rows and the ability panel; a `badges=` query arg on the screen's URL is ignored.
- `albert/dashboard/attention` takes the optional keys `blocks_connections`, `fingerprint` and `date`. An item with a tone other than `danger`, such as `info` or none, shows as a warning. `tone_label` is still accepted but not shown.
- Deprecated: `Attention::dismiss()`, `Attention::is_dismissible()`, `Attention::DISMISSED_META`, `Attention::DISMISS_ACTION` (now `NotificationCenter::DISMISS_ACTION`) and `Dashboard::handle_dismiss_attention()`. They still work. Dismissals are stored for the site in `albert_dismissed_attention_site`, which a connection cannot write, instead of in the per-user `albert_dismissed_attention` meta, which the upgrade moves there. On multisite the meta stays, because every site shares it.
- New `MCP\Server::external_url_reason()` says why an address set with `albert/mcp/external_url` is refused.
- Deprecations: `Albert\Core\Deprecation` (replacement, since, optional condition, whether to tell the owner where that condition does not hold, whether it needs Albert's MCP extensions, optional `covers`, `per_user` and `ready`), declared by an Albert ability's `deprecation()` or the `albert/abilities/deprecated` filter. Nothing is deprecated where the replacement is not registered. `state()` is `use`, `switch_on` or `none`; a deprecation applies at `use` and `switch_on`, so it is announced while its replacement is off, and steers the assistant only at `use`. Ability rows carry `deprecated` and a `deprecated` badge. A deprecated run is written to the debug log, never as a PHP notice. Only where the assistant can switch, discovery on Albert's server and the adapter's default server adds a "Deprecated" line, and the `execute-ability` result carries `notice` at most once per connection per `albert/abilities/deprecation_notice_interval` (default 30 days). Registry descriptions are unchanged.
- The notification panel refreshes its items from the server, without a page load, when a screen fires `albert:notifications-changed` on the document (the Abilities screen does after every change), through the new `albert_notifications` ajax action. An attention item's `fingerprint` may be a list of strings for a site-wide condition: dismissed, it returns only when a string enters the list (`Dismissed::fingerprint_set()`, `Dismissed::narrow()`).
- Deprecated: `albert/view-user`, where `core/users-query` is registered (WordPress 7.2). It points there once that is switched on, unless something else (a network, the opt-out) keeps it from being used, which `CoreAbilityOverlap::would_prefer_core()` answers. It will be removed in a future release; no date is set.
- On Albert's MCP server and the adapter's default server, `get-ability-info`, `discover-abilities` and `execute-ability` add `where.search` and `search_notice` to `core/users-query`, and `where.search`, `where.terms`, `orderby`, `order`, `include` and `block_window` to `core/content-query`. `include` adds per item `blocks`, `markup`, `plaintext`, `markdown`, `html`, `editor`/`has_blocks`, `categories`/`tags`, `featured_image`, `template`, `sticky`, `format`, `comment_status` and `menu_order`; more than two text representations need `pagination.per_page` of 20 or less. A call refused for its extra input is logged with the input masked. A content search or term filter finds only posts the caller may read, unless they may edit others' posts. The registry, REST and other MCP servers are unchanged, and a property the registry already has, from core or another plugin, wins. See `Albert\MCP\CoreExtensions`.
- Deprecated: `albert/find-users`, `albert/find-posts`, `albert/find-pages`, `albert/view-post` and `albert/view-page` (`CoreAbilityOverlap::PHASED_OUT`). Hooks scoped to these ids, such as `wp_before_execute_ability` checks, do not fire for calls made through `core/content-query` or `core/users-query`. Albert Premium custom rules on one of them keep core's query off by default, and an environment policy does not switch it on until core's query has rules of its own; they do not keep the assistant on Albert's once core's is on.
- Switch: `GET albert/v1/abilities/switch?from=` returns what the dialog shows. `POST albert/v1/abilities/switch` with `from` and optional `choices` (a choice left out counts as false) switches the replacement on and every switched-on ability whose deprecation points to it off, then fires `albert/abilities/switched` (`$from_ids`, `$to_id`, `$choices`) and returns `abilities` (the changed rows), `wasOn` and `notCarried`. `albert/abilities/switch_failures` collects the ids of ticked items that did not carry over, which the screen names; a listener that throws puts the switches back. `albert/abilities/switch_items` adds the dialog's items (`{ id, label, ability, detail, copy, checked, manual }`; `copy` false shows a note instead of a checkbox). Ability rows carry `switch` (`{ to, toLabel }`). Works for any deprecation declared with `albert/abilities/deprecated` whose replacement is registered. `manage_options`, never over a connection. See `Albert\Core\AbilitySwitch`.
- `albert/privacy/allow_email_search` (bool, mode, ability) returns true to search email addresses as 1.6.0 did. `albert/find-users` results may carry `notice`. `albert/abilities/invoked`, `albert/abilities/after_execute` and `albert/logging/ability_failed` receive the `search` of `albert/find-users`, `albert/find-comments` and `albert/woo-find-customers`, and `core/users-query`'s `where.search`, as `[redacted]`.
- Deprecated: `AdapterNudge::render_screen_notice()` does nothing: the notification panel on every Albert screen lists the MCP Adapter request.
- Albert's screens tell the notification center when they resolve an item with an `albert:notification` event on `document`, detail `{ id, resolved }`; an add-on screen can do the same. `resolved: false` shows the item again, and an id also matches the ids that start with it and a colon.
- An attention item without a `date` is dated when Albert first saw it (`Admin\Dashboard\FirstSeen`, the `albert_attention_first_seen` option, removed on uninstall). A data view's custom title render receives `after`, which the grid layout fills with its badge fields.

**Credits**

- [Marinus Klasen](https://profiles.wordpress.org/mklasen/) for asking to see the plugin versions through the assistant.

### 1.6.0
Your assistant can now manage menus, comments and revisions, search your whole site and report Site Health. Requires WordPress 7.1 and PHP 8.2.

**Features**

- **Menus.** Your assistant finds the menu visitors actually see, on classic and block themes, and adds, renames, moves or removes its items. When a change lands on a menu nobody sees, it says so.
- **Comments.** Find, read and reply to comments, and approve, hold back, mark as spam, trash or delete up to 50 at once. Product reviews are left alone.
- **Revisions.** See what each save of a post, page, template or menu changed, and restore an earlier version. A restore is saved as a new revision, so it can be undone.
- **Search everything.** One search across posts, pages, other content types, synced patterns, template parts and terms, including drafts and private items the signed-in user may read.
- **Site Health.** Your assistant runs WordPress's Site Health checks and reports each result as the Site Health screen does, most urgent first, with the link to fix it.
- **Alt text.** Find images without alt text, and write the alt text, title, caption and description of any media file. Media files can also be deleted.
- **Scheduling and post details.** Schedule a post or page, and set its slug, author, parent, order, template, comments, sticky status and format.
- **Change a word, not the page.** Replace a price, a name or a link without rewriting the page. Your assistant must say how often the text occurs, so it never changes more than intended.
- **Insert a pattern by name.** Your assistant places one of your block patterns into a page or post in one step, exactly as your site stores it.
- **Categories and tags.** See a post's categories and tags, and add or remove one without touching the others.
- **Staging sites.** A setting in your site's code can switch abilities on for staging, development and local copies, so copying your live site over them no longer turns everything off.
- **Allowed users from the command line.** `wp albert allowed-users` lists, adds and removes the people who may connect an assistant.

New write and delete actions start switched off. With safe mode on, replies, comment moderation, permanent deletes, menu removals and revision restores wait for your approval.

**Improvements**

- Albert now requires WordPress 7.1 and PHP 8.2. Sites on older versions keep Albert 1.5.1. Safe mode now works on every site Albert runs on.
- The Abilities screen sorts actions into Read, Write and Destructive. Removing a block, and creating or changing a user, now count as Destructive and wait for your approval.
- An action from another plugin that does not say whether it changes anything is labelled Not declared instead of Write. Safe mode still holds it.
- Moving a post, page or pattern to the trash no longer waits for approval, since you can restore it. Permanent deletes still do.
- Several block edits on one page are saved together, as one revision. If one fails, nothing is saved.
- An edit that would drop a tag another plugin added, such as a ThirstyAffiliates link, is refused until you agree.
- A block Albert can only guess, such as an image without an address, is refused with what to send instead, rather than saved broken.
- Deleting a user now always asks who receives their content, and an assistant can no longer delete the account it is connected as.
- The Abilities screen no longer shows a "Required capability". It was a guess, and wrong in places.
- The Context screen says that changes apply from the next conversation.
- Albert is about 2 MB smaller, and ordinary page views no longer load its abilities.

**Fixes**

- Privacy mode covered only Albert's own user, customer and order tools. It now masks personal data in everything your assistant calls through Albert, whichever plugin returns it.
- Switching an ability off removed it from your whole site, so other plugins using it broke. The switch now applies only to assistants connected through Albert.
- Paragraphs, headings, lists, buttons and quotes lost tags other plugins add, such as ThirstyAffiliates links. Text is now saved as the editor saves it.
- Blocks with colours, spacing, borders or extra styling could open with "This block contains unexpected or invalid content". They now open cleanly.
- Copied blocks lost bold text, links, images and their layout, and a group sent with its contents was saved empty. Blocks are now saved exactly as sent.
- Markdown was saved as one paragraph with the marks left in. Albert now refuses it and asks for blocks.
- Deleting a category or tag always failed. It is now deleted permanently, and your assistant is told so first.
- Moving a post or page to the trash was reported as a permanent delete.
- A negative ID, such as -5, could change the item with ID 5. IDs below 1 are now refused.
- Removing categories or tags from a post did nothing, and a category or tag could be left off without a word. Both work now, and one that cannot be used is refused with the reason.
- User searches returned empty email addresses and roles, the wrong username, and a jumbled result when asked for one user.
- Searching WooCommerce orders between two dates missed orders in that period.
- A deleted user stayed on the list of people who may connect an assistant. They are now taken off it.
- Send setup link now offers to email anyone on the list who has an address, and renews an expired invitation.
- Recent activity now shows other plugins' actions, shows refusals as Blocked, and shows malformed answers as Failed.
- The user picker now says why it is empty when a plugin blocks the user list or your role may not list users.
- The Dashboard's Documentation link opened another plugin's page.

**Security**

- Changing or resetting a person's password now disconnects every assistant connected as them.
- Reading a WooCommerce product now needs the right to edit products, as searching them already did.

**Developer**

- Error codes no longer carry an `albert_` prefix, and every not-found error ends in `_not_found`. For example `albert_permission_denied` is now `permission_denied`, and `albert/set-featured-image` returns `post_not_found` and `media_not_found` instead of `invalid_post` and `invalid_attachment`.
- Removed: support for WordPress 6.9 and 7.0, with the `abilities_api_init` and `abilities_api_categories_init` hooks.
- Removed: the `NAMESPACE` constants of `OAuthController` and `ClientRegistration`. Use `Plugin::rest_namespace()`.
- Switching an ability off no longer unregisters it. Albert's MCP server hides and refuses it, and a call over an Albert connection is refused on any route. `albert/abilities/disabled_list` now also applies to Albert's own abilities.
- `albert/abilities/register` fires on `wp_abilities_api_init` instead of `init`, only on requests that read the abilities registry.
- New: the `ALBERT_ENVIRONMENT_ABILITIES` constant and `albert/abilities/environment_policy` filter, the `albert/privacy/personal_keys` and `albert/safe_mode/should_hold` filters, and the `albert/allowed_users/added` and `albert/allowed_users/removed` actions. `albert/connections/allowed_user_capability` now also decides who may be added.
- New `Annotations::destructive()`. An Abilities screen row's `operation` is `destructive` (was `delete`) or `undeclared` (was `write`), and the badge class `albert-op-badge--delete` is now `albert-op-badge--destructive`.
- On Balanced, every ability gets an optional `reveal_personal_data` input, and `discover-abilities` carries a `privacy` field.
- Deprecated: the `albert/abilities/required_capability` filter, `AbilitiesRegistry::resolve_required_capability()`, `AnnotationPresenter::heuristic_chips()`, and the `categories` and `tags` inputs of `albert/update-post`.
- New abilities: `albert/find-menus`, `albert/view-menu`, `albert/create-menu`, `albert/delete-menu`, `albert/add-menu-item`, `albert/update-menu-item`, `albert/move-menu-item`, `albert/remove-menu-item`, `albert/assign-menu-location`, `albert/unassign-menu-location`, `albert/find-comments`, `albert/view-comment`, `albert/reply-to-comment`, `albert/moderate-comment`, `albert/delete-comment`, `albert/find-revisions`, `albert/view-revision`, `albert/restore-revision`, `albert/search-content`, `albert/view-site-health`, `albert/update-media`, `albert/delete-media`, `albert/replace-post-text`, `albert/replace-page-text`, `albert/add-post-terms` and `albert/remove-post-terms`.
- Changed abilities: post and page create and update accept `slug`, `date`, `author`, `template` and `comment_status`, plus `sticky` and `format` for posts and `parent` and `menu_order` for pages. The block-edit abilities accept `edits` and `remove_tags`, and the add-block abilities accept `pattern`. Block trees include each leaf block's saved `html`. `albert/delete-user` requires `reassign`, `albert/delete-term` always deletes permanently, and the delete abilities return `deleted: false` when they trash.

**Credits**

- [Marinus Klasen](https://profiles.wordpress.org/mklasen/) for reporting Markdown saved as one paragraph, and that categories and tags could not be read or removed.

### 1.5.1

Security release. Closes a way someone could get an assistant connection to your site by tricking a person into approving it, and a number of smaller leaks. Update now.

**Security**

- **The approval screen can no longer be fooled about where access goes.** A sign-in address written to look like a trusted assistant could send the approval to someone else. Albert now refuses such addresses, also for apps that registered before this update. The approval screen shows the destination's site name prominently, with the full address underneath, and the approval is tied to that app and address.
- **Every assistant must prove it is the app that started the sign-in.** This was required for desktop and command-line apps only; it now applies to all of them. Claude, ChatGPT, Cursor and the other common assistants already do this.
- **Removing someone from the list of who may connect now takes effect at once.** Their assistants stop working straight away, including ones that were still signing in, and their upload links stop working too.
- **Access is checked against what Albert actually issued.** An access key is only accepted when it matches the person, the app, and a connection that is still live.
- **Password-protected posts and pages stay protected.** An assistant only sees their content, and only finds them by searching their text, when the person who connected it may edit them, as in WordPress itself. Password-protected block patterns are hidden the same way.
- **Tools you switch off stay off.** A specially crafted request could still reach tools switched off on the Abilities screen, also through an add-on's screen. Albert now recognises an assistant's request before anything else, and on WordPress 7.1 and later also refuses switched-off tools at the moment they would run.
- **Unpublished products stay private.** Viewing and finding WooCommerce products shows drafts, pending, private products and disabled variations only to people who may see them in WooCommerce. Viewing orders also needs WooCommerce's right to read private orders.
- **Media follows the post it belongs to.** Files attached to someone else's private or draft post are no longer shown, and files can only be attached to posts you may edit, both when uploading and through an upload link.
- **An assistant can no longer change anyone's email address,** including your own, just as it could never change a password. Change it on your profile instead.
- **Creating a user no longer hands the assistant a password-reset link.** WordPress emails the new person their own link to set a password.
- **Editing blocks in a post you may not edit now answers "not found"** without revealing anything about that post.
- **Safe mode holds more risky changes for your approval,** including changes to user roles, scheduled tasks, upload folders, a pending admin email change and the fallback security keys.
- **More of Albert's own settings are out of an assistant's reach,** including the site description it is given, how long connections and invitations last, the upload size limit and Albert's internal version markers.
- **Terms and categories follow WordPress's rights.** New tags and pattern categories are only created by people allowed to assign them, a refused save leaves no stray tags, and viewing a term works only for taxonomies WordPress exposes to apps.
- **On multisite, people from other sites in the network are no longer shown.**
- **A flood of unfinished sign-ups can no longer lock real assistants out.** Only connected apps count toward the limit; unfinished sign-ups have their own, larger limit and the oldest makes room.
- **Albert's sign-in pages can no longer be shown inside another website,** and unexpected errors no longer show internal details.

**Improvements**

- The "MCP endpoint is switched off" notice now shows only to people who can manage plugins, and no longer shows a server path. The sign-in warning shows only on Albert's screens and the Plugins screen.
- Uninstalling also removes the saved site location and Albert's cached data.
- The bundled MCP Adapter is updated to 0.7.1.

**Fixes**

- Deleting a user who owns content now asks who should take it over, instead of failing. A user without content is deleted straight away.
- Apps whose sign-in address uses three slashes or an underscore (such as `myapp:///callback`) can register again, and local `http://[::1]` addresses are accepted.

**Developer**

- New `Albert\Core\RestRequest`, so add-ons can recognise the route WordPress dispatches and an assistant's request. `albert/abilities/is_management_context` can no longer make an assistant's request a management context.
- `albert/create-user` returns `invitation_sent` instead of `password_reset_url`. `albert/delete-user` accepts `reassign`. Read abilities return `protected` for password-protected items.
- New filter `albert/oauth/max_pending_clients` (default 100). `albert/oauth/max_clients` now counts connected apps only.
- Removed: `BlockConverter`'s unused image sideloading (`$sideload_images`, `get_created_attachment_ids()`, `assign_parent_to_attachments()`).
- The translation template is now `languages/albert-ai-butler.pot`.

### 1.5.0

Adds safe mode, which holds destructive actions for your approval, and closes a way an AI assistant could reach your site's tools without going through Albert's approved sign-in.

**Features**

- **Safe mode: nothing destructive happens without you.** Switched on by default. When your assistant asks to delete a post, change someone's role, or rewrite a foundational setting, the action is held and waits for your approval in wp-admin. You see what it would actually change, resolved as it is now rather than as a line of code, and you are warned if the page has been edited since the request was made. Editors approve their own requests, administrators approve anyone's, and nobody can approve something they could not have done themselves. The assistant cannot approve its own work and cannot switch safe mode off. Requests expire if nobody decides, so a stale intent is never applied to today's site. Needs WordPress 7.1; on older versions Albert says plainly that it cannot hold anything instead of letting the switch imply otherwise.
- **Reuse your block patterns.** Your assistant can now browse the block patterns your theme and plugins provide, and your own saved patterns, and reuse one as the starting point for a new page instead of building the layout from scratch. It can also save a layout as a reusable pattern of its own.
- **Connect an assistant, step by step.** One button on the Dashboard and on Connections opens a short guide: where your site runs, which app you use, then the exact steps for that app. It tells you the moment the connection really works, because Albert sees it arrive, and then suggests a few first things to ask. If nothing arrives, it lists the usual reasons.
- **Everyone you allow can connect, whatever their role.** People on your list of who may connect an assistant now get a Connect page under Albert, with the same step-by-step guide and their own connected assistants, which they can disconnect themselves. They see nothing else: no logs, no settings, nobody else's connections. Next to each person on the list, Send setup link emails them a link that opens the guide straight away, or copies it for you to send yourself. When you add people you can tick Email them how to connect.

**Improvements**

- When someone who isn't on the list of people who may connect an assistant tries to connect one, the page now says who can fix it and how. An administrator who isn't on the list gets a button that opens Connections, where they can add themselves.
- After you approve an assistant, the page now says so and takes you back to your app, with a link in case that doesn't happen.
- The MCP Adapter, the part Albert uses to talk to AI assistants, is now its own plugin on WordPress.org. Albert uses that plugin when it is active, and asks you to install it with one click on its screens, on the Plugins screen and in Site Health. Albert still includes its own copy for now, but a coming update will rely on the plugin. Where plugin installs are switched off on your site, or you cannot install plugins yourself, Albert tells you who needs to act.
- The setup steps for each assistant are rewritten as short numbered steps, with the one button or command each step needs right inside it. Claude gets an Add to Claude button that opens Claude with your site already filled in, and there are new steps for Codex, Windsurf, Gemini CLI and Cline, plus a bridge for apps that cannot connect to an address on their own.
- Albert now recognises a site that only runs on your computer (a local site), lists the apps that work with it first, and explains why Claude on the web and ChatGPT cannot reach it, instead of showing steps that would fail.
- On a site that only runs on your computer, Claude Desktop now connects with a small install file made for your site: download it, open it, and approve in your browser. Nothing else to install. It needs the site on https or on localhost.
- The Dashboard's "Connect an AI assistant" step is about you: it ticks off when you have connected an assistant yourself, and a Connect an assistant button stays on the Dashboard after setup.

**Fixes**

- Asking your assistant to build a page with a layout block that holds other content (such as a Cover block wrapped around a heading and text) could silently save the block empty, losing everything inside it. These blocks now keep their contents.
- In the rare case where a block's content genuinely can't be reproduced, the assistant is now told clearly, instead of the block being saved empty as if it had worked.
- Pages your assistant builds with blocks no longer raise a WordPress debug notice each time they are shown. Pages built before this update stop once they are saved again in the editor.
- Asking your assistant to change a layout block's settings, such as a group's background, could remove everything inside it. The contents now stay, unless the assistant explicitly replaces them.
- Apps that sign in with their own kind of link, such as Cursor, could not connect: every attempt ended in "Invalid Request". They now connect.
- Long text in the list of people who may connect an assistant now wraps instead of being cut off.
- The Dashboard's Albert for WooCommerce recommendation now opens the add-on's own page.
- When another plugin switched off the MCP adapter's built-in tools, assistants could sign in but saw no tools at all. Albert now adds the three tools it needs when they are missing, without replacing anyone else's.
- Claude Code could not connect on hosts such as SiteGround that answer part of the sign-in discovery themselves: it stopped with "Dynamic Client Registration rejected" before the approval screen. It now connects.
- After about twenty connection attempts, including ones never finished and apps you had disconnected, no new assistant could connect at all and nothing said why. Only connections that still work count towards the limit now, old unused ones are cleaned up, and the Dashboard tells you if the limit is ever reached.

**Security**

- Albert now closes an unused extra way in. An AI assistant that held a WordPress application password could previously reach your site's tools without going through Albert's sign-in, the list of people you allow to connect, or the approval screen, and it left no record under Connections. That entry point is switched off, so assistants must connect the approved way.
- Your assistant can no longer pick or change a WordPress password. Creating a user previously meant the assistant invented a password and sent it to your site, which also left it sitting in the AI provider's record of the conversation. Now your site generates the password itself and hands back a one-time link for the new person to set their own. Changing an existing user's password is refused outright: that account's owner can reset it from the login screen, and nobody else needs to.
- When you deny an app, or its sign-in fails, Albert now sends the app's own reference back to it safely encoded, so a crafted value can no longer add extra parameters to the address the app is sent back to.
- Albert now refuses to register an app whose return address contains spaces or hidden control characters.

**Developer**

- Safe mode holds destructive calls made over an Albert connection at WordPress 7.1's `wp_pre_execute_ability`. A call is held when the ability's `destructive` annotation is not `false`, when the ability is on the high-risk list, or when its input grants an administrator role or writes a high-risk option. WP-CLI, direct PHP and other plugins are not gated. A held call is logged as `warning`. Settings: `albert_safe_mode` and `albert_safe_mode_ttl_minutes`. New hooks: `albert/safe_mode/high_risk_abilities`, `high_risk_options`, `protected_options`, `exempt_abilities`, `retention_days`, `display_input`, `held`, `approved`, `rejected`, `expired`, `abandoned`, `option_write_blocked`, `option_restored`, and `albert/approvals/view_capability`.
- When the MCP Adapter plugin is active it supplies the adapter; Albert's bundled copy (0.7.0) is the fallback. New filter `albert/mcp/adapter_notice`.
- The MCP adapter's default server is emptied so it cannot run abilities outside Albert's sign-in. New filter `albert/mcp/disable_default_server` (default `true`).
- `albert/create-user` and `albert/update-user` no longer accept a `password`. `albert/create-user` returns a one-time `password_reset_url` instead.
- New abilities: `albert/find-patterns`, `albert/view-pattern`, `albert/create-pattern`, `albert/update-pattern` and `albert/delete-pattern`.
- New `albert_connect` capability, held by administrators and everyone on the allowed list.
- New filter `albert/oauth/stale_client_days` (default 7, `0` keeps unused clients). `albert/oauth/registration_rejected` fires with `client_limit_reached` when the client limit is reached.

**Credits**

- [David Beentjes](https://github.com/unlocdavid) for helping fix the lost block contents.
- [Rodolfo Melogli](https://profiles.wordpress.org/businessbloomer/) for reporting the Claude Code connection failure on SiteGround.
- [Sébastien](https://profiles.wordpress.org/seb94100/) for testing a connection that showed no tools.

### 1.4.2

Fixes AI assistants that could not connect to some sites.

**Improvements**

- AI assistants can't connect when your permalinks (Settings → Permalinks) are set to "Plain". Albert's Dashboard now tells you when that's the case, with a link to change it. Any other permalink setting works.

**Fixes**

- Claude Code and some other AI assistants stopped at the sign-in step with an error about your site's sign-in details. They now find everything they need and connect.
- AI assistants such as ChatGPT could not connect to sites whose page addresses include /index.php/ (for example example.com/index.php/about/). Albert now uses addresses that work with your permalink setting.

**Developer**

- The authorization server metadata now advertises `jwks_uri`, served from a new `albert/v1/oauth/jwks` REST route that publishes the token signing key's public half as an RFC 7517 JSON Web Key Set. Clients that validate the metadata before authenticating (Claude Code's MCP SDK requires `jwks_uri` to be a string, though RFC 8414 marks it optional) previously failed discovery outright.
- Discovery now answers the RFC 8414 §3.1 and RFC 9728 §3.1 canonical path-insertion URLs (`/.well-known/oauth-authorization-server/<issuer path>` and `/.well-known/oauth-protected-resource/<resource path>`), not only the OIDC append form. These are root `.well-known` URLs, so on hosts that intercept a root `/.well-known/` the mid-path append form remains the one that works.
- Every URL Albert advertises (issuer, endpoints, `resource_metadata`, the MCP endpoint under `albert/mcp/external_url`, `ClientRegistration::get_endpoint_url()`) now routes through `index.php` when the permalink structure does, and uses `rest_get_url_prefix()` instead of a hard-coded `wp-json`. New `ServerMetadata::url()`. Pretty-permalink sites get the same URLs as before, so existing connections are unaffected.
- `ServerMetadata::base_url()` now delegates to `Server::get_base_url()`, so `albert/mcp/external_url` is read once per request and validated in one place.

**Credits**

- [Marinus Klasen](https://profiles.wordpress.org/mklasen/) for reporting the Claude Code sign-in problem.
- [Sébastien](https://wordpress.org/support/users/seb94100/) for reporting the /index.php/ connection problem, with the logs that pinpointed it.

### 1.4.1

Fixes AI assistants failing to connect, including on managed hosts (such as SiteGround and Servebolt) that handle the sign-in discovery address themselves.

**Fixes**

- AI assistants using the newest sign-in method could fail to connect. They connect again now.
- AI assistants could not sign in on some managed hosts (such as SiteGround and Servebolt) that answer part of the sign-in discovery themselves. Albert now serves it where those hosts pass it through, so sign-in works with no manual setup.

**Developer**

- Discovery is now RFC 9728 / RFC 8414 conformant: `resource_metadata` in `WWW-Authenticate`, one Protected Resource Metadata source listing the issuer, and the issuer served at a mid-path `.well-known` URL that hosts intercepting a root `/.well-known/` leave alone. Adds the `albert_oauth_discovery` Site Health test.
- The issuer is now a path, so a connected client that re-runs discovery re-authorises once; live connections keep working.

### 1.4.0

Release date: 2026-09-03

Albert 1.4.0 tells connected assistants what your site actually is, so they stop guessing. Assistants can also send you files directly, and every admin screen has been rebuilt on one design system. Day-one support for WordPress 7.1.

**Features**

- New **Albert -> Context** screen. Write instructions for connected assistants, and send your site's language, timezone, theme colours and fonts, content types and shop settings with every conversation.
- Preview exactly what is sent, and switch off any section an assistant does not need.
- Text from your site (your instructions, post content, product descriptions) is now marked as information rather than orders, so it can never change what an assistant is allowed to do.
- Assistants can send you a file directly. Where Albert could previously only fetch media from a web address, an assistant that already has the file now requests a single-use upload link and posts the bytes straight to your media library.
- New size limit for those uploads under **Albert -> Settings -> Uploads**.
- New **Albert -> Skills** screen, listing the task guides Albert and its add-ons ship. Guides tell an assistant how to handle a job on your site, such as writing blocks correctly. Open one to read the exact guidance an assistant follows.
- Assistants now read those guides themselves. Each is offered by name at the start of a conversation, and only when it applies to your site.
- New Site Health check that reports when the MCP endpoint is not registered, instead of failing with a 401 that looks like an authentication problem.

**Enhancements**

- Every Albert screen has been rebuilt: Dashboard, Settings, Connections, Abilities and the two new screens now share one design system, one set of controls and one visual language.
- Albert picks up the admin colour scheme from your WordPress profile instead of always being blue.
- A row of links across the top of every Albert screen replaces trips back to the sidebar.
- The Connections screen now shows the endpoint, who is connected, who may connect, and setup steps per assistant. You can name or rename a connection inline.
- Choosing who may connect is a searchable picker rather than a dropdown listing every user, so it stays fast on large sites.
- You can name a connection at the moment you approve it.
- Invitations nobody accepts now expire, connections approved but never used are dropped, and idle connections can be expired on a schedule. All configurable, all logged.
- A call Albert refused now reads as **Blocked** rather than Failed. A tool that ran and truthfully answered "there is no such post" counts as a success.
- An assistant that uses a wrong parameter name is now told which name it used and which names the tool takes. Previously the wrong name was silently discarded and the assistant could get a successful answer that ignored half its request.
- An expired session now tells the client its token expired, instead of a bare refusal indistinguishable from never having connected.
- A failed connection records which of six reasons it actually was, rather than one generic message for all of them.
- Many tools carry a short note about the mistake that is easiest to make with them. Assistants read these only when they use the tool.
- New installs start on Strict privacy. Existing sites keep their setting.
- Settings are now sanitised on the way into the database, so a value written by code or WP-CLI is checked exactly like one typed into the form.
- A setting fixed in code shows as read-only and names what owns it, rather than appearing editable and being silently overwritten.
- The Abilities and Skills screens switch to a stacked list on narrower screens, so nothing is hidden behind a sideways scrollbar on a laptop or tablet. Pick a layout yourself and it stays picked.
- Accessibility pass across the admin: contrast on faint borders and switches, keyboard reachability, focus after dismissing an item, touch target sizes and screen reader announcements.
- On WordPress 7.1, server-only details are stripped from tool descriptions before they reach an assistant. This covers tools added by other plugins too.

**Bugfixes**

- Fixes the block editor guide never reaching your site. It has been in the source since 1.2.0 but was left out of every release package, so assistants have been writing blocks without the guidance the 1.2.0 release described. The Skills screen is what made it visible, by counting the guides out loud.
- Fixes the Abilities table scrolling sideways on smaller screens. Below roughly 1450px the columns overflowed, and the on/off switch sits at the right-hand end, so the one control the screen exists for was the first thing to disappear.
- Fixes assistants being unable to read product categories, or any category or tag set without an explicit REST base. Albert asked the wrong question and reported them as unavailable.
- Fixes `albert/find-taxonomies` and `albert/find-terms` failing every call on WordPress 7.1, which made taxonomy discovery impossible.
- Fixes Albert's MCP endpoint failing to register when another plugin bundles its own copy of the MCP library. Albert now shares one copy, so both endpoints work.
- Fixes data migrations being skipped after a deactivate, update, reactivate cycle, which left the update permanently marked as done without having run.
- Fixes the dashboard reporting that all abilities were enabled, because the total and the enabled figure were the same number counted twice.
- Fixes privacy mode not saving, because the screen and the save routine disagreed about the option name.
- Fixes a privacy mode set in code showing as editable.
- Fixes the nightly cleanup hiding connections that still worked. A connection idle overnight disappeared from the admin while continuing to call the site, so it could not be revoked.
- Fixes connections being counted elsewhere by a looser rule with no expiry check.
- Fixes declared minimums and maximums not being enforced outside the browser, and negative numbers losing their sign instead of being clamped.
- Fixes the activity list fade permanently covering its last row.
- Fixes "ability not found" notices on the dashboard.
- Fixes the `.well-known` discovery document not advertising the authentication method Albert issues desktop clients with.
- Fixes a rejected endpoint override filter falling back silently. The endpoint card now says where the address comes from.

**Security**

- Revoking a single session now revokes that session's refresh token. It previously ended only the access token, so the assistant reconnected on its own within the hour while the screen said the session had been revoked. Revoking all sessions was never affected.
- `albert/upload-media` now checks file types against the current user's own allowed types instead of the site-wide default. An `unfiltered_upload` capability can no longer widen what it accepts.
- Failed database writes when issuing OAuth authorisation codes, access tokens and refresh tokens are no longer ignored. All three now fail immediately instead of surfacing later as an unrelated error.
- `WWW-Authenticate` is now sent on every 401 from the MCP endpoint. Previously an expired token skipped the header entirely.

**Developer**

- New `Albert\Context` module, with filters `albert/context/enabled`, `albert/context/instructions`, `albert/context/sections`, `albert/context/site` and `albert/context/skills`.
- New `albert/skills/registry` filter registers a skill as data, with declared preconditions. A skill is offered only when its preconditions hold, and an unrecognised condition fails closed.
- New `albert/get-skill` ability returns a guide's Markdown body by slug, gated on `edit_posts`.
- New `albert/create-upload-link` ability and `POST|PUT /albert/v1/media/uploads` endpoint, backed by the reusable `Core\Tokens\TokenService`. New `albert/media/upload_link_max_bytes` filter.
- Abilities' "Supplier" is renamed to "Source": `AbilitiesRegistry::get_sources()` and `albert/abilities/sources`. The old method, filter and payload keys still work, deprecated rather than removed.
- New `albert/abilities/invoked` action, relayed from WordPress 7.1's `wp_ability_invoked`. Fires for every invocation whatever the outcome, including denied and short-circuited calls. Inert below 7.1.
- New `Albert\Logging\Outcome` classifies every logged outcome as `success`, `warning` or `error`. The ability log gains `failure_stage` and `privacy_mode`, and drops `ip_address`, `referrer` and `request_id`.
- New `albert/logging/api_surface_codes` filter, so an add-on's own not-found codes classify correctly.
- Settings API: add-ons can name their own card, attach a unit with `suffix`, add detail with `info`, and declare `min` and `max` once to drive both the control and the sanitiser. New filters `albert/settings/value/{option}`, `albert/settings/value_source/{option}` and `albert/settings/validator/{option}`. `show_in_rest` now works.
- New dashboard filters: `albert/dashboard/stats`, `albert/dashboard/attention`, `albert/dashboard/suggestions`, `albert/dashboard/recommendations` and `albert/dashboard/show_resources`.
- New OAuth filters `albert/oauth/access_token_ttl`, `albert/oauth/refresh_token_ttl` and `albert/oauth/auth_code_ttl`, plus an `albert/oauth/token_request_failed` action carrying the specific failure reason.
- Every object-typed input schema now registers with `additionalProperties => false`, set once in `BaseAbility::prepare_input_schema()`, so add-ons inherit it.
- New design system. `albert-tokens.css` holds colour, spacing, type, radius and motion in `oklch()`; `albert-primitives.css` holds shared components. Add-ons declare `albert-primitives` as a stylesheet dependency.
- **Breaking for add-ons.** The 56 value-named custom properties in `admin-settings.css` (`--albert-primary`, `--albert-font-lg`) are replaced by role-named ones (`--albert-color-accent`, `--albert-font-size-section-title`) with no alias layer. Albert Premium Service ships the matching migration and must be updated alongside this release.
- The bundled MCP adapter moves to 0.6.1 and now loads unscoped through Jetpack Autoloader instead of being prefixed with Mozart. Albert, WooCommerce and the standalone MCP Adapter plugin share one adapter and each keep their own server. Mozart, `vendor-prefixed/` and the `Albert\Vendor\` namespace are gone.
- WordPress 7.1 support is feature-detected in `Albert\Support\WpCompat`. Tool schemas pass through `wp_prepare_json_schema_for_client()`, `is_mcp_public()` adopts the `meta.mcp.public ?? meta.public` precedence, and `get_all_raw()` reads the registry directly so a third-party filter cannot make Albert lose track of a registered ability.
- Object-typed input schemas no longer claim their default is an array.
- Stylesheets and scripts are versioned on file modification time, so a change during a release cycle is never served stale.
- CI compiles and lints the admin screens on every pull request, and adds WordPress 7.0 and trunk rows.

**Credits**

- [Marinus Klasen](https://github.com/mklasen) for the idea behind direct file uploads.
- [Jonathan de Jong](https://github.com/jonathan-dejong) for reporting the taxonomy failures, the output schema failures and the MCP adapter conflict.

### 1.3.1

A security update for how AI assistants connect.

**Security**
- Connecting an assistant now requires the exact web address it will return you to. The old catch-all that accepted any address is gone, and every connection request is matched against that exact address.
- The approval screen now shows where the assistant will send you, and how recently the app was set up, so an unexpected request is easier to spot.
- Apps that connect through their own link (such as some desktop assistants) are checked more strictly and secured without relying on a shared secret.
- Stricter checking of return addresses, a limit on how many a single app can register, and a cap on the total number of connected apps.

**Developer**
- New `albert/oauth/allowed_redirect_schemes` filter to restrict redirect URI schemes to an explicit allowlist.

### 1.3.0

Two headline changes: the Abilities screen has been rebuilt from scratch, and personal data is now kept private from AI assistants automatically.

**Features**
- Rebuilt Abilities screen: a fast, modern list with search, filter by category or supplier, sort, and pagination, matching the rest of the WordPress admin.
- Switch abilities on or off instantly, one at a time or in bulk, with no Save button.
- A detail panel on every ability showing its inputs, the permission it needs, and when it last ran.
- Privacy mode: personal data (names, email addresses, phone numbers, postal addresses) is redacted from AI results before it leaves your site. Choose Strict, Balanced, or Off.
- Reveal the real personal details only when you explicitly ask, gated by your own capabilities.

**Improvements**
- The Abilities screen was rebuilt for accessibility throughout: full keyboard and screen-reader support, with clearer focus and contrast.
- The three core tools an assistant uses to discover and run abilities can no longer be switched off and repair themselves on load, so a connection never breaks after an update.

**Developer**
- New extension points on the Abilities screen let add-ons plug straight in. This powers Albert Premium's per-role and per-user permission rules.
- New `albert/privacy/*` filters let add-ons protect their own fields. The WooCommerce add-on uses these to strip payment and card data.

### 1.2.0

Albert now understands the WordPress block editor, a big step up in how AI assistants read and write your content.

**Features**
- Block editor support: assistants work with real WordPress blocks instead of raw HTML, reading a post as a clean, structured outline and composing new content with proper blocks (headings, paragraphs, lists, quotes, images, buttons, columns, groups).
- Edit one block at a time: change, add, move, or remove a single block without disturbing the rest of the page.
- Classic editor support: classic-editor sites, posts, and pages are read and saved as HTML.
- Built-in guidance: ships a playbook and reference data that teach connected assistants how your site's blocks work.

**Improvements**
- Cleaner content, fewer errors: Albert validates blocks as they're written and steers the assistant to fix mistakes, avoiding the block editor's "unexpected content" warnings.
- Assistants only use the blocks your site (and the connected user) are allowed to use.
- Long posts are paged automatically, so big content is never cut off mid-way when an assistant reads it.
- Safer updates: abilities added by a plugin update now start switched off; you decide what to turn on.

### 1.1.1

A bug-fix release.

**Fixes**
- OAuth discovery endpoints (`/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server`) are now reachable when the request arrives with a trailing slash, avoiding a redirect loop or 404 on hosts that add a trailing slash at the edge.

**Credits**
- Reported by [Marinus Klasen](https://profiles.wordpress.org/mklasen/).

### 1.1.0

A major admin redesign, new activity logging, and a stack of reliability fixes.

**Features**
- Unified abilities page: one filterable list of every registered ability, whether it comes from WordPress core, WooCommerce, or any third-party plugin. Search, filter by category or supplier, read/write/delete at a glance.
- Instant per-row save: toggles save immediately. No Save Changes button, no lost work.
- Activity logging: a dashboard widget showing the most recent ability execution, and a "Last run" line on every ability.
- Plain-language annotation chips: each ability is labelled Read, Write, or Delete with accessible tooltips (replaces the developer-facing "Destructive / Idempotent / Readonly" terms).
- List / paginated view toggle: preference persisted server-side, no flash of content on load.

**Fixes**
- Ability categories now register at the default hook priority, preventing collisions with WordPress core's built-in categories on WP 6.9+.
- Restored a missing `user` category that Users abilities depend on.
- The `password` field on `albert/create-user` is now correctly flagged as required in its input schema.
- Fixed `Logger::log_execution` visibility so extenders can hook it cleanly.
- Consolidated REST namespace handling to a single `Plugin::REST_NAMESPACE` constant.

**Improvements**
- Accessibility: keyboard-reachable chip tooltips, WCAG 2.2 AA contrast on all chip tones, debounced aria-live stats announcements during search, and focus indicators on pagination buttons and filter selects.

**Developer**
- New `albert/abilities/suppliers` filter so third-party plugins can register branded supplier names for the filter dropdown.
- Comprehensive automated test suite: input validation, output schema, permission, and per-parameter coverage on every ability. Auto-discovers abilities from `src/Abilities/` so new abilities are tested without touching the test files.
- CI matrix now covers PHP 8.1–8.4, WordPress 6.9 and latest, and WooCommerce 10.5/10.6/latest.
- Removed redundant manual `empty()` input validation from every ability, since WordPress core's `WP_Ability::validate_input()` already enforces the schema.
- Unified internal settings API.
- Removed: the deferred-save bulk form, category-grouped card layout, per-category subpages, and the "CORE" / "ALBERT" uppercase source badges.

### 1.0.1

A bug-fix release.

**Fixes**
- OAuth route namespace mismatch (`albert-ai-butler/v1` vs `albert/v1`) that caused connection failures when clients followed the discovery spec. All endpoints now use `albert/v1`, consolidated to a single `Plugin::REST_NAMESPACE` constant.

**Developer**
- New `albert/rest_namespace` filter for sites with namespace collisions.

### 1.0.0 - 2025-01-23

Initial release.

**Features**
- Full OAuth 2.0 server implementation.
- MCP (Model Context Protocol) integration.
- Core WordPress abilities (Posts, Pages, Users, Media, Taxonomies).
- Admin interface for managing abilities and OAuth sessions.
- Secure authentication and authorization.

**Developer**
- Extensible ability system built on the WordPress Abilities API.
