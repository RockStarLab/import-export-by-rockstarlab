<?php
/**
 * Product columns that hold JSON: nested arrays in a JSON file, JSON text in CSV and spreadsheets.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Model\Format;

defined( 'ABSPATH' ) || exit;

/**
 * A CSV cell can hold only text, so the exporter writes variations, attributes and product terms as
 * JSON text. In a JSON file that text would be a string with JSON inside, so it is written as nested
 * arrays there, and turned back into text when a JSON file is read for import.
 */
class JSON_Nested_Fields {

	/**
	 * Columns written as JSON text by the product exporter.
	 */
	const FIELDS = [ 'variations', 'product_attributes', 'default_attributes', 'grouped_products', 'product_cat', 'product_tag', 'product_type', 'product_brand', 'product_visibility', 'product_shipping_class' ];

	/**
	 * Export: JSON text of the listed columns becomes nested arrays.
	 *
	 * @param mixed $row Row.
	 * @return mixed
	 */
	public static function expand( $row ) {
		if ( ! is_array( $row ) ) {
			return $row;
		}
		foreach ( self::FIELDS as $field ) {
			$value = $row[ $field ] ?? null;
			if ( ! is_string( $value ) ) {
				continue;
			}
			$text = ltrim( $value );
			if ( '' === $text || ( '[' !== $text[0] && '{' !== $text[0] ) ) {
				continue;
			}
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				$row[ $field ] = $decoded;
			}
		}
		return $row;
	}

	/**
	 * Import: nested arrays of the listed columns become the JSON text the importers read.
	 *
	 * @param mixed $row Row.
	 * @return mixed
	 */
	public static function collapse( $row ) {
		if ( ! is_array( $row ) ) {
			return $row;
		}
		foreach ( self::FIELDS as $field ) {
			if ( isset( $row[ $field ] ) && is_array( $row[ $field ] ) ) {
				$row[ $field ] = (string) wp_json_encode( $row[ $field ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
		}
		return $row;
	}
}
