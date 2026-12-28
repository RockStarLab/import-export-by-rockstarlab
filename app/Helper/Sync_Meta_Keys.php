<?php
/**
 * Custom fields a synced post last exchanged with another site.
 *
 * On an update the receiving post loses the fields the sender no longer has:
 * a field deleted on staging disappears on live. Fields that only the
 * receiving site has (a view counter, a booking form ID written by another
 * plugin on live) were never part of the exchange and must stay. So every
 * post remembers the keys it last sent or received, and only those keys can
 * be removed. A post with no record yet (synced by an older version) loses
 * nothing on its first update; the record starts with that update.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Sync_Meta_Keys {

	const META = '_rsl_ie_sync_meta_keys';

	/**
	 * Remember the meta keys of a payload this post sent or received.
	 *
	 * @param int   $post_id Local post.
	 * @param array $keys    Meta keys of the payload.
	 * @return void
	 */
	public static function remember( $post_id, array $keys ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}
		$keys = array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $keys ),
					static function ( $key ) {
						return '' !== $key && 0 !== strpos( $key, '_rsl_ie_' );
					}
				)
			)
		);
		sort( $keys );
		update_post_meta( $post_id, self::META, $keys );
	}

	/**
	 * Keys this post last exchanged, or null when it has no record yet.
	 *
	 * @param int $post_id Local post.
	 * @return string[]|null
	 */
	public static function known( $post_id ) {
		if ( ! metadata_exists( 'post', (int) $post_id, self::META ) ) {
			return null;
		}
		$keys = get_post_meta( (int) $post_id, self::META, true );
		return is_array( $keys ) ? array_map( 'strval', $keys ) : array();
	}

	/**
	 * Whether a key missing from the incoming payload may be deleted here.
	 *
	 * @param string[]|null $known Result of known().
	 * @param string        $key   Local meta key.
	 * @return bool
	 */
	public static function may_delete( $known, $key ) {
		return is_array( $known ) && in_array( (string) $key, $known, true );
	}
}
