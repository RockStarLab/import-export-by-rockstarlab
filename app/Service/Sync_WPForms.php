<?php
/** Carry WPForms forms with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Sync_Origin;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a form through [wpforms id="N"] or the block <!-- wp:wpforms/form-selector {"formId":"N"} /-->.
 * The form is its own post (wpforms) with its fields and settings as JSON in post_content; copying the
 * page alone leaves the other site pointing at a form ID it does not have. The sender adds each form
 * (title, status, form data); the receiver finds the copy made by an earlier sync or creates the form
 * through WPForms, saves the form data with WPForms (which sanitizes it) and re-points the shortcodes
 * and blocks. Entries are not sent.
 */
class Sync_WPForms {
	const PAYLOAD_KEY = 'rsl_ie_wpforms';
	const POST_TYPE   = 'wpforms';
	const MAX_FORMS   = 20;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return post_type_exists( self::POST_TYPE ) && function_exists( 'wpforms' ) && is_object( wpforms()->obj( 'form' ) );
	}

	/**
	 * Form IDs shown by post content, in order.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === stripos( $content, '[wpforms' ) && false === strpos( $content, 'wp:wpforms/form-selector' ) ) ) {
			return array();
		}
		preg_match_all( '/\[wpforms\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:wpforms\/form-selector\s+\{[^}]*"formId"\s*:\s*"?(\d+)/', $content, $m );
		$ids = array_map( 'intval', array_merge( $m[1], $m[2] ) );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Sender: add the forms a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || self::POST_TYPE === $post->post_type ) {
			return $post_data;
		}
		$forms = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_FORMS ) as $id ) {
			$form = get_post( $id );
			if ( ! $form || self::POST_TYPE !== $form->post_type || ! self::can_edit( $id ) ) {
				continue;
			}
			$data = json_decode( (string) $form->post_content, true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			unset( $data['meta'] );
			$forms[ 'f' . $id ] = array_merge(
				array(
					'id'     => $id,
					'site'   => untrailingslashit( home_url() ),
					'title'  => $form->post_title,
					'status' => $form->post_status,
					'data'   => $data,
				),
				Sync_Origin::payload( $id )
			);
		}
		if ( $forms ) {
			$post_data[ self::PAYLOAD_KEY ] = $forms;
		}
		return $post_data;
	}

	/**
	 * Receiver: save the forms of a received post and point its content at them.
	 *
	 * @param int   $post_id   Local post.
	 * @param array $post_data Received post.
	 */
	public static function received( $post_id, $post_data ) {
		$forms = is_array( $post_data ) ? ( $post_data[ self::PAYLOAD_KEY ] ?? null ) : null;
		if ( ! is_array( $forms ) || ! $forms || ! self::active() ) {
			return;
		}
		$map = self::import( $forms );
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
	 * Create or update forms from received data.
	 *
	 * @param array $forms Entries of [id, site, title, status, data, rsl_ie_origin].
	 * @return array Source form ID => local form ID.
	 */
	public static function import( array $forms ) {
		$map     = array();
		$handler = wpforms()->obj( 'form' );
		foreach ( array_slice( $forms, 0, self::MAX_FORMS, true ) as $f ) {
			$source_id = is_array( $f ) ? absint( $f['id'] ?? 0 ) : 0;
			$data      = is_array( $f ) && is_array( $f['data'] ?? null ) ? $f['data'] : null;
			if ( ! $source_id || ! $data ) {
				continue;
			}
			$site  = untrailingslashit( esc_url_raw( (string) ( $f['site'] ?? '' ) ) );
			$title = sanitize_text_field( (string) ( $f['title'] ?? '' ) );
			$local = self::find( $source_id, $site, $f );
			if ( ! $local ) {
				$made = $handler->add( '' !== $title ? $title : 'Form', array(), array() );
				if ( ! $made ) {
					continue;
				}
				$local = (int) $made;
				update_post_meta( $local, '_rsl_ie_source_id', $source_id );
				update_post_meta( $local, '_rsl_ie_original_post_id', $source_id );
				Sync_Origin::remember( $local, $site );
			}
			unset( $data['meta'] );
			$data['id'] = $local;
			if ( '' !== $title ) {
				$data['settings']['form_title'] = $title;
			}
			$handler->update( $local, wp_slash( $data ) );
			if ( 'publish' === ( $f['status'] ?? '' ) && 'publish' !== get_post_status( $local ) ) {
				wp_update_post( array( 'ID' => $local, 'post_status' => 'publish' ) );
			}
			$map[ $source_id ] = $local;
		}
		return $map;
	}

	/** WPForms maps its own capabilities, so core edit_post is false even for admins. */
	private static function can_edit( $id ) {
		return function_exists( 'wpforms_current_user_can' ) ? wpforms_current_user_can( 'edit_form_single', $id ) : current_user_can( 'manage_options' );
	}

	/** Local copy of a source form: synced earlier from that site, the form itself on a loopback, or one that went out from here. */
	private static function find( $source_id, $site, array $f ) {
		$origin = isset( $f['rsl_ie_origin'] ) && is_array( $f['rsl_ie_origin'] ) ? $f['rsl_ie_origin'] : array();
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
	 * Re-point form IDs in post content.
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
		$content = preg_replace_callback( '/(\[wpforms\s[^\]]*\bid\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:wpforms\/form-selector\s+\{[^}]*"formId"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
