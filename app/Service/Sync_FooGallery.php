<?php
/** Carry FooGallery images with their galleries and point gallery shortcodes and blocks at local IDs. */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A FooGallery gallery keeps its images as attachment IDs in foogallery_attachments, and a page shows it with
 * [foogallery id="<gallery ID>"] or the fooplugins/foogallery block. The sender adds the images to the gallery
 * media; after the batch is saved, the receiver points the image IDs at the local attachments and the shortcodes
 * and blocks at the local gallery. A page whose gallery is not on this site yet is fixed by a later batch.
 */
class Sync_FooGallery {
	const META         = 'foogallery_attachments';
	const PENDING_META = '_rsl_ie_foogallery_pending'; // Post: source gallery IDs in its content that are not local yet.
	const MAX_PENDING  = 100;
	const MAX_IMAGES   = 500;

	/** @var int[] Local post IDs received in this batch. */
	private static $received = array();

	public static function register() {
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 1 );
	}

	private static function active() {
		return post_type_exists( 'foogallery' );
	}

	/** Receiver: remember the post until the batch is saved. */
	public static function received( $post_id ) {
		self::$received[] = (int) $post_id;
	}

	/** Attachment IDs of a gallery. */
	private static function attachments( $post_id ) {
		$ids = get_post_meta( $post_id, self::META, true );
		return is_array( $ids ) ? array_slice( array_values( array_filter( array_map( 'intval', $ids ) ) ), 0, self::MAX_IMAGES ) : array();
	}

	/**
	 * Images of a gallery, to send with it.
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	public static function file_ids( $post_id ) {
		if ( 'foogallery' !== get_post_type( $post_id ) ) {
			return array();
		}
		return array_values(
			array_filter(
				self::attachments( $post_id ),
				static function ( $id ) {
					return 'attachment' === get_post_type( $id );
				}
			)
		);
	}

	/**
	 * Receiver: local images for received galleries, local gallery IDs in received and waiting posts.
	 *
	 * @param array $source_to_local Source post ID => local post ID for this batch.
	 * @param array $image_map       Source attachment ID => local attachment ID.
	 */
	public static function fix_received( array $source_to_local, array $image_map ) {
		$posts          = array_values( array_unique( array_filter( self::$received ) ) );
		self::$received = array();
		if ( ! $posts || ! self::active() ) {
			return;
		}
		$map = array();
		foreach ( $source_to_local as $s => $l ) {
			$map[ (int) $s ] = (int) $l;
		}
		foreach ( $posts as $post_id ) {
			if ( 'foogallery' === get_post_type( $post_id ) && metadata_exists( 'post', $post_id, self::META ) ) {
				$local  = array();
				$copies = array_flip( array_map( 'intval', $image_map ) );
				foreach ( self::attachments( $post_id ) as $id ) {
					if ( ! empty( $image_map[ $id ] ) ) {
						$local[] = (int) $image_map[ $id ];
					} elseif ( isset( $copies[ $id ] ) ) {
						$local[] = $id; // Already pointed at the local copy by the meta sync.
					}
				}
				update_post_meta( $post_id, self::META, $local );
				delete_post_meta( $post_id, 'foogallery_cache' ); // HTML built from the source images.
			}
			self::fix_links( $post_id, self::ids_in_content( (string) get_post_field( 'post_content', $post_id ) ), $map );
		}
		$waiting = get_posts(
			array(
				'post_type'        => 'any',
				'post_status'      => 'any',
				'posts_per_page'   => self::MAX_PENDING,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_key'         => self::PENDING_META, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( array_map( 'intval', $waiting ) as $waiting_id ) {
			if ( ! in_array( $waiting_id, $posts, true ) ) {
				self::fix_links( $waiting_id, array_map( 'intval', (array) get_post_meta( $waiting_id, self::PENDING_META, true ) ), $map );
			}
		}
	}

	/**
	 * Gallery IDs in [foogallery id] shortcodes and fooplugins/foogallery blocks.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function ids_in_content( $content ) {
		if ( '' === $content || false === stripos( $content, 'foogallery' ) ) {
			return array();
		}
		preg_match_all( '/\[foogallery\b[^\]]*?\bid\s*=\s*["\']?(\d+)|<!--\s*wp:fooplugins\/foogallery\s+\{[^}]*?"id"\s*:\s*"?(\d+)/i', $content, $m );
		$ids = array();
		foreach ( array_merge( $m[1], $m[2] ) as $id ) {
			if ( '' !== $id ) {
				$ids[] = (int) $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Point the shortcodes and blocks of a post at local galleries; remember the ones not here yet.
	 *
	 * @param int   $post_id Local post.
	 * @param int[] $ids     Source gallery IDs still in its content.
	 * @param array $map     Source post ID => local post ID for this batch.
	 */
	private static function fix_links( $post_id, array $ids, array $map ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids ) {
			delete_post_meta( $post_id, self::PENDING_META );
			return;
		}
		$local   = array();
		$pending = array();
		foreach ( $ids as $id ) {
			$l = self::local_gallery( $id, $map );
			if ( $l > 0 ) {
				$local[ $id ] = $l;
			} else {
				$pending[] = $id;
			}
		}
		if ( $local ) {
			$content = (string) get_post_field( 'post_content', $post_id );
			$fixed   = preg_replace_callback(
				'/(\[foogallery\b[^\]]*?\bid\s*=\s*["\']?)(\d+)|(<!--\s*wp:fooplugins\/foogallery\s+\{[^}]*?"id"\s*:\s*"?)(\d+)/i',
				static function ( $m ) use ( $local ) {
					if ( '' !== $m[1] ) {
						return isset( $local[ (int) $m[2] ] ) ? $m[1] . $local[ (int) $m[2] ] : $m[0];
					}
					return isset( $local[ (int) $m[4] ] ) ? $m[3] . $local[ (int) $m[4] ] : $m[0];
				},
				$content
			);
			if ( is_string( $fixed ) && $fixed !== $content ) {
				global $wpdb;
				// Direct update: no revisions, no save_post handlers for a link fix.
				$wpdb->update( $wpdb->posts, array( 'post_content' => $fixed ), array( 'ID' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				clean_post_cache( (int) $post_id );
			}
			// FooGallery lists the galleries a post uses in _foogallery rows.
			foreach ( $local as $source => $gallery ) {
				if ( in_array( (string) $source, array_map( 'strval', get_post_meta( $post_id, '_foogallery', false ) ), true ) ) {
					delete_post_meta( $post_id, '_foogallery', $source );
				}
				if ( ! in_array( (string) $gallery, array_map( 'strval', get_post_meta( $post_id, '_foogallery', false ) ), true ) ) {
					add_post_meta( $post_id, '_foogallery', $gallery );
				}
			}
		}
		if ( $pending ) {
			update_post_meta( $post_id, self::PENDING_META, $pending );
		} else {
			delete_post_meta( $post_id, self::PENDING_META );
		}
	}

	/** Local copy of a source gallery: from this batch, or from an earlier sync. */
	private static function local_gallery( $source_id, array $map ) {
		if ( ! empty( $map[ $source_id ] ) && 'foogallery' === get_post_type( (int) $map[ $source_id ] ) ) {
			return (int) $map[ $source_id ];
		}
		$found = get_posts(
			array(
				'post_type'        => 'foogallery',
				'post_status'      => 'any',
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_key'         => '_rsl_ie_original_post_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $source_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return $found ? (int) $found[0] : 0;
	}
}
