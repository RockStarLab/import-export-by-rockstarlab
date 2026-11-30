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
