<?php
/** Read a Tilda Feeds export (CSV) as post rows. */
namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Tilda Feeds (Feeds, "Export posts as CSV") writes one row per post with fixed columns:
 * Post ID, Alias, Title, Category, Media Type, Media, Description, Text, Date, Visibility,
 * Direct Link, Direct Target, Thumb Image, Author Name, Author URL, Author Image, Pinned,
 * Disable Comments, SEO and social columns. The delimiter is a semicolon or a comma.
 * Here every post becomes a WordPress post: title, slug, date, draft or published, the
 * HTML text, the description as excerpt, the main image or thumbnail as featured image,
 * categories, and the SEO title and description as Yoast fields. Images inside the text
 * stay as Tilda CDN addresses for the import to download.
 */
class Tilda_Feeds_Csv {
	const REQUIRED = array( 'post id', 'title', 'text', 'date' );
	const KNOWN    = array( 'alias', 'post address', 'category', 'media type', 'media', 'description', 'visibility', 'direct link', 'direct target', 'thumb image', 'author name', 'author url', 'author image', 'pinned', 'disable comments', 'seo title', 'seo description', 'seo keywords', 'social title', 'social description', 'social image', 'disable search', 'disable follow', 'disable amp', 'disable turbo rss' );

	/** Delimiter of the header line: semicolon or comma. */
	private static function delimiter( $path ) {
		$handle = is_readable( $path ) ? fopen( $path, 'r' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return ',';
		}
		$line = (string) fgets( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return substr_count( $line, ';' ) > substr_count( $line, ',' ) ? ';' : ',';
	}

	/** Lower-case header names, without a byte order mark. */
	private static function header( $path, $delimiter ) {
		$handle = is_readable( $path ) ? fopen( $path, 'r' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return array();
		}
		$header = fgetcsv( $handle, 0, $delimiter, '"', '\\' );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $header ) ) {
			return array();
		}
		$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] );
		return array_map(
			static function ( $name ) {
				// A byte order mark before a quoted first name leaves the quotes in place.
				return strtolower( trim( (string) $name, " \t\"" ) );
			},
			$header
		);
	}

	/** Whether a CSV file is a Tilda Feeds export. */
	public static function is_export( $path ) {
		$header = self::header( $path, self::delimiter( $path ) );
		foreach ( self::REQUIRED as $column ) {
			if ( ! in_array( $column, $header, true ) ) {
				return false;
			}
		}
		return count( array_intersect( self::KNOWN, $header ) ) >= 4;
	}

	/** Site-time date from a Tilda date (2024-03-05 10:00 or 05.03.2024 10:00), or ''. */
	public static function date( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/^(\d{1,2})\.(\d{1,2})\.(\d{4})(.*)$/', $value, $m ) ) {
			$value = sprintf( '%04d-%02d-%02d%s', $m[3], $m[2], $m[1], $m[4] );
		}
		$date = date_create( $value, wp_timezone() );
		return $date ? $date->format( 'Y-m-d H:i:s' ) : '';
	}

	/** Whether a Visibility cell means the post is not public. */
	private static function hidden( $value ) {
		$value = strtolower( trim( (string) $value ) );
		return in_array( $value, array( 'draft', 'hidden', 'hide', 'off', 'no', 'false', '0', 'private', 'unpublished', 'черновик', 'скрыт', 'скрыто', 'чернетка' ), true );
	}

	/** Text without Tilda's empty paragraphs and inline font styles. */
	public static function clean( $html ) {
		$html = (string) $html;
		$html = preg_replace( '/\s(?:data-[a-z-]+|class)="t[^"]*"/i', '', $html );
		$html = preg_replace( '#<p[^>]*>(?:\s|&nbsp;|<br\s*/?>)*</p>#i', '', $html );
		return trim( (string) $html );
	}

	/**
	 * Post rows of the export, in file order.
	 *
	 * @param string $path CSV file.
	 * @return array{rows: array[], skipped: int}
	 */
	public static function rows( $path ) {
		$delimiter = self::delimiter( $path );
		$header    = self::header( $path, $delimiter );
		$handle    = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			throw new \RuntimeException( __( 'Cannot read the file.', 'import-export-by-rockstarlab' ) );
		}
		fgetcsv( $handle, 0, $delimiter, '"', '\\' );
		$rows = array();
		$skip = 0;
		while ( false !== ( $cells = fgetcsv( $handle, 0, $delimiter, '"', '\\' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			if ( array( null ) === $cells ) {
				continue;
			}
			$line  = array_combine( $header, array_pad( array_slice( $cells, 0, count( $header ) ), count( $header ), '' ) );
			$get   = static function ( $key ) use ( $line ) {
				return trim( (string) ( $line[ $key ] ?? '' ) );
			};
			$title = $get( 'title' );
			if ( '' === $title && '' === $get( 'text' ) ) {
				++$skip;
				continue;
			}
			$slug = '' !== $get( 'alias' ) ? $get( 'alias' ) : $get( 'post address' );
			$slug = trim( (string) preg_replace( '#^.*/#', '', rtrim( $slug, '/' ) ) );
			$row  = array(
				'post_title'   => $title,
				'post_content' => self::clean( $line['text'] ?? '' ),
				'post_status'  => self::hidden( $get( 'visibility' ) ) ? 'draft' : 'publish',
			);
			if ( '' !== $slug ) {
				$row['post_name'] = sanitize_title( $slug );
			}
			$date = self::date( $get( 'date' ) );
			if ( '' !== $date ) {
				$row['post_date'] = $date;
			}
			if ( '' !== $get( 'description' ) ) {
				$row['post_excerpt'] = wp_strip_all_tags( $get( 'description' ) );
			}
			$image = '';
			if ( preg_match( '~^https?://\S+\.(?:jpe?g|png|gif|webp|avif)(?:\?\S*)?$~i', $get( 'media' ) ) ) {
				$image = $get( 'media' );
			} elseif ( preg_match( '~^https?://\S+$~i', $get( 'thumb image' ) ) ) {
				$image = $get( 'thumb image' );
			}
			if ( '' !== $image ) {
				$row['featured_image_url'] = esc_url_raw( $image );
			}
			$categories = array_filter( array_map( 'trim', preg_split( '/[,|]/', $get( 'category' ) ) ) );
			if ( $categories ) {
				$row['categories'] = implode( ', ', $categories );
			}
			if ( '' !== $get( 'seo title' ) ) {
				$row['meta__yoast_wpseo_title'] = $get( 'seo title' );
			}
			if ( '' !== $get( 'seo description' ) ) {
				$row['meta__yoast_wpseo_metadesc'] = $get( 'seo description' );
			}
			$row['meta_tilda_post_id'] = $get( 'post id' );
			if ( '' !== $get( 'author name' ) ) {
				$row['meta_tilda_author'] = $get( 'author name' );
			}
			$rows[] = $row;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array(
			'rows'    => $rows,
			'skipped' => $skip,
		);
	}
}
