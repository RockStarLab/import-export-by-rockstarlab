<?php
/**
 * Import Controller
 *
 * Handles import operations via AJAX
 *
 * @package RockStarLab\ImportExport\Controller
 */

namespace RockStarLab\ImportExport\Controller;

use RockStarLab\ImportExport\Service\Import_Service;
use RockStarLab\ImportExport\Service\Job_Log;
use RockStarLab\ImportExport\Service\Pre_Import_Backup;
use RockStarLab\ImportExport\Helper\ACF_Fields;

defined( 'ABSPATH' ) || exit;

class Import_Controller extends Base_Controller {

	/**
	 * Get AJAX actions
	 *
	 * @return array
	 */
	protected function get_ajax_actions() {
		return [
			'import_upload_file'   => [ 'callback' => 'upload_file' ],
			'import_validate_data' => [ 'callback' => 'validate_data' ],
			'import_start'         => [ 'callback' => 'start_import' ],
			'import_process_batch' => [ 'callback' => 'process_batch' ],
			'import_get_progress'  => [ 'callback' => 'get_progress' ],
			'import_cancel'        => [ 'callback' => 'cancel_import' ],
			'import_backup_start'  => [ 'callback' => 'backup_start' ],
			'import_backup_status' => [ 'callback' => 'backup_status' ],
			'import_backup_cancel' => [ 'callback' => 'backup_cancel' ],
			'import_dry_run_start'  => [ 'callback' => 'dry_run_start' ],
			'import_dry_run_batch'  => [ 'callback' => 'dry_run_batch' ],
			'import_dry_run_cancel' => [ 'callback' => 'dry_run_cancel' ],
			'get_acf_fields'       => [ 'callback' => 'get_acf_fields' ],
			'get_yoast_fields'     => [ 'callback' => 'get_yoast_fields' ],
			'get_rank_math_fields' => [ 'callback' => 'get_rank_math_fields' ],
			'get_events_calendar_fields' => [ 'callback' => 'get_events_calendar_fields' ],
			'get_field_provider_fields'  => [ 'callback' => 'get_field_provider_fields' ],
			'get_elementor_fields' => [ 'callback' => 'get_elementor_fields' ],
			'get_database_tables'  => [ 'callback' => 'get_database_tables' ],
			'get_table_columns'    => [ 'callback' => 'get_table_columns' ],
		];
	}

	/**
	 * Upload and parse file
	 */
	public function upload_file() {
		check_ajax_referer( \RockStarLab\ImportExport\Helper\Ajax_Security::nonce_action( 'rsl_ie_import_upload_file' ), 'nonce' );
		$permission = $this->verify_request();
		if ( is_wp_error( $permission ) ) {
			$this->send_error( $permission, null, 403 );
			return; }
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- File_Service verifies PHP upload origin and the complete manifest.
		$file   = isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : [];
		$result = ( new \RockStarLab\ImportExport\Service\File_Service() )->upload( $file );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result, null, $result->get_error_data()['status'] ?? 400 );
			return; }
		$result['file_path'] = 'rsl-ie-file:' . $result['file_id'];
		$this->send_success( $result, __( 'File uploaded successfully', 'import-export-by-rockstarlab' ) );
	}

	/**
	 * Validate import data
	 */
	public function validate_data() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$result = ( new Import_Service() )->validate(
			[
				'file_path'   => $this->get_request_param( 'file_path' ),
				'file_id'     => $this->get_request_param( 'file_id', '' ),
				'request_id'  => $this->get_request_param( 'request_id', '' ),
				'import_type' => $this->get_request_param( 'import_type' ),
				'mapping'     => $this->get_request_array( 'mapping' ),
				'options'     => $this->get_request_array( 'options' ),
				'format'      => $this->get_request_param( 'format', 'csv' ),
				'delimiter'   => $this->get_import_delimiter(),
				'encoding'    => (string) $this->get_request_param( 'encoding', 'auto' ),
			]
		);
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$this->send_error( $result, null, is_array( $data ) ? ( $data['status'] ?? 400 ) : 400 );
			return;
		}
		$this->send_success( $result, __( 'Data validation passed', 'import-export-by-rockstarlab' ) );
	}


	/**
	 * Start import
	 */
	public function start_import() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		// Wizard only: the checkbox "Back up before import". Not part of the import request,
		// so schedules, triggers, restarts and templates never repeat the backup.
		$wants_backup = $this->get_request_param( 'backup_before_import', '' );
		if ( '' !== $wants_backup && Pre_Import_Backup::state()['available'] ) {
			Pre_Import_Backup::remember( '1' === $wants_backup );
		}
		$backup    = null;
		$backup_id = (string) $this->get_request_param( 'backup_job_id', '' );
		if ( '' !== $backup_id ) {
			// The import starts only with a backup that its plugin confirmed as finished.
			$backup = Pre_Import_Backup::claim( (string) $this->get_request_param( 'backup_provider', '' ), $backup_id );
			if ( is_wp_error( $backup ) ) {
				$data = $backup->get_error_data();
				$this->send_error( $backup, null, is_array( $data ) ? ( $data['status'] ?? 409 ) : 409 );
				return;
			}
		}
		$result = ( new Import_Service() )->start(
			[
				'file_path'   => $this->get_request_param( 'file_path' ),
				'file_id'     => $this->get_request_param( 'file_id', '' ),
				'request_id'  => $this->get_request_param( 'request_id', '' ),
				'import_type' => $this->get_request_param( 'import_type' ),
				'mapping'     => $this->get_request_array( 'mapping' ),
				'options'     => $this->get_request_array( 'options' ),
				'format'      => $this->get_request_param( 'format', 'csv' ),
				'delimiter'   => $this->get_import_delimiter(),
				'encoding'    => (string) $this->get_request_param( 'encoding', 'auto' ),
			],
			0,
			$backup ? $backup : []
		);
		if ( is_wp_error( $result ) ) {
			if ( $backup ) {
				// Nothing was imported: the same backup still covers the next attempt.
				Pre_Import_Backup::release( $backup['provider'], $backup_id );
			}
			$data = $result->get_error_data();
			$this->send_error( $result, null, is_array( $data ) ? ( $data['status'] ?? 400 ) : 400 );
			return;
		}
		if ( $backup ) {
			Job_Log::write( (int) $result['job_id'], 'info', Pre_Import_Backup::log_line( $backup ) );
			$result['backup'] = $backup;
		}
		$this->send_success( $result, __( 'Import started successfully', 'import-export-by-rockstarlab' ) );
	}

	/**
	 * Start the backup before an import (wizard checkbox).
	 */
	public function backup_start() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$this->send_backup_result(
			Pre_Import_Backup::start(
				(string) $this->get_request_param( 'import_type', '' ),
				$this->get_request_array( 'options' ),
				$this->get_request_array( 'mapping' )
			)
		);
	}

	/**
	 * Progress of the backup before an import.
	 */
	public function backup_status() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$this->send_backup_result( Pre_Import_Backup::status( (string) $this->get_request_param( 'provider', '' ), (string) $this->get_request_param( 'backup_job_id', '' ) ) );
	}

	/**
	 * Cancel the backup before an import.
	 */
	public function backup_cancel() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$this->send_backup_result( Pre_Import_Backup::cancel( (string) $this->get_request_param( 'provider', '' ), (string) $this->get_request_param( 'backup_job_id', '' ) ) );
	}

	/**
	 * Send a backup operation response.
	 *
	 * @param array|\WP_Error $result Result.
	 */
	private function send_backup_result( $result ) {
		if ( is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = is_array( $data ) ? ( $data['status'] ?? 409 ) : 409;
			$this->send_error( $result, null, 'updraft_access_denied' === $result->get_error_code() ? 403 : $status );
			return;
		}
		$this->send_success( $result );
	}


	/**
	 * Start a dry run with the same request as start_import().
	 */
	public function dry_run_start() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$result = ( new Import_Service() )->dry_run_start(
			[
				'file_path'   => $this->get_request_param( 'file_path' ),
				'file_id'     => $this->get_request_param( 'file_id', '' ),
				'import_type' => $this->get_request_param( 'import_type' ),
				'mapping'     => $this->get_request_array( 'mapping' ),
				'options'     => $this->get_request_array( 'options' ),
				'format'      => $this->get_request_param( 'format', 'csv' ),
				'delimiter'   => $this->get_import_delimiter(),
				'encoding'    => (string) $this->get_request_param( 'encoding', 'auto' ),
			]
		);
		$this->send_dry_run_result( $result );
	}

	/**
	 * Run the next batch of a dry run.
	 */
	public function dry_run_batch() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$this->send_dry_run_result( ( new Import_Service() )->dry_run_batch( (int) $this->get_request_param( 'job_id' ) ) );
	}

	/**
	 * Cancel a dry run.
	 */
	public function dry_run_cancel() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$this->send_dry_run_result( ( new Import_Service() )->dry_run_cancel( (int) $this->get_request_param( 'job_id' ) ) );
	}

	/**
	 * Send a dry run response.
	 *
	 * @param array|\WP_Error $result Result.
	 */
	private function send_dry_run_result( $result ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$this->send_error( $result, null, is_array( $data ) ? ( $data['status'] ?? 400 ) : 400 );
			return;
		}
		$this->send_success( $result );
	}

	/**
	 * Preserve the CSV tab separator after the authenticated request check.
	 *
	 * The generic text sanitizer removes tabs. Only this exact byte is restored;
	 * all other values follow the ordinary request reader and service validation.
	 *
	 * @return string
	 */
	protected function get_import_delimiter() {
		$delimiter = $this->get_request_param( 'delimiter', ',' );
		if ( '' === $delimiter && "\t" === filter_input( INPUT_POST, 'delimiter', FILTER_UNSAFE_RAW ) ) {
			return "\t";
		}
		return $delimiter;
	}

	/**
	 * Get import progress
	 */
	public function get_progress() {
		$permission = $this->verify_request();
		if ( is_wp_error( $permission ) ) {
			$this->send_error( $permission, null, 403 );
			return; }
		$result = ( new \RockStarLab\ImportExport\Service\Job_Service() )->progress( (int) $this->get_request_param( 'job_id' ), 'import' );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result, null, $result->get_error_data()['status'] ?? 400 );
			return; }
		$this->send_success( $result );
	}

	/**
	 * Cancel import
	 */
	public function cancel_import() {
		$permission = $this->verify_request();
		if ( is_wp_error( $permission ) ) {
			$this->send_error( $permission, null, 403 );
			return; }
		$service = new \RockStarLab\ImportExport\Service\Job_Service();
		$id      = (int) $this->get_request_param( 'job_id' );
		$job     = $service->record( $id );
		if ( is_wp_error( $job ) || 'import' !== $job->type ) {
			$this->send_error( is_wp_error( $job ) ? $job : __( 'Invalid job type', 'import-export-by-rockstarlab' ), null, 400 );
			return; }
		$result = $service->stop( $id, 'cancel' );
		if ( is_wp_error( $result ) ) {
			$this->send_error( $result, null, $result->get_error_data()['status'] ?? 400 );
			return; }
		$this->send_success( $result );
	}

	/**
	 * Process import batch
	 */
	public function process_batch() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$result = ( new Import_Service() )->process_batch( (int) $this->get_request_param( 'job_id' ) );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$this->send_error( $result, null, is_array( $data ) ? ( $data['status'] ?? 500 ) : 500 );
			return;
		}
		$this->send_success( $result );
	}


	/**
	 * Get ACF fields for import
	 */
	public function get_acf_fields() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}

		// Check if ACF is active
		if ( ! function_exists( 'acf_get_field_groups' ) ) {
			$this->send_success( [ 'fields' => [] ] );
			return;
		}

		$post_type = $this->get_request_param( 'post_type', '' );
		$taxonomy  = $this->get_request_param( 'taxonomy', '' );
		if ( '' === $post_type && '' !== $taxonomy ) {
			$post_type = 'taxonomy';
		}
		$fields = ACF_Fields::get_fields_for_content_type( $post_type, $taxonomy );

		$this->send_success( [ 'fields' => $fields ] );
	}

	/**
	 * Get Yoast SEO fields for import
	 */
	public function get_yoast_fields() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}

		// Check if Yoast SEO is active
		if ( ! defined( 'WPSEO_VERSION' ) ) {
			$this->send_success( [ 'fields' => [] ] );
			return;
		}

		$post_type = sanitize_key( (string) $this->get_request_param( 'post_type', '', 'post' ) );
		$fields    = \RockStarLab\ImportExport\Helper\Seo_Fields::get_yoast_fields( $post_type );

		$this->send_success( [ 'fields' => $fields ] );
	}

	/**
	 * Get Rank Math SEO fields for import
	 */
	public function get_rank_math_fields() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}

		if ( ! \RockStarLab\ImportExport\Helper\Seo_Fields::is_rank_math_active() ) {
			$this->send_success( [ 'fields' => [] ] );
			return;
		}

		$post_type = sanitize_key( (string) $this->get_request_param( 'post_type', '', 'post' ) );

		$this->send_success(
			[
				'fields' => \RockStarLab\ImportExport\Helper\Seo_Fields::get_rank_math_fields( $post_type ),
			]
		);
	}

	/**
	 * Plugin columns for an import of a custom post type: The Events Calendar
	 * (dates, venue and organizer), WP Store Locator (address and contact) and
	 * Strong Testimonials (client name, company, website, rating, category).
	 */
	public function get_events_calendar_fields() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}
		$post_type = sanitize_key( (string) $this->get_request_param( 'post_type', '', 'post' ) );
		$this->send_success(
			[
				'fields' => array_merge(
					\RockStarLab\ImportExport\Service\Events_Calendar_Fields::import_fields( $post_type ),
					\RockStarLab\ImportExport\Service\Store_Locator_Fields::import_fields( $post_type ),
					\RockStarLab\ImportExport\Service\Strong_Testimonials_Fields::import_fields( $post_type ),
					\RockStarLab\ImportExport\Service\Pods_Fields::import_fields( $post_type )
				),
				'group'  => \RockStarLab\ImportExport\Service\Pods_Fields::import_fields( $post_type ) ? 'Pods' : '',
			]
		);
	}

	/**
	 * Fields of field plugins (Meta Box, …) for step 4 of the import and step 3 of the export,
	 * grouped by plugin and field group.
	 */
	public function get_field_provider_fields() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
			return;
		}
		$object_type = sanitize_key( (string) $this->get_request_param( 'object_type', 'post', 'post' ) );
		$subtype     = sanitize_key( (string) $this->get_request_param( 'subtype', '', 'post' ) );
		if ( ! in_array( $object_type, [ 'post', 'term', 'user' ], true ) ) {
			$this->send_success( [ 'groups' => [] ] );
			return;
		}
		$groups = \RockStarLab\ImportExport\Service\Field_Providers::field_groups(
			[
				'object_type' => $object_type,
				'subtype'     => $subtype,
			]
		);
		if ( is_wp_error( $groups ) ) {
			$this->send_error( $groups, null, 403 );
			return;
		}
		$this->send_success( [ 'groups' => $groups ] );
	}

	/**
	 * Get Elementor fields for import
	 */
	public function get_elementor_fields() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}

		if ( ! \RockStarLab\ImportExport\Helper\Elementor_Fields::is_active() ) {
			$this->send_success( [ 'fields' => [] ] );
			return;
		}

		$this->send_success(
			[
				'fields' => \RockStarLab\ImportExport\Helper\Elementor_Fields::get_fields(),
			]
		);
	}

	/**
	 * Get database tables
	 */
	public function get_database_tables() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}

		// Use Database_Table_Exporter to get tables with row counts
		$exporter = new \RockStarLab\ImportExport\Model\Export\Database_Table_Exporter();
		$tables   = $exporter->get_available_tables();

		$this->send_success( [ 'tables' => $tables ] );
	}

	/**
	 * Get table columns with types
	 */
	public function get_table_columns() {
		$verification = $this->verify_request();
		if ( is_wp_error( $verification ) ) {
			$this->send_error( $verification, null, 403 );
		}

		$validation = $this->validate_required_params( [ 'table_name' ] );
		if ( is_wp_error( $validation ) ) {
			$this->send_error( $validation, null, 400 );
		}

		$table_name = (string) $this->get_request_param( 'table_name' );
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table_name ) ) {
			$this->send_error( __( 'Invalid table name', 'import-export-by-rockstarlab' ), null, 400 );
		}

		// Use Database_Table_Exporter to get columns
		$exporter = new \RockStarLab\ImportExport\Model\Export\Database_Table_Exporter();
		$columns  = $exporter->get_table_columns( $table_name );

		// Get row count
		global $wpdb;
		$row_count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Counting rows in a user-selected, validated table for import preview.

		if ( empty( $columns ) ) {
			$this->send_error( __( 'Could not retrieve table columns', 'import-export-by-rockstarlab' ), null, 400 );
		}

		$this->send_success(
			[
				'columns'   => $columns,
				'row_count' => (int) $row_count,
			]
		);
	}
}
