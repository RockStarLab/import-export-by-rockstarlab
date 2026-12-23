<?php
/** Carry Modula gallery images with their galleries and point gallery shortcodes and blocks at local IDs. */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A Modula gallery (post type modula-gallery) keeps its images in the modula-images meta, a list of items with
 * the attachment ID under "id", and a page shows it with [modula id="<gallery ID>"] or the modula/gallery block.
 * The sender adds the images to the gallery media; after the batch is saved, the receiver points the items at the
 * local attachments and the shortcodes and blocks at the local gallery. A page whose gallery is not on this site
 * yet is fixed by a later batch.
 */
class Sync_Modula {
	const TYPE         = 'modula-gallery';
	const META         = 'modula-images';
	const META_V2      = 'modula_images_v2';
	const PENDING_META = '_rsl_ie_modula_pending'; // Post: source gallery IDs in its content that are not local yet.
	const MAX_PENDING  = 100;
	const MAX_IMAGES   = 500;
	const PATTERN      = '/(\[modula\b[^\]]*?\bid\s*=\s*["\']?)(\d+)|(<!--\s*wp:modula\/gallery\s+\{[^}]*?"id"\s*:\s*"?)(\d+)/i';

	/** @var int[] Local post IDs received in this batch. */
	private static $received = array();

	public static function register() {
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 1 );
	}

	private static function active() {
		return post_type_exists( self::TYPE );
	}

	/** Receiver: remember the post until the batch is saved. */
	public static function received( $post_id ) {
		self::$received[] = (int) $post_id;
	}

	/** Gallery items (arrays with the attachment ID under "id"). */
	private static function items( $post_id ) {
		$items = get_post_meta( $post_id, self::META, true );
		return is_array( $items ) ? array_slice( array_values( array_filter( $items, 'is_array' ) ), 0, self::MAX_IMAGES ) : array();
	}

	/** Attachment IDs of a gallery. */
	private static function attachments( $post_id ) {
		$ids = array();
		foreach ( self::items( $post_id ) as $item ) {
			if ( ! empty( $item['id'] ) && is_numeric( $item['id'] ) ) {
				$ids[] = (int) $item['id'];
			}
		}
		return $ids;
	}

	/**
	 * Images of a gallery, to send with it.
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	public static function file_ids( $post_id ) {
		if ( self::TYPE !== get_post_type( $post_id ) ) {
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
			if ( self::TYPE === get_post_type( $post_id ) && metadata_exists( 'post', $post_id, self::META ) ) {
				$local  = array();
				$copies = array_flip( array_map( 'intval', $image_map ) );
				foreach ( self::items( $post_id ) as $item ) {
					$id = isset( $item['id'] ) && is_numeric( $item['id'] ) ? (int) $item['id'] : 0;
					if ( $id && isset( $copies[ $id ] ) ) {
						$item['id'] = $id; // The meta sync already pointed it at the local copy.
					} elseif ( $id && ! empty( $image_map[ $id ] ) ) {
						$item['id'] = (int) $image_map[ $id ];
					} else {
						continue; // An image that did not travel would point at another file here.
					}
					$local[] = $item;
				}
				update_post_meta( $post_id, self::META, wp_slash( $local ) );
				self::fix_v2( $post_id, $image_map );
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
	 * Modula 3 also keeps the images as JSON in modula_images_v2 (an envelope with "items", or a bare list),
	 * which the meta sync copies as text with the attachment IDs of the source site. Point image rows at the
	 * local copies, drop images that did not travel, keep embedded rows (content blocks, shortcodes) as they are.
	 *
	 * @param int   $post_id   Local gallery.
	 * @param array $image_map Source attachment ID => local attachment ID.
	 */
	private static function fix_v2( $post_id, array $image_map ) {
		if ( ! metadata_exists( 'post', $post_id, self::META_V2 ) ) {
			return;
		}
		$raw  = get_post_meta( $post_id, self::META_V2, true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $data ) ) {
			return;
		}
		$envelope = isset( $data['items'] ) && is_array( $data['items'] );
		$rows     = $envelope ? $data['items'] : $data;
		$local    = array();
		$copies   = array_flip( array_map( 'intval', $image_map ) );
		foreach ( array_slice( array_values( $rows ), 0, self::MAX_IMAGES ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$is_image = ! isset( $row['type'] ) || in_array( $row['type'], array( '', 'image', 'attachment' ), true );
			if ( $is_image && isset( $row['id'] ) && is_numeric( $row['id'] ) ) {
				$id = (int) $row['id'];
				if ( isset( $copies[ $id ] ) ) {
					$row['id'] = $id; // Modula already rebuilt this row from the local modula-images.
				} elseif ( ! empty( $image_map[ $id ] ) ) {
					$row['id'] = (int) $image_map[ $id ];
				} else {
					continue;
				}
			}
			$local[] = $row;
		}
		if ( $envelope ) {
			$data['items'] = $local;
		} else {
			$data = $local;
		}
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false !== $json ) {
			update_post_meta( $post_id, self::META_V2, wp_slash( is_string( $raw ) ? $json : $data ) );
		}
	}

	/**
	 * Gallery IDs in [modula id] shortcodes and modula/gallery blocks.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function ids_in_content( $content ) {
		if ( '' === $content || false === stripos( $content, 'modula' ) ) {
			return array();
		}
		preg_match_all( self::PATTERN, $content, $m );
		$m = array( 1 => $m[2], 2 => $m[4] );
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
				self::PATTERN,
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
		}
		if ( $pending ) {
			update_post_meta( $post_id, self::PENDING_META, $pending );
		} else {
			delete_post_meta( $post_id, self::PENDING_META );
		}
	}

	/** Local copy of a source gallery: from this batch, or from an earlier sync. */
	private static function local_gallery( $source_id, array $map ) {
		if ( ! empty( $map[ $source_id ] ) && self::TYPE === get_post_type( (int) $map[ $source_id ] ) ) {
			return (int) $map[ $source_id ];
		}
		$found = get_posts(
			array(
				'post_type'        => self::TYPE,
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
