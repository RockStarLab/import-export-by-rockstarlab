<?php
/** Carry MetaSlider slideshows with the posts that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/**
 * A post shows a slideshow through [metaslider id=N] (or the older [ml-slider id=N]) or the block
 * <!-- wp:metaslider/slider {"slideshowId":N} -->, all of which store the slideshow's post ID. The
 * slideshow is an ml-slider post with its settings in meta; each slide is an ml-slide post in the
 * ml-slider taxonomy term named after the slideshow ID, with its image as the featured image.
 * Without them the other site shows nothing. The sender adds the slideshow and its slides; the
 * receiver saves them with the local image copies and re-points the IDs in the content.
 */
class Sync_MetaSlider {
	const PAYLOAD_KEY      = 'rsl_ie_metaslider';
	const SOURCE_ID_META   = '_rsl_ie_source_metaslider_id';
	const SOURCE_SITE_META = '_rsl_ie_source_metaslider_site';
	const MAX_SLIDESHOWS   = 10;
	const MAX_SLIDES       = 100;
	const SETTINGS_META    = array( 'ml-slider_settings', 'metaslider_slideshow_theme' );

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
		return post_type_exists( 'ml-slider' ) && post_type_exists( 'ml-slide' ) && taxonomy_exists( 'ml-slider' );
	}

	/**
	 * Slideshow IDs shown by post content.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === strpos( $content, 'metaslider' ) && false === strpos( $content, 'ml-slider' ) ) ) {
			return array();
		}
		preg_match_all( '/\[(?:metaslider|ml-slider)\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:metaslider\/slider\s+\{[^}]*"slideshowId"\s*:\s*"?(\d+)/', $content, $m );
		return array_values( array_unique( array_filter( array_map( 'intval', array_merge( $m[1], $m[2] ) ) ) ) );
	}

	/** Slides of a slideshow in display order. */
	private static function slides( $slideshow_id ) {
		return get_posts(
			array(
				'post_type'        => 'ml-slide',
				'post_status'      => array( 'publish' ),
				'posts_per_page'   => self::MAX_SLIDES,
				'orderby'          => 'menu_order',
				'order'            => 'ASC',
				'suppress_filters' => true,
				'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- One slideshow.
					array( 'taxonomy' => 'ml-slider', 'field' => 'slug', 'terms' => (string) (int) $slideshow_id ),
				),
			)
		);
	}

	/**
	 * Images used by the slideshows of a post.
	 *
	 * @param string $content Post content.
	 * @return int[] Attachment IDs.
	 */
	public static function image_ids( $content ) {
		$out = array();
		if ( ! self::active() ) {
			return $out;
		}
		foreach ( array_slice( self::refs( $content ), 0, self::MAX_SLIDESHOWS ) as $id ) {
			if ( 'ml-slider' !== get_post_type( $id ) ) {
				continue;
			}
			foreach ( self::slides( $id ) as $slide ) {
				$out[] = (int) get_post_thumbnail_id( $slide->ID );
			}
		}
		return array_values( array_unique( array_filter( $out, static function ( $id ) { return $id > 0 && 'attachment' === get_post_type( $id ); } ) ) );
	}

	/** One slideshow, ready to send. */
	private static function slideshow_data( $id ) {
		$post = get_post( $id );
		if ( ! $post || 'ml-slider' !== $post->post_type || ! current_user_can( 'read_post', $id ) ) {
			return null;
		}
		$meta = array();
		foreach ( self::SETTINGS_META as $key ) {
			if ( metadata_exists( 'post', $id, $key ) ) {
				$meta[ $key ] = get_post_meta( $id, $key, true );
			}
		}
		$slides = array();
		foreach ( self::slides( $id ) as $slide ) {
			$slide_meta = array();
			foreach ( get_post_meta( $slide->ID ) as $key => $values ) {
				if ( 0 === strpos( (string) $key, 'ml-slider_' ) ) {
					$slide_meta[ $key ] = maybe_unserialize( $values[0] );
				}
			}
			$slides[] = array(
				'title'    => $slide->post_title,
				'excerpt'  => $slide->post_excerpt,
				'content'  => $slide->post_content,
				'order'    => (int) $slide->menu_order,
				'image_id' => (int) get_post_thumbnail_id( $slide->ID ),
				'meta'     => $slide_meta,
			);
		}
		return array(
			'title'  => $post->post_title,
			'status' => $post->post_status,
			'meta'   => $meta,
			'slides' => $slides,
		);
	}

	/**
	 * Sender: add the slideshows a post shows to its payload.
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
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_SLIDESHOWS ) as $id ) {
			$data = self::slideshow_data( $id );
			if ( $data ) {
				$out[ $id ] = array(
					'site'        => untrailingslashit( home_url() ),
					'origin_id'   => (int) get_post_meta( $id, self::SOURCE_ID_META, true ),
					'origin_site' => (string) get_post_meta( $id, self::SOURCE_SITE_META, true ),
					'data'        => $data,
				);
			}
		}
		if ( $out ) {
			$post_data[ self::PAYLOAD_KEY ] = $out;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the slideshows of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$slideshows = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $slideshows ) || ! $slideshows || ! self::active() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$map = self::import( $slideshows );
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
	 * Create or update slideshows from received data. The slides of an updated slideshow are
	 * replaced, so the other site shows the same slides in the same order.
	 *
	 * @param array $slideshows Source slideshow ID => [site, data].
	 * @return array Source ID => local slideshow ID.
	 */
	public static function import( array $slideshows ) {
		$map = array();
		foreach ( array_slice( $slideshows, 0, self::MAX_SLIDESHOWS, true ) as $source_id => $s ) {
			$source_id = absint( $source_id );
			$data      = is_array( $s ) && is_array( $s['data'] ?? null ) ? $s['data'] : null;
			if ( ! $source_id || ! $data ) {
				continue;
			}
			$site  = untrailingslashit( esc_url_raw( (string) ( $s['site'] ?? '' ) ) );
			$local = self::find( $source_id, $site, $s );
			if ( $local && ! current_user_can( 'edit_post', $local ) ) {
				$map[ $source_id ] = $local;
				continue;
			}
			$args = array(
				'post_type'   => 'ml-slider',
				'post_title'  => sanitize_text_field( (string) ( $data['title'] ?? '' ) ),
				'post_status' => in_array( $data['status'] ?? '', array( 'publish', 'draft', 'private' ), true ) ? $data['status'] : 'publish',
			);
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
			foreach ( self::SETTINGS_META as $key ) {
				if ( isset( $data['meta'][ $key ] ) && is_array( $data['meta'][ $key ] ) ) {
					update_post_meta( $local, $key, wp_slash( $data['meta'][ $key ] ) );
				}
			}
			update_post_meta( $local, self::SOURCE_ID_META, $source_id );
			update_post_meta( $local, self::SOURCE_SITE_META, $site );
			self::replace_slides( $local, (array) ( $data['slides'] ?? array() ) );
			$map[ $source_id ] = $local;
		}
		return $map;
	}

	/** Remove the slides of a local slideshow and add the received ones. */
	private static function replace_slides( $slideshow_id, array $slides ) {
		foreach ( self::slides( $slideshow_id ) as $old ) {
			if ( current_user_can( 'delete_post', $old->ID ) ) {
				wp_delete_post( $old->ID, true );
			}
		}
		$term = (string) (int) $slideshow_id;
		foreach ( array_slice( $slides, 0, self::MAX_SLIDES ) as $i => $slide ) {
			if ( ! is_array( $slide ) ) {
				continue;
			}
			$meta  = is_array( $slide['meta'] ?? null ) ? $slide['meta'] : array();
			$type  = sanitize_key( (string) ( $meta['ml-slider_type'] ?? 'image' ) );
			$image = absint( $slide['image_id'] ?? 0 );
			$image = $image && isset( self::$image_map[ $image ] ) ? (int) self::$image_map[ $image ] : 0;
			if ( 'image' === $type && ! $image ) {
				continue; // An image slide without its image would show an empty slide.
			}
			$id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'ml-slide',
						'post_status'  => 'publish',
						'post_title'   => 'Slider ' . $slideshow_id . ' - ' . $type,
						'post_excerpt' => wp_kses_post( (string) ( $slide['excerpt'] ?? '' ) ),
						'post_content' => wp_kses_post( (string) ( $slide['content'] ?? '' ) ),
						'menu_order'   => (int) ( $slide['order'] ?? $i ),
					)
				),
				true
			);
			if ( is_wp_error( $id ) || ! $id ) {
				continue;
			}
			wp_set_object_terms( (int) $id, $term, 'ml-slider' );
			if ( $image ) {
				set_post_thumbnail( (int) $id, $image );
			}
			foreach ( $meta as $key => $value ) {
				if ( 0 === strpos( (string) $key, 'ml-slider_' ) ) {
					update_post_meta( (int) $id, sanitize_key( (string) $key ), wp_slash( is_string( $value ) ? sanitize_text_field( $value ) : $value ) );
				}
			}
		}
	}

	/** Local copy of a source slideshow: synced earlier from that site, the same one on a loopback, or one that went out from here. */
	private static function find( $source_id, $site, array $s ) {
		$ids = get_posts(
			array(
				'post_type'      => 'ml-slider',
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
		if ( $here === $site && 'ml-slider' === get_post_type( $source_id ) ) {
			return (int) $source_id;
		}
		$origin = absint( $s['origin_id'] ?? 0 );
		if ( $origin && $here === untrailingslashit( (string) ( $s['origin_site'] ?? '' ) ) && 'ml-slider' === get_post_type( $origin ) ) {
			return $origin;
		}
		return 0;
	}

	/**
	 * Re-point slideshow IDs in post content.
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
		$content = preg_replace_callback( '/(\[(?:metaslider|ml-slider)\s[^\]]*\bid\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:metaslider\/slider\s+\{[^}]*"slideshowId"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
