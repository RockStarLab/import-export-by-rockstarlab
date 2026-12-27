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
		if ( 'form_entries' === $type ) {
			// The columns of form entries are the fields of the chosen form, named by their labels.
			$columns = ( new Form_Entries_Service() )->fields( (string) ( $options['form_source'] ?? '' ), (int) ( $options['form_id'] ?? 0 ) );
			return is_array( $columns ) ? array_values( array_diff( array_map( 'strval', $fields ), array_map( 'strval', array_keys( $columns ) ) ) ) : [];
		}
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
		return self::unknown_in_schema( $schema, $fields );
	}

	/**
	 * Unknown field names, by a get-content-schema result the caller already has (for example
	 * from the workflow service directly, when abilities are turned off).
	 *
	 * @param array $schema get-content-schema result.
	 * @param array $fields Requested fields.
	 * @return string[] Unknown names; empty when all are known or the schema lists no fields.
	 */
	public static function unknown_in_schema( array $schema, array $fields ) {
		if ( ! is_array( $schema['export'] ?? null ) ) {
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
			// Columns of field plugins (metabox_<field>) are checked by their provider. custom_<name> is a column of
			// the Fields step with a fixed value (custom_values), allowed for every type as in the admin export.
			if ( in_array( $field, $known, true ) || preg_match( '/^(meta_|taxonomy_|_|acf_|attribute|custom_.)/', $field ) ) {
				continue;
			}
			$resolved = Field_Providers::resolve_column( $field, 'post' );
			$prefix   = null === $resolved ? '' : $resolved[0]->column_prefix();
			// A field plugin that lists its fields for this content type has only those
			// (Events Manager: a location has no event start).
			$listed = '' !== $prefix && preg_grep( '/^' . preg_quote( $prefix, '/' ) . '/', $known );
			if ( null === $resolved || $listed || ! $resolved[0]->knows_column( $resolved[1] ) ) {
				$unknown[] = $field;
			}
		}
		return $unknown;
	}
}
