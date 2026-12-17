=== Content Sync, Media Sync, Import, Export with AI Agents Support ===
Contributors: RockstarLab
Tags: content-migration, content-sync, ai-agents, abilities, synchronization
Requires at least: 6.2
Tested up to: 7.2
Stable tag: 2.3.27
Requires PHP: 7.4
License: GPL v2 or later

Push and pull posts, pages, media and ACF between WordPress sites. Import and export CSV, XML, JSON, Excel. From WP Admin or your AI agent.

== Description ==

**Sync content and media between WordPress sites: staging, production, client sites. No full migration needed.**

Pick the posts or pages you changed and push them to the live site, or pull them back. Images and featured images, ACF fields (repeaters, groups, flexible content, galleries, clones), Elementor and Gutenberg layouts, synced patterns, categories, authors and comments come along. Links and media addresses are rewritten for the target site, and nothing else on it is touched.

https://www.youtube.com/watch?v=eicm-pxxXMo

Need files instead? Import and export posts, pages, comments and media as CSV, XML (including WordPress export files), JSON, XLSX or ODS, with field mapping, previews and background jobs. Move a whole site's content with Content Migration, or register files uploaded by FTP in the Media Library with Media Folder Sync.

**Works with AI agents.** Connect Claude, Cursor, Codex or another MCP client and ask it to sync pages, prepare an import, export content or check a job. The plugin exposes its operations through the WordPress Abilities API and the official WordPress MCP Adapter. AI is optional: every workflow also works in WP Admin and WP-CLI, without an AI account or API key.

Read [how to sync content between two WordPress websites without export files](https://wpimportexport.com/how-to-sync-content-between-two-wordpress-websites-without-export-files/) and [how to use the plugin with AI agents like Claude, Codex and Cursor](https://wpimportexport.com/how-to-use-the-wordpress-abilities-api-with-ai-agents-exports-imports-content-sync-and-backups/).

**Multilingual sites with Polylang or WPML.** Content Sync, import and export keep the language of every post, page, product, term, menu and media file and its links to the translations, so a German page updates the German page on the other site. The free plugin filters exports by language; languages and translation links travel with the PRO addon.

**Test: AI browser agent vs Content Sync.** We had an AI agent copy a WordPress page between two sites by clicking through wp-admin, then did the same with Content Sync. [See the time, the steps and what went missing](https://wpimportexport.com/ai-browser-agent-vs-content-sync-move-wordpress-page/).

**Agent Skills.** Four ready-made [Agent Skills](https://github.com/RockStarLab/wp-import-export-content-sync-skills) teach Claude Code, Codex and Cursor to sync content, import, export and migrate sites with this plugin's abilities. [How to install and use them](https://wpimportexport.com/wordpress-agent-skills-content-sync-import-export/).

The free plugin includes Content Sync for posts, pages and media; import/export for posts, pages, comments and media; Content Migration; All Site URLs export; Media Folder Sync; WP-CLI and background jobs. The optional PRO addon adds custom post types, menus, users, taxonomy terms, WooCommerce data, database tables, Content Updater and field transformations, for both the admin tools and connected agents.

Formerly named "Import Export by RockStarLab": same plugin, same settings, same updates.

🌐 Website: [wpimportexport.com](https://wpimportexport.com/)
📖 Video Tutorials: [wpimportexport.com/import-export-video-tutorials-for-wordpress](https://wpimportexport.com/import-export-video-tutorials-for-wordpress/)
📰 Blog: [wpimportexport.com/blog](https://wpimportexport.com/blog/)
🚀 PRO version: New users can try PRO free for 1 month, no credit card required.
⏳ **LIMITED OFFER:** [Get PRO For Free](https://wpimportexport.com/get-pro-for-free/)

Want to try it before installing? Open the Live Plugin Preview on WordPress.org to explore the admin screens in a temporary WordPress Playground site with sample content.

== Work with AI Agents ==

Describe the task in your connected AI assistant and let it use the plugin's available actions. For example:

* "Export my published posts to CSV, including titles, URLs, and SEO metadata."
* "Preview this CSV and suggest a field mapping before importing it as draft pages."
* "Sync these selected pages from staging to my connected production site."
* "Show the progress and errors for my latest import job."

Send requests like these from your connected agent's interface. Available actions depend on your plugin edition, installed integrations, and WordPress permissions.

= Connect your agent =

1. Open **Plugin Options → AI Agent Connection** in WP Admin and turn on **Enable Abilities API**.
2. Follow the setup wizard to check your site and enable the official WordPress MCP Adapter.
3. Create a WordPress Application Password for an account with administrator permissions.
4. Add the displayed MCP endpoint and credentials to your compatible agent or MCP bridge, then ask it to list the plugin's available actions.

For step-by-step instructions and workflow examples, read the [WordPress Abilities API guide for AI agents: exports, imports, content sync, and backups](https://wpimportexport.com/how-to-use-the-wordpress-abilities-api-with-ai-agents-exports-imports-content-sync-and-backups/).

Agent access requires the WordPress Abilities API and a client that can reach your site and authenticate with its MCP endpoint. The connection screen checks the site's requirements. Client setup varies; some assistants need an MCP bridge for the supported authentication method. Developers can also use the Abilities REST API directly.

**You choose when to enable agent access.** It is off by default and can be turned off independently of the admin tools. Agent operations check WordPress permissions, and premium operations require an active PRO license.

**AI agent access and AI URL Importer are separate features.** Connecting an agent does not require an OpenAI API key in this plugin. The AI URL Importer uses a configured AI provider to extract content from public URLs; your external AI assistant uses its own account and service settings.

== Common Use Cases ==

* 🔄 Push edited pages and posts from staging to production, and pull them back
* 🌐 Keep several sites in step: copy posts, pages and media between them
* 🖼️ Sync media with its titles, alt texts and ACF fields, without duplicates
* 🚚 Move content to a new site with media, ACF, Elementor and SEO data
* 📄 Import and export CSV, XML, JSON, XLSX and ODS files with field mapping
* 💬 Run sync, import and export tasks from a connected AI agent
* 🌍 Move multilingual Polylang or WPML content between sites with its languages and translations (PRO addon)
* 🔎 Build a full public URL inventory for SEO audits
* 🧾 Re-run imports, exports and sync jobs from history
* 🤖 Convert public URLs into draft WordPress content with AI
* 🚀 Use PRO for custom post types, users, menus, taxonomy terms, WooCommerce data, transformations and bulk content updates

== Features ==

Choose the WordPress admin interface or a connected AI agent for your data workflows:

* 🔗 **Site-to-Site Content Sync**: Connect WordPress sites with API keys, then push or pull selected posts, pages and media with their images, ACF fields, Elementor/Gutenberg layouts and synced patterns.
* 💬 **AI Agent Access**: Connect compatible agents through MCP to discover and run supported plugin operations.
* 🖱️ **Visual Admin Tools**: Upload files, map fields, preview data, and manage jobs directly in WordPress.
* ⌨️ **WP-CLI Commands**: Run imports, exports, schedules and triggers from the command line or CI with `wp rsl-ie import` and `wp rsl-ie export`, without waiting for WP-Cron.
* 📥 **CSV, XML, JSON, XLSX, and ODS Import/Export**: Move posts, pages, comments, and media with flexible field mapping, previews, validation, and background processing.
* 🌍 **All Site URLs Export**: Export a clean CSV or JSON list of public frontend URLs from posts, pages, custom post types, taxonomies, archives, feeds, and REST API endpoints.
* 🖼️ **Media Folder Sync**: Scan server folders and register uploaded files in the WordPress Media Library with duplicate detection.
* 🤖 **AI URL Importer**: Extract structured content from public URLs with a configured AI provider, including OpenAI.
* 🧾 **Jobs Log**: Re-run previous imports, exports, and sync jobs without rebuilding the whole setup.
* 🧪 **Live Plugin Preview**: Try the plugin in a temporary WordPress Playground demo powered by the included blueprint.
* 🧩 **Metadata-Aware Workflows**: Designed for custom fields, SEO metadata, media references, and builder-heavy sites.
* 🌍 **Polylang and WPML Support**: Filter Polylang exports by language; with PRO (also for WPML), sync, import and export keep languages and translation links (Polylang, Polylang for WooCommerce, WPML and WooCommerce Multilingual).

== PRO Addon ==

Start free with posts, pages, comments, media, URLs, and core content sync workflows, using WP Admin or a connected AI agent. Choose PRO when you need custom content types, WooCommerce data, bulk updates, or transformations. AI agent access is included in free; PRO expands what your agent can work with.

New users can try the PRO version free for 1 month, no credit card required. Want PRO for lifetime? See how to get it for free here: [wpimportexport.com/get-pro-for-free](https://wpimportexport.com/get-pro-for-free/)

PRO adds:

* 🧱 Import/export for Custom Post Types, Menus, Taxonomy Terms, Users, Database Tables, and WooCommerce Products, Orders, Coupons, Refunds, Customers, Reviews, and Attributes
* ✏️ Content Updater for changing existing content in bulk without doing a full import cycle
* 🪄 Transformation functions for cleaning, combining, changing, or normalizing values during workflows
* 🧬 Advanced custom-field and metadata workflows for ACF, SEO plugins, builders, and WooCommerce stores
* 🔄 More site-to-site sync coverage for custom content models
* 🌍 Polylang and WPML support: Content Sync, import and export keep the language of every post, page, product, term, menu and media file and link it to its translations
* 💬 Premium agent operations for supported PRO import, export, sync, Content Updater, and transformation workflows
* 🏢 Workflow tools built for agencies, WooCommerce teams, content teams, and developers managing staging-to-production releases

== Affiliate Program ==

Love Content Sync, Media Sync, Import, Export? Join our affiliate program and earn commissions by recommending the plugin to WordPress agencies, WooCommerce stores, content teams, and site owners who need reliable import, export, migration, and sync workflows.

Affiliate details are available on our website: [wpimportexport.com](https://wpimportexport.com/)

== Why Choose This Plugin? ==

Manage content, metadata, media, sync, jobs, and URL audits in one plugin. Start with visual admin tools, connect an AI agent when it suits your workflow, and add PRO when you need more data types or bulk editing tools.

* **Built for Real WordPress Sites**: Works with posts, pages, media, metadata, ACF, Elementor, Yoast SEO, Rank Math SEO, and WooCommerce workflows.
* **Background Processing**: Large jobs run in batches, with progress tracking and logs.
* **Repeatable Operations**: Save time by re-running jobs from history.
* **Human-Friendly Mapping**: Preview source data and map it to WordPress fields before the job runs.
* **Built for Humans and AI Agents**: Work in WP Admin or use a connected assistant to run supported data operations.
* **Optional AI Content Extraction**: Turn public URLs into WordPress content with the separate AI URL Importer.
* **Free to Start, PRO When You Grow**: Start with core migration and sync tools, then upgrade when you need custom content types, transformations, WooCommerce data, or Content Updater.

= All Site URLs =

Create a clean inventory of public frontend URLs from your WordPress site:

* **Content URLs**: Posts, Pages, Media, and public Custom Post Types
* **Taxonomy URLs**: Categories, Tags, WooCommerce taxonomies, and other public term archives
* **Archive URLs**: Post type archives, author archives, date archives, homepage/front page, and search results URL
* **Technical URLs**: Optional RSS feeds, Atom feeds, comments feed, post type feeds, REST API root, and REST post type endpoints
* **Simple Output**: CSV or JSON file with a single URL column
* **Bulk Selection**: Quickly select or deselect Posts, Taxonomies, REST endpoints, RSS feeds, Atom feeds, and Comments feeds
* **Jobs Log Support**: Re-run URL export jobs or download completed files from the Jobs Log

= Site-to-Site Content Sync =

Synchronize content between two WordPress sites with secure API-based connection:

* **API Key Connection**: Connect sites with secure 64-character API keys
* **Bidirectional Sync**: Pull from remote site or push to it
* **Content Types**: Posts and Pages (additional content types via the optional PRO addon)
* **Selective Sync**: Filter by ID, date, author, status, taxonomy
* **Conflict Resolution**: Skip, Update, or Duplicate strategies
* **Media Sync**: Automatically download and sync media files

= Media Folder Sync =

Easily synchronize files from server folders (uploaded via FTP/SFTP) to your WordPress Media Library:

* **Scan Server Folders**: Browse and select folders with recursive scanning
* **File Type Filters**: Choose specific file types or all WordPress-allowed types
* **Duplicate Detection**: Three methods (Hash, Filename, Filesize) to skip duplicates
* **Preserve Structure**: Maintain original folder hierarchy
* **Batch Processing**: Handle large numbers of files efficiently
* **Auto Alt Text**: Generate alt text from filenames
* **Real Media Library**: Automatically create folder structure in Real Media Library plugin (the plugin is not included)

== Works With ==

* 🧱 WordPress
* 🧩 ACF (Advanced Custom Fields) and ACF Pro (Flexible content, repeaters)
* 🌍 Polylang and Polylang for WooCommerce (languages and translation links with the PRO addon)
* 🌍 WPML and WooCommerce Multilingual (languages and translation links with the PRO addon)
* 🛒 WooCommerce (PRO addon)
* 🎨 Elementor
* 🔎 Yoast SEO
* 📈 RankMath SEO
* 🗂️ Real Media Library
* 🤖 OpenAI (AI URL Importer)
* 💬 Compatible MCP clients, including Claude Code, Cursor, and Codex (connection setup required)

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

= Can I sync content between two WordPress sites? =

Yes! Use the Site-to-Site Content Sync feature. Connect two sites with API keys and sync supported core content in free, with expanded custom content workflows available through the optional PRO addon. Choose between Pull (import from remote) or Push (send to remote) operations.

= Does it work with Polylang? =

Yes. The free plugin exports and imports Polylang sites and can filter an export by language. With the PRO addon, Content Sync sends the selected posts, pages or products together with their translations, each item gets its language on the receiving site, and the translation links are kept. Export files get Language and Translation group columns, so a translator can work in a spreadsheet and the import links the new rows to their translations. Categories, tags, menus, media files, ACF fields and WooCommerce variations go to the version of their own language.

= Does it work with WPML? =

Yes, with the PRO addon. Content Sync sends the selected posts, pages or products together with their WPML translations, each item gets its language on the receiving site, and the translations stay linked. Pages and terms that share a slug across languages keep it, menus arrive as translations of each other, and media files get their translated copies. Export files get Language and Translation group columns, and the export can be filtered by language. Without PRO, the plugin exports and imports a WPML site but does not keep languages and translation links.

== Changelog ==

= 2.3.27 =
* New: Content Sync carries MetaSlider slideshows with the pages that show them: slides, captions, order, settings and images.
* New: Content Sync carries Gravity Forms forms with the pages that show them (fields, confirmations, notifications). Entries are not sent.
* New: Content Sync carries Ninja Forms forms with the pages that show them (fields, settings, actions). Submissions are not sent.
* New: Content Sync carries Envira Gallery galleries with their images, titles, alt text, captions and links.
* Fix: Content Sync now carries WPForms, Fluent Forms, Forminator and Everest Forms forms with the page that shows them and points the shortcode and block at the local copy. Entries are not sent.
* Fix: Content Sync now carries Easy Accordion groups, Modula galleries and FooGallery images, and points pages at the local copies.
* Fix: Content Sync of Site Reviews reviews now keeps the rating, author, categories and assigned pages.
* Fix: Content Sync of Popup Maker popups points display conditions, triggers and cookies at the pages and popups on the other site.
* Fix: Content Sync of Meta Box fields keeps all values of multi-value fields and sends the images and files of media fields.
* Fix: Content Sync of Pods relationship, file and multi-value list fields keeps every value and points it at the local posts and files.
* Fix: Content Sync sends Media Library files whose URLs a plugin keeps in post meta (for example Team Members photos).
* Fix: Content Sync points post and term IDs in Navigation, Page List and WooCommerce product blocks at the copies on the other site.
* Fix: links inside a synced navigation menu point at the local posts, categories and tags.
* Fix: Content Sync sends and remaps images that blocks keep in their own attributes (Stackable, Otter, Ultimate Blocks and similar).
* Fix: Content Sync sends video posters and the files of [video] and [audio] shortcodes.
* Fix: Content Sync sends image IDs kept in term meta (PublishPress Authors avatars and similar) and points them at the local copies.
* Fix: a product push that creates a global attribute keeps its label, type (color and image swatches) and order, and sends the swatch images.
* Fix: images copied by Content Sync or Media Library Sync get a readable slug instead of a temporary one.
* Fix: WPCode snippets pushed with Content Sync run on the other site right away.
* Fix: a push of a custom post type that the other site does not have now says which post type to register there.
* Fix: Auto Map, WP-CLI and AI agents map The Events Calendar export columns to Events Manager dates, location and organizers.
* Fix: Content Sync of Meta Box media fields and Content Migration import no longer fail on WordPress 6.2-6.4 with PHP 7.4-8.0.

= 2.3.26 =
* New: Events Manager events and locations: export and import with their dates, time zone, location, categories, tags, ticket types and event link, saved through Events Manager so events show in its lists and calendar (custom post type import and export need PRO).
* New: Content Sync push and pull carry Events Manager events with their dates, location and ticket types; a site without Events Manager refuses with a clear message (syncing the event post type needs PRO).
* Improved: Export date filters can be relative: today, yesterday, start or end of this or last week or month, N days ago, or your own words like "first monday of this month". Saved jobs and schedules count the dates anew at every run in the site time zone.
* Improved: Auto Map, WP-CLI and AI import recognize the columns of WebToffee, Store Exporter and WP All Export files (products, orders, customers, users), and our own option1_name / option1_value variation columns.
* Improved: The import Status column understands Pending Review, live, hidden, Russian and Ukrainian status words and the status names of the site language.
* Fix (security): Notification webhooks check every address of the webhook host when saving and again at every send, and pin the request to the checked address, so a DNS change cannot reach an internal network.
* Fix: Auto Map no longer maps Product ID or Order ID columns of other tools to ID, so a Store Exporter order file no longer overwrites the order with the same ID by default.
* Fix: Post import with key title or slug no longer updates a post only because the file's ID equals the source ID of an earlier import; a file from another tool creates a new post. Re-imports from the same site and migrations still find their posts.
* Fix: Comment import no longer skips comments from a new site as "already exist" when comments with the same IDs were imported earlier from another site.
* Fix: Media import accepts the file in a file_url, file_path, url or path column, not only file.
* Fix: Export with one row per variation fills the parent product ID and the parent's categories and tags on variation rows, so the file can be imported back.
* Fix: Auto Map sends a Description column to the post content.
* Fix: WP-CLI export refuses fields that do not belong to the chosen post type instead of writing an empty column.
* Fix: With The Events Calendar active, Content Sync and import no longer overwrite the first event of the target site with every pushed event; venues and organizers are sent with their details and found or created on the other site.
* Fix: Content Sync of Seriously Simple Podcasting episodes carries the audio file and points the player and the feed at the local copy; audio on external podcast hosts keeps its address.
* Fix: Content Sync of Download Monitor downloads carries their versions and files, so the download link works on the other site; versions made on the target are kept and download counts stay on each site.

= 2.3.25 =
* New: Content Sync > Site settings: push or pull widgets, Customizer settings, Additional CSS, menu locations, site title, tagline, icon, reading and permalink settings between connected sites, with a preview and protection of settings changed on the other site. Also in WP-CLI (wp rsl-ie site-settings-sync) and AI abilities. Both sites need 2.3.25 or newer.
* Fix: Site settings file import now points the site logo at the imported image.
* Fix (security): A Content Sync key opened by an administrator with fewer rights (for example a multisite subsite admin, or an admin without unfiltered_html) now works with that administrator's rights. If such an administrator opened your key before this update, regenerate the key.
* Fix (security): Pushing or importing Customizer settings and widgets no longer removes this site's API keys, tokens and licences; the preview lists the settings that will be removed.
* Fix: Product templates from WP All Import now map the product image, so imported products get their images.
* Improved: Moving Yoast SEO, Rank Math, AIOSEO or SEOPress titles and descriptions to The SEO Framework no longer leaves variables such as %%title%% %%sep%% %%sitename%% on the page.
* Fix: Canonical and image URLs of All in One SEO, SEOPress and The SEO Framework on a domain that has no DNS yet (a new site or a staging copy) are no longer refused.

= 2.3.24 =
* New: Site settings file: export and import widgets, Customizer settings, Additional CSS, menu locations, site title, tagline, icon, reading and permalink settings in one file, with a preview of what changes and a dry run. Also in WP-CLI and AI abilities.
* New: Tools > Search & Replace: find and replace text in the database of the site (for example the old address after a domain or https move), always with a dry run first; serialized data and page builder JSON stay valid. Also wp rsl-ie search-replace.
* Improved: Content Migration between a multisite subsite and a single site: media keep the right folder, images in content and Elementor stay resized and point at the local copies, and an image already on the site is not copied again.
* Improved: Content Migration skips a bad store row (for example a refund of an order that is not in the package) and finishes the other steps, and reports what was not imported.
* Improved: Content Migration by a subsite admin skips users and customers with a notice and imports the rest.
* Improved: Content Migration shows the progress or result of a running import when the screen is opened again.
* Improved: A Content Migration package from a newer plugin version is refused with a clear message instead of a partial import.
* Fix: An author whose role does not exist on the receiving site no longer stops Content Migration; the author gets the author role.
* Fix: A leftover UpdraftPlus backup pointer no longer breaks the backup before import with a critical error.
* Fix (security): An SVG linked from imported content is uploaded only after it is cleaned.
* Fix (security): An ACF user field no longer creates users for an importer who cannot create users.
* Fix (security): A nested multisite media path no longer writes into another subsite's folder.

= 2.3.23 =
* New: Content Sync warns before overwriting a post that was changed on the other site since the last sync, per connected site; you choose to skip it or push anyway. Update Import Export PRO to 2.1.77 at the same time.
* New: SEO fields of All in One SEO, SEOPress and The SEO Framework in import, export and Content Sync; template variables such as %%post_title%% are kept.
* New: Move SEO titles, descriptions and other SEO data between Yoast, Rank Math, All in One SEO, SEOPress and The SEO Framework through export and import.
* New: Import WP All Import templates as mapping templates; what cannot be converted is listed for manual mapping.
* New: Notifications can attach the exported file to the email of a finished export, zipped (files over 10 MB are linked instead).
* New: Triggers can be extended by add-ons (used by PRO for order status changes); exports can be sent to a URL with PRO.
* Improved: Import step 2 suggests the PRO converter for exports from more platforms (BigCommerce, PrestaShop).
* Improved: Google Merchant feed import maps g:product_type to product categories and leaves the numeric google_product_category unmapped.
* Improved: wp rsl-ie export and AI exports accept the spreadsheet columns category_names, tag_names, permalink, word_count and others, as the admin export does.
* Improved: JSON export of WooCommerce products writes variations, attributes and categories as nested JSON, and the file imports back.
* Improved: wp rsl-ie import --dry-run runs the full dry run for PRO products and users.
* Fix: One file column mapped to two fields fills both fields.
* Fix: A featured_image_id column sets the featured image when the ID is an image of the site.
* Fix: Content Sync keeps page builder layouts stored as PHP objects in post meta.
* Fix: Mapping templates saved through AI agents and WP-CLI no longer return an error.
* Fix (security): SEO values received by Content Sync are cleaned like a file import.

Older versions: see changelog.txt in the plugin folder.
