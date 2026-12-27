=== Content Sync, Media Sync, Import, Export with AI Agents Support ===
Contributors: RockstarLab
Tags: content sync, staging, migration, csv import, import export
Requires at least: 6.2
Tested up to: 7.2
Stable tag: 2.3.36
Requires PHP: 7.4
License: GPL v2 or later

Push and pull posts, pages, media and ACF between WordPress sites, from staging to live. Import and export CSV, Excel, XML and JSON files.

== Description ==

**Move the content you changed from one WordPress site to another, without a full migration.**

Pick the posts or pages you edited and push them to the live site, or pull them back. Images, ACF fields, Elementor and Gutenberg layouts, synced patterns, categories, authors and comments come along. Links and media addresses are rewritten for the target site, and nothing else on it is touched.

https://www.youtube.com/watch?v=fMw7GKmmdf8

You can try the plugin before installing it: open the Live Preview on this page to get a temporary WordPress site with sample content.

= Sync content from staging to live =

Edit a page on staging, press Push, and only that page goes to the live site. New orders and comments on the live site stay where they are. Pull works the other way, so you can refresh staging without cloning the whole site.

* Connect two sites once with an API key. Both sites need this plugin.
* Push or pull from the editor, the Posts and Pages lists, or the Content Sync screen.
* Choose which post on the other site to update, or create a new one. Posts with the same title are matched for you.
* If a page was changed on the other site after the last sync, you get a warning and it is not overwritten until you confirm.
* Media files are matched, so the same image is not uploaded twice.
* ACF repeaters, groups, flexible content, galleries and clones are supported.

Step by step: [how to sync content between two WordPress websites without export files](https://wpimportexport.com/how-to-sync-content-between-two-wordpress-websites-without-export-files/).

= Import and export CSV, Excel, XML and JSON =

Upload a file or paste a Google Sheets link, check the preview, match the columns to WordPress fields and start the import. Export posts, pages, comments and media to CSV, XML, JSON, XLSX or ODS, with filters.

* Columns with familiar names are matched to WordPress fields for you.
* A dry run shows what an import of posts or pages would do before anything is saved.
* WordPress export files (WXR) from Tools → Export are supported.
* Large files are processed in the background in batches.
* Jobs Log keeps the results, and you can run a job again.

= Media, site migration and URL lists =

* **Media Folder Sync** adds files uploaded by FTP or SFTP to the Media Library and skips duplicates.
* **Content Migration** moves the content of a whole site to a new one.
* **All Site URLs** exports the public addresses of your site to CSV or JSON, for example for an SEO audit.
* **AI URL Importer** turns a public web page into a draft post. It needs an AI provider, such as OpenAI.

= WP-CLI and AI agents =

Run imports and exports from the command line with `wp rsl-ie import` and `wp rsl-ie export`.

You can also connect Claude, Cursor, Codex or another MCP client and ask it to sync pages, prepare an import or check a job. Agent access is off by default, works through the WordPress Abilities API and follows WordPress permissions. Every task can be done in WP Admin without AI. [How to connect an AI agent](https://wpimportexport.com/how-to-use-the-wordpress-abilities-api-with-ai-agents-exports-imports-content-sync-and-backups/).

There are also four ready-made [Agent Skills](https://github.com/RockStarLab/wp-import-export-content-sync-skills) for Claude Code, Codex and Cursor.

= Free and PRO =

The free plugin works with posts, pages, comments and media, in Content Sync as well as in import and export. AI agent access and WP-CLI are included.

The optional PRO addon adds:

* Custom post types, taxonomy terms, menus, users and database tables
* WooCommerce products, orders, coupons, refunds, customers, reviews and attributes
* Content Updater and Table Editor for changing many records at once
* Functions that clean or change values during import and export
* Polylang and WPML: languages and links between translations are kept

New users can try PRO free for 1 month, no credit card required. We also give lifetime PRO licenses to people who [help us test the plugin](https://wpimportexport.com/get-pro-for-free/).

= Works with =

ACF and ACF Pro, Elementor, Gutenberg, Yoast SEO, Rank Math SEO, Real Media Library. With the PRO addon also WooCommerce, Polylang and WPML.

= Help =

Ask a question on the [support forum](https://wordpress.org/support/plugin/import-export-by-rockstarlab/). Guides and videos are on [wpimportexport.com](https://wpimportexport.com/).

Formerly named "Import Export by RockStarLab": same plugin, same settings, same updates.

== External services ==

This plugin connects to the following external services:

= OpenAI API =

Used for AI-powered features:

* AI URL Importer (extracts clean content from a URL)

What data is sent and when:

* When you use the AI URL Importer, the plugin fetches the target URL content and sends the cleaned page content and the URL to OpenAI for extraction.

Service provider:

* OpenAI ([terms](https://openai.com/policies/terms-of-use), [privacy](https://openai.com/policies/privacy-policy))

== Tutorials ==

Learn how to use the plugin in real WordPress workflows:

* [How to use the WordPress Abilities API with AI agents: exports, imports, content sync, and backups](https://wpimportexport.com/how-to-use-the-wordpress-abilities-api-with-ai-agents-exports-imports-content-sync-and-backups/)
* [How to export all WordPress URLs to CSV or JSON](https://wpimportexport.com/how-to-export-all-wordpress-urls-to-csv-or-json/)
* [How to use Jobs Log and schedule WP import and export jobs](https://wpimportexport.com/how-to-use-jobs-log-and-schedule-wp-import-and-export-jobs/)
* [How to export and import WordPress media files without duplicates](https://wpimportexport.com/how-to-export-and-import-wordpress-media-files-without-duplicates/)
* [How to import posts, pages, and custom post types with ACF Pro fields](https://wpimportexport.com/how-to-import-posts-pages-custom-post-types-with-acf-pro-fields/)
* [How to export WordPress posts, pages, and custom post types with ACF Pro fields](https://wpimportexport.com/how-to-export-wordpress-posts-pages-custom-post-types-with-acf-pro-fields/)
* [How to sync content between two WordPress websites without export files](https://wpimportexport.com/how-to-sync-content-between-two-wordpress-websites-without-export-files/)
* [How to import content from a URL into WordPress with AI](https://wpimportexport.com/how-to-import-content-from-a-url-into-wordpress-with-ai/)
* [What are transformation functions and how to use them during import or export](https://wpimportexport.com/what-are-transformation-functions-and-how-to-use-them-during-import-or-export/)
* [How to register FTP/SFTP uploaded files in the WordPress Media Library](https://wpimportexport.com/how-to-register-ftp-sftp-uploaded-files-in-the-wordpress-media-library/)

== Frequently Asked Questions ==

= Can I sync just one page from staging to the live site? =

Yes. Connect the two sites once with an API key, then use Sync on the page (in the editor or in the Pages list) and choose Push. Only that page, its images and the fields it uses are sent; the rest of the live site is not touched. Pull works the other way.

= Does Content Sync overwrite the whole live site? =

No. It sends only the posts, pages and media you choose. Everything else on the other site stays as it is, including new comments and orders.

= How is it different from a migration or cloning plugin? =

A cloning plugin copies the whole site, database included, and replaces what was there. Content Sync moves selected content between two sites that both keep working.

= Can I import a WordPress export (WXR) file from Tools → Export? =

Yes. Upload the .xml file in a Posts or Pages import. Posts and pages are imported separately, with their featured images, categories, tags, custom fields, Elementor designs, page hierarchy and comments. A Media import of the same file adds its images to the Media Library and attaches them to the imported posts.

= Is this the plugin formerly called "Import Export by RockStarLab"? =

Yes. Only the name changed. The plugin, its settings, jobs, connections and updates stay the same.

= Do I need an AI agent to use this plugin? =

No. You can import, export, map fields, sync content, and manage jobs in WP Admin as before. Agent access is optional and disabled by default.

= Can I use Claude, Cursor, or Codex to manage my WordPress data? =

Yes, with a compatible MCP connection. Open Plugin Options → AI Agent Connection and follow the setup wizard. Your client must support the site's MCP transport and authentication, directly or through a bridge. The agent can discover and run the operations available to your account and plugin edition.

= Does it work on WordPress Multisite? =

Yes. Activate it for the whole network or for single sites. Each site keeps its own jobs, schedules, settings and files, and Content Sync can copy posts and pages between sites of the network. Site administrators can use it on their own site.

= Can I run imports and exports with WP-CLI? =

Yes. `wp rsl-ie import posts.csv --type=post --user=admin` imports a file and `wp rsl-ie export --type=post --format=xlsx --output=posts.xlsx --user=admin` exports one. The job runs in the same process until it finishes, so WP-Cron is not needed. Run `wp help rsl-ie` for all commands, including jobs, schedules, triggers and calling any ability. Exit codes: 0 done, 1 error, 2 finished with failed rows.

= Is AI agent access included in the free version? =

Yes. The free plugin exposes supported free workflows to connected agents. An active licensed PRO addon adds premium content types and tools, including Content Updater and transformations.

= Do I need an OpenAI API key? =

Not for ordinary imports, exports, sync, or connecting an external agent. Your agent uses its own service setup. The separate AI URL Importer requires a configured AI provider; using OpenAI for extraction requires OpenAI credentials.

= Can I disable AI agent access and keep using WP Admin? =

Yes. Turn off Enable Abilities API on the AI Agent Connection screen. The plugin's agent operations become unavailable, while the admin tools remain usable. Turning it off does not cancel background jobs that have already started.

= Can I import large files without timeout issues? =

The plugin processes large jobs in background batches to reduce timeout and memory-limit problems. Practical limits depend on your hosting resources, file contents, and server configuration.

= Can I transform data during import? =

Yes. The optional PRO addon includes field transformations for import, export, and Content Updater workflows.

= How do I avoid importing duplicate media files? =

Use the Media Folder Sync feature with duplicate detection. Choose from three methods: Hash (most accurate), Filename (fastest), or Filesize (balanced).

= Does it work with Polylang? =

Yes. The free plugin exports and imports Polylang sites and can filter an export by language. With the PRO addon, Content Sync sends the selected posts, pages or products together with their translations, each item gets its language on the receiving site, and the translation links are kept. Export files get Language and Translation group columns, so a translator can work in a spreadsheet and the import links the new rows to their translations. Categories, tags, menus, media files, ACF fields and WooCommerce variations go to the version of their own language.

= Does it work with WPML? =

Yes, with the PRO addon. Content Sync sends the selected posts, pages or products together with their WPML translations, each item gets its language on the receiving site, and the translations stay linked. Pages and terms that share a slug across languages keep it, menus arrive as translations of each other, and media files get their translated copies. Export files get Language and Translation group columns, and the export can be filtered by language. Without PRO, the plugin exports and imports a WPML site but does not keep languages and translation links.

= Where can I get help? =

Open a topic on the [support forum](https://wordpress.org/support/plugin/import-export-by-rockstarlab/). Tell us what you wanted to do, what happened and which plugin version you use.

== Screenshots ==

1. Push a page from staging to the live site, or pull it back.
2. Choose which posts to sync between two WordPress sites.
3. Connect two sites with an API key.
4. Import a file: preview the rows before anything is saved.
5. Match file columns to WordPress fields, by hand or with Auto Map.
6. Export posts and pages: choose the fields for the file.
7. Add files uploaded by FTP to the Media Library.
8. Jobs Log: check the results and run a job again.
9. A page edited on the live site after the last sync is not overwritten until you confirm.
10. Dry run: see what an import would create, update or skip before anything is saved.
11. Export posts, pages, comments, media, all site URLs, links in content and site settings.
12. Content Migration: move the content of a whole site in one ZIP file.
13. Search & Replace in the database, safe for serialized data and page builders.
14. Schedules: run an import, export or sync every hour, day, week or month.
15. AI Agent Connection: let Claude, Cursor or another MCP client work with the plugin.

== Changelog ==

= 2.3.36 =
* New: Export > WooCommerce Customers has a Custom Field (Meta) filter, like Users.
* New: Product export offers Cost of Goods, Sale Price Start Date and Sale Price End Date as columns and filters.
* New: WP-CLI and abilities accept your own custom_<name> columns in fields, like the export screen.
* Improved: Site Reviews exports import into WooCommerce product reviews without manual mapping.
* Improved: Strong Testimonials import maps client name, email, company, website and rating fields.
* Improved: Ultimate Member profile fields show their labels in the user export.
* Improved: Media Sync names the file in each error.
* Fix: Product export category filter finds categories by slug as well as by name.
* Fix: The WooCommerce Products import wizard maps the featured_image column of the plugin's own product export.
* Fix: Images in a ZIP are found by the end of their path (Magento exports).
* Fix: Form entries CSV keeps phone numbers that start with + or - without an apostrophe.
* Fix: WP-CLI form entries export accepts the form's own column names in --fields.
* Fix: Auto Map no longer puts bare Email and Name columns into the post author fields.
* Fix: Content Sync of WP Recipe Maker recipes links ingredients, units and equipment by name.
* Fix: WP Store Locator map shows new store details right after a sync or import.
* Fix: Content Sync message names the post type when the other site does not have it.
* New: Posts and Pages import has a Date (GMT) target, so post_date_gmt columns no longer shift post times by the time zone.
* Improved: Dry run of a post import shows ACF Relationship, Post Object, Page Link, Taxonomy, User and Repeater values as titles and logins.
* Improved: Auto Map matches FAQ columns (Question, Answer) and the Email Address column of Mailchimp, MailerLite and Brevo exports.
* Fix: Relative export dates such as "first day of last month" now cover the whole day, so a monthly report run in the evening keeps the records of the first and last day.
* Fix: Jobs Log Download no longer serves an older file when a job reuses the ID of a deleted job.

= 2.3.35 =
* New: Content Sync carries Contact Form 7 forms with the pages that show them, so the shortcode keeps working on the other site.
* New: Pulling comments or reviews with Map to post empty sends each one to the post or product with the same title, several products at once.
* New: Shop replies to WooCommerce reviews are listed, pulled and pushed with the reviews and land under their review.
* New: Import > WooCommerce Orders can import Note to Customer, for example tracking numbers.
* Improved: GitHub Copilot in AI Agent Connection writes the config used by current VS Code Copilot.
* Improved: Reviews pull and push report "Reviews pulled" and "Reviews pushed" in the admin's language.
* Fix: Content Sync no longer fails on pages with a Fluent Forms form.
* Fix: Popup Maker popups keep their theme after a push.
* Fix: Modula 3 galleries show the local copies of their images after a push.
* Fix: Spectra image blocks keep the right image class after a push.
* Fix: Daily cleanup removes private upload folders that lost their database record.
* Fix: ru and uk translations for order export fields and the Connectors screen name.

= 2.3.34 =
* Fix: CSV export keeps phone numbers like +1 617 555 0142 as plain text, without the formula apostrophe; real formulas stay protected.
* Fix: Automap in comment and review pull picks only a post with exactly the same title, and says so when there is none.
* Fix: a reply pulled before its parent comment moves under the parent when the parent arrives.

= 2.3.33 =
* New: WooCommerce reviews import saves the store's reply under the review (Loox and Yotpo exports); unpublished or rejected reviews wait for moderation.
* New: order export columns for couriers: Shipping Phone, Items to Ship and Weight to Ship.
* New: export step 3: click a field to add it, or add the basic fields with one button.
* Improved: Auto Map runs by itself when you reach the mapping step; your manual changes are kept.
* Improved: Auto Map, WP-CLI and AI agents recognise Russian and Ukrainian column names and WooCommerce's own Russian and Ukrainian product export.
* Improved: a calmer backup reminder before import, with a required "I have a fresh backup" checkbox; with UpdraftPlus active it only appears if the backup checkbox is off.
* Improved: the wizard scrolls to the top after Next.
* Improved: the plugin asks for a review after a successful import, export or sync instead of by date.
* Improved: schedule source list shows Content Sync jobs by site and content.
* Improved: AI Agent Connection names the config file and line when it has a typo.
* Fix: Content Sync keeps the address of child pages with the same slug under different parents.
* Fix: Content Sync no longer shows a wrong image when media IDs of the two sites cross.
* Fix: Content Sync notices edits on the other site for posts first received by Pull, and names who edited them, also across three sites.
* Fix: deleting one post no longer stops a scheduled Content Sync push of the others.
* Fix: scheduled posts from a site in another time zone are published at the hour shown.
* Fix: post dates with a time zone are imported in the site's own time.
* Fix: Search & Replace finds non-Latin text in Elementor and other JSON data, ignores the case of non-Latin letters and no longer cuts letters in the preview.
* Fix: Auto Map no longer sends "id_..." columns to the post ID, or "page" and "post" columns to unrelated fields.
* Fix: "Download Export File" works in WordPress Playground and Live Preview.
* Fix: translated status texts in the background job line and in the remote posts list.

= 2.3.32 =
* New: AI agents can create an import file from plain text in one call (ability upload-text), also for tables in Cyrillic and other alphabets
* Fix: Content Sync no longer turns off stock counting in the receiving store, and pull keeps the store's own sales count and ratings
* Improved: Content Sync completes ACF Relationship, Post Object and Page Link fields as soon as the linked post is synced
* Fix: import files upload in smaller parts, so large files no longer stop with error 413 on nginx servers
* Fix: the import preview shows the file with the encoding, delimiter or sheet chosen last
* Fix: import: a broken cell for an ACF repeater, flexible content, date, choice or true/false field keeps the stored value, and the result screen and Jobs Log name the row and field
* Fix: import: ACF images that cannot be downloaded are listed with the row and reason; pictures copied to the uploads folder by FTP are added to the Media Library
* Fix: import: when two rows of a file have the same title, slug or SKU and "Update" is chosen, the later row is saved
* Fix: import: a ZIP with a media list keeps the titles, alt text, captions and dates from the list in the Skip mode
* Fix: parent categories created by an import get their real name instead of the slug
* Fix: Media Sync finds duplicates by the exact file name and gives files a title without the extension
* Fix: exports filtered by a category with a non-Latin name, and readable file names in the Markdown export of non-Latin titles
* Improved: new PRO icon, Russian and Ukrainian translations

Older versions: see changelog.txt in the plugin folder.
