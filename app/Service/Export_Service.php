<?php
/**
 * Shared export application service for HTTP, abilities and cron.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Abilities\Access_Policy;
use RockStarLab\ImportExport\Abilities\Execution_Context;
use RockStarLab\ImportExport\Helper\Relative_Date;
use RockStarLab\ImportExport\Model\Export\Exporter_Factory;
use RockStarLab\ImportExport\Model\Format\Format_Factory;

defined( 'ABSPATH' ) || exit;

/**
 * Uses one query contract and persisted initiating identity for every batch.
 */
class Export_Service {

	/**
	 * Why private storage could not be used in this batch, if that stopped it.
	 *
	 * @var \WP_Error|null
	 */
	private $storage_error = null;

	/**
	 * Count using the same normalized selection as preview and execution.
	 *
	 * @param array $input Export request.
	 * @return array|\WP_Error
	 */
	public function count( array $input ) {
		$request = Export_Request::normalize( $input );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		$options = Relative_Date::resolve_filters( $request['options'] );
		if ( is_wp_error( $options ) ) {
			return $options;
		}
		$count = Exporter_Factory::get_count( $request['export_type'], $options );
		return is_wp_error( $count ) ? $count : [ 'count' => (int) $count ];
	}

	/**
	 * Preview processed fields/functions, never a separate unfiltered query.
	 *
	 * @param array $input Export request.
	 * @return array|\WP_Error
	 */
	public function preview( array $input ) {
		$request = Export_Request::normalize( $input );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		$exporter = Exporter_Factory::get_exporter( $request['export_type'] );
		if ( is_wp_error( $exporter ) ) {
			return $exporter;
		}
		$options = Relative_Date::resolve_filters( $request['options'] );
		if ( is_wp_error( $options ) ) {
			return $options;
		}
		$result = $exporter->export(
			array_merge(
				$options,
				[
					'limit'  => 10,
					'offset' => 0,
				]
			)
		);
		return is_wp_error( $result ) ? $result : [
			// One order or product can give several rows (items, variations); the preview shows ten rows.
			'preview' => array_slice( array_values( (array) $result['data'] ), 0, 10 ),
			'fields'  => $exporter->get_available_fields(),
		];
	}

	/**
	 * Persist only normalized query parameters and server-owned identity.
	 *
	 * @param array $input Export request.
	 * @param int   $migration_parent_id Internal parent, never read from request data.
	 * @return array|\WP_Error
	 */
	public function start( array $input, $migration_parent_id = 0 ) {
		if ( $migration_parent_id && ! Migration_Service::running( $migration_parent_id ) ) {
			return new \WP_Error( 'rsl_ie_migration_parent_required', __( 'Run the parent migration.', 'import-export-by-rockstarlab' ), [ 'status' => 409 ] ); }
		$request = Export_Request::normalize( $input );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		$name = $request['options']['custom_export_file_name'] ?? '';
		if ( ! is_string( $name ) || '' === trim( $name ) ) {
			return new \WP_Error( 'rsl_ie_export_filename_required', __( 'Custom export file name is required.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$context = Execution_Context::capture();
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$request['execution_context'] = $context->to_storage();
		if ( $migration_parent_id ) {
			$request['migration_parent_id'] = (int) $migration_parent_id; }
		$result = Job_Service::enqueue(
			[
				'type'        => 'export',
				'status'      => 'pending',
				'user_id'     => get_current_user_id(),
				'data_type'   => $request['export_type'],
				'file_format' => $request['format'],
				'parameters'  => wp_json_encode( $request ),
			],
			$input['request_id'] ?? ''
		);
		return $result;
	}

	/**
	 * Authenticated transport entry point.
	 *
	 * @param int $job_id Job ID.
	 * @return array|\WP_Error
	 */
	public function process_batch( $job_id ) {
		$permission = Access_Policy::check_management();
		return is_wp_error( $permission ) ? $permission : $this->process_background_batch( $job_id );
	}

	/**
	 * Trusted worker entry point; never register directly as a public ability.
	 *
	 * @param int $job_id Job ID from the current site's jobs table.
	 * @return array|\WP_Error
	 */
	public function process_background_batch( $job_id ) {
		$model = rsl_ie()->Model->job;
		$job   = $model->find( (int) $job_id );
		if ( ! $job || 'export' !== $job->type ) {
			return new \WP_Error( 'rsl_ie_export_not_found', __( 'Export job not found.', 'import-export-by-rockstarlab' ), [ 'status' => 404 ] );
		}
		$parent = json_decode( $job->parameters, true )['migration_parent_id'] ?? 0;
		if ( $parent && ! Migration_Service::running( $parent ) ) {
			return new \WP_Error( 'rsl_ie_migration_parent_required', __( 'Run the parent migration.', 'import-export-by-rockstarlab' ), [ 'status' => 409 ] ); }
		$lock = Job_Lock::acquire( $job->id );
		if ( is_wp_error( $lock ) ) {
			return $this->fail( $job->id, $lock );
		}
		if ( false === $lock ) {
			return array_merge( $this->snapshot( $job ), [ 'locked' => true ] );
		}
		try {
			$job = $model->find( $job->id );
			if ( ! $job ) {
				return new \WP_Error( 'rsl_ie_export_not_found', __( 'Export job not found.', 'import-export-by-rockstarlab' ) );
			}
			if ( ! in_array( $job->status, [ 'pending', 'processing' ], true ) ) {
				return $this->snapshot( $job );
			}
			$parameters = json_decode( (string) $job->parameters, true );
			if ( ! is_array( $parameters ) ) {
				return $this->fail( $job->id, new \WP_Error( 'rsl_ie_invalid_job', __( 'Invalid export job parameters.', 'import-export-by-rockstarlab' ) ) );
			}
			$stored = $parameters['execution_context'] ?? [
				'user_id' => (int) $job->user_id,
				'blog_id' => get_current_blog_id(),
			];
			if ( ! is_array( $stored ) || (int) ( $stored['user_id'] ?? 0 ) !== (int) $job->user_id || (int) ( $stored['blog_id'] ?? 0 ) !== get_current_blog_id() ) {
				return $this->fail( $job->id, new \WP_Error( 'rsl_ie_invalid_context', __( 'The job execution context is invalid.', 'import-export-by-rockstarlab' ) ) );
			}
			$context = Execution_Context::from_storage( $stored['user_id'], $stored['blog_id'] );
			$result  = is_wp_error( $context ) ? $context : $context->run(
				function () use ( $job, $parameters ) {
					return $this->run_batch( $job, $parameters );
				}
			);
			return is_wp_error( $result ) ? $this->fail( $job->id, $result ) : $result;
		} catch ( \Throwable $error ) {
			// Keep the cause in the server log; the job shows only the safe message.
			error_log( sprintf( 'Content Sync, Media Sync, Import, Export: export job %d stopped: %s in %s:%d', (int) $job->id, $error->getMessage(), wp_basename( $error->getFile() ), $error->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Diagnostic for an unexpected failure.
			if ( $this->storage_error instanceof \WP_Error && 'rsl_ie_private_storage' === $this->storage_error->get_error_code() ) {
				return $this->fail( $job->id, $this->storage_error );
			}
			return $this->fail( $job->id, new \WP_Error( 'rsl_ie_export_exception', __( 'Export stopped unexpectedly. Review the job before retrying.', 'import-export-by-rockstarlab' ) ) );
		} finally {
			Job_Lock::release( $lock );
		}
	}

	/**
	 * Execute one batch and checkpoint the exact committed spool length.
	 *
	 * @param object $job Job record.
	 * @param array  $parameters Stored query and spool position.
	 * @return array|\WP_Error
	 */
	private function run_batch( $job, array $parameters ) {
		$request = Export_Request::normalize( $parameters );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		$model  = rsl_ie()->Model->job;
		$job_id = (int) $job->id;
		if ( 'pending' === $job->status ) {
			global $wpdb;
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'processing', started_at = COALESCE(started_at, %s) WHERE id = %d AND status = 'pending'", $wpdb->prefix . 'rsl_ie_jobs', current_time( 'mysql' ), $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic lifecycle transition.
			if ( false === $changed ) {
				return $this->io_error();
			}
		}
		$offset   = (int) $job->processed_items;
		$exporter = Exporter_Factory::get_exporter( $request['export_type'], $job_id );
		if ( is_wp_error( $exporter ) ) {
			return $exporter;
		}
		// The job keeps "monday last week"; each run (and each schedule occurrence) counts from the time
		// its job was created, so every batch of one run gets the same dates even past midnight.
		$resolved = Relative_Date::resolve_filters( $request['options'], self::job_time( $job ) );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$options = array_merge(
			$resolved,
			[
				'limit'  => $request['options']['items_per_iteration'],
				'offset' => $offset,
			]
		);
		$fresh   = $model->find( $job_id );
		if ( ! $fresh || 'processing' !== $fresh->status ) {
			return $fresh ? $this->snapshot( $fresh ) : $this->io_error();
		}
		$result = $exporter->export( $options );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$data      = $result['data'];
		$stats     = $result['stats'];
		$processed = (int) ( $stats['processed'] ?? count( $data ) );
		$bytes     = $this->append_batch( $job_id, $data, $parameters['spool_bytes'] ?? null, $offset );
		if ( is_wp_error( $bytes ) ) {
			return $bytes;
		}
		$parameters['spool_bytes'] = $bytes;
		$cumulative                = $parameters['export_stats'] ?? [
			'exported' => 0,
			'failed'   => 0,
			'skipped'  => 0,
			'errors'   => [],
		];
		foreach ( [ 'exported', 'failed', 'skipped' ] as $key ) {
			$cumulative[ $key ] += (int) ( $stats[ $key ] ?? 0 );
		}
		foreach ( $stats['errors'] ?? [] as $error ) {
			$error['row']          += $offset;
			$cumulative['errors'][] = $error;
		}
		$parameters['export_stats'] = $cumulative;
		$new_offset                 = $offset + $processed;
		$total                      = max( (int) ( $stats['total'] ?? $job->total_items ), $new_offset );
		$saved                      = $model->update(
			$job_id,
			[
				'parameters'      => wp_json_encode( $parameters ),
				'result'          => wp_json_encode( $cumulative ),
				'processed_items' => $new_offset,
				'total_items'     => $total,
				'success_items'   => $cumulative['exported'],
				'failed_items'    => $cumulative['failed'],
				'progress'        => $total > 0 ? min( 99, round( $new_offset / $total * 100 ) ) : 0,
			]
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$fresh = $model->find( $job_id );
		if ( $fresh && 'processing' === $fresh->status && ( $new_offset >= $total || 0 === $processed ) ) {
			// Entitlement and current object selection may change during exporter hooks.
			$request = Export_Request::normalize( $parameters );
			if ( is_wp_error( $request ) ) {
				return $request;
			}
			// CSV, JSON and XML with a custom structure (PRO) are written row by row from the spool;
			// plain XML and spreadsheets still need every row at once.
			$streamed = in_array( $request['format'], [ 'csv', 'json' ], true ) || ( 'xml' === $request['format'] && ( ! empty( $request['options']['xml_structure'] ) || ! empty( $request['options']['xml_structure_name'] ) ) );
			$all_data = $streamed && $bytes > 0 ? $this->spool_rows( $job_id, $bytes ) : $this->read_spool( $job_id, $bytes );
			if ( is_wp_error( $all_data ) ) {
				return $all_data;
			}
			$finished = $this->finalize( $job_id, $request, $all_data );
			if ( is_wp_error( $finished ) ) {
				return $finished;
			}
		}
		$fresh = $model->find( $job_id );
		return $fresh ? $this->snapshot( $fresh ) : $this->io_error();
	}

	/**
	 * Append a batch after truncating any uncommitted tail from an interrupted run.
	 *
	 * @param int      $job_id Job ID.
	 * @param array    $rows Exported rows.
	 * @param int|null $committed Last persisted byte length, null for legacy jobs.
	 * @param int      $offset Persisted source offset.
	 * @return int|\WP_Error
	 */
	private function append_batch( $job_id, array $rows, $committed, $offset ) {
		$path = $this->spool_path( $job_id );
		if ( ! wp_mkdir_p( dirname( $path ) ) || ( $offset > 0 && ! is_file( $path ) ) ) {
			return $this->io_error();
		}
		$handle = fopen( $path, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Random-access spool needs truncation to a committed byte offset.
		if ( ! $handle ) {
			return $this->io_error();
		}
		try {
			$size      = fstat( $handle )['size'];
			$committed = null === $committed ? ( $offset > 0 ? $size : 0 ) : (int) $committed;
			if ( $size < $committed || ! ftruncate( $handle, $committed ) || 0 !== fseek( $handle, $committed ) ) {
				return $this->io_error();
			}
			foreach ( $rows as $row ) {
				$json = wp_json_encode( $row );
				if ( false === $json ) {
					return $this->io_error();
				}
				$line = $json . "\n";
				if ( strlen( $line ) !== fwrite( $handle, $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- Detect partial spool writes.
					return $this->io_error();
				}
			}
			return fflush( $handle ) ? ftell( $handle ) : $this->io_error();
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Close the random-access spool.
		}
	}

	/**
	 * Read exactly the committed spool, failing on missing or malformed data.
	 *
	 * @param int $job_id Job ID.
	 * @param int $bytes Committed length.
	 * @return array|\WP_Error
	 */
	private function read_spool( $job_id, $bytes ) {
		$path = $this->spool_path( $job_id );
		// Read line by line: loading the whole spool as one string (and then a split copy of
		// it) needed three times the spool size and ran out of memory on large exports.
		if ( ! is_file( $path ) || filesize( $path ) !== (int) $bytes ) {
			return $this->io_error();
		}
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local generated spool, never a caller-supplied path.
		if ( ! $handle ) {
			return $this->io_error();
		}
		$data = [];
		try {
			while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
				$line = rtrim( $line, "\n" );
				if ( '' === $line ) {
					continue;
				}
				$row = json_decode( $line, true );
				if ( ! is_array( $row ) || JSON_ERROR_NONE !== json_last_error() ) {
					return $this->io_error();
				}
				$data[] = $row;
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Close the spool.
		}
		return $data;
	}

	/**
	 * Stream the committed spool one row at a time.
	 *
	 * @param int $job_id Job ID.
	 * @param int $bytes Committed length.
	 * @return \Generator|\WP_Error
	 * @throws \RuntimeException When a spooled row is malformed.
	 */
	private function spool_rows( $job_id, $bytes ) {
		$path = $this->spool_path( $job_id );
		if ( ! is_file( $path ) || filesize( $path ) !== (int) $bytes ) {
			return $this->io_error();
		}
		return ( static function () use ( $path ) {
			$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local generated spool.
			if ( ! $handle ) {
				throw new \RuntimeException( __( 'Export spool unreadable.', 'import-export-by-rockstarlab' ) );
			}
			try {
				while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
					$line = rtrim( $line, "\n" );
					if ( '' === $line ) {
						continue;
					}
					$row = json_decode( $line, true );
					if ( ! is_array( $row ) ) {
						throw new \RuntimeException( __( 'Export spool row is malformed.', 'import-export-by-rockstarlab' ) );
					}
					yield $row;
				}
			} finally {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Close the spool.
			}
		} )();
	}

	/**
	 * Keep existing spools readable; new spools use private storage.
	 *
	 * @param int $job_id Job ID.
	 * @return string
	 * @throws \RuntimeException When private storage is unavailable.
	 */
	private function spool_path( $job_id ) {
		$uploads = wp_upload_dir();
		$legacy  = $uploads['basedir'] . '/rsl-ie/temp/export-' . (int) $job_id . '.jsonl';
		if ( is_file( $legacy ) ) {
			return $legacy; }
		$info = File_Service::export_target( $job_id, 'spool.jsonl' );
		if ( is_wp_error( $info ) ) {
			// Kept so the job shows what to fix (a wrong RSL_IE_PRIVATE_DIR) instead of "stopped unexpectedly".
			$this->storage_error = $info;
			throw new \RuntimeException( __( 'Private export storage is unavailable.', 'import-export-by-rockstarlab' ) ); }
		return $info['path'];
	}

	/**
	 * Generate the final file and publish its path only after successful writes.
	 *
	 * @param int   $job_id Job ID.
	 * @param array $request Normalized request.
	 * @param array $data Exported rows.
	 * @return true|\WP_Error
	 */
	private function finalize( $job_id, array $request, $data ) {
		$format  = $request['format'];
		$options = $request['format_options'];
		$name    = $request['options']['custom_export_file_name'] ?? 'export-{job_id}';
		// Keep the words of the name: drop tags, turn path separators into dashes (a basename kept only
		// the text after the last slash, so "../evil <b>name</b>" became "b").
		$name    = wp_strip_all_tags( str_replace( '{job_id}', (string) $job_id, (string) $name ) );
		$name    = sanitize_file_name( str_replace( [ '/', '\\' ], '-', $name ) );
		$name    = trim( (string) $name, '.-_ ' );
		// Remove only a data-file extension the user typed ("prices.csv"); "report.v2" stays as it is.
		$name    = preg_replace( '/\.(csv|tsv|json|xml|xlsx|ods|zip|txt)$/i', '', $name );
		$name    = $name ? $name : 'export-' . $job_id;
		// Tab-separated files get .tsv, the extension Google Merchant Center and spreadsheet apps expect.
		$extension = ( 'csv' === $format && "\t" === ( $options['csv_delimiter'] ?? ',' ) ) ? 'tsv' : $format;
		// A Markdown export is a ZIP with one .md file per post.
		$extension = 'markdown' === $format ? 'zip' : $extension;
		$info      = File_Service::export_target( $job_id, $name . '.' . $extension );
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		if ( ! is_dir( $info['dir'] ) ) {
			return $this->io_error();
		}
		$keep = false;
		try {
			$formatter = Format_Factory::create( $format );
			if ( is_wp_error( $formatter ) ) {
				return $formatter;
			}
			$formatter_options = [];
			if ( 'csv' === $format || in_array( $format, [ 'xlsx', 'ods' ], true ) ) {
				// The header row is on unless it is turned off, as in the export screen (AI agents often omit the flag).
				$header_flag                  = 'csv' === $format ? 'csv_include_header' : 'spreadsheet_include_header';
				$include                      = ! array_key_exists( $header_flag, $options ) || ! empty( $options[ $header_flag ] );
				$formatter_options['headers'] = $include ? null : false;
				if ( $include && is_array( $data ) && ! $data ) {
					$fields = $request['options']['fields'] ?? [];
					$exporter = null;
					if ( ! $fields || in_array( '*', $fields, true ) ) {
						$exporter = Exporter_Factory::get_exporter( $request['export_type'] );
						// The exporter needs the request (a form export's columns depend on the form).
						if ( ! is_wp_error( $exporter ) && is_callable( [ $exporter, 'set_options' ] ) ) {
							$exporter->set_options( (array) ( $request['options'] ?? [] ) );
						}
						$fields = is_wp_error( $exporter ) ? [] : $exporter->get_default_fields();
					}
					// Same column titles as a file with rows (a form export titles its columns by label).
					if ( $exporter && ! is_wp_error( $exporter ) && is_callable( [ $exporter, 'header_labels' ] ) ) {
						$fields = $exporter->header_labels( $fields );
					}
					$formatter_options['headers'] = array_values( array_diff( (array) $fields, [ '*' ] ) );
				}
				if ( 'csv' === $format ) {
					$formatter_options['delimiter'] = $options['csv_delimiter'] ?? ',';
					// A byte order mark lets Excel recognise UTF-8 (accents, emojis) when it opens the file.
					$formatter_options['use_bom'] = ! empty( $options['csv_use_bom'] );
				}
			} elseif ( 'markdown' === $format ) {
				$formatter_options['flavor'] = 'jekyll' === ( $options['markdown_flavor'] ?? '' ) ? 'jekyll' : 'hugo';
			} else {
				$formatter_options['pretty_print'] = ! empty( $options[ $format . '_pretty_print' ] );
			}
			/**
			 * Change the options of the file writer, for example the RSS layout of a product feed template.
			 *
			 * @param array $formatter_options Options passed to the format's generate().
			 * @param array $request           Normalized export request.
			 */
			$formatter_options = (array) apply_filters( 'rsl_ie_export_formatter_options', $formatter_options, $request );
			if ( 'json' === $format ) {
				// Variations, attributes and product terms are nested arrays in a JSON file, not JSON text in a string.
				$data = is_array( $data ) ? array_map( [ \RockStarLab\ImportExport\Model\Format\JSON_Nested_Fields::class, 'expand' ], $data ) : ( static function () use ( $data ) {
					foreach ( $data as $row ) {
						yield \RockStarLab\ImportExport\Model\Format\JSON_Nested_Fields::expand( $row );
					}
				} )();
			}
			$headers           = self::column_headers( $request['options']['column_headers'] ?? [] );
			if ( $headers ) {
				$data = is_array( $data ) ? self::rename_columns( $data, $headers ) : ( static function () use ( $data, $headers ) {
					foreach ( $data as $row ) {
						yield self::rename_columns( [ $row ], $headers )[0];
					}
				} )();
				if ( is_array( $formatter_options['headers'] ?? null ) ) {
					$formatter_options['headers'] = array_map(
						static function ( $field ) use ( $headers ) {
							return $headers[ $field ] ?? $field;
						},
						$formatter_options['headers']
					);
				}
			}
			try {
				$result = $formatter->generate( $data, $info['path'], $formatter_options );
			} catch ( \RuntimeException $error ) {
				return $this->io_error();
			}
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( false === $result || ! is_file( $info['path'] ) ) {
				return $this->io_error();
			}
			/**
			 * Deliver the finished file to an add-on destination (PRO: HTTP POST to a web address)
			 * before the job is marked finished, so notifications see the outcome. A WP_Error marks
			 * the job failed with its message; the file stays available for download.
			 *
			 * @param true|\WP_Error $delivered Result so far.
			 * @param int            $job_id    Job.
			 * @param array          $request   Normalized request.
			 * @param string         $path      Finished file.
			 * @param callable       $rows      Returns the rows of the file again, one at a time, with the
			 *                                  column names of the file and nested values as arrays.
			 */
			$delivered = apply_filters( 'rsl_ie_export_deliver', true, $job_id, $request, $info['path'], $this->final_rows( $job_id, $request ) );
			$failed    = is_wp_error( $delivered );
			global $wpdb;
			$saved = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, progress = 100, file_path = %s, file_size = %d, completed_at = %s WHERE id = %d AND status = 'processing'", $wpdb->prefix . 'rsl_ie_jobs', $failed ? 'failed' : 'completed', $info['path'], filesize( $info['path'] ), current_time( 'mysql' ), $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Publish only if no concurrent pause/cancel occurred.
			if ( false === $saved ) {
				return $this->io_error();
			}
			$keep = 1 === $saved;
			if ( $keep && $failed ) {
				// The spool stays, so Retry builds the file again and sends it once more.
				$this->delivery_failed( $job_id, $delivered );
			} elseif ( $keep ) {
				wp_delete_file( $this->spool_path( $job_id ) );
			}
			if ( $keep ) {
				if ( ! empty( $request['options']['remote_destination'] ) ) {
					$this->upload_to_server( $job_id, (string) $request['options']['remote_destination'], $info['path'] );
				}
				if ( ! empty( $request['options']['public_feed'] ) ) {
					$this->publish_feed( $job_id, (string) $request['options']['public_feed'], $info['path'] );
				}
			}
			return true;
		} finally {
			if ( ! $keep && is_file( $info['path'] ) ) {
				wp_delete_file( $info['path'] );
			}
		}
	}

	/**
	 * Rows of a finished export, read again from the spool: the column names chosen for the file
	 * and nested values (variations, attributes, terms) as arrays, as in a JSON export.
	 *
	 * @param int   $job_id  Job.
	 * @param array $request Normalized request.
	 * @return callable Returns a new iterator on every call.
	 */
	private function final_rows( $job_id, array $request ) {
		$path    = $this->spool_path( $job_id );
		$headers = self::column_headers( $request['options']['column_headers'] ?? [] );
		return static function () use ( $path, $headers ) {
			if ( ! is_file( $path ) ) {
				return;
			}
			$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local generated spool.
			if ( ! $handle ) {
				return;
			}
			try {
				while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
					$row = json_decode( rtrim( $line, "\n" ), true );
					if ( ! is_array( $row ) ) {
						continue;
					}
					$row = \RockStarLab\ImportExport\Model\Format\JSON_Nested_Fields::expand( $row );
					yield $headers ? self::rename_columns( [ $row ], $headers )[0] : $row;
				}
			} finally {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Close the spool.
			}
		};
	}

	/**
	 * Note on a job that its file was made but an add-on destination did not get it.
	 *
	 * @param int       $job_id Job.
	 * @param \WP_Error $error  Why.
	 */
	private function delivery_failed( $job_id, \WP_Error $error ) {
		$job = rsl_ie()->Model->job->find( $job_id );
		if ( ! $job ) {
			return;
		}
		$result               = json_decode( (string) $job->result, true );
		$result               = is_array( $result ) ? $result : [];
		$result['error']      = $error->get_error_message();
		$result['error_code'] = $error->get_error_code();
		Job_Log::write( $job_id, 'error', $error->get_error_message() );
		rsl_ie()->Model->job->update( $job_id, [ 'result' => wp_json_encode( $result ) ] );
	}

	/**
	 * Copy a finished export to its fixed public address, uploads/rsl-ie-feeds/<name>.<ext>.
	 * The copy replaces the previous file in one step, so a reader never gets half a file.
	 *
	 * @param int    $job_id Job.
	 * @param string $name   Feed name (sanitized slug).
	 * @param string $path   Local export file.
	 */
	private function publish_feed( $job_id, $name, $path ) {
		$name = sanitize_title( $name );
		$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		$up   = wp_upload_dir();
		$dir  = trailingslashit( $up['basedir'] ) . 'rsl-ie-feeds';
		$ok   = '' !== $name && '' !== $ext && ! empty( $up['basedir'] ) && wp_mkdir_p( $dir );
		if ( $ok && ! is_file( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$target = $dir . '/' . $name . '.' . $ext;
		$tmp    = $target . '.' . wp_generate_password( 8, false ) . '.tmp';
		$ok     = $ok && copy( $path, $tmp ) && rename( $tmp, $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! $ok && is_file( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		$job = rsl_ie()->Model->job->find( $job_id );
		if ( ! $job ) {
			return;
		}
		$result = json_decode( (string) $job->result, true );
		$result = is_array( $result ) ? $result : [];
		if ( $ok ) {
			$result['public_feed'] = [ 'url' => trailingslashit( $up['baseurl'] ) . 'rsl-ie-feeds/' . $name . '.' . $ext, 'updated' => current_time( 'mysql' ) ];
		} else {
			/* translators: %s: feed file name. */
			$message          = sprintf( __( 'The export file was created, but it could not be published as the feed %s.', 'import-export-by-rockstarlab' ), $name . '.' . $ext );
			$result['errors'] = array_merge( [ [ 'row' => 0, 'field' => 'public_feed', 'code' => 'feed_not_published', 'message' => $message ] ], is_array( $result['errors'] ?? null ) ? $result['errors'] : [] );
			Job_Log::write( $job_id, 'error', $message );
		}
		rsl_ie()->Model->job->update( $job_id, [ 'result' => wp_json_encode( $result ) ] );
	}

	/**
	 * Upload a finished export to a saved FTP, FTPS or SFTP server and note the outcome on the job.
	 * The file stays available for download either way.
	 *
	 * @param int    $job_id Job.
	 * @param string $destination rsl-remote address of a folder (ending with /) or a file.
	 * @param string $path Local export file.
	 */
	private function upload_to_server( $job_id, $destination, $path ) {
		$sent = ( new Remote_File_Service() )->upload( $destination, $path, wp_basename( $path ) );
		$job  = rsl_ie()->Model->job->find( $job_id );
		if ( ! $job ) {
			return;
		}
		$server                  = Remote_File_Service::parse( $destination );
		$result                  = json_decode( (string) $job->result, true );
		$result                  = is_array( $result ) ? $result : [];
		$result['remote_upload'] = [
			'status' => is_wp_error( $sent ) ? 'failed' : 'uploaded',
			'server' => is_wp_error( $server ) ? '' : $server[0]['label'],
		] + ( is_wp_error( $sent ) ? [ 'error' => $sent->get_error_message() ] : $sent );
		if ( is_wp_error( $sent ) ) {
			// The file is ready to download, but the job did not do everything it was asked to:
			// report it like a failed row (Jobs Log, notifications "on errors", CLI exit code 2).
			/* translators: 1: server name, 2: error message. */
			$message            = sprintf( __( 'The export file was created, but the upload to %1$s failed: %2$s', 'import-export-by-rockstarlab' ), $result['remote_upload']['server'], $sent->get_error_message() );
			$result['errors']   = array_merge(
				[ [ 'row' => 0, 'field' => 'remote_upload', 'code' => $sent->get_error_code(), 'message' => $message ] ],
				is_array( $result['errors'] ?? null ) ? $result['errors'] : []
			);
			Job_Log::write( $job_id, 'error', $message );
		}
		rsl_ie()->Model->job->update( $job_id, [ 'result' => wp_json_encode( $result ) ] );
	}

	/**
	 * Return persisted progress with a stable response shape for the UI.
	 *
	 * @param object $job Job record.
	 * @return array
	 */
	/**
	 * Clean the column names chosen on the Fields step: field => name in the file.
	 *
	 * @param mixed $headers Requested names.
	 * @return array
	 */
	public static function column_headers( $headers ) {
		$clean = [];
		if ( ! is_array( $headers ) ) {
			return $clean;
		}
		foreach ( $headers as $field => $name ) {
			if ( ! is_string( $field ) || ! is_scalar( $name ) ) {
				continue;
			}
			$name = trim( wp_strip_all_tags( (string) $name ) );
			if ( '' !== $name && $name !== $field ) {
				$clean[ $field ] = $name;
			}
		}
		return $clean;
	}

	/**
	 * Rename row keys, keeping the column order.
	 *
	 * @param array $rows Exported rows.
	 * @param array $headers Field => column name.
	 * @return array
	 */
	public static function rename_columns( array $rows, array $headers ) {
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$renamed = [];
			foreach ( $row as $key => $value ) {
				$name = $headers[ $key ] ?? $key;
				// Two columns renamed to the same name would overwrite each other; keep the field name for the second one.
				$renamed[ array_key_exists( $name, $renamed ) ? $key : $name ] = $value;
			}
			$rows[ $i ] = $renamed;
		}
		return $rows;
	}

	/**
	 * When the job was created, in the site time zone (created_at is local time).
	 *
	 * @param object $job Job record.
	 * @return \DateTimeImmutable|null
	 */
	private static function job_time( $job ) {
		$created = isset( $job->created_at ) ? (string) $job->created_at : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $created ) ) {
			return null;
		}
		$time = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $created, wp_timezone() );
		return $time ? $time : null;
	}

	private function snapshot( $job ) {
		return [
			'completed' => ! in_array( $job->status, [ 'pending', 'processing' ], true ),
			'status'    => $job->status,
			'processed' => (int) $job->processed_items,
			'total'     => (int) $job->total_items,
			'progress'  => (float) $job->progress,
		];
	}

	/**
	 * Fail without overwriting a concurrent lifecycle change.
	 *
	 * @param int       $job_id Job ID.
	 * @param \WP_Error $error Failure.
	 * @return \WP_Error
	 */
	private function fail( $job_id, \WP_Error $error ) {
		$job = rsl_ie()->Model->job->find( $job_id );
		if ( $job && in_array( $job->status, [ 'pending', 'processing' ], true ) ) {
			$result               = json_decode( (string) $job->result, true );
			$result               = is_array( $result ) ? $result : [];
			$result['error']      = $error->get_error_message();
			$result['error_code'] = $error->get_error_code();
			Job_Log::write( $job_id, 'error', $error->get_error_message() );
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', result = %s, completed_at = %s WHERE id = %d AND status IN ('pending', 'processing')", $wpdb->prefix . 'rsl_ie_jobs', wp_json_encode( $result ), current_time( 'mysql' ), $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Conditional lifecycle update.
		}
		return $error;
	}

	/**
	 * Report I/O failure without leaking filesystem paths or database errors.
	 *
	 * @return \WP_Error
	 */
	private function io_error() {
		return new \WP_Error( 'rsl_ie_export_write_failed', __( 'Could not read or save export data. The job was stopped.', 'import-export-by-rockstarlab' ), [ 'status' => 500 ] );
	}
}
