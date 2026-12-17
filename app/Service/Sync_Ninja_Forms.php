<?php
/** Carry Ninja Forms forms with the posts and pages that show them (Content Sync push and pull). */
namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Helper\Sync_Origin;

defined( 'ABSPATH' ) || exit;

/**
 * A page shows a form through [ninja_form id="N"] (also [ninja_forms id] and [ninja_forms_display_form id])
 * or the block <!-- wp:ninja-forms/form {"formID":"N"} /-->. The form lives in Ninja Forms' own tables,
 * so copying the page alone leaves the other site pointing at a form it does not have or at another form
 * with the same ID. The sender adds the form as Ninja Forms exports it (settings, fields, actions); the
 * receiver updates the copy made by an earlier sync (its fields and actions are replaced) or creates the
 * form, then re-points shortcodes and blocks. Submissions are not sent.
 */
class Sync_Ninja_Forms {
	const PAYLOAD_KEY = 'rsl_ie_ninja_forms';
	const SITE_KEY    = 'rsl_ie_source_site';
	const ID_KEY      = 'rsl_ie_source_id';
	const MAX_FORMS   = 20;
	const MAX_ITEMS   = 200;

	public static function register() {
		add_filter( 'rsl_ie_sync_post_payload', array( __CLASS__, 'payload' ), 10, 2 );
		add_action( 'rsl_ie_sync_post_received', array( __CLASS__, 'received' ), 10, 2 );
	}

	private static function active() {
		return function_exists( 'Ninja_Forms' ) && class_exists( '\NF_Database_Models_Form' ) && class_exists( '\WPN_Helper' );
	}

	/**
	 * Form IDs shown by post content.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function refs( $content ) {
		if ( ! is_string( $content ) || ( false === strpos( $content, 'ninja_form' ) && false === strpos( $content, 'ninja-forms/form' ) ) ) {
			return array();
		}
		preg_match_all( '/\[ninja_forms?(?:_display_form)?\s[^\]]*\bid\s*=\s*["\']?(\d+)|<!--\s+wp:ninja-forms\/form\s+\{[^}]*"formID"\s*:\s*"?(\d+)/', $content, $m );
		return array_values( array_unique( array_filter( array_map( 'intval', array_merge( $m[1], $m[2] ) ) ) ) );
	}

	/** A form that exists here, or null. */
	private static function form( $id ) {
		$id = absint( $id );
		if ( ! $id ) {
			return null;
		}
		global $wpdb;
		$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}nf3_forms WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $exists === $id ? Ninja_Forms()->form( $id )->get() : null;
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
			if ( ! self::form( $id ) ) {
				continue;
			}
			$export = \NF_Database_Models_Form::export( $id, true );
			if ( ! is_array( $export ) || empty( $export['fields'] ) ) {
				continue;
			}
			$forms[ $id ] = array(
				'id'   => $id,
				'site' => untrailingslashit( home_url() ),
				'form' => $export,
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
			$data      = is_array( $f ) && is_array( $f['form'] ?? null ) ? $f['form'] : null;
			if ( ! $source_id || ! $data || ! is_array( $data['settings'] ?? null ) || empty( $data['fields'] ) || ! is_array( $data['fields'] ) ) {
				continue;
			}
			$site     = untrailingslashit( esc_url_raw( (string) ( $f['site'] ?? '' ) ) );
			$settings = $data['settings'];
			// Where the form was first made, so a form synced back lands on itself.
			if ( empty( $settings[ self::SITE_KEY ] ) ) {
				$settings[ self::SITE_KEY ] = $site;
				$settings[ self::ID_KEY ]   = $source_id;
			}
			$local = self::find( $source_id, $site, $settings );
			unset( $settings['id'], $settings['created_at'] );

			$form = $local ? Ninja_Forms()->form( $local )->get() : Ninja_Forms()->form()->get();
			if ( $local ) {
				foreach ( Ninja_Forms()->form( $local )->get_fields() as $old ) {
					$old && $old->delete();
				}
				foreach ( Ninja_Forms()->form( $local )->get_actions() as $old ) {
					$old && $old->delete();
				}
			}
			$form->update_settings( $settings );
			$form->save();
			$local = (int) $form->get_id();
			if ( ! $local ) {
				continue;
			}
			$cache = array( 'id' => $local, 'fields' => array(), 'actions' => array(), 'settings' => $form->get_settings() );
			foreach ( array_slice( $data['fields'], 0, self::MAX_ITEMS ) as $field_settings ) {
				if ( ! is_array( $field_settings ) ) {
					continue;
				}
				unset( $field_settings['id'] );
				$field_settings['parent_id'] = $local;
				$field                       = Ninja_Forms()->form( $local )->field()->get();
				$field->update_settings( $field_settings )->save();
				$cache['fields'][] = array( 'id' => $field->get_id(), 'settings' => $field_settings );
			}
			foreach ( array_slice( (array) ( $data['actions'] ?? array() ), 0, self::MAX_ITEMS ) as $action_settings ) {
				if ( ! is_array( $action_settings ) ) {
					continue;
				}
				unset( $action_settings['id'] );
				$action_settings['parent_id'] = $local;
				$action                       = Ninja_Forms()->form( $local )->action()->get();
				$action->update_settings( $action_settings )->save();
				$cache['actions'][] = array( 'id' => $action->get_id(), 'settings' => $action_settings );
			}
			\WPN_Helper::update_nf_cache( $local, $cache );
			$map[ $source_id ] = $local;
		}
		return $map;
	}

	/** Local copy of a source form: the form itself on a loopback or when it went out from here, or one synced earlier from that site. */
	private static function find( $source_id, $site, array $settings ) {
		$from_site = (string) ( $settings[ self::SITE_KEY ] ?? '' );
		$from_id   = absint( $settings[ self::ID_KEY ] ?? 0 );
		if ( '' !== $from_site && Sync_Origin::is_this_site( $from_site ) ) {
			return self::form( $from_id ) ? $from_id : 0;
		}
		if ( '' !== $site && Sync_Origin::is_this_site( $site ) ) {
			return self::form( $source_id ) ? $source_id : 0;
		}
		foreach ( (array) Ninja_Forms()->form()->get_forms() as $local ) {
			if ( absint( $local->get_setting( self::ID_KEY ) ) === $from_id && Sync_Origin::same_site( (string) $local->get_setting( self::SITE_KEY ), $from_site ) ) {
				return (int) $local->get_id();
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
		$content = preg_replace_callback( '/(\[ninja_forms?(?:_display_form)?\s[^\]]*\bid\s*=\s*["\']?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		$content = preg_replace_callback( '/(<!--\s+wp:ninja-forms\/form\s+\{[^}]*"formID"\s*:\s*"?)(\d+)/', static function ( $m ) use ( $swap ) { return $m[1] . $swap( $m[2] ); }, $content );
		return (string) $content;
	}
}
