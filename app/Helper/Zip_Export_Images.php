<?php
/**
 * Put the images an export file uses into its ZIP download.
 *
 * Image URLs of this site's uploads folder, whole cells (featured image, gallery
 * lists) and src/href attributes in HTML, are replaced with images/<file> and the
 * files are added to the archive. The ZIP import (Zip_Media) reads such an archive
 * back: it adds the images to the Media Library and puts their new URLs in place.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Zip_Export_Images {

	private const EXTENSIONS = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ];

	/** @var string Uploads base URL without scheme, lowercase. */
	private $base_url;

	/** @var string Uploads base directory. */
	private $base_dir;

	/** @var array<string,string> Local path => name in the archive. */
	private $files = [];

	/** @var array<string,string> Archive name (lowercase) => local path. */
	private $taken = [];

	/** @var int Bytes of images added so far. */
	private $bytes = 0;

	/** @var int Upper limit for all images together. */
	private $max_bytes;

	public function __construct( $max_bytes = 0 ) {
		$up              = wp_get_upload_dir();
		$this->base_url  = strtolower( preg_replace( '#^https?:#i', '', untrailingslashit( (string) $up['baseurl'] ) ) );
		$this->base_dir  = untrailingslashit( (string) $up['basedir'] );
		$this->max_bytes = $max_bytes > 0 ? (int) $max_bytes : 1024 * MB_IN_BYTES;
	}

	/**
	 * Write the archive: the rewritten export file under its own name plus images/.
	 *
	 * @param \ZipArchive $zip    Open archive.
	 * @param string      $path   Export file.
	 * @param string      $name   File name inside the archive.
	 * @param string      $format csv, json or xlsx (others are added unchanged).
	 * @return int Number of images added.
	 */
	public function add( \ZipArchive $zip, $path, $name, $format ) {
		$format = strtolower( (string) $format );
		if ( ! in_array( $format, [ 'csv', 'json', 'xlsx' ], true ) ) {
			$zip->addFile( $path, $name );
			return 0;
		}
		$tmp = $path . '.images';
		if ( 'xlsx' === $format ) {
			$ok = Xlsx_Text::rewrite( $path, $tmp, [ $this, 'value' ] );
		} else {
			$ok = 'csv' === $format ? $this->rewrite_csv( $path, $tmp ) : $this->rewrite_json( $path, $tmp );
		}
		$zip->addFile( $ok ? $tmp : $path, $name );
		foreach ( $this->files as $local => $entry ) {
			$zip->addFile( $local, $entry );
		}
		return count( $this->files );
	}

	/** Temporary file left by add(), to remove after the archive is closed. */
	public static function temp_path( $path ) {
		return $path . '.images';
	}

	private function rewrite_csv( $path, $tmp ) {
		$in  = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out = fopen( $tmp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $in || ! $out ) {
			return false;
		}
		$head = (string) fread( $in, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $in );
		$bom   = "\xEF\xBB\xBF" === substr( $head, 0, 3 );
		$first = strtok( substr( $head, $bom ? 3 : 0 ), "\n" );
		$delim = ',';
		foreach ( [ ';', "\t", '|' ] as $candidate ) {
			if ( substr_count( (string) $first, $candidate ) > substr_count( (string) $first, $delim ) ) {
				$delim = $candidate;
			}
		}
		if ( $bom ) {
			fread( $in, 3 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$header = true;
		while ( false !== ( $row = fgetcsv( $in, 0, $delim, '"', '' ) ) ) {
			if ( ! $header && is_array( $row ) ) {
				$row = array_map( [ $this, 'value' ], $row );
			}
			$header = false;
			fputcsv( $out, (array) $row, $delim, '"', '' );
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return true;
	}

	private function rewrite_json( $path, $tmp ) {
		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $data ) ) {
			return false;
		}
		array_walk_recursive(
			$data,
			function ( &$value ) {
				if ( is_string( $value ) ) {
					$value = $this->value( $value );
				}
			}
		);
		return false !== file_put_contents( $tmp, wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * Replace this site's image URLs in one cell.
	 *
	 * @param string $value Cell.
	 * @return string
	 */
	public function value( $value ) {
		if ( ! is_string( $value ) || false === stripos( $value, '/' ) ) {
			return $value;
		}
		// A JSON cell (featured image, gallery objects): rewrite its string values.
		$trim = ltrim( $value );
		if ( '' !== $trim && ( '{' === $trim[0] || '[' === $trim[0] ) ) {
			$data = json_decode( $value, true );
			if ( is_array( $data ) ) {
				array_walk_recursive(
					$data,
					function ( &$leaf ) {
						if ( is_string( $leaf ) && false === strpos( $leaf, '{' ) ) {
							$leaf = $this->value( $leaf );
						}
					}
				);
				// The attachment ID belongs to this site; the image now travels in the archive.
				$drop = static function ( &$node ) use ( &$drop ) {
					if ( is_array( $node ) ) {
						if ( isset( $node['url'], $node['id'] ) && is_string( $node['url'] ) && 0 === strpos( $node['url'], 'images/' ) ) {
							unset( $node['id'] );
						}
						foreach ( $node as &$child ) {
							$drop( $child );
						}
					}
				};
				$drop( $data );
				return (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
		}
		if ( false !== strpos( $value, '<' ) ) {
			// HTML: srcset/sizes would point at the old files; the src is enough.
			$value = preg_replace( '#\s(?:srcset|sizes)=("[^"]*"|\'[^\']*\')#i', '', $value );
			return preg_replace_callback(
				'#\b(src|href)=(["\'])([^"\']+)\2#i',
				function ( $m ) {
					$entry = $this->entry( $m[3] );
					return null === $entry ? $m[0] : $m[1] . '=' . $m[2] . $entry . $m[2];
				},
				$value
			);
		}
		$parts = preg_split( '/(\s*[,|]\s*)/', trim( $value ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$found = false;
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 || '' === $part ) {
				continue;
			}
			$entry = $this->entry( $part );
			if ( null === $entry ) {
				return $value;
			}
			$parts[ $i ] = $entry;
			$found       = true;
		}
		return $found ? implode( '', $parts ) : $value;
	}

	/**
	 * Archive name for an image URL of this site's uploads, or null.
	 *
	 * @param string $url URL.
	 * @return string|null
	 */
	private function entry( $url ) {
		$clean = strtolower( preg_replace( '#^https?:#i', '', strtok( trim( $url ), '?#' ) ) );
		if ( '' === $this->base_url || 0 !== strpos( $clean, $this->base_url . '/' ) ) {
			return null;
		}
		$relative = rawurldecode( substr( strtok( trim( preg_replace( '#^https?:#i', '', $url ) ), '?#' ), strlen( $this->base_url ) + 1 ) );
		if ( false !== strpos( $relative, '..' ) || ! in_array( strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true ) ) {
			return null;
		}
		$local = $this->base_dir . '/' . $relative;
		if ( isset( $this->files[ $local ] ) ) {
			return $this->files[ $local ];
		}
		if ( ! is_file( $local ) || ! is_readable( $local ) ) {
			return null;
		}
		$size = (int) filesize( $local );
		if ( $this->bytes + $size > $this->max_bytes ) {
			return null;
		}
		$base = sanitize_file_name( basename( $local ) );
		$name = 'images/' . $base;
		$n    = 2;
		while ( isset( $this->taken[ strtolower( $name ) ] ) ) {
			$name = 'images/' . pathinfo( $base, PATHINFO_FILENAME ) . '-' . $n . '.' . pathinfo( $base, PATHINFO_EXTENSION );
			++$n;
		}
		$this->taken[ strtolower( $name ) ] = $local;
		$this->files[ $local ]              = $name;
		// The ZIP may come back to this site (a translation, an edit in Excel): let the import
		// find the original attachment by the file's hash instead of adding a copy.
		$attachment = attachment_url_to_postid( set_url_scheme( (string) strtok( trim( $url ), '?#' ) ) );
		if ( $attachment && ! get_post_meta( $attachment, 'rsl_ie_zip_md5', true ) ) {
			update_post_meta( $attachment, 'rsl_ie_zip_md5', md5_file( $local ) );
		}
		$this->bytes                       += $size;
		return $name;
	}
}
