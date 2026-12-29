<?php
/**
 * Shared helpers for the `wp rsl-ie` commands: abilities, files, waiting for jobs, output.
 *
 * The commands are a thin layer over the Abilities API, so the same permission checks,
 * validation and limits apply as in the admin screens and for AI agents.
 *
 * @package RockStarLab\ImportExport\Cli
 */

namespace RockStarLab\ImportExport\Cli;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

/** Helpers used by every command class. */
class Cli_Helper {
	/** Exit code when a job finished but some rows failed. */
	const EXIT_ROWS_FAILED = 2;

	/** Job statuses that are still running. */
	const ACTIVE = [ 'pending', 'processing' ];

	/** Register the commands. */
	public static function register() {
		// The commands call the plugin's abilities in this process. They work even when
		// "AI agent access" is off, because only this `wp rsl-ie` process sees them: other
		// WP-CLI commands, such as an MCP server, still follow the setting.
		$runner = WP_CLI::get_runner();
		if ( isset( $runner->arguments[0] ) && 'rsl-ie' === $runner->arguments[0] ) {
			add_filter(
				'pre_option_rsl_ie_abilities_enabled',
				static function () {
					return '1';
				}
			);
		}
		WP_CLI::add_command( 'rsl-ie', Main_Command::class );
		WP_CLI::add_command( 'rsl-ie job', Job_Command::class );
		WP_CLI::add_command( 'rsl-ie schedule', Schedule_Command::class );
		WP_CLI::add_command( 'rsl-ie trigger', Trigger_Command::class );
	}

	/** Stop unless the current user may manage the plugin. */
	public static function require_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Run this command as an administrator, for example: wp rsl-ie ... --user=admin' );
		}
	}

	/**
	 * Find an ability by its full name or its short name (rsl-ie/ is tried first, then rsl-ie-pro/).
	 *
	 * @param string $name Ability name.
	 * @return \WP_Ability|null
	 */
	public static function find_ability( $name ) {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			WP_CLI::error( 'The WordPress Abilities API is not available on this site.' );
		}
		$name = trim( (string) $name );
		if ( false !== strpos( $name, '/' ) ) {
			return ( 0 === strpos( $name, 'rsl-ie/' ) || 0 === strpos( $name, 'rsl-ie-pro/' ) ) && self::has_ability( $name ) ? wp_get_ability( $name ) : null;
		}
		foreach ( [ 'rsl-ie/', 'rsl-ie-pro/' ] as $prefix ) {
			$ability = self::has_ability( $prefix . $name ) ? wp_get_ability( $prefix . $name ) : null;
			if ( $ability ) {
				return $ability;
			}
		}
		return null;
	}

	/**
	 * Whether an ability is registered (wp_get_ability() prints a notice for a missing one).
	 *
	 * @param string $name Full ability name.
	 * @return bool
	 */
	private static function has_ability( $name ) {
		return function_exists( 'wp_has_ability' ) ? wp_has_ability( $name ) : null !== wp_get_ability( $name );
	}

	/**
	 * Run an ability and stop with its message on error.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Input.
	 * @return mixed
	 */
	public static function call( $name, array $input = [] ) {
		$result = self::try_call( $name, $input );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		return $result;
	}

	/**
	 * Run an ability and return its result or WP_Error.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Input.
	 * @return mixed|\WP_Error
	 */
	public static function try_call( $name, array $input = [] ) {
		$ability = self::find_ability( $name );
		if ( ! $ability ) {
			return new \WP_Error( 'rsl_ie_cli_unknown_ability', sprintf( 'Unknown ability "%s". See: wp rsl-ie abilities', $name ) );
		}
		return $ability->execute( empty( $ability->get_input_schema() ) ? null : $input );
	}

	/**
	 * Whether an ability takes a property at the top level of its input (not in "options") for a type.
	 *
	 * @param string $ability_name Ability.
	 * @param string $type_key     Input key of the content type.
	 * @param string $type         Content type.
	 * @param string $property     Property.
	 * @return bool
	 */
	public static function takes_top_level( $ability_name, $type_key, $type, $property ) {
		$ability = self::find_ability( $ability_name );
		if ( ! $ability ) {
			return false;
		}
		$schema   = (array) $ability->get_input_schema();
		$branches = isset( $schema['oneOf'] ) && is_array( $schema['oneOf'] ) ? $schema['oneOf'] : [ $schema ];
		foreach ( $branches as $branch ) {
			$type_schema = $branch['properties'][ $type_key ] ?? [];
			$allowed     = (array) ( $type_schema['enum'] ?? ( isset( $type_schema['const'] ) ? [ $type_schema['const'] ] : [] ) );
			if ( in_array( $type, $allowed, true ) ) {
				$options = $branch['properties']['options']['properties'] ?? [];
				return isset( $branch['properties'][ $property ] ) && ! isset( $options[ $property ] );
			}
		}
		return false;
	}

	/**
	 * Option names the schema branch of a type accepts, or null when it accepts any.
	 *
	 * @param string $ability_name Ability name.
	 * @param string $type_key     Input key holding the type.
	 * @param string $type         Chosen type.
	 * @return array|null
	 */
	public static function known_options( $ability_name, $type_key, $type ) {
		$ability = self::find_ability( $ability_name );
		if ( ! $ability ) {
			return null;
		}
		$schema   = (array) $ability->get_input_schema();
		$branches = isset( $schema['oneOf'] ) && is_array( $schema['oneOf'] ) ? $schema['oneOf'] : [ $schema ];
		foreach ( $branches as $branch ) {
			$type_schema = $branch['properties'][ $type_key ] ?? [];
			$allowed     = (array) ( $type_schema['enum'] ?? ( isset( $type_schema['const'] ) ? [ $type_schema['const'] ] : [] ) );
			if ( in_array( $type, $allowed, true ) ) {
				$option_schema = $branch['properties']['options'] ?? [];
				return empty( $option_schema['properties'] ) ? null : array_keys( (array) $option_schema['properties'] );
			}
		}
		return null;
	}

	/**
	 * Stop with a clear message when the options do not fit the schema branch of the chosen type.
	 *
	 * The import/export abilities validate input against a oneOf list (one branch per content
	 * type). When an option is unknown for the chosen type, WordPress reports the error of the
	 * last branch ("import_type is not custom_post_types"), which names a different type.
	 *
	 * @param string $ability_name Ability name.
	 * @param string $type_key     Input key holding the type (import_type, export_type, content_type).
	 * @param string $type         Chosen type.
	 * @param array  $options      Options to send.
	 */
	public static function check_options( $ability_name, $type_key, $type, array $options ) {
		$ability = self::find_ability( $ability_name );
		if ( ! $ability || ! $options ) {
			return;
		}
		$schema   = (array) $ability->get_input_schema();
		$branches = isset( $schema['oneOf'] ) && is_array( $schema['oneOf'] ) ? $schema['oneOf'] : [ $schema ];
		foreach ( $branches as $branch ) {
			$type_schema = $branch['properties'][ $type_key ] ?? [];
			$allowed     = (array) ( $type_schema['enum'] ?? ( isset( $type_schema['const'] ) ? [ $type_schema['const'] ] : [] ) );
			if ( ! in_array( $type, $allowed, true ) ) {
				continue;
			}
			$option_schema = $branch['properties']['options'] ?? [];
			if ( empty( $option_schema['properties'] ) || ! array_key_exists( 'additionalProperties', $option_schema ) || false !== $option_schema['additionalProperties'] ) {
				return;
			}
			$known   = array_keys( (array) $option_schema['properties'] );
			$unknown = array_diff( array_keys( $options ), $known );
			if ( $unknown ) {
				WP_CLI::error(
					sprintf(
						'These options are not supported for "%1$s": %2$s. Supported options: %3$s.',
						$type,
						implode( ', ', $unknown ),
						implode( ', ', $known )
					)
				);
			}
			return;
		}
	}

	/**
	 * Stop with an error message and code.
	 *
	 * @param \WP_Error $error Error.
	 */
	public static function fail( \WP_Error $error ) {
		$message = $error->get_error_message();
		$data    = $error->get_error_data();
		if ( is_array( $data ) && ! empty( $data['details'] ) && is_array( $data['details'] ) ) {
			$message .= ' ' . wp_json_encode( $data['details'] );
		}
		WP_CLI::error( $message . ' [' . $error->get_error_code() . ']' );
	}

	/**
	 * Read JSON from a string, from @file or from - (STDIN).
	 *
	 * @param string $value Raw value.
	 * @param string $what  Name for messages.
	 * @return array
	 */
	public static function json_arg( $value, $what ) {
		$value = (string) $value;
		if ( '-' === $value ) {
			$value = (string) stream_get_contents( STDIN );
		} elseif ( 0 === strpos( $value, '@' ) ) {
			$path = substr( $value, 1 );
			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				WP_CLI::error( sprintf( 'Cannot read the %s file: %s', $what, $path ) );
			}
			$value = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local file named by the operator.
		}
		$decoded = json_decode( $value, true );
		if ( ! is_array( $decoded ) ) {
			WP_CLI::error( sprintf( 'The %s is not valid JSON (an object or a list).', $what ) );
		}
		return $decoded;
	}

	/**
	 * Upload a local file through the same private upload flow the browser and agents use.
	 *
	 * @param string $path   Local file path.
	 * @param array  $parser Parser options (delimiter, has_header, encoding).
	 * @return array upload-complete result.
	 */
	public static function upload( $path, array $parser = [] ) {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			WP_CLI::error( 'Cannot read the file: ' . $path );
		}
		$size = (int) filesize( $path );
		if ( $size < 1 ) {
			WP_CLI::error( 'The file is empty: ' . $path );
		}
		$chunk = 1024 * 1024;
		$total = (int) ceil( $size / $chunk );
		$file  = self::call(
			'rsl-ie/upload-create',
			[
				'file_name'    => basename( $path ),
				'file_size'    => $size,
				'total_chunks' => $total,
			]
		);
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local file named by the operator.
		if ( ! $handle ) {
			WP_CLI::error( 'Cannot open the file: ' . $path );
		}
		try {
			for ( $index = 0; $index < $total; $index++ ) {
				$bytes = fread( $handle, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local file named by the operator.
				$sent  = self::try_call(
					'rsl-ie/upload-chunk',
					[
						'file_id'     => $file['file_id'],
						'index'       => $index,
						'data_base64' => base64_encode( (string) $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Chunk transport format.
					]
				);
				if ( is_wp_error( $sent ) ) {
					self::try_call( 'rsl-ie/upload-abort', [ 'file_id' => $file['file_id'] ] );
					self::fail( $sent );
				}
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local file named by the operator.
		}
		$input = [ 'file_id' => $file['file_id'] ];
		if ( $parser ) {
			$input['parser_options'] = $parser;
		}
		return self::call( 'rsl-ie/upload-complete', $input );
	}

	/**
	 * Parser options from command flags.
	 *
	 * @param array $assoc Flags.
	 * @return array
	 */
	public static function parser_options( array $assoc ) {
		$parser = [];
		if ( isset( $assoc['delimiter'] ) ) {
			$parser['delimiter'] = 'tab' === $assoc['delimiter'] ? "\t" : (string) $assoc['delimiter'];
		}
		if ( isset( $assoc['encoding'] ) ) {
			$parser['encoding'] = (string) $assoc['encoding'];
		}
		// Excel: sheet name or 1-based number (default: the first sheet with data).
		if ( isset( $assoc['sheet'] ) ) {
			$parser['sheet'] = (string) $assoc['sheet'];
		}
		// WP-CLI turns --no-header into header=false (the old [--no-header] synopsis rejected it).
		if ( isset( $assoc['no-header'] ) || ( array_key_exists( 'header', $assoc ) && ! \WP_CLI\Utils\get_flag_value( $assoc, 'header', true ) ) ) {
			$parser['has_header'] = false;
		}
		return $parser;
	}

	/**
	 * Run a job's batches in this process until it stops (no WP-Cron needed).
	 *
	 * @param int  $job_id  Job ID.
	 * @param int  $timeout Seconds, 0 = no limit.
	 * @param bool $quiet   No progress output.
	 * @return object|null Final job row, or null on timeout.
	 */
	public static function wait( $job_id, $timeout = 0, $quiet = false ) {
		$job_id  = (int) $job_id;
		$started = time();
		$user    = get_current_user_id();
		$last    = '';
		$idle    = 0;
		while ( true ) {
			$job = rsl_ie()->Model->job->find( $job_id );
			if ( ! $job ) {
				WP_CLI::error( sprintf( 'Job %d not found.', $job_id ) );
			}
			if ( ! in_array( $job->status, self::ACTIVE, true ) ) {
				wp_clear_scheduled_hook( 'rsl_ie_run_job', [ $job_id ] );
				return $job;
			}
			if ( $timeout > 0 && time() - $started >= $timeout ) {
				return null;
			}
			// Jobs run as their stored owner, the same way WP-Cron runs them.
			wp_set_current_user( 0 );
			try {
				\RockStarLab\ImportExport\Service\Job_Runner::run( $job_id, true );
			} finally {
				wp_set_current_user( $user );
			}
			$now   = rsl_ie()->Model->job->find( $job_id );
			$state = $now ? $now->status . ':' . (int) $now->processed_items . ':' . (string) $now->updated_at : '';
			if ( $state === $last ) {
				// Another process holds the job, or this job type runs elsewhere: wait a moment.
				++$idle;
				sleep( min( 5, $idle ) );
			} else {
				$idle = 0;
				if ( ! $quiet && $now && in_array( $now->status, self::ACTIVE, true ) ) {
					WP_CLI::log( sprintf( 'Job %d: %s, %d of %d', $job_id, $now->status, (int) $now->processed_items, (int) $now->total_items ) );
				}
			}
			$last = $state;
		}
	}

	/**
	 * Wait for a job if asked, then print its result and exit.
	 *
	 * @param int   $job_id Job ID.
	 * @param array $assoc  Flags: wait, timeout, format, porcelain.
	 * @param array $extra  Callback to add fields once finished: fn( array $result ): array.
	 */
	public static function wait_and_finish( $job_id, array $assoc, $extra = null ) {
		$format = $assoc['format'] ?? 'table';
		if ( ! empty( $assoc['porcelain'] ) && ( isset( $assoc['wait'] ) && ! $assoc['wait'] ) ) {
			WP_CLI::line( (string) $job_id );
			WP_CLI::halt( 0 );
		}
		if ( isset( $assoc['wait'] ) && ! $assoc['wait'] ) {
			if ( 'table' === $format ) {
				WP_CLI::success( sprintf( 'Job %d queued. WP-Cron will run it; check it with: wp rsl-ie job get %d', $job_id, $job_id ) );
				WP_CLI::halt( 0 );
			}
			WP_CLI::print_value( self::result( $job_id ), [ 'format' => $format ] );
			WP_CLI::halt( 0 );
		}
		$job = self::wait( $job_id, (int) ( $assoc['timeout'] ?? 0 ), 'table' !== $format || ! empty( $assoc['porcelain'] ) );
		if ( ! $job ) {
			WP_CLI::warning( sprintf( 'Job %d is still running after %d seconds. It continues with WP-Cron; check it with: wp rsl-ie job get %d', $job_id, (int) $assoc['timeout'], $job_id ) );
			WP_CLI::halt( 3 );
		}
		$result = self::result( $job_id );
		$more   = is_callable( $extra ) ? (array) call_user_func( $extra, $result ) : [];
		if ( ! empty( $assoc['porcelain'] ) ) {
			WP_CLI::line( (string) ( $more['file'] ?? $job_id ) );
			self::exit_for( $result );
		}
		self::finish( $result, $format, $more );
	}

	/**
	 * Job summary through the job-get-result ability.
	 *
	 * @param int $job_id Job ID.
	 * @return array
	 */
	public static function result( $job_id ) {
		$job = rsl_ie()->Model->job->find( (int) $job_id );
		if ( $job && \RockStarLab\ImportExport\Service\Sync_Job_Service::supports( $job ) ) {
			return self::sync_result( (int) $job_id );
		}
		return self::call(
			'rsl-ie/job-get-result',
			[
				'job_id' => (int) $job_id,
				'limit'  => 20,
			]
		);
	}

	/**
	 * Content Sync job summary (push, pull, comments, media) in the same shape as job-get-result.
	 *
	 * @param int $job_id Sync job ID.
	 * @return array
	 */
	public static function sync_result( $job_id ) {
		$status = self::call( 'rsl-ie/sync-job-status', [ 'job_id' => (int) $job_id ] );
		$result = is_array( $status['result'] ?? null ) ? $status['result'] : [];
		$counts = is_array( $result['result'] ?? null ) ? $result['result'] : $result;
		$errors = [];
		foreach ( (array) ( $counts['items'] ?? [] ) as $item ) {
			if ( is_array( $item ) && 'failed' === ( $item['status'] ?? '' ) ) {
				$errors[] = [
					'row'     => $item['source_id'] ?? '?',
					'field'   => '',
					'message' => (string) ( $item['error_code'] ?? 'failed' ),
				];
			}
		}
		if ( ! empty( $status['error_code'] ) && ! $errors ) {
			$errors[] = [
				'row'     => '-',
				'field'   => '',
				'message' => (string) $status['error_code'],
			];
		}
		return [
			'job_id'       => (int) $status['job_id'],
			'operation'    => (string) ( $status['operation'] ?? '' ),
			'status'       => (string) ( $status['status'] ?? '' ),
			'total'        => (int) ( $status['total'] ?? 0 ),
			'processed'    => (int) ( $status['processed'] ?? 0 ),
			'success'      => (int) ( $counts['created'] ?? 0 ) + (int) ( $counts['updated'] ?? 0 ),
			'failed'       => (int) ( $counts['failed'] ?? 0 ),
			'skipped'      => (int) ( $counts['skipped'] ?? 0 ),
			'errors'       => $errors,
			'errors_total' => count( $errors ),
		];
	}

	/**
	 * Print a job result and exit with the CI-friendly code.
	 *
	 * @param array  $result Job result.
	 * @param string $format table|json|yaml.
	 * @param array  $extra  Extra fields (file path).
	 */
	public static function finish( array $result, $format, array $extra = [] ) {
		$row    = array_intersect_key( $result, array_flip( [ 'job_id', 'operation', 'content_type', 'job_name', 'status', 'total', 'processed', 'success', 'failed', 'skipped', 'remote_upload', 'destinations' ] ) ) + $extra;
		if ( ! empty( $result['media_errors'] ) ) {
			$row['media_errors'] = (int) $result['media_errors'];
		}
		$warnings = self::job_warnings( $result );
		// An image that did not download is already reported once with its row: drop the job log copy of it.
		$media_urls = array_filter( array_map( 'strval', wp_list_pluck( (array) ( $result['media_warnings'] ?? [] ), 'url' ) ) );
		if ( $media_urls ) {
			$warnings = array_values(
				array_filter(
					$warnings,
					static function ( $message ) use ( $media_urls ) {
						foreach ( $media_urls as $url ) {
							if ( false !== strpos( $message, $url ) ) {
								return false;
							}
						}
						return true;
					}
				)
			);
		}
		$reason   = self::failure_reason( $result );
		if ( '' !== $reason ) {
			// A job that failed before any row (bad filter, missing form...) has no row errors: say why.
			$row['error'] = $reason;
		}
		if ( 'table' === $format ) {
			foreach ( $row as $key => $value ) {
				WP_CLI::log( str_pad( $key . ':', 14 ) . ( is_scalar( $value ) ? $value : wp_json_encode( $value ) ) );
			}
			foreach ( array_slice( (array) ( $result['errors'] ?? [] ), 0, 10 ) as $error ) {
				WP_CLI::warning( sprintf( 'Row %s%s: %s', $error['row'] ?? '?', ! empty( $error['field'] ) ? ' (' . $error['field'] . ')' : '', $error['message'] ?? '' ) );
			}
			// A row can import while its image does not: say so, with the reason WordPress gave.
			foreach ( array_slice( (array) ( $result['media_warnings'] ?? [] ), 0, 10 ) as $media ) {
				WP_CLI::warning( sprintf( 'Row %s, image %s: %s', $media['row'] ?? '?', $media['url'] ?? '', $media['message'] ?? '' ) );
			}
			// Notes from the job log: rows that imported with a value left out (unknown tax class, author...).
			foreach ( array_slice( $warnings, 0, 10 ) as $message ) {
				WP_CLI::warning( $message );
			}
			if ( count( $warnings ) > 10 ) {
				WP_CLI::log( sprintf( '%d warnings in total. See the Jobs Log, job %d.', count( $warnings ), (int) $result['job_id'] ) );
			}
			if ( (int) ( $result['errors_total'] ?? 0 ) > 10 ) {
				WP_CLI::log( sprintf( '%d failed rows in total. See: wp rsl-ie job errors %d', (int) $result['errors_total'], (int) $result['job_id'] ) );
			}
		} else {
			$row['errors'] = $result['errors'] ?? [];
			if ( ! empty( $result['media_warnings'] ) ) {
				$row['media_warnings'] = $result['media_warnings'];
			}
			if ( $warnings ) {
				$row['warnings'] = $warnings;
			}
			WP_CLI::print_value( $row, [ 'format' => $format ] );
		}
		self::exit_for( $result );
	}

	/**
	 * Warning events of a finished import job (at most 100), oldest first.
	 *
	 * @param array $result Job result.
	 * @return string[]
	 */
	private static function job_warnings( array $result ) {
		if ( empty( $result['job_id'] ) || 'import' !== ( $result['operation'] ?? '' ) ) {
			return [];
		}
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT message FROM {$wpdb->prefix}rsl_ie_job_logs WHERE job_id = %d AND level = 'warning' ORDER BY id ASC LIMIT 100", (int) $result['job_id'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- This job's own log.
	}

	/**
	 * Last error event of a failed job that reports no row errors.
	 *
	 * @param array $result Job result.
	 * @return string
	 */
	private static function failure_reason( array $result ) {
		if ( 'failed' !== ( $result['status'] ?? '' ) || ! empty( $result['errors'] ) || empty( $result['job_id'] ) ) {
			return '';
		}
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT message FROM {$wpdb->prefix}rsl_ie_job_logs WHERE job_id = %d AND level = 'error' ORDER BY id DESC LIMIT 1", (int) $result['job_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One row of this job's own log.
	}

	/**
	 * Exit 1 when the job failed or was cancelled, 2 when rows failed, otherwise 0.
	 *
	 * @param array $result Job result.
	 */
	public static function exit_for( array $result ) {
		$status = $result['status'] ?? '';
		if ( in_array( $status, [ 'failed', 'cancelled' ], true ) ) {
			WP_CLI::halt( 1 );
		}
		if ( (int) ( $result['failed'] ?? 0 ) > 0 || 'failed' === ( $result['remote_upload']['status'] ?? '' ) ) {
			// An export whose FTP/SFTP upload failed is not a success either.
			WP_CLI::halt( self::EXIT_ROWS_FAILED );
		}
		WP_CLI::halt( 0 );
	}

	/**
	 * Request ID for one CLI call (abilities use it to ignore accidental repeats).
	 *
	 * @param string $what Operation.
	 * @return string
	 */
	public static function request_id( $what ) {
		return 'cli-' . $what . '-' . gmdate( 'YmdHis' ) . '-' . wp_generate_password( 8, false, false );
	}

	/**
	 * Resolve a content type to the ability namespace and the type name the abilities expect.
	 * Short WooCommerce names (product, order...) map to the PRO woo_* types.
	 *
	 * @param string $type   Type from the command line.
	 * @param bool   $export Export (true) or import (false).
	 * @return array [ namespace prefix, type ]
	 */
	public static function resolve_type( $type, $export ) {
		$type  = strtolower( trim( (string) $type ) );
		$free  = $export ? [ 'post', 'page', 'comment', 'media', 'urls', 'links', 'form_entries' ] : [ 'post', 'page', 'comment', 'media' ];
		$alias = [
			'product'   => 'woo_product',
			'order'     => 'woo_order',
			'coupon'    => 'woo_coupon',
			'customer'  => 'woo_customer',
			'shipping-zone' => 'woo_shipping_zone',
			'shipping_zone' => 'woo_shipping_zone',
			'tax-rate'      => 'woo_tax_rate',
			'tax_rate'      => 'woo_tax_rate',
			'review'    => 'woo_review',
			'refund'    => 'woo_refund',
			'attribute' => 'woo_attribute',
			'cpt'       => 'custom_post_types',
			'users'     => 'user',
			'menus'     => 'menu',
		];
		if ( in_array( $type, $free, true ) ) {
			return [ 'rsl-ie/', $type ];
		}
		$type = $alias[ $type ] ?? $type;
		if ( ! self::find_ability( 'rsl-ie-pro/' . ( $export ? 'export-start' : 'import-start' ) ) ) {
			if ( \RockStarLab\ImportExport\Helper\Pro_Addon::is_pro_active() ) {
				WP_CLI::error( sprintf( 'PRO Addon is installed but the license is not activated, so "%s" is not available. Activate your license.', $type ) );
			}
			WP_CLI::error( sprintf( '"%s" needs the PRO plugin. The free plugin handles: %s.', $type, implode( ', ', $free ) ) );
		}
		// Check the type against the PRO ability before anything is uploaded or started: the schema error
		// of a oneOf list names a different type than the one that was typed.
		$ability = self::find_ability( 'rsl-ie-pro/' . ( $export ? 'export-start' : 'import-start' ) );
		$known   = \RockStarLab\ImportExport\Abilities\Ability_Registry::branch_values( (array) $ability->get_input_schema(), $export ? 'export_type' : 'import_type' );
		if ( $known && ! in_array( $type, $known, true ) ) {
			WP_CLI::error( sprintf( 'Unknown type "%1$s". Supported types: %2$s.', $type, implode( ', ', array_merge( $free, $known ) ) ) );
		}
		return [ 'rsl-ie-pro/', $type ];
	}

	/**
	 * Stop when a content type needs a target that was not given (--post-type, --taxonomy, --table).
	 *
	 * @param string $type    Resolved type.
	 * @param array  $options Options with the target keys already merged in.
	 * @param bool   $export  Export (true) or import (false).
	 */
	public static function require_target( $type, array $options, $export ) {
		$need = [
			'custom_post_types' => [ 'post_type', '--post-type' ],
			'database_table'    => [ 'table_name', '--table' ],
		];
		if ( $export ) {
			$need['taxonomy'] = [ 'taxonomy', '--taxonomy' ];
		}
		if ( isset( $need[ $type ] ) && '' === trim( (string) ( $options[ $need[ $type ][0] ] ?? '' ) ) ) {
			WP_CLI::error( sprintf( '%1$s is required for %2$s %3$s.', $need[ $type ][1], str_replace( 'custom_post_types', 'custom post type', str_replace( '_', ' ', $type ) ), $export ? 'export' : 'import' ) );
		}
	}

	/**
	 * Stop when --fields names columns the content type does not have.
	 *
	 * Uses the field list of get-content-schema. Custom field, taxonomy and ACF columns (meta_*, taxonomy_*)
	 * are not listed in full there, so names with those prefixes are accepted as they are.
	 *
	 * @param string $ns     Ability namespace.
	 * @param string $type   Resolved type.
	 * @param array  $fields Requested fields.
	 * @param array  $options Options with the target (post_type, taxonomy, table_name).
	 */
	public static function check_fields( $ns, $type, array $fields, array $options = [] ) {
		$unknown = \RockStarLab\ImportExport\Service\Export_Field_Check::unknown( $ns, $type, $fields, $options );
		if ( $unknown && 'form_entries' === $type ) {
			WP_CLI::error( sprintf( 'Unknown fields for this form: %1$s. See its columns with: wp rsl-ie ability form-entry-fields \'{"form_source":"%2$s","form_id":%3$d}\'', implode( ', ', $unknown ), (string) ( $options['form_source'] ?? '' ), (int) ( $options['form_id'] ?? 0 ) ) );
		}
		if ( $unknown ) {
			WP_CLI::error( sprintf( 'Unknown fields for "%1$s": %2$s. See the valid fields with: wp rsl-ie ability %3$sget-content-schema \'{"content_type":"%1$s"}\'', $type, implode( ', ', $unknown ), $ns ) );
		}
	}

	/**
	 * --type=<post type name> (portfolio, event...) means --type=custom_post_types --post-type=<name>.
	 *
	 * @param array $assoc Flags.
	 * @return array
	 */
	public static function post_type_shortcut( array $assoc ) {
		$type = strtolower( trim( (string) ( $assoc['type'] ?? '' ) ) );
		$own  = [ 'post', 'page', 'attachment', 'product', 'product_variation', 'shop_order', 'shop_order_refund', 'shop_coupon', 'nav_menu_item', 'revision' ];
		if ( '' !== $type && ! isset( $assoc['post-type'] ) && ! in_array( $type, $own, true ) && post_type_exists( $type ) && get_post_type_object( $type )->show_ui ) {
			$assoc['type']      = 'custom_post_types';
			$assoc['post-type'] = $type;
		}
		return $assoc;
	}

	/**
	 * Add --post-type, --taxonomy and --table to the options.
	 *
	 * @param array $options Options.
	 * @param array $assoc   Flags.
	 * @return array
	 */
	public static function target_options( array $options, array $assoc ) {
		$keys = [
			'post-type' => 'post_type',
			'taxonomy'  => 'taxonomy',
			'table'     => 'table_name',
		];
		foreach ( $keys as $flag => $key ) {
			if ( isset( $assoc[ $flag ] ) ) {
				$options[ $key ] = (string) $assoc[ $flag ];
			}
		}
		return $options;
	}

	/**
	 * Comma list argument to array.
	 *
	 * @param string $value Value.
	 * @return array
	 */
	public static function csv_list( $value ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ), 'strlen' ) );
	}

	/**
	 * Rows for a table: keep the given columns, encode nested values.
	 *
	 * @param array $rows   Rows.
	 * @param array $fields Columns.
	 * @return array
	 */
	public static function rows( array $rows, array $fields ) {
		$out = [];
		foreach ( $rows as $row ) {
			$line = [];
			foreach ( $fields as $field ) {
				$value = $row[ $field ] ?? '';
				if ( is_bool( $value ) ) {
					$value = $value ? 'yes' : 'no';
				}
				$line[ $field ] = is_scalar( $value ) || null === $value ? $value : wp_json_encode( $value );
			}
			$out[] = $line;
		}
		return $out;
	}
}
