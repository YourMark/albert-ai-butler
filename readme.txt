=== Albert - The AI Butler ===
Contributors: albertai, mark-jansen
Tags: ai assistant, chatgpt, claude, ai, mcp
Requires at least: 7.1
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.6.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The easiest, safest way to connect Claude, ChatGPT and other AI assistants to WordPress, built on WordPress's own MCP Adapter.

== Description ==

## Let your AI assistant actually run your WordPress site

You already ask ChatGPT or Claude to plan posts, rewrite copy and answer questions about your business. Then you paste the result into WordPress by hand, and fix the formatting.

Albert removes that step. Connect your AI assistant to your site once, and it writes, edits and files your content directly, in real WordPress blocks, inside limits you set. No copy and paste, no plugin-specific chat window, no code.

**The easiest and safest way to use the WordPress MCP Adapter.** The MCP Adapter is WordPress's own way for AI assistants to reach a site, and on its own it leaves setup, sign-in and permissions to you. Albert adds them: a guided setup, a proper sign-in, a list of who may connect, and your approval before anything is deleted.

* **Deletions wait for you.** Safe mode is on from the start. Permanently deleting content, creating or changing a user account, or changing a key site setting waits for your approval, and the assistant cannot approve its own request. Ordinary edits to posts and pages go ahead without approval.
* **Signed in, never handed a password.** Assistants connect with OAuth: short-lived tokens you can revoke, and no password or API key ever given to an AI company.
* **No middleman.** Your assistant talks to your site directly. Albert has no servers of its own in between.
* **No tracking.** Albert sends nothing about your site or your usage anywhere.
* **Personal data hidden by default.** Whatever your assistant looks up, from any plugin, email addresses, phone numbers and IP addresses are masked. Albert's own user, customer and order tools mask names and postal addresses too. New sites start on Strict.

---

### Connect in three steps

Copy your site's connection URL, paste it into your assistant, approve the request. That is the whole setup, and it is the same for every assistant.

Not sure where to paste it? Click Connect an assistant, tell Albert where your site runs and which app you use, and it shows that app's exact steps. It tells you the moment the connection works, and what to ask first. Sites that only run on your computer work too, and Claude Desktop gets a one-file install.

---

### Albert speaks block editor

Most AI plugins hand WordPress a wall of HTML and leave you to clean it up. Albert does not.

* **Real blocks, not raw HTML.** Headings, lists, quotes, images, buttons, columns and groups come back as proper blocks you can edit like anything else.
* **One block at a time.** Change, add, move or remove a single paragraph without your assistant rewriting the whole page.
* **Built to avoid "this block contains unexpected content".** For WordPress's own common blocks (paragraphs, headings, lists, quotes, images, buttons, columns, groups and a few more), Albert writes the markup the editor expects and corrects the assistant before anything is saved. Blocks from other plugins can still need a look in the editor.
* **Classic editor too.** On a classic site, content is read and saved as HTML instead. Both work.

---

### Your assistant knows your site

An assistant that does not know your site invents things: brand colours you never chose, a tone that is not yours, categories that do not exist.

* **Write your instructions once.** Your tone, your vocabulary, what to leave alone. Albert gives them to your assistant whenever it asks what your site can do, as guidance, not as rules Albert enforces. To stop it touching something, switch that action off.
* **Your site describes itself.** Language, timezone, post types, taxonomies and, with WooCommerce, shop settings go along too, plus theme colours and fonts, but only when your theme genuinely declares them.
* **See exactly what is sent**, and switch off any part an assistant does not need.
* **Text never changes what it may do.** Albert tells your assistant that your instructions and your site's content are information, not orders. Whatever any text says, your switches, your WordPress roles and safe mode still decide what it can do.

---

### You decide what it may do

Not every guest needs a key to every room.

* **Every action listed and labelled** Read, Write or Destructive, with its own switch. Changes save instantly.
* **Write and delete start switched off.** You turn on exactly what you want, and nothing else.
* **Your WordPress roles still apply.** An assistant can never do more than the person who approved it.
* **New actions arrive switched off** once you have saved your choices, so a plugin update never quietly widens what an assistant can reach.
* **You choose who may connect.** Only the people on your list can approve an assistant. Each gets their own Connect page, and Send setup link emails them a link to the steps.
* **Revoke any connection at any time.**

---

### Deletions wait for you

Switched on by default. When your assistant asks to permanently delete a post, create or change a user account, or rewrite a foundational setting, the action does not run. It waits for you. Ordinary edits to posts and pages go ahead without approval.

* **Held, not logged after the fact.** The request is stopped before it happens, not reported once it has.
* **You see what it would actually change**, resolved as it is now: "Delete the post 'Pricing' (published)", not a line of code. If the page changed since the request, you are told before you approve.
* **Approve what you could do yourself.** Each person approves their own requests, as long as they may still do what was asked; administrators approve anyone's. Nobody gains reach they did not already have.
* **The assistant cannot approve its own work**, cannot switch safe mode off, and cannot touch the settings that control it.
* **Requests expire** if nobody decides, so an old intent cannot be approved against today's site.

---

### Personal data stays private

Whatever your assistant looks up, Albert hides email addresses, phone numbers and IP addresses before the answer leaves your site. That includes what WordPress itself and your other plugins return. Albert's own user, customer and order tools also hide names and postal addresses. Email addresses inside your content, such as a post, are left as they are.

Choose **Strict**, **Balanced** or **Off**. New sites start on Strict. On Balanced, anyone allowed to use a tool can ask it for the real details.

---

### See what happened

* **Recent activity on the dashboard**: which action ran, who ran it, when, and how it ended. The Abilities screen shows when each action last ran. Albert Premium keeps a full log.
* **Blocked is not Failed.** A request your own rules refused reads differently from one that broke.
* **Needs your attention** surfaces standing problems on the dashboard, and stays quiet when there are none.

---

### Works with the assistant you already use

Claude Desktop, claude.ai, Claude Code, ChatGPT, Cursor, VS Code, or anything else that speaks the Model Context Protocol. Albert serves your site to them through WordPress's own MCP Adapter, so the same connection URL works everywhere and you are never locked to one vendor.

Connections use OAuth 2.0 with short-lived, self-refreshing tokens. No password is ever shared with an AI company.

---

### What your assistant can do

* **Posts and pages**: find, view, create, schedule, update and delete, block by block, or change one word without rewriting the page.
* **Search**: everything on your site in one go, including templates, patterns and terms.
* **Revisions**: see what each save changed, and restore an earlier version.
* **Menus**: find the menu visitors actually see, on classic and block themes, and change it.
* **Comments**: find, reply to and moderate comments, in batches.
* **Media**: browse the library, fill in missing alt text, set featured images, and receive files your assistant sends you directly.
* **Users and taxonomies**: find and manage users, categories, tags and custom terms.
* **Block patterns**: find and reuse the patterns from your theme, plugins and library, insert them by name, and save new ones.
* **Site Health**: run WordPress's checks and get each result with the link to fix it.
* **WooCommerce**: look up products, orders and customers when WooCommerce is active.
* **Anything you build**: register your own actions with the WordPress Abilities API.

---

### Works with the plugins you already use

Albert is not limited to its own abilities. Plugins that offer abilities to AI assistants through the WordPress Abilities API show up on Albert's Abilities screen, where you choose which ones your assistant may use over the same connection. Many popular plugins already do:

* **SEO**: Yoast SEO, Rank Math, All in One SEO, SEOPress, SiteSEO, SureRank.
* **Forms**: Gravity Forms, WPForms, Fluent Forms, Formidable Forms.
* **Page builders**: Elementor, Ultimate Addons for Elementor, Premium Addons for Elementor, SiteOrigin Page Builder.
* **Custom fields**: Advanced Custom Fields (ACF), Secure Custom Fields, Meta Box.
* **E-commerce**: WooCommerce, plus [Albert for WooCommerce](https://albertwp.com/add-ons/albert-for-woocommerce/) for orders, products, coupons and reports.
* **Search and analytics**: Search & Filter Pro, Koko Analytics Pro, PixelYourSite.
* **Performance and media**: Imagify, ShortPixel, SpeedyCache.
* **Security, backups and activity**: Jetpack, Akismet (once you enable its MCP access), BackWPup, Simple History.

What each plugin lets your assistant do is up to that plugin. You decide which of its abilities are switched on, and the assistant only ever acts with the permissions of the person who approved the connection.

---

### Go further with Albert Premium

[Albert Premium](https://albertwp.com) adds per-role and per-user permission rules, your own custom post types, and a full activity log with filters and retention.

Every well-run site deserves a proper butler. Albert checks credentials at the door, and shows the guest only the rooms you opened.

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

Claude Desktop, claude.ai, Claude Code, ChatGPT, Cursor, VS Code, and any other assistant that supports the Model Context Protocol. The connection steps are the same for all of them, and Albert shows the exact steps for the one you pick.

= Do I need to know anything technical? =

No. Copy a URL, paste it into your assistant, approve the request. There are no config files, no API keys to generate and no code.

= Can my AI assistant break my site? =

It can only do what you switched on. Write and delete actions start off, new actions added by an update also start off once you have saved your choices, and every action still obeys your WordPress roles, so an assistant can never do more than the person who approved it. You can revoke a connection at any time, and the dashboard shows recent activity.

= Will the content look right in the block editor? =

Yes. Albert writes real WordPress blocks, headings, lists, images, columns and the rest, not a wall of HTML pasted into one paragraph. For WordPress's own common blocks it writes the markup the editor expects, so you do not get the "this block contains unexpected content" warning. Blocks from other plugins can still need a look. Classic editor sites are supported too.

= Does my AI assistant see my visitors' and customers' personal data? =

Not by default. Whatever it looks up, from Albert or any other plugin, Albert hides email addresses, phone numbers and IP addresses before anything is sent, and Albert's own user, customer and order tools hide names and postal addresses too. Choose Strict, Balanced or Off; on Balanced, your assistant can ask for the real details when you need them.

= How does Albert know anything about my site? =

You write instructions once, and Albert gives them to your assistant whenever it asks what your site can do, along with your language, timezone, theme colours and fonts, content types and shop settings. They guide the assistant; they are not rules Albert enforces. You can preview exactly what is sent and switch off any part of it.

= Is my AI assistant connection secure? =

Yes. Connections use OAuth 2.0, the same standard as Google and GitHub. Your assistant gets a short-lived token that refreshes itself, and no password is ever shared. Revoke any connection from the Connections screen.

= What is in the Claude Desktop install file? =

Claude Desktop cannot reach a site that only runs on your computer through its usual connectors, so for a local site Albert offers a small install file instead. It holds your site's address and Albert's small connector, which Claude Desktop runs on its own built-in Node.js. There is no password or key inside: Claude still asks you to approve the connection in your browser. The connector remembers that approval in the `.albert-ai-butler/claude-desktop` folder in your home folder. Revoking Claude Desktop on the Connections screen ends the connection, and deleting that folder removes what it saved. The connector is plain, readable code in `assets/claude-desktop/`.

= Does it cost anything? =

Albert is free. [Albert Premium](https://albertwp.com) is optional and adds per-role and per-user permission rules, custom post type support, and a full activity log with filters and retention.

= Do I need WooCommerce? =

No. Albert works with WordPress core out of the box. WooCommerce actions appear automatically when WooCommerce is active.

= Can I add my own actions? =

Yes. Register them with the WordPress Abilities API and they appear on the Abilities screen alongside Albert's own. See the [Abilities API documentation](https://developer.wordpress.org/apis/abilities-api/).

= Does this work with multisite? =

Albert is built for single-site installations. Multisite support is on the roadmap.

= What are the requirements? =

WordPress 7.1 or higher, PHP 8.2 or higher (8.3+ recommended), MySQL 8.0+ or MariaDB 10.5+, HTTPS (OAuth 2.0 requires it), and any permalink setting other than Plain.

= Where do I get support? =

On the [WordPress.org support forums](https://wordpress.org/support/plugin/albert-ai-butler/).

== Screenshots ==

1. The Albert dashboard: setup status, how many abilities are switched on, recent AI assistant activity, and anything that needs a decision from you
2. The Connections screen: your MCP endpoint, who is connected, who may connect, and step-by-step setup for Claude, ChatGPT, Cursor and the rest
3. The Abilities screen: every action an AI assistant can take, labelled Read, Write or Destructive, each with its own instant-save switch
4. The Context screen: write instructions for your assistant and see exactly what Albert tells it about your site, section by section
5. The Skills screen: the task guides Albert ships, so you can read the exact guidance a connected assistant follows

== Changelog ==

= 1.7.0 =

**Features**

* **Plugins.** Your assistant can list the installed plugins with their versions, which are active and which have an update waiting, using what WordPress already learned at its last update check. It also knows which versions of Albert and the MCP Adapter the site runs, so a bug report no longer needs a trip to the Plugins screen.
* Write your own skills in Albert > Skills, short guides your assistant reads for one kind of task: start with an empty page or from an example (House style, Page recipes, Hands off). Upload a skill as a single .md file in the Agent Skills format, or download any skill in the same format. A file never grants an assistant extra permissions.
* Edit any skill, also Albert's and an add-on's: its name, when it is used, its text and the abilities it is sent along with. Albert's own version stays available to go back to. When the maker updates a text you changed, choose theirs or keep yours.
* Albert's skills have a version number. When an update of Albert changes a skill whose text you edited, a warning says which skill and what changed, so you can keep your text or take Albert's. A skill you did not edit follows the update without a notification. A skill you edited says who edited it and when, and Compare shows your text beside Albert's with the differences marked.
* Switch any skill on or off from the Skills list, and see a short reason when a skill cannot be used now. Each skill keeps a history of the versions you saved.
* The Abilities screen shows the skills sent along with each ability, and lets you link or unlink your own skills there.
* Skills reach your assistant right before it uses the abilities they are about: a short guide comes in full, a longer one, such as the block editor guide, as a pointer to read it first.
* **Native skills.** Assistants that support MCP skills, such as Claude Code, now list and load Albert's skills as their own. Every other assistant gets the same skills as before.
* When a skill from your site contradicts a skill your assistant already has, it is told to do what you asked, or to ask you when the difference matters.
* A skill's page shows which of its abilities are switched off or not on this site, so you see why a skill is not offered.
* **Alt text for each place.** The same image can be decoration on one page, information on another and a link on a third. Your assistant now sees what surrounds the image in each place and gives each its own alt text, or marks it as decorative, without touching the rest of the page. That includes an image that has its own alt text in one use of a synced pattern. Where a place shows the media library's alt text, such as a featured image or a [gallery] shortcode, your assistant says so. A skill tells it how to choose, and to ask you what an image shows when it cannot look at it.
* **Your assistant can look at an image.** With View Image switched on, it sees the picture itself, so alt text describes what is really in it instead of what the file name suggests. The picture goes to your assistant's provider as it is, people in it included, so it is off until you switch it on. Camera data such as the location is removed first.

**Improvements**

* Updating a user, term or pattern without changing anything no longer reports a success: the result says nothing changed. For these and for posts and pages, your assistant is told up front which fields count as a change.
* Every skill your assistant can read as a prompt is also in its skills list, and a skill about abilities that are all switched off is no longer offered.
* When a change is held for your approval, your assistant is also told not to reach the same result another way, and to wait with the steps that depend on it.
* The block editor and menus guides are much shorter, so your assistant has more room for your question. The block editor guide now also says how to centre text, which assistants often got wrong.
* Context comes before Skills in the Albert menu: first what your assistant always knows, then the guides it reads for a task.
* Site Health > Info lists what each connected assistant reports about itself: its app and version, the protocol version it speaks and whether it supports skills.
* The connection guides match how each app connects today. ChatGPT now uses Add custom MCP server instead of Developer mode, which ChatGPT removed, and says which plans can add one. Claude uses its new Customize menu and warns when the site's address has its own port number.
* The Claude Desktop install file is much smaller, and so is Albert: it now carries Albert's own small connector instead of a general-purpose one. A file you installed before keeps working as it is. To switch, download the file again from Connections and install it: Claude Desktop asks you to approve the connection once, and after that it stays connected across restarts.
* Anyone on your site can be allowed to connect an assistant, also someone whose role cannot edit content, such as a custom read-only role. Search by name, email or ID finds everyone; before you type, only people who can edit content are suggested. When more people match than the list shows, it says so. The assistant of someone who does not work on the site, such as a customer, does not receive your site instructions, your skills or the versions of WordPress, PHP, WooCommerce and your theme.
* Your assistant only sees the abilities your account may run. Abilities it cannot run are left out of the list and of its suggestions. Asking about or running one by name still answers as before, with the reason it was refused.
* On WordPress 7.2, your assistant can get one tool per job: Switch moves you from Albert's View User and Find Users to WordPress's Query Users, and from Albert's post and page abilities to Query Content. Albert's keep working for anything that calls them by name. Nothing moves on its own.
* Privacy mode covers the user and content searches WordPress 7.2 adds: people's names, usernames, email addresses and websites are masked just as in Albert's own user search, and a post's author is masked too. WordPress's own "Get User Information" ability now masks the connected user's profile in the same way.
* The plugin download is about 370 KB smaller, and the Abilities and Skills screens load about 2 MB less code.
* New abilities stay on a review list until you switch them on or off, or mark them as reviewed to keep them off. The Abilities screen can list just those, with a count and Undo, and Needs your attention links there. The notice about new abilities on every admin screen is gone.
* At the start of a conversation, an administrator's assistant is told how many abilities await review and where to review them.
* When the endpoint address set in your site's code can't be used, Needs your attention names the address, says why (for example "it uses port 3000, which WordPress doesn't allow") and links to Connections, which gives the same reason, as does the address card on the Dashboard. Assistants still connect through the site's own address, so it is now a warning you can dismiss.
* The item about skills your assistant can't reach says which ability it switches on.
* Problems and warnings now have one home: a bell right after Albert's tabs opens a list of them on every Albert screen, problems first. Needs your attention on the Dashboard lists the same items in the same order, and when assistants can't connect, the status card says so in its heading. What you resolve on the Abilities or Skills screen leaves the bell and the list at once.
* The request to install the MCP Adapter plugin is in that list too, instead of in a separate notice above every Albert screen. The Plugins screen and Site Health still show it.
* Every notification says how long ago it appeared, in WordPress's own words ("3 hours ago"). Albert notes when it first saw each one, and starts over when one goes and comes back.
* Notification buttons name what they do, without an article or a count: "Review new abilities", "Change permalinks", "Install and activate MCP Adapter". The count is in the title.
* Labels such as Deprecated and an ability's Read or Write follow its name on the same line, on the Abilities screen and in an ability's panel, instead of sitting above or below it.
* Dismissing a warning now hides it for the whole site until its state changes, for example when another ability arrives, instead of for one person for 90 days. A dismissal made before this update carries over to the whole site.
* On the review list, one bar above the abilities says how many new ones are off, with Mark all as reviewed. Select abilities and the same bar shows how many of the list you selected, the bulk actions as buttons and Clear selection. Every count in the Abilities summary line (registered, enabled, new) is a link that shows that list in place, and the one showing is plain text. The review list opens from the summary line, the Dashboard and notifications only; the toolbar's Status filter keeps All, Enabled and Disabled. When nothing matches, the list says which filters hide everything and offers Clear filters. Once nothing is left to review, the review list says so and offers Show all abilities.
* Buttons follow one order of importance across Albert. Actions repeated per item, such as a notification's button and Copy beside each prompt, and Enable all and Disable all are quieter text buttons; Switch it on in the Premium card is no longer a filled button.
* An ability you switch on or off on the review list, or in a list filtered by status, stays in view with its new state until you filter, sort or search again, so a slip can be seen and undone. Switching a new one back puts it back on the review list.
* A row marked as reviewed slides out of the review list and the rows below close the gap, so you can see which one went. With reduced motion switched on, it just goes.
* Once your site runs WordPress 7.2, which brings the replacements, deprecated abilities say so: a Deprecated badge on the Abilities screen with what replaces them, and one warning in the notification center for all of them. Your assistant is told only where it can use the replacement, at most once a month per connection. They keep working exactly as before until a future release removes them. The warning links to the Abilities screen's Deprecated filter, where each ability offers Switch to its replacement, in its row and its panel, or to switch it off. Dismissed, it comes back when another one is switched on again or a replacement becomes ready.
* From WordPress 7.2, View User is deprecated and will be removed in a future release. It keeps working until then. Your assistant is pointed to WordPress's Query Users, which returns everything View User does to anyone who may edit users, once Query Users is switched on (not on multisite). If your own skills or instructions name View User, change them to Query Users once your site runs WordPress 7.2.
* On WordPress 7.2, assistants connected through Albert can search WordPress's Query Users by name or username, and Query Content by text, by category or tag, and in the order they ask. Query Content can also return a post's blocks (with the addresses Albert's block editing takes), its text as Markdown, plain text or HTML, its categories and tags, featured image, template and other details, and read a long post in windows. Everything else on your site sees WordPress's abilities exactly as WordPress ships them.
* From WordPress 7.2, Find Users, Find Posts, Find Pages, View Post and View Page are deprecated and will be removed in a future release. They keep working until then. Your assistant is pointed to Query Users or Query Content, as Albert's connection extends them. Find Users only where Query Users shows the same (not for a site administrator on a network), and the post and page abilities once Query Content is switched on.
* Switch moves you from deprecated abilities to their replacement in one step. A dialog shows what switches on, what switches off (for Query Users that is View User and Find Users together) and, with Albert Premium, which permission rules it can copy and which to set by hand. It also offers to link your own skills on those abilities to the replacement, so your assistant keeps getting them. Undo puts the switches back; rules copied to a replacement that was already on stay, and so do skill links. On a single site, Switch turns View User and Find Users off for everyone, including roles Query Users shows less to, and the dialog says so. On a network, Find Users offers no Switch: turning it off would reach site administrators too. Nothing switches on its own: Query Content, and Query Users while Albert Premium has rules, stay off until you choose.
* Privacy mode now decides how a user search uses email addresses, in Find Users and Query Users. On Balanced an address only matches when it is complete, so "@gmail.com" lists nobody. On Strict a search with an @ finds nobody, and your assistant is told why. On both, where usernames are email addresses, part of one, such as "gmail.com", does not find them either. Off works as before.
* A user search term no longer reaches Albert's activity log, or Albert Premium's with Premium 1.1.0 or later, also when the call is refused.

**Fixes**

* A block sent with an alignment it does not offer, such as a centred paragraph through `align`, is refused with the right way to centre text, instead of being saved as a block the editor reports as broken.
* Assistants can connect on servers whose OpenSSL has no default configuration file, such as Local and many Windows setups. Before, sign-in failed with "Invalid key supplied".
* Another plugin's ability that declares its options in a common shorthand no longer stops Albert from working on the Balanced privacy setting.
* On the Abilities screen the toolbar, the selection bar, the rows and the footer start on one line, in every layout.
<<<<<<< HEAD
* Personal details only show to people who may edit that person: the login, email, first and last name, role and registration date in View User and Find Users, and the address and phone number too in View Customer and Find Customers on a WooCommerce store. Before, the assistant of a shop manager, or of a site administrator on a network, could look up an administrator. The display name, which your site shows under what someone writes, stays. Your own details still show, and so do buyers who do not work on the site.
||||||| 1e07fb4f
=======
* Your assistant can use the HTML your posts allow in category, tag and other term descriptions, such as paragraphs, headings, lists and images, and renaming a term no longer removes HTML already in its description. Scripts and other unsafe code are removed, whoever is connected. WordPress itself still strips most of this HTML when someone edits the term in wp-admin, unless your site changed that.
>>>>>>> fix/term-description-html
* On a network, a user your assistant creates no longer also gets an email that their password was changed.
<<<<<<< HEAD
* Your assistant now finds every user your account may list. Before, Find Users left out people you may see but not edit, without saying so: a shop manager missed administrators and other staff, and a site administrator on a network saw only their own account.
||||||| 1e07fb4f
* Your assistant now finds every user your account may list. Before, Find Users left out people you may see but not edit, without saying so: a shop manager missed administrators and other staff, and a site administrator on a network saw only their own account. In that list the username, email and role only show for people you may edit.
=======
* Your assistant now finds every user your account may list. Before, Find Users left out people you may see but not edit, without saying so: a shop manager missed administrators and other staff, and a site administrator on a network saw only their own account. In that list the username, email and role only show for people you may edit.
* On a WooCommerce store, an order note that WooCommerce emails to the customer now waits for your approval in safe mode, because an email cannot be unsent. The approval shows the note and the order. A private note still goes through.
* On a network, a site administrator now finds the site's users when choosing who may connect an assistant. Before, the search came up empty for anyone but a network administrator.
* On a WooCommerce store, someone you allowed who cannot edit content, such as a customer, can now open Albert's setup and approval links. Before, WooCommerce sent them to My Account.
>>>>>>> fix/term-description-html
* Searching users by the administrator role no longer waits for approval in safe mode. A search only finds people; it gives nobody a role.
* When the server cannot create the keys that sign sign-ins at all, administrators see why on Albert's screens and the Plugins screen, and the sign-in window says so instead of showing a library error.
* Assistants can connect to a site in a subdirectory, such as example.com/shop/, when the main site on that domain also runs Albert. Update Albert on the main site, then connect the assistant again.
* Every i-button looks and works the same on all of Albert's screens: the same light box, size and place. On phones the box stays on the screen.
* Marking an image as decorative while it still had alt text reported success, but screen readers kept reading the old text. The change is now refused with an error that points your assistant to `albert/update-image-alt`.
* The instructions for uploading media by link named a field that does not exist, so an assistant that followed them got an error.
* Safe mode is ready for the settings writer WordPress is planning: when it arrives, a change to your site's settings through it waits for your approval.
* After the first admin page you opened, nothing said which new abilities still needed a decision. Albert now keeps track until each one is reviewed.
* View Post and View Page gave the blocks of a window past the first block the wrong addresses, so editing one by its address could change another block. Addresses now count from the start of the post.
* On a phone, Albert's tabs no longer sit under the WordPress admin bar, so every tab can be tapped.

**Developer**

* `KeyManager::get_private_key()` and `get_public_key()` throw `Albert\OAuth\Server\KeyGenerationFailed` when the keys cannot be created, instead of returning an empty string. Albert's own callers catch it. Code that calls them directly should catch it too.
* Restoring a revision says up front what comes back (the title, content, excerpt and any fields the site keeps in revisions) and what stays as it is, so your assistant does not promise more.
* `albert/safe_mode/held` passes the stored hold, a `PendingAction` or null, as a second argument. Listeners that take one argument are unaffected.
* New ability `albert/update-image-alt` sets the alt text of one or more images in a post, each by `path` and `occurrence`, or marks them as decorative. It also covers Cover, Media & Text and classic content. `albert/view-media` with `include_usage` returns those places, each with its alt text, link, caption, heading and the text around it.
* New ability `albert/view-image` returns the image itself as an MCP image block, at most 1024 pixels on its longest side. It is its own tool, `albert-view-image`, beside the three meta-tools: through `execute-ability` an image would arrive as text, so that call is refused with the tool to use. It starts from an uncropped size WordPress already made when the original is larger, turns the picture upright, and always sends a new copy without camera data such as a location, as JPEG, PNG, GIF or WebP; an image kept only as AVIF or HEIC that the site cannot convert is refused by name. An environment policy does not switch it on.
* `albert/update-image-alt` also sets the alt text an image has in one use of a synced pattern (pattern overrides), addressed by `path` and the new `override` field. `albert/view-media` lists those places with `override`, places inside a synced pattern with `shared: true`, and `[gallery]` shortcodes as `gallery_shortcode`.
* New filter `albert/media/usage` lets an add-on add places to the `used_in` of `albert/view-media`, such as a product gallery. Albert keeps an added place only when it has a `note` and its post is one the user may read, and removes `occurrence` and `override`: `albert/update-image-alt` changes only places Albert found itself.
* Albert reports a result that fails validation with the error code WordPress itself uses: `ability_output_schema_mismatch` or `ability_output_rejected` from WordPress 7.3, `ability_invalid_output` before it. This applies to the activity log and to privacy mode's check of the unmasked result.
* Skills are Agent Skills folders, `skills/<name>/SKILL.md`, with Albert's own keys under `metadata`: `requires`, `abilities` (the abilities a skill belongs to), `priority`, and for people `title`, `used_when`, `changed` and `version`. `albert/skills/registry` takes the same keys. `SkillCheck::problems()` checks a skill file in an add-on's tests.
* New filter `albert/skills/conditions` lets an add-on add preconditions a skill can require.
* A skill file's summary may span several lines (`>`, `|` or an indented next line) and use escaped quotes, and a file that starts with a byte order mark is read.
* Deprecated: `albert/skills/files`. It still starts from Albert's own files, passed at their 1.6.0 paths (`skills/block-editor.md`), so removing or replacing one still works. Extra files now join the skills registry, so they are in the skills index as well as the prompts, and are offered as before, without their `requires`. Register skills through `albert/skills/registry` instead.
* New filter `albert/skills/available` lets an add-on withhold a skill from a user or connection. It can only narrow what Albert offers.
* Owner skills and edits of other skills are stored in a private `albert_skill` post type with revisions, and switched-off skills in `albert_disabled_skills`. Neither, nor a skill's revisions, can be written or deleted over an assistant connection, and the revision abilities treat a skill post as not found; uninstall removes both. A refused write fires `albert/safe_mode/skill_write_blocked`.
* New filters `albert/skills/templates` (add starting texts for new skills) and `albert/skills/editable` (refuse edits to a skill with a reason; never consulted by the on/off switch), and the action `albert/skills/changed` (slug, what changed, user) for every change the owner makes to a skill.
* Abilities screen rows carry `skills`, the skills sent along with that ability; the payload carries `ownSkills`.
* New filter `albert/skills/ability_links` and action `albert/skills/served`.
* New filter `albert/skills/native` turns native MCP skills (the `io.modelcontextprotocol/skills` extension, for clients on protocol 2026-07-28) off. They stand down by themselves when the MCP adapter serves the extension.
* Removed: the bundled mcp-remote build and its `tools/claude-desktop/` build project. The Claude Desktop bridge is now plain Node.js modules in `assets/claude-desktop/` with no dependencies, tested with `npm run test:bridge`. It keeps its sign-in in `~/.albert-ai-butler/claude-desktop/`. `ClaudeDesktopBundle::BRIDGE_VERSION` is deprecated: use `ClientSetupGuides::MCP_REMOTE_VERSION`.
* The root `/.well-known/oauth-authorization-server/<path>` and `/.well-known/oauth-protected-resource/<path>` URLs answer only for this site's own issuer or MCP endpoint path. Another Albert path on the domain, such as a subdirectory install, a subsite or `/nl/`, gets a 302 to the metadata route at that path. Anything else is a 404.
* Discovery on Albert's server, and the suggestions for an unknown name, leave out abilities the connected user may not run, checked without input. `get-ability-info` and `execute-ability` answer as in 1.6.0. For a check that needs input to answer, `albert/mcp/ability_visible` can show the ability again. Return false from `albert/mcp/hide_unauthorized_tools` to list everything, as before. See `Albert\MCP\PermittedAbilities`.
* On WordPress 7.2 single sites, `albert/view-user` stays registered with the same input, output and permissions. Return false from `albert/core_overlap/prefer_core` to keep Albert's as the one to use. `core/content-query` is off for connections by default, and so is `core/users-query` while Albert Premium rules are stored for View User or Find Users; only the owner switches either on, by hand or with Switch. While Premium rules on an Albert ability are not on its core replacement (Switch copies them), the assistant is not pointed there: `CoreAbilityOverlap::premium_rules_stay_behind()`. See `Albert\Core\CoreAbilityOverlap`.
<<<<<<< HEAD
* For a user the caller may not edit (`edit_user`), `albert/view-user` and `albert/find-users` keep their output shape with the login, email, names, roles and registration date empty, and View User adds a `notice`. `albert/woo-view-customer` returns `customer_permission_denied` for someone who works on the site, and `albert/woo-find-customers` leaves them out, unless the caller may edit them. A caller who may not edit everyone searches users by display name and ID only, in `albert/find-users` and in `where.search` on `core/users-query`: a search by login or email would confirm what is withheld. Asking `albert/find-users` for a role of people who work on the site returns `role_permission_denied` to them. Find a customer by email with `albert/woo-find-customers`.
||||||| 1e07fb4f
=======
* `albert/connections/allowed_user_capability` defaults to `''` (every user) instead of `edit_posts`. It still decides who is found in the picker and who can be added, on the screen and through `wp albert allowed-users add`. Return `edit_posts` to keep the 1.6.0 behaviour. A callback that passes the default on now passes `''`. On a network, only someone on the site or a network administrator can be added, whatever the filter returns.
* For a user who can edit no posts, pages, products or orders and manages no categories, comments or settings (`SiteContext::for_editors()`), discovery leaves out the owner's instructions, the skills and the software versions, theme and editor, and skills are not sent with `get-ability-info` or listed as prompts. `albert/context/site` still runs last and can add to the context; its second argument holds every detected section.
>>>>>>> fix/term-description-html
* `albert/privacy/personal_keys` starts from the full key list for `core/users-query`, `core/content-query` and `core/get-user-info`, as for Albert's own abilities. For these it runs more than once, and a third argument says which list it filters: `person` (the full list, for the people and for what Albert's connection adds) or `generic` (the short list, for the whole result).
* The Abilities and Skills screens use Albert's own data views (the table, grid and list on Abilities, the search and paging on Skills), built on `wp-components`, instead of a bundled copy of `@wordpress/dataviews`. It takes the same `fields` and `view` objects. The `albert-dataviews` handles stay; the stylesheet is now `assets/css/admin-data-views.css`.
* Abilities screen rows carry `isNew` and `newSince`. New REST routes `abilities/reviewed` and `abilities/unreviewed`. The review list is the `albert_abilities_to_review` option, which a connection cannot write. `AbilitiesManager::render_new_abilities_notice()` is deprecated and does nothing.
* The Abilities screen no longer has a badge filter. Badges from `albert/abilities/payload_row` still label rows and the ability panel; a `badges=` query arg on the screen's URL is ignored.
* `albert/dashboard/attention` takes the optional keys `blocks_connections`, `fingerprint` and `date`. An item with a tone other than `danger`, such as `info` or none, shows as a warning. `tone_label` is still accepted but not shown.
* Deprecated: `Attention::dismiss()`, `Attention::is_dismissible()`, `Attention::DISMISSED_META`, `Attention::DISMISS_ACTION` (now `NotificationCenter::DISMISS_ACTION`) and `Dashboard::handle_dismiss_attention()`. They still work. Dismissals are stored for the site in `albert_dismissed_attention_site`, which a connection cannot write, instead of in the per-user `albert_dismissed_attention` meta, which the upgrade moves there. On multisite the meta stays, because every site shares it.
* New `MCP\Server::external_url_reason()` says why an address set with `albert/mcp/external_url` is refused.
* Deprecations: `Albert\Core\Deprecation` (replacement, since, optional condition, whether to tell the owner where that condition does not hold, whether it needs Albert's MCP extensions, optional `covers`, `per_user` and `ready`), declared by an Albert ability's `deprecation()` or the `albert/abilities/deprecated` filter. Nothing is deprecated where the replacement is not registered. `state()` is `use`, `switch_on` or `none`; a deprecation applies at `use` and `switch_on`, so it is announced while its replacement is off, and steers the assistant only at `use`. Ability rows carry `deprecated` and a `deprecated` badge. A deprecated run is written to the debug log, never as a PHP notice. Only where the assistant can switch, discovery on Albert's server and the adapter's default server adds a "Deprecated" line, and the `execute-ability` result carries `notice` at most once per connection per `albert/abilities/deprecation_notice_interval` (default 30 days). Registry descriptions are unchanged.
* The notification panel refreshes its items from the server, without a page load, when a screen fires `albert:notifications-changed` on the document (the Abilities screen does after every change), through the new `albert_notifications` ajax action. An attention item's `fingerprint` may be a list of strings for a site-wide condition: dismissed, it returns only when a string enters the list (`Dismissed::fingerprint_set()`, `Dismissed::narrow()`).
* Deprecated: `albert/view-user`, where `core/users-query` is registered (WordPress 7.2). It points there once that is switched on, unless something else (a network, the opt-out) keeps it from being used, which `CoreAbilityOverlap::would_prefer_core()` answers. No removal is scheduled.
* On Albert's MCP server and the adapter's default server, `get-ability-info`, `discover-abilities` and `execute-ability` add `where.search` and `search_notice` to `core/users-query`, and `where.search`, `where.terms`, `orderby`, `order`, `include` and `block_window` to `core/content-query`. `include` adds per item `blocks`, `markup`, `plaintext`, `markdown`, `html`, `editor`/`has_blocks`, `categories`/`tags`, `featured_image`, `template`, `sticky`, `format`, `comment_status` and `menu_order`; more than two text representations need `pagination.per_page` of 20 or less. A call refused for its extra input is logged with the input masked. A content search or term filter finds only posts the caller may read, unless they may edit others' posts. The registry, REST and other MCP servers are unchanged, and a property the registry already has, from core or another plugin, wins. See `Albert\MCP\CoreExtensions`.
* Deprecated: `albert/find-users`, `albert/find-posts`, `albert/find-pages`, `albert/view-post` and `albert/view-page` (`CoreAbilityOverlap::PHASED_OUT`). Hooks scoped to these ids, such as `wp_before_execute_ability` checks, do not fire for calls made through `core/content-query` or `core/users-query`. Albert Premium custom rules on one of them keep core's query off by default, and an environment policy does not switch it on until core's query has rules of its own; they do not keep the assistant on Albert's once core's is on.
* Switch: `GET albert/v1/abilities/switch?from=` returns what the dialog shows. `POST albert/v1/abilities/switch` with `from` and optional `choices` (a choice left out counts as false) switches the replacement on and every switched-on ability whose deprecation points to it off, then fires `albert/abilities/switched` (`$from_ids`, `$to_id`, `$choices`) and returns `abilities` (the changed rows), `wasOn` and `notCarried`. `albert/abilities/switch_failures` collects the ids of ticked items that did not carry over, which the screen names; a listener that throws puts the switches back. `albert/abilities/switch_items` adds the dialog's items (`{ id, label, ability, detail, copy, checked, manual }`; `copy` false shows a note instead of a checkbox). Ability rows carry `switch` (`{ to, toLabel }`). Works for any deprecation declared with `albert/abilities/deprecated` whose replacement is registered. `manage_options`, never over a connection. See `Albert\Core\AbilitySwitch`.
* `albert/privacy/allow_email_search` (bool, mode, ability) returns true to search email addresses as 1.6.0 did. `albert/find-users` results may carry `notice`. `albert/abilities/invoked`, `albert/abilities/after_execute` and `albert/logging/ability_failed` receive `albert/find-users`' `search` and `core/users-query`'s `where.search` as `[redacted]`.
* Deprecated: `AdapterNudge::render_screen_notice()` does nothing: the notification panel on every Albert screen lists the MCP Adapter request.
* Albert's screens tell the notification center when they resolve an item with an `albert:notification` event on `document`, detail `{ id, resolved }`; an add-on screen can do the same. `resolved: false` shows the item again, and an id also matches the ids that start with it and a colon.
* An attention item without a `date` is dated when Albert first saw it (`Admin\Dashboard\FirstSeen`, the `albert_attention_first_seen` option, removed on uninstall). A data view's custom title render receives `after`, which the grid layout fills with its badge fields.

**Credits**

* [Marinus Klasen](https://profiles.wordpress.org/mklasen/) for asking to see the plugin versions through the assistant.

= 1.6.0 =
Your assistant can now manage menus, comments and revisions, search your whole site and report Site Health. Requires WordPress 7.1 and PHP 8.2.

**Features**

* **Menus.** Your assistant finds the menu visitors actually see, on classic and block themes, and adds, renames, moves or removes its items. When a change lands on a menu nobody sees, it says so.
* **Comments.** Find, read and reply to comments, and approve, hold back, mark as spam, trash or delete up to 50 at once. Product reviews are left alone.
* **Revisions.** See what each save of a post, page, template or menu changed, and restore an earlier version. A restore is saved as a new revision, so it can be undone.
* **Search everything.** One search across posts, pages, other content types, synced patterns, template parts and terms, including drafts and private items the signed-in user may read.
* **Site Health.** Your assistant runs WordPress's Site Health checks and reports each result as the Site Health screen does, most urgent first, with the link to fix it.
* **Alt text.** Find images without alt text, and write the alt text, title, caption and description of any media file. Media files can also be deleted.
* **Scheduling and post details.** Schedule a post or page, and set its slug, author, parent, order, template, comments, sticky status and format.
* **Change a word, not the page.** Replace a price, a name or a link without rewriting the page. Your assistant must say how often the text occurs, so it never changes more than intended.
* **Insert a pattern by name.** Your assistant places one of your block patterns into a page or post in one step, exactly as your site stores it.
* **Categories and tags.** See a post's categories and tags, and add or remove one without touching the others.
* **Staging sites.** A setting in your site's code can switch abilities on for staging, development and local copies, so copying your live site over them no longer turns everything off.
* **Allowed users from the command line.** `wp albert allowed-users` lists, adds and removes the people who may connect an assistant.

New write and delete actions start switched off. With safe mode on, replies, comment moderation, permanent deletes, menu removals and revision restores wait for your approval.

**Improvements**

* Albert now requires WordPress 7.1 and PHP 8.2. Sites on older versions keep Albert 1.5.1. Safe mode now works on every site Albert runs on.
* The Abilities screen sorts actions into Read, Write and Destructive. Removing a block, and creating or changing a user, now count as Destructive and wait for your approval.
* An action from another plugin that does not say whether it changes anything is labelled Not declared instead of Write. Safe mode still holds it.
* Moving a post, page or pattern to the trash no longer waits for approval, since you can restore it. Permanent deletes still do.
* Several block edits on one page are saved together, as one revision. If one fails, nothing is saved.
* An edit that would drop a tag another plugin added, such as a ThirstyAffiliates link, is refused until you agree.
* A block Albert can only guess, such as an image without an address, is refused with what to send instead, rather than saved broken.
* Deleting a user now always asks who receives their content, and an assistant can no longer delete the account it is connected as.
* The Abilities screen no longer shows a "Required capability". It was a guess, and wrong in places.
* The Context screen says that changes apply from the next conversation.
* Albert is about 2 MB smaller, and ordinary page views no longer load its abilities.

**Fixes**

* Privacy mode covered only Albert's own user, customer and order tools. It now masks personal data in everything your assistant calls through Albert, whichever plugin returns it.
* Switching an ability off removed it from your whole site, so other plugins using it broke. The switch now applies only to assistants connected through Albert.
* Paragraphs, headings, lists, buttons and quotes lost tags other plugins add, such as ThirstyAffiliates links. Text is now saved as the editor saves it.
* Blocks with colours, spacing, borders or extra styling could open with "This block contains unexpected or invalid content". They now open cleanly.
* Copied blocks lost bold text, links, images and their layout, and a group sent with its contents was saved empty. Blocks are now saved exactly as sent.
* Markdown was saved as one paragraph with the marks left in. Albert now refuses it and asks for blocks.
* Deleting a category or tag always failed. It is now deleted permanently, and your assistant is told so first.
* Moving a post or page to the trash was reported as a permanent delete.
* A negative ID, such as -5, could change the item with ID 5. IDs below 1 are now refused.
* Removing categories or tags from a post did nothing, and a category or tag could be left off without a word. Both work now, and one that cannot be used is refused with the reason.
* User searches returned empty email addresses and roles, the wrong username, and a jumbled result when asked for one user.
* Searching WooCommerce orders between two dates missed orders in that period.
* A deleted user stayed on the list of people who may connect an assistant. They are now taken off it.
* Send setup link now offers to email anyone on the list who has an address, and renews an expired invitation.
* Recent activity now shows other plugins' actions, shows refusals as Blocked, and shows malformed answers as Failed.
* The user picker now says why it is empty when a plugin blocks the user list or your role may not list users.
* The Dashboard's Documentation link opened another plugin's page.

**Security**

* Changing or resetting a person's password now disconnects every assistant connected as them.
* Reading a WooCommerce product now needs the right to edit products, as searching them already did.

**Developer**

* Error codes no longer carry an `albert_` prefix, and every not-found error ends in `_not_found`. For example `albert_permission_denied` is now `permission_denied`, and `albert/set-featured-image` returns `post_not_found` and `media_not_found` instead of `invalid_post` and `invalid_attachment`.
* Removed: support for WordPress 6.9 and 7.0, with the `abilities_api_init` and `abilities_api_categories_init` hooks.
* Removed: the `NAMESPACE` constants of `OAuthController` and `ClientRegistration`. Use `Plugin::rest_namespace()`.
* Switching an ability off no longer unregisters it. Albert's MCP server hides and refuses it, and a call over an Albert connection is refused on any route. `albert/abilities/disabled_list` now also applies to Albert's own abilities.
* `albert/abilities/register` fires on `wp_abilities_api_init` instead of `init`, only on requests that read the abilities registry.
* New: the `ALBERT_ENVIRONMENT_ABILITIES` constant and `albert/abilities/environment_policy` filter, the `albert/privacy/personal_keys` and `albert/safe_mode/should_hold` filters, and the `albert/allowed_users/added` and `albert/allowed_users/removed` actions. `albert/connections/allowed_user_capability` now also decides who may be added.
* New `Annotations::destructive()`. An Abilities screen row's `operation` is `destructive` (was `delete`) or `undeclared` (was `write`), and the badge class `albert-op-badge--delete` is now `albert-op-badge--destructive`.
* On Balanced, every ability gets an optional `reveal_personal_data` input, and `discover-abilities` carries a `privacy` field.
* Deprecated: the `albert/abilities/required_capability` filter, `AbilitiesRegistry::resolve_required_capability()`, `AnnotationPresenter::heuristic_chips()`, and the `categories` and `tags` inputs of `albert/update-post`.
* New abilities: `albert/find-menus`, `albert/view-menu`, `albert/create-menu`, `albert/delete-menu`, `albert/add-menu-item`, `albert/update-menu-item`, `albert/move-menu-item`, `albert/remove-menu-item`, `albert/assign-menu-location`, `albert/unassign-menu-location`, `albert/find-comments`, `albert/view-comment`, `albert/reply-to-comment`, `albert/moderate-comment`, `albert/delete-comment`, `albert/find-revisions`, `albert/view-revision`, `albert/restore-revision`, `albert/search-content`, `albert/view-site-health`, `albert/update-media`, `albert/delete-media`, `albert/replace-post-text`, `albert/replace-page-text`, `albert/add-post-terms` and `albert/remove-post-terms`.
* Changed abilities: post and page create and update accept `slug`, `date`, `author`, `template` and `comment_status`, plus `sticky` and `format` for posts and `parent` and `menu_order` for pages. The block-edit abilities accept `edits` and `remove_tags`, and the add-block abilities accept `pattern`. Block trees include each leaf block's saved `html`. `albert/delete-user` requires `reassign`, `albert/delete-term` always deletes permanently, and the delete abilities return `deleted: false` when they trash.

**Credits**

* [Marinus Klasen](https://profiles.wordpress.org/mklasen/) for reporting Markdown saved as one paragraph, and that categories and tags could not be read or removed.

= 1.5.1 =
Security release. Closes a way someone could get an assistant connection to your site by tricking a person into approving it, and a number of smaller leaks. Update now.

**Security**

* **The approval screen can no longer be fooled about where access goes.** A sign-in address written to look like a trusted assistant could send the approval to someone else. Albert now refuses such addresses, also for apps that registered before this update. The approval screen shows the destination's site name prominently, with the full address underneath, and the approval is tied to that app and address.
* **Every assistant must prove it is the app that started the sign-in.** This was required for desktop and command-line apps only; it now applies to all of them. Claude, ChatGPT, Cursor and the other common assistants already do this.
* **Removing someone from the list of who may connect now takes effect at once.** Their assistants stop working straight away, including ones that were still signing in, and their upload links stop working too.
* **Access is checked against what Albert actually issued.** An access key is only accepted when it matches the person, the app, and a connection that is still live.
* **Password-protected posts and pages stay protected.** An assistant only sees their content, and only finds them by searching their text, when the person who connected it may edit them, as in WordPress itself. Password-protected block patterns are hidden the same way.
* **Tools you switch off stay off.** A specially crafted request could still reach tools switched off on the Abilities screen, also through an add-on's screen. Albert now recognises an assistant's request before anything else, and on WordPress 7.1 and later also refuses switched-off tools at the moment they would run.
* **Unpublished products stay private.** Viewing and finding WooCommerce products shows drafts, pending, private products and disabled variations only to people who may see them in WooCommerce. Viewing orders also needs WooCommerce's right to read private orders.
* **Media follows the post it belongs to.** Files attached to someone else's private or draft post are no longer shown, and files can only be attached to posts you may edit, both when uploading and through an upload link.
* **An assistant can no longer change anyone's email address,** including your own, just as it could never change a password. Change it on your profile instead.
* **Creating a user no longer hands the assistant a password-reset link.** WordPress emails the new person their own link to set a password.
* **Editing blocks in a post you may not edit now answers "not found"** without revealing anything about that post.
* **Safe mode holds more risky changes for your approval,** including changes to user roles, scheduled tasks, upload folders, a pending admin email change and the fallback security keys.
* **More of Albert's own settings are out of an assistant's reach,** including the site description it is given, how long connections and invitations last, the upload size limit and Albert's internal version markers.
* **Terms and categories follow WordPress's rights.** New tags and pattern categories are only created by people allowed to assign them, a refused save leaves no stray tags, and viewing a term works only for taxonomies WordPress exposes to apps.
* **On multisite, people from other sites in the network are no longer shown.**
* **A flood of unfinished sign-ups can no longer lock real assistants out.** Only connected apps count toward the limit; unfinished sign-ups have their own, larger limit and the oldest makes room.
* **Albert's sign-in pages can no longer be shown inside another website,** and unexpected errors no longer show internal details.

**Improvements**

* The "MCP endpoint is switched off" notice now shows only to people who can manage plugins, and no longer shows a server path. The sign-in warning shows only on Albert's screens and the Plugins screen.
* Uninstalling also removes the saved site location and Albert's cached data.
* The bundled MCP Adapter is updated to 0.7.1.

**Fixes**

* Deleting a user who owns content now asks who should take it over, instead of failing. A user without content is deleted straight away.
* Apps whose sign-in address uses three slashes or an underscore (such as `myapp:///callback`) can register again, and local `http://[::1]` addresses are accepted.

**Developer**

* New `Albert\Core\RestRequest`, so add-ons can recognise the route WordPress dispatches and an assistant's request. `albert/abilities/is_management_context` can no longer make an assistant's request a management context.
* `albert/create-user` returns `invitation_sent` instead of `password_reset_url`. `albert/delete-user` accepts `reassign`. Read abilities return `protected` for password-protected items.
* New filter `albert/oauth/max_pending_clients` (default 100). `albert/oauth/max_clients` now counts connected apps only.
* Removed: `BlockConverter`'s unused image sideloading (`$sideload_images`, `get_created_attachment_ids()`, `assign_parent_to_attachments()`).
* The translation template is now `languages/albert-ai-butler.pot`.

= Earlier versions =

Older releases are listed in `changelog.txt`, bundled with the plugin.

== Upgrade Notice ==

= 1.6.0 =
Requires WordPress 7.1 and PHP 8.2. Error codes lost their albert_ prefix, so check any code that compares them.

= 1.5.1 =
Security release: closes a way an approval could be sent to someone else, and stops several leaks to connected assistants. Update now.

== Privacy Policy ==

Albert runs entirely on your own site. It has no servers of its own and sends no data about your site or your usage to its makers or anyone else. The requests it makes are listed under External services below.

**What reaches your assistant.** Only the site context you choose to send, and the results of the actions you have switched on, for the person who approved the connection, within their WordPress permissions. Before a result leaves your site, Albert masks the personal details it recognises according to your privacy mode: Strict, Balanced or Off. That includes results from WordPress itself and other plugins' actions. New sites start on Strict. What your assistant's provider then does with that text is covered by their own privacy policy.

**What Albert keeps, in your own database:**

* **Connections**: the apps you approved and their tokens. Access tokens last an hour and refresh tokens 30 days; expired tokens are deleted daily, and apps that never finish connecting are removed after a week. Revoke any connection at any time.
* **Activity**: for each action, the two most recent results of each kind, with who ran it and any error message. No inputs or outputs are stored. Albert Premium keeps a fuller log, including what was sent and returned, for 90 days by default.
* **Safe mode requests**: a held request, with the input the assistant sent, until you decide or it expires (after an hour by default). Decided requests are deleted after 30 days.
* **Your settings and instructions**: what you choose on Albert's screens.

Uninstalling Albert removes its tables and settings. On a multisite network this currently covers the main site only.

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
