<?php
/**
 * Images packed in a ZIP next to the data file.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * A ZIP can hold a CSV, JSON or Excel (XLSX) file and the images it names by file name
 * (cup.jpg or images/cup.jpg). Each image named in the data is added to the
 * Media Library once, and the cell is rewritten to the attachment URL, so the
 * importer uses that attachment as for any image of this site.
 */
class Zip_Media {

	/**
	 * Image extensions read from the archive.
	 */
	private const EXTENSIONS = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ];

	/**
	 * Largest image unpacked, in bytes.
	 */
	private const MAX_IMAGE = 50 * MB_IN_BYTES;

	/**
	 * Lookup key → ZIP entry name.
	 *
	 * @var array<string,string>
	 */
	private $names = [];

	/**
	 * ZIP entry name → attachment URL ('' when it could not be added).
	 *
	 * @var array<string,string>
	 */
	private $urls = [];

	/**
	 * Archive.
	 *
	 * @var \ZipArchive
	 */
	private $zip;

	/**
	 * Images linked.
	 *
	 * @var int
	 */
	private $linked = 0;

	/**
	 * Rewrite image names in the extracted data file to Media Library URLs.
	 *
	 * @param \ZipArchive $zip Open archive.
	 * @param string      $path Extracted data file.
	 * @param string      $format csv, json or xlsx.
	 * @return int Images linked.
	 */
	public static function link( \ZipArchive $zip, $path, $format ) {
		if ( ! in_array( $format, [ 'csv', 'json', 'xlsx' ], true ) ) {
			return 0;
		}
		$self = new self( $zip );
		if ( ! $self->names ) {
			return 0;
		}
		if ( 'xlsx' === $format ) {
			Xlsx_Text::rewrite( $path, $path, [ $self, 'value' ] );
			return $self->linked;
		}
		return 'csv' === $format ? $self->rewrite_csv( $path ) : $self->rewrite_json( $path );
	}

	/**
	 * Index the images of the archive by full path, path below the top
	 * folder, and every shorter tail of the path down to the file name
	 * (each tail only when one image has it).
	 *
	 * @param \ZipArchive $zip Open archive.
	 */
	private function __construct( \ZipArchive $zip ) {
		$this->zip = $zip;
		$base      = [];
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Native ZipArchive property.
		for ( $i = 0; $i < $zip->numFiles; ++$i ) {
			$stat = $zip->statIndex( $i );
			$name = str_replace( '\\', '/', (string) $stat['name'] );
			if ( '/' === substr( $name, -1 ) || false !== strpos( $name, '__MACOSX/' ) || '.' === substr( basename( $name ), 0, 1 ) ) {
				continue;
			}
			if ( ! in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), self::EXTENSIONS, true ) || $stat['size'] > self::MAX_IMAGE ) {
				continue;
			}
			$this->names[ strtolower( $name ) ] = $name;
			$parts                              = explode( '/', $name, 2 );
			if ( isset( $parts[1] ) && ! isset( $this->names[ strtolower( $parts[1] ) ] ) ) {
				$this->names[ strtolower( $parts[1] ) ] = $name;
			}
			// Every tail of the path (o/cup.jpg, cup.jpg), so a cell that names the file
			// below another folder still finds it: Magento writes /h/o/cup.jpg for
			// pub/media/catalog/product/h/o/cup.jpg.
			$segments = explode( '/', strtolower( $name ) );
			for ( $s = 1, $n = count( $segments ); $s < $n; ++$s ) {
				$base[ implode( '/', array_slice( $segments, $s ) ) ][] = $name;
			}
		}
		foreach ( $base as $tail => $list ) {
			if ( 1 === count( $list ) && ! isset( $this->names[ $tail ] ) ) {
				$this->names[ $tail ] = $list[0];
			}
		}
	}

	/**
	 * Rewrite every CSV cell, keeping the delimiter of the file.
	 *
	 * @param string $path CSV file.
	 * @return int
	 */
	private function rewrite_csv( $path ) {
		$in = fopen( $path, 'rb' );
		if ( ! $in ) {
			return 0;
		}
		$head = (string) fread( $in, 4096 );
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
			fread( $in, 3 );
		}
		$tmp = $path . '.media';
		$out = fopen( $tmp, 'wb' );
		if ( ! $out ) {
			fclose( $in );
			return 0;
		}
		if ( $bom ) {
			fwrite( $out, "\xEF\xBB\xBF" );
		}
		$header = true;
		while ( false !== ( $row = fgetcsv( $in, 0, $delim, '"', '' ) ) ) {
			if ( ! $header && is_array( $row ) ) {
				$row = array_map( [ $this, 'value' ], $row );
			}
			$header = false;
			fputcsv( $out, (array) $row, $delim, '"', '' );
		}
		fclose( $in );
		fclose( $out );
		if ( $this->linked ) {
			rename( $tmp, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Private import folder.
		} else {
			wp_delete_file( $tmp );
		}
		return $this->linked;
	}

	/**
	 * Rewrite every string of a JSON file.
	 *
	 * @param string $path JSON file.
	 * @return int
	 */
	private function rewrite_json( $path ) {
		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Private import folder.
		if ( ! is_array( $data ) ) {
			return 0;
		}
		array_walk_recursive(
			$data,
			function ( &$value ) {
				if ( is_string( $value ) ) {
					$value = $this->value( $value );
				}
			}
		);
		if ( $this->linked ) {
			file_put_contents( $path, wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Private import folder.
		}
		return $this->linked;
	}

	/**
	 * A cell that names images of the archive, alone or as a list
	 * separated by commas or "|", gets their attachment URLs.
	 *
	 * @param mixed $value Cell.
	 * @return mixed
	 */
	public function value( $value ) {
		// HTML (post content): a relative src/href that names an image of the archive, as written
		// by the export with images (images/cup.jpg) or by another export (Tumblr's media/…),
		// gets the URL of the imported image. Absolute URLs, root paths and anchors stay.
		if ( is_string( $value ) && false !== strpos( $value, '<' ) && preg_match( '#\b(?:src|href)=["\'](?![a-z][a-z0-9+.-]*:|/|\#)#i', $value ) ) {
			$out = preg_replace_callback(
				'#\b(src|href)=(["\'])(?![a-z][a-z0-9+.-]*:|/|\#)(?:\./)?([^"\']+)\2#i',
				function ( $m ) {
					$key = strtolower( str_replace( '\\', '/', rawurldecode( $m[3] ) ) );
					$url = isset( $this->names[ $key ] ) ? $this->url( $this->names[ $key ] ) : '';
					return '' === $url ? $m[0] : $m[1] . '=' . $m[2] . $url . $m[2];
				},
				$value
			);
			if ( $out !== $value ) {
				return $out;
			}
		}
		// A JSON cell (featured image object, gallery list) written by the export with images.
		$trim = is_string( $value ) ? ltrim( $value ) : '';
		if ( '' !== $trim && ( '{' === $trim[0] || '[' === $trim[0] ) && false !== stripos( $value, 'images/' ) ) {
			$data = json_decode( $value, true );
			if ( is_array( $data ) ) {
				$changed = false;
				array_walk_recursive(
					$data,
					function ( &$leaf ) use ( &$changed ) {
						if ( is_string( $leaf ) && 0 === stripos( ltrim( $leaf, './' ), 'images/' ) ) {
							$new     = $this->value( $leaf );
							$changed = $changed || $new !== $leaf;
							$leaf    = $new;
						}
					}
				);
				return $changed ? (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : $value;
			}
		}
		if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > 4000 || false !== strpos( $value, '://' ) ) {
			return $value;
		}
		$parts = preg_split( '/(\s*[,|]\s*)/', trim( $value ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$found = false;
		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				continue;
			}
			$key = strtolower( ltrim( str_replace( '\\', '/', $part ), './' ) );
			if ( ! isset( $this->names[ $key ] ) ) {
				if ( '' !== $part ) {
					return $value;
				}
				continue;
			}
			$url = $this->url( $this->names[ $key ] );
			if ( '' === $url ) {
				return $value;
			}
			$parts[ $i ] = $url;
			$found       = true;
		}
		return $found ? implode( '', $parts ) : $value;
	}

	/**
	 * Attachment URL for an archive image, adding it to the Media Library
	 * the first time. The same file uploaded again reuses its attachment.
	 *
	 * @param string $name ZIP entry name.
	 * @return string
	 */
	private function url( $name ) {
		if ( isset( $this->urls[ $name ] ) ) {
			return $this->urls[ $name ];
		}
		$this->urls[ $name ] = '';
		$bytes               = $this->zip->getFromName( $name );
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			return '';
		}
		$hash     = md5( $bytes );
		$existing = get_posts(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => 'rsl_ie_zip_md5', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One lookup per image.
				'meta_value'     => $hash, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One lookup per image.
			]
		);
		if ( $existing && wp_get_attachment_url( (int) $existing[0] ) ) {
			++$this->linked;
			return $this->urls[ $name ] = (string) wp_get_attachment_url( (int) $existing[0] );
		}
		Fs::load_media_core();
		$tmp = wp_tempnam( basename( $name ) );
		if ( ! $tmp || false === file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary file for sideloading.
			return '';
		}
		$id = media_handle_sideload(
			[
				'name'     => sanitize_file_name( basename( $name ) ),
				'tmp_name' => $tmp,
			],
			0
		);
		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		if ( is_wp_error( $id ) || ! $id ) {
			return '';
		}
		update_post_meta( (int) $id, 'rsl_ie_zip_md5', $hash );
		// Added before the import read its rows: a media row of the same file describes it (see Media_Importer).
		update_post_meta( (int) $id, '_rsl_ie_zip_added', time() );
		++$this->linked;
		return $this->urls[ $name ] = (string) wp_get_attachment_url( (int) $id );
	}
}
