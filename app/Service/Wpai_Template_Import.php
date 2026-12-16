<?php
/**
 * Turn a WP All Import template file into mapping templates of this plugin.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the file WP All Import writes with "Settings > Templates > Export selected".
 *
 * The file is JSON: a list of template rows {id, name, options, ...}; options is a PHP
 * serialized array of the import wizard settings (or an array). It is read with
 * allowed_classes => false and a template whose options hold any object is refused, so
 * no code of the file ever runs. Field values of WP All Import are XPath expressions:
 * a field that reads one column ({title[1]}, {@id}, {details[1]/price[1]}) becomes a
 * mapping entry; any other expression (several columns, text around a column, XPath
 * conditions, [IF], PHP functions [my_func(...)]) is never executed or copied into
 * code: it is listed as "set up by hand" with the original expression.
 */
class Wpai_Template_Import {
	/** Largest file accepted, bytes. */
	const MAX_BYTES = 20971520;

	/** Separators our importers split taxonomy cells by. */
	const TERM_SEPARATORS = [ ',', '|' ];

	/**
	 * Read a file and create the templates.
	 *
	 * @param string $raw File content.
	 * @return array|\WP_Error Summary.
	 */
	public function import( $raw ) {
		$rows = $this->parse( $raw );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$service  = new Mapping_Template_Service();
		$existing = count( $service->listing() );
		$created  = [];
		$skipped  = [];
		$fields   = 0;
		$limit    = false;
		foreach ( $rows as $row ) {
			if ( isset( $row['error'] ) ) {
				$skipped[] = [
					'name'   => $row['name'],
					'reason' => $row['error'],
				];
				continue;
			}
			$converted = $this->convert( $row['name'], $row['options'] );
			if ( isset( $converted['error'] ) ) {
				$skipped[] = [
					'name'   => $row['name'],
					'reason' => $converted['error'],
				];
				continue;
			}
			if ( $existing >= Mapping_Template_Service::MAX_TEMPLATES ) {
				$limit     = true;
				$skipped[] = [
					'name'   => $row['name'],
					'reason' => __( 'Not created: the limit of saved mapping templates is reached.', 'import-export-by-rockstarlab' ),
				];
				continue;
			}
			$saved = $service->save(
				[
					'name'        => $this->free_name( $service, $converted['name'], $converted['import_type'] ),
					'import_type' => $converted['import_type'],
					'mapping'     => $converted['mapping'],
					'options'     => $converted['options'],
					'parser'      => $converted['parser'],
					'manual'      => $converted['manual'],
					'source'      => 'wpai',
				]
			);
			if ( is_wp_error( $saved ) ) {
				if ( 'rsl_ie_template_limit' === $saved->get_error_code() ) {
					$limit = true;
				}
				$skipped[] = [
					'name'   => $row['name'],
					'reason' => $saved->get_error_message(),
				];
				continue;
			}
			++$existing;
			$fields   += count( $saved['mapping'] );
			$created[] = [
				'template_id'   => $saved['template_id'],
				'name'          => $saved['name'],
				'original_name' => $row['name'],
				'import_type'   => $saved['import_type'],
				'mapped'        => array_map(
					static function ( $entry ) {
						return [
							'source_field' => $entry['source_field'],
							'target_field' => $entry['target_field'],
						];
					},
					$saved['mapping']
				),
				'manual'        => $saved['manual'] ?? [],
				'notes'         => $converted['notes'],
			];
		}
		return [
			'templates_in_file' => count( $rows ),
			'created'           => $created,
			'skipped'           => $skipped,
			'fields_mapped'     => $fields,
			'limit_reached'     => $limit,
			'schedules_url'     => admin_url( 'admin.php?page=rsl-ie-schedules' ),
		];
	}

	/**
	 * Decode the file into template rows.
	 *
	 * @param string $raw File content.
	 * @return array|\WP_Error List of {name, options} or {name, error}.
	 */
	public function parse( $raw ) {
		$raw = is_string( $raw ) ? $raw : '';
		if ( strlen( $raw ) > self::MAX_BYTES ) {
			return $this->error( 'wpai_too_large', sprintf( /* translators: %d: size in MB. */ __( 'The file is larger than %d MB.', 'import-export-by-rockstarlab' ), (int) ( self::MAX_BYTES / 1048576 ) ), 413 );
		}
		$raw = trim( preg_replace( '/^\xEF\xBB\xBF/', '', $raw ) );
		if ( '' === $raw ) {
			return $this->error( 'wpai_empty', __( 'The file is empty.', 'import-export-by-rockstarlab' ), 400 );
		}
		$data = json_decode( $raw, true, 64 );
		if ( ! is_array( $data ) || ! $data || array_keys( $data ) !== range( 0, count( $data ) - 1 ) ) {
			return $this->not_wpai();
		}
		$rows = [];
		foreach ( $data as $i => $row ) {
			if ( ! is_array( $row ) || ! array_key_exists( 'options', $row ) || ! array_key_exists( 'name', $row ) ) {
				return $this->not_wpai();
			}
			$name    = is_scalar( $row['name'] ) ? trim( (string) $row['name'] ) : '';
			$name    = '' !== $name ? $name : sprintf( /* translators: %d: position in the file. */ __( 'WP All Import template %d', 'import-export-by-rockstarlab' ), $i + 1 );
			$options = $this->options( $row['options'] );
			if ( is_wp_error( $options ) ) {
				$rows[] = [
					'name'  => $name,
					'error' => $options->get_error_message(),
				];
				continue;
			}
			if ( isset( $options['is_user_export'] ) || ( isset( $options['cpt'] ) && ! isset( $options['custom_type'] ) ) ) {
				return $this->error( 'wpai_export_template', __( 'This is a WP All Export template. Upload a template file exported from WP All Import (All Import > Settings > Templates > Export selected).', 'import-export-by-rockstarlab' ), 400 );
			}
			if ( ! isset( $options['custom_type'] ) && ! isset( $options['type'] ) ) {
				return $this->not_wpai();
			}
			$rows[] = [
				'name'    => $name,
				'options' => $options,
			];
		}
		return $rows;
	}

	/**
	 * Read the options of one template without running any code of the file.
	 *
	 * @param mixed $options Array or PHP serialized string.
	 * @return array|\WP_Error
	 */
	private function options( $options ) {
		if ( is_string( $options ) ) {
			$string = trim( $options );
			if ( ! preg_match( '/^a:\d+:\{/', $string ) ) {
				return $this->error( 'wpai_options', __( 'Its settings are not readable.', 'import-export-by-rockstarlab' ), 400 );
			}
			// No classes: an object in the data becomes __PHP_Incomplete_Class, no magic method runs.
			$args    = [
				'allowed_classes' => false,
				'max_depth'       => 32,
			];
			$options = @unserialize( $string, $args ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- allowed_classes=false, see above.
		}
		if ( ! is_array( $options ) || ! $options ) {
			return $this->error( 'wpai_options', __( 'Its settings are not readable.', 'import-export-by-rockstarlab' ), 400 );
		}
		if ( $this->has_object( $options ) ) {
			return $this->error( 'wpai_objects', __( 'Its settings contain PHP objects, so they were not read.', 'import-export-by-rockstarlab' ), 400 );
		}
		return $options;
	}

	/**
	 * Whether a value holds any object (also incomplete classes).
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Depth.
	 * @return bool
	 */
	private function has_object( $value, $depth = 0 ) {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( is_array( $value ) && $depth < 40 ) {
			foreach ( $value as $item ) {
				if ( $this->has_object( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Convert the options of one WP All Import template.
	 *
	 * @param string $name    Template name.
	 * @param array  $options WP All Import options.
	 * @return array {name, import_type, mapping, options, parser, manual, notes} or {error}.
	 */
	public function convert( $name, array $options ) {
		$type = sanitize_key( (string) ( $options['custom_type'] ?? $options['type'] ?? '' ) );
		$kind = $this->import_type( $type );
		if ( isset( $kind['error'] ) ) {
			return $kind;
		}
		$this->mapping = [];
		$this->manual  = [];
		$this->notes   = [];
		$product       = 'woo_product' === $kind['import_type'];

		$this->field( $options, 'title', 'post_title', __( 'Title', 'import-export-by-rockstarlab' ) );
		$this->field( $options, 'content', 'post_content', __( 'Content', 'import-export-by-rockstarlab' ) );
		$this->field( $options, 'post_excerpt', 'post_excerpt', __( 'Excerpt', 'import-export-by-rockstarlab' ) );
		$this->field( $options, 'post_slug', 'post_name', __( 'Slug', 'import-export-by-rockstarlab' ) );
		$this->field( $options, 'author', 'post_author', __( 'Author', 'import-export-by-rockstarlab' ) );
		$settings = [];

		// Date: one column, or "now" (the import date, as without the field).
		if ( 'random' === ( $options['date_type'] ?? 'specific' ) ) {
			$this->manual( __( 'Date', 'import-export-by-rockstarlab' ), (string) ( $options['date_start'] ?? '' ) . ' – ' . (string) ( $options['date_end'] ?? '' ), __( 'A random date between two dates is not supported.', 'import-export-by-rockstarlab' ) );
		} elseif ( 'now' !== strtolower( trim( (string) ( $options['date'] ?? '' ) ) ) ) {
			$this->field( $options, 'date', 'post_date', __( 'Date', 'import-export-by-rockstarlab' ) );
		}

		// Status, comment and ping status: a column ("xpath") or a fixed value kept as an import setting.
		foreach (
			[
				'status'         => [ 'post_status', __( 'Status', 'import-export-by-rockstarlab' ), [ 'publish', 'draft', 'pending', 'private' ] ],
				'comment_status' => [ 'comment_status', __( 'Comments', 'import-export-by-rockstarlab' ), [ 'open', 'closed' ] ],
				'ping_status'    => [ 'ping_status', __( 'Trackbacks and pingbacks', 'import-export-by-rockstarlab' ), [ 'open', 'closed' ] ],
			] as $key => $target
		) {
			$value = (string) ( $options[ $key ] ?? '' );
			if ( 'xpath' === $value ) {
				$this->field( $options, $key . '_xpath', $target[0], $target[1] );
			} elseif ( in_array( $value, $target[2], true ) && ! $product ) {
				$settings[ $target[0] ] = $value;
			} elseif ( in_array( $value, $target[2], true ) && 'status' === $key ) {
				// The product import calls the status of new products default_status.
				$settings['default_status'] = $value;
			}
		}

		$this->field( $options, 'order', 'menu_order', __( 'Menu order', 'import-export-by-rockstarlab' ), true );
		if ( 'no' === ( $options['is_multiple_page_template'] ?? 'yes' ) ) {
			$this->field( $options, 'single_page_template', '_wp_page_template', __( 'Page template', 'import-export-by-rockstarlab' ) );
		}
		if ( 'no' === ( $options['is_multiple_page_parent'] ?? 'yes' ) && '' !== trim( (string) ( $options['single_page_parent'] ?? '' ) ) ) {
			$this->manual( __( 'Parent page', 'import-export-by-rockstarlab' ), (string) $options['single_page_parent'], __( 'Parents are matched differently here: map a column with the parent ID or slug to "Parent".', 'import-export-by-rockstarlab' ) );
		}
		if ( '' !== trim( (string) ( $options['attachments'] ?? '' ) ) ) {
			$this->manual( __( 'Attachments', 'import-export-by-rockstarlab' ), (string) $options['attachments'], __( 'Attachments of WP All Import are not transferred.', 'import-export-by-rockstarlab' ) );
		}

		$this->images( $options, $product );
		$this->custom_fields( $options );
		$this->taxonomies( $options, $product );
		if ( $product ) {
			$this->product( $options );
		}

		$settings += $this->match_settings( $options );
		$settings += $kind['options'];
		$parser    = [];
		if ( isset( $options['delimiter'] ) && is_string( $options['delimiter'] ) && '' !== $options['delimiter'] && strlen( $options['delimiter'] ) <= 10 ) {
			$parser['delimiter'] = $options['delimiter'];
		}
		if ( isset( $options['encoding'] ) && is_string( $options['encoding'] ) && preg_match( '/^[A-Za-z0-9_-]{1,32}$/', $options['encoding'] ) ) {
			$parser['encoding'] = $options['encoding'];
		}
		if ( ! empty( $options['is_delete_missing'] ) ) {
			$this->notes[] = __( 'WP All Import removed or changed records that were not in the file. That is not transferred: choose "Records not in the file" on step 5 if you need it.', 'import-export-by-rockstarlab' );
		}
		if ( 'no' === ( $options['update_all_data'] ?? 'yes' ) ) {
			$this->notes[] = __( 'WP All Import updated only some fields of existing records. This template updates every mapped field; remove the mappings you do not want to update.', 'import-export-by-rockstarlab' );
		}
		if ( ! empty( $kind['note'] ) ) {
			$this->notes[] = $kind['note'];
		}
		if ( ! $this->mapping ) {
			return [ 'error' => __( 'Not created: none of its fields reads a single column, so there is nothing to map.', 'import-export-by-rockstarlab' ) ];
		}
		return [
			'name'        => $name,
			'import_type' => $kind['import_type'],
			'mapping'     => array_values( $this->mapping ),
			'options'     => $settings,
			'parser'      => $parser,
			'manual'      => $this->manual,
			'notes'       => $this->notes,
		];
	}

	/**
	 * Entries collected for the current template.
	 *
	 * @var array
	 */
	private $mapping = [];

	/**
	 * Fields to set up by hand.
	 *
	 * @var array
	 */
	private $manual = [];

	/**
	 * Notes for the summary.
	 *
	 * @var array
	 */
	private $notes = [];

	/**
	 * Our import type for a WP All Import post type.
	 *
	 * @param string $type WP All Import custom_type.
	 * @return array {import_type, options, note} or {error}.
	 */
	private function import_type( $type ) {
		if ( in_array( $type, [ 'post', 'page' ], true ) ) {
			return [
				'import_type' => $type,
				'options'     => [],
			];
		}
		if ( 'product' === $type ) {
			$pro = class_exists( 'WooCommerce' ) && function_exists( 'rsl_ie_pro_fs' );
			return [
				'import_type' => 'woo_product',
				'options'     => [],
				'note'        => $pro ? '' : __( 'WooCommerce products are imported by the PRO version with WooCommerce active. The template is saved, but it can be used only there.', 'import-export-by-rockstarlab' ),
			];
		}
		$unsupported = [ 'import_users', 'shop_customer', 'taxonomies', 'comments', 'woo_reviews', 'shop_order', 'shop_coupon', 'gf_entries' ];
		if ( '' === $type || in_array( $type, $unsupported, true ) || 0 === strpos( $type, 'shop_order' ) ) {
			return [ 'error' => sprintf( /* translators: %s: WP All Import import type. */ __( 'Not created: templates for "%s" are not supported, only posts, pages, custom post types and WooCommerce products.', 'import-export-by-rockstarlab' ), '' !== $type ? $type : '?' ) ];
		}
		return [
			'import_type' => 'custom_post_types_' . $type,
			'options'     => [ 'custom_post_type' => $type ],
			'note'        => post_type_exists( $type ) ? '' : sprintf( /* translators: %s: post type. */ __( 'The post type "%s" does not exist on this site, so the template is shown only after it is registered.', 'import-export-by-rockstarlab' ), $type ),
		];
	}

	/**
	 * Map one WP All Import field to one of our fields.
	 *
	 * @param array  $options   Options.
	 * @param string $key       WP All Import option key.
	 * @param string $target    Our target field.
	 * @param string $label     Field label for the summary.
	 * @param bool   $skip_zero Ignore the fixed value "0" (WP All Import default).
	 * @param array  $extra     Extra entry keys.
	 */
	private function field( array $options, $key, $target, $label, $skip_zero = false, array $extra = [] ) {
		$value = $options[ $key ] ?? '';
		if ( ! is_scalar( $value ) ) {
			return;
		}
		$value = trim( (string) $value );
		if ( '' === $value || ( $skip_zero && '0' === $value ) ) {
			return;
		}
		$column = self::column( $value );
		if ( null !== $column ) {
			$this->add( $column, $target, $extra );
			return;
		}
		if ( false === strpos( $value, '{' ) && false === strpos( $value, '[' ) ) {
			$this->manual( $label, $value, __( 'A fixed value, not a column: put it in the file or set it on step 5.', 'import-export-by-rockstarlab' ) );
			return;
		}
		$this->manual( $label, $value, self::reason( $value ) );
	}

	/**
	 * Add a mapping entry once per column and target.
	 *
	 * @param string $column Column name.
	 * @param string $target Target field.
	 * @param array  $extra  Extra entry keys.
	 */
	private function add( $column, $target, array $extra = [] ) {
		$this->mapping[ $column . "\0" . $target ] = [
			'source_field' => $column,
			'target_field' => $target,
		] + $extra;
	}

	/**
	 * Record a field to set up by hand.
	 *
	 * @param string $field      Field label.
	 * @param string $expression Original expression.
	 * @param string $reason     Why.
	 */
	private function manual( $field, $expression, $reason ) {
		$this->manual[] = [
			'field'      => (string) $field,
			'expression' => (string) $expression,
			'reason'     => (string) $reason,
		];
	}

	/**
	 * Why an expression is not transferred.
	 *
	 * @param string $value Expression.
	 * @return string
	 */
	private static function reason( $value ) {
		// Column references may hold XPath functions ({a[1][contains(., "x")]}); look outside them.
		$outside = preg_replace( '/\{[^{}]*\}/', '{}', $value );
		if ( preg_match( '/\[\s*(IF|FOREACH)\b/i', $outside ) ) {
			return __( 'Condition or loop: map a column with the final value.', 'import-export-by-rockstarlab' );
		}
		if ( preg_match( '/\[\s*[A-Za-z_\\\\][\w\\\\]*\s*\(/', $outside ) ) {
			return __( 'PHP function call: functions of WP All Import are never run here. Use a column with the final value, or a PRO field transformation.', 'import-export-by-rockstarlab' );
		}
		if ( preg_match_all( '/\{[^{}]*\}/', $value ) > 1 ) {
			return __( 'Several columns in one field: combine them in the file or with a PRO field transformation.', 'import-export-by-rockstarlab' );
		}
		return __( 'XPath expression with a condition, a position or text around the column: map the column by hand.', 'import-export-by-rockstarlab' );
	}

	/**
	 * The column a WP All Import expression reads, when it reads exactly one.
	 *
	 * {title[1]} => title; {@id} => @id; {details[1]/price[1]} => details/price;
	 * {details[1]/color[1]/@code} => details/color@code (the XML column names of this plugin).
	 *
	 * @param string $value Expression.
	 * @return string|null
	 */
	public static function column( $value ) {
		if ( ! preg_match( '/^\{\s*([^{}\[\]]+(?:\[1\])?(?:\/[^{}\[\]]+(?:\[1\])?)*)\s*\}$/', trim( (string) $value ), $m ) ) {
			return null;
		}
		$parts = explode( '/', str_replace( '[1]', '', $m[1] ) );
		$path  = [];
		$attr  = '';
		foreach ( $parts as $i => $part ) {
			$part = trim( $part );
			if ( '' === $part ) {
				return null; // Absolute or // paths.
			}
			if ( '@' === $part[0] ) {
				if ( count( $parts ) - 1 !== $i || ! preg_match( '/^@[A-Za-z_][\w.\-:]*$/', $part ) ) {
					return null;
				}
				$attr = $part;
				continue;
			}
			if ( ! preg_match( '/^[A-Za-z_][\w.\-:]*$/', $part ) ) {
				return null;
			}
			$path[] = $part;
		}
		$column = implode( '/', $path ) . $attr;
		return '' !== $column ? $column : null;
	}

	/**
	 * Column name as WP All Import writes CSV headers: letters, digits and "_" only, lower case.
	 *
	 * Used to find "Story ID" for the expression {storyid[1]}.
	 *
	 * @param string $name Column name.
	 * @return string
	 */
	public static function loose_key( $name ) {
		$key = strtolower( preg_replace( '/[^A-Za-z0-9_@\/]/', '', (string) $name ) );
		return preg_replace( '/^el_(?=\d)/', '', $key );
	}

	/**
	 * Featured image.
	 *
	 * @param array $options Options.
	 * @param bool  $product Product template: the wizard has featured_image_url, not featured_image.
	 */
	private function images( array $options, $product ) {
		$mode = (string) ( $options['download_images'] ?? 'yes' );
		$keys = [
			'yes'     => 'download_featured_image',
			'gallery' => 'gallery_featured_image',
			'no'      => 'featured_image',
		];
		$key  = $keys[ $mode ] ?? 'download_featured_image';
		$cell = $options[ $key ] ?? '';
		$cell = is_scalar( $cell ) ? trim( (string) $cell ) : '';
		if ( '' === $cell ) {
			return;
		}
		$label = __( 'Images', 'import-export-by-rockstarlab' );
		if ( 'yes' !== $mode ) {
			$this->manual( $label, $cell, __( 'Images by file name from the media library or the uploads folder: map a column with image URLs to "Featured image".', 'import-export-by-rockstarlab' ) );
			return;
		}
		$this->field( $options, $key, $product ? 'featured_image_url' : 'featured_image', $label );
		if ( null !== self::column( $cell ) ) {
			$this->notes[] = __( 'Images: the first image URL of the cell becomes the featured image; more images in one cell (a gallery) are not set by this template.', 'import-export-by-rockstarlab' );
		}
	}

	/**
	 * Custom fields => meta_<name>.
	 *
	 * @param array $options Options.
	 */
	private function custom_fields( array $options ) {
		$names  = is_array( $options['custom_name'] ?? null ) ? array_values( $options['custom_name'] ) : [];
		$values = is_array( $options['custom_value'] ?? null ) ? array_values( $options['custom_value'] ) : [];
		$format = is_array( $options['custom_format'] ?? null ) ? array_values( $options['custom_format'] ) : [];
		foreach ( $names as $i => $name ) {
			$name  = is_scalar( $name ) ? trim( (string) $name ) : '';
			$value = isset( $values[ $i ] ) && is_scalar( $values[ $i ] ) ? trim( (string) $values[ $i ] ) : '';
			if ( '' === $name && '' === $value ) {
				continue;
			}
			/* translators: %s: custom field name. */
			$label = sprintf( __( 'Custom field "%s"', 'import-export-by-rockstarlab' ), $name );
			if ( '' === $name || strlen( $name ) > 180 || ! preg_match( '/^[\w\-:.]+$/u', $name ) ) {
				$this->manual( $label, $value, __( 'This custom field name cannot be used as a field here.', 'import-export-by-rockstarlab' ) );
				continue;
			}
			if ( ! empty( $format[ $i ] ) ) {
				$this->manual( $label, $value, __( 'Serialized custom field values are not transferred.', 'import-export-by-rockstarlab' ) );
				continue;
			}
			$this->field( [ 'v' => $value ], 'v', 'meta_' . $name, $label, false, [ 'field_type' => 'meta' ] );
		}
	}

	/**
	 * Taxonomies.
	 *
	 * @param array $options Options.
	 * @param bool  $product Product template.
	 */
	private function taxonomies( array $options, $product ) {
		$assign = is_array( $options['tax_assing'] ?? null ) ? $options['tax_assing'] : [];
		foreach ( $assign as $taxonomy => $on ) {
			if ( empty( $on ) || ! is_string( $taxonomy ) || ! preg_match( '/^[a-z0-9_\-]{1,32}$/', $taxonomy ) ) {
				continue;
			}
			$logic = (string) ( $options['tax_logic'][ $taxonomy ] ?? 'single' );
			/* translators: %s: taxonomy name. */
			$label = sprintf( __( 'Taxonomy "%s"', 'import-export-by-rockstarlab' ), $taxonomy );
			if ( $product ) {
				$target = in_array( $taxonomy, [ 'product_cat', 'product_tag', 'product_brand' ], true ) ? $taxonomy : '';
			} else {
				$target = 'taxonomy_' . $taxonomy;
			}
			if ( '' === $target ) {
				$this->manual( $label, '', __( 'Product taxonomies other than categories, tags and brands are not transferred.', 'import-export-by-rockstarlab' ) );
				continue;
			}
			if ( ! empty( $options['tax_enable_mapping'][ $taxonomy ] ) ) {
				$this->manual( $label, '', __( 'Term mapping rules are not transferred.', 'import-export-by-rockstarlab' ) );
			}
			if ( 'multiple' === $logic ) {
				$delim = (string) ( $options['tax_multiple_delim'][ $taxonomy ] ?? ',' );
				$value = (string) ( $options['tax_multiple_xpath'][ $taxonomy ] ?? '' );
				if ( ! in_array( trim( $delim ), self::TERM_SEPARATORS, true ) && '' !== trim( $value ) ) {
					$this->manual( $label, $value, sprintf( /* translators: %s: separator. */ __( 'Terms separated by "%s": this plugin splits terms by comma or "|".', 'import-export-by-rockstarlab' ), $delim ) );
					continue;
				}
			} elseif ( 'single' === $logic ) {
				$value = (string) ( $options['tax_single_xpath'][ $taxonomy ] ?? '' );
			} else {
				$values = $options['tax_hierarchical_xpath'][ $taxonomy ] ?? [];
				$value  = is_array( $values ) ? implode( ' ', array_filter( array_map( 'strval', $values ) ) ) : (string) $values;
				if ( '' !== trim( $value ) ) {
					$this->manual( $label, $value, __( 'Hierarchical terms are not transferred: map the column by hand.', 'import-export-by-rockstarlab' ) );
				}
				continue;
			}
			$extra = $product ? [] : [
				'taxonomy_format' => 'name',
				'field_type'      => 'taxonomy',
			];
			$this->field( [ 'v' => $value ], 'v', $target, $label, false, $extra );
		}
	}

	/**
	 * WooCommerce product fields of the WooCommerce add-on.
	 *
	 * @param array $options Options.
	 */
	private function product( array $options ) {
		$plain = [
			'single_product_sku'              => [ 'sku', __( 'SKU', 'import-export-by-rockstarlab' ) ],
			'single_product_global_unique_id' => [ 'global_unique_id', __( 'GTIN, UPC, EAN or ISBN', 'import-export-by-rockstarlab' ) ],
			'single_product_regular_price'    => [ 'regular_price', __( 'Regular price', 'import-export-by-rockstarlab' ) ],
			'single_product_sale_price'       => [ 'sale_price', __( 'Sale price', 'import-export-by-rockstarlab' ) ],
			'single_product_stock_qty'        => [ 'stock_quantity', __( 'Stock quantity', 'import-export-by-rockstarlab' ) ],
			'single_product_low_stock_amount' => [ 'low_stock_amount', __( 'Low stock threshold', 'import-export-by-rockstarlab' ) ],
			'single_product_weight'           => [ 'weight', __( 'Weight', 'import-export-by-rockstarlab' ) ],
			'single_product_length'           => [ 'length', __( 'Length', 'import-export-by-rockstarlab' ) ],
			'single_product_width'            => [ 'width', __( 'Width', 'import-export-by-rockstarlab' ) ],
			'single_product_height'           => [ 'height', __( 'Height', 'import-export-by-rockstarlab' ) ],
			'single_product_url'              => [ 'product_url', __( 'Product URL', 'import-export-by-rockstarlab' ) ],
			'single_product_button_text'      => [ 'button_text', __( 'Button text', 'import-export-by-rockstarlab' ) ],
			'single_product_up_sells'         => [ 'upsell_skus', __( 'Upsells', 'import-export-by-rockstarlab' ) ],
			'single_product_cross_sells'      => [ 'crosssell_skus', __( 'Cross-sells', 'import-export-by-rockstarlab' ) ],
			'single_product_purchase_note'    => [ 'purchase_note', __( 'Purchase note', 'import-export-by-rockstarlab' ) ],
			'single_product_menu_order'       => [ 'menu_order', __( 'Menu order', 'import-export-by-rockstarlab' ) ],
		];
		foreach ( $plain as $key => $target ) {
			$this->field( $options, $key, $target[0], $target[1], 'single_product_menu_order' === $key );
		}
		// Settings that are a choice in WP All Import and a column only with "Set with XPath".
		$choices = [
			'is_product_virtual'                 => [ 'single_product_virtual', 'virtual', __( 'Virtual', 'import-export-by-rockstarlab' ), 'xpath' ],
			'is_product_downloadable'            => [ 'single_product_downloadable', 'downloadable', __( 'Downloadable', 'import-export-by-rockstarlab' ), 'xpath' ],
			'is_product_manage_stock'            => [ 'single_product_manage_stock', 'manage_stock', __( 'Manage stock', 'import-export-by-rockstarlab' ), 'xpath' ],
			'product_stock_status'               => [ 'single_product_stock_status', 'stock_status', __( 'Stock status', 'import-export-by-rockstarlab' ), 'xpath' ],
			'product_allow_backorders'           => [ 'single_product_allow_backorders', 'backorders', __( 'Backorders', 'import-export-by-rockstarlab' ), 'xpath' ],
			'product_sold_individually'          => [ 'single_product_sold_individually', 'sold_individually', __( 'Sold individually', 'import-export-by-rockstarlab' ), 'xpath' ],
			'is_product_featured'                => [ 'single_product_featured', 'featured', __( 'Featured', 'import-export-by-rockstarlab' ), 'xpath' ],
			'is_product_visibility'              => [ 'single_product_visibility', 'visibility', __( 'Catalog visibility', 'import-export-by-rockstarlab' ), 'xpath' ],
			'is_product_enable_reviews'          => [ 'single_product_enable_reviews', 'comment_status', __( 'Reviews', 'import-export-by-rockstarlab' ), 'xpath' ],
			'is_multiple_product_type'           => [ 'single_product_type', 'product_type', __( 'Product type', 'import-export-by-rockstarlab' ), 'no' ],
			'is_multiple_product_tax_status'     => [ 'single_product_tax_status', 'tax_status', __( 'Tax status', 'import-export-by-rockstarlab' ), 'no' ],
			'is_multiple_product_tax_class'      => [ 'single_product_tax_class', 'tax_class', __( 'Tax class', 'import-export-by-rockstarlab' ), 'no' ],
			'is_multiple_product_shipping_class' => [ 'single_product_shipping_class', 'shipping_class', __( 'Shipping class', 'import-export-by-rockstarlab' ), 'no' ],
		];
		foreach ( $choices as $switch => $target ) {
			if ( (string) ( $options[ $switch ] ?? '' ) === $target[3] ) {
				$this->field( $options, $target[0], $target[1], $target[2] );
			}
		}
		if ( 'yes' === ( $options['is_multiple_product_type'] ?? 'yes' ) && ! in_array( (string) ( $options['multiple_product_type'] ?? 'simple' ), [ 'simple', '' ], true ) ) {
			$this->manual( __( 'Product type', 'import-export-by-rockstarlab' ), (string) $options['multiple_product_type'], __( 'Every product of the file gets one type in WP All Import; map a column with the product type to "Product type".', 'import-export-by-rockstarlab' ) );
		}
		$attributes = array_filter(
			array_merge(
				is_array( $options['attribute_name'] ?? null ) ? $options['attribute_name'] : [],
				is_array( $options['variable_attribute_name'] ?? null ) ? $options['variable_attribute_name'] : []
			),
			static function ( $value ) {
				return is_scalar( $value ) && '' !== trim( (string) $value );
			}
		);
		if ( $attributes ) {
			$this->manual( __( 'Attributes and variations', 'import-export-by-rockstarlab' ), implode( ', ', array_map( 'strval', $attributes ) ), __( 'Attributes and variations are not transferred: map them on step 4.', 'import-export-by-rockstarlab' ) );
		}
	}

	/**
	 * Settings for existing records: which field identifies them and what to do with them.
	 *
	 * @param array $options Options.
	 * @return array Options of our template.
	 */
	private function match_settings( array $options ) {
		$out     = [];
		$targets = [];
		foreach ( $this->mapping as $entry ) {
			$targets[ Mapping_Template_Service::column_key( $entry['source_field'] ) ][] = $entry['target_field'];
		}
		$unique = '';
		if ( 'matching' === ( $options['wizard_type'] ?? 'new' ) ) {
			$by     = (string) ( $options['duplicate_indicator'] ?? 'title' );
			$map    = [
				'title'   => 'post_title',
				'content' => 'post_content',
				'slug'    => 'post_name',
				'pid'     => 'ID',
			];
			$unique = $map[ $by ] ?? '';
			if ( 'pid' === $by ) {
				$column = self::column( (string) ( $options['pid_xpath'] ?? '' ) );
				if ( null !== $column ) {
					$this->add( $column, 'ID' );
				} else {
					$unique = '';
				}
			}
			if ( 'custom field' === $by ) {
				$name   = trim( (string) ( $options['custom_duplicate_name'] ?? '' ) );
				$column = self::column( (string) ( $options['custom_duplicate_value'] ?? '' ) );
				if ( '' !== $name && null !== $column && preg_match( '/^[\w\-:.]+$/u', $name ) ) {
					$this->add( $column, 'meta_' . $name, [ 'field_type' => 'meta' ] );
					$unique = 'meta_' . $name;
				}
			}
		} else {
			$column = self::column( (string) ( $options['unique_key'] ?? '' ) );
			$found  = null !== $column ? ( $targets[ Mapping_Template_Service::column_key( $column ) ] ?? [] ) : [];
			foreach ( [ 'sku', 'ID', 'post_name', 'post_title' ] as $preferred ) {
				if ( in_array( $preferred, $found, true ) ) {
					$unique = $preferred;
					break;
				}
			}
			if ( '' === $unique ) {
				foreach ( $found as $target ) {
					if ( 0 === strpos( $target, 'meta_' ) ) {
						$unique = $target;
						break;
					}
				}
			}
			if ( '' === $unique && '' !== trim( (string) ( $options['unique_key'] ?? '' ) ) ) {
				$this->notes[] = sprintf(
					/* translators: %s: WP All Import unique identifier expression. */
					__( 'WP All Import recognized records by %s. That column is not mapped to a field here, so choose "Check for Existing Items by Field" on step 5.', 'import-export-by-rockstarlab' ),
					(string) $options['unique_key']
				);
			}
		}
		if ( '' !== $unique ) {
			$out['unique_field'] = $unique;
		}
		$exists                    = 'yes' === ( $options['is_keep_former_posts'] ?? 'no' ) ? 'skip' : 'update';
		$out['if_exists']          = $exists;
		$out['duplicate_handling'] = $exists;
		$out['if_not_exists']      = empty( $options['create_new_records'] ) && 'matching' === ( $options['wizard_type'] ?? 'new' ) ? 'skip' : 'create';
		return $out;
	}

	/**
	 * A template name that is not taken for this import type: "Name", "Name (2)", ...
	 *
	 * @param Mapping_Template_Service $service Service.
	 * @param string                   $name    Wanted name.
	 * @param string                   $type    Import type.
	 * @return string
	 */
	private function free_name( Mapping_Template_Service $service, $name, $type ) {
		$name  = trim( sanitize_text_field( $name ) );
		$name  = '' !== $name ? $name : __( 'WP All Import template', 'import-export-by-rockstarlab' );
		$taken = [];
		foreach ( $service->listing( $type ) as $row ) {
			$taken[ strtolower( $row['name'] ) ] = true;
		}
		$base = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, Mapping_Template_Service::MAX_NAME - 6 ) : substr( $name, 0, Mapping_Template_Service::MAX_NAME - 6 );
		$try  = $name;
		for ( $i = 2; isset( $taken[ strtolower( $try ) ] ) && $i < 1000; $i++ ) {
			$try = $base . ' (' . $i . ')';
		}
		return $try;
	}

	/**
	 * Error for a file that is not a WP All Import template file.
	 *
	 * @return \WP_Error
	 */
	private function not_wpai() {
		return $this->error( 'wpai_not_template', __( 'This is not a WP All Import template file. Export templates in WP All Import (All Import > Settings > Templates > Export selected) and upload that .txt file.', 'import-export-by-rockstarlab' ), 400 );
	}

	/**
	 * Error with HTTP status.
	 *
	 * @param string $code    Code suffix.
	 * @param string $message Message.
	 * @param int    $status  Status.
	 * @return \WP_Error
	 */
	private function error( $code, $message, $status ) {
		return new \WP_Error( 'rsl_ie_' . $code, $message, [ 'status' => $status ] );
	}
}
