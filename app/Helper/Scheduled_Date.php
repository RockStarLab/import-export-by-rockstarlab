<?php
/**
 * GMT date of a scheduled post received from another site.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A post scheduled for 09:00 goes out at 09:00 of the site it was sent to.
 */
class Scheduled_Date {

	/**
	 * GMT date to save with a received post.
	 *
	 * WordPress plans the publishing from post_date and checks post_date_gmt when the time comes.
	 * With the pair of a site in another time zone the two disagreed, and the post went out hours
	 * after the date shown in the admin. A published post keeps its pair: that is the real moment.
	 *
	 * @param array $post_data Received post.
	 * @return string
	 */
	public static function gmt( array $post_data ) {
		$gmt   = isset( $post_data['post_date_gmt'] ) ? (string) $post_data['post_date_gmt'] : '';
		$local = isset( $post_data['post_date'] ) ? (string) $post_data['post_date'] : '';
		if ( 'future' !== ( $post_data['post_status'] ?? '' ) || '' === $local ) {
			return $gmt;
		}
		$own = get_gmt_from_date( $local );
		return $own ? $own : $gmt;
	}
}
