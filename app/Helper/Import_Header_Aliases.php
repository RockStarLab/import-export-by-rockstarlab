<?php
/**
 * One table of column name synonyms for every import entry point.
 *
 * Auto Map in the admin (import.js reads it from rslIeData.headerAliases), WP-CLI
 * `wp rsl-ie import` and the AI ability import-prepare all match file columns to import
 * fields with this table, so a file from another system (WooCommerce, WP All Export,
 * Shopify, Google Merchant, RSS, Strapi, WebToffee, Store Exporter...) maps the same way everywhere.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/** Column synonyms and the matching rules that use them. */
class Import_Header_Aliases {

	/**
	 * Record prefixes that are not part of the column name: Google Merchant "g:id",
	 * Strapi "attributes.title" / "data.attributes.title", "data.title".
	 */
	const PREFIX_PATTERN = '^(?:g:|(?:data\.)?attributes\.|data\.)';

	/**
	 * Lowercase column names that only describe a value in general ("Total", "Status"):
	 * the fuzzy pass in the admin never picks a field by a part of these names.
	 */
	const GENERIC = [ 'page', 'post', 'status', 'type', 'unit', 'value', 'code', 'count', 'total', 'sum', 'amount', 'number', 'num', 'qty', 'data', 'item', 'items', 'info', 'text', 'note', 'notes', 'sales', 'level', 'size', 'list', 'row', 'key', 'label' ];

	/**
	 * Aliases that lose to any other column of the file aiming at the same field:
	 * a "Permalink" (a full address) fills the slug only when there is no "Slug" column, and a
	 * "Parent" (an ID of the other site) fills the parent only when there is no "Parent Slug".
	 * Store Exporter writes the country and state of an order twice: by name ("Billing: Country",
	 * "United States (US)") and by code ("Billing: Country (prefix)", "US"); the code wins.
	 * A "Description" column is the content only when no "Content" / "content:encoded" column fills it.
	 */
	const WEAK = [ 'permalink', 'parent', 'billing: country', 'billing: state', 'shipping: country', 'shipping: state', 'description', 'описание', 'опис', 'родительский', 'предок' ];

	/**
	 * Target field => column names (lowercase, without record prefix). The first field
	 * that exists for the content type and is still free takes the column.
	 *
	 * @return array<string, string[]>
	 */
	public static function headers() {
		$headers = [
			// "Event name", "Название"...: event spreadsheets (Events Manager, T-098).
			'post_title'             => [ 'name', 'title', 'product name', 'product title', 'post title', 'page title', 'title.rendered', 'g:title', 'event name', 'event title', 'название', 'название события', 'назва', 'назва події', 'question', 'faq question', 'вопрос', 'питання' ],
			// "wp:.." columns come from WordPress export (WXR) files.
			'post_name'              => [ 'slug', 'handle', 'wp:post_name', 'permalink' ],
			'file_url'               => [ 'wp:attachment_url' ],
			// "html" is the column of Ghost exports, "text" of Tilda feeds.
			'post_content'           => [ 'body (html)', 'body', 'content', 'html', 'text', 'content:encoded', 'content.rendered', 'g:description', 'description', 'answer', 'faq answer', 'ответ', 'відповідь' ],
			'post_date'              => [ 'date', 'published_at', 'published at', 'publish date', 'publishedat', 'wp:post_date' ],
			'post_date_gmt'          => [ 'wp:post_date_gmt' ],
			'comment_status'         => [ 'wp:comment_status', __( 'allow customer reviews?', 'import-export-by-rockstarlab' ), 'allow customer reviews?', 'enable reviews' ],
			'ping_status'            => [ 'wp:ping_status' ],
			'post_password'          => [ 'wp:post_password' ],
			'is_sticky'              => [ 'wp:is_sticky' ],
			'post_modified'          => [ 'post modified date', 'modified date', 'modified', 'last modified', 'updated at', 'updatedat', 'date modified' ],
			'post_excerpt'           => [ 'excerpt', 'descr', 'custom_excerpt', 'custom excerpt', 'excerpt:encoded', 'excerpt.rendered' ],
			// "tax:<taxonomy>" columns come from WebToffee exports.
			'product_cat'            => [ 'categories', 'category', 'product categories', 'product category', 'category_names', 'category names', 'g:product_type', 'tax:product_cat' ],
			'product_tag'            => [ 'tags', 'tag', 'product tags', 'tag_names', 'tag names', 'tax:product_tag' ],
			'product_brand'          => [ 'brands', 'brand', 'product brand', 'product brands', 'tax:product_brand' ],
			'product_url'            => [ 'external url', 'product url' ],
			'button_text'            => [ 'button text' ],
			'featured_image_url'     => [ 'photo', 'feature_image', 'feature image', 'image src', 'image url', 'featured image', 'featured image url', 'image.url', 'thumbnail.url', 'image_link' ],
			'featured_image_alt'     => [ 'featured image alt text', 'featured image alt', 'image alt text', 'image alt', 'image.alt', 'thumbnail.alt' ],
			'featured_image_title'   => [ 'featured image title', 'image title' ],
			'featured_image_caption' => [ 'featured image caption', 'image caption' ],
			'author_name'            => [ 'author.name', 'author.display_name' ],
			'author_email'           => [ 'author.email' ],
			'post_author'            => [ 'author id' ],
			'author_login'           => [ 'author username', 'author login', 'author.login', 'author.username', 'dc:creator' ],
			'sku'                    => [ 'sku', 'variant sku', 'g:id', 'product sku' ],
			'global_unique_id'       => [ 'gtin', 'barcode', 'ean', 'upc', 'isbn', 'gtin, upc, ean, or isbn', 'global unique id', 'variant barcode' ],
			'regular_price'          => [ 'variant price', 'price' ],
			'stock_quantity'         => [ 'stock', 'qty', 'quantity', 'stock quantity', 'inventory', 'variant inventory qty' ],
			'product_images'         => [ 'images' ],
			'product_gallery'        => [ 'additional_image_link', 'gallery', 'gallery images' ],
			// "children" is how WebToffee's export lists grouped products.
			'grouped_products'       => [ 'grouped products', 'children' ],
			// WebToffee writes up-sells and cross-sells as the old store's product IDs: "21|25".
			'upsell_skus'            => [ 'upsells', 'upsell_ids', 'upsell ids' ],
			'crosssell_skus'         => [ 'cross-sells', 'crosssell_ids', 'crosssell ids', 'cross-sell ids' ],
			'download_limit'         => [ 'download limit' ],
			'download_expiry'        => [ 'download expiry days' ],
			'parent_sku'             => [ 'parent' ],
			// A parent named by its slug: the parent field of posts and pages takes a slug as well as an ID.
			// parent_title is the column of our own page export: its file restores the tree as it is.
			'post_parent'            => [ 'parent slug', 'wp:post_parent', 'parent', 'parent_title', 'parent title' ],
			'post_status'            => [ 'published', 'status', 'post status', 'wp:status', 'product status' ],
			'product_type'           => [ 'type', 'product type', 'tax:product_type' ],
			'tax_status'             => [ 'tax status' ],
			'stock_status'           => [ __( 'in stock?', 'import-export-by-rockstarlab' ), 'in stock?', 'availability', 'stock status' ],
			'sold_individually'      => [ __( 'sold individually?', 'import-export-by-rockstarlab' ), 'sold individually?' ],
			'purchase_note'          => [ 'purchase note' ],
			'menu_order'             => [ 'position', 'wp:menu_order', 'order', 'menu order', 'sort order' ],
			'_wp_page_template'      => [ 'template' ],
			'low_stock_amount'       => [ 'low stock amount' ],
			'date_on_sale_from'      => [ 'date sale price starts', 'sale_price_dates_from' ],
			'date_on_sale_to'        => [ 'date sale price ends', 'sale_price_dates_to' ],
			// Customer spreadsheets (CRM, mailing tools, other shops); localized headers of the same columns.
			'billing_address_1'      => [ _x( 'Address', 'spreadsheet column header', 'import-export-by-rockstarlab' ), 'address', 'address 1', 'address1', 'address line 1', 'street', 'street address', 'billing: street address 1', 'customer billing address: address line 1' ],
			'billing_address_2'      => [ 'address 2', 'address2', 'address line 2', 'apartment', 'suite', 'billing: street address 2', 'customer billing address: address line 2' ],
			'billing_city'           => [ 'city', 'town', 'customer billing address: city' ],
			'billing_state'          => [ 'state', 'province', 'region', 'county', 'billing: state (prefix)', 'customer billing address: state / county' ],
			'billing_postcode'       => [ _x( 'ZIP', 'spreadsheet column header', 'import-export-by-rockstarlab' ), 'zip', 'zip code', 'postcode', 'postal code', 'billing: zip code', 'customer billing address: postcode / zip' ],
			'billing_country'        => [ 'country', 'billing: country (prefix)', 'customer billing address: country / region' ],
			'billing_phone'          => [ 'phone', 'phone number', 'telephone', 'billing: phone number', 'customer billing address: phone' ],
			'billing_company'        => [ 'company', 'customer billing address: company' ],
			'date_created'           => [ _x( 'Customer since', 'spreadsheet column header', 'import-export-by-rockstarlab' ), _x( 'Registration date', 'spreadsheet column header', 'import-export-by-rockstarlab' ), 'customer since', 'registered', 'date registered', 'registration date', 'user_registered' ],
			// Orders of WebToffee ("status", "date_completed"...) and Store Exporter ("Payment Gateway", "Billing: ...").
			'order_status'           => [ 'status' ],
			'completed_date'         => [ 'date_completed' ],
			'date_modified'          => [ 'order modified date' ],
			'currency'               => [ 'order_currency', 'order currency' ],
			'shipping_tax'           => [ 'shipping_tax_total', 'shipping tax total' ],
			'total_tax'              => [ 'tax_total', 'order total tax' ],
			'payment_method'         => [ 'payment gateway id' ],
			'payment_method_title'   => [ 'payment gateway' ],
			'customer_ip_address'    => [ 'checkout ip address' ],
			'customer_user_agent'    => [ 'checkout browser agent' ],
			'customer_note'          => [ 'customer message' ],
			// Customers: WebToffee user columns, Store Exporter "Customer billing address: ..." columns.
			// "Email Address": contact exports of email tools (Mailchimp, MailerLite, Brevo).
			'email'                  => [ 'e-mail', 'user_email', 'email address' ],
			'user_email'             => [ 'e-mail', 'email address' ],
			'username'               => [ 'user_login' ],
			'user_login'             => [ 'username' ],
			'role'                   => [ 'user role' ],
			'user_url'               => [ 'website' ],
			'description'            => [ 'biographical info' ],
			'order_count'            => [ 'orders' ],
			'total_spent'            => [ 'money spent' ],
			'billing_first_name'     => [ 'customer billing address: first name' ],
			'billing_last_name'      => [ 'customer billing address: last name' ],
			'billing_email'          => [ 'billing: e-mail address', 'customer billing address: email address' ],
			'shipping_first_name'    => [ 'customer shipping address: first name' ],
			'shipping_last_name'     => [ 'customer shipping address: last name' ],
			'shipping_company'       => [ 'customer shipping address: company' ],
			'shipping_address_1'     => [ 'shipping: street address 1', 'customer shipping address: address line 1' ],
			'shipping_address_2'     => [ 'shipping: street address 2', 'customer shipping address: address line 2' ],
			'shipping_city'          => [ 'customer shipping address: city' ],
			'shipping_state'         => [ 'shipping: state (prefix)', 'customer shipping address: state / county' ],
			'shipping_postcode'      => [ 'shipping: zip code', 'customer shipping address: postcode / zip' ],
			'shipping_country'       => [ 'shipping: country (prefix)', 'customer shipping address: country / region' ],
			'shipping_phone'         => [ 'customer shipping address: phone' ],
			// Category and term spreadsheets.
			'merge_into'             => [ 'merge into', 'merge with', 'replace with' ],
			'move_to_taxonomy'       => [ 'move to taxonomy', 'move to', 'new taxonomy', 'change taxonomy' ],
			'parent_slug'            => [ 'parent slug', 'parent category', 'parent name' ],
			'image_url'              => [ 'image', 'thumbnail', 'category image', 'image url', 'image src' ],
		] + self::seo_plugin_headers() + self::events_manager_headers() + self::wp_job_manager_headers();
		return self::merge_names( self::merge_names( $headers, self::local_headers() ), self::job_title_headers() );
	}

	/**
	 * Add the names of one table to another without changing the order of its targets.
	 *
	 * @param array<string, string[]> $table Target field => names.
	 * @param array<string, string[]> $more  Target field => names to append.
	 * @return array<string, string[]>
	 */
	private static function merge_names( array $table, array $more ) {
		foreach ( $more as $target => $names ) {
			$table[ $target ] = array_merge( $table[ $target ] ?? [], $names );
		}
		return $table;
	}

	/**
	 * Russian and Ukrainian column names of ordinary spreadsheets and price lists, for any admin language.
	 *
	 * @return array<string, string[]>
	 */
	private static function local_headers() {
		return [
			'post_title'         => [ 'заголовок', 'наименование', 'найменування', 'название товара', 'назва товару', 'наименование товара', 'найменування товару' ],
			'name'               => [ 'название', 'назва', 'наименование', 'найменування' ],
			'post_name'          => [ 'ярлык', 'слаг', 'ярлик' ],
			'slug'               => [ 'ярлык', 'слаг', 'ярлик' ],
			'post_content'       => [ 'текст', 'содержимое', 'содержание', 'контент', 'полное описание', 'описание', 'вміст', 'зміст', 'повний опис', 'опис' ],
			'description'        => [ 'описание', 'опис' ],
			'post_excerpt'       => [ 'анонс', 'отрывок', 'краткое описание', 'уривок', 'короткий опис' ],
			'post_date'          => [ 'дата', 'дата публикации', 'дата публікації' ],
			'post_status'        => [ 'статус', 'опубликован', 'опубліковано' ],
			'order_status'       => [ 'статус', 'статус заказа', 'статус замовлення' ],
			// An author column holds a name or a login; author_name accepts both.
			'author_name'        => [ 'author', 'author name', 'автор', 'имя автора', "ім'я автора" ],
			'author_login'       => [ 'логин автора', 'логін автора' ],
			'author_email'       => [ 'email автора', 'e-mail автора', 'почта автора', 'пошта автора' ],
			'product_cat'        => [ 'рубрика', 'рубрики', 'раздел', 'категория', 'категории', 'розділ', 'категорія', 'категорії' ],
			'product_tag'        => [ 'метка', 'метки', 'теги', 'мітка', 'мітки', 'позначки' ],
			'product_brand'      => [ 'бренд', 'бренды', 'производитель', 'бренди', 'виробник' ],
			'featured_image_url' => [ 'картинка', 'изображение', 'фото', 'миниатюра', 'обложка', 'зображення', 'мініатюра', 'обкладинка', 'изображение записи', 'картинка записи', 'миниатюра записи', 'главное изображение', 'фото записи', 'зображення запису', 'картинка запису', 'мініатюра запису', 'головне зображення', 'фото запису' ],
			// The alt text of that picture, as people name the column in Russian and Ukrainian.
			'featured_image_alt' => [ 'alt', 'alt картинки', 'alt изображения', 'alt-текст', 'альтернативный текст', 'alt зображення', 'alt картинки запису', 'альтернативний текст' ],
			'product_images'     => [ 'изображения', 'картинки' ],
			'sku'                => [ 'артикул', 'код товара', 'код товару' ],
			'global_unique_id'   => [ 'штрихкод', 'штрих-код', 'gtin, upc, ean или isbn', 'gtin, upc, ean або isbn' ],
			'regular_price'      => [ 'цена', 'базовая цена', 'обычная цена', 'ціна', 'звичайна ціна' ],
			'sale_price'         => [ 'цена со скидкой', 'акционная цена', 'ціна зі знижкою', 'акційна ціна' ],
			'stock_quantity'     => [ 'остаток', 'остатки', 'количество', 'запасы', 'залишок', 'залишки', 'кількість', 'запаси' ],
			'weight'             => [ 'вес', 'вес (кг)', 'вес, кг', 'вага', 'вага (кг)', 'вага, кг' ],
			'length'             => [ 'длина', 'длина (см)', 'длина, см', 'довжина', 'довжина (см)', 'довжина, см' ],
			'width'              => [ 'ширина', 'ширина (см)', 'ширина, см' ],
			'height'             => [ 'высота', 'высота (см)', 'высота, см', 'висота', 'висота (см)', 'висота, см' ],
			'first_name'         => [ 'имя', "ім'я" ],
			'last_name'          => [ 'фамилия', 'прізвище' ],
			'email'              => [ 'почта', 'электронная почта', 'пошта', 'електронна пошта' ],
			'user_email'         => [ 'почта', 'электронная почта', 'пошта', 'електронна пошта' ],
			'billing_phone'      => [ 'телефон' ],
			'billing_city'       => [ 'город', 'місто' ],
			'billing_address_1'  => [ 'адрес', 'адреса' ],
			'billing_postcode'   => [ 'индекс', 'індекс' ],
			'billing_country'    => [ 'страна', 'країна' ],
			'billing_company'    => [ 'компания', 'компанія' ],
		];
	}

	/**
	 * The header row of WooCommerce's own product export on a Russian or Ukrainian site
	 * (names not covered by local_headers()).
	 *
	 * @return array<string, string[]>
	 */
	private static function local_product_headers() {
		return [
			'post_title'        => [ 'имя' ],
			'product_type'      => [ 'тип' ],
			'featured'          => [ 'рекомендуемый?', 'рекомендовано?' ],
			'visibility'        => [ 'видимость в каталоге', 'видимість в каталозі' ],
			'date_on_sale_from' => [ 'дата начала действия скидки', 'початок акції' ],
			'date_on_sale_to'   => [ 'дата окончания действия скидки', 'завершення акції' ],
			'tax_status'        => [ 'статус налога', 'статус податку' ],
			'tax_class'         => [ 'налоговый класс', 'клас податку' ],
			'stock_status'      => [ 'наличие', 'в наличии', 'в наявності?', 'наявність' ],
			'low_stock_amount'  => [ 'величина малых запасов', 'низька кількість запасів' ],
			'backorders'        => [ 'возможен ли предзаказ?', 'дозволити резервування?' ],
			'sold_individually' => [ 'продано индивидуально?', 'продавати окремо?' ],
			'comment_status'    => [ 'разрешить отзывы от клиентов?', 'дозволити відгуки?' ],
			'purchase_note'     => [ 'примечание к покупке', 'нотатка до покупки' ],
			'shipping_class'    => [ 'класс доставки', 'клас доставки' ],
			// Ukrainian has one word for "image" and "images"; a product cell may hold several.
			'product_images'    => [ 'зображення' ],
			'download_limit'    => [ 'лимит скачивания', 'ліміт завантажень' ],
			'download_expiry'   => [ 'дней срока скачивания', 'число днів до закінчення завантаження' ],
			'parent_sku'        => [ 'родительский', 'предок' ],
			'grouped_products'  => [ 'сгруппированные товары', 'згруповані товари' ],
			'upsell_skus'       => [ 'апсэлы', 'пропозиція товарів' ],
			'crosssell_skus'    => [ 'кросселы', 'перехресні продажі' ],
			'product_url'       => [ 'внешний url', 'зовнішній url' ],
			'button_text'       => [ 'текст кнопки' ],
			'menu_order'        => [ 'позиция', 'розташування' ],
		];
	}

	/**
	 * Event spreadsheets for Events Manager (see Events_Manager_Fields): start and end, location
	 * and its address, in English, Russian and Ukrainian. A synonym that other content types use
	 * too ("address", "city") goes to the event field only when that field exists on the import
	 * screen, that is when events of Events Manager are imported.
	 *
	 * The columns of a The Events Calendar export (_EventStartDate, _EventVenueID, event_venue_city,
	 * event_organizer_email...; our own export and the meta keys other tools write) and of the
	 * TEC import CSV ("Event Venue Name") fill the same Events Manager fields, so a TEC export
	 * moves to Events Manager without a manual mapping. The cost has no plain EM field (tickets are JSON).
	 *
	 * @return array<string, string[]>
	 */
	public static function events_manager_headers() {
		return [
			'events_manager_start'              => [ 'start', 'start date', 'start time', 'start date and time', 'start datetime', 'starts', 'event start', 'event start date', 'date start', 'begin', 'from', '_event_start_local', 'event_start', 'начало', 'дата начала', 'дата и время начала', 'початок', 'дата початку', 'дата і час початку', '_EventStartDate' ],
			'events_manager_end'                => [ 'end', 'end date', 'end time', 'end date and time', 'end datetime', 'ends', 'event end', 'event end date', 'date end', 'finish', 'until', '_event_end_local', 'event_end', 'конец', 'окончание', 'дата окончания', 'дата конца', 'дата и время окончания', 'кінець', 'дата закінчення', 'дата кінця', 'дата і час закінчення', '_EventEndDate' ],
			'events_manager_all_day'            => [ 'all day', 'all-day', 'all day event', 'весь день', 'цілий день', '_EventAllDay' ],
			'events_manager_timezone'           => [ 'timezone', 'time zone', 'event timezone', 'часовой пояс', 'часовий пояс', '_EventTimezone' ],
			'events_manager_location'           => [ 'location', 'location name', 'venue', 'venue name', 'place', 'место', 'место проведения', 'площадка', 'місце', 'місце проведення', 'майданчик', '_EventVenueID', 'event venue name' ],
			'events_manager_location_address'   => [ 'address', 'location address', 'venue address', 'street', 'адрес', 'адреса', 'event_venue_address', '_VenueAddress', 'event venue address' ],
			'events_manager_location_town'      => [ 'city', 'town', 'location city', 'venue city', 'город', 'місто', 'event_venue_city', '_VenueCity', 'event venue city' ],
			'events_manager_location_state'     => [ 'state', 'province', 'location state', 'venue state', 'event_venue_state', '_VenueStateProvince', '_VenueState', '_VenueProvince', 'event venue state/province' ],
			'events_manager_location_postcode'  => [ 'zip', 'zip code', 'postcode', 'postal code', 'индекс', 'індекс', 'event_venue_zip', '_VenueZip', 'event venue zip' ],
			'events_manager_location_region'    => [ 'region', 'регион', 'регіон' ],
			'events_manager_location_country'   => [ 'country', 'location country', 'venue country', 'страна', 'країна', 'event_venue_country', '_VenueCountry', 'event venue country' ],
			'events_manager_location_latitude'  => [ 'lat', 'latitude', 'широта' ],
			'events_manager_location_longitude' => [ 'lng', 'lon', 'long', 'longitude', 'долгота', 'довгота' ],
			'events_manager_url'                => [ 'event url', 'event link', 'online link', 'ссылка', 'посилання', '_EventURL', 'event website' ],
			'events_manager_categories'         => [ 'event categories', 'event category', 'категория', 'категории', 'категорія', 'категорії' ],
			'events_manager_tags'               => [ 'event tags', 'метки', 'теги', 'мітки' ],
			'events_manager_organizers'         => [ 'organizer', 'organizers', 'organiser', 'организатор', 'організатор', '_EventOrganizerID', 'event organizer name' ],
			'events_manager_tickets'            => [ 'tickets', 'билеты', 'квитки' ],
			'events_manager_organizer_email'    => [ 'event_organizer_email', '_OrganizerEmail', 'event organizer email' ],
			'events_manager_organizer_phone'    => [ 'event_organizer_phone', '_OrganizerPhone', 'event organizer phone' ],
			'events_manager_organizer_website'  => [ 'event_organizer_website', '_OrganizerWebsite', 'event organizer website' ],
		];
	}

	/**
	 * Columns of a job list from HR or another job board, for WP Job Manager listings (see
	 * WP_Job_Manager_Fields). A column takes the field only when WP Job Manager is active and the
	 * import is of job listings (the field exists on the import screen).
	 *
	 * @return array<string, string[]>
	 */
	public static function wp_job_manager_headers() {
		return [
			'wp_job_manager_location'        => [ 'location', 'job location', 'city', 'town', 'place', 'office', '_job_location', 'город', 'место работы', 'локация', 'місто', 'місце роботи', 'локація' ],
			'wp_job_manager_remote'          => [ 'remote', 'remote position', 'remote job', 'remote work', 'work from home', '_remote_position', 'удалённо', 'удаленно', 'удалённая работа', 'удаленная работа', 'віддалено', 'віддалена робота' ],
			'wp_job_manager_application'     => [ 'apply', 'application', 'application email', 'application url', 'apply email', 'apply url', 'apply to', 'how to apply', 'contact email', '_application', 'отклик', 'куда откликаться', 'почта для откликов', 'відгук', 'куди відгукуватися', 'пошта для відгуків' ],
			'wp_job_manager_company_name'    => [ 'company', 'company name', 'employer', 'organization', 'organisation', '_company_name', 'компания', 'работодатель', 'компанія', 'роботодавець' ],
			'wp_job_manager_company_website' => [ 'company website', 'company url', 'website', '_company_website', 'сайт компании', 'сайт компанії' ],
			'wp_job_manager_company_tagline' => [ 'company tagline', 'tagline', '_company_tagline' ],
			'wp_job_manager_salary'          => [ 'salary', 'pay', 'wage', 'compensation', 'pay rate', '_job_salary', 'зарплата', 'оплата', 'заработная плата', 'заробітна плата' ],
			'wp_job_manager_salary_currency' => [ 'currency', 'salary currency', '_job_salary_currency', 'валюта' ],
			'wp_job_manager_salary_unit'     => [ 'salary unit', 'pay period', 'per', '_job_salary_unit', 'период оплаты', 'період оплати' ],
			'wp_job_manager_expires'         => [ 'expires', 'expiry', 'expiry date', 'expiration', 'expiration date', 'closing date', 'deadline', 'valid until', 'apply by', '_job_expires', 'действует до', 'срок', 'актуально до', 'діє до', 'термін', 'актуально до' ],
			'wp_job_manager_filled'          => [ 'filled', 'position filled', 'closed', '_filled', 'закрыта', 'вакансия закрыта', 'закрита', 'вакансія закрита' ],
			'wp_job_manager_featured'        => [ 'featured', 'featured listing', '_featured', 'в топе', 'закреплена', 'у топі', 'закріплена' ],
			'wp_job_manager_job_type'        => [ 'job type', 'type', 'employment type', 'contract type', 'тип занятости', 'тип работы', 'занятость', 'тип зайнятості', 'тип роботи', 'зайнятість' ],
			'wp_job_manager_categories'      => [ 'job category', 'job categories', 'category', 'categories', 'department', 'категория', 'категории', 'отдел', 'категорія', 'категорії', 'відділ' ],
		];
	}

	/**
	 * Names of the job title column in job lists: the title of a job listing (and of any post).
	 *
	 * @return array<string, string[]>
	 */
	private static function job_title_headers() {
		return [
			'post_title' => [ 'job title', 'vacancy', 'вакансия', 'должность', 'вакансія', 'посада' ],
		];
	}

	/**
	 * Columns of All in One SEO, SEOPress and The SEO Framework (see Seo_Plugin_Fields) named by the
	 * post meta keys these plugins use, as other export tools write them. A column takes the field
	 * only when the plugin is active (the field exists on the import screen).
	 *
	 * @return array<string, string[]>
	 */
	public static function seo_plugin_headers() {
		return [
			'aioseo_title'                 => [ '_aioseo_title' ],
			'aioseo_description'           => [ '_aioseo_description' ],
			'aioseo_og_title'              => [ '_aioseo_og_title' ],
			'aioseo_og_description'        => [ '_aioseo_og_description' ],
			'aioseo_twitter_title'         => [ '_aioseo_twitter_title' ],
			'aioseo_twitter_description'   => [ '_aioseo_twitter_description' ],
			'aioseo_keyphrase'             => [ '_aioseo_focus_keyword' ],
			'seopress_title'               => [ '_seopress_titles_title' ],
			'seopress_description'         => [ '_seopress_titles_desc' ],
			'seopress_canonical'           => [ '_seopress_robots_canonical' ],
			'seopress_noindex'             => [ '_seopress_robots_index' ],
			'seopress_nofollow'            => [ '_seopress_robots_follow' ],
			'seopress_og_title'            => [ '_seopress_social_fb_title' ],
			'seopress_og_description'      => [ '_seopress_social_fb_desc' ],
			'seopress_og_image'            => [ '_seopress_social_fb_img' ],
			'seopress_twitter_title'       => [ '_seopress_social_twitter_title' ],
			'seopress_twitter_description' => [ '_seopress_social_twitter_desc' ],
			'seopress_twitter_image'       => [ '_seopress_social_twitter_img' ],
			'seopress_keyphrase'           => [ '_seopress_analysis_target_kw' ],
			'tsf_title'                    => [ '_genesis_title' ],
			'tsf_description'              => [ '_genesis_description' ],
			'tsf_canonical'                => [ '_genesis_canonical_uri' ],
			'tsf_og_title'                 => [ '_open_graph_title' ],
			'tsf_og_description'           => [ '_open_graph_description' ],
			'tsf_twitter_title'            => [ '_twitter_title' ],
			'tsf_twitter_description'      => [ '_twitter_description' ],
			'tsf_social_image'             => [ '_social_image_url' ],
		];
	}

	/**
	 * WooCommerce product export headers (its own CSV exporter, and the Google Merchant feed
	 * after the "g:" prefix): used for the product content type only, where "Description"
	 * is the product text and not, as in an RSS feed, a summary.
	 *
	 * @return array<string, string[]>
	 */
	public static function product_headers() {
		$headers = [
			'post_content'                       => [ 'description' ],
			'post_excerpt'                       => [ 'short description' ],
			// WebToffee: featured and catalog visibility as product_visibility terms ("featured|exclude-from-search").
			'featured'                           => [ 'is featured?', 'featured', 'tax:product_visibility', 'product_visibility' ],
			'visibility'                         => [ 'visibility in catalog', 'catalog visibility' ],
			'backorders'                         => [ 'backorders allowed?', 'allow backorders' ],
			'sale_price'                         => [ 'sale price' ],
			'regular_price'                      => [ 'regular price' ],
			'tax_class'                          => [ 'tax class' ],
			'shipping_class'                     => [ 'shipping class', 'product shipping classes', 'tax:product_shipping_class' ],
			// Product meta keys as WP All Export writes custom fields.
			'average_rating'                     => [ '_wc_average_rating' ],
			'review_count'                       => [ '_wc_review_count' ],
			'cogs_value'                         => [ '_cogs_total_value' ],
			// Yoast SEO columns of Store Exporter (the fields exist while Yoast SEO is active): the admin names
			// the fields yoast_wpseo_*, WP-CLI and import-prepare _yoast_wpseo_*.
			'_yoast_wpseo_title'                 => [ 'wordpress seo - seo title' ],
			'yoast_wpseo_title'                  => [ 'wordpress seo - seo title' ],
			'_yoast_wpseo_metadesc'              => [ 'wordpress seo - meta description' ],
			'yoast_wpseo_metadesc'               => [ 'wordpress seo - meta description' ],
			'_yoast_wpseo_focuskw'               => [ 'wordpress seo - focus keyword' ],
			'yoast_wpseo_focuskw'                => [ 'wordpress seo - focus keyword' ],
			'_yoast_wpseo_canonical'             => [ 'wordpress seo - canonical url' ],
			'yoast_wpseo_canonical'              => [ 'wordpress seo - canonical url' ],
			'_yoast_wpseo_opengraph-title'       => [ 'wordpress seo - facebook title' ],
			'yoast_wpseo_opengraph-title'        => [ 'wordpress seo - facebook title' ],
			'_yoast_wpseo_opengraph-description' => [ 'wordpress seo - facebook description' ],
			'yoast_wpseo_opengraph-description'  => [ 'wordpress seo - facebook description' ],
			'_yoast_wpseo_opengraph-image'       => [ 'wordpress seo - facebook image' ],
			'yoast_wpseo_opengraph-image'        => [ 'wordpress seo - facebook image' ],
			'_yoast_wpseo_twitter-title'         => [ 'wordpress seo - twitter title' ],
			'yoast_wpseo_twitter-title'          => [ 'wordpress seo - twitter title' ],
			'_yoast_wpseo_twitter-description'   => [ 'wordpress seo - twitter description' ],
			'yoast_wpseo_twitter-description'    => [ 'wordpress seo - twitter description' ],
			'_yoast_wpseo_twitter-image'         => [ 'wordpress seo - twitter image' ],
			'yoast_wpseo_twitter-image'          => [ 'wordpress seo - twitter image' ],
		];
		return self::merge_names( $headers, self::local_product_headers() );
	}

	/**
	 * Product review headers of other stores and review apps (content type woo_review).
	 *
	 * @return array<string, string[]>
	 */
	public static function review_headers() {
		return [
			'source_comment_id'    => [ 'review id', 'review_id', 'id', 'source review id' ],
			'product_sku'          => [ 'product sku', 'sku', 'variant sku' ],
			'product_slug'         => [ 'product handle', 'product_handle', 'handle', 'product slug', 'slug' ],
			'product_title'        => [ 'product name', 'product title', 'product', 'товар' ],
			'product_id'           => [ 'product id', 'product_id', 'assigned_posts', 'assigned posts' ],
			'comment_author'       => [ 'reviewer name', 'reviewer', 'author', 'author name', 'name', 'customer name', 'display name', 'reviewer_name', 'reviewer display name', 'автор', 'имя', "ім'я" ],
			'comment_author_email' => [ 'reviewer email', 'reviewer_email', 'email', 'author email', 'customer email' ],
			'review_title'         => [ 'title', 'review title', 'review_title', 'review headline', 'headline', 'subject', 'заголовок', 'заголовок отзыва', 'заголовок відгуку' ],
			'comment_content'      => [ 'review', 'review text', 'review body', 'review content', 'body', 'content', 'comment', 'comment content', 'message', 'отзыв', 'комментарий', 'текст', 'відгук', 'коментар' ],
			'comment_date'         => [ 'review date', 'review_date', 'review creation date', 'date', 'created at', 'created_at', 'submitted at', 'date created', 'comment date', 'comment created at', 'дата' ],
			'rating'               => [ 'rating', 'stars', 'score', 'star rating', 'review score', 'оценка', 'рейтинг', 'оцінка' ],
			'verified'             => [ 'verified', 'is_verified', 'is verified', 'verified buyer', 'verified purchase', 'verified_purchase', 'verified owner' ],
			'comment_approved'     => [ 'status', 'approved', 'is_approved', 'is approved', 'published', 'review status', 'статус' ],
			'comment_parent'       => [ 'reply to', 'parent', 'parent id', 'parent review id', 'in reply to', 'source_comment_parent_id' ],
			'comment_author_IP'    => [ 'ip', 'ip address', 'ip_address' ],
			// Review apps keep the shop's answer in the row of the review (Loox: reply, replied_at; Yotpo: Comment
			// Content, Comment Date, Comment Public). The "comment" names go to the review first: a file without
			// another text column means the review by them.
			'reply_content'        => [ 'reply', 'store reply', 'shop reply', 'reply text', 'reply content', 'merchant reply', 'owner reply', 'reply_content', 'response', 'owner response', 'store response', 'comment content', 'ответ', 'ответ магазина', 'відповідь', 'відповідь магазину' ],
			'reply_date'           => [ 'replied_at', 'replied at', 'reply date', 'reply_date', 'comment date', 'comment created at', 'дата ответа', 'дата відповіді' ],
			'reply_author'         => [ 'reply author', 'reply_author', 'replied by' ],
			'reply_approved'       => [ 'comment public', 'reply public', 'reply status' ],
		];
	}

	/**
	 * Blog comment headers (content type comment): the review headers that are not about
	 * products, plus the comment and post columns of comment services.
	 *
	 * @return array<string, string[]>
	 */
	public static function comment_headers() {
		$out = [];
		foreach ( self::review_headers() as $target => $names ) {
			if ( 0 !== strpos( $target, 'product_' ) && 0 !== strpos( $target, 'reply_' ) && ! in_array( $target, [ 'rating', 'verified', 'source_comment_id', 'review_title' ], true ) ) {
				$out[ $target ] = $names;
			}
		}
		return array_merge(
			$out,
			[
				'source_comment_id'        => [ 'comment id', 'comment_id', 'id', 'source comment id' ],
				'source_comment_parent_id' => [ 'parent', 'parent id', 'parent comment id', 'reply to', 'in reply to' ],
				'post_slug'                => [ 'post slug', 'slug', 'post name' ],
				'post_title'               => [ 'post title', 'post' ],
				'post_permalink'           => [ 'post url', 'post link', 'permalink', 'url of post' ],
				'comment_author_url'       => [ 'website', 'author url', 'url' ],
			]
		);
	}

	/**
	 * Everything Auto Map in the admin needs (localized as rslIeData.headerAliases).
	 *
	 * @return array
	 */
	public static function for_js() {
		return [
			'headers'       => self::headers(),
			'product'       => self::product_headers(),
			'review'        => self::review_headers(),
			'comment'       => self::comment_headers(),
			'weak'          => self::WEAK,
			'generic'       => self::GENERIC,
			'prefixPattern' => self::PREFIX_PATTERN,
			// SEO columns of a plugin that is not active go to the fields of the active one (Seo_Convert).
			'seo'           => Seo_Convert::for_js(),
		];
	}

	/**
	 * Comparable form of a column name: no BOM, no outer spaces, lower case, one apostrophe.
	 *
	 * @param mixed $header Column name.
	 * @return string
	 */
	public static function normalize( $header ) {
		$header = preg_replace( '/^\x{FEFF}/u', '', (string) $header );
		$header = Text_Match::lower( trim( (string) $header ) );
		// Ukrainian names are typed with ', ’ or ʼ; compare them as one.
		return str_replace( [ "\u{2019}", "\u{02BC}", "\u{2018}", '`' ], "'", $header );
	}

	/**
	 * The column name without its record prefix ("g:price" => "price").
	 *
	 * @param string $normalized Normalized column name.
	 * @return string
	 */
	public static function strip_prefix( $normalized ) {
		return (string) preg_replace( '/' . self::PREFIX_PATTERN . '/', '', $normalized );
	}

	/**
	 * Fields named by a numbered or unit column: "Attribute 1 value(s)", "Download 2 URL",
	 * "Weight (kg)".
	 *
	 * @param string $normalized Normalized column name.
	 * @return string Field, or ''.
	 */
	public static function pattern_target( $normalized ) {
		if ( preg_match( '/^attribute (\d+) (name|value\(s\)|visible|global)$/', $normalized, $m ) ) {
			return 'attribute_' . $m[1] . '_' . ( 'value(s)' === $m[2] ? 'values' : $m[2] );
		}
		// Our own "One row per variation" export: option1_name / option1_value.
		if ( preg_match( '/^option(\d+)_(name|value)$/', $normalized, $m ) ) {
			return 'attribute_' . $m[1] . '_' . ( 'value' === $m[2] ? 'values' : 'name' );
		}
		if ( preg_match( '/^download (\d+) (name|url)$/', $normalized, $m ) ) {
			return 'download_' . $m[1] . '_' . $m[2];
		}
		if ( preg_match( '/^(weight|length|width|height) \([a-z]+\)$/', $normalized, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Lowercase alias => ordered target fields for one content type.
	 *
	 * @param string   $type    Import content type.
	 * @param string[] $columns Normalized column names of the file.
	 * @return array<string, string[]>
	 */
	public static function lookup( $type, array $columns = [] ) {
		$tables = [];
		if ( 'woo_review' === $type ) {
			$tables[] = self::review_headers();
		} elseif ( 'comment' === $type ) {
			$tables[] = self::comment_headers();
		}
		if ( in_array( $type, [ 'post', 'page' ], true ) && self::is_feed( $columns ) ) {
			// RSS: pubDate is the publish date; description is a summary when the feed also has
			// the full text in content:encoded, otherwise it is the text itself.
			$tables[] = [
				'post_date'                                                         => [ 'pubdate' ],
				in_array( 'content:encoded', $columns, true ) ? 'post_excerpt' : 'post_content' => [ 'description' ],
			];
		}
		if ( 'woo_product' === $type ) {
			$tables[] = self::product_headers();
		}
		$tables[] = self::headers();
		$lookup   = [];
		foreach ( $tables as $table ) {
			foreach ( $table as $target => $names ) {
				foreach ( $names as $name ) {
					$key = self::normalize( $name );
					if ( ! in_array( $target, $lookup[ $key ] ?? [], true ) ) {
						$lookup[ $key ][] = $target;
					}
				}
			}
		}
		return $lookup;
	}

	/**
	 * Whether the columns are those of an RSS feed (not a WordPress export).
	 *
	 * @param string[] $columns Normalized column names.
	 * @return bool
	 */
	public static function is_feed( array $columns ) {
		return in_array( 'pubdate', $columns, true ) && ( in_array( 'link', $columns, true ) || in_array( 'guid', $columns, true ) ) && ! in_array( 'wp:post_type', $columns, true );
	}

	/**
	 * Columns of a WordPress REST API response that belong to the other site (IDs, links):
	 * mapped automatically they updated unrelated posts by ID or set wrong terms.
	 *
	 * @param string[] $columns Normalized column names.
	 * @return string[] Normalized names to leave unmapped.
	 */
	public static function rest_skip( array $columns ) {
		// Site Reviews export: is_verified is the verified mark; verified, verified_on (its paid
		// verification add-on, empty without it) and score are not mapped.
		if ( in_array( 'is_verified', $columns, true ) && in_array( 'assigned_posts', $columns, true ) ) {
			return array_values( array_intersect( $columns, [ 'verified', 'verified_on', 'verified_requested', 'score' ] ) );
		}
		if ( ! in_array( 'title.rendered', $columns, true ) ) {
			return [];
		}
		$skip = [ 'id', 'link', 'guid', 'guid.rendered', 'author', 'featured_media', 'categories', 'tags', 'template', 'meta', 'parent' ];
		return array_values(
			array_filter(
				$columns,
				static function ( $column ) use ( $skip ) {
					return in_array( $column, $skip, true ) || 0 === strpos( $column, '_links' ) || 0 === strpos( $column, 'meta.' );
				}
			)
		);
	}

	/**
	 * First preview row of a file-preview result, by column index.
	 *
	 * @param array $file File preview (headers, preview).
	 * @return array
	 */
	public static function sample_row( array $file ) {
		$row = (array) ( $file['preview'][0] ?? [] );
		$out = [];
		foreach ( array_values( (array) ( $file['headers'] ?? [] ) ) as $index => $header ) {
			if ( array_key_exists( $index, $row ) ) {
				$out[ $index ] = $row[ $index ];
			} elseif ( array_key_exists( (string) $header, $row ) ) {
				$out[ $index ] = $row[ (string) $header ];
			}
		}
		return $out;
	}

	/**
	 * Suggest a field for every column that the exact name pass left over.
	 *
	 * Order (the same as Auto Map in the admin): synonyms of the content type, general
	 * synonyms, numbered/unit columns, then the column name written as a field name
	 * ("Tax class" => tax_class). Weak synonyms ("Permalink") go last. One column per field.
	 *
	 * @param string[] $headers Column names, by column index.
	 * @param string[] $fields  Import fields of the content type.
	 * @param string   $type    Import content type.
	 * @param array    $taken   Field => true for fields already mapped; column index => true under key "#<index>" for columns already used.
	 * @param array    $sample  First data row, by column index (optional): a date in "Published" means the publish date, a JSON object fills no single field.
	 * @param array    $fallback Target => replacement field when the target does not exist (posts: product_cat => taxonomy_category).
	 * @return array<int, string> Column index => field.
	 */
	public static function suggest( array $headers, array $fields, $type, array $taken = [], array $sample = [], array $fallback = [] ) {
		$columns   = [];
		foreach ( $headers as $index => $header ) {
			$columns[ $index ] = self::normalize( $header );
		}
		$by_name = [];
		foreach ( $fields as $field ) {
			$by_name[ self::normalize( $field ) ] = (string) $field;
		}
		$lookup = self::lookup( (string) $type, array_values( $columns ) );
		$skip   = self::rest_skip( array_values( $columns ) );
		$out    = [];
		$pick   = static function ( $targets ) use ( &$taken, $by_name, $fallback ) {
			foreach ( $targets as $target ) {
				$field = $by_name[ self::normalize( $target ) ] ?? ( isset( $fallback[ $target ] ) ? $fallback[ $target ] : '' );
				// Terms have one image field: "Featured Image" columns go there.
				if ( '' === $field && 'featured_image_url' === $target ) {
					$field = $by_name['image_url'] ?? '';
				}
				if ( '' !== $field && empty( $taken[ $field ] ) ) {
					return $field;
				}
			}
			return '';
		};
		foreach ( [ false, true ] as $weak_pass ) {
			foreach ( $columns as $index => $column ) {
				if ( '' === $column || ! empty( $taken[ '#' . $index ] ) || isset( $out[ $index ] ) || in_array( $column, $skip, true ) ) {
					continue;
				}
				// A JSON object column ("title" of the REST API, "attributes" of Strapi) has its values in
				// the "title.rendered" columns: leave the field to them.
				$raw    = $sample[ $index ] ?? '';
				$object = is_array( $raw ) && $raw && array_keys( $raw ) !== range( 0, count( $raw ) - 1 );
				$value  = is_scalar( $raw ) ? trim( (string) $raw ) : '';
				if ( $object || 0 === strpos( $value, '{' ) || ( false === strpos( $column, '.' ) && preg_grep( '/^' . preg_quote( $column, '/' ) . '\./', $columns ) ) ) {
					continue;
				}
				$stripped = self::strip_prefix( $column );
				$is_weak  = in_array( $column, self::WEAK, true ) || in_array( $stripped, self::WEAK, true );
				if ( $is_weak !== $weak_pass ) {
					continue;
				}
				// SEO columns of a plugin that is not active: the fields of the active SEO plugin.
				$targets = array_merge( Seo_Convert::suggest_fields( $column, array_values( $columns ) ), $lookup[ $column ] ?? [] );
				if ( $stripped !== $column ) {
					// "g:sale_price", "attributes.slug": the name without the prefix, as a field or a synonym.
					$targets = array_merge( $targets, [ $stripped ], $lookup[ $stripped ] ?? [] );
				}
				$pattern = self::pattern_target( $stripped );
				if ( '' !== $pattern ) {
					$targets[] = $pattern;
				}
				// "Published" is a yes/no status in shop exports but a date in many feeds.
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ) ) {
					$targets = array_map(
						static function ( $target ) {
							return 'post_status' === $target ? 'post_date' : $target;
						},
						$targets
					);
				}
				// The column name written as a field name: "Tax class" => tax_class, "Comment Status" => comment_status.
				// post_type is not offered: the content type of the import decides it.
				// Letters of any alphabet stay: "id_магазина" is not "id".
				$snake = trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '_', $stripped ), '_' );
				if ( 'post_type' !== $snake ) {
					$targets[] = $snake;
				}
				$field     = $pick( $targets );
				if ( '' === $field ) {
					// SEO column and no SEO plugin: a custom field with the same key (Seo_Convert::meta_target).
					$seo_meta = Seo_Convert::meta_target( $column );
					$field    = '' !== $seo_meta && empty( $taken[ $seo_meta ] ) ? $seo_meta : '';
				}
				if ( '' === $field ) {
					continue;
				}
				$out[ $index ]   = $field;
				$taken[ $field ] = true;
			}
		}
		ksort( $out );
		return $out;
	}
}
