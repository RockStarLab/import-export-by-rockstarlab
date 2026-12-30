=== Content Sync, Media Sync, Import, Export with AI Agents Support ===
Contributors: RockstarLab
Tags: content sync, staging, migration, csv import, import export
Requires at least: 6.2
Tested up to: 7.2
Stable tag: 2.3.40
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

= 2.3.40 =
* New: WP Job Manager fields in job listing import and export (location, remote, application email or URL, company, salary, expiry date, filled, featured, job type, categories), with Auto Map for English, Russian and Ukrainian column names.
* Fix: Content Sync now updates the copy received earlier from the same site, even when the other site has a different post with the same slug.
* Fix: the Content Sync dialog shows "Update" instead of "Create New Post" on a repeat push when the copy got a suffixed slug or a new title.
* Fix: WP-CLI and AI agent imports map a column named like an ACF field to that field even when posts already have values, so ACF number and choice checks apply.
* Fix: an export that stops before writing its file now shows why on the last step, instead of staying at "Export in Progress 0%".
* Fix: downloading an export whose file is gone now says to run the export again with Restart, instead of "Failed to generate download URL".
* Fix: dates with a two-digit year, such as 03/04/25 from Excel, now follow the "Dates in the File" setting.
* Improved: WP-CLI and AI agent imports map a column named like an ACF field label, such as "Event date", as the Import screen does.
* Fix: the Word Count export column now counts words in lists, tables and lines split by <br> correctly, and no longer counts dashes or shortcodes of deactivated plugins.
* Improved: a wrong RSL_IE_PRIVATE_DIR folder (missing, or inside the website) now gets a clear message instead of "File operation failed: private_storage".
* Improved: Russian and Ukrainian wording of the connection error message.

= 2.3.39 =
* Fix: Import by slug no longer updates a random one of several items that share the slug; the row is skipped with a warning.
* Fix: WP-CLI import lists each image that could not be downloaded once, with its row.
* Fix: An image cell that is not an address (for example "See photo") is shown as typed in the import result.
* Improved: Auto Map recognizes Russian and Ukrainian column names for the featured image, its alt text and the post author (login, email, name).
* Improved: Auto Map recognizes WebToffee product columns for up-sells, cross-sells and featured.
* Fix: Ukrainian translation uses the correct apostrophe.
* Fix: A page whose parent is neither in the file nor on the site is imported at the top level, with a warning naming the row.
* Fix: A file with only the post ID and the featured image alt text (or title, caption) now updates the texts of the current featured image; empty cells leave them as they are.
* Fix: Media import by URL no longer adds file types that WordPress refuses in a normal upload (for example .exe or .php) when the file keeps its folder from the source site.
* Fix: Re-importing media with an Attached To column moves the file to that post; before, only new files were attached.
* Improved: The export wizard offers Author Login as a column and a filter for posts, pages and custom post types.
* Fix: The Events Calendar import that updates only some fields keeps the event venue and organizers.
* Fix: A comment import with an unknown status refuses the row and names the value instead of hiding the comment; Skip is honored for comments.
* Fix: A page imported without its parent (for example a Content Migration package of chosen pages) goes under the page with the parent's title on the receiving site.
* Fix: An image in post content given by a size URL no longer gets lost when the source site answers with a redirect to a web page.
* Fix: Replace links without "/" in the search no longer writes the replacement URL-encoded.
* New: Import a Ghost content export (JSON, or the ZIP from Ghost 6 Export data) as posts and pages, with tags, authors, feature images, dates, SEO fields and links between posts.
* Fix: The job notification email in Russian and Ukrainian reads correctly; a missing Content Sync translation was added.
* Fix: Recent trigger runs show a readable reason when the file is missing columns or could not be downloaded.

= 2.3.38 =
* Fix: Content Sync no longer deletes custom fields that only the receiving site has (a view counter, a booking form ID) when a post is pushed or pulled again. Fields deleted on the sending site are still removed.
* Fix: Yoast How-to and FAQ blocks with images no longer show "This block contains unexpected or invalid content" after Content Sync.
* Fix: a daily import from an FTP or SFTP server no longer stops for good when the file is missing once or the server is down: the run is skipped, Schedules shows why, and the next run tries again.
* Fix: an import status the plugin does not know (a typo such as "pubish") leaves a warning in the Jobs Log, and "future" without a future date no longer publishes the post at once.
* Fix: the import result card lists all warnings of the run, not only the images that could not be downloaded.
* Fix: Links in Content export accepts the post_types option from WP-CLI and abilities.
* Fix: the backup list for AI agents shows each UpdraftPlus backup once after a database restore.
* Fix: CSV delimiter detection picks the most frequent separator in the header, so a semicolon file with a comma inside a column name is read correctly.
* Improved: the import preview warns when CSV rows have a different number of cells than the header (usually a lost quotation mark in a cell with line breaks).
* Improved: the parent_title column of a page export is matched to Parent on import, so a saved file puts a broken page tree back in one import.
* Improved: wp rsl-ie import prints the warnings of the job, and --format=json returns them as "warnings".
* Improved: an AI agent that passes an export file to an import gets a clear message instead of "file_not_ready".
* Improved: WooCommerce refunds export columns for VAT reports (with the PRO add-on).

= 2.3.37 =
* Fix: Content Sync keeps the author of bbPress forum topics and replies, and of other posts by members who can publish but not edit all posts of that type, when the same user exists on the other site.
* Improved: When a proxy or host answers every import batch with 504 Gateway Timeout, the import screen keeps watching the job after its retries and shows the real result when the server finishes, instead of "Import Failed" with zeros.
* Fix: Export with a text filter (for example Slug contains) on a site with 100,000 posts no longer runs out of PHP memory before the first batch, and the filter count is about five times faster.
* Improved: Content Sync auto-match by title is much faster when the other site has tens of thousands of posts: titles are looked up in batches instead of one search per post (150 posts against a site with 100,000 posts: 30 seconds instead of 90).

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

Older versions: see changelog.txt in the plugin folder.
