<?php
/**
 * Rewrite the text cells of an XLSX file without loading it as a spreadsheet.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Text cells live in xl/sharedStrings.xml and, as inline strings, in the sheets; both keep
 * the text in <t> elements, so a callback can change it in place. Numbers, dates and
 * formulas are not touched.
 */
class Xlsx_Text {

	/**
	 * Copy $source to $target with every text cell passed through $map.
	 *
	 * @param string   $source XLSX file.
	 * @param string   $target File to write (may be the same path).
	 * @param callable $map    string => string.
	 * @return bool False when the file is not a readable XLSX.
	 */
	public static function rewrite( $source, $target, callable $map ) {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return false;
		}
		if ( $source !== $target && ! copy( $source, $target ) ) {
			return false;
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $target ) ) {
			return false;
		}
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Native ZipArchive property.
		for ( $i = 0; $i < $zip->numFiles; ++$i ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( 'xl/sharedStrings.xml' !== $name && ! preg_match( '#^xl/worksheets/sheet\d+\.xml$#', $name ) ) {
				continue;
			}
			$xml = $zip->getFromIndex( $i );
			if ( false === $xml || false === strpos( $xml, '<t' ) ) {
				continue;
			}
			$new = preg_replace_callback(
				'#<t(\s[^>]*)?>(.*?)</t>#s',
				static function ( $m ) use ( $map ) {
					$text = html_entity_decode( $m[2], ENT_QUOTES | ENT_XML1, 'UTF-8' );
					$out  = (string) $map( $text );
					return $out === $text ? $m[0] : '<t' . $m[1] . '>' . htmlspecialchars( $out, ENT_XML1 | ENT_NOQUOTES, 'UTF-8' ) . '</t>';
				},
				$xml
			);
			if ( is_string( $new ) && $new !== $xml ) {
				$zip->addFromString( $name, $new );
			}
		}
		$zip->close();
		return true;
	}
}
