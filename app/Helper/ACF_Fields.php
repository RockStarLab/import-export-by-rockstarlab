<?php
/**
 * Portable ACF field helpers for non-post objects.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Portable ACF field helper.
 */
class ACF_Fields {

	/**
	 * Values left out by import_value() since the last take_warnings() (the importers log them).
	 *
	 * @var string[]
	 */
	private static $warnings = [];

	/**
	 * Messages about values left out, emptied on read.
	 *
	 * @return string[]
	 */
	public static function take_warnings() {
		$warnings       = self::$warnings;
		self::$warnings = [];
		return $warnings;
	}

	/**
	 * Value of an ACF number or range field as "." text (Number_Text::decimal()), or null when it is no number.
	 * ACF itself drops every comma, so "19,99" would become 1999.
	 *
	 * @param string $field_name Field name.
	 * @param mixed  $value      Value from the file.
	 * @return string|null
	 */
	public static function number_value( $field_name, $value ) {
		$number = Number_Text::decimal( $value );
		if ( is_numeric( $number ) ) {
			return $number;
		}
		/* translators: 1: custom field name, 2: value from the file. */
		self::$warnings[] = sprintf( __( 'The custom field %1$s was skipped: "%2$s" is not a number.', 'import-export-by-rockstarlab' ), $field_name, is_scalar( $value ) ? (string) $value : '' );
		return null;
	}

	/**
	 * 1 or 0 for a yes/no word of a spreadsheet cell (English, Russian, Ukrainian, the site language), null for anything else.
	 * ACF reads any other text as "yes", so a column with "нет" switched every field on.
	 *
	 * @param string $text Cell text.
	 * @return int|null
	 */
	public static function yes_no_value( string $text ) {
		$word = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $text ), 'UTF-8' ) : strtolower( trim( $text ) );
		$own  = static fn( $label ) => function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );
		if ( in_array( $word, [ '1', 'yes', 'true', 'on', 'y', 'да', 'так', $own( __( 'Yes', 'import-export-by-rockstarlab' ) ) ], true ) ) {
			return 1;
		}
		return in_array( $word, [ '0', 'no', 'false', 'off', 'n', 'нет', 'ні', $own( __( 'No', 'import-export-by-rockstarlab' ) ) ], true ) ? 0 : null;
	}

	/**
	 * Get ACF fields for an Import/Export content type.
	 *
	 * @param string $content_type Import/export content type.
	 * @param string $taxonomy     Optional taxonomy for term fields.
	 * @return array<int,array{name:string,label:string,type:string}>
	 */
	public static function get_fields_for_content_type( $content_type, $taxonomy = '' ) {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return [];
		}

		$content_type = sanitize_key( (string) $content_type );
		$taxonomy     = sanitize_key( (string) $taxonomy );
		$location     = self::get_location_args( $content_type, $taxonomy );
		if ( empty( $location ) ) {
			return [];
		}

		$field_groups = self::get_field_groups_for_location( $location );
		if ( in_array( $content_type, [ 'menu', 'menus', 'nav_menu', 'nav_menu_item' ], true ) ) {
			$field_groups = array_merge(
				$field_groups,
				self::get_field_groups_for_location( [ 'nav_menu_item' => 'all' ] )
			);
		}
		$fields = [];
		$seen   = [];

		foreach ( $field_groups as $group ) {
			$group_fields = acf_get_fields( $group['key'] ?? $group );
			if ( empty( $group_fields ) || ! is_array( $group_fields ) ) {
				continue;
			}

			// A clone shown as a group keeps its cloned fields under sub_fields, already named
			// as they are stored (with the clone's prefix when "Prefix field names" is on):
			// list those fields. Seamless clones arrive expanded.
			$expanded = [];
			foreach ( $group_fields as $field ) {
				if ( 'clone' === ( $field['type'] ?? '' ) && ! empty( $field['sub_fields'] ) && is_array( $field['sub_fields'] ) ) {
					foreach ( $field['sub_fields'] as $sub_field ) {
						$expanded[] = $sub_field;
					}
					continue;
				}
				$expanded[] = $field;
			}

			foreach ( $expanded as $field ) {
				if ( empty( $field['name'] ) || empty( $field['type'] ) || in_array( $field['type'], [ 'accordion', 'tab', 'message', 'clone' ], true ) ) {
					continue;
				}

				$name = (string) $field['name'];
				if ( isset( $seen[ $name ] ) ) {
					continue;
				}
				$seen[ $name ] = true;

				$fields[] = [
					'name'  => $name,
					'label' => (string) ( $field['label'] ?? $name ),
					'type'  => (string) $field['type'],
				];
			}
		}

		return $fields;
	}

	/**
	 * Export a single ACF field value in a portable shape.
	 *
	 * @param string $object_type Object type: post, media, user, comment, term, menu.
	 * @param int    $object_id   Object ID.
	 * @param string $field_name  ACF field name.
	 * @param string $taxonomy    Optional taxonomy for terms.
	 * @return mixed
	 */
	public static function export_value( $object_type, $object_id, $field_name, $taxonomy = '' ) {
		$object_id  = absint( $object_id );
		$field_name = (string) $field_name;
		if ( $object_id <= 0 || '' === $field_name ) {
			return '';
		}

		$acf_id       = self::get_acf_object_id( $object_type, $object_id, $taxonomy );
		$field_object = self::get_field_object( $field_name, $acf_id, $object_type, $taxonomy );
		$field_type   = is_array( $field_object ) ? (string) ( $field_object['type'] ?? '' ) : '';

		if ( 'wysiwyg' === $field_type && self::uses_raw_acf_export( $object_type ) ) {
			$value = self::get_raw_meta_value( $object_type, $object_id, $field_name );
			if ( is_string( $value ) && is_serialized( $value ) ) {
				$value = \RockStarLab\ImportExport\Helper\Serialized::maybe( $value );
			}
			if ( is_string( $value ) ) {
				return self::export_string_with_media_shortcode_tokens( $value );
			}
		}

		$value = false;
		if ( self::should_export_raw_nested_acf_value( $object_type, $field_type ) ) {
			$value = self::get_raw_nested_acf_value( $object_type, $object_id, is_array( $field_object ) ? $field_object : [] );
		}

		if ( false === $value && function_exists( 'get_field' ) ) {
			$value = get_field( $field_name, $acf_id );
		}

		if ( false === $value || null === $value ) {
			$value = self::get_raw_meta_value( $object_type, $object_id, $field_name );
			if ( is_string( $value ) && is_serialized( $value ) ) {
				$value = \RockStarLab\ImportExport\Helper\Serialized::maybe( $value );
			}
		}

		$portable = self::to_portable_value( $value, is_array( $field_object ) ? $field_object : [] );

		return is_array( $portable ) || is_object( $portable ) ? wp_json_encode( $portable, JSON_UNESCAPED_UNICODE ) : $portable;
	}

	/**
	 * Import/update a single ACF field value.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $field_name  Field name.
	 * @param mixed  $value       Exported value.
	 * @param string $taxonomy    Optional taxonomy.
	 * @return bool
	 */
	public static function import_value( $object_type, $object_id, $field_name, $value, $taxonomy = '' ) {
		$object_id  = absint( $object_id );
		$field_name = (string) $field_name;
		// Plugin marks (_rsl_ie_*) are never written from imported data.
		if ( $object_id <= 0 || '' === $field_name || Import_Origin::is_plugin_key( $field_name ) ) {
			return false;
		}

		$acf_id                      = self::get_acf_object_id( $object_type, $object_id, $taxonomy );
		$field_object                = self::get_field_object( $field_name, $acf_id, $object_type, $taxonomy );
		$media_parent                = self::get_media_parent_id( $object_type, $object_id );
		$raw_value                   = self::maybe_decode( $value );
		$prepared                    = self::from_portable_value( $value, is_array( $field_object ) ? $field_object : [], $media_parent );
		$selector                    = is_array( $field_object ) && ! empty( $field_object['key'] ) ? (string) $field_object['key'] : $field_name;
		$field_type                  = is_array( $field_object ) ? (string) ( $field_object['type'] ?? '' ) : '';
		$is_raw_flexible_layout_list = 'flexible_content' === $field_type && self::is_raw_flexible_layout_list( $raw_value );
		if ( in_array( $field_type, [ 'number', 'range' ], true ) && is_scalar( $prepared ) && '' !== trim( (string) $prepared ) ) {
			$prepared = self::number_value( $field_name, $prepared );
			if ( null === $prepared ) {
				return false;
			}
		}

		if ( function_exists( 'update_field' ) && ! $is_raw_flexible_layout_list ) {
			update_field( $selector, $prepared, $acf_id );
		}

		$is_complex_acf = in_array( $field_type, [ 'repeater', 'group', 'flexible_content' ], true );
		if ( $is_raw_flexible_layout_list ) {
			self::update_raw_meta_value( $object_type, $object_id, $field_name, array_values( $raw_value ) );
		} elseif ( ! $is_complex_acf ) {
			self::update_raw_meta_value( $object_type, $object_id, $field_name, $prepared );
		}
		if ( is_array( $field_object ) && ! empty( $field_object['key'] ) ) {
			self::update_raw_meta_value( $object_type, $object_id, '_' . $field_name, (string) $field_object['key'] );
		}

		return true;
	}

	private static function is_raw_flexible_layout_list( $value ) {
		if ( ! is_array( $value ) || isset( $value['acf_type'] ) ) {
			return false;
		}

		$index = 0;
		foreach ( $value as $key => $layout ) {
			if ( (int) $key !== $index || (string) $key !== (string) $index || ! is_scalar( $layout ) ) {
				return false;
			}
			++$index;
		}

		return $index > 0;
	}

	/**
	 * Get ACF object id for update_field/get_field.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $taxonomy    Taxonomy.
	 * @return string|int
	 */
	public static function get_acf_object_id( $object_type, $object_id, $taxonomy = '' ) {
		$object_type = sanitize_key( (string) $object_type );
		$object_id   = absint( $object_id );

		if ( 'user' === $object_type ) {
			return 'user_' . $object_id;
		}

		if ( 'comment' === $object_type ) {
			return 'comment_' . $object_id;
		}

		if ( in_array( $object_type, [ 'term', 'taxonomy', 'menu' ], true ) ) {
			return 'term_' . $object_id;
		}

		return $object_id;
	}

	/**
	 * Build ACF location args for a content type.
	 *
	 * @param string $content_type Content type.
	 * @param string $taxonomy     Taxonomy.
	 * @return array<string,string>
	 */
	private static function get_location_args( $content_type, $taxonomy = '' ) {
		$type_map = [
			'woo_product'   => 'product',
			'woo_order'     => 'shop_order',
			'woo_coupon'    => 'shop_coupon',
			'woo_customer'  => 'user',
			'media'         => 'attachment',
			'comment'       => 'comment',
			'menu'          => 'nav_menu',
			'menus'         => 'nav_menu',
			'nav_menu_item' => 'nav_menu_item',
			'term'          => 'taxonomy',
			'taxonomy'      => 'taxonomy',
		];

		$content_type = $type_map[ $content_type ] ?? $content_type;

		if ( 'user' === $content_type ) {
			return [ 'user_form' => 'all' ];
		}

		if ( 'attachment' === $content_type ) {
			return [ 'attachment' => 'all' ];
		}

		if ( 'comment' === $content_type ) {
			return [ 'comment' => 'all' ];
		}

		if ( 'nav_menu' === $content_type ) {
			return [ 'nav_menu' => 'all' ];
		}

		if ( 'nav_menu_item' === $content_type ) {
			return [ 'nav_menu_item' => 'all' ];
		}

		if ( 'taxonomy' === $content_type ) {
			return [ 'taxonomy' => '' !== $taxonomy ? $taxonomy : 'all' ];
		}

		return '' !== $content_type ? [ 'post_type' => $content_type ] : [];
	}

	/**
	 * Get ACF field groups for a screen, including broader non-post screens.
	 *
	 * ACF's normal screen matching is exact for values like user_form=all.
	 * For Import/Export we need all field groups that can apply to the object
	 * kind, for example any User Form rule, not only a literal "all" rule.
	 *
	 * @param array<string,string> $location Location args.
	 * @return array<int,array>
	 */
	private static function get_field_groups_for_location( array $location ) {
		$field_groups = acf_get_field_groups( $location );
		$indexed      = [];

		foreach ( is_array( $field_groups ) ? $field_groups : [] as $group ) {
			if ( isset( $group['key'] ) ) {
				$indexed[ $group['key'] ] = $group;
			}
		}

		$param  = (string) key( $location );
		$target = (string) current( $location );
		if ( '' === $param ) {
			return array_values( $indexed );
		}

		foreach ( acf_get_field_groups() as $group ) {
			if ( empty( $group['key'] ) || isset( $indexed[ $group['key'] ] ) || empty( $group['location'] ) ) {
				continue;
			}

			if ( self::field_group_matches_location( $group, $param, $target ) ) {
				$indexed[ $group['key'] ] = $group;
			}
		}

		return array_values( $indexed );
	}

	/**
	 * Check whether an ACF field group has a compatible location rule.
	 *
	 * @param array  $group  Field group.
	 * @param string $param  Location param.
	 * @param string $target Target location value.
	 * @return bool
	 */
	private static function field_group_matches_location( array $group, $param, $target ) {
		foreach ( (array) $group['location'] as $or_rules ) {
			foreach ( (array) $or_rules as $rule ) {
				if ( ! is_array( $rule ) || ( $rule['param'] ?? '' ) !== $param || ( $rule['operator'] ?? '==' ) !== '==' ) {
					continue;
				}

				$value = (string) ( $rule['value'] ?? '' );
				if ( 'all' === $target || 'all' === $value || $value === $target ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Get field object without formatted value.
	 *
	 * @param string     $field_name Field name.
	 * @param string|int $acf_id     ACF object id.
	 * @return array|null
	 */
	private static function get_field_object( $field_name, $acf_id, $object_type = '', $taxonomy = '' ) {
		if ( function_exists( 'get_field_object' ) ) {
			$field_object = get_field_object( $field_name, $acf_id, false, false );
			if ( is_array( $field_object ) ) {
				return $field_object;
			}
		}

		if ( function_exists( 'acf_get_field' ) && '' !== (string) $object_type ) {
			$object_id = self::object_id_from_acf_id( $acf_id );
			if ( $object_id > 0 ) {
				$field_key = self::get_raw_meta_value( $object_type, $object_id, '_' . (string) $field_name );
				if ( is_string( $field_key ) && 0 === strpos( $field_key, 'field_' ) ) {
					$field_object = acf_get_field( $field_key );
					if ( is_array( $field_object ) ) {
						return $field_object;
					}
				}
			}
		}

		if ( function_exists( 'acf_get_field' ) ) {
			$field_object = acf_get_field( $field_name );
			if ( is_array( $field_object ) ) {
				return $field_object;
			}
		}

		if ( function_exists( 'acf_get_fields' ) && '' !== (string) $object_type ) {
			foreach ( self::get_field_groups_for_location( self::get_location_args( (string) $object_type, (string) $taxonomy ) ) as $group ) {
				$field_object = self::find_field_object_in_group( $field_name, $group );
				if ( is_array( $field_object ) ) {
					return $field_object;
				}
			}
		}

		return null;
	}

	/**
	 * Extract a numeric object ID from an ACF object selector.
	 *
	 * @param string|int $acf_id ACF object ID.
	 * @return int
	 */
	private static function object_id_from_acf_id( $acf_id ) {
		if ( is_numeric( $acf_id ) ) {
			return absint( $acf_id );
		}

		if ( is_string( $acf_id ) && preg_match( '/_(\d+)$/', $acf_id, $matches ) ) {
			return absint( $matches[1] );
		}

		return 0;
	}

	/**
	 * Find an ACF field object by name/key inside a field group, including nested fields.
	 *
	 * @param string $field_name Field name or field key.
	 * @param array  $group      ACF field group.
	 * @return array|null
	 */
	private static function find_field_object_in_group( $field_name, array $group ) {
		if ( ! function_exists( 'acf_get_fields' ) ) {
			return null;
		}

		$fields = acf_get_fields( $group['key'] ?? $group );
		return self::find_field_object_in_fields( $field_name, is_array( $fields ) ? $fields : [] );
	}

	/**
	 * Find an ACF field object recursively in a fields array.
	 *
	 * @param string $field_name Field name or field key.
	 * @param array  $fields     ACF fields.
	 * @return array|null
	 */
	private static function find_field_object_in_fields( $field_name, array $fields ) {
		$field_name = (string) $field_name;

		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			if ( $field_name === (string) ( $field['name'] ?? '' ) || $field_name === (string) ( $field['key'] ?? '' ) ) {
				return $field;
			}

			foreach ( [ 'sub_fields', 'layouts' ] as $children_key ) {
				if ( empty( $field[ $children_key ] ) || ! is_array( $field[ $children_key ] ) ) {
					continue;
				}

				if ( 'layouts' === $children_key ) {
					foreach ( $field[ $children_key ] as $layout ) {
						if ( empty( $layout['sub_fields'] ) || ! is_array( $layout['sub_fields'] ) ) {
							continue;
						}
						$found = self::find_field_object_in_fields( $field_name, $layout['sub_fields'] );
						if ( is_array( $found ) ) {
							return $found;
						}
					}
					continue;
				}

				$found = self::find_field_object_in_fields( $field_name, $field[ $children_key ] );
				if ( is_array( $found ) ) {
					return $found;
				}
			}
		}

		return null;
	}

	/**
	 * Get a valid attachment parent ID for media sideloads.
	 *
	 * Users, comments, terms, and menus are not posts, so using their object ID as
	 * media parent can incorrectly attach media to an unrelated post with the same ID.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return int
	 */
	private static function get_media_parent_id( $object_type, $object_id ) {
		$object_type = sanitize_key( (string) $object_type );
		$object_id   = absint( $object_id );

		if ( in_array( $object_type, [ 'post', 'media', 'attachment' ], true ) ) {
			return $object_id;
		}

		return 0;
	}

	/**
	 * Convert native ACF value to portable value.
	 *
	 * @param mixed $value        Native value.
	 * @param array $field_object Field object.
	 * @return mixed
	 */
	private static function to_portable_value( $value, array $field_object ) {
		$type = (string) ( $field_object['type'] ?? '' );

		if ( in_array( $type, [ 'image', 'file' ], true ) ) {
			return self::media_url_from_value( $value );
		}

		if ( 'gallery' === $type ) {
			$urls = [];
			foreach ( is_array( $value ) ? $value : [] as $item ) {
				$url = self::media_url_from_value( $item );
				if ( '' !== $url ) {
					$urls[] = $url;
				}
			}
			return [
				'acf_type' => 'gallery',
				'values'   => $urls,
			];
		}

		if ( 'repeater' === $type ) {
			$rows = [];
			foreach ( is_array( $value ) ? $value : [] as $row ) {
				$rows[] = self::portable_row_value( is_array( $row ) ? $row : [], (array) ( $field_object['sub_fields'] ?? [] ) );
			}

			return [
				'acf_type' => 'repeater',
				'rows'     => $rows,
			];
		}

		if ( 'group' === $type ) {
			return [
				'acf_type' => 'group',
				'value'    => self::portable_row_value( is_array( $value ) ? $value : [], (array) ( $field_object['sub_fields'] ?? [] ) ),
			];
		}

		if ( 'flexible_content' === $type ) {
			$layout_map = [];
			foreach ( (array) ( $field_object['layouts'] ?? [] ) as $layout ) {
				if ( is_array( $layout ) && ! empty( $layout['name'] ) ) {
					$layout_map[ (string) $layout['name'] ] = (array) ( $layout['sub_fields'] ?? [] );
				}
			}

			$rows = [];
			foreach ( is_array( $value ) ? $value : [] as $row ) {
				$row         = is_array( $row ) ? $row : [];
				$layout_name = (string) ( $row['acf_fc_layout'] ?? '' );
				$rows[]      = [
					'layout' => $layout_name,
					'value'  => self::portable_row_value( $row, $layout_map[ $layout_name ] ?? [] ),
				];
			}

			return [
				'acf_type' => 'flexible_content',
				'rows'     => $rows,
			];
		}

		if ( in_array( $type, [ 'relationship', 'post_object', 'page_link' ], true ) ) {
			$single = ! is_array( $value );
			$items  = $single ? [ $value ] : $value;
			$out    = [];
			foreach ( is_array( $items ) ? $items : [] as $item ) {
				$post_id = self::post_id_from_value( $item );
				if ( $post_id <= 0 ) {
					continue;
				}
				if ( 'attachment' === get_post_type( $post_id ) ) {
					$url = wp_get_attachment_url( $post_id );
					if ( $url ) {
						$out[] = $url;
					}
				} else {
					$post = get_post( $post_id );
					if ( $post ) {
						$out[] = get_page_uri( $post_id ) ?: $post->post_name;
					}
				}
			}
			return [
				'acf_type' => 'relation',
				'values'   => $out,
				'single'   => $single,
			];
		}

		if ( 'taxonomy' === $type ) {
			$single   = ! is_array( $value );
			$items    = $single ? [ $value ] : $value;
			$taxonomy = (string) ( $field_object['taxonomy'] ?? '' );
			$names    = [];
			foreach ( is_array( $items ) ? $items : [] as $item ) {
				$term_id = is_object( $item ) && isset( $item->term_id ) ? (int) $item->term_id : (int) $item;
				$term    = $term_id > 0 ? get_term( $term_id, $taxonomy ?: '' ) : null;
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			return [
				'acf_type' => 'taxonomy',
				'taxonomy' => $taxonomy,
				'values'   => $names,
				'single'   => $single,
			];
		}

		if ( 'user' === $type ) {
			// Return format "User Array": one user is an array with an ID, several are a list of them.
			$single = ! is_array( $value ) || isset( $value['ID'] );
			$items  = $single ? [ $value ] : $value;
			$logins = [];
			foreach ( is_array( $items ) ? $items : [] as $item ) {
				if ( is_array( $item ) ) {
					$user_id = (int) ( $item['ID'] ?? 0 );
				} else {
					$user_id = is_object( $item ) && isset( $item->ID ) ? (int) $item->ID : (int) $item;
				}
				$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
				if ( $user ) {
					$logins[] = $user->user_login;
				}
			}
			return [
				'acf_type' => 'user',
				'values'   => $logins,
				'single'   => $single,
			];
		}

		if ( 'wysiwyg' === $type && is_string( $value ) ) {
			return self::export_string_with_media_shortcode_tokens( $value );
		}

		return $value;
	}

	/**
	 * Convert a nested ACF row/group value to portable values using sub-field definitions.
	 *
	 * @param array $row        Native row value.
	 * @param array $sub_fields ACF sub-field definitions.
	 * @return array
	 */
	private static function portable_row_value( array $row, array $sub_fields ) {
		$out = [];

		foreach ( $row as $key => $value ) {
			$field       = self::find_field_object_in_fields( (string) $key, $sub_fields );
			$out[ $key ] = is_array( $field )
				? self::to_portable_value( $value, $field )
				: self::portable_unknown_nested_value( $value );
		}

		return $out;
	}

	/**
	 * ACF formats nested WYSIWYG sub-fields when get_field() loads a repeater/group.
	 * For non-post objects we need raw meta, like the taxonomy exporter path.
	 *
	 * @param string $object_type Object type.
	 * @param string $field_type  ACF field type.
	 * @return bool
	 */
	private static function should_export_raw_nested_acf_value( $object_type, $field_type ) {
		return self::uses_raw_acf_export( $object_type )
			&& in_array( (string) $field_type, [ 'repeater', 'group', 'flexible_content' ], true );
	}

	/**
	 * Object types whose ACF rich text must be exported from raw meta.
	 *
	 * @param string $object_type Object type.
	 * @return bool
	 */
	private static function uses_raw_acf_export( $object_type ) {
		return in_array( sanitize_key( (string) $object_type ), [ 'comment', 'term', 'taxonomy', 'menu', 'nav_menu_item', 'user' ], true );
	}

	/**
	 * Build a native ACF value from raw meta for complex non-post fields.
	 *
	 * @param string $object_type  Object type.
	 * @param int    $object_id    Object ID.
	 * @param array  $field_object ACF field object.
	 * @return mixed
	 */
	private static function get_raw_nested_acf_value( $object_type, $object_id, array $field_object ) {
		$field_name = (string) ( $field_object['name'] ?? '' );
		$field_type = (string) ( $field_object['type'] ?? '' );
		if ( '' === $field_name ) {
			return false;
		}

		if ( 'group' === $field_type ) {
			return self::get_raw_acf_group_value( $object_type, $object_id, $field_name, (array) ( $field_object['sub_fields'] ?? [] ) );
		}

		if ( 'repeater' === $field_type ) {
			$count = absint( self::get_raw_meta_value( $object_type, $object_id, $field_name ) );
			if ( $count <= 0 ) {
				return false;
			}

			$rows = [];
			for ( $index = 0; $index < $count; $index++ ) {
				$rows[] = self::get_raw_acf_group_value( $object_type, $object_id, $field_name . '_' . $index, (array) ( $field_object['sub_fields'] ?? [] ) );
			}
			return $rows;
		}

		if ( 'flexible_content' === $field_type ) {
			$layouts = self::get_raw_meta_value( $object_type, $object_id, $field_name );
			$layouts = is_string( $layouts ) && is_serialized( $layouts ) ? \RockStarLab\ImportExport\Helper\Serialized::maybe( $layouts ) : $layouts;
			if ( ! is_array( $layouts ) ) {
				return false;
			}

			$layout_map = [];
			foreach ( (array) ( $field_object['layouts'] ?? [] ) as $layout ) {
				if ( is_array( $layout ) && ! empty( $layout['name'] ) ) {
					$layout_map[ (string) $layout['name'] ] = (array) ( $layout['sub_fields'] ?? [] );
				}
			}

			$rows = [];
			foreach ( array_values( $layouts ) as $index => $layout_name ) {
				$layout_name          = (string) $layout_name;
				$row                  = self::get_raw_acf_group_value( $object_type, $object_id, $field_name . '_' . $index, $layout_map[ $layout_name ] ?? [] );
				$row['acf_fc_layout'] = $layout_name;
				$rows[]               = $row;
			}
			return $rows;
		}

		return false;
	}

	/**
	 * Read raw values for sub-fields stored under a common ACF meta prefix.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @param string $meta_prefix Meta key prefix.
	 * @param array  $sub_fields  ACF sub-fields.
	 * @return array
	 */
	private static function get_raw_acf_group_value( $object_type, $object_id, $meta_prefix, array $sub_fields ) {
		$row = [];

		foreach ( $sub_fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			$name = (string) ( $field['name'] ?? '' );
			$type = (string) ( $field['type'] ?? '' );
			if ( in_array( $type, [ 'accordion', 'tab', 'message' ], true ) ) {
				foreach ( self::get_raw_acf_group_value( $object_type, $object_id, $meta_prefix, (array) ( $field['sub_fields'] ?? [] ) ) as $child_name => $child_value ) {
					$row[ $child_name ] = $child_value;
				}
				continue;
			}

			if ( '' === $name ) {
				continue;
			}

			$key = $meta_prefix . '_' . $name;
			if ( 'group' === $type ) {
				$row[ $name ] = self::get_raw_acf_group_value( $object_type, $object_id, $key, (array) ( $field['sub_fields'] ?? [] ) );
				continue;
			}

			if ( 'repeater' === $type ) {
				$count = absint( self::get_raw_meta_value( $object_type, $object_id, $key ) );
				$rows  = [];
				for ( $index = 0; $index < $count; $index++ ) {
					$rows[] = self::get_raw_acf_group_value( $object_type, $object_id, $key . '_' . $index, (array) ( $field['sub_fields'] ?? [] ) );
				}
				$row[ $name ] = $rows;
				continue;
			}

			if ( 'flexible_content' === $type ) {
				$row[ $name ] = self::get_raw_nested_acf_value(
					$object_type,
					$object_id,
					array_merge( $field, [ 'name' => $key ] )
				);
				continue;
			}

			$value = self::get_raw_meta_value( $object_type, $object_id, $key );
			if ( is_string( $value ) && is_serialized( $value ) ) {
				$value = \RockStarLab\ImportExport\Helper\Serialized::maybe( $value );
			}

			$row[ $name ] = $value;
		}

		return $row;
	}

	/**
	 * Best-effort portable conversion for nested values without field definitions.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function portable_unknown_nested_value( $value ) {
		$url = self::media_url_from_value( $value );
		if ( is_string( $url ) && \RockStarLab\ImportExport\Helper\Content_Sync_Media::is_valid_url( $url ) ) {
			return $url;
		}

		if ( is_array( $value ) ) {
			$out = [];
			foreach ( $value as $key => $child ) {
				$out[ $key ] = self::portable_unknown_nested_value( $child );
			}
			return $out;
		}

		return $value;
	}

	/**
	 * Convert portable ACF value to native value.
	 *
	 * @param mixed $value        Exported value.
	 * @param array $field_object Field object.
	 * @param int   $parent_id    Parent post/attachment id for media imports.
	 * @return mixed
	 */
	private static function from_portable_value( $value, array $field_object, $parent_id = 0 ) {
		$value = self::maybe_decode( $value );
		$type  = (string) ( $field_object['type'] ?? '' );

		if ( 'icon_picker' === $type ) {
			if ( is_array( $value ) ) {
				return [
					'type'  => (string) ( $value['type'] ?? '' ),
					'value' => (string) ( $value['value'] ?? '' ),
				];
			}

			return [
				'type'  => '' === (string) $value ? '' : 'dashicons',
				'value' => (string) $value,
			];
		}

		if ( is_array( $value ) && isset( $value['acf_type'] ) ) {
			switch ( $value['acf_type'] ) {
				case 'media_shortcode':
				case 'gallery_shortcode':
					return self::resolve_media_shortcode_token_value( $value, $parent_id );
				case 'gallery':
					$ids = [];
					foreach ( (array) ( $value['values'] ?? [] ) as $url ) {
						$id = self::attachment_id_from_value( $url, $parent_id );
						if ( $id > 0 ) {
							$ids[] = $id;
						}
					}
					return $ids;
				case 'relation':
					$ids = [];
					foreach ( (array) ( $value['values'] ?? [] ) as $ref ) {
						$id = self::post_id_from_portable_ref( $ref, $parent_id, (array) ( $field_object['post_type'] ?? [] ) );
						if ( $id > 0 ) {
							$ids[] = $id;
						}
					}
					return ! empty( $value['single'] ) ? ( $ids[0] ?? 0 ) : $ids;
				case 'taxonomy':
					$ids      = [];
					$taxonomy = (string) ( $value['taxonomy'] ?? ( $field_object['taxonomy'] ?? '' ) );
					foreach ( (array) ( $value['values'] ?? [] ) as $term_name ) {
						// Post exports describe each term as {name, slug, taxonomy}; other exports use the name.
						if ( is_array( $term_name ) ) {
							$term_taxonomy = (string) ( $term_name['taxonomy'] ?? $taxonomy );
							$by_slug       = isset( $term_name['slug'] ) && '' !== (string) $term_name['slug'] && taxonomy_exists( $term_taxonomy ) ? get_term_by( 'slug', (string) $term_name['slug'], $term_taxonomy ) : false;
							$term_id       = $by_slug && ! is_wp_error( $by_slug ) ? (int) $by_slug->term_id : self::term_id_from_name( (string) ( $term_name['name'] ?? '' ), $term_taxonomy );
						} else {
							$term_id = self::term_id_from_name( (string) $term_name, $taxonomy );
						}
						if ( $term_id > 0 ) {
							$ids[] = $term_id;
						}
					}
					return ! empty( $value['single'] ) ? ( $ids[0] ?? 0 ) : $ids;
				case 'user':
					$ids = [];
					foreach ( (array) ( $value['values'] ?? [] ) as $login ) {
						$user = get_user_by( 'login', (string) $login );
						if ( ! $user ) {
							$user = get_user_by( 'email', (string) $login );
						}
						if ( $user ) {
							$ids[] = (int) $user->ID;
						}
					}
					// Older exports marked a single user of the "User Array" return format as a list.
					return ! empty( $value['single'] ) || ( 'user' === $type && empty( $field_object['multiple'] ) ) ? ( $ids[0] ?? 0 ) : $ids;
				case 'repeater':
					$rows = [];
					foreach ( (array) ( $value['rows'] ?? [] ) as $row ) {
						$rows[] = self::native_row_value( is_array( $row ) ? $row : [], (array) ( $field_object['sub_fields'] ?? [] ), $parent_id );
					}
					return $rows;
				case 'group':
					return self::native_row_value( is_array( $value['value'] ?? null ) ? $value['value'] : [], (array) ( $field_object['sub_fields'] ?? [] ), $parent_id );
				case 'flexible_content':
					$layout_map = [];
					foreach ( (array) ( $field_object['layouts'] ?? [] ) as $layout ) {
						if ( is_array( $layout ) && ! empty( $layout['name'] ) ) {
							$layout_map[ (string) $layout['name'] ] = (array) ( $layout['sub_fields'] ?? [] );
						}
					}

					$rows = [];
					foreach ( (array) ( $value['rows'] ?? [] ) as $row ) {
						$layout_name                 = is_array( $row ) ? (string) ( $row['layout'] ?? '' ) : '';
						$native_row                  = self::native_row_value( is_array( $row['value'] ?? null ) ? $row['value'] : [], $layout_map[ $layout_name ] ?? [], $parent_id );
						$native_row['acf_fc_layout'] = $layout_name;
						$rows[]                      = $native_row;
					}
					return $rows;
			}
		}

		if ( in_array( $type, [ 'select', 'checkbox', 'radio', 'button_group', 'true_false', 'date_picker', 'date_time_picker', 'time_picker' ], true ) ) {
			return self::stored_choice_or_date( $value, $field_object );
		}

		if ( in_array( $type, [ 'image', 'file' ], true ) ) {
			$id = self::attachment_id_from_value( $value, $parent_id );
			return $id > 0 ? $id : $value;
		}

		if ( 'gallery' === $type ) {
			$values = is_array( $value ) ? $value : array_filter( array_map( 'trim', explode( ',', (string) $value ) ) );
			$ids    = [];
			foreach ( $values as $item ) {
				$id = self::attachment_id_from_value( $item, $parent_id );
				if ( $id > 0 ) {
					$ids[] = $id;
				}
			}
			return $ids;
		}

		if ( is_string( $value ) && '' !== $value && ( 'wysiwyg' === $type || false !== stripos( $value, '<img' ) || false !== stripos( $value, 'srcset=' ) || false !== stripos( $value, '<a' ) || false !== stripos( $value, '[[RSL_IE:' ) || false !== stripos( $value, '[gallery' ) || false !== stripos( $value, '[playlist' ) ) ) {
			return self::replace_media_urls_in_html( $value, $parent_id );
		}

		// Spreadsheet cells for users, terms, comments, media and products: a post object or
		// relationship given as slug/path, title, ID or URL (comma separated for several), a
		// taxonomy field as term names or slugs, a user field as login, email or ID. Before,
		// the text itself was saved (a user's "page" field held "news" instead of the page ID).
		if ( is_string( $value ) && '' !== trim( $value ) && ! is_numeric( trim( $value ) ) && in_array( $type, [ 'post_object', 'relationship', 'page_link', 'taxonomy', 'user' ], true ) ) {
			$trimmed = trim( $value );
			if ( '[' !== $trimmed[0] && '{' !== $trimmed[0] ) {
				$multiple = 'relationship' === $type || ! empty( $field_object['multiple'] ) || ( 'taxonomy' === $type && in_array( (string) ( $field_object['field_type'] ?? '' ), [ 'checkbox', 'multi_select' ], true ) );
				$parts    = $multiple ? array_values( array_filter( array_map( 'trim', explode( ',', $trimmed ) ), 'strlen' ) ) : [ $trimmed ];
				$ids      = [];
				foreach ( $parts as $part ) {
					if ( 'taxonomy' === $type ) {
						$tax  = (string) ( $field_object['taxonomy'] ?? '' );
						$term = taxonomy_exists( $tax ) ? get_term_by( 'slug', sanitize_title( $part ), $tax ) : false;
						$id   = $term && ! is_wp_error( $term ) ? (int) $term->term_id : self::term_id_from_name( $part, $tax );
					} elseif ( 'user' === $type ) {
						$user = get_user_by( 'login', $part );
						if ( ! $user ) {
							$user = get_user_by( 'email', $part );
						}
						$id = $user ? (int) $user->ID : 0;
					} else {
						$id = self::post_id_from_cell( $part, (array) ( $field_object['post_type'] ?? [] ) );
					}
					if ( $id > 0 ) {
						$ids[] = $id;
					}
				}
				if ( ! $ids && 'page_link' === $type ) {
					return $value; // Page Link can store a URL (archive pages) as it is.
				}
				return $multiple ? $ids : ( $ids[0] ?? '' );
			}
		}

		// Post exports write repeater/group/flexible values as plain rows keyed by sub-field name
		// (no acf_type wrapper). Convert them with the sub-field definitions so nested relations,
		// users and terms become IDs again (without them a post object inside a row became 0).
		if ( is_array( $value ) && 'repeater' === $type && ( array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) ) ) {
			$rows = [];
			foreach ( $value as $row ) {
				$rows[] = is_array( $row ) ? self::native_row_value( $row, (array) ( $field_object['sub_fields'] ?? [] ), $parent_id ) : $row;
			}
			return $rows;
		}
		if ( is_array( $value ) && 'group' === $type ) {
			return self::native_row_value( $value, (array) ( $field_object['sub_fields'] ?? [] ), $parent_id );
		}
		if ( is_array( $value ) && 'flexible_content' === $type && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
			$layout_map = [];
			foreach ( (array) ( $field_object['layouts'] ?? [] ) as $layout ) {
				if ( is_array( $layout ) && ! empty( $layout['name'] ) ) {
					$layout_map[ (string) $layout['name'] ] = (array) ( $layout['sub_fields'] ?? [] );
				}
			}
			$rows = [];
			foreach ( $value as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['acf_fc_layout'] ) ) {
					$rows[] = $row;
					continue;
				}
				$layout_name                 = (string) $row['acf_fc_layout'];
				$fields_only                 = $row;
				unset( $fields_only['acf_fc_layout'] );
				$native_row                  = self::native_row_value( $fields_only, $layout_map[ $layout_name ] ?? [], $parent_id );
				$native_row['acf_fc_layout'] = $layout_name;
				$rows[]                      = $native_row;
			}
			return $rows;
		}

		if ( is_array( $value ) ) {
			return self::native_unknown_nested_value( $value, $parent_id );
		}

		return $value;
	}

	/**
	 * Value ACF stores for a choice, true/false or date field: labels become choice keys, yes/no
	 * becomes 1/0, and a date in the display format of the field becomes the storage format.
	 *
	 * @param mixed $value        Cell or decoded value.
	 * @param array $field_object Field object.
	 * @return mixed
	 */
	private static function stored_choice_or_date( $value, array $field_object ) {
		$type = (string) $field_object['type'];

		if ( in_array( $type, [ 'select', 'checkbox', 'radio', 'button_group' ], true ) ) {
			$choices = is_array( $field_object['choices'] ?? null ) ? $field_object['choices'] : [];
			$map     = static function ( $token ) use ( $choices ) {
				if ( is_array( $token ) ) { // Return format "Both (Array)".
					$token = $token['value'] ?? '';
				}
				if ( ! is_scalar( $token ) || array_key_exists( (string) $token, $choices ) ) {
					return $token;
				}
				foreach ( $choices as $key => $label ) {
					if ( 0 === strcasecmp( (string) $label, trim( (string) $token ) ) || 0 === strcasecmp( (string) $key, trim( (string) $token ) ) ) {
						return (string) $key;
					}
				}
				return $token;
			};
			$multiple = 'checkbox' === $type || ( 'select' === $type && ! empty( $field_object['multiple'] ) );
			if ( is_array( $value ) ) {
				return isset( $value['value'] ) ? ( $multiple ? [ $map( $value ) ] : $map( $value ) ) : array_map( $map, $value );
			}
			if ( ! $multiple || ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
				return $map( $value );
			}
			$one = $map( $value );
			if ( array_key_exists( (string) $one, $choices ) ) {
				return [ $one ];
			}
			$tokens = preg_split( preg_match( '/[|\n]/', (string) $value ) ? '/\s*[|\n]+\s*/' : '/\s*,\s*/', trim( (string) $value ) );
			return array_values( array_unique( array_map( $map, array_filter( (array) $tokens, 'strlen' ) ) ) );
		}

		if ( ! is_scalar( $value ) || is_bool( $value ) || '' === trim( (string) $value ) ) {
			return $value;
		}
		$text = trim( (string) $value );

		if ( 'true_false' === $type ) {
			return self::yes_no_value( $text ) ?? $value;
		}

		$formats = [
			'date_picker'      => [ 'Ymd', 'Y-m-d' ],
			'date_time_picker' => [ 'Y-m-d H:i:s', 'Y-m-d H:i' ],
			'time_picker'      => [ 'H:i:s', 'H:i' ],
		][ $type ];
		$output  = $formats[0];
		foreach ( array_filter( array_merge( $formats, [ $field_object['return_format'] ?? '', $field_object['display_format'] ?? '' ] ) ) as $format ) {
			$date   = \DateTime::createFromFormat( '!' . $format, $text );
			$errors = \DateTime::getLastErrors();
			if ( $date && ( ! $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ) {
				return $date->format( $output );
			}
		}
		$time = strtotime( \RockStarLab\ImportExport\Model\Import\Post_Importer::normalize_numeric_date( $text ) );
		return false !== $time ? gmdate( $output, $time ) : $value;
	}

	/**
	 * Convert nested portable row/group values back to native values.
	 *
	 * @param array $row        Portable row value.
	 * @param array $sub_fields ACF sub-field definitions.
	 * @param int   $parent_id  Media parent ID.
	 * @return array
	 */
	private static function native_row_value( array $row, array $sub_fields, $parent_id = 0 ) {
		$out = [];

		foreach ( $row as $key => $value ) {
			$field       = self::find_field_object_in_fields( (string) $key, $sub_fields );
			$out[ $key ] = is_array( $field )
				? self::from_portable_value( $value, $field, $parent_id )
				: self::native_unknown_nested_value( $value, $parent_id );
		}

		return $out;
	}

	/**
	 * Best-effort nested media import for values without field definitions.
	 *
	 * @param mixed $value     Value.
	 * @param int   $parent_id Media parent ID.
	 * @return mixed
	 */
	private static function native_unknown_nested_value( $value, $parent_id = 0 ) {
		$value = self::maybe_decode( $value );

		if ( is_string( $value ) && \RockStarLab\ImportExport\Helper\Content_Sync_Media::is_valid_url( $value ) ) {
			$id = self::attachment_id_from_value( $value, $parent_id );
			return $id > 0 ? $id : $value;
		}

		if ( is_array( $value ) ) {
			if ( isset( $value['url'] ) && is_string( $value['url'] ) ) {
				$id = self::attachment_id_from_value( $value['url'], $parent_id );
				return $id > 0 ? $id : $value;
			}

			$out = [];
			foreach ( $value as $key => $child ) {
				$out[ $key ] = self::native_unknown_nested_value( $child, $parent_id );
			}
			return $out;
		}

		return $value;
	}

	/**
	 * Decode JSON/serialized values.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function maybe_decode( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$trimmed = trim( $value );
		if ( '' === $trimmed ) {
			return $value;
		}

		if ( is_serialized( $trimmed ) ) {
			return \RockStarLab\ImportExport\Helper\Serialized::maybe( $trimmed );
		}

		if ( in_array( $trimmed[0], [ '{', '[' ], true ) ) {
			$decoded = json_decode( $trimmed, true );
			if ( JSON_ERROR_NONE === json_last_error() ) {
				return $decoded;
			}
		}

		return $value;
	}

	private static function media_url_from_value( $value ) {
		if ( is_numeric( $value ) ) {
			$url = wp_get_attachment_url( (int) $value );
			return $url ? $url : '';
		}
		if ( is_array( $value ) ) {
			if ( isset( $value['url'] ) && is_string( $value['url'] ) ) {
				return $value['url'];
			}
			foreach ( [ 'ID', 'id' ] as $key ) {
				if ( isset( $value[ $key ] ) && is_numeric( $value[ $key ] ) ) {
					$url = wp_get_attachment_url( (int) $value[ $key ] );
					return $url ? $url : '';
				}
			}
		}
		if ( is_object( $value ) && isset( $value->ID ) ) {
			$url = wp_get_attachment_url( (int) $value->ID );
			return $url ? $url : '';
		}
		return is_string( $value ) ? $value : '';
	}

	private static function post_id_from_value( $value ) {
		if ( is_numeric( $value ) ) {
			return absint( $value );
		}
		if ( is_object( $value ) && isset( $value->ID ) ) {
			return absint( $value->ID );
		}
		if ( is_array( $value ) && isset( $value['ID'] ) ) {
			return absint( $value['ID'] );
		}
		return 0;
	}

	/**
	 * A post referenced by a spreadsheet cell: ID, URL of this site, slug/path or exact title.
	 *
	 * @param string $cell       Cell text.
	 * @param array  $post_types Field's post types (empty: all public types).
	 * @return int
	 */
	private static function post_id_from_cell( $cell, array $post_types = [] ) {
		$cell       = trim( (string) $cell );
		$post_types = array_values( array_filter( array_map( 'strval', $post_types ), 'post_type_exists' ) );
		if ( ! $post_types ) {
			$post_types = array_values( get_post_types( [ 'public' => true ] ) );
		}
		if ( ctype_digit( $cell ) ) {
			$id = (int) $cell;
			return in_array( get_post_type( $id ), $post_types, true ) ? $id : 0;
		}
		if ( \RockStarLab\ImportExport\Helper\Content_Sync_Media::is_valid_url( $cell ) ) {
			$id = url_to_postid( $cell );
			if ( $id > 0 ) {
				return $id;
			}
			$cell = trim( (string) \RockStarLab\ImportExport\Helper\Content_Sync_Media::url_path( $cell ), '/' );
		}
		$post = '' !== $cell ? \RockStarLab\ImportExport\Helper\Post_By_Path::find( $cell, $post_types ) : null;
		if ( $post ) {
			return (int) $post->ID;
		}
		$ids = get_posts(
			[
				'post_type'              => $post_types,
				'post_status'            => 'any',
				'title'                  => $cell,
				'posts_per_page'         => 2,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		return 1 === count( $ids ) ? (int) $ids[0] : 0;
	}

	private static function post_id_from_portable_ref( $ref, $parent_id = 0, array $post_types = [] ) {
		if ( is_numeric( $ref ) ) {
			return absint( $ref );
		}
		if ( is_string( $ref ) && \RockStarLab\ImportExport\Helper\Content_Sync_Media::is_valid_url( $ref ) ) {
			return self::attachment_id_from_value( $ref, $parent_id );
		}
		if ( is_string( $ref ) && '' !== $ref ) {
			// Exports store the page path (slug). get_page_by_path() needs real post types:
			// "any" matched nothing, so every relationship/post object value was dropped.
			$post_types = array_values( array_filter( array_map( 'strval', $post_types ), 'post_type_exists' ) );
			if ( ! $post_types ) {
				$post_types = array_values( array_diff( get_post_types(), [ 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'attachment' ] ) );
			}
			$post = \RockStarLab\ImportExport\Helper\Post_By_Path::find( $ref, $post_types );
			return $post ? (int) $post->ID : 0;
		}
		return 0;
	}

	/**
	 * Attachment ID for a media URL of a WordPress site: reuses a file this site already has,
	 * else downloads it. Shared with the field plugins of Field_Providers.
	 *
	 * @param string $url       URL.
	 * @param int    $parent_id Parent of a downloaded file.
	 * @return int 0 when the file could not be found or downloaded.
	 */
	public static function media_id_from_url( $url, $parent_id = 0 ) {
		return (int) self::attachment_id_from_value( (string) $url, (int) $parent_id );
	}

	private static function attachment_id_from_value( $value, $parent_id = 0, $source_attachment_id = 0 ) {
		static $url_to_attachment_cache = [];

		$value = self::maybe_decode( $value );
		if ( is_numeric( $value ) ) {
			$attachment_id = absint( $value );
			if ( $attachment_id > 0 && 'attachment' === get_post_type( $attachment_id ) ) {
				return $attachment_id;
			}

			$mapped_id = self::attachment_id_from_source_attachment_id( $attachment_id );
			return $mapped_id > 0 ? $mapped_id : 0;
		}
		if ( is_array( $value ) ) {
			foreach ( [ 'ID', 'id' ] as $key ) {
				if ( isset( $value[ $key ] ) && is_numeric( $value[ $key ] ) ) {
					return self::attachment_id_from_value( $value[ $key ], $parent_id, $source_attachment_id );
				}
			}
			if ( isset( $value['url'] ) ) {
				$source_id = isset( $value['source_id'] ) ? absint( $value['source_id'] ) : absint( $source_attachment_id );
				return self::attachment_id_from_value( $value['url'], $parent_id, $source_id );
			}
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return 0;
		}
		if ( ! \RockStarLab\ImportExport\Helper\Content_Sync_Media::is_valid_url( $value ) ) {
			return 0;
		}
		$source_url = Content_Sync_Media::canonicalize_import_media_url( $value );
		if ( '' === $source_url || ! Content_Sync_Media::is_wordpress_uploads_url( $source_url ) ) {
			return 0;
		}
		$source_hash = md5( $source_url );
		$existing    = attachment_url_to_postid( $source_url );
		if ( $existing > 0 ) {
			self::store_imported_media_identity( (int) $existing, $source_url, $source_attachment_id );
			return (int) $existing;
		}
		if ( isset( $url_to_attachment_cache[ $source_hash ] ) ) {
			$cached_id = (int) $url_to_attachment_cache[ $source_hash ];
			self::store_imported_media_identity( $cached_id, $source_url, $source_attachment_id );
			return $cached_id;
		}
		$existing_by_source = Content_Sync_Media::attachment_by_source_url_hash( $source_url );
		if ( $existing_by_source > 0 ) {
			self::store_imported_media_identity( $existing_by_source, $source_url, $source_attachment_id );
			$url_to_attachment_cache[ $source_hash ] = $existing_by_source;
			return $existing_by_source;
		}

		$original_attachment_id = Content_Sync_Media::attachment_url_to_original_postid( $source_url );
		if ( $original_attachment_id > 0 ) {
			self::store_imported_media_identity( $original_attachment_id, $source_url, $source_attachment_id );
			$url_to_attachment_cache[ $source_hash ] = $original_attachment_id;
			return $original_attachment_id;
		}

		$existing_by_upload_basename = self::attachment_id_from_upload_basename( $source_url );
		if ( $existing_by_upload_basename > 0 ) {
			if ( ! self::attachment_source_url_matches( $existing_by_upload_basename, $source_url ) ) {
				$existing_by_upload_basename = 0;
			}
		}
		if ( $existing_by_upload_basename > 0 ) {
			self::store_imported_media_identity( $existing_by_upload_basename, $source_url, $source_attachment_id );
			$url_to_attachment_cache[ $source_hash ] = $existing_by_upload_basename;
			return $existing_by_upload_basename;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// Never request this site's own uploads over HTTP from inside an import: the request
		// waits for a free PHP worker (two on many hosts and local tools) and can stall the
		// whole queue until it times out. A file that is on disk is read directly; a missing
		// one is left to the content media pass, which resolves it from its original address.
		$own_uploads = wp_upload_dir();
		if ( 0 === strpos( $source_url, (string) $own_uploads['baseurl'] ) ) {
			$relative = ltrim( rawurldecode( (string) substr( (string) \RockStarLab\ImportExport\Helper\Content_Sync_Media::url_path( $source_url ), strlen( (string) \RockStarLab\ImportExport\Helper\Content_Sync_Media::url_path( (string) $own_uploads['baseurl'] ) ) ) ), '/' );
			$local    = ( '' !== $relative && false === strpos( $relative, '..' ) ) ? trailingslashit( $own_uploads['basedir'] ) . $relative : '';
			if ( '' === $local || ! is_file( $local ) ) {
				return 0;
			}
			$tmp = wp_tempnam( basename( $local ) );
			if ( ! $tmp || ! copy( $local, $tmp ) ) {
				return 0;
			}
		} else {
			$tmp = Media_Download::fetch( $source_url, 30 );
		}
		if ( is_wp_error( $tmp ) ) {
			return 0;
		}

		if ( class_exists( Media_Hash::class ) ) {
			$file_hash = md5_file( $tmp );
			if ( is_string( $file_hash ) && '' !== $file_hash ) {
				$existing_by_hash = Media_Hash::get_attachment_by_hash( $file_hash, true );
				if ( $existing_by_hash > 0 ) {
					wp_delete_file( $tmp );
					self::store_imported_media_identity( (int) $existing_by_hash, $source_url, $source_attachment_id );
					$url_to_attachment_cache[ $source_hash ] = (int) $existing_by_hash;
					return (int) $existing_by_hash;
				}
			}
		}

		$file = [
			'name'     => rawurldecode( wp_basename( (string) \RockStarLab\ImportExport\Helper\Content_Sync_Media::url_path( $source_url ) ) ),
			'tmp_name' => $tmp,
		];

		$extension           = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		// An SVG can carry scripts: it is uploaded only after it was cleaned.
		if ( 'svg' === $extension && ( ! \RockStarLab\ImportExport\Service\Sync_SVG::available() || ! \RockStarLab\ImportExport\Service\Sync_SVG::sanitize( $tmp, $file['name'] ) ) ) {
			wp_delete_file( $tmp );
			return 0;
		}
		$upload_mimes_filter = self::get_sideload_mimes_filter( $extension );
		if ( is_callable( $upload_mimes_filter ) ) {
			add_filter( 'upload_mimes', $upload_mimes_filter );
		}

		$id = media_handle_sideload( $file, absint( $parent_id ) );

		if ( is_callable( $upload_mimes_filter ) ) {
			remove_filter( 'upload_mimes', $upload_mimes_filter );
		}

		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return 0;
		}

			self::store_imported_media_identity( (int) $id, $source_url, $source_attachment_id );
		if ( class_exists( '\RockStarLab\ImportExport\Helper\Media_Hash' ) ) {
			Media_Hash::get_or_create_hash( (int) $id );
		}

		$url_to_attachment_cache[ $source_hash ] = (int) $id;

		return (int) $id;
	}

	/**
	 * Return a narrowly scoped mime allow-list callback for media sideloads.
	 *
	 * @param string $extension File extension.
	 * @return callable|null
	 */
	private static function get_sideload_mimes_filter( $extension ) {
		$extension = strtolower( sanitize_key( (string) $extension ) );
		$mimes     = array(
			'svg'  => 'image/svg+xml',
			'avif' => 'image/avif',
			'webp' => 'image/webp',
		);

		if ( ! isset( $mimes[ $extension ] ) ) {
			return null;
		}

		return static function ( $allowed_mimes ) use ( $extension, $mimes ) {
			$allowed_mimes[ $extension ] = $mimes[ $extension ];
			return $allowed_mimes;
		};
	}

	private static function store_imported_media_identity( int $attachment_id, string $source_url = '', int $source_attachment_id = 0 ): void {
		if ( $attachment_id <= 0 ) {
			return;
		}

		$source_url = Content_Sync_Media::canonicalize_import_media_url( $source_url );
		if ( '' !== $source_url ) {
			update_post_meta( $attachment_id, 'rsl_ie_source_url', $source_url );
			update_post_meta( $attachment_id, 'rsl_ie_source_url_hash', md5( $source_url ) );
		}

		if ( $source_attachment_id > 0 ) {
			self::add_unique_attachment_source_meta( $attachment_id, '_rsl_ie_source_attachment_id', absint( $source_attachment_id ) );
			self::add_unique_attachment_source_meta( $attachment_id, '_rsl_ie_original_attachment_id', absint( $source_attachment_id ) );
		}
	}

	/**
	 * Store an attachment source mapping without overwriting existing mappings.
	 *
	 * @param int    $attachment_id Local attachment ID.
	 * @param string $meta_key      Source mapping meta key.
	 * @param int    $source_id     Source attachment ID.
	 * @return void
	 */
	private static function add_unique_attachment_source_meta( int $attachment_id, string $meta_key, int $source_id ): void {
		$attachment_id = absint( $attachment_id );
		$source_id     = absint( $source_id );

		if ( $attachment_id <= 0 || $source_id <= 0 ) {
			return;
		}

		$existing_values = array_map( 'absint', (array) get_post_meta( $attachment_id, $meta_key, false ) );
		if ( in_array( $source_id, $existing_values, true ) ) {
			return;
		}

		add_post_meta( $attachment_id, $meta_key, $source_id, false );
	}

	/**
	 * Find an attachment previously imported from a source attachment ID.
	 *
	 * @param int $source_attachment_id Source-site attachment ID.
	 * @return int Local attachment ID or 0.
	 */
	private static function attachment_id_from_source_attachment_id( $source_attachment_id ) {
		global $wpdb;

		$source_attachment_id = absint( $source_attachment_id );
		if ( $source_attachment_id <= 0 ) {
			return 0;
		}

		$attachment_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1",
				'_rsl_ie_source_attachment_id',
				$source_attachment_id
			)
		);

		return $attachment_id && 'attachment' === get_post_type( (int) $attachment_id ) ? absint( $attachment_id ) : 0;
	}

	/**
	 * Find a local attachment by uploads URL basename before downloading.
	 *
	 * @param string $url Source URL.
	 * @return int Attachment ID or 0.
	 */
	private static function attachment_id_from_upload_basename( string $url ): int {
		if ( ! self::is_wordpress_upload_url( $url ) ) {
			return 0;
		}

		$filename = rawurldecode( wp_basename( (string) \RockStarLab\ImportExport\Helper\Content_Sync_Media::url_path( $url ) ) );
		if ( '' === $filename ) {
			return 0;
		}

		global $wpdb;

		$attachment_id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT post_id
				 FROM {$wpdb->postmeta}
				 WHERE meta_key = '_wp_attached_file'
				   AND (meta_value = %s OR meta_value LIKE %s)
				 LIMIT 1",
				$filename,
				'%/' . $wpdb->esc_like( $filename )
			)
		);

		return $attachment_id && 'attachment' === get_post_type( (int) $attachment_id ) ? absint( $attachment_id ) : 0;
	}

	/**
	 * Check whether an existing attachment belongs to the same source URL.
	 *
	 * @param int    $attachment_id Existing attachment ID.
	 * @param string $source_url    Source URL.
	 * @return bool
	 */
	private static function attachment_source_url_matches( int $attachment_id, string $source_url ): bool {
		$existing_source_url = get_post_meta( $attachment_id, 'rsl_ie_source_url', true );
		if ( ! is_string( $existing_source_url ) || '' === $existing_source_url ) {
			return true;
		}

		$existing_source_url = Content_Sync_Media::canonicalize_import_media_url( $existing_source_url );
		$source_url          = Content_Sync_Media::canonicalize_import_media_url( $source_url );

		return '' !== $existing_source_url && $existing_source_url === $source_url;
	}

		/**
		 * Replace media URLs in HTML/WYSIWYG values with local media library URLs.
		 *
		 * @param string $html      HTML value.
		 * @param int    $parent_id Parent object ID.
		 * @return string
		 */
	public static function replace_media_urls_in_html( $html, $parent_id = 0 ) {
		// Raw [gallery ids] from the source are remapped first; shortcodes rebuilt from portable
		// tokens already hold local IDs and must not be remapped again (a local ID that equals an
		// old source ID pointed the gallery at an unrelated image).
		$html = self::remap_media_shortcode_source_ids( $html );
		$html = self::resolve_media_shortcode_tokens_in_string( $html, $parent_id );

		$html = preg_replace_callback(
			'/<img\b[^>]*>/i',
			static function ( $matches ) use ( $parent_id ) {
				$tag = self::replace_media_url_attribute( $matches[0], 'src', $parent_id );
				return false === stripos( $tag, 'srcset=' ) ? $tag : self::add_local_srcset( $tag );
			},
			$html
		);

		return preg_replace_callback(
			'/<a\b[^>]*>/i',
			static function ( $matches ) use ( $parent_id ) {
				return self::replace_media_url_attribute( $matches[0], 'href', $parent_id );
			},
			$html
		);
	}

	/**
	 * Point the srcset of an <img> whose src is a file of this site at that attachment's sizes.
	 * The source site's srcset is not valid here; without a new one an image that has no
	 * wp-image-N class (page builder HTML) loses its responsive sizes for good. An existing
	 * srcset/sizes is rewritten in place; when no local sizes exist both are removed.
	 *
	 * @param string $tag <img> tag.
	 * @return string
	 */
	public static function add_local_srcset( string $tag ): string {
		$strip = static function ( $t ) {
			$t = (string) preg_replace( '/\s+srcset=(["\'])(?:(?!\1).)*\1/i', '', $t );
			return (string) preg_replace( '/\s+sizes=(["\'])(?:(?!\1).)*\1/i', '', $t );
		};
		if ( ! preg_match( '/\ssrc=(["\'])((?:(?!\1).)+)\1/i', $tag, $src ) ) {
			return $strip( $tag );
		}
		$uploads = untrailingslashit( (string) ( wp_upload_dir()['baseurl'] ?? '' ) );
		$url     = html_entity_decode( $src[2] );
		$srcset  = '';
		$sizes   = '';
		if ( '' !== $uploads && 0 === strpos( $url, $uploads . '/' ) ) {
			$attachment_id = (int) attachment_url_to_postid( $url );
			if ( ! $attachment_id ) {
				$attachment_id = (int) attachment_url_to_postid( (string) preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $url ) );
			}
			$width  = preg_match( '/\swidth=["\']?(\d+)/i', $tag, $w ) ? (int) $w[1] : 0;
			$height = preg_match( '/\sheight=["\']?(\d+)/i', $tag, $h ) ? (int) $h[1] : 0;
			$meta   = $attachment_id ? wp_get_attachment_metadata( $attachment_id ) : false;
			if ( is_array( $meta ) && $width > 0 && $height > 0 ) {
				$srcset = (string) wp_calculate_image_srcset( [ $width, $height ], $url, $meta, $attachment_id );
				$sizes  = '' !== $srcset ? (string) wp_calculate_image_sizes( [ $width, $height ], $url, $meta, $attachment_id ) : '';
			}
		}
		if ( '' === $srcset ) {
			return $strip( $tag );
		}
		$set = static function ( $t, $name, $value, $after ) {
			$attr = $name . '="' . esc_attr( $value ) . '"';
			if ( preg_match( '/\s' . $name . '=(["\'])(?:(?!\1).)*\1/i', $t ) ) {
				return (string) preg_replace_callback( '/(\s)' . $name . '=(["\'])(?:(?!\2).)*\2/i', static function ( $m ) use ( $attr ) { return $m[1] . $attr; }, $t, 1 );
			}
			return (string) preg_replace_callback( '/\s' . $after . '=(["\'])(?:(?!\1).)*\1/i', static function ( $m ) use ( $attr ) { return $m[0] . ' ' . $attr; }, $t, 1 );
		};
		$tag = $set( $tag, 'srcset', $srcset, 'src' );
		if ( '' !== $sizes ) {
			$tag = $set( $tag, 'sizes', $sizes, 'srcset' );
		}
		return $tag;
	}

	/**
	 * Portable form of a comment meta value that holds an ACF image, file or gallery field.
	 * The raw attachment IDs mean nothing on another site; the files' URLs do.
	 *
	 * @param int    $comment_id Comment ID.
	 * @param string $key        Meta key.
	 * @param mixed  $value      Meta value.
	 * @return mixed The value itself, or {acf_type: media_meta, type, items: [{source_id, url}]}.
	 */
	public static function export_comment_media_meta( int $comment_id, string $key, $value ) {
		if ( ! function_exists( 'acf_get_field' ) || '' === $key ) {
			return $value;
		}
		$field_key = get_comment_meta( $comment_id, '_' . $key, true );
		$field     = is_string( $field_key ) && 0 === strpos( $field_key, 'field_' ) ? acf_get_field( $field_key ) : false;
		$type      = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
		if ( ! in_array( $type, [ 'image', 'file', 'gallery' ], true ) ) {
			return $value;
		}
		$items = [];
		foreach ( 'gallery' === $type ? (array) $value : [ $value ] as $id ) {
			$url = self::media_url_from_value( $id );
			if ( '' !== $url && is_numeric( $id ) ) {
				$items[] = [
					'source_id' => (int) $id,
					'url'       => $url,
				];
			}
		}
		if ( empty( $items ) ) {
			return $value;
		}
		return [
			'acf_type' => 'media_meta',
			'type'     => $type,
			'items'    => $items,
		];
	}

	/**
	 * Local attachment ID(s) for a value written by export_comment_media_meta().
	 *
	 * @param mixed $value     Imported meta value.
	 * @param int   $parent_id Parent for downloaded media.
	 * @return mixed|null Null when the value is not such a payload.
	 */
	public static function import_media_meta( $value, $parent_id = 0 ) {
		if ( ! is_array( $value ) || 'media_meta' !== ( $value['acf_type'] ?? '' ) ) {
			return null;
		}
		$ids = [];
		foreach ( (array) ( $value['items'] ?? [] ) as $item ) {
			$id = is_array( $item ) ? self::attachment_id_from_value( $item, $parent_id ) : 0;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return 'gallery' === ( $value['type'] ?? '' ) ? $ids : (string) ( $ids[0] ?? '' );
	}

	/**
	 * Replace media shortcode IDs with portable attachment payloads.
	 *
	 * @param string $value Value that may contain gallery/playlist shortcodes.
	 * @return string
	 */
	public static function export_string_with_media_shortcode_tokens( string $value ): string {
		if ( false === stripos( $value, '[gallery' ) && false === stripos( $value, '[playlist' ) ) {
			return $value;
		}

		return preg_replace_callback(
			'/\\[(gallery|playlist)\\b[^\\]]*\\]/i',
			static function ( array $matches ) {
				$shortcode = (string) ( $matches[0] ?? '' );
				$tag       = strtolower( (string) ( $matches[1] ?? '' ) );
				if ( '' === $shortcode || ! preg_match( '/\\bids=(["\'])([^"\']+)\\1/i', $shortcode, $ids_match ) ) {
					return $shortcode;
				}

				$ids = array_filter( array_map( 'absint', preg_split( '/\\s*,\\s*/', (string) ( $ids_match[2] ?? '' ) ) ?: [] ) );
				if ( empty( $ids ) ) {
					return $shortcode;
				}

				$items = [];
				foreach ( $ids as $attachment_id ) {
					$url = wp_get_attachment_url( (int) $attachment_id );
					if ( ! $url ) {
						continue;
					}

					$items[] = [
						'source_id'   => (int) $attachment_id,
						'url'         => $url,
						'title'       => get_the_title( (int) $attachment_id ),
						'caption'     => (string) wp_get_attachment_caption( (int) $attachment_id ),
						'description' => (string) get_post_field( 'post_content', (int) $attachment_id ),
						'alt'         => (string) get_post_meta( (int) $attachment_id, '_wp_attachment_image_alt', true ),
						'menu_order'  => (int) get_post_field( 'menu_order', (int) $attachment_id ),
					];
				}

				if ( empty( $items ) ) {
					return $shortcode;
				}

				$payload = [
					'acf_type'  => 'media_shortcode',
					'shortcode' => $shortcode,
					'tag'       => $tag,
					'items'     => array_values( $items ),
				];
				$json    = wp_json_encode( $payload );
				$token   = base64_encode( $json ? $json : '' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

				return '' !== $token ? '[[RSL_IE:' . $token . ']]' : $shortcode;
			},
			$value
		);
	}

	/**
	 * Extract source attachment IDs from portable media shortcode tokens.
	 *
	 * @param string $value Value that may contain media shortcode tokens.
	 * @return array
	 */
	public static function extract_media_shortcode_token_source_ids( string $value ): array {
		$ids = [];

		if ( false === strpos( $value, '[[RSL_IE:' ) ) {
			return $ids;
		}

		if ( ! preg_match_all( '/\[\[RSL_IE:([A-Za-z0-9+\/=]+)\]\]/', $value, $matches ) ) {
			return $ids;
		}

		foreach ( $matches[1] as $encoded ) {
			$json = base64_decode( (string) $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $json || '' === $json ) {
				continue;
			}

			$payload  = json_decode( $json, true );
			$acf_type = is_array( $payload ) ? (string) ( $payload['acf_type'] ?? '' ) : '';
			if ( ! is_array( $payload ) || ! in_array( $acf_type, [ 'gallery_shortcode', 'media_shortcode' ], true ) ) {
				continue;
			}

			foreach ( (array) ( $payload['items'] ?? [] ) as $item ) {
				if ( is_array( $item ) && ! empty( $item['source_id'] ) ) {
					$ids[] = absint( $item['source_id'] );
				}
			}
		}

		return array_values( array_filter( array_unique( $ids ) ) );
	}

	/**
	 * Resolve a decoded media shortcode payload to a local shortcode.
	 *
	 * @param array $payload   Decoded payload.
	 * @param int   $parent_id Attachment parent.
	 * @return string
	 */
	private static function resolve_media_shortcode_token_value( array $payload, $parent_id = 0 ): string {
		$shortcode = (string) ( $payload['shortcode'] ?? '' );
		$items     = $payload['items'] ?? [];
		$urls      = $payload['urls'] ?? [];
		if ( empty( $items ) && is_array( $urls ) ) {
			$items = array_map(
				static function ( $url ) {
					return [ 'url' => $url ];
				},
				$urls
			);
		}

		if ( '' === $shortcode || ! is_array( $items ) ) {
			return $shortcode;
		}

		$new_ids = [];
		foreach ( $items as $item ) {
			$url = is_array( $item ) ? (string) ( $item['url'] ?? '' ) : (string) $item;
			$id  = self::attachment_id_from_value( $url, $parent_id, is_array( $item ) ? absint( $item['source_id'] ?? 0 ) : 0 );
			if ( $id > 0 ) {
				$new_ids[] = $id;
			}
		}

		if ( empty( $new_ids ) ) {
			return $shortcode;
		}

		return self::replace_shortcode_ids_attribute( $shortcode, $new_ids );
	}

	/**
	 * Resolve media shortcode tokens embedded in an HTML/WYSIWYG string.
	 *
	 * @param string $value     String value.
	 * @param int    $parent_id Attachment parent.
	 * @return string
	 */
	private static function resolve_media_shortcode_tokens_in_string( string $value, $parent_id = 0 ): string {
		if ( false === strpos( $value, '[[RSL_IE:' ) ) {
			return $value;
		}

		return preg_replace_callback(
			'/\\[\\[RSL_IE:([A-Za-z0-9+\\/=]+)\\]\\]/',
			static function ( array $matches ) use ( $parent_id ) {
				$json = base64_decode( (string) ( $matches[1] ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				if ( false === $json || '' === $json ) {
					return $matches[0] ?? '';
				}

				$payload  = json_decode( $json, true );
				$acf_type = is_array( $payload ) ? (string) ( $payload['acf_type'] ?? '' ) : '';
				if ( ! is_array( $payload ) || ! in_array( $acf_type, [ 'gallery_shortcode', 'media_shortcode' ], true ) ) {
					return $matches[0] ?? '';
				}

				$resolved = self::resolve_media_shortcode_token_value( $payload, $parent_id );
				return '' !== $resolved ? $resolved : ( $matches[0] ?? '' );
			},
			$value
		);
	}

	/**
	 * Best-effort remap for raw source-site media shortcode IDs.
	 *
	 * @param string $value Value that may contain gallery/playlist shortcodes.
	 * @return string
	 */
	private static function remap_media_shortcode_source_ids( string $value ): string {
		if ( false === stripos( $value, '[gallery' ) && false === stripos( $value, '[playlist' ) ) {
			return $value;
		}

		return preg_replace_callback(
			'/\\[(gallery|playlist)\\b[^\\]]*\\]/i',
			static function ( array $matches ) {
				$shortcode = (string) ( $matches[0] ?? '' );
				if ( '' === $shortcode || ! preg_match( '/\\bids=(["\'])([^"\']+)\\1/i', $shortcode, $ids_match ) ) {
					return $shortcode;
				}

				$source_ids = array_filter( array_map( 'absint', preg_split( '/\\s*,\\s*/', (string) ( $ids_match[2] ?? '' ) ) ?: [] ) );
				if ( empty( $source_ids ) ) {
					return $shortcode;
				}

				$mapped_ids = [];
				$has_mapped = false;
				foreach ( $source_ids as $source_id ) {
					$local_id = self::find_attachment_by_source_attachment_id( $source_id );
					if ( $local_id > 0 ) {
						$mapped_ids[] = $local_id;
						$has_mapped   = true;
					} else {
						$mapped_ids[] = $source_id;
					}
				}

				return $has_mapped ? self::replace_shortcode_ids_attribute( $shortcode, $mapped_ids ) : $shortcode;
			},
			$value
		);
	}

	/**
	 * Replace a shortcode ids attribute while preserving the original shortcode tag/options.
	 *
	 * @param string $shortcode Shortcode text.
	 * @param array  $ids       Attachment IDs.
	 * @return string
	 */
	private static function replace_shortcode_ids_attribute( string $shortcode, array $ids ): string {
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( empty( $ids ) ) {
			return $shortcode;
		}

		$ids_string = implode( ',', $ids );
		$updated    = preg_replace( '/\\bids=(["\'])([^"\']*)\\1/i', 'ids=${1}' . $ids_string . '${1}', $shortcode, 1 );
		if ( is_string( $updated ) && '' !== $updated ) {
			return $updated;
		}

		return $shortcode;
	}

	/**
	 * Find a local attachment imported from a source attachment ID.
	 *
	 * @param int $source_attachment_id Source attachment ID.
	 * @return int
	 */
	private static function find_attachment_by_source_attachment_id( $source_attachment_id ): int {
		$source_attachment_id = absint( $source_attachment_id );
		if ( $source_attachment_id <= 0 ) {
			return 0;
		}

		$attachments = get_posts(
			[
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'meta_key'               => '_rsl_ie_source_attachment_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'             => $source_attachment_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);

		return ! empty( $attachments[0] ) ? absint( $attachments[0] ) : 0;
	}

	private static function replace_media_url_attribute( $tag, $attribute, $parent_id = 0 ) {
		return preg_replace_callback(
			'/\b' . preg_quote( $attribute, '/' ) . '=(["\'])([^"\']+)\1/i',
			static function ( $matches ) use ( $attribute, $parent_id ) {
				$url = html_entity_decode( $matches[2], ENT_QUOTES, get_bloginfo( 'charset' ) );
				if ( ! self::is_media_url( $url ) ) {
					return $matches[0];
				}

				$id = self::attachment_id_from_value( $url, $parent_id );
				if ( $id <= 0 ) {
					return $matches[0];
				}

				$local_url = self::sized_attachment_url( $id, $url );
				return $local_url ? $attribute . '=' . $matches[1] . esc_url_raw( $local_url ) . $matches[1] : $matches[0];
			},
			$tag
		);
	}

	/**
	 * Local URL of the same size the source URL showed (photo-300x200.jpg stays a 300x200 copy).
	 *
	 * @param int    $id  Local attachment.
	 * @param string $url Source URL.
	 * @return string|false Full-size URL when this site has no copy of that size.
	 */
	public static function sized_attachment_url( $id, $url ) {
		$full = wp_get_attachment_url( $id );
		if ( ! $full || ! preg_match( '/-(\d+)x(\d+)\.[a-z0-9]+$/i', (string) Content_Sync_Media::url_path( $url ), $m ) ) {
			return $full;
		}
		$meta = wp_get_attachment_metadata( $id );
		foreach ( (array) ( is_array( $meta ) ? ( $meta['sizes'] ?? [] ) : [] ) as $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) && (int) ( $size['width'] ?? 0 ) === (int) $m[1] && (int) ( $size['height'] ?? 0 ) === (int) $m[2] ) {
				return trailingslashit( dirname( $full ) ) . wp_basename( (string) $size['file'] );
			}
		}
		return $full;
	}

	private static function is_media_url( $url ) {
		return is_string( $url )
			&& \RockStarLab\ImportExport\Helper\Content_Sync_Media::is_valid_url( $url )
			&& self::is_wordpress_upload_url( $url )
			&& (bool) preg_match( '~\.(?:jpe?g|png|gif|webp|avif|svg|pdf|mp3|m4a|ogg|wav|mp4|m4v|mov|webm)(?:\?.*)?$~i', (string) \RockStarLab\ImportExport\Helper\Content_Sync_Media::url_path( $url ) );
	}

	/**
	 * Check whether a media URL points at a WordPress uploads directory.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_wordpress_upload_url( $url ) {
		return Content_Sync_Media::is_wordpress_uploads_url( $url );
	}

	private static function term_id_from_name( $name, $taxonomy ) {
		$name     = trim( $name );
		$taxonomy = sanitize_key( (string) $taxonomy );
		if ( '' === $name || '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
			return 0;
		}
		$term = get_term_by( 'name', $name, $taxonomy );
		if ( ! $term ) {
			$term = get_term_by( 'slug', sanitize_title( $name ), $taxonomy );
		}
		if ( $term && ! is_wp_error( $term ) ) {
			return (int) $term->term_id;
		}
		$created = wp_insert_term( $name, $taxonomy );
		return is_wp_error( $created ) ? 0 : (int) $created['term_id'];
	}

	private static function get_raw_meta_value( $object_type, $object_id, $key ) {
		switch ( sanitize_key( (string) $object_type ) ) {
			case 'user':
				return get_user_meta( $object_id, $key, true );
			case 'comment':
				return get_comment_meta( $object_id, $key, true );
			case 'term':
			case 'taxonomy':
			case 'menu':
				return get_term_meta( $object_id, $key, true );
			default:
				return get_post_meta( $object_id, $key, true );
		}
	}

	private static function update_raw_meta_value( $object_type, $object_id, $key, $value ) {
		switch ( sanitize_key( (string) $object_type ) ) {
			case 'user':
				update_user_meta( $object_id, $key, $value );
				break;
			case 'comment':
				update_comment_meta( $object_id, $key, $value );
				break;
			case 'term':
			case 'taxonomy':
			case 'menu':
				update_term_meta( $object_id, $key, $value );
				break;
			default:
				update_post_meta( $object_id, $key, $value );
				break;
		}
	}
}
