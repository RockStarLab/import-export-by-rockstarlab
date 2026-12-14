<?php
/**
 * Site settings file: download, check and import (Export / Import → Site settings).
 *
 * @package RockStarLab\ImportExport\Controller
 */

namespace RockStarLab\ImportExport\Controller;

use RockStarLab\ImportExport\Service\Pre_Import_Backup;
use RockStarLab\ImportExport\Service\Site_Settings_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens of the site settings file. manage_options and a nonce on every action.
 */
class Site_Settings_Controller extends Base_Controller {

	/**
	 * Register AJAX and admin-post actions.
	 *
	 * @return void
	 */
	public function init() {
		parent::init();
		add_action( 'admin_post_rsl_ie_site_settings_download', [ $this, 'download' ] );
	}

	/**
	 * AJAX actions.
	 *
	 * @return array
	 */
	protected function get_ajax_actions() {
		return [
			'site_settings_inspect' => [ 'callback' => 'inspect' ],
			'site_settings_apply'   => [ 'callback' => 'apply' ],
		];
	}

	/**
	 * Send the settings file of this site (JSON, or ZIP with images) as a download.
	 *
	 * @return void
	 */
	public function download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to export site settings.', 'import-export-by-rockstarlab' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'rsl_ie_site_settings_download' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is checked against the list of sections.
		$raw      = isset( $_POST['sections'] ) && is_array( $_POST['sections'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['sections'] ) ) : [];
		$sections = array_values( array_intersect( Site_Settings_Service::SECTIONS, $raw ) );
		if ( ! $sections ) {
			wp_die( esc_html__( 'Choose at least one section.', 'import-export-by-rockstarlab' ), '', [ 'response' => 400, 'back_link' => true ] );
		}
		$images = ! empty( $_POST['include_images'] );
		$file   = ( new Site_Settings_Service() )->export_file( $sections, $images );
		if ( is_wp_error( $file ) ) {
			wp_die( esc_html( $file->get_error_message() ), '', [ 'response' => (int) ( $file->get_error_data()['status'] ?? 500 ) ] );
		}
		nocache_headers();
		header( 'Content-Type: ' . $file['mime'] . ( 'application/json' === $file['mime'] ? '; charset=utf-8' : '' ) );
		header( 'Content-Disposition: attachment; filename="' . $file['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . (string) filesize( $file['path'] ) );
		readfile( $file['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Temporary file of this request.
		wp_delete_file( $file['path'] );
		exit;
	}

	/**
	 * Read an uploaded file and list what it holds and what it would replace.
	 *
	 * @return void
	 */
	public function inspect() {
		$read = $this->uploaded( false ); // The list needs only the JSON, not the images.
		if ( is_wp_error( $read ) ) {
			$this->send_error( $read, null, (int) ( $read->get_error_data()['status'] ?? 400 ) );
			return;
		}
		$service = new Site_Settings_Service();
		$result  = $service->inspect( $read['data'] );
		Site_Settings_Service::cleanup( $read );
		$this->send_success( $result );
	}

	/**
	 * Dry run or import of an uploaded file.
	 *
	 * @return void
	 */
	public function apply() {
		$read = $this->uploaded();
		if ( is_wp_error( $read ) ) {
			$this->send_error( $read, null, (int) ( $read->get_error_data()['status'] ?? 400 ) );
			return;
		}
		$dry      = '1' === (string) $this->get_request_param( 'dry_run', '' );
		$sections = array_map( 'sanitize_key', array_filter( $this->get_request_array( 'sections' ), 'is_string' ) );
		$choices  = [
			'sections'   => $sections,
			'theme_mods' => 'store' === $this->get_request_param( 'theme_mods', '' ) ? 'store' : 'skip',
			'dry_run'    => $dry,
		];
		$backup   = null;
		if ( ! $dry ) {
			$wants = (string) $this->get_request_param( 'backup_before_import', '' );
			if ( '' !== $wants && Pre_Import_Backup::state()['available'] ) {
				Pre_Import_Backup::remember( '1' === $wants );
			}
			$backup_id = (string) $this->get_request_param( 'backup_job_id', '' );
			if ( '' !== $backup_id ) {
				// The import runs only with a backup that its plugin confirmed as finished.
				$backup = Pre_Import_Backup::claim( (string) $this->get_request_param( 'backup_provider', '' ), $backup_id );
				if ( is_wp_error( $backup ) ) {
					Site_Settings_Service::cleanup( $read );
					$data = $backup->get_error_data();
					$this->send_error( $backup, null, is_array( $data ) ? ( $data['status'] ?? 409 ) : 409 );
					return;
				}
			}
		}
		$result = ( new Site_Settings_Service() )->apply( $read, $choices );
		Site_Settings_Service::cleanup( $read );
		if ( is_wp_error( $result ) ) {
			if ( $backup ) {
				Pre_Import_Backup::release( $backup['provider'], $backup_id );
			}
			$this->send_error( $result, null, (int) ( $result->get_error_data()['status'] ?? 400 ) );
			return;
		}
		if ( $backup ) {
			$result['backup'] = $backup;
		}
		$this->send_success( $result );
	}

	/**
	 * The uploaded settings file, read and checked.
	 *
	 * @param bool $with_images Copy the images of a ZIP to temporary files.
	 * @return array|\WP_Error
	 */
	private function uploaded( $with_images = true ) {
		$verify = $this->verify_request();
		if ( is_wp_error( $verify ) ) {
			return new \WP_Error( $verify->get_error_code(), $verify->get_error_message(), [ 'status' => 403 ] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in verify_request().
		$upload = isset( $_FILES['settings_file'] ) && is_array( $_FILES['settings_file'] ) ? $_FILES['settings_file'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only tmp_name, size and error are read.
		if ( ! $upload ) {
			return new \WP_Error( 'rsl_ie_site_settings_no_file', __( 'Choose a site settings file first.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$error = (int) ( $upload['error'] ?? UPLOAD_ERR_NO_FILE );
		$size  = (int) ( $upload['size'] ?? 0 );
		if ( in_array( $error, [ UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ], true ) || $size > Site_Settings_Service::MAX_ZIP_BYTES ) {
			return Site_Settings_Service::too_large();
		}
		$tmp = (string) ( $upload['tmp_name'] ?? '' );
		if ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_upload', __( 'The file could not be uploaded. Try again.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		return ( new Site_Settings_Service() )->read_file( $tmp, $with_images );
	}
}
