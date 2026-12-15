<?php
/**
 * One rule for numbers written in a file or a table cell (rule of T-043).
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Number_Text {

	/**
	 * A decimal written with a comma or with thousands separators, as "." text:
	 * "19,99" -> "19.99", "1.234,50" -> "1234.50", "1,234.50" -> "1234.50", "$10" -> "10".
	 * "1,234" stays a thousands value unless the store uses a decimal comma (without WooCommerce: the
	 * site language). Used by ACF number fields on import and, in PRO, by prices, the table editor and Meta Box.
	 * The result is only plain decimal text (-?digits[.digits]); anything else ("1e3", hex, "inf", "+5", "--5", "abc")
	 * gives "", so callers see an empty cell or, with is_numeric(), a value to skip with a warning.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function decimal( $value ) {
		$text = self::separators( $value );
		return preg_match( '/^-?\d+(\.\d+)?$/', $text ) ? $text : '';
	}

	/**
	 * Separators of decimal() resolved, without the final check.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	private static function separators( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = trim( str_replace( [ "\xC2\xA0", ' ' ], '', (string) $value ) );
		$text = (string) preg_replace( '/^[^\d\-+.,]+|[^\d.,]+$/u', '', $text );
		if ( '' === $text || is_numeric( $text ) ) {
			return $text; // Checked by decimal(): "1e3" is numeric to PHP, not a decimal.
		}
		$comma = strrpos( $text, ',' );
		$dot   = strrpos( $text, '.' );
		if ( false !== $comma && false !== $dot ) {
			// Both: the last one is the decimal separator.
			return $comma > $dot ? str_replace( [ '.', ',' ], [ '', '.' ], $text ) : str_replace( ',', '', $text );
		}
		if ( false !== $comma ) {
			global $wp_locale;
			$store_comma = ',' === ( function_exists( 'wc_get_price_decimal_separator' ) ? wc_get_price_decimal_separator() : ( $wp_locale->number_format['decimal_point'] ?? '.' ) );
			// "0,125" and "1234,567" are never thousands: a group has 1-3 digits before it and does not start with 0.
			if ( 1 === substr_count( $text, ',' ) && ( $store_comma || 3 !== strlen( $text ) - $comma - 1 || ! preg_match( '/^-?[1-9]\d{0,2},/', $text ) ) ) {
				return str_replace( ',', '.', $text );
			}
			return str_replace( ',', '', $text );
		}
		return $text;
	}
}
