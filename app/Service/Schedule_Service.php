<?php
/**
 * Shared schedule CRUD and source search.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Abilities\Access_Policy;
use RockStarLab\ImportExport\Abilities\Schedule_Catalog;
use RockStarLab\ImportExport\Helper\Job_Scheduler;
use RockStarLab\ImportExport\Model\Connected_Site;

defined( 'ABSPATH' ) || exit;

/** Transport-independent schedule management with serialized updates. */
class Schedule_Service {
	/**
	 * Validate and dispatch an operation.
	 *
	 * @param string $name Ability suffix.
	 * @param array  $input Closed input.
	 * @return mixed
	 */
	public function execute( $name, array $input = [] ) {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$definition = Schedule_Catalog::definitions()[ $name ] ?? null;
		if ( ! $definition ) {
			return $this->error( 'operation', 400 );
		}
		$valid = rest_validate_value_from_schema( $input, $definition['input'], 'input' );
		if ( is_wp_error( $valid ) ) {
			$valid->add_data( [ 'status' => 400 ] );
			return $valid;
		}
		if ( 'schedule-options' === $name ) {
			$recurrences = [];
			foreach ( [ 'hourly', 'twicedaily', 'daily', 'weekly' ] as $key ) {
				$interval = wp_get_schedules()[ $key ]['interval'] ?? 0;
				if ( $interval ) {
					$recurrences[] = [
						'value'    => $key,
						'interval' => (int) $interval,
					];
				}
			}
			// Calendar recurrences have no fixed interval (0): monthly repeats on the first run's day of
			// the month (the last day when a month is shorter), month_end on the last day of each month,
			// both at the first run's local time.
			foreach ( \RockStarLab\ImportExport\Helper\Job_Scheduler::CALENDAR as $key ) {
				$recurrences[] = [
					'value'    => $key,
					'interval' => 0,
				];
			}
			return [
				'timezone'    => wp_timezone_string(),
				'now'         => wp_date( 'Y-m-d\TH:i' ),
				'recurrences' => $recurrences,
			];
		}
		if ( 'schedule-list-source-jobs' === $name ) {
			return $this->sources( $input );
		}
		if ( 'schedule-list' === $name ) {
			global $wpdb;
			$limit = $input['per_page'] ?? 20;
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $wpdb->prefix . 'rsl_ie_job_schedules', $limit + 1, ( ( $input['page'] ?? 1 ) - 1 ) * $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Live schedule page.
			return [
				'schedules' => array_map( [ $this, 'snapshot' ], array_slice( $rows, 0, $limit ) ),
				'more'      => count( $rows ) > $limit,
			];
		}
		$id   = $input['schedule_id'] ?? 0;
		$lock = Job_Lock::acquire_resource( 'schedule', $id );
		if ( ! $lock || is_wp_error( $lock ) ) {
			return $this->error( 'busy', 409 );
		}
		try {
			$model = rsl_ie()->Model->job_schedule;
			$row   = $id ? $model->find( $id ) : null;
			if ( 'schedule-create' !== $name && ! $row ) {
				return $this->error( 'not_found', 404 );
			}
			if ( 'schedule-get' === $name ) {
				return $this->snapshot( $row );
			}
			if ( 'schedule-delete' === $name ) {
				$cleared = wp_clear_scheduled_hook( Job_Scheduler::CRON_HOOK, [ $id ], true );
				if ( is_wp_error( $cleared ) ) {
					return $cleared;
				}
				$deleted = $model->delete( $id );
				if ( false === $deleted || is_wp_error( $deleted ) ) {
					return $this->error( 'delete_failed', 500 );
				}
				delete_option( 'rsl_ie_schedule_meta_' . $id );
				return [
					'schedule_id' => $id,
					'deleted'     => true,
				];
			}
			return $this->save( $row, $input );
		} finally {
			Job_Lock::release( $lock );
		}
	}

	/**
	 * Persist a validated definition and its cron event.
	 *
	 * @param object|null $row Existing schedule.
	 * @param array       $input Validated fields.
	 * @return mixed
	 */
	private function save( $row, array $input ) {
		$id   = $row ? (int) $row->id : 0;
		$meta = $id ? get_option( 'rsl_ie_schedule_meta_' . $id, [] ) : [];
		$zone = $input['timezone'] ?? $meta['timezone'] ?? wp_timezone_string();
		try {
			$timezone = new \DateTimeZone( $zone );
		} catch ( \Exception $error ) {
			return $this->error( 'timezone', 400 );
		}
		$local = $input['start_at'] ?? ( $row ? wp_date( 'Y-m-d\TH:i', strtotime( $row->start_at_gmt . ' UTC' ), $timezone ) : '' );
		$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $local, $timezone );
		if ( ! $date || $date->format( 'Y-m-d\TH:i' ) !== $local ) {
			return $this->error( 'date', 400 );
		}
		$transitions     = $timezone->getTransitions( $date->getTimestamp() - DAY_IN_SECONDS, $date->getTimestamp() + DAY_IN_SECONDS );
		$previous_offset = null;
		foreach ( $transitions ? $transitions : [] as $transition ) {
			$wall = strtotime( $local . ' UTC' );
			if ( null !== $previous_offset && $transition['offset'] < $previous_offset && $wall >= $transition['ts'] + $transition['offset'] && $wall < $transition['ts'] + $previous_offset ) {
				return $this->error( 'ambiguous_time_use_utc', 400 );
			}
			$previous_offset = $transition['offset'];
		}
		$type       = $input['schedule_type'] ?? $row->schedule_type ?? 'once';
		$recurrence = 'once' === $type ? 'once' : ( $input['recurrence'] ?? $row->recurrence ?? 'daily' );
		if ( 'recurring' === $type && ! \RockStarLab\ImportExport\Helper\Job_Scheduler::is_recurrence( $recurrence ) ) {
			return $this->error( 'recurrence', 400 );
		}
		$status         = $input['status'] ?? ( $row ? $row->status : 'active' );
		$timing_changed = ! $row
			|| $date->getTimestamp() !== strtotime( $row->start_at_gmt . ' UTC' )
			|| $zone !== ( $meta['timezone'] ?? wp_timezone_string() )
			|| $type !== $row->schedule_type
			|| $recurrence !== $row->recurrence;
		$next           = $timing_changed ? $date->getTimestamp() : ( $row->next_run_gmt ? strtotime( $row->next_run_gmt . ' UTC' ) : $date->getTimestamp() );
		if ( $row && 'recurring' === $type && 'active' === $status && $next <= time() ) {
			$next = Job_Scheduler::is_calendar( $recurrence )
				? Job_Scheduler::next_calendar_run( $recurrence, $date->getTimestamp(), $date->getTimestamp(), $timezone )
				: Job_Scheduler::next_run( (object) [ 'recurrence' => $recurrence ], $date->getTimestamp() );
			if ( $next <= time() ) {
				return $this->error( 'future_time_required', 400 );
			}
		}
		if ( 'active' === $status && $next <= time() ) {
			return $this->error( 'future_time_required', 400 );
		}
		$source_id = $input['source_job_id'] ?? (int) $row->source_job_id;
		$changed_only = (bool) ( $input['changed_only'] ?? $meta['changed_only'] ?? false );
		if ( $changed_only && ! Schedule_Source_Service::supports_changed_only( $source_id ) ) {
			return $this->error( 'changed_only_unsupported', 400 );
		}
		$source    = ( ! $row || isset( $input['source_job_id'] ) || 'active' === $status ) ? ( new Schedule_Source_Service() )->execute( $source_id ) : true;
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$name   = sanitize_text_field( $input['name'] ?? $row->name ?? '' );
		$data   = [
			'source_job_id' => $source_id,
			'name'          => '' === $name ? sprintf( /* translators: %d: job ID. */ __( 'Schedule for Job #%d', 'import-export-by-rockstarlab' ), $source_id ) : $name,
			'schedule_type' => $type,
			'recurrence'    => $recurrence,
			'status'        => $status,
			'start_at_gmt'  => gmdate( 'Y-m-d H:i:s', $date->getTimestamp() ),
			'next_run_gmt'  => 'active' === $status ? gmdate( 'Y-m-d H:i:s', $next ) : null,
			'updated_at'    => current_time( 'mysql', true ),
			'created_by'    => get_current_user_id(),
		];
		$result = $id ? rsl_ie()->Model->job_schedule->update( $id, $data ) : rsl_ie()->Model->job_schedule->create( $data );
		if ( false === $result || is_wp_error( $result ) ) {
			return $this->error( 'save_failed', 500 );
		}
		$id = $id ? $id : (int) $result;
		update_option(
			'rsl_ie_schedule_meta_' . $id,
			[
				'timezone'     => $zone,
				'error_code'   => '',
				'changed_only' => $changed_only,
			],
			false
		);
		$scheduled = Job_Scheduler::sync_event( $id );
		if ( is_wp_error( $scheduled ) ) {
			rsl_ie()->Model->job_schedule->update(
				$id,
				[
					'status'       => 'failed',
					'next_run_gmt' => null,
				]
			);
			update_option(
				'rsl_ie_schedule_meta_' . $id,
				[
					'timezone'     => $zone,
					'error_code'   => $scheduled->get_error_code(),
					'changed_only' => $changed_only,
				],
				false
			);
			return $this->error( 'cron_failed', 500 );
		}
		return $this->snapshot( rsl_ie()->Model->job_schedule->find( $id ) );
	}

	/**
	 * Return public fields only.
	 *
	 * @param object $row Schedule.
	 * @return array
	 */
	public function snapshot( $row ) {
		$meta = get_option( 'rsl_ie_schedule_meta_' . $row->id, [] );
		return [
			'id'            => (int) $row->id,
			'source_job_id' => (int) $row->source_job_id,
			'last_job_id'   => (int) $row->last_job_id,
			'name'          => (string) $row->name,
			'schedule_type' => $row->schedule_type,
			'recurrence'    => $row->recurrence,
			'status'        => $row->status,
			'start_at_gmt'  => $row->start_at_gmt,
			'next_run_gmt'  => $row->next_run_gmt,
			'last_run_gmt'  => $row->last_run_gmt,
			'timezone'      => $meta['timezone'] ?? wp_timezone_string(),
			'error_code'    => $meta['error_code'] ?? '',
			'error_message' => $meta['error_message'] ?? '',
			'error_gmt'     => $meta['error_gmt'] ?? '',
			'changed_only'  => ! empty( $meta['changed_only'] ),
		];
	}

	/**
	 * Source job label in the admin language, such as "#55 Export · Posts — name (completed)".
	 *
	 * @param object $job         Job row (id, type, data_type, job_name, status).
	 * @param bool   $with_status Add the job status.
	 * @return string
	 */
	public static function job_label( $job, $with_status = false ) {
		if ( in_array( (string) $job->type, [ 'export', 'import' ], true ) ) {
			$label = Trigger_Service::source_label( $job );
		} else {
			$label = self::sync_label( $job );
			$label = '' !== trim( (string) ( $job->job_name ?? '' ) ) ? $label . ' — ' . trim( (string) $job->job_name ) : $label;
		}
		if ( ! $with_status ) {
			return $label;
		}
		$statuses = [
			'completed' => __( 'completed', 'import-export-by-rockstarlab' ),
			'failed'    => __( 'failed', 'import-export-by-rockstarlab' ),
			'cancelled' => __( 'cancelled', 'import-export-by-rockstarlab' ),
		];
		return sprintf( '%1$s (%2$s)', $label, $statuses[ (string) $job->status ] ?? (string) $job->status );
	}

	/**
	 * Label of a Content Sync job: "#12 Push to River Pool · Pages: Prices +2".
	 *
	 * @param object $job Job row (id, type, data_type, optional parameters).
	 * @return string
	 */
	private static function sync_label( $job ) {
		$types = [ 'content_sync_push', 'content_sync_pull', 'sync_background' ];
		if ( ! in_array( (string) $job->type, $types, true ) ) {
			return sprintf( '#%d %s · %s', (int) $job->id, (string) $job->type, (string) $job->data_type );
		}
		$raw    = $job->parameters ?? ( rsl_ie()->Model->job->find( (int) $job->id )->parameters ?? '' );
		$params = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		$params = is_array( $params ) ? $params : [];
		$input  = isset( $params['input'] ) && is_array( $params['input'] ) ? $params['input'] : [];
		$pull   = 'content_sync_pull' === $job->type || 'pull' === ( $params['direction'] ?? '' ) || 0 === strpos( (string) ( $params['operation'] ?? '' ), 'sync-pull' );
		$site   = Connected_Site::get_by_id( (int) ( $params['site_id'] ?? $input['site_id'] ?? 0 ) );
		$name   = $site ? (string) $site['name'] : '';
		$name   = '' !== $name ? $name : (string) wp_parse_url( (string) ( $params['remote_url'] ?? '' ), PHP_URL_HOST );
		if ( '' === $name ) {
			$name = '?';
		}
		/* translators: %s: name of the connected site. */
		$action = $pull ? sprintf( __( 'Pull from %s', 'import-export-by-rockstarlab' ), $name ) : sprintf( __( 'Push to %s', 'import-export-by-rockstarlab' ), $name );
		$label  = sprintf( '#%d %s · %s', (int) $job->id, $action, Trigger_Service::type_label( (string) $job->data_type ) );

		// The IDs of a pull belong to the other site, so only a push can name its content.
		$ids   = $pull || ! post_type_exists( (string) $job->data_type ) ? [] : (array) ( $params['post_ids'] ?? $input['post_ids'] ?? [] );
		$title = $ids ? trim( wp_strip_all_tags( html_entity_decode( get_the_title( (int) reset( $ids ) ), ENT_QUOTES, 'UTF-8' ) ) ) : '';
		if ( '' !== $title ) {
			$label .= ': ' . $title . ( count( $ids ) > 1 ? ' +' . ( count( $ids ) - 1 ) : '' );
		}
		return $label;
	}

	/**
	 * Read a bounded source page without revealing parameters.
	 *
	 * @param array $input Search and pagination.
	 * @return array
	 */
	private function sources( array $input ) {
		global $wpdb;
		$limit   = $input['per_page'] ?? 10;
		$search  = $input['q'] ?? '';
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE type IN ('import','export','content_sync_push','content_sync_pull','sync_background') AND status IN ('completed','failed','cancelled') AND (%s = '' OR job_name LIKE %s OR id = %d) ORDER BY id DESC LIMIT %d OFFSET %d", $wpdb->prefix . 'rsl_ie_jobs', $search, '%' . $wpdb->esc_like( $search ) . '%', (int) $search, $limit + 1, ( ( $input['page'] ?? 1 ) - 1 ) * $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Bounded source search.
		$results = [];
		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$valid     = ( new Schedule_Source_Service() )->execute( $row->id );
			$results[] = [
				'id'          => (int) $row->id,
				'text'        => self::job_label( $row, true ),
				'schedulable' => ! is_wp_error( $valid ),
				'error_code'  => is_wp_error( $valid ) ? $valid->get_error_code() : '',
			];
		}
		return [
			'results'    => $results,
			'pagination' => [ 'more' => count( $rows ) > $limit ],
		];
	}

	/**
	 * Return a stable error.
	 *
	 * @param string $code Suffix.
	 * @param int    $status HTTP status.
	 * @return \WP_Error
	 */
	private function error( $code, $status ) {
		if ( 'changed_only_unsupported' === $code ) {
			return new \WP_Error( 'rsl_ie_schedule_' . $code, __( '"Changes only" works with exports of posts, pages and WooCommerce orders. Turn it off for this source job.', 'import-export-by-rockstarlab' ), [ 'status' => $status ] );
		}
		// Reasons a person can fix get a sentence; the screen and agents used to show "Schedule operation failed: timezone".
		$readable = [
			'future_time_required'   => __( 'Choose a start time in the future.', 'import-export-by-rockstarlab' ),
			'timezone'               => __( 'Unknown time zone. Use a time zone name such as Europe/Berlin, or UTC.', 'import-export-by-rockstarlab' ),
			'date'                   => __( 'The start time is not a valid date and time (YYYY-MM-DD HH:MM).', 'import-export-by-rockstarlab' ),
			'ambiguous_time_use_utc' => __( 'This local time happens twice when the clocks change. Choose another time or use UTC.', 'import-export-by-rockstarlab' ),
			'recurrence'             => __( 'Choose how often to repeat: once, hourly, twice daily, daily, weekly, monthly or on the last day of each month.', 'import-export-by-rockstarlab' ),
			'not_found'              => __( 'Schedule not found. It may have been deleted.', 'import-export-by-rockstarlab' ),
			'busy'                   => __( 'This schedule is running or being changed right now. Try again in a moment.', 'import-export-by-rockstarlab' ),
		];
		if ( isset( $readable[ $code ] ) ) {
			return new \WP_Error( 'rsl_ie_schedule_' . $code, $readable[ $code ], [ 'status' => $status ] );
		}
		return new \WP_Error( 'rsl_ie_schedule_' . $code, sprintf( /* translators: %s: error code. */ __( 'Schedule operation failed: %s', 'import-export-by-rockstarlab' ), $code ), [ 'status' => $status ] );
	}
}
