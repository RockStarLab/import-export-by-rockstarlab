<?php
/**
 * Find a post by its path in the given post types only.
 *
 * @package RockStarLab\ImportExport
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress's get_page_by_path() also returns a media file with the same slug ("Roof terrace" the
 * picture for "Roof terrace" the project). A post must never be matched to a file.
 */
class Post_By_Path {
	/**
	 * Same arguments as get_page_by_path(), without the surprise attachment.
	 *
	 * @param string          $path       Path or slug.
	 * @param string|string[] $post_types Post types to look in.
	 * @return \WP_Post|null
	 */
	public static function find( $path, $post_types ) {
		$post = get_page_by_path( $path, OBJECT, $post_types );
		return $post instanceof \WP_Post && in_array( $post->post_type, (array) $post_types, true ) ? $post : null;
	}
}
