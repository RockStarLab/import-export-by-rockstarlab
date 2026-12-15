<?php
/**
 * Media Hash Controller
 *
 * AJAX endpoints for managing media file hashes
 *
 * @package RockStarLab\ImportExport\Controller
 */

namespace RockStarLab\ImportExport\Controller;

use RockStarLab\ImportExport\Service\Media_Hash_Service;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX endpoints for the shared Media Library hash index.
 */
class Media_Hash_Controller extends Base_Controller {

	/**
	 * Get AJAX actions.
	 *
	 * @return array<string,array<string,string>>
	 */
	protected function get_ajax_actions() {
			return [
				'get_hash_statistics'   => [ 'callback' => 'get_hash_statistics' ],
				'bulk_add_hashes'       => [ 'callback' => 'bulk_add_hashes' ],
				'check_duplicate_hash'  => [ 'callback' => 'check_duplicate_hash' ],
				'get_debug_site_info'   => [ 'callback' => 'get_debug_site_info' ],
				'search_replace_tables' => [ 'callback' => 'search_replace_tables' ],
				'search_replace_start'  => [ 'callback' => 'search_replace_start' ],
				'search_replace_step'   => [ 'callback' => 'search_replace_step' ],
				'search_replace_cancel' => [ 'callback' => 'search_replace_cancel' ],
			];
	}

	/**
	 * Get statistics about hashed media files
	 */
	public function get_hash_statistics() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification );
		}

		$stats = ( new Media_Hash_Service() )->statistics();
		if ( is_wp_error( $stats ) ) {
			$this->send_error( $stats );
		}
		$this->send_success( $stats );
	}

	/**
	 * Bulk add hashes to existing media files
	 */
	public function bulk_add_hashes() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification );
		}

		$batch_size = absint( $this->get_request_param( 'batch_size', 50 ) );
		$offset     = absint( $this->get_request_param( 'offset', 0 ) );

		// Limit batch size for performance.
		$batch_size = min( $batch_size, 100 );
		$batch_size = max( $batch_size, 1 );

		$result = ( new Media_Hash_Service() )->build_legacy( $batch_size, $offset );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result );
		}

		$this->send_success( $result );
	}

	/**
	 * Check if file is a duplicate based on hash
	 */
	public function check_duplicate_hash() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification );
		}

		$this->validate_required_params( [ 'file_path' ] );
		$file_path = $this->get_request_param( 'file_path' );

		$result = ( new Media_Hash_Service() )->check_duplicate( [ 'file_path' => $file_path ] );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result );
		}
		$this->send_success( $result );
	}

	/**
	 * Send a Search & Replace result or error (the message is repeated in data for the script).
	 *
	 * @param array|\WP_Error|null $result Result.
	 * @return void
	 */
	private function send_search_replace( $result ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$this->send_error(
				$result,
				[
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				],
				is_array( $data ) ? (int) ( $data['status'] ?? 400 ) : 400
			);
		}
		$this->send_success( $result );
	}

	/**
	 * Raw text field of the request: the text to find is compared byte by byte, so it is not
	 * sanitized (it never reaches SQL except as a prepared value).
	 *
	 * @param string $key Field.
	 * @return string
	 */
	private function raw_text( $key ) {
		$this->get_request_param( $key ); // Nonce check of the base controller.
		$value = filter_input( INPUT_POST, $key, FILTER_UNSAFE_RAW );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Search & Replace: tables of this site and the current or last run.
	 */
	public function search_replace_tables() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}
		$service = new \RockStarLab\ImportExport\Service\Search_Replace_Service();
		$tables  = $service->tables();
		if ( is_wp_error( $tables ) ) {
			$this->send_search_replace( $tables );
		}
		$this->send_success(
			[
				'tables' => $tables,
				'run'    => $service->current(),
			]
		);
	}

	/**
	 * Search & Replace: start a dry run, or a live run after a dry run with the same settings.
	 */
	public function search_replace_start() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}
		$dry_run = 'live' !== $this->get_request_param( 'mode', 'dry' );
		$input   = [
			'search'         => $this->raw_text( 'search' ),
			'replace'        => $this->raw_text( 'replace' ),
			'tables'         => $this->get_request_array( 'tables', [] ),
			'case_sensitive' => $this->get_request_param( 'case_sensitive', '1' ),
			'skip_guid'      => $this->get_request_param( 'skip_guid', '1' ),
		];
		$service = new \RockStarLab\ImportExport\Service\Search_Replace_Service();
		$options = [
			'preview_id'       => (string) $this->get_request_param( 'preview_id', '' ),
			'confirm_site_url' => '1' === $this->get_request_param( 'confirm_site_url', '' ),
		];
		if ( $dry_run ) {
			$this->send_search_replace( $service->start( $input, true, $options ) );
		}
		// Check everything that can be checked before taking the backup.
		$request = $service->normalize( $input );
		if ( is_wp_error( $request ) ) {
			$this->send_search_replace( $request );
		}
		$backup_id = (string) $this->get_request_param( 'backup_job_id', '' );
		$provider  = (string) $this->get_request_param( 'backup_provider', '' );
		if ( '' === $backup_id && '1' !== $this->get_request_param( 'confirm_no_backup', '' ) ) {
			$this->send_search_replace( new \WP_Error( 'rsl_ie_sr_confirm', __( 'Confirm that you want to replace without a backup.', 'import-export-by-rockstarlab' ), [ 'status' => 409 ] ) );
		}
		$backup = null;
		if ( '' !== $backup_id ) {
			// The replacement starts only with a backup that its plugin confirmed as finished.
			$backup = \RockStarLab\ImportExport\Service\Pre_Import_Backup::claim( $provider, $backup_id );
			if ( is_wp_error( $backup ) ) {
				$this->send_search_replace( $backup );
			}
		}
		$result = $service->start( $input, false, $options + [ 'backup' => $backup ] );
		if ( is_wp_error( $result ) && $backup ) {
			// Nothing was changed: the same backup still covers the next attempt.
			\RockStarLab\ImportExport\Service\Pre_Import_Backup::release( $provider, $backup_id );
		}
		$this->send_search_replace( $result );
	}

	/**
	 * Search & Replace: process the next batches (about 5 seconds).
	 */
	public function search_replace_step() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}
		$this->send_search_replace( ( new \RockStarLab\ImportExport\Service\Search_Replace_Service() )->step( (string) $this->get_request_param( 'run_id', '' ) ) );
	}

	/**
	 * Search & Replace: cancel the run.
	 */
	public function search_replace_cancel() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}
		$this->send_search_replace( ( new \RockStarLab\ImportExport\Service\Search_Replace_Service() )->cancel( (string) $this->get_request_param( 'run_id', '' ) ) );
	}

	/**
	 * Get a safe site information snapshot for support/debugging.
	 */
	public function get_debug_site_info() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification );
		}

		$this->send_success(
			[
				'info' => $this->build_debug_site_info(),
			]
		);
	}

	/**
	 * Build a plain-text debug report.
	 *
	 * @return string
	 */
	private function build_debug_site_info() {
		global $wpdb, $wp_version;

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$lines           = [];
		$active_theme    = wp_get_theme();
		$upload_dir      = wp_upload_dir();
		$server_software = filter_input( INPUT_SERVER, 'SERVER_SOFTWARE', FILTER_UNSAFE_RAW );

		$lines[] = 'Content Sync, Media Sync, Import, Export with AI Agents Support - Site Debug Info';
		$lines[] = 'Generated: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		$lines[] = '';

		$this->append_debug_section(
			$lines,
			'WordPress',
			[
				'Site URL'            => site_url(),
				'Home URL'            => home_url(),
				'Current Request URL' => \RockStarLab\ImportExport\Helper\Site_URL::current_request_site_url(),
				'WordPress Version'   => $wp_version,
				'Multisite'           => is_multisite() ? 'Yes' : 'No',
				'Environment Type'    => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'unknown',
				'Language'            => get_locale(),
				'Timezone'            => wp_timezone_string(),
				'Permalink Structure' => get_option( 'permalink_structure' ) ?: 'Plain',
				'Debug Mode'          => defined( 'WP_DEBUG' ) && WP_DEBUG ? 'Enabled' : 'Disabled',
				'Script Debug'        => defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? 'Enabled' : 'Disabled',
				'Memory Limit'        => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : 'Not set',
				'Max Memory Limit'    => defined( 'WP_MAX_MEMORY_LIMIT' ) ? WP_MAX_MEMORY_LIMIT : 'Not set',
				'Cron Disabled'       => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'Yes' : 'No',
				'Alternate Cron'      => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ? 'Yes' : 'No',
			]
		);

		$this->append_debug_section(
			$lines,
			'Content Sync, Media Sync, Import, Export with AI Agents Support',
			[
				'Free Version'      => defined( 'RSL_IE_VERSION' ) ? RSL_IE_VERSION : 'Unknown',
				'Free Plugin Path'  => defined( 'RSL_IE_PATH' ) ? RSL_IE_PATH : 'Unknown',
				'PRO Addon Active'  => class_exists( '\RockStarLab\ImportExport\Helper\Pro_Addon' ) && \RockStarLab\ImportExport\Helper\Pro_Addon::is_pro_active() ? 'Yes' : 'No',
				'PRO Addon Enabled' => class_exists( '\RockStarLab\ImportExport\Helper\Pro_Addon' ) && \RockStarLab\ImportExport\Helper\Pro_Addon::is_pro_enabled() ? 'Yes' : 'No',
				'PRO Version'       => defined( 'RSL_IE_PRO_VERSION' ) ? RSL_IE_PRO_VERSION : 'Not installed',
				'Uploads Writable'  => wp_is_writable( $upload_dir['basedir'] ) ? 'Yes' : 'No',
				'Upload Base Dir'   => $upload_dir['basedir'],
				'Upload Base URL'   => $upload_dir['baseurl'],
				'Upload Error'      => $upload_dir['error'] ?: 'None',
			]
		);

		$this->append_debug_section(
			$lines,
			'Active Theme',
			[
				'Name'       => $active_theme->get( 'Name' ),
				'Version'    => $active_theme->get( 'Version' ),
				'Author'     => wp_strip_all_tags( $active_theme->get( 'Author' ) ),
				'Template'   => $active_theme->get_template(),
				'Stylesheet' => $active_theme->get_stylesheet(),
			]
		);

		$this->append_debug_section(
			$lines,
			'Server',
			[
				'PHP Version'         => PHP_VERSION,
				'PHP SAPI'            => PHP_SAPI,
				'Server Software'     => $server_software ? sanitize_text_field( wp_unslash( $server_software ) ) : 'Unknown',
				'Operating System'    => PHP_OS_FAMILY . ' (' . PHP_OS . ')',
				'MySQL Version'       => $wpdb->db_version(),
				'Database Charset'    => $wpdb->charset,
				'Database Collate'    => $wpdb->collate ?: 'Not set',
				'Table Prefix Length' => strlen( $wpdb->prefix ),
				'ABSPATH Writable'    => wp_is_writable( ABSPATH ) ? 'Yes' : 'No',
				'Filesystem Method'   => get_filesystem_method(),
			]
		);

		$this->append_debug_section(
			$lines,
			'PHP Limits',
			[
				'memory_limit'        => ini_get( 'memory_limit' ),
				'max_execution_time'  => ini_get( 'max_execution_time' ),
				'max_input_time'      => ini_get( 'max_input_time' ),
				'max_input_vars'      => ini_get( 'max_input_vars' ),
				'post_max_size'       => ini_get( 'post_max_size' ),
				'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
				'max_file_uploads'    => ini_get( 'max_file_uploads' ),
			]
		);

		$this->append_debug_section(
			$lines,
			'PHP Extensions',
			[
				'curl'      => extension_loaded( 'curl' ) ? 'Loaded' : 'Missing',
				'dom'       => extension_loaded( 'dom' ) ? 'Loaded' : 'Missing',
				'fileinfo'  => extension_loaded( 'fileinfo' ) ? 'Loaded' : 'Missing',
				'gd'        => extension_loaded( 'gd' ) ? 'Loaded' : 'Missing',
				'imagick'   => extension_loaded( 'imagick' ) ? 'Loaded' : 'Missing',
				'json'      => extension_loaded( 'json' ) ? 'Loaded' : 'Missing',
				'mbstring'  => extension_loaded( 'mbstring' ) ? 'Loaded' : 'Missing',
				'mysqli'    => extension_loaded( 'mysqli' ) ? 'Loaded' : 'Missing',
				'openssl'   => extension_loaded( 'openssl' ) ? 'Loaded' : 'Missing',
				'simplexml' => extension_loaded( 'simplexml' ) ? 'Loaded' : 'Missing',
				'xml'       => extension_loaded( 'xml' ) ? 'Loaded' : 'Missing',
				'xmlreader' => extension_loaded( 'xmlreader' ) ? 'Loaded' : 'Missing',
				'xmlwriter' => extension_loaded( 'xmlwriter' ) ? 'Loaded' : 'Missing',
				'zip'       => extension_loaded( 'zip' ) ? 'Loaded' : 'Missing',
			]
		);

		$this->append_plugins_debug_info( $lines );
		$this->append_mu_plugins_debug_info( $lines );
		$this->append_dropins_debug_info( $lines );

		$lines[] = '';

		return implode( "\n", $lines );
	}

	/**
	 * Append a formatted key/value section.
	 *
	 * @param array  $lines   Output lines.
	 * @param string $heading Section heading.
	 * @param array  $items   Key/value items.
	 * @return void
	 */
	private function append_debug_section( &$lines, $heading, $items ) {
		$lines[] = '### ' . $heading;
		foreach ( $items as $label => $value ) {
			$lines[] = $label . ': ' . $this->debug_value_to_string( $value );
		}
		$lines[] = '';
	}

	/**
	 * Append installed plugins.
	 *
	 * @param array $lines Output lines.
	 * @return void
	 */
	private function append_plugins_debug_info( &$lines ) {
		$plugins        = get_plugins();
		$active_plugins = (array) get_option( 'active_plugins', [] );

		$lines[] = '### Plugins';
		$lines[] = 'Active Plugins: ' . count( $active_plugins );
		$lines[] = 'Installed Plugins: ' . count( $plugins );

		foreach ( $plugins as $plugin_file => $plugin_data ) {
			$status  = in_array( $plugin_file, $active_plugins, true ) ? 'active' : 'inactive';
			$network = is_plugin_active_for_network( $plugin_file ) ? ', network-active' : '';
			$lines[] = sprintf(
				'- [%1$s%2$s] %3$s %4$s (%5$s)',
				$status,
				$network,
				wp_strip_all_tags( $plugin_data['Name'] ?? $plugin_file ),
				$plugin_data['Version'] ?? 'unknown',
				$plugin_file
			);
		}
		$lines[] = '';
	}

	/**
	 * Append must-use plugins.
	 *
	 * @param array $lines Output lines.
	 * @return void
	 */
	private function append_mu_plugins_debug_info( &$lines ) {
		$mu_plugins = get_mu_plugins();

		$lines[] = '### Must-Use Plugins';
		if ( empty( $mu_plugins ) ) {
			$lines[] = 'None';
			$lines[] = '';
			return;
		}

		foreach ( $mu_plugins as $plugin_file => $plugin_data ) {
			$lines[] = sprintf(
				'- %1$s %2$s (%3$s)',
				wp_strip_all_tags( $plugin_data['Name'] ?? $plugin_file ),
				$plugin_data['Version'] ?? 'unknown',
				$plugin_file
			);
		}
		$lines[] = '';
	}

	/**
	 * Append drop-ins.
	 *
	 * @param array $lines Output lines.
	 * @return void
	 */
	private function append_dropins_debug_info( &$lines ) {
		$dropins = get_dropins();

		$lines[] = '### Drop-ins';
		if ( empty( $dropins ) ) {
			$lines[] = 'None';
			$lines[] = '';
			return;
		}

		foreach ( $dropins as $dropin_file => $dropin_data ) {
			$lines[] = sprintf(
				'- %1$s: %2$s',
				$dropin_file,
				wp_strip_all_tags( $dropin_data['Name'] ?? 'Loaded' )
			);
		}
		$lines[] = '';
	}

	/**
	 * Convert debug values to safe strings.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function debug_value_to_string( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'Yes' : 'No';
		}

		if ( null === $value || '' === $value ) {
			return 'Not set';
		}

		if ( is_scalar( $value ) ) {
			return wp_strip_all_tags( (string) $value );
		}

		return wp_json_encode( $value );
	}
}
