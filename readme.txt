=== Albert - The AI Butler ===
Contributors: albertai, mark-jansen
Tags: ai assistant, chatgpt, claude, ai, mcp
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.7.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The easiest, safest way to connect Claude, ChatGPT and other AI assistants to WordPress, built on WordPress's own MCP Adapter.

== Description ==

Connect your AI assistant to your site once, and it writes, edits and files your content directly, in real WordPress blocks, inside limits you set. No copy and paste, no code.

The MCP Adapter is WordPress's own way for AI assistants to reach a site. On its own it leaves setup, sign-in and permissions to you. Albert adds them.

### Safe by default

* **Deletions wait for you.** Safe mode is on from the start. Permanently deleting content, creating or changing a user account, or changing a key site setting waits for your approval, and the assistant cannot approve its own request. Ordinary edits to posts and pages go ahead.
* **No passwords shared.** You approve each assistant in your browser and can revoke it at any time.
* **No middleman, no tracking.** Your assistant talks to your site directly. Albert has no servers of its own and sends nothing about your site or your usage anywhere.
* **Personal data hidden by default.** Email addresses, phone numbers and IP addresses are masked in what your assistant looks up, from any plugin. Albert's own user, customer and order tools mask names and postal addresses too. Email addresses inside your content, such as a post, are left as they are.

### Connect in three steps

Copy your site's connection URL, paste it into your assistant, approve the request. Click Connect an assistant and Albert shows the exact steps for your app, then tells you the moment the connection works. Sites that only run on your computer work too.

Works with Claude, Claude Code, ChatGPT, Cursor, VS Code and other assistants that support the Model Context Protocol (MCP).

### You decide what it may do

* **Every ability has its own switch**, labelled Read, Write or Destructive. Write and delete start switched off.
* **Your WordPress roles still apply.** An assistant can never do more than the person who approved it.
* **You choose who may connect.** Only people on your list can approve an assistant.
* **Updates never widen access.** Once you have saved your choices, new abilities arrive switched off and wait for your review.
* **See what happened.** The dashboard shows which ability ran, who ran it and how it ended.

### It knows your site and how you work

* **Instructions.** Write down your tone and what to leave alone once. Albert passes them on, with your language, content types and theme colours. You see exactly what is sent.
* **Skills.** Short guides for one kind of task, such as your house style. Albert brings its own, and you can write yours. They guide the assistant; they never change what it is allowed to do.

### What your assistant can do

* **Posts and pages**: find, create, schedule, edit and delete them, block by block or one word at a time.
* **Real blocks**: headings, lists, images, columns and more, written the way the block editor expects. Blocks from other plugins can still need a look. Classic editor sites work too.
* **Media**: browse the library, look at an image, write alt text for each place it is used, and upload files.
* **Menus, comments and revisions**: change menus, reply to and moderate comments, restore an earlier version.
* **Users, categories, tags and patterns**: find and manage them.
* **Search, plugins and Site Health**: search the whole site, list plugins and waiting updates, and run WordPress's health checks.
* **WooCommerce**: look up products, orders and customers.

### Works with the plugins you already use

Plugins that offer abilities through the WordPress Abilities API show up on Albert's Abilities screen, each with its own switch. Among them are Yoast SEO, Rank Math, All in One SEO, SEOPress, Gravity Forms, WPForms, Fluent Forms, Elementor, Advanced Custom Fields, Meta Box, WooCommerce, Jetpack and Simple History. The [full list is on GitHub](https://github.com/YourMark/albert-ai-butler#works-with-your-plugins).

### Add-ons

[Albert Premium](https://albertwp.com) adds permission rules per role and user, your own custom post types, and a full activity log. [Albert for WooCommerce](https://albertwp.com/add-ons/albert-for-woocommerce/) adds abilities to manage orders, products, coupons and reports.

== Installation ==

= Automatic installation =

1. Go to **Plugins > Add New** in your WordPress dashboard.
2. Search for **Albert**.
3. Click **Install Now**, then **Activate**.
4. Go to **Albert > Connections** and add yourself as an allowed user.
5. Copy the connection URL and paste it into your AI assistant.
6. Approve the request when prompted. You are connected.

= Manual installation =

1. Download the plugin ZIP from WordPress.org.
2. Go to **Plugins > Add New > Upload Plugin**.
3. Upload the ZIP and click **Install Now**, then **Activate**.
4. Follow steps 4 to 6 above.

= After activating =

Write and delete actions start switched off. Go to **Albert > Abilities** and switch on what you want your assistant to be able to do. Everything else works out of the box.

== Frequently Asked Questions ==

= Which AI assistants can I connect? =

Claude, Claude Code, ChatGPT, Cursor, VS Code, and any other assistant that supports the Model Context Protocol. Albert shows the exact steps for the one you pick.

= Do I need the MCP Adapter plugin? =

Install it now if you can: Albert offers to do it with one click. This version still includes its own copy, so everything works without the plugin. Albert 1.8.0 will not, and without the plugin your assistants cannot connect after that update.

= Do I need to know anything technical? =

No. Copy a URL, paste it into your assistant, approve the request. There are no config files, no API keys to generate and no code.

= Can my AI assistant break my site? =

It can only do what you switched on, and never more than the person who approved it. Write and delete abilities start off, permanent deletes wait for your approval, and you can revoke a connection at any time.

= Will the content look right in the block editor? =

Yes, for WordPress's own common blocks: Albert writes the markup the editor expects. Blocks from other plugins can still need a look. Classic editor sites are supported too.

= Does my AI assistant see my visitors' and customers' personal data? =

Not by default. New sites start on Strict, which masks email addresses, phone numbers and IP addresses in what your assistant looks up, and names and postal addresses in Albert's own user, customer and order tools. On Balanced, your assistant can ask for the real details when you need them. Off shows everything.

= Is my AI assistant connection secure? =

Yes. Connections use OAuth 2.0, the same standard as Google and GitHub. Your assistant gets a short-lived token that refreshes itself, and no password is ever shared.

= What is in the Claude Desktop install file? =

Claude Desktop cannot reach a site that only runs on your computer through its usual connectors, so for a local site Albert offers a small install file instead. It holds your site's address and Albert's small connector, which Claude Desktop runs on its own built-in Node.js. There is no password or key inside: Claude still asks you to approve the connection in your browser. The connector remembers that approval in the `.albert-ai-butler/claude-desktop` folder in your home folder. Revoking Claude Desktop on the Connections screen ends the connection, and deleting that folder removes what it saved. The connector is plain, readable code in `assets/claude-desktop/`.

= Does it cost anything? =

Albert is free. [Albert Premium](https://albertwp.com) is optional and adds per-role and per-user permission rules, custom post type support, and a full activity log with filters and retention.

= Do I need WooCommerce? =

No. Albert works with WordPress core out of the box. WooCommerce actions appear automatically when WooCommerce is active.

= Can I add my own actions? =

Yes. Register them with the WordPress Abilities API and they appear on the Abilities screen alongside Albert's own. See the [Abilities API documentation](https://developer.wordpress.org/apis/abilities-api/).

= Does this work with multisite? =

Yes, per site: each site on a network has its own connections, settings and approvals. Managing the whole network from one screen is on the roadmap.

= What are the requirements? =

WordPress 7.1 or higher, PHP 8.2 or higher (8.3+ recommended), MySQL 8.0+ or MariaDB 10.5+, HTTPS (OAuth 2.0 requires it), and any permalink setting other than Plain.

= Where do I get support? =

On the [WordPress.org support forums](https://wordpress.org/support/plugin/albert-ai-butler/).

== Screenshots ==

1. Dashboard: your connected assistants, what they did recently, and what needs a decision from you
2. Connections: who may connect, and which assistants are connected right now
3. Abilities: everything an assistant can do, labelled Read, Write or Destructive, each with its own switch
4. Review new abilities: what an update or another plugin adds stays off until you decide
5. Approvals: permanent deletes and other risky changes wait here until you decide
6. Notifications: problems and warnings in one place, on every Albert screen
7. Skills: short guides that teach your assistant how you work, Albert's and your own
8. Context: your instructions, and exactly what Albert tells an assistant about your site

== Changelog ==

= 1.7.0 =
Teach your assistant how you work with your own skills, let it look at your images, and use what WordPress 7.2 adds. Also closes a way to look up personal details of administrators.

**Features**

* **Your own skills.** Write short guides for one kind of task, such as your house style, in Albert > Skills. Start from an example, upload a file, or edit the skills Albert brings. Earlier versions are kept, and you can switch each skill on or off.
* **Skills at the right moment.** Your assistant gets a skill right before it uses the abilities the skill is about. Assistants that support skills themselves, such as Claude Code, list Albert's as their own.
* **Look at an image.** Switch on View Image and your assistant sees the picture itself, so alt text describes what is really in it. Camera data such as the location is removed first. Off until you switch it on.
* **Alt text for each place.** The same image can get different alt text on each page, or be marked as decorative.
* **Plugins.** Your assistant can list your plugins, their versions and waiting updates.
* **Ready for WordPress 7.2.** Search users and content with WordPress's own new abilities. Privacy mode covers them too. Switch moves you from an Albert ability to its WordPress replacement in one step, with Undo.

**Improvements**

* **MCP Adapter plugin needed from Albert 1.8.0.** Albert 1.8.0 will no longer include its own copy. Without the plugin, assistants cannot connect after that update. Everything keeps working in this version, and Albert offers to install the plugin for you.
* View User, Find Users, Find Posts, Find Pages, View Post and View Page are deprecated on WordPress 7.2. They keep working until a future release removes them.
* New abilities wait on a review list until you switch them on or mark them as reviewed.
* Problems and warnings are in one place: the bell on every Albert screen. Dismissing a warning hides it for the whole site.
* Anyone on your site can be allowed to connect an assistant, also someone who cannot edit content. An assistant of someone who does not work on the site does not get your instructions or skills.
* Your assistant only sees the abilities your account may run.
* Safe mode also holds WooCommerce order notes that are emailed to the customer.
* On Balanced and Strict, part of an email address no longer finds anyone.
* The connection guides match how each app connects today, with steps for ChatGPT Desktop on a local site.
* The Claude Desktop install file is much smaller. A file you installed before keeps working.
* The plugin download is about 800 KB smaller, and the Abilities and Skills screens load faster.

**Fixes**

* Assistants can connect on servers without a default OpenSSL configuration, such as Local and many Windows setups, and to a site in a subdirectory when the main site also runs Albert.
* Assistants that leave out the protocol version after connecting no longer get an error.
* With MCP Adapter 0.7.2 or later, an assistant that sends wrong input is told which fields an ability accepts.
* Blocks: preformatted code keeps its line breaks, wrapped text keeps its words apart, Custom HTML is no longer saved empty, and new inner blocks and citations are saved in the right place.
* A block with an alignment it does not offer is refused with the right way to do it, instead of being saved broken.
* In a long post read in parts, editing a block by its address no longer changes another block.
* Term descriptions keep the HTML your posts allow.
* Find Users finds everyone your account may list.
* Find Orders no longer fails when the list reaches a refund.
* Disconnect on the Connect screen also works when an administrator signed the assistant out just before.
* Connection and last-used times are right when the database does not run in UTC.
* On a network, a site administrator can find the site's users, and a new user no longer gets an extra password email.
* On a WooCommerce store, people who cannot edit content can open Albert's setup and approval links.
* On a phone, Albert's tabs no longer sit under the admin bar.

**Security**

* Personal details of people who work on your site only show to someone who may edit them. Before, the assistant of a shop manager, or of a site administrator on a network, could look up an administrator.
* Someone who does not work on the site gets posts and pages as visitors see them, not the stored text.
* Privacy mode also masks personal data that another plugin returns as objects, and customer searches follow your privacy setting.

**Developer**

The full list, with every new hook and field, is in [README.md on GitHub](https://github.com/YourMark/albert-ai-butler#170). What to check in your own code:

* `KeyManager::get_private_key()` and `get_public_key()` throw `KeyGenerationFailed` when the keys cannot be created, instead of returning an empty string.
* `albert/connections/allowed_user_capability` defaults to `''` (every user) instead of `edit_posts`. Return `edit_posts` to keep the 1.6.0 behaviour.
* For a user the caller may not edit, `albert/view-user` and `albert/find-users` return the login, email, names, roles and registration date empty. `albert/woo-view-customer` returns `customer_permission_denied` for someone who works on the site.
* For a user who does not work on the site, such as a customer, the post and page abilities return the rendered content, not the stored markup.
* Validation errors use WordPress's own codes: `ability_output_schema_mismatch` or `ability_output_rejected` from WordPress 7.3, `ability_invalid_output` before it.
* Deprecated from WordPress 7.2: `albert/view-user`, `albert/find-users`, `albert/find-posts`, `albert/find-pages`, `albert/view-post` and `albert/view-page`. They keep working; no removal date is set. Hooks on these ids do not fire for calls made through `core/users-query` or `core/content-query`.
* Deprecated: `albert/skills/files` (use `albert/skills/registry`), `ClaudeDesktopBundle::BRIDGE_VERSION`, `Attention::dismiss()`, `Attention::is_dismissible()`, `Attention::DISMISSED_META`, `Attention::DISMISS_ACTION`, `Dashboard::handle_dismiss_attention()`, `AbilitiesManager::render_new_abilities_notice()` and `AdapterNudge::render_screen_notice()`.
* The bundled MCP Adapter is 0.7.3. Albert 1.8.0 removes it: `lib/mcp-adapter/` goes, so do not load the adapter from there.
* Removed: the bundled mcp-remote build. The Claude Desktop connector is plain Node.js in `assets/claude-desktop/`.

**Credits**

* [Marinus Klasen](https://profiles.wordpress.org/mklasen/) for asking to see the plugin versions through the assistant.

= Earlier versions =

Older releases are in `changelog.txt`, which comes with the plugin.

== Upgrade Notice ==

= 1.7.0 =
Security: the assistant of a shop manager, or of a site administrator on a network, can no longer look up personal details of administrators. Adds skills, images and WordPress 7.2 support. Albert 1.8.0 will need the MCP Adapter plugin: install it now.

= 1.6.0 =
Requires WordPress 7.1 and PHP 8.2. Error codes lost their albert_ prefix, so check any code that compares them.

= 1.5.1 =
Security release: closes a way an approval could be sent to someone else, and stops several leaks to connected assistants. Update now.

== Privacy Policy ==

Albert runs entirely on your own site. It has no servers of its own and sends no data about your site or your usage to its makers or anyone else. The requests it makes are listed under External services below.

**What reaches your assistant.** Only the site context you choose to send, and the results of the actions you have switched on, for the person who approved the connection, within their WordPress permissions. Before a result leaves your site, Albert masks the personal details it recognises according to your privacy mode: Strict, Balanced or Off. That includes results from WordPress itself and other plugins' actions. New sites start on Strict. An image reaches it only with View Image switched on, as the picture itself without its camera data. What your assistant's provider then does with it is covered by their own privacy policy.

**What Albert keeps, in your own database:**

* **Connections**: the apps you approved and their tokens. Access tokens last an hour and refresh tokens 30 days; expired tokens are deleted daily, and apps that never finish connecting are removed after a week. Revoke any connection at any time.
* **Activity**: for each action, the two most recent results of each kind, with who ran it and any error message. No inputs or outputs are stored. Albert Premium keeps a fuller log, including what was sent and returned, for 90 days by default.
* **Safe mode requests**: a held request, with the input the assistant sent, until you decide or it expires (after an hour by default). Decided requests are deleted after 30 days.
* **Your settings, instructions and skills**: what you choose and write on Albert's screens, with earlier versions of your skills.
* **Connected apps**: the name and version each assistant's app reports, for support. Shown in Site Health.

Uninstalling Albert removes its tables and settings. On a multisite network this currently covers the main site only, and skills on every site.

== External services ==

Albert has no service of its own. It makes these requests, and only these:

* **The AI assistant you connect.** Your assistant's app (for example Claude or ChatGPT) signs in to your site and sends requests to it. What Albert returns goes to that assistant's provider, under their own terms and privacy policy. You choose the provider by connecting it; nothing is sent until you approve a connection.
* **Files your assistant asks to upload from a web address.** When an assistant uploads media by URL, your site downloads that file from the address the assistant gave, through WordPress's own safe download functions.
* **Embeds.** When an assistant writes a bare link to a video or post into content, WordPress's own oEmbed looks it up at that provider (for example YouTube), exactly as it does when you paste a link in the editor.
* **Site Health.** Albert checks that your site's own sign-in address can be reached, by requesting it from your own site.

== Source code ==

The admin screens' JavaScript is compiled from `assets/src/` with `npm run build`; the source is in [Albert's repository](https://github.com/YourMark/albert-ai-butler). The Claude Desktop connector in `assets/claude-desktop/` is not compiled: it ships as written.

== Credits ==

Developed by Mark Jansen, Your Mark Media
Website: https://yourmark.nl
Plugin URL: https://wordpress.org/plugins/albert-ai-butler/

Built with:
* league/oauth2-server for OAuth 2.0 implementation
* Model Context Protocol (MCP) for AI assistant connectivity
* WordPress Coding Standards
