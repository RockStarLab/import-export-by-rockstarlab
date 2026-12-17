<?php
/** Carry Envira Gallery galleries with the posts that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A post shows a gallery through [envira-gallery id="N"] or the block
 * <!-- wp:envira/envira-gallery {"galleryId":N} /-->. The gallery is an envira post whose
 * _eg_gallery_data meta keeps its settings and its images keyed by attachment ID, with each
 * image's address, title, alt, caption and link. Copying the post alone leaves the other site
 * pointing at a gallery it does not have. The sender adds the gallery and its images; the receiver
 * saves the gallery with the local image copies and re-points the IDs in the content.
 */
class Sync_Envira_Gallery {
	const TYPE             = 'envira';
	const DATA_META        = '_eg_gallery_data';
	const PAYLOAD_KEY      = 'rsl_ie_envira';
	const SOURCE_ID_META   = '_rsl_ie_source_envira_id';
	const SOURCE_SITE_META = '_rsl_ie_source_envira_site';
	const MAX_GALLERIES    = 10;
	const MAX_IMAGES       = 500;

	/** Source attachment ID => local attachment ID of the sync being received. */
	private static $image_map = array();

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	/** The receiver's image map for the posts being saved (set before the posts are saved). */
	public static function set_image_map( $map ) {
		self::$image_map = is_array( $map ) ? array_map( 'intval', $map ) : array();
	}

	private static function active() {
		return post_type_exists( self::TYPE );
	}

	/**
	 * Gallery IDs shown by post content.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, 'envira' ) ) {
			return array();
		}
		preg_match_all( '/\[envira-gallery\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:envira\/envira-gallery\s+\{[^}]*"galleryId"\s*:\s*"?(\d+)/', $content, $m );
		return array_values( array_unique( array_filter( array_map( 'intval', array_merge( $m[1], $m[2] ) ) ) ) );
	}

	/** Gallery data of a gallery post, or null. */
	private static function data( $id ) {
		if ( self::TYPE !== get_post_type( $id ) ) {
			return null;
		}
		$data = get_post_meta( $id, self::DATA_META, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Images used by the galleries of a post.
	 *
	 * @param string $content Post content.
	 * @return int[] Attachment IDs.
	 */
	public static function image_ids( $content ) {
		$out = array();
		if ( ! self::active() ) {
			return $out;
		}
		foreach ( array_slice( self::refs( $content ), 0, self::MAX_GALLERIES ) as $id ) {
			$data = self::data( $id );
			if ( $data && is_array( $data['gallery'] ?? null ) ) {
				$out = array_merge( $out, array_map( 'intval', array_slice( array_keys( $data['gallery'] ), 0, self::MAX_IMAGES ) ) );
			}
		}
		return array_values( array_unique( array_filter( $out, static function ( $id ) { return $id > 0 && 'attachment' === get_post_type( $id ); } ) ) );
	}

	/**
	 * Sender: add the galleries a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post ) {
			return $post_data;
		}
		$out = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_GALLERIES ) as $id ) {
			$data    = self::data( $id );
			$gallery = get_post( $id );
			if ( ! $data || ! $gallery || ! current_user_can( 'read_post', $id ) ) {
				continue;
			}
			$out[ $id ] = array(
				'site'        => untrailingslashit( home_url() ),
				'origin_id'   => (int) get_post_meta( $id, self::SOURCE_ID_META, true ),
				'origin_site' => (string) get_post_meta( $id, self::SOURCE_SITE_META, true ),
				'title'       => $gallery->post_title,
				'slug'        => $gallery->post_name,
				'status'      => $gallery->post_status,
				'data'        => $data,
			);
		}
		if ( $out ) {
			$post_data[ self::PAYLOAD_KEY ] = $out;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the galleries of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$galleries = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $galleries ) || ! $galleries || ! self::active() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$map = self::import( $galleries );
		if ( ! $map ) {
			return;
		}
		$content = (string) get_post_field( 'post_content', $post_id, 'raw' );
		$fixed   = self::apply( $content, $map );
		if ( $fixed !== $content ) {
			global $wpdb;
			// Direct update: the post is mid-save, and its own hooks run when the sync finishes it.
			$wpdb->update( $wpdb->posts, array( 'post_content' => $fixed ), array( 'ID' => (int) $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( (int) $post_id );
		}
	}

	/**
	 * Create or update galleries from received data.
	 *
	 * @param array $galleries Source gallery ID => [site, title, slug, status, data].
	 * @return array Source ID => local gallery ID.
	 */
	public static function import( array $galleries ) {
		$map = array();
		foreach ( array_slice( $galleries, 0, self::MAX_GALLERIES, true ) as $source_id => $g ) {
			$source_id = absint( $source_id );
			$data      = is_array( $g ) && is_array( $g['data'] ?? null ) ? $g['data'] : null;
			if ( ! $source_id || ! $data ) {
				continue;
			}
			$site  = untrailingslashit( esc_url_raw( (string) ( $g['site'] ?? '' ) ) );
			$local = self::find( $source_id, $site, $g );
			if ( $local && ! current_user_can( 'edit_post', $local ) ) {
				$map[ $source_id ] = $local;
				continue;
			}
			$args = array(
				'post_type'   => self::TYPE,
				'post_title'  => sanitize_text_field( (string) ( $g['title'] ?? '' ) ),
				'post_status' => in_array( $g['status'] ?? '', array( 'publish', 'draft', 'private' ), true ) ? $g['status'] : 'publish',
			);
			if ( ! $local && '' !== (string) ( $g['slug'] ?? '' ) ) {
				$args['post_name'] = sanitize_title( (string) $g['slug'] );
			}
			if ( $local ) {
				$args['ID'] = $local;
				$local      = wp_update_post( wp_slash( $args ), true );
			} else {
				$local = wp_insert_post( wp_slash( $args ), true );
			}
			if ( is_wp_error( $local ) || ! $local ) {
				continue;
			}
			$local = (int) $local;
			self::save_data( $local, $data );
			update_post_meta( $local, self::SOURCE_ID_META, $source_id );
			update_post_meta( $local, self::SOURCE_SITE_META, $site );
			$map[ $source_id ] = $local;
		}
		return $map;
	}

	/** Save gallery data with local image IDs and addresses; images that did not arrive are left out. */
	private static function save_data( $local, array $data ) {
		$old_images = get_post_meta( $local, '_eg_in_gallery', true );
		$images     = array();
		foreach ( array_slice( (array) ( $data['gallery'] ?? array() ), 0, self::MAX_IMAGES, true ) as $source_image => $item ) {
			$image = isset( self::$image_map[ (int) $source_image ] ) ? (int) self::$image_map[ (int) $source_image ] : 0;
			if ( ! $image || ! is_array( $item ) || 'attachment' !== get_post_type( $image ) ) {
				continue;
			}
			$url       = (string) wp_get_attachment_url( $image );
			$old_src   = (string) ( $item['src'] ?? '' );
			$link      = (string) ( $item['link'] ?? '' );
			$images[ $image ] = array_merge(
				$item,
				array(
					'status'  => in_array( $item['status'] ?? '', array( 'active', 'pending' ), true ) ? $item['status'] : 'active',
					'src'     => esc_url_raw( $url ),
					// A link to the image file itself follows the file; a link to a page stays as it is.
					'link'    => ( '' === $link || $link === $old_src ) ? esc_url_raw( $url ) : esc_url_raw( $link ),
					'title'   => sanitize_text_field( (string) ( $item['title'] ?? '' ) ),
					'alt'     => sanitize_text_field( (string) ( $item['alt'] ?? '' ) ),
					'caption' => wp_kses_post( (string) ( $item['caption'] ?? '' ) ),
					'thumb'   => '',
				)
			);
		}
		$data['id']      = $local;
		$data['gallery'] = $images;
		$config          = is_array( $data['config'] ?? null ) ? $data['config'] : array();
		$config['id']    = $local;
		$config['slug']  = get_post_field( 'post_name', $local );
		$config['title'] = get_the_title( $local );
		$data['config']  = $config;
		update_post_meta( $local, self::DATA_META, wp_slash( $data ) );
		update_post_meta( $local, '_eg_in_gallery', array_keys( $images ) );
		// Envira keeps the reverse link on each attachment too.
		foreach ( array_unique( array_merge( array_keys( $images ), is_array( $old_images ) ? array_map( 'intval', $old_images ) : array() ) ) as $image ) {
			$has = get_post_meta( $image, '_eg_has_gallery', true );
			$has = is_array( $has ) ? array_map( 'intval', $has ) : array();
			$has = isset( $images[ $image ] ) ? array_values( array_unique( array_merge( $has, array( $local ) ) ) ) : array_values( array_diff( $has, array( $local ) ) );
			update_post_meta( $image, '_eg_has_gallery', $has );
		}
		if ( class_exists( '\Envira_Gallery_Common' ) ) {
			\Envira_Gallery_Common::get_instance()->flush_gallery_caches( $local, (string) $config['slug'] );
		}
	}

	/** Local copy of a source gallery: synced earlier from that site, the same one on a loopback, or one that went out from here. */
	private static function find( $source_id, $site, array $g ) {
		$ids = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- Bounded identity lookup.
					array( 'key' => self::SOURCE_ID_META, 'value' => $source_id ),
					array( 'key' => self::SOURCE_SITE_META, 'value' => $site ),
				),
			)
		);
		if ( $ids ) {
			return (int) $ids[0];
		}
		$here = untrailingslashit( home_url() );
		if ( $here === $site && self::TYPE === get_post_type( $source_id ) ) {
			return (int) $source_id;
		}
		$origin = absint( $g['origin_id'] ?? 0 );
		if ( $origin && $here === untrailingslashit( (string) ( $g['origin_site'] ?? '' ) ) && self::TYPE === get_post_type( $origin ) ) {
			return $origin;
		}
		return 0;
	}

	/**
	 * Re-point gallery IDs in post content.
	 *
	 * @param string $content Post content.
	 * @param array  $map     Source ID => local ID.
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		$swap    = static function ( $id ) use ( $map ) { return isset( $map[ (int) $id ] ) ? (int) $map[ (int) $id ] : $id; };
		$content = preg_replace_callback( '/(\[envira-gallery\s[^\]]*\bid\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:envira\/envira-gallery\s+\{[^}]*"galleryId"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
