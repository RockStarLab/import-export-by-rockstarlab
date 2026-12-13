<?php
/**
 * Settings Controller
 *
 * Handles plugin settings operations
 *
 * @package RockStarLab\ImportExport\Controller
 */

namespace RockStarLab\ImportExport\Controller;

use RockStarLab\ImportExport\Service\Settings_Transfer_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Handles plugin settings operations.
 */
class Settings_Controller extends Base_Controller {

	/**
	 * Register AJAX and admin-post settings actions.
	 *
	 * @return void
	 */
	public function init() {
		parent::init();
		add_action( 'admin_post_rsl_ie_save_admin_menu_settings', [ $this, 'save_admin_menu_settings' ] );
		add_action( 'admin_post_rsl_ie_save_content_list_settings', [ $this, 'save_content_list_settings' ] );
		add_action( 'admin_post_rsl_ie_save_button_location_settings', [ $this, 'save_button_location_settings' ] );
		add_action( 'admin_post_rsl_ie_settings_transfer_download', [ $this, 'download_settings_file' ] );
	}

	/**
	 * Get AJAX actions
	 *
	 * @return array
	 */
	protected function get_ajax_actions() {
		return [
			'settings_save'          => [ 'callback' => 'save_settings' ],
			'dismiss_pro_promo'      => [ 'callback' => 'dismiss_pro_promo' ],
			'test_openai_connection' => [ 'callback' => 'test_openai_connection' ],
			'settings_transfer_preview' => [ 'callback' => 'settings_transfer_preview' ],
			'settings_transfer_apply'   => [ 'callback' => 'settings_transfer_apply' ],
		];
	}

	/**
	 * Verify the configured OpenAI credential with a lightweight API request.
	 *
	 * @return void
	 */
	public function test_openai_connection() {
		$verify = $this->verify_request();
		if ( is_wp_error( $verify ) ) {
			$this->send_error( $verify, null, 403 );
			return;
		}

		$key    = trim( (string) $this->get_request_param( 'api_key', '' ) );
		$input  = '' !== $key && false === strpos( $key, '...' ) ? [ 'api_key' => $key ] : [];
		$result = ( new \RockStarLab\ImportExport\Service\Settings_Service() )->execute( 'ai-key-test', $input );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result, null, $result->get_error_data()['status'] ?? 400 );
			return; }
		$this->send_success( $result );
	}

	/**
	 * Save plugin settings.
	 */
	public function save_settings() {
		$verify = $this->verify_request();
		if ( is_wp_error( $verify ) ) {
			$this->send_error( $verify->get_error_message() );
			return;
		}

		if ( \RockStarLab\ImportExport\Helper\OpenAI_API_Key::is_wp7_plus() ) {
			$result = ( new \RockStarLab\ImportExport\Service\Settings_Service() )->execute( 'ai-key-delete', [ 'legacy' => true ] );
			if ( is_wp_error( $result ) ) {
				$this->send_error( $result, null, 500 );
				return; }
			$this->send_success( [ 'message' => __( 'WordPress AI Client is managed through Connectors on WordPress 7.0 and newer.', 'import-export-by-rockstarlab' ) ] );
			return;
		}
		$key    = trim( (string) $this->get_request_param( 'openai_api_key', '' ) );
		$clear  = '' !== (string) $this->get_request_param( 'clear_key', '' );
		if ( '' === $key && ! $clear ) {
			// The field is never pre-filled with the stored key: an empty value keeps it.
			$this->send_success( [ 'message' => __( 'Settings saved successfully', 'import-export-by-rockstarlab' ) ] );
			return;
		}
		$result = ( new \RockStarLab\ImportExport\Service\Settings_Service() )->execute( '' === $key ? 'ai-key-delete' : 'ai-key-set', '' === $key ? [] : [ 'api_key' => $key ] );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result, null, $result->get_error_data()['status'] ?? 400 );
			return; }
		$this->send_success( [ 'message' => __( 'Settings saved successfully', 'import-export-by-rockstarlab' ) ] );
	}

	/**
	 * Save general plugin and admin-menu settings.
	 *
	 * @return void
	 */
	public function save_admin_menu_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to manage settings.', 'import-export-by-rockstarlab' ),
				'',
				[ 'response' => 403 ]
			);
		}

		check_admin_referer( 'rsl_ie_save_admin_menu_settings' );

		$menu_title    = isset( $_POST['menu_title'] )
			? sanitize_text_field( wp_unslash( $_POST['menu_title'] ) )
			: '';
		$visible_items = isset( $_POST['visible_items'] ) && is_array( $_POST['visible_items'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['visible_items'] ) )
			: [];

		$this->save_patch(
			[
				'menu_title'    => $menu_title,
				'visible_items' => $visible_items,
			]
		);

		wp_safe_redirect(
			add_query_arg(
				[
					'settings-updated' => 'true',
					'_wpnonce'         => wp_create_nonce( 'rsl_ie_plugin_settings_notice' ),
				],
				admin_url( 'admin.php?page=rsl-ie-plugin-settings' )
			)
		);
		exit;
	}

	/**
	 * Save post-list display options.
	 *
	 * @return void
	 */
	public function save_content_list_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to manage settings.', 'import-export-by-rockstarlab' ),
				'',
				[ 'response' => 403 ]
			);
		}

		check_admin_referer( 'rsl_ie_save_content_list_settings' );

		$enabled = isset( $_POST['show_tree_action'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['show_tree_action'] ) );
		$this->save_patch( [ 'show_tree_action' => $enabled ] );

		wp_safe_redirect(
			add_query_arg(
				[
					'settings-updated' => 'true',
					'_wpnonce'         => wp_create_nonce( 'rsl_ie_plugin_settings_notice' ),
				],
				admin_url( 'admin.php?page=rsl-ie-plugin-settings' )
			)
		);
		exit;
	}

	/**
	 * Save export and sync quick-action button location settings.
	 *
	 * @return void
	 */
	public function save_button_location_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to manage settings.', 'import-export-by-rockstarlab' ),
				'',
				[ 'response' => 403 ]
			);
		}

		check_admin_referer( 'rsl_ie_save_button_location_settings' );

		$export_locations = isset( $_POST['export_button_locations'] ) && is_array( $_POST['export_button_locations'] )
			? wp_unslash( $_POST['export_button_locations'] )
			: [];
		$sync_locations   = isset( $_POST['sync_button_locations'] ) && is_array( $_POST['sync_button_locations'] )
			? wp_unslash( $_POST['sync_button_locations'] )
			: [];

		$this->save_patch(
			[
				'export_button_locations' => $export_locations,
				'sync_button_locations'   => $sync_locations,
			]
		);

		wp_safe_redirect(
			add_query_arg(
				[
					'settings-updated' => 'true',
					'_wpnonce'         => wp_create_nonce( 'rsl_ie_plugin_settings_notice' ),
				],
				admin_url( 'admin.php?page=rsl-ie-button-settings' )
			)
		);
		exit;
	}

	/**
	 * Send the settings file of this site (this subsite on multisite) as a download.
	 *
	 * The file is built on request and never stored in uploads.
	 *
	 * @return void
	 */
	public function download_settings_file() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage settings.', 'import-export-by-rockstarlab' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'rsl_ie_settings_transfer_download' );
		$file = ( new Settings_Transfer_Service() )->export();
		if ( is_wp_error( $file ) ) {
			wp_die( esc_html( $file->get_error_message() ), '', [ 'response' => 403 ] );
		}
		$json = wp_json_encode( $file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . Settings_Transfer_Service::file_name() . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( (string) $json ) );
		echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON file download.
		exit;
	}

	/**
	 * Read an uploaded settings file and list what loading it would change.
	 *
	 * @return void
	 */
	public function settings_transfer_preview() {
		$file = $this->uploaded_settings_file();
		if ( is_wp_error( $file ) ) {
			$this->send_error( $file->get_error_message(), null, (int) ( $file->get_error_data()['status'] ?? 400 ) );
			return;
		}
		$this->send_success( ( new Settings_Transfer_Service() )->preview( $file, '1' === $this->get_request_param( 'replace', '' ) ) );
	}

	/**
	 * Load an uploaded settings file.
	 *
	 * @return void
	 */
	public function settings_transfer_apply() {
		$file = $this->uploaded_settings_file();
		if ( is_wp_error( $file ) ) {
			$this->send_error( $file->get_error_message(), null, (int) ( $file->get_error_data()['status'] ?? 400 ) );
			return;
		}
		$passwords = [];
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by the AJAX dispatcher.
		$raw = isset( $_POST['server_passwords'] ) && is_array( $_POST['server_passwords'] ) ? wp_unslash( $_POST['server_passwords'] ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords are kept as typed; keys are sanitized below.
		foreach ( array_slice( $raw, 0, 100, true ) as $ref => $password ) {
			if ( is_string( $password ) && '' !== $password && strlen( $password ) <= 1000 ) {
				$passwords[ sanitize_key( (string) $ref ) ] = $password;
			}
		}
		$result = ( new Settings_Transfer_Service() )->apply( $file, '1' === $this->get_request_param( 'replace', '' ), $passwords );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result->get_error_message(), null, (int) ( $result->get_error_data()['status'] ?? 400 ) );
			return;
		}
		$this->send_success( $result );
	}

	/**
	 * The uploaded settings file, read and checked.
	 *
	 * @return array|\WP_Error
	 */
	private function uploaded_settings_file() {
		$verify = $this->verify_request();
		if ( is_wp_error( $verify ) ) {
			return new \WP_Error( $verify->get_error_code(), $verify->get_error_message(), [ 'status' => 403 ] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$upload = isset( $_FILES['settings_file'] ) && is_array( $_FILES['settings_file'] ) ? $_FILES['settings_file'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only tmp_name, size and error are read.
		if ( ! $upload ) {
			return new \WP_Error( 'rsl_ie_settings_transfer_no_file', __( 'Choose a settings file first.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$error = (int) ( $upload['error'] ?? UPLOAD_ERR_NO_FILE );
		$size  = (int) ( $upload['size'] ?? 0 );
		if ( in_array( $error, [ UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ], true ) || $size > Settings_Transfer_Service::MAX_BYTES ) {
			/* translators: %s: size such as 5 MB. */
			return new \WP_Error( 'rsl_ie_settings_transfer_too_large', sprintf( __( 'The file is too large. A settings file is at most %s.', 'import-export-by-rockstarlab' ), size_format( Settings_Transfer_Service::MAX_BYTES ) ), [ 'status' => 413 ] );
		}
		$tmp = (string) ( $upload['tmp_name'] ?? '' );
		if ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return new \WP_Error( 'rsl_ie_settings_transfer_upload', __( 'The file could not be uploaded. Try again.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$json = file_get_contents( $tmp, false, null, 0, Settings_Transfer_Service::MAX_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local uploaded file.
		return ( new Settings_Transfer_Service() )->parse( false === $json ? '' : $json );
	}

	/**
	 * Permanently dismiss the PRO promo card for the current user.
	 */
	public function dismiss_pro_promo() {
		$verify = $this->verify_request();
		if ( is_wp_error( $verify ) ) {
			$this->send_error( $verify->get_error_message(), null, 403 );
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			$this->send_error( __( 'You do not have permission to perform this action', 'import-export-by-rockstarlab' ), null, 403 );
		}

		$context = strtolower( trim( (string) $this->get_request_param( 'context', '' ) ) );
		$allowed = [ 'import', 'export', 'updater', 'migration' ];
		if ( ! in_array( $context, $allowed, true ) ) {
			$this->send_error( __( 'Invalid context', 'import-export-by-rockstarlab' ), null, 400 );
		}

		$result = ( new \RockStarLab\ImportExport\Service\Settings_Service() )->execute( 'preferences-update', [ 'dismiss_pro_promo' => $context ] );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result, null, 400 );
			return; }

		$this->send_success(
			[
				'dismissed' => true,
			]
		);
	}

	/**
	 * Save a settings patch after the admin-post nonce check.
	 *
	 * @param array $input Settings patch.
	 * @return void
	 */
	private function save_patch( array $input ) {
		$result = ( new \RockStarLab\ImportExport\Service\Settings_Service() )->execute( 'settings-update', $input );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', [ 'response' => (int) ( $result->get_error_data()['status'] ?? 400 ) ] ); }
	}
}
