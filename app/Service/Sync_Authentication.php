<?php
/**
 * Bind peer credentials to a revocable WordPress execution identity.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Abilities\Access_Policy;
use RockStarLab\ImportExport\Abilities\Execution_Context;

defined( 'ABSPATH' ) || exit;

/** Authentication never leaves a changed current user behind. */
class Sync_Authentication {
	/**
	 * Bind a key only in an explicitly authorized key setup/read operation.
	 *
	 * @param string $key Current incoming key.
	 * @param bool   $replace New key requires a new binding.
	 * @return true|\WP_Error
	 */
	public static function bind( $key, $replace = false ) {
		self::$rebound = false;
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access; }
		$binding = get_option( 'rsl_ie_sync_key_identity' );
		if ( ! $replace && is_array( $binding ) && hash_equals( (string) ( $binding['key_hash'] ?? '' ), hash( 'sha256', $key ) ) ) {
			$owner = (int) ( $binding['user_id'] ?? 0 );
			$me    = get_current_user_id();
			// Whoever reads the key may act as the bound user. A reader with fewer rights moves the
			// binding to himself, so the key never does more than every person who has seen it.
			if ( $owner === $me || ! self::rights_missing( $owner, $me ) ) {
				return true; }
			if ( self::rights_missing( $me, $owner ) ) {
				return new \WP_Error( 'rsl_ie_sync_key_bound_elsewhere', __( 'This site’s Content Sync key belongs to another administrator who has rights you do not have, while you have rights they do not have. To use the key yourself, regenerate it: it will then work with your rights, and sites connected with the old key must be updated.', 'import-export-by-rockstarlab' ), [ 'status' => 403 ] );
			}
			self::$rebound = true;
		}
		update_option(
			'rsl_ie_sync_key_identity',
			array(
				'user_id'  => get_current_user_id(),
				'blog_id'  => get_current_blog_id(),
				'key_hash' => hash( 'sha256', $key ),
			),
			false
		);
		return true;
	}

	/**
	 * The last bind() moved an existing binding to the current, less privileged user.
	 *
	 * @var bool
	 */
	public static $rebound = false;

	/**
	 * Rights that $from has on this site and $to does not.
	 *
	 * @param int $from User ID.
	 * @param int $to   User ID.
	 * @return string[]
	 */
	public static function rights_missing( $from, $to ) {
		if ( $from <= 0 || ! get_userdata( $from ) ) {
			return [];
		}
		$caps = [ 'unfiltered_html', 'unfiltered_upload', 'manage_options', 'edit_theme_options', 'upload_files', 'import', 'export', 'edit_users', 'create_users', 'promote_users', 'delete_users', 'install_plugins', 'activate_plugins', 'edit_plugins', 'install_themes', 'switch_themes', 'edit_themes', 'update_core', 'edit_others_posts', 'publish_pages', 'delete_others_pages' ];
		if ( is_multisite() ) {
			$caps = array_merge( $caps, [ 'manage_network', 'manage_network_options', 'manage_sites' ] );
		}
		/**
		 * Rights compared before the Content Sync key moves to the administrator who reads it.
		 *
		 * @param string[] $caps Capabilities.
		 */
		$caps    = (array) apply_filters( 'rsl_ie_sync_key_compared_caps', $caps );
		$missing = [];
		foreach ( $caps as $cap ) {
			if ( is_string( $cap ) && user_can( $from, $cap ) && ( $to <= 0 || ! user_can( $to, $cap ) ) ) {
				$missing[] = $cap;
			}
		}
		if ( is_multisite() && is_super_admin( $from ) && ! is_super_admin( $to ) ) {
			$missing[] = 'super_admin';
		}
		return $missing;
	}

	/**
	 * Resolve the peer identity without modifying global state.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return Execution_Context|\WP_Error
	 */
	public static function context( $request ) {
		$header = $request->get_header( 'Authorization' );
		$key    = get_option( 'rsl_ie_site_api_key' );
		if ( ! is_string( $key ) || '' === $key || ! preg_match( '/^Bearer\s+(\S+)\s*$/iD', (string) $header, $matches ) || ! hash_equals( $key, $matches[1] ) ) {
			return new \WP_Error( 'rsl_ie_sync_key_invalid', __( 'A valid Content Sync bearer key is required.', 'import-export-by-rockstarlab' ), array( 'status' => 403 ) );
		}
		$binding = get_option( 'rsl_ie_sync_key_identity' );
		if ( ! is_array( $binding ) || ! hash_equals( (string) ( $binding['key_hash'] ?? '' ), hash( 'sha256', $key ) ) || get_current_blog_id() !== (int) ( $binding['blog_id'] ?? 0 ) ) {
			return new \WP_Error( 'rsl_ie_sync_key_setup_required', __( 'An administrator must open this site’s Content Sync API key once to bind the existing key to their account. The key does not need to change.', 'import-export-by-rockstarlab' ), array( 'status' => 403 ) );
		}
		return Execution_Context::from_storage( (int) ( $binding['user_id'] ?? 0 ), (int) $binding['blog_id'] );
	}

	/**
	 * Check that the bound owner still has access.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$context = self::context( $request );
		return is_wp_error( $context ) ? $context : $context->run(
			static function () {
				return Access_Policy::check_management();
			}
		);
	}

	/**
	 * Revalidate credential and owner immediately before calling the handler.
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @param callable         $callback Domain handler.
	 * @return mixed
	 */
	public static function run( $request, callable $callback ) {
		$context = self::context( $request );
		return is_wp_error( $context ) ? $context : $context->run(
			static function () use ( $callback, $request ) {
				return $callback( $request );
			}
		);
	}
}
