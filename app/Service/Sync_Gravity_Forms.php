<?php
/** Carry Gravity Forms forms with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Sync_Origin;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a form through [gravityform id="N"] (also [gravityforms id="N"]) or the block
 * <!-- wp:gravityforms/form {"formId":"N"} /-->. The form lives in Gravity Forms' own tables, so
 * copying the page alone leaves the other site pointing at a form it does not have or at another
 * form with the same ID. The sender adds each form object (fields, settings, confirmations,
 * notifications) as Gravity Forms exports it; the receiver updates the copy made by an earlier sync
 * or adds the form with GFAPI and re-points shortcodes and blocks. Entries are not sent.
 */
class Sync_Gravity_Forms {
	const PAYLOAD_KEY = 'rsl_ie_gravity_forms';
	const SOURCE_KEY  = 'rsl_ie_source';
	const MAX_FORMS   = 20;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return class_exists( '\GFAPI' ) && class_exists( '\GFFormsModel' );
	}

	/**
	 * Form IDs shown by post content.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, 'gravityform' ) ) {
			return array();
		}
		preg_match_all( '/\[gravityforms?\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:gravityforms\/form\s+\{[^}]*"formId"\s*:\s*"?(\d+)/', $content, $m );
		return array_values( array_unique( array_filter( array_map( 'intval', array_merge( $m[1], $m[2] ) ) ) ) );
	}

	/**
	 * Sender: add the forms a post shows to its payload.
	 *
	 * @param array    $post_data Post payload.
	 * @param \WP_Post $post      Post.
	 * @return array
	 */
	public static function payload( $post_data, $post ) {
		if ( ! self::active() || ! $post instanceof \WP_Post || ! current_user_can( 'manage_options' ) ) {
			return $post_data;
		}
		$forms = array();
		foreach ( array_slice( self::refs( $post->post_content ), 0, self::MAX_FORMS ) as $id ) {
			$form = \GFAPI::get_form( $id );
			if ( ! is_array( $form ) || ! empty( $form['is_trash'] ) ) {
				continue;
			}
			$forms[ $id ] = array(
				'id'   => $id,
				'site' => untrailingslashit( home_url() ),
				'form' => $form,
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
		if ( ! is_array( $forms ) || ! $forms || ! self::active() || ! current_user_can( 'manage_options' ) ) {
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
	 * @param array $forms Entries of [id, site, form].
	 * @return array Source ID => local form ID.
	 */
	public static function import( array $forms ) {
		$map = array();
		foreach ( array_slice( $forms, 0, self::MAX_FORMS, true ) as $f ) {
			$source_id = is_array( $f ) ? absint( $f['id'] ?? 0 ) : 0;
			$form      = is_array( $f ) && is_array( $f['form'] ?? null ) ? $f['form'] : null;
			if ( ! $source_id || ! $form || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
				continue;
			}
			$site  = untrailingslashit( esc_url_raw( (string) ( $f['site'] ?? '' ) ) );
			$local = self::find( $source_id, $site, $form );
			// Where the form came from (the first site it was made on), so a form synced back lands on itself.
			$origin = is_array( $form[ self::SOURCE_KEY ] ?? null ) && ! empty( $form[ self::SOURCE_KEY ]['site'] ) ? $form[ self::SOURCE_KEY ] : array( 'site' => $site, 'id' => $source_id );
			$form[ self::SOURCE_KEY ] = array( 'site' => (string) $origin['site'], 'id' => absint( $origin['id'] ?? 0 ) );
			unset( $form['id'], $form['date_created'], $form['is_trash'] );
			if ( $local ) {
				$result = \GFAPI::update_form( $form, $local );
				if ( is_wp_error( $result ) ) {
					continue;
				}
			} else {
				$local = \GFAPI::add_form( $form );
				if ( is_wp_error( $local ) || ! $local ) {
					continue;
				}
				$local = (int) $local;
				if ( isset( $form['is_active'] ) && ! $form['is_active'] ) {
					\GFAPI::update_form_property( $local, 'is_active', 0 );
				}
			}
			$map[ $source_id ] = (int) $local;
		}
		return $map;
	}

	/** Local copy of a source form: the form itself on a loopback or when it went out from here, or one synced earlier from that site. */
	private static function find( $source_id, $site, array $form ) {
		$origin = is_array( $form[ self::SOURCE_KEY ] ?? null ) ? $form[ self::SOURCE_KEY ] : array();
		if ( ! empty( $origin['site'] ) && Sync_Origin::is_this_site( (string) $origin['site'] ) ) {
			$own = \GFAPI::get_form( absint( $origin['id'] ?? 0 ) );
			if ( is_array( $own ) ) {
				return (int) $own['id'];
			}
		}
		if ( '' !== $site && Sync_Origin::is_this_site( $site ) ) {
			$own = \GFAPI::get_form( $source_id );
			return is_array( $own ) ? (int) $own['id'] : 0;
		}
		$want = ! empty( $origin['site'] ) ? array( (string) $origin['site'], absint( $origin['id'] ?? 0 ) ) : array( $site, $source_id );
		foreach ( (array) \GFAPI::get_forms( null, false ) as $local ) {
			$from = is_array( $local[ self::SOURCE_KEY ] ?? null ) ? $local[ self::SOURCE_KEY ] : null;
			if ( $from && absint( $from['id'] ?? 0 ) === $want[1] && Sync_Origin::same_site( (string) ( $from['site'] ?? '' ), $want[0] ) ) {
				return (int) $local['id'];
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
		$content = preg_replace_callback( '/(\[gravityforms?\s[^\]]*\bid\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:gravityforms\/form\s+\{[^}]*"formId"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
