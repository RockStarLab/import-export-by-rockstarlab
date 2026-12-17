<?php
/** Carry Easy Accordion groups with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Sync_Origin;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows an accordion group through [sp_easyaccordion id="N"] or the block
 * <!-- wp:sp-easy-accordion-pro/shortcode {"shortcode":"N"} /-->. The group is its own post
 * (sp_easy_accordion) with the questions and answers in serialized meta; copying the page alone
 * leaves the other site pointing at a post ID that is missing there or belongs to something else.
 * The sender adds each group (title, status, the two option arrays); the receiver finds the copy
 * made by an earlier sync of the page or of the group itself, or creates it, writes the options
 * and re-points the shortcodes and blocks.
 */
class Sync_Easy_Accordion {
	const PAYLOAD_KEY = 'rsl_ie_easy_accordions';
	const POST_TYPE   = 'sp_easy_accordion';
	const META_KEYS   = array( 'sp_eap_upload_options', 'sp_eap_shortcode_options' );
	const MAX_GROUPS  = 20;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return post_type_exists( self::POST_TYPE );
	}

	/**
	 * Accordion group IDs shown by post content, in order.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === stripos( $content, 'sp_easyaccordion' ) && false === strpos( $content, 'wp:sp-easy-accordion-pro/shortcode' ) ) ) {
			return array();
		}
		preg_match_all( '/\[sp_easyaccordion\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:sp-easy-accordion-pro\/shortcode\s+\{[^}]*"shortcode"\s*:\s*"(\d+)"/', $content, $m );
		$ids = array_map( 'intval', array_merge( $m[1], $m[2] ) );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Sender: add the accordion groups a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || self::POST_TYPE === $post->post_type ) {
			return $post_data;
		}
		$groups = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_GROUPS ) as $id ) {
			$group = get_post( $id );
			if ( ! $group || self::POST_TYPE !== $group->post_type || ! current_user_can( 'read_post', $id ) ) {
				continue;
			}
			$meta = array();
			foreach ( self::META_KEYS as $key ) {
				$value = get_post_meta( $id, $key, true );
				if ( is_array( $value ) ) {
					$meta[ $key ] = $value;
				}
			}
			$groups[ 'g' . $id ] = array_merge(
				array(
					'id'     => $id,
					'site'   => untrailingslashit( home_url() ),
					'title'  => $group->post_title,
					'status' => $group->post_status,
					'meta'   => $meta,
				),
				Sync_Origin::payload( $id )
			);
		}
		if ( $groups ) {
			$post_data[ self::PAYLOAD_KEY ] = $groups;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the groups of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$groups = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $groups ) || ! $groups || ! self::active() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$map = self::import( $groups );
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
	 * Create or update accordion groups from received data.
	 *
	 * @param array $groups Entries of [id, site, title, status, meta, rsl_ie_origin].
	 * @return array Source group ID => local group ID.
	 */
	public static function import( array $groups ) {
		$map = array();
		foreach ( array_slice( $groups, 0, self::MAX_GROUPS, true ) as $g ) {
			$source_id = is_array( $g ) ? absint( $g['id'] ?? 0 ) : 0;
			if ( ! $source_id ) {
				continue;
			}
			$site   = untrailingslashit( esc_url_raw( (string) ( $g['site'] ?? '' ) ) );
			$local  = self::find( $source_id, $site, $g );
			$status = in_array( (string) ( $g['status'] ?? '' ), array( 'publish', 'draft', 'private', 'pending' ), true ) ? (string) $g['status'] : 'publish';
			$title  = sanitize_text_field( (string) ( $g['title'] ?? '' ) );
			if ( $local ) {
				if ( ! current_user_can( 'edit_post', $local ) ) {
					$map[ $source_id ] = $local;
					continue;
				}
				wp_update_post( array( 'ID' => $local, 'post_title' => $title, 'post_status' => $status ) );
			} else {
				$local = wp_insert_post( array( 'post_type' => self::POST_TYPE, 'post_title' => $title, 'post_status' => $status ), true );
				if ( is_wp_error( $local ) || ! $local ) {
					continue;
				}
				$local = (int) $local;
				update_post_meta( $local, '_rsl_ie_source_id', $source_id );
				update_post_meta( $local, '_rsl_ie_original_post_id', $source_id );
				Sync_Origin::remember( $local, $site );
			}
			foreach ( self::META_KEYS as $key ) {
				$value = $g['meta'][ $key ] ?? null;
				if ( is_array( $value ) ) {
					update_post_meta( $local, $key, self::clean( $value ) );
				}
			}
			$map[ $source_id ] = $local;
		}
		return $map;
	}

	/** Accordion options as received, with every text value passed through wp_kses_post (answers keep their HTML). */
	private static function clean( array $value ) {
		foreach ( $value as $k => $v ) {
			if ( is_array( $v ) ) {
				$value[ $k ] = self::clean( $v );
			} elseif ( is_string( $v ) ) {
				$value[ $k ] = wp_kses_post( $v );
			} elseif ( ! is_scalar( $v ) && null !== $v ) {
				unset( $value[ $k ] );
			}
		}
		return $value;
	}

	/** Local copy of a source group: synced earlier from that site, the group itself on a loopback, or one that went out from here. */
	private static function find( $source_id, $site, array $g ) {
		$origin = isset( $g['rsl_ie_origin'] ) && is_array( $g['rsl_ie_origin'] ) ? $g['rsl_ie_origin'] : array();
		if ( ! empty( $origin['id'] ) && ! empty( $origin['site'] ) && Sync_Origin::is_this_site( (string) $origin['site'] ) ) {
			$own = get_post( absint( $origin['id'] ) );
			if ( $own && self::POST_TYPE === $own->post_type ) {
				return (int) $own->ID;
			}
		}
		if ( '' !== $site && Sync_Origin::is_this_site( $site ) ) {
			$own = get_post( $source_id );
			return $own && self::POST_TYPE === $own->post_type ? (int) $own->ID : 0;
		}
		$found = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => array( 'publish', 'draft', 'private', 'pending', 'future' ),
				'posts_per_page'   => 20,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'meta_query'       => array( array( 'key' => '_rsl_ie_source_id', 'value' => (string) $source_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $found as $id ) {
			$from = (string) get_post_meta( $id, Sync_Origin::SITE_META, true );
			if ( '' === $from || '' === $site || Sync_Origin::same_site( $from, $site ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Re-point accordion group IDs in post content.
	 *
	 * @param string $content Post content.
	 * @param array  $map     Source ID => local ID.
	 * @return string
	 */
	public static function apply( $content, array $map ) {
		if ( ! $map || ! is_string( $content ) ) {
			return $content;
		}
		$swap    = static function ( $id ) use ( $map ) { return isset( $map[ (int) $id ] ) ? (string) $map[ (int) $id ] : $id; };
		$content = preg_replace_callback( '/(\[sp_easyaccordion\s[^\]]*\bid\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:sp-easy-accordion-pro\/shortcode\s+\{[^}]*"shortcode"\s*:\s*")(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
