<?php
/** Read a Ghost content export (JSON) as post and page rows. */
namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Ghost Admin exports the whole site as one JSON file: {"db":[{"meta":{"version":...},
 * "data":{"posts":[...],"tags":[...],"posts_tags":[...],"users":[...],"posts_authors":[...],
 * "posts_meta":[...],"settings":[...],...}}]}. Posts and pages share the posts list (type),
 * tags, authors and the feature image alt text sit in their own lists, dates are UTC
 * ("2026-09-14 08:30:00"), and every address on the Ghost site starts with the placeholder
 * __GHOST_URL__. Here every post and page becomes a row: title, slug, status, date in site
 * time, HTML body, excerpt, feature image with alt text and caption, public tags in Ghost's
 * order, the primary author by name and email, SEO title and description, and ghost_* custom
 * fields. Links to the Ghost site's own pages (posts, tags) point at this site; files under
 * __GHOST_URL__/content/ (images, media) keep the placeholder, which the Replace links option
 * turns into the Ghost site's address so they can be downloaded.
 */
class Ghost_Export {
	const PLACEHOLDER = '__GHOST_URL__';

	/** The Ghost data lists of a file, or null when the file is not a Ghost export. */
	private static function data( $path ) {
		$size = is_readable( $path ) ? filesize( $path ) : false;
		if ( false === $size || $size > 64 * MB_IN_BYTES ) {
			return null;
		}
		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return null;
		}
		$head = (string) fread( $handle, 2048 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! preg_match( '/^\s*(?:\xEF\xBB\xBF)?\{\s*"db"\s*:/', $head ) ) {
			return null;
		}
		$json = json_decode( (string) file_get_contents( $path ), true, 512 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$db   = is_array( $json ) && isset( $json['db'][0] ) && is_array( $json['db'][0] ) ? $json['db'][0] : null;
		if ( ! $db || empty( $db['meta']['version'] ) || ! isset( $db['data']['posts'] ) || ! is_array( $db['data']['posts'] ) ) {
			return null;
		}
		return $db['data'];
	}

	/** Whether a JSON file is a Ghost content export. */
	public static function is_export( $path ) {
		return null !== self::data( $path );
	}

	/** Site-time date from a Ghost UTC date, or ''. */
	private static function date( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$ts = strtotime( preg_match( '/[zZ]$|[+-]\d\d:?\d\d$/', $value ) ? $value : $value . ' UTC' );
		return false === $ts ? '' : wp_date( 'Y-m-d H:i:s', $ts );
	}

	/** Ghost HTML with links to the Ghost site pointing here and without Ghost's srcset sizes. */
	private static function html( $html ) {
		$html = (string) $html;
		// Ghost's resized copies (content/images/size/w600/...) are not imported: WordPress makes its own.
		$html = preg_replace( '/\s(?:srcset|sizes)="[^"]*"/i', '', $html );
		$home = untrailingslashit( home_url() );
		return (string) preg_replace_callback(
			'#' . preg_quote( self::PLACEHOLDER, '#' ) . '(/(?!content/)[^"\'\s<>]*)?(?=["\'\s<>]|$)#',
			static function ( $m ) use ( $home ) {
				return $home . ( isset( $m[1] ) && '' !== $m[1] ? $m[1] : '/' );
			},
			$html
		);
	}

	/**
	 * Rows of a Ghost export.
	 *
	 * @param string $path File path.
	 * @return array|null [ 'rows' => [...], 'posts' => int, 'pages' => int, 'skipped' => int ] or null.
	 */
	public static function rows( $path ) {
		$data = self::data( $path );
		if ( null === $data ) {
			return null;
		}
		$list = static function ( $name ) use ( $data ) {
			return isset( $data[ $name ] ) && is_array( $data[ $name ] ) ? $data[ $name ] : [];
		};
		$tags = [];
		foreach ( $list( 'tags' ) as $tag ) {
			$name = trim( (string) ( $tag['name'] ?? '' ) );
			// Internal tags (#newsletter) organise the Ghost site and are not shown to readers.
			if ( '' !== $name && 'internal' !== ( $tag['visibility'] ?? '' ) && '#' !== $name[0] ) {
				$tags[ (string) $tag['id'] ] = $name;
			}
		}
		$post_tags = [];
		foreach ( $list( 'posts_tags' ) as $link ) {
			$post_tags[ (string) ( $link['post_id'] ?? '' ) ][ (int) ( $link['sort_order'] ?? 0 ) * 1000 + count( $post_tags[ (string) ( $link['post_id'] ?? '' ) ] ?? [] ) ] = (string) ( $link['tag_id'] ?? '' );
		}
		$users = [];
		foreach ( $list( 'users' ) as $user ) {
			$users[ (string) $user['id'] ] = [ trim( (string) ( $user['name'] ?? '' ) ), trim( (string) ( $user['email'] ?? '' ) ) ];
		}
		$post_authors = [];
		foreach ( $list( 'posts_authors' ) as $link ) {
			$post_authors[ (string) ( $link['post_id'] ?? '' ) ][ (int) ( $link['sort_order'] ?? 0 ) * 1000 + count( $post_authors[ (string) ( $link['post_id'] ?? '' ) ] ?? [] ) ] = (string) ( $link['author_id'] ?? '' );
		}
		$meta = [];
		foreach ( $list( 'posts_meta' ) as $item ) {
			$meta[ (string) ( $item['post_id'] ?? '' ) ] = $item;
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			$seo = [ '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_canonical' ];
		} elseif ( Seo_Fields::is_rank_math_active() ) {
			$seo = [ 'rank_math_title', 'rank_math_description', 'rank_math_canonical_url' ];
		} else {
			$seo = [ 'meta_ghost_meta_title', 'meta_ghost_meta_description', 'meta_ghost_canonical_url' ];
		}
		$rows    = [];
		$counts  = [ 'posts' => 0, 'pages' => 0, 'skipped' => 0 ];
		foreach ( $data['posts'] as $post ) {
			if ( ! is_array( $post ) ) {
				continue;
			}
			$type = 'page' === ( $post['type'] ?? 'post' ) ? 'page' : 'post';
			$id   = (string) ( $post['id'] ?? '' );
			$m    = $meta[ $id ] ?? [];
			// An email-only newsletter (status "sent", or email_only) was never on the site.
			if ( 'sent' === ( $post['status'] ?? '' ) || ! empty( $m['email_only'] ) ) {
				++$counts['skipped'];
				continue;
			}
			$status = [
				'published' => 'publish',
				'scheduled' => 'future',
			][ (string) ( $post['status'] ?? '' ) ] ?? 'draft';
			$row = [
				'post_title'   => (string) ( $post['title'] ?? '' ),
				'post_name'    => sanitize_title( (string) ( $post['slug'] ?? '' ) ),
				'post_status'  => $status,
				'post_date'    => 'draft' === $status ? '' : self::date( $post['published_at'] ?? '' ),
				'post_content' => self::html( $post['html'] ?? '' ),
				'post_excerpt' => (string) ( $post['custom_excerpt'] ?? '' ),
			];
			$image = trim( (string) ( $post['feature_image'] ?? '' ) );
			$row['featured_image_url']     = $image;
			$row['featured_image_alt']     = '' !== $image ? (string) ( $m['feature_image_alt'] ?? '' ) : '';
			$row['featured_image_caption'] = '' !== $image ? wp_strip_all_tags( (string) ( $m['feature_image_caption'] ?? '' ) ) : '';
			$names = [];
			$order = $post_tags[ $id ] ?? [];
			ksort( $order );
			foreach ( $order as $tag_id ) {
				if ( isset( $tags[ $tag_id ] ) ) {
					$names[] = $tags[ $tag_id ];
				}
			}
			$row['tags'] = 'post' === $type ? implode( ', ', $names ) : '';
			$authors = $post_authors[ $id ] ?? [];
			ksort( $authors );
			$people = [];
			foreach ( $authors as $author_id ) {
				if ( isset( $users[ $author_id ] ) ) {
					$people[] = $users[ $author_id ];
				}
			}
			$row['author_name']  = $people ? $people[0][0] : '';
			$row['author_email'] = $people ? $people[0][1] : '';
			// SEO title, description and canonical address go to the active SEO plugin's fields.
			$row[ $seo[0] ] = (string) ( $m['meta_title'] ?? '' );
			$row[ $seo[1] ] = (string) ( $m['meta_description'] ?? '' );
			$row[ $seo[2] ] = (string) ( $post['canonical_url'] ?? '' );
			// Not "post_type": a Posts import takes the posts of the file and skips its pages.
			$row['ghost_type']            = $type;
			$row['meta_ghost_id']         = $id;
			$row['meta_ghost_visibility'] = (string) ( $post['visibility'] ?? 'public' );
			$row['meta_ghost_authors']    = implode( ', ', array_column( $people, 0 ) );
			$rows[] = $row;
			++$counts[ $type . 's' ];
		}
		return [ 'rows' => $rows ] + $counts;
	}
}
