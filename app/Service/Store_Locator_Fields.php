<?php
/**
 * WP Store Locator: address and contact columns for an import of stores.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the store meta fields of WP Store Locator, so they can be mapped
 * before the site has any store (meta keys are otherwise found from existing posts).
 */
class Store_Locator_Fields {

	const POST_TYPE = 'wpsl_stores';

	/** Whether the cache flush is already queued for this request. */
	private static $flush_queued = false;

	/** Hooks: stores written by Content Sync or an import drop WP Store Locator's cached search results. */
	public static function register() {
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'store_saved' ), 10, 1 );
		add_action( 'rsl_ie_import_item_saved', array( __CLASS__, 'store_saved' ), 10, 1 );
	}

	/**
	 * WP Store Locator keeps the first map search for a day and clears it only when a store
	 * is saved from its own edit screen, so the map would show the old phone or hours.
	 *
	 * @param int $post_id Saved post.
	 */
	public static function store_saved( $post_id ) {
		if ( self::$flush_queued || self::POST_TYPE !== get_post_type( (int) $post_id ) || ! function_exists( 'wpsl_flush_store_cache' ) ) {
			return;
		}
		self::$flush_queued = true;
		add_action( 'shutdown', array( __CLASS__, 'flush' ) );
	}

	/** Drops WP Store Locator's cached store searches once, after all stores of the request are saved. */
	public static function flush() {
		self::$flush_queued = false;
		if ( function_exists( 'wpsl_flush_store_cache' ) ) {
			wpsl_flush_store_cache();
		}
	}

	/**
	 * Import target fields for the WP Store Locator post type.
	 *
	 * @param string $post_type Post type being imported.
	 * @return array List of [ name, label ].
	 */
	public static function import_fields( $post_type ) {
		if ( self::POST_TYPE !== $post_type || ! post_type_exists( self::POST_TYPE ) ) {
			return array();
		}
		$labels = array(
			'address'  => __( 'Address', 'import-export-by-rockstarlab' ),
			'address2' => __( 'Address line 2', 'import-export-by-rockstarlab' ),
			'city'     => __( 'City', 'import-export-by-rockstarlab' ),
			'state'    => __( 'State', 'import-export-by-rockstarlab' ),
			'zip'      => __( 'Zip code', 'import-export-by-rockstarlab' ),
			'country'  => __( 'Country', 'import-export-by-rockstarlab' ),
			'lat'      => __( 'Latitude', 'import-export-by-rockstarlab' ),
			'lng'      => __( 'Longitude', 'import-export-by-rockstarlab' ),
			'phone'    => __( 'Phone', 'import-export-by-rockstarlab' ),
			'fax'      => __( 'Fax', 'import-export-by-rockstarlab' ),
			'email'    => __( 'Email', 'import-export-by-rockstarlab' ),
			'url'      => __( 'Store website', 'import-export-by-rockstarlab' ),
		);
		$out    = array();
		foreach ( $labels as $key => $label ) {
			$out[] = array(
				'name'  => 'meta_wpsl_' . $key,
				'label' => $label,
			);
		}
		return $out;
	}
}
