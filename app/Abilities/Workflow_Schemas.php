<?php
/**
 * Reviewed file import/export contracts, separate from transport adapters.
 *
 * @package RockStarLab\ImportExport\Abilities
 */

namespace RockStarLab\ImportExport\Abilities;

defined( 'ABSPATH' ) || exit;

/** Closed configuration objects; arbitrary keys occur only in content and field maps. */
class Workflow_Schemas {
	/**
	 * Build a closed object with explicit required fields.
	 *
	 * @param array $properties Properties.
	 * @param array $required Required property names.
	 * @return array
	 */
	public static function object( array $properties, array $required = [] ) {
		return [
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		];
	}
	/**
	 * Bounded list.
	 *
	 * @param array $items Item schema.
	 * @param int   $max Maximum length.
	 * @return array
	 */
	public static function items( array $items, $max = 1000 ) {
		return [
			'type'     => 'array',
			'items'    => $items,
			'maxItems' => $max,
		];
	}
	/**
	 * String or enumerated string.
	 *
	 * @param array $values Optional values.
	 * @return array
	 */
	public static function string( array $values = [] ) {
		return $values ? [
			'type' => 'string',
			'enum' => $values,
		] : [ 'type' => 'string' ];
	}
	/**
	 * Bounded integer.
	 *
	 * @param int $min Minimum.
	 * @param int $max Maximum.
	 * @return array
	 */
	public static function integer( $min = 0, $max = PHP_INT_MAX ) {
		return [
			'type'    => 'integer',
			'minimum' => $min,
			'maximum' => $max,
		];
	}
	/**
	 * JSON content value; preserves nested ACF/meta data.
	 *
	 * @return array
	 */
	public static function value() {
		return [ 'type' => [ 'string', 'number', 'integer', 'boolean', 'object', 'array', 'null' ] ];
	}
	/**
	 * Opaque file identity.
	 *
	 * @return array
	 */
	public static function file_id() {
		return [
			'type'    => 'string',
			'pattern' => '^file_[a-f0-9]{32}$',
		];
	}
	/**
	 * Durable client request identity.
	 *
	 * @return array
	 */
	public static function request_id() {
		return [
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 128,
			'pattern'   => '^[A-Za-z0-9][A-Za-z0-9._:-]*$',
		];
	}
	/**
	 * Parser choices, with no caller-supplied path.
	 *
	 * @return array
	 */
	public static function parser() {
		return self::object(
			[
				'delimiter'  => [
					'type'      => 'string',
					'minLength' => 1,
					'maxLength' => 1,
				],
				'has_header' => [ 'type' => 'boolean' ],
				'encoding'   => [
					'type' => 'string',
					'enum' => [ 'auto', 'UTF-8', 'UTF-16LE', 'UTF-16BE', 'Windows-1250', 'Windows-1251', 'Windows-1252', 'ISO-8859-1', 'ISO-8859-2', 'ISO-8859-15' ],
				],
				'sheet'      => [
					'type'        => 'string',
					'maxLength'   => 200,
					'description' => 'XLSX: name or 1-based number of the sheet to import. Empty: the first sheet with data. upload-complete and file-preview return the sheet names in "sheets".',
				],
			]
		);
	}
	/**
	 * Import mapping, including transformations owned by Pro.
	 *
	 * @return array
	 */
	public static function mapping() {
		$entry          = self::object(
			[
				'source_field'    => [
					'type'      => 'string',
					'minLength' => 1,
				],
				'source_index'    => self::integer(),
				'target_field'    => [
					'type'      => 'string',
					'minLength' => 1,
				],
				'function_ids'    => self::items(
					[
						'type'    => [ 'integer', 'string' ],
						'pattern' => '^[A-Za-z0-9_-]+$',
					],
					100
				),
				'taxonomy_format' => self::string( [ 'name', 'slug', 'id' ] ),
			],
			[ 'target_field' ]
		);
		$entry['oneOf'] = [ [ 'required' => [ 'source_field' ] ], [ 'required' => [ 'source_index' ] ] ];
		return self::items( $entry );
	}
	/**
	 * Free importer options and documented legacy aliases.
	 *
	 * @return array
	 */
	public static function import_options() {
		$s = self::string();
		$b = [ 'type' => 'boolean' ];
		$p = array_fill_keys( [ 'duplicate_check', 'unique_field', 'post_status', 'default_status' ], $s );
		foreach ( [ 'duplicate_mode', 'duplicate_handling', 'if_exists' ] as $key ) {
			$p[ $key ] = self::string( [ 'skip', 'update', 'create', 'ignore' ] ); }
		$p['if_not_exists']        = self::string( [ 'create', 'skip' ] );
		$p['post_type']            = self::string( [ 'post', 'page' ] );
		$p['post_author']          = self::integer( 1 );
		$p['comment_status']       = self::string( [ 'open', 'closed' ] );
		$p['ping_status']          = $p['comment_status'];
		$p['default_type']         = self::string( [ 'comment', 'pingback', 'trackback' ] );
		$p['media_duplicate_mode'] = self::string( [ 'skip', 'create', 'replace', 'update' ] );
		$p                        += array_fill_keys( [ 'auto_import_media', 'featured_from_content', 'change_post_type', 'update_existing', 'import_acf', 'validate_post_exists', 'skip_missing_posts', 'create_missing_posts', 'generate_thumbnails', 'replace_links', 'has_header' ], $b );
		$p['batch_size']           = self::integer( 1, 500 );
		$p['download_timeout']     = self::integer( 1, 300 );
		$p['replace_links_rules']  = self::items(
			self::object(
				[
					'search'  => [
						'type'      => 'string',
						'minLength' => 1,
					],
					'replace' => $s,
				],
				[ 'search', 'replace' ]
			),
			100
		);
		$p['row_filters']          = self::items(
			self::object(
				[
					'field'    => [
						'type'        => 'string',
						'minLength'   => 1,
						'description' => 'Source column name (file header or parsed XML field).',
					],
					'operator' => self::string( \RockStarLab\ImportExport\Service\Import_Row_Filter::OPERATORS ),
					'value'    => $s,
				],
				[ 'field', 'operator' ]
			),
			20
		);
		$p['row_filters_match']    = self::string( [ 'all', 'any' ] );
		$p['date_order']           = self::string( [ 'auto', 'dmy', 'mdy' ] );
		$p['missing_records']      = array_merge(
			self::string( \RockStarLab\ImportExport\Service\Import_Service::MISSING_RECORDS_ACTIONS ),
			[ 'description' => 'PRO, posts, pages, custom post types and products. What to do with items that an earlier run of the same import created and the file no longer has: keep (default, nothing changes), draft, trash, out_of_stock (products: stock 0 and out of stock, variations too) or delete (permanently, needs missing_records_confirm=true). Applies to repeat runs only (job restart, schedule, trigger); the first run of an import changes nothing. Items created by hand or by another import are never changed. A repeat run (job restart, schedule, trigger) skips the action when more than half of the import\'s items would be affected. Without PRO the request fails with rsl_ie_missing_records_unavailable.' ]
		);
		$p['missing_records_confirm'] = array_merge( $b, [ 'description' => 'Required true with missing_records=delete.' ] );
		return self::object( $p );
	}
	/**
	 * Import input; request ID is mandatory only for job creation.
	 *
	 * @param bool $start Whether this is a start operation.
	 * @return array
	 */
	public static function import_input( $start = false ) {
		$p        = [
			'file_id'     => self::file_id(),
			'import_type' => self::string( [ 'post', 'page', 'comment', 'media' ] ),
			'mapping'     => self::mapping(),
			'options'     => self::import_options(),
			'delimiter'   => self::parser()['properties']['delimiter'],
			'encoding'    => self::parser()['properties']['encoding'],
		];
		$required = [ 'file_id', 'import_type', 'mapping' ];
		if ( $start ) {
			$p['request_id'] = self::request_id();
			$required[]      = 'request_id';
		} else {
			// import-validate: run the whole file as a dry run (nothing is written), or continue one.
			$p['dry_run']        = [ 'type' => 'boolean' ];
			$p['dry_run_job_id'] = self::integer( 1 );
			// Dry run as a repeat of this import job (restart, schedule, trigger): shows what missing_records would change.
			$p['repeat_of'] = array_merge( self::integer( 1 ), [ 'description' => 'With dry_run=true: run as a repeat of this import job, so missing_records shows the items it would change.' ] );
		}
		return self::object( $p, $required );
	}
	/**
	 * Canonical filters used by query builders.
	 *
	 * @return array
	 */
	public static function filters() {
		return self::items(
			self::object(
				[
					'field'     => self::string(),
					'condition' => self::string(),
					'value'     => self::value(),
					'relative'  => [ 'type' => 'boolean' ],
					'taxonomy'  => self::string(),
					'type'      => self::string(),
				],
				[ 'field', 'condition' ]
			),
			100
		);
	}
	/**
	 * Bounded nested WordPress query clauses, with explicit keys.
	 *
	 * @param string $kind meta, tax or date.
	 * @return array
	 */
	public static function query( $kind ) {
		$s    = self::string();
		$n    = self::integer();
		$keys = 'meta' === $kind ? [
			'key'     => $s,
			'value'   => self::value(),
			'compare' => $s,
			'type'    => $s,
		] : ( 'tax' === $kind ? [
			'taxonomy'         => $s,
			'field'            => $s,
			'terms'            => self::value(),
			'operator'         => $s,
			'include_children' => [ 'type' => 'boolean' ],
		] : [
			'after'     => self::value(),
			'before'    => self::value(),
			'inclusive' => [ 'type' => 'boolean' ],
			'column'    => $s,
			'compare'   => $s,
			'year'      => $n,
			'month'     => $n,
			'day'       => $n,
			'hour'      => $n,
			'minute'    => $n,
			'second'    => $n,
			'week'      => $n,
			'dayofweek' => $n,
		] );
		$leaf = self::object( $keys );
		$node = $leaf;
		for ( $depth = 0; $depth < 3; ++$depth ) {
			$node = [
				'anyOf' => [
					$leaf,
					self::items( $node, 100 ),
					[
						'type'                 => 'object',
						'properties'           => [ 'relation' => self::string( [ 'AND', 'OR' ] ) ],
						'patternProperties'    => [ '^[0-9]+$' => $node ],
						'additionalProperties' => false,
					],
				],
			];
		}
		return $node;
	}
	/**
	 * Free export options; fields and filters have canonical top-level keys.
	 *
	 * @return array
	 */
	public static function export_options() {
		$s                        = self::string();
		$ids                      = self::items( self::integer( 1 ), 10000 );
		$p                        = array_fill_keys( [ 'custom_export_file_name', 'orderby', 's', 'mime_type', 'status' ], $s );
		$p['post_type']           = self::string( [ 'post', 'page', 'attachment' ] );
		$p['type']                = self::string( [ 'comment', 'pingback', 'trackback' ] );
		// WordPress also validates strings as arrays; scalar/list branches are not exclusive.
		$p['post_status']         = [ 'anyOf' => [ $s, self::items( $s ) ] ];
		$p['author']              = [ 'anyOf' => [ self::integer( 1 ), $ids ] ];
		$p['order']               = self::string( [ 'ASC', 'DESC' ] );
		$p['selected_ids']        = $ids;
		$p['post_parent']         = self::integer();
		$p['post_id']             = self::integer( 1 );
		$p['default_category']    = self::integer();
		$p['items_per_iteration'] = self::integer( 1, 500 );
		$p['include_file']        = [ 'type' => 'boolean' ];
		$p['taxonomy']            = self::items(
			self::object(
				[
					'taxonomy'  => $s,
					'terms'     => [ 'anyOf' => [ $s, self::items( self::value() ) ] ],
					'condition' => self::string( [ 'in', 'not_in', 'and', 'or' ] ),
				],
				[ 'taxonomy', 'terms' ]
			),
			100
		);
		$p['content_types']       = self::items( $s, 100 );
		$p['form_source']         = self::string( [ 'gravityforms', 'flamingo', 'fluentform', 'ninjaforms', 'formidable', 'forminator', 'everestforms', 'givewp' ] );
		$p['form_id']             = self::integer( 1 );
		// Column names in the file (field => name) and fixed values for custom_* columns.
		foreach ( [ 'column_headers', 'custom_values' ] as $map ) {
			$p[ $map ] = [
				'type'                 => 'object',
				'additionalProperties' => [ 'type' => 'string', 'maxLength' => 500 ],
				'maxProperties'        => 200,
			];
		}
		$p['remote_destination'] = [
			'type'        => 'string',
			'pattern'     => '^(rsl-remote://[a-z0-9]{8,32}(/.*)?)?$',
			'maxLength'   => 1000,
			'description' => 'Upload the finished file to a saved FTP/FTPS/SFTP server: rsl-remote://<server id>/<folder>/ (keeps the file name) or rsl-remote://<server id>/<path/file.csv>. See rsl-ie/remote-servers.',
		];
		$p['public_feed'] = [
			'type'        => 'string',
			'pattern'     => '^[a-z0-9-]{0,60}$',
			'description' => 'Also publish the finished file at a fixed public address, overwritten by every run: uploads/rsl-ie-feeds/<name>.<ext>. For product feeds that Google, Meta, Pinterest or a price site fetch by URL. Anyone with the address can read the file.',
		];
		// PRO with an active license: send the finished export to a web address. Free refuses these options.
		$p['http_post_url']          = [
			'type'        => 'string',
			'maxLength'   => 2000,
			'description' => 'PRO: after the export finishes, send it once by HTTP POST to this address (https; http and local addresses only on local or development sites; redirects are not followed). For a warehouse, an accounting system, Zapier, Make or n8n. The file stays available for download. Error 5xx or no answer: 3 more tries after 2, 5 and 10 seconds, then the job fails with the answer; 4xx is not repeated. An export with 0 rows sends nothing.',
		];
		$p['http_post_mode']         = [
			'type'        => 'string',
			'enum'        => [ 'file', 'json' ],
			'description' => 'PRO, with http_post_url. file (default): multipart/form-data with the export file in the field "file" (up to 20 MB) and the fields job_id, type, count. json: application/json {"job_id","type","count","part","last","rows":[...]}; rows have the columns of the file; a large export goes in parts of up to 500 rows or 5 MB, part counts from 1 and last is true on the final part.',
		];
		$p['http_post_header']       = [
			'type'        => 'string',
			'pattern'     => '^[A-Za-z0-9-]{0,64}$',
			'description' => 'PRO, with http_post_url: name of a header for authorization, for example Authorization or X-Api-Key.',
		];
		$p['http_post_header_value'] = [
			'type'        => 'string',
			'maxLength'   => 4096,
			'description' => 'PRO, with http_post_header: its value, for example "Bearer <token>". Stored encrypted on the site and never returned: jobs, the Jobs Log, abilities and the settings file do not show it. A repeated run of the job reuses the stored value.',
		];
		$p['link_scope'] = [
			'type'        => 'string',
			'enum'        => [ 'external', 'internal', 'all' ],
			'description' => 'Links in Content export: external links (default), internal links or all.',
		];
		$p['post_types'] = [
			'anyOf'       => [ self::string(), self::items( self::string() ) ],
			'description' => 'Links in Content export: post types whose content is read, for example ["post","page","product"] (default: post and page).',
		];
		$p['link_source'] = [
			'type'        => 'string',
			'enum'        => [ 'links', 'images', 'all' ],
			'description' => 'Links in Content export: a tags (links, default), img tags in the content (images: src as link_url, alt as link_text, attachment_id when the file is in the Media Library) or both.',
		];
		$p['variation_rows'] = [
			'type'        => 'boolean',
			'description' => 'WooCommerce products: one row per enabled variation instead of the variable product.',
		];
		// PRO with an active license: own XML layout (format xml). Free refuses these options.
		$p['xml_structure']      = [
			'type'                 => 'object',
			'additionalProperties' => true,
			'description'          => 'PRO, format xml only, not with feed_template: own XML layout instead of <items><item>. {"root":{"name":"yml_catalog","attributes":[{"name":"date","value":"{@export.date}"}],"children":[{"name":"shop","children":[{"name":"name","value":"{@site.name}"},{"name":"categories","children":[{"name":"category","repeat":"@all_terms.product_cat","value":"{@item.name}","attributes":[{"name":"id","value":"{@item.id}"},{"name":"parentId","value":"{@item.parent}"}]}]},{"name":"offers","children":[{"records":true}]}]}]},"record":{"name":"offer","attributes":[{"name":"id","value":"{ID}"}],"children":[{"name":"price","value":"{price}"},{"name":"picture","repeat":"product_gallery","value":"{@item}"},{"name":"param","repeat":"product_attributes","value":"{@item.value}","attributes":[{"name":"name","value":"{@item.name}"}]}]}}. Element keys: name (XML name; a prefix needs xmlns:<prefix> on the root), value (text with {placeholders}) or children, attributes [{name,value}], repeat (one element per value of a list: a field, @item.<key>, @terms.<taxonomy> = terms of the record, @all_terms.<taxonomy> = every term; items of terms: id, parent, name, slug, path), separator (splits a text list, default ","), cdata (true), empty ("skip" default: an element or attribute with an empty value is left out; "keep"). {"records":true} inside the root marks where the records go (default: after the other children of the root). Placeholders: {field} or {field.key.0} (export fields of get-content-schema; JSON text and lists are read by key or position), {@item}, {@item.key}, {@index}, {@site.name|url|description|currency|language}, {@export.date|datetime|timestamp}; "{{" writes "{". Up to 5 nested levels, 300 elements, 64 KB. The structure sets the export fields (fields, column_headers and custom_values are not used; field_functions still apply). Nothing is evaluated: no expressions or code.',
		];
		$p['xml_structure_name'] = [
			'type'        => 'string',
			'maxLength'   => 100,
			'description' => 'PRO, format xml only: name of a structure saved on step 4 of the export wizard (Save structure), instead of xml_structure. It is read again at every run, so a saved job or schedule follows changes of the saved structure; if it is deleted, the run fails with an error naming it.',
		];
		foreach ( [ 'date', 'meta', 'tax' ] as $kind ) {
			$p[ $kind . '_query' ] = self::query( $kind ); }
		return self::object( $p );
	}
	/**
	 * Export request shared by count/preview/start.
	 *
	 * @param bool $start Whether a job will be created.
	 * @return array
	 */
	public static function export_input( $start = false ) {
		$b        = [ 'type' => 'boolean' ];
		$p        = [
			'export_type'     => self::string( [ 'post', 'page', 'comment', 'media', 'urls', 'links', 'form_entries' ] ),
			'format'          => self::string( [ 'csv', 'json', 'xml', 'xlsx', 'ods', 'markdown' ] ),
			'fields'          => self::items( self::string() ),
			'options'         => self::export_options(),
			'filters'         => self::filters(),
			'taxonomy'        => self::export_options()['properties']['taxonomy'],
			'custom_fields'   => self::items(
				self::object(
					[
						'name'      => self::string(),
						'value'     => self::value(),
						'condition' => self::string(),
					],
					[ 'name', 'condition' ]
				),
				100
			),
			'field_functions' => [
				'type'                 => 'object',
				'additionalProperties' => self::items(
					[
						'type'    => [ 'integer', 'string' ],
						'pattern' => '^[A-Za-z0-9_-]+$',
					],
					100
				),
			],
			'format_options'  => self::object(
				[
					// Export accepts the same separators as the Custom field in the export screen (up to 10 characters).
					'csv_delimiter'              => [
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 10,
						'pattern'   => '^[^\r\n"]+$',
					],
					'csv_include_header'         => $b,
					'csv_use_bom'                => $b,
					'spreadsheet_include_header' => $b,
					'json_pretty_print'          => $b,
					'xml_pretty_print'           => $b,
					// Markdown export: file layout for Hugo (content/posts/) or Jekyll (_posts/).
					'markdown_flavor'            => self::string( [ 'hugo', 'jekyll' ] ),
				]
			),
		];
		$required = [ 'export_type' ];
		if ( $start ) {
			$p['request_id']          = self::request_id();
			$required[]               = 'request_id';
			$required[]               = 'options';
			$p['options']['required'] = [ 'custom_export_file_name' ]; }
		return self::object( $p, $required );
	}
	/**
	 * Shared safe job snapshot.
	 *
	 * @return array
	 */
	public static function job() {
		$p                    = array_fill_keys( [ 'job_id', 'processed', 'total', 'success', 'failed', 'skipped', 'retries', 'poll_after_seconds' ], self::integer() );
		$p                   += array_fill_keys( [ 'operation', 'content_type', 'job_name' ], self::string() );
		$p['status']          = self::string( [ 'pending', 'processing', 'paused', 'completed', 'failed', 'cancelled' ] );
		$p['progress']        = [ 'type' => 'number' ];
		$p['allowed_actions'] = self::items( self::string() );
		$required             = array_keys( $p );
		$p['is_favorite']     = [ 'type' => 'boolean' ];
		// Login of the account that started the job.
		$p['user']            = self::string();
		$p['created']         = self::integer();
		$p['updated']         = self::integer();
		$p['preparation']     = self::object(
			[
				'format'        => self::string( [ 'csv', 'json', 'xml', 'xlsx', 'ods', 'markdown' ] ),
				'phase'         => self::string( [ 'indexing', 'preparing', 'ready' ] ),
				'prepared_rows' => self::integer(),
				'indexed_rows'  => self::integer(),
			],
			[ 'format', 'phase', 'prepared_rows' ]
		);
		// Exports sent to a saved FTP/FTPS/SFTP server.
		$p['remote_upload'] = self::object(
			[
				'status' => self::string( [ 'uploaded', 'failed' ] ),
				'server' => self::string(),
				'path'   => self::string(),
				'size'   => self::integer(),
				'error'  => self::string(),
			],
			[ 'status' ]
		);
		// Exports sent to an add-on destination (PRO: HTTP POST to a web address).
		$p['destinations'] = self::items(
			self::object(
				[
					'destination' => self::string(),
					'status'      => self::string( [ 'sent', 'failed', 'skipped' ] ),
					'code'        => self::integer(),
					'message'     => self::string(),
				],
				[ 'destination', 'status' ]
			),
			10
		);
		return self::object( $p, $required );
	}
	/**
	 * Queued job response.
	 *
	 * @return array
	 */
	public static function started() {
		return self::object(
			[
				'job_id'             => self::integer( 1 ),
				'status'             => self::string(),
				'deduplicated'       => [ 'type' => 'boolean' ],
				'poll_after_seconds' => self::integer(),
				'scheduling_warning' => self::string(),
			],
			[ 'job_id', 'status', 'deduplicated', 'poll_after_seconds' ]
		);
	}
	/**
	 * File metadata and optional parser preview.
	 *
	 * @return array
	 */
	public static function file() {
		$p                   = array_fill_keys( [ 'file_id', 'file_name', 'format', 'purpose', 'status', 'download_url', 'browser_download_url', 'chunk_url', 'detected_delimiter' ], self::string() );
		$p                  += array_fill_keys( [ 'file_size', 'expected_bytes', 'total_chunks', 'received_chunks', 'total_rows', 'columns', 'chunk_index', 'assembled_chunks', 'assembled_bytes' ], self::integer() );
		$p['headers']        = self::items( self::value() );
		$p['preview']        = self::items( self::value(), 5 );
		$p['parser_options'] = self::parser();
		// XLSX: every sheet name, and the sheet that the preview and the import read.
		$p['sheets'] = self::items( self::string() );
		$p['sheet']  = self::string();
		// Set when the upload was rewritten into native rows (Shopify exports, JSON records found deeper in the file).
		$p['converted_from'] = self::string();
		$p['records_path']   = self::string();
		// Images from the ZIP named in the data file and added to the Media Library.
		$p['zip_media']      = self::integer();
		// CSV rows whose cell count differs from the header (first row numbers, total, header width).
		$p['column_mismatch'] = self::object(
			[
				'count'   => self::integer(),
				'rows'    => self::items( self::integer(), 5 ),
				'columns' => self::integer(),
			]
		);
		$p['conversion']     = [
			'type'                 => 'object',
			'additionalProperties' => self::integer(),
		];
		return self::object( $p, [ 'file_id', 'status' ] );
	}
}
