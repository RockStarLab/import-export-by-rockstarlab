<?php
/** Read a Webflow CMS collection export (CSV) as post rows. */
namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Webflow exports a CMS collection as a CSV with its own columns (Name, Slug, Collection ID,
 * Item ID, Archived, Draft, Created On, Updated On, Published On) followed by the collection's
 * fields, named by the site owner: the rich text body as HTML, a summary, a main image as a
 * Webflow CDN address, categories as a comma-separated list. Dates look like
 * "Tue Mar 05 2024 10:03:01 GMT+0000 (Coordinated Universal Time)". Here every item becomes a
 * post: title, slug, publish date in site time, draft or published, body without Webflow's
 * wrappers, excerpt, featured image and categories; archived items are left out and the
 * other fields go to webflow_* custom fields.
 */
class Webflow_Csv {
	const SYSTEM = array( 'Name', 'Slug', 'Collection ID', 'Item ID', 'Archived', 'Draft', 'Created On', 'Updated On', 'Published On' );

	/** Header row of a CSV file, without a byte order mark. */
	private static function header( $path ) {
		$handle = is_readable( $path ) ? fopen( $path, 'r' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return array();
		}
		$header = fgetcsv( $handle, 0, ',', '"', '\\' );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $header ) ) {
			return array();
		}
		$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] );
		return array_map( 'trim', array_map( 'strval', $header ) );
	}

	/** Whether a CSV file is a Webflow collection export. */
	public static function is_export( $path ) {
		$header = self::header( $path );
		foreach ( array( 'Name', 'Slug', 'Collection ID', 'Item ID' ) as $column ) {
			if ( ! in_array( $column, $header, true ) ) {
				return false;
			}
		}
		return in_array( 'Published On', $header, true ) || in_array( 'Created On', $header, true );
	}

	/** Site-time date from a Webflow date, or ''. */
	public static function date( $value ) {
		$value = trim( preg_replace( '/\s*\([^)]*\)\s*$/', '', (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		$ts = strtotime( $value );
		return false === $ts ? '' : wp_date( 'Y-m-d H:i:s', $ts );
	}

	/** Rich text without Webflow's figure classes, wrapper divs and lazy-loading attributes. */
	public static function clean( $html ) {
		$html = (string) $html;
		$html = preg_replace( '/\sclass="w-[^"]*"/i', '', $html );
		$html = preg_replace( '/\s(?:loading|data-rt-[a-z-]+)="[^"]*"/i', '', $html );
		$html = preg_replace( '#<figure([^>]*)>\s*<div[^>]*>(.*?)</div>\s*(<figcaption|</figure>)#is', '<figure$1>$2$3', $html );
		$html = preg_replace( '#<p>(?:\s|&nbsp;|<br\s*/?>)*</p>#i', '', $html );
		return trim( (string) $html );
	}

	/**
	 * Post rows of the export, in file order.
	 *
	 * @param string $path CSV file.
	 * @return array{rows: array[], skipped: int}
	 */
	public static function rows( $path ) {
		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			throw new \RuntimeException( __( 'Cannot read the file.', 'import-export-by-rockstarlab' ) );
		}
		$header = self::header( $path );
		fgetcsv( $handle, 0, ',', '"', '\\' );
		$lines = array();
		while ( false !== ( $line = fgetcsv( $handle, 0, ',', '"', '\\' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			if ( array( null ) === $line ) {
				continue;
			}
			$lines[] = array_combine( $header, array_pad( array_slice( $line, 0, count( $header ) ), count( $header ), '' ) );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$roles = self::roles( array_diff( $header, self::SYSTEM ), $lines );
		$rows  = array();
		$skip  = 0;
		foreach ( $lines as $line ) {
			if ( 'true' === strtolower( trim( (string) ( $line['Archived'] ?? '' ) ) ) ) {
				++$skip;
				continue;
			}
			$draft     = 'true' === strtolower( trim( (string) ( $line['Draft'] ?? '' ) ) );
			$published = self::date( $line['Published On'] ?? '' );
			$row       = array(
				'post_title'  => (string) $line['Name'],
				'post_name'   => sanitize_title( (string) $line['Slug'] ),
				'post_status' => $draft || '' === $published ? 'draft' : 'publish',
				'post_date'   => '' !== $published ? $published : self::date( $line['Created On'] ?? '' ),
			);
			if ( $roles['content'] ) {
				$row['post_content'] = self::clean( $line[ $roles['content'] ] ?? '' );
			}
			if ( $roles['excerpt'] ) {
				$row['post_excerpt'] = wp_strip_all_tags( (string) ( $line[ $roles['excerpt'] ] ?? '' ) );
			}
			if ( $roles['image'] ) {
				$row['featured_image_url'] = esc_url_raw( trim( (string) ( $line[ $roles['image'] ] ?? '' ) ) );
			}
			if ( $roles['categories'] ) {
				$row['categories'] = implode( ', ', array_filter( array_map( 'trim', explode( ',', (string) ( $line[ $roles['categories'] ] ?? '' ) ) ) ) );
			}
			if ( $roles['tags'] ) {
				$row['tags'] = implode( ', ', array_filter( array_map( 'trim', explode( ',', (string) ( $line[ $roles['tags'] ] ?? '' ) ) ) ) );
			}
			$row['meta_webflow_item_id'] = (string) ( $line['Item ID'] ?? '' );
			foreach ( $roles['other'] as $column ) {
				$row[ 'meta_webflow_' . str_replace( '-', '_', sanitize_title( $column ) ) ] = (string) ( $line[ $column ] ?? '' );
			}
			$rows[] = $row;
		}
		return array(
			'rows'    => $rows,
			'skipped' => $skip,
		);
	}

	/** Which collection field is the body, the summary, the image, the categories and the tags. */
	private static function roles( array $columns, array $lines ) {
		$roles = array(
			'content'    => '',
			'excerpt'    => '',
			'image'      => '',
			'categories' => '',
			'tags'       => '',
			'other'      => array(),
		);
		$html  = static function ( $column ) use ( $lines ) {
			foreach ( $lines as $line ) {
				if ( preg_match( '/<(p|h[1-6]|ul|ol|figure|img|blockquote)\b/i', (string) ( $line[ $column ] ?? '' ) ) ) {
					return true;
				}
			}
			return false;
		};
		$url   = static function ( $column ) use ( $lines ) {
			foreach ( $lines as $line ) {
				$value = trim( (string) ( $line[ $column ] ?? '' ) );
				if ( '' !== $value ) {
					return (bool) preg_match( '~^https?://\S+$~i', $value );
				}
			}
			return false;
		};
		foreach ( $columns as $column ) {
			$name = strtolower( $column );
			if ( ! $roles['content'] && $html( $column ) && preg_match( '/body|content|post|text|article/', $name ) ) {
				$roles['content'] = $column;
			} elseif ( ! $roles['excerpt'] && ! $html( $column ) && preg_match( '/summary|excerpt|description|intro|teaser/', $name ) ) {
				$roles['excerpt'] = $column;
			} elseif ( ! $roles['image'] && $url( $column ) && preg_match( '/image|thumbnail|photo|cover|picture/', $name ) ) {
				$roles['image'] = $column;
			} elseif ( ! $roles['categories'] && preg_match( '/categor/', $name ) ) {
				$roles['categories'] = $column;
			} elseif ( ! $roles['tags'] && preg_match( '/^tags?$/', $name ) ) {
				$roles['tags'] = $column;
			} else {
				$roles['other'][] = $column;
			}
		}
		if ( ! $roles['content'] ) {
			foreach ( $roles['other'] as $i => $column ) {
				if ( $html( $column ) ) {
					$roles['content'] = $column;
					unset( $roles['other'][ $i ] );
					break;
				}
			}
		}
		return $roles;
	}
}
