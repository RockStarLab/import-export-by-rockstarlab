<?php
/**
 * Content Sync: WPCode snippets. WPCode runs active snippets from a cache (option "wpcode_snippets")
 * that it rebuilds only when a snippet is saved in its own editor, so snippets that arrive by sync
 * were saved but did not run until someone opened and saved each one. The receiver rebuilds the
 * cache once the batch with snippets is saved (after their location terms are set).
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

class Sync_WPCode {

	const TYPE = 'wpcode';

	/** Register the receiver hook. */
	public static function register() {
		add_action( 'rsl_ie_sync_posts_received', array( __CLASS__, 'received' ), 20, 1 );
	}

	/**
	 * Receiver: rebuild the WPCode snippet cache when the batch had snippets.
	 *
	 * @param array $map Source post ID => local post ID.
	 * @return void
	 */
	public static function received( $map ) {
		if ( ! function_exists( 'wpcode' ) || ! post_type_exists( self::TYPE ) ) {
			return;
		}
		foreach ( (array) $map as $local_id ) {
			if ( self::TYPE === get_post_type( (int) $local_id ) ) {
				self::rebuild();
				return;
			}
		}
	}

	/** Rebuild the cache of active snippets the way WPCode does after a save. */
	public static function rebuild() {
		$wpcode = wpcode();
		if ( is_object( $wpcode ) && isset( $wpcode->cache ) && is_object( $wpcode->cache ) && method_exists( $wpcode->cache, 'cache_all_loaded_snippets' ) ) {
			$wpcode->cache->cache_all_loaded_snippets();
		}
	}
}
