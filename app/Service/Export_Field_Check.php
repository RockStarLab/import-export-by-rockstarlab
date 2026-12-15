<?php
/**
 * Check the field names an export asks for.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Names of export fields that the content type does not have.
 */
class Export_Field_Check {

	/**
	 * Unknown field names, by the field list of get-content-schema.
	 *
	 * Custom field, taxonomy and ACF columns (meta_*, taxonomy_*) are not listed in full there,
	 * so names with those prefixes are accepted as they are.
	 *
	 * @param string $ns      Ability namespace ("rsl-ie/" or "rsl-ie-pro/").
	 * @param string $type    Content type.
	 * @param array  $fields  Requested fields.
	 * @param array  $options Options with the target (post_type, taxonomy, table_name).
	 * @return string[] Unknown names; empty when all are known or the schema cannot be read.
	 */
	public static function unknown( $ns, $type, array $fields, array $options = [] ) {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return [];
		}
		$ability = wp_get_ability( $ns . 'get-content-schema' );
		if ( ! $ability ) {
			return [];
		}
		$input = [ 'content_type' => $type ];
		if ( in_array( $type, [ 'custom_post_types', 'taxonomy', 'database_table' ], true ) ) {
			$input['options'] = array_intersect_key( $options, array_flip( [ 'post_type', 'taxonomy', 'table_name' ] ) );
		}
		$schema = $ability->execute( empty( $ability->get_input_schema() ) ? null : $input );
		if ( is_wp_error( $schema ) || ! is_array( $schema['export'] ?? null ) ) {
			return [];
		}
		$export = $schema['export'];
		$known  = array_merge( (array) ( $export['fields'] ?? [] ), (array) ( $export['default_fields'] ?? [] ), (array) ( $export['custom_meta']['fields'] ?? [] ) );
		foreach ( (array) ( $export['taxonomies'] ?? [] ) as $taxonomy ) {
			$known[] = (string) ( $taxonomy['field'] ?? '' );
		}
		foreach ( (array) ( $schema['integrations'] ?? [] ) as $list ) {
			foreach ( (array) $list as $key => $item ) {
				$known[] = is_array( $item ) ? (string) ( $item['name'] ?? $item['key'] ?? $item['field'] ?? '' ) : ( is_string( $key ) ? $key : (string) $item );
			}
		}
		$known = array_filter( array_map( 'strval', $known ) );
		if ( ! $known ) {
			return [];
		}
		$unknown = [];
		foreach ( $fields as $field ) {
			$field = (string) $field;
			// Columns of field plugins (metabox_<field>) are checked by their provider.
			if ( ! in_array( $field, $known, true ) && ! preg_match( '/^(meta_|taxonomy_|_|acf_|attribute)/', $field ) && null === Field_Providers::resolve_column( $field, 'post' ) ) {
				$unknown[] = $field;
			}
		}
		return $unknown;
	}
}
