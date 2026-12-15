=== Tradu – Visual Website Translator ===
Contributors: pbdaemon
Tags: translation, multilingual, translate, woocommerce, language switcher
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Translate your whole site from the front end. Translations survive edits, sentences keep their bold text and links, and every feature is free.

== Description ==

Tradu translates the final page your visitors see, so it works with any theme and page builder and never duplicates your posts. Translate visually on the page or in a list view, by hand, or automatically with the optional Tradu Cloud service.

* **Translations survive edits.** When you change a sentence, its old translation stays on the page (marked "Needs review") and only that sentence is translated again.
* **Whole sentences.** Bold text, links and brand names stay inside the sentence they belong to.
* **Unlimited languages, all free:** translated URLs with automatic 301 redirects, hreflang and x-default, sitemaps, per-page control and a translator role.
* **Optional automatic translation** through Tradu Cloud, with a free monthly allowance for every site. Connect in one click from the settings.
* **Translate your whole site in the background:** every post, page, product, category and menu, at a steady pace, with progress, time left, pause and resume. Pages go live in each language as soon as they are translated, and anything you edit is translated first.
* **Usage control:**
	* hard monthly and daily caps
	* a ledger of every call
	* no duplicate calls
	* visits by known bots and crawlers never add text to translate
* **A glossary** for brand names and fixed terms.
* **WooCommerce-safe.** No markup is added to orders, PDFs or the REST API. Customer e-mails go out in the customer's language: the customer's name, address, e-mail address, phone number and order note are masked before anything is translated. Order pages, and pages viewed with a cart, are never read for text.
* **Never touches page-builder editors** (Elementor, Divi, Bricks, Breakdance, Oxygen and others).
* **Fast:**
	* a per-page lookup cache
	* no database queries on a cache hit
	* works behind page caches and CDNs
* **No lock-in:**
	* XLIFF, PO and CSV export and import
	* importers for other multilingual plugins
	* a clean uninstall
* **Accessible:** a language switcher you can style (block, shortcode, widget, menu, floating).
* **WP-CLI** (`wp tradupress`) and a Health screen for diagnostics.

== Installation ==

1. Install Tradu from **Plugins → Add New**, or upload the `tradu` folder to `/wp-content/plugins/`.
2. Activate it.
3. Go to **Tradu → Settings → Languages** and pick your languages.
4. Optional: in **Settings → Automatic translation**, click **Connect to Tradu Cloud**, set a monthly limit and click **Test**.
5. Open any page and click **Translate page** in the admin bar to translate visually, or use **Tradu → Translations** for the list view.

Pretty permalinks are recommended, so that each language gets its own folder (`/fr/`).

== Frequently Asked Questions ==

= Is the plugin free? =

Yes. Every feature of the plugin is free and unlocked: unlimited languages, the visual editor, translated URLs, SEO features, glossary, import and export, and WP-CLI.

= How does automatic translation work? =

Automatic translation is an optional external service, Tradu Cloud. Every connected site gets a free monthly allowance of words; larger allowances are available on cloud.tradupress.com. Translations are stored in your own database, so they stay on your site if you stop using the service.

= What if my Tradu Cloud plan doesn't cover one of my languages? =

If your current plan doesn't include automatic translation for a language, **Settings → Automatic translation** says so. You can still add that language and translate it by hand or import a file. Its text waits and is translated automatically once your plan covers it.

= Do I need Tradu Cloud? =

No. You can translate everything by hand in the visual editor or the list view, or import translations from XLIFF, PO or CSV files.

= Will it slow down my site? =

Translated pages use a per-page lookup cache: a repeat view needs no database queries. Automatic translation never runs while a page is built for a visitor; new text is translated in the background. The one exception is a customer e-mail with text that has no translation yet: it is translated when the e-mail is sent.

= Which text does the plugin collect? =

The text it has to translate, from these places and from nowhere else:

* **Pages of your site**, read the way a visitor who is not logged in sees them. A page view is never read when it comes from a logged-in user (customer, member, editor) or a known bot, when it shows search results, the answer to a submitted form or an order, or when the browser holds a cookie that makes the page personal (a comment waiting for moderation, the password of a protected post, a shop session with a cart). When an editor views a page, the plugin asks your site for the same address once more, without any cookie, and reads that copy. Everything the page shows is part of its text, including approved comments and product reviews with their authors' names as the page shows them.
* **Published content:** the title, excerpt and content of published posts, pages and products, when you save them or scan the site. **Translate whole site** also collects the names and descriptions of public categories and tags, and the menus your site shows. Content is rendered without a logged-in user, and the content of password-protected posts is left out. The title of a published post, or the name of a public category or tag, is also collected when the plugin translates a link to it, so that its address can be translated too.
* **What you give it:** text you translate in the visual editor, the files you import, and, when you migrate from another multilingual plugin, the translations that plugin stored (TranslatePress: its string tables; WPML and Polylang: the posts they translated, whatever their status).
* **E-mails to customers** (WooCommerce) that go out in another language, with the customer's details masked.
* **Optional, off by default:** with **Learn new dynamic text** under **Settings → Advanced**, text that scripts add to a translated page in the browser of a logged-in translator.

Password-protected and members-only content is therefore not translated automatically; a translator can translate it by hand in the visual editor.

= Where does the plugin store its data? =

Translations and settings are stored in your database. The only files the plugin writes are the lookup cache, in the `tradu` folder of your uploads folder (`wp-content/uploads/tradu/`): JSON data files under names that cannot be guessed (each written through a short-lived temporary file), plus an `.htaccess` file and empty `index.html` files that close the folder to web requests on Apache and LiteSpeed. On other web servers the names that cannot be guessed protect the files, which only hold translations of public pages. On a multisite network every site has its own cache folder. The folder can be deleted at any time: the cache is rebuilt from the database.

= What happens to my translations when I edit a page? =

Unchanged sentences keep their translation. An edited sentence keeps its previous translation, marked "Needs review", until it is reviewed or re-translated.

= Is it compatible with my SEO plugin and page cache? =

Each language has its own URL with self-referencing canonicals and hreflang, so page caches and CDNs work normally. hreflang is added either in the page head or in the sitemaps of WordPress, Yoast or Rank Math (one method at a time, as Google recommends).

= Can I export my translations? =

Yes. Use **Tradu → Import / Export** for XLIFF 1.2, PO or CSV, including translated URLs, or `wp tradupress export`.

= What is removed when I delete the plugin? =

By default, everything: tables, options, cache files and roles, on every site of a multisite network (on a network of more than 10,000 sites, the limit WordPress sets for work on all sites at once, only the main site is cleaned). If you switch this off under **Settings → Advanced**, your translations and settings are kept; the cache files are removed in every case.

== External services ==

= Tradu Cloud =

Tradu Cloud is the optional automatic-translation service for this plugin, run by the Tradu team. Using it needs a Tradu Cloud account (free to create; every site gets a free monthly allowance). The plugin only contacts it after an administrator clicks **Connect to Tradu Cloud** (or pastes a site token) under *Settings → Automatic translation*. Nothing is sent before that, and nothing is sent after you disconnect.

What is sent, and when:

* **Connecting:** you are sent to `cloud.tradupress.com/connect` with your site address, the address of the settings page to return to and a one-time check value. On return, a one-time code and your site address are sent to `api.tradupress.com` to obtain the site token. While that request runs, the service reads a one-time confirmation (a hash of that code) from `/wp-json/tradupress/v1/cloud/verify` on your site, to make sure the request really came from it.
* **Translating:** the text segments to translate (with numbered placeholders for inline markup), the source and target language codes, your glossary terms and your style instructions, whether the request comes from an editor or from the background queue, plus your site token, your site address and the plugin version. When a sentence of your site was changed after it had been translated, its earlier wording and its earlier translation are sent with the new wording, so that the parts that did not change keep their translation. Requests are made from the background queue (WP-Cron; right after content is saved, so new text does not wait for the next WP-Cron run; when an administrator opens an admin page and the queue has not run for two minutes; the "Translate whole site" job; or `wp tradupress translate`), one at a time and at the pace the service asks for, when an editor clicks **Machine translate**, when an administrator clicks **Test** (one fixed sample sentence), and when a customer e-mail needs a translation that doesn't exist yet. In those e-mails the customer's name, address, e-mail address, phone number and order note are masked first and never sent; the rest of the e-mail, such as product names and options, is translated like other text. Page views by visitors never call the service. The text that is sent is text the plugin collected from your site: the FAQ entry "Which text does the plugin collect?" lists where it comes from.
* **Plan and usage:** the plugin asks the service for the site's plan, the words left and the languages it covers. It does so when you open the plugin's list of translations or its settings (the answer is kept for ten minutes), when you click **Refresh** there, when a whole-site translation starts and, while one runs, together with the number of words still to translate, to get an estimate of the time left. While text is waiting for a language the service does not cover yet, the background queue asks again at most once an hour. These requests carry your site token, your site address and the plugin version, and, during a whole-site translation, the number of words still to translate; nothing else from your site.
* **Disconnecting:** the service is told to revoke the site token.

Service hosts: `api.tradupress.com` (API) and `cloud.tradupress.com` (account and connect page). Terms of service: https://tradupress.com/terms – Privacy policy: https://tradupress.com/privacy

= Other services =

* **WordPress.org language packs.** When you add a language with "Use official WordPress translations" enabled, WordPress asks `api.wordpress.org` which translation files exist for that language and for your plugins and themes, and downloads them from `downloads.wordpress.org`, using WordPress's own update mechanism. Privacy: https://wordpress.org/about/privacy/

== Screenshots ==

1. The visual editor: click any text on the page and translate it in place; links and bold text stay in the sentence.
2. The list view: every string of the site with its translation and status, for each language.
3. A translated page with the accessible language switcher open.
4. Languages: your site's language and any number of translation languages, each in its own folder.
5. Automatic translation: connect Tradu Cloud in one click; every site gets a free monthly allowance.
6. Import / Export: XLIFF, PO and CSV for translation agencies, and migration from another multilingual plugin.

== Changelog ==

= 0.1.4 =
* First public release.

== Upgrade Notice ==

= 0.1.4 =
First public release.
