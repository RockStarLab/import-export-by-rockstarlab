<?php
/**
 * Content Sync: ACF links to posts that are not on this site yet are completed once those posts arrive.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers which IDs in Relationship / Post Object / Page Link values still are IDs of the source site.
 */
class Sync_Pending_Refs {
	/** [ meta key => source-site post IDs still standing in its value ]. */
	const META_KEY = '_rsl_ie_pending_post_refs';

	/**
	 * Store the unresolved IDs of a synced post, or forget them when there are none.
	 *
	 * @param int   $post_id Local post ID.
	 * @param array $refs    Meta key => source IDs.
	 * @return void
	 */
	public static function remember( $post_id, array $refs ) {
		$refs = array_filter( $refs );
		if ( $refs ) {
			update_post_meta( $post_id, self::META_KEY, $refs );
		} else {
			delete_post_meta( $post_id, self::META_KEY );
		}
	}

	/**
	 * Point the waiting links at the posts that have just arrived.
	 *
	 * @param array $map Source post ID => local post ID.
	 * @return int[] Local IDs of the posts that were completed.
	 */
	public static function adopt( array $map ) {
		$map = array_filter( array_map( 'intval', $map ) );
		if ( ! $map ) {
			return array();
		}
		global $wpdb;
		$waiting = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id LIMIT 1000", self::META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Few rows, any post type.
		$done    = array();
		foreach ( array_map( 'intval', $waiting ) as $post_id ) {
			$refs = get_post_meta( $post_id, self::META_KEY, true );
			if ( ! is_array( $refs ) || ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$origin = (string) get_post_meta( $post_id, '_rsl_ie_origin_site', true );
			$left   = array();
			foreach ( $refs as $key => $ids ) {
				$value = get_post_meta( $post_id, $key, true );
				$items = is_array( $value ) ? $value : array( $value );
				foreach ( array_map( 'intval', (array) $ids ) as $id ) {
					$at = array_search( (string) $id, array_map( static function ( $item ) { return is_scalar( $item ) ? (string) $item : ''; }, $items ), true );
					if ( false === $at ) {
						continue; // Changed on this site in the meantime.
					}
					// The same number on a third site is another post.
					if ( empty( $map[ $id ] ) || $origin !== (string) get_post_meta( $map[ $id ], '_rsl_ie_origin_site', true ) ) {
						$left[ $key ][] = $id;
						continue;
					}
					$items[ $at ] = is_string( $items[ $at ] ) ? (string) $map[ $id ] : $map[ $id ];
					$done[]       = $post_id;
				}
				$items = is_array( $value ) ? $items : $items[0];
				if ( $items !== $value ) {
					update_post_meta( $post_id, $key, $items );
				}
			}
			self::remember( $post_id, $left );
		}
		return array_values( array_unique( $done ) );
	}
}
