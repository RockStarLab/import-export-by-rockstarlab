<?php
/**
 * Pods: the fields of a Pods post type for an import, before any item has data.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists Pods fields stored as post meta, and stores the values the way Pods reads them:
 * yes/no as 1/0 for Yes/No fields and labels of simple lists as their values.
 */
class Pods_Fields {

	/**
	 * Field types whose value is one meta value Pods reads as is.
	 */
	const SIMPLE_TYPES = [ 'text', 'website', 'phone', 'email', 'password', 'paragraph', 'wysiwyg', 'code', 'number', 'currency', 'date', 'datetime', 'time', 'color', 'slug', 'boolean', 'pick' ];

	/**
	 * Hook the value normalisation.
	 */
	public static function register() {
		add_filter( 'rsl_ie_import_item', [ __CLASS__, 'normalize_item' ], 10, 2 );
	}

	/**
	 * Fields of the Pods post type, or [] when it is not a Pods post type with meta storage.
	 *
	 * @param string $post_type Post type.
	 * @return array Field definitions keyed by name: [ label, type, options ].
	 */
	public static function pod_fields( $post_type ) {
		if ( ! function_exists( 'pods_api' ) || '' === (string) $post_type ) {
			return [];
		}
		try {
			$pod = pods_api()->load_pod( [ 'name' => $post_type ], false );
		} catch ( \Throwable $e ) {
			return [];
		}
		if ( ! $pod || 'post_type' !== ( is_object( $pod ) ? $pod->get_type() : ( $pod['type'] ?? '' ) ) ) {
			return [];
		}
		$storage = is_object( $pod ) ? $pod->get_storage() : ( $pod['storage'] ?? 'meta' );
		if ( 'meta' !== $storage ) {
			return [];
		}
		$out    = [];
		$fields = is_object( $pod ) ? $pod->get_fields() : (array) ( $pod['fields'] ?? [] );
		foreach ( $fields as $name => $field ) {
			$type = is_object( $field ) ? $field->get_type() : ( $field['type'] ?? '' );
			if ( ! in_array( $type, self::SIMPLE_TYPES, true ) ) {
				continue;
			}
			$get   = static function ( $key ) use ( $field ) {
				return is_object( $field ) ? $field->get_arg( $key ) : ( $field[ $key ] ?? ( $field['options'][ $key ] ?? null ) );
			};
			if ( 'pick' === $type && ( 'custom-simple' !== $get( 'pick_object' ) || 'multi' === $get( 'pick_format_type' ) ) ) {
				continue;
			}
			$out[ (string) $name ] = [
				'label'   => (string) ( is_object( $field ) ? $field->get_label() : ( $field['label'] ?? $name ) ),
				'type'    => $type,
				'choices' => 'pick' === $type ? self::choices( (string) $get( 'pick_custom' ) ) : [],
			];
		}
		return $out;
	}

	/**
	 * Import target fields for the mapping screen.
	 *
	 * @param string $post_type Post type.
	 * @return array List of [ name, label ].
	 */
	public static function import_fields( $post_type ) {
		$out = [];
		foreach ( self::pod_fields( $post_type ) as $name => $field ) {
			$out[] = [
				'name'  => 'meta_' . $name,
				'label' => $field['label'],
			];
		}
		return $out;
	}

	/**
	 * Before an item is saved: Yes/No values become 1/0 and list labels become list
	 * values, because Pods drops a list value it does not know.
	 *
	 * @param array $item     Import row with post_meta.
	 * @param mixed $importer Importer.
	 * @return array
	 */
	public static function normalize_item( $item, $importer = null ) {
		if ( empty( $item['post_meta'] ) || ! is_array( $item['post_meta'] ) || ! is_object( $importer ) || ! method_exists( $importer, 'target_post_type' ) ) {
			return $item;
		}
		$fields = self::pod_fields( $importer->target_post_type() );
		foreach ( $fields as $name => $field ) {
			if ( ! isset( $item['post_meta'][ $name ] ) || ! is_scalar( $item['post_meta'][ $name ] ) ) {
				continue;
			}
			$value = trim( (string) $item['post_meta'][ $name ] );
			if ( '' === $value ) {
				continue;
			}
			if ( 'boolean' === $field['type'] ) {
				$item['post_meta'][ $name ] = 1 === \RockStarLab\ImportExport\Helper\ACF_Fields::yes_no_value( (string) $value ) ? '1' : '0';
			} elseif ( 'pick' === $field['type'] && ! isset( $field['choices'][ $value ] ) ) {
				foreach ( $field['choices'] as $key => $label ) {
					if ( 0 === strcasecmp( (string) $label, $value ) ) {
						$item['post_meta'][ $name ] = (string) $key;
						break;
					}
				}
			}
		}
		return $item;
	}

	/**
	 * Parse a Pods "value|Label" list.
	 *
	 * @param string $custom Pods pick_custom text.
	 * @return array value => label.
	 */
	private static function choices( $custom ) {
		$out = [];
		foreach ( preg_split( '/\r\n|\r|\n/', $custom ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts                     = array_map( 'trim', explode( '|', $line, 2 ) );
			$out[ $parts[0] ] = $parts[1] ?? $parts[0];
		}
		return $out;
	}
}
