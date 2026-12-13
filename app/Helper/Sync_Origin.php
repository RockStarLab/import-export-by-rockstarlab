<?php
/**
 * Content Sync origin of a synced post.
 *
 * A post sent to another site remembers the ID it has on the sending site
 * (_rsl_ie_original_post_id) and that site's address (_rsl_ie_origin_site).
 * When the copy comes back, the sending site finds its own post by that ID:
 * drafts have no slug, so a slug lookup alone created a second post.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Sync_Origin {

	const SITE_META = '_rsl_ie_origin_site';

	/**
	 * Origin fields added to an outgoing post payload.
	 *
	 * @param int $post_id Local post.
	 * @return array{rsl_ie_origin?: array{id: int, site: string}}
	 */
	public static function payload( $post_id ) {
		$id = absint( get_post_meta( (int) $post_id, '_rsl_ie_original_post_id', true ) );
		if ( ! $id ) {
			return array();
		}
		return array(
			'rsl_ie_origin' => array(
				'id'   => $id,
				'site' => (string) get_post_meta( (int) $post_id, self::SITE_META, true ),
			),
		);
	}

	/**
	 * Remember which site a received post came from.
	 *
	 * @param int    $post_id     Local post.
	 * @param string $source_site Address of the sending site ('' when unknown).
	 * @return void
	 */
	public static function remember( $post_id, $source_site ) {
		$source_site = esc_url_raw( (string) $source_site );
		if ( '' === $source_site ) {
			delete_post_meta( (int) $post_id, self::SITE_META );
			return;
		}
		update_post_meta( (int) $post_id, self::SITE_META, untrailingslashit( $source_site ) );
	}

	/**
	 * The local post a received post is a copy of, when it was first sent from this site.
	 *
	 * @param array $post_data Received post.
	 * @param array $claimed   Local IDs already chosen through an origin in this batch.
	 * @return int Local post ID, or 0.
	 */
	public static function local_post( array $post_data, array $claimed = array() ) {
		$origin    = isset( $post_data['rsl_ie_origin'] ) && is_array( $post_data['rsl_ie_origin'] ) ? $post_data['rsl_ie_origin'] : array();
		$from_meta = false;
		if ( ! $origin && isset( $post_data['meta']['_rsl_ie_source_id'] ) && is_scalar( $post_data['meta']['_rsl_ie_source_id'] ) ) {
			// Sites up to 2.3.20 send no origin, but their copy keeps the sender's ID in this meta.
			$origin    = array( 'id' => $post_data['meta']['_rsl_ie_source_id'] );
			$from_meta = true;
		}
		$id = absint( $origin['id'] ?? 0 );
		$type   = isset( $post_data['post_type'] ) ? (string) $post_data['post_type'] : '';
		if ( ! $id || '' === $type ) {
			return 0;
		}
		$post = get_post( $id );
		if ( ! $post || $post->post_type !== $type || in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return 0;
		}

		$site = isset( $origin['site'] ) ? (string) $origin['site'] : '';
		if ( '' !== $site ) {
			// The copy came from another site: its original ID means nothing here.
			return self::is_this_site( $site ) ? $id : 0;
		}

		// Sent by an older version without the address: accept the ID only when the local
		// post is not already a copy of some other post (then the ID is from another site).
		$copy_of = (string) get_post_meta( $id, '_rsl_ie_original_post_id', true );
		if ( ! ( '' === $copy_of || (int) $copy_of === (int) ( $post_data['ID'] ?? 0 ) || isset( $claimed[ $id ] ) ) ) {
			return 0;
		}
		// The meta may also come from a file import of another site: then the title or slug must agree too.
		if ( $from_meta && ! isset( $claimed[ $id ] ) && ! self::same_record( $post, $post_data ) ) {
			return 0;
		}
		return $id;
	}

	/**
	 * Whether a local post and a post from the other site look like the same record
	 * (same title, or the same non-empty slug).
	 *
	 * @param \WP_Post $post   Local post.
	 * @param array    $remote Remote post data (post_title, post_name).
	 * @return bool
	 */
	public static function same_record( $post, array $remote ) {
		$title = static function ( $value ) {
			return strtolower( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) ) ) );
		};
		$slug = (string) ( $remote['post_name'] ?? '' );
		if ( '' !== $slug && '' !== (string) $post->post_name && rawurldecode( $slug ) === rawurldecode( (string) $post->post_name ) ) {
			return true;
		}
		$remote_title = $title( $remote['post_title'] ?? '' );
		return '' !== $remote_title && $remote_title === $title( $post->post_title );
	}

	/**
	 * Whether two site addresses are the same site (any scheme, "www.", trailing slash or case).
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 * @return bool
	 */
	public static function same_site( $a, $b ) {
		$a = self::key( $a );
		return '' !== $a && self::key( $b ) === $a;
	}

	/**
	 * Whether an address is this site (any scheme, "www.", trailing slash or letter case).
	 *
	 * @param string $url Site address.
	 * @return bool
	 */
	public static function is_this_site( $url ) {
		$key = self::key( $url );
		if ( '' === $key ) {
			return false;
		}
		$own = array( self::key( home_url() ), self::key( site_url() ), self::key( Site_URL::current_request_site_url() ) );
		return in_array( $key, $own, true );
	}

	/**
	 * Comparable form of a site address.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function key( $url ) {
		$url = strtolower( untrailingslashit( (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', trim( (string) $url ) ) ) );
		return (string) preg_replace( '#^www\.#', '', $url );
	}

	/**
	 * Identity of this site for the connection check, the same through every address
	 * that reaches it (localhost, 127.0.0.1, another port). A hash: it reveals nothing.
	 *
	 * @return string
	 */
	public static function site_identity() {
		return wp_hash( 'rsl_ie_site|' . get_current_blog_id() . '|' . get_option( 'home' ), 'auth' );
	}
}
