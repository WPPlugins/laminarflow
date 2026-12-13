=== LaminarFlow ===
Contributors: laminarflowai
Tags: seo, broken links, alt text, meta description, site audit
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free quick check in WordPress: links that lead nowhere, photos and pages without a description, the footer year. Optional: LaminarFlow's Autopilot.

== Description ==

LaminarFlow checks your site inside WordPress, free: no account, nothing sent. Every finding and fix below is always on its page, connected or not.

= The free quick check =

**Check my site** reads your published posts, pages and WooCommerce products, menus, widgets, footer, synced patterns, a few settings, and lists every item it finds:

* links to your own pages that seem to lead nowhere, judged from WordPress's records;
* photos without a description (alt text), in posts, pages and products and as featured images;
* posts, pages and products without their own description in Yoast SEO, Rank Math, SEOPress, All in One SEO or, with none, the plugin;
* pages that show no main heading (Heading 1);
* the copyright year of your footer when it is behind;
* "Discourage search engines" ticked, a site not on https.

Page builder pages are listed apart and never changed; WooCommerce's cart, checkout, account and shop pages are not read. A Dashboard widget shows the result.

= Fixes you can make here, free =

* **A description for search engines**: typed, in your SEO plugin; with none, the plugin keeps it.
* **A photo's description**: typed, in the posts listed and in the media library when it has none there.
* **Links that seem to lead nowhere**: **Remove the link, keep its words**, or another address. In a menu: **Hide it from the menu** or **Remove it from the menu** (a block menu).
* **Main heading**: the first Heading 2 becomes the Heading 1.
* **Change the year** of your footer, in a widget, a footer part or a synced pattern.
* **Let search engines in** (administrators).
* **Take a page off your site**: it becomes a draft (not your home, blog, privacy or shop page); **Put it back** publishes it again.

Each fix needs your role's right. **Changed here** lists the changes of products, widgets, footer parts, patterns and block menus; revisions keep those of other posts and pages. Nothing is trashed or deleted.

= Autopilot, by LaminarFlow (optional, a service) =

Once connected, Autopilot prepares in your LaminarFlow inbox: descriptions of photos and for search engines, fixes for dead links and passed dates and, with a paid plan, draft articles about your site's subjects. Its servers open each page as visitors see it; an AI model judges the dates and writes the texts. Your site changes as you approve or choose in LaminarFlow. Free trial: 25 AI fixes for 30 days, no card; see the [plans](https://www.laminarflow.ai/pricing).

Signing up asks an administrator for an email, the author of articles and two boxes (terms and privacy policy, a backup of the site). An email that has an account receives a code to type.

= What LaminarFlow may do on your site =

Connecting makes no WordPress user, role or application password, and sends LaminarFlow nothing that signs in to WordPress. LaminarFlow makes a signing key for your site and gives it to the plugin once. The plugin takes LaminarFlow's requests only at its own routes (`laminarflow/v1`). Each request is signed with that key and carries its time and a number used once. A request that is also signed in as a WordPress user is refused. The key works for nothing else: no login, no admin screen, no other route.

Through these routes LaminarFlow reads: your published posts, pages and products without a password, as WordPress stores them (also where a membership plugin hides them from visitors); of one not published, its status only; the posts it added; your media library's files (address, alt text, title, caption, sizes); categories and tags; your site's name, tagline, addresses, REST namespaces and whether it has products; what your home page shows and the IDs of your home, blog, privacy and shop pages; this plugin's version, your SEO plugin's name and version, the article author's display name. Until you type your account's code here (or click **Allow**), it only reads. Then, as you approve or choose in LaminarFlow, it can:

* in a published post, page or product without a password, but not your home page, blog, privacy policy or shop pages (their translations too): change words (content, title, a product's short description), an alt text (or add one to a picture), the words of a title attribute, a link's address (web, email, phone or on your site); take out a link (its words kept) or a paragraph, list item or heading of text, a third of the words at most in 30 days; put back what its own change replaced. Everything else stays: other elements, attributes, shortcodes, buttons, covers, other plugins' blocks. Refused too: a page builder's page, a text KSES would change (except how a tag is written), a save that would rename the page. These changes need WordPress 6.5;
* save descriptions for search engines (not on page builder or shop pages; remove one it added) and alt texts in the media library, as plain text;
* add posts (title, content, excerpt, address, categories, tags, picture) under the user you choose, always as drafts: LaminarFlow cannot publish, you publish them in WordPress.

Every text goes through WordPress's KSES, as for a user who may not save code. The routes publish nothing and change no status, address, author or publication date of existing content, and no menu, widget, theme, setting, user, plugin or file. What LaminarFlow's change replaced stays 30 days under **Changed here**, after Disconnect too.

**Disconnect** (or deactivation) deletes the key at once. The first request after an update removes what versions before 1.5.0 made: their application passwords, LaminarFlow user and role. That user's revisions go to an administrator; with an email, another role or posts of its own, it is kept. Then click **Connect again** once. The plugin does not connect a multisite network, and leaves the connection unused on a copy of the site at another address.

== External services ==

The plugin talks to LaminarFlow (https://www.laminarflow.ai), a service of SwissOps Sàrl, Renens, Switzerland, from your server, only once you sign up (each call names the plugin's version):

* **Sign-up**, **Send a new code**, **Try again**: your email, your display name (or login), this site's address, that you accepted the terms and ticked the backup box. **Confirm**: the request LaminarFlow gave, the code typed, the backup box. LaminarFlow then calls this site's `laminarflow/v1/signup` once with that request, to check the address, and answers with a token and the signing key.
* Once connected: LaminarFlow's status when an administrator opens the page, comes back to its tab or clicks **Refresh**, and every 5 seconds at most while LaminarFlow works; your account's code typed or a new one asked; a link when you click a button that opens LaminarFlow; **Connect again** (the same call back, a new key); the end of the connection (Disconnect, deactivation, deletion, a site turned into a network; one try).
* With that key, LaminarFlow reads and writes as above. For AI fixes, its servers send page text and photos to OpenAI ([terms](https://openai.com/policies/terms-of-use), [privacy policy](https://openai.com/policies/privacy-policy)).

[Terms](https://www.laminarflow.ai/terms), [privacy policy](https://www.laminarflow.ai/privacy).

The quick check opens your own home page and one page per kind of template, and that page again when you set its main heading (no cookies, 10 seconds, 3 redirects on your host).

== Installation ==

Activate it, open **LaminarFlow**, click **Check my site**.

== Frequently Asked Questions ==

= Can I undo a fix? =

Yes. Edit a description in your SEO plugin (or on this page without one) and a photo's description in the media library. Restore a post from its revisions or under **Changed here**. **Show it again** brings back a hidden menu item, **Put it back** a page taken off.

= Does it work with a page cache? =

Yes. After a description or LaminarFlow's change, the plugin asks LiteSpeed Cache, W3 Total Cache, WP Fastest Cache, WP-Optimize, Breeze, Hummingbird, Speed Optimizer and Cache Enabler to drop that post.

= What if I have no SEO plugin? =

On WordPress 6.9 and later, the plugin adds each description it keeps to the head of its page, only when nothing else gives one. Before 6.9, install an SEO plugin.

= What does deleting the plugin remove? =

Everything the plugin keeps, including descriptions kept without an SEO plugin and the connection with its key. It also removes the user, role and application passwords of versions before 1.5.0. What the fixes changed stays, hidden menu items and pages taken off included.

== Privacy ==

The plugin keeps on your site until it is deleted: the last quick check, kept descriptions, hidden menu items, pages taken off, the marks of what LaminarFlow added, and each user's choice for the widget. It keeps for a time, counted while the plugin is active: copies under **Changed here** (your fixes until put back, LaminarFlow's 30 days), a sign-up (15 minutes), the connection with its token, key, email, author and address (until it ends), the numbers of LaminarFlow's requests (a day at most), LaminarFlow's status (5 minutes), how a connection ended (its email and score 30 days), a message (until shown). No cookie.

== Changelog ==

= 1.5.0 =
* No WordPress user, role or application password: signed requests to this plugin's routes only. The update removes what earlier versions made; then click Connect again.
