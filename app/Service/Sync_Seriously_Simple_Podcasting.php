<?php
/** Carry the audio files of Seriously Simple Podcasting episodes with Content Sync (push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * An episode keeps its media file as a URL in the audio_file and enclosure meta. The sender adds
 * the attachment behind that URL to the media of the post, so the file travels with it; the
 * receiver points both meta at the local copy, so the player and the feed work on the other site.
 */
class Sync_Seriously_Simple_Podcasting {
	const META_KEYS = array( 'audio_file', 'enclosure' );

	/** Episode post types: podcast, plus the post types the plugin settings add. */
	private static function is_episode( $post_id ) {
		if ( ! function_exists( 'ssp_post_types' ) && ! post_type_exists( 'podcast' ) ) {
			return false;
		}
		$types = function_exists( 'ssp_post_types' ) ? (array) ssp_post_types( true ) : array( 'podcast' );
		return in_array( get_post_type( $post_id ), $types, true );
	}

	/**
	 * Attachment IDs of the media files of an episode.
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	public static function file_ids( $post_id ) {
		if ( ! self::is_episode( $post_id ) ) {
			return array();
		}
		$out = array();
		foreach ( self::META_KEYS as $key ) {
			$url = get_post_meta( (int) $post_id, $key, true );
			$id  = is_string( $url ) && '' !== $url ? (int) \RockStarLab\ImportExport\Helper\Content_Sync_Media::attachment_url_to_original_postid( $url ) : 0;
			if ( $id > 0 && 'attachment' === get_post_type( $id ) ) {
				$out[] = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Receiver: point the media file of received episodes at the local copies.
	 *
	 * @param int[] $post_ids      Local posts of this sync.
	 * @param array $image_map     Source attachment ID => local attachment ID.
	 * @param array $image_sources Source media payload.
	 * @return void
	 */
	public static function fix_received( array $post_ids, array $image_map, array $image_sources ) {
		if ( ! $image_map ) {
			return;
		}
		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $post_id ) {
			if ( $post_id <= 0 || ! self::is_episode( $post_id ) ) {
				continue;
			}
			foreach ( self::META_KEYS as $key ) {
				$url = get_post_meta( $post_id, $key, true );
				if ( ! is_string( $url ) || '' === $url ) {
					continue;
				}
				$fixed = \RockStarLab\ImportExport\Helper\Content_Sync_Replacer::fix_local_image_urls_in_content( $url, $image_map, $image_sources );
				$local = is_string( $fixed ) ? (int) \RockStarLab\ImportExport\Helper\Content_Sync_Media::attachment_url_to_original_postid( $fixed ) : 0;
				if ( $local <= 0 || ! in_array( $local, array_map( 'intval', $image_map ), true ) ) {
					continue;
				}
				$local_url = wp_get_attachment_url( $local );
				if ( $local_url && $local_url !== $url ) {
					update_post_meta( $post_id, $key, $local_url );
				}
			}
		}
	}
}
