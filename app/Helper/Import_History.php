<?php
/**
 * Import history of a post: which imports created or changed it.
 *
 * The three marks of the last import (_rsl_ie_import_job_id, _rsl_ie_import_job_action,
 * _rsl_ie_import_row) keep only the latest import and carry the resume logic of a job.
 * This class keeps up to MAX_EVENTS recent events in one private meta field and shows them
 * in a meta box on the post screen (classic and block editor), for administrators only.
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Import_History {

	/**
	 * Meta key with the list of events. Starts with _rsl_ie_, so exports, Content Sync,
	 * migration and "Custom Fields" skip it; uninstall removes it with the other marks.
	 */
	const META_KEY = '_rsl_ie_import_history';

	/**
	 * Most events kept per post.
	 */
	const MAX_EVENTS = 20;

	/**
	 * Per-request cache of job rows (false = job does not exist).
	 *
	 * @var array<int, object|false>
	 */
	private static $jobs = [];

	/**
	 * Marks that describe imports made on this site: the history, the three marks of the last import
	 * and the origin mark (Import_Origin; a job ID of this site would match another site's imports).
	 * They never travel with Content Sync or migration and are ignored when a payload carries them
	 * (an older sending site still sends the three marks).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function is_mark( $key ) {
		return in_array( (string) $key, [ self::META_KEY, '_rsl_ie_import_job_id', '_rsl_ie_import_job_action', '_rsl_ie_import_row', Import_Origin::META_KEY ], true );
	}

	/**
	 * Hook the meta box.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'add_meta_boxes', [ __CLASS__, 'add_meta_box' ], 10, 2 );
	}

	/**
	 * Add one event to a post. Called by the importers when they mark a post as created or updated.
	 * Never call it during a dry run.
	 *
	 * @param int    $post_id Post ID.
	 * @param int    $job_id  Import job ID.
	 * @param string $action  created or updated, or what a repeat run did because the item was not in
	 *                        its file: missing_draft, missing_trash, missing_out_of_stock (PRO).
	 * @param int    $row     1-based file row, 0 when unknown.
	 * @return void
	 */
	public static function record( $post_id, $job_id, $action, $row = 0 ) {
		$post_id = absint( $post_id );
		$job_id  = absint( $job_id );
		$row     = absint( $row );
		if ( $post_id <= 0 || $job_id <= 0 || ! in_array( $action, [ 'created', 'updated', 'missing_draft', 'missing_trash', 'missing_out_of_stock' ], true ) ) {
			return;
		}

		$stored = get_post_meta( $post_id, self::META_KEY, true );
		$events = is_array( $stored ) ? array_values( $stored ) : [];

		if ( ! $events ) {
			// A post imported before this version: keep its only known import as the first event.
			$old_job = absint( get_post_meta( $post_id, '_rsl_ie_import_job_id', true ) );
			if ( $old_job > 0 && $old_job !== $job_id ) {
				$legacy = self::legacy_event( $post_id );
				if ( $legacy ) {
					$events[] = $legacy;
				}
			}
		}

		$job   = self::job( $job_id );
		$event = [
			'job'    => $job_id,
			'action' => $action,
			'row'    => $row,
			'time'   => gmdate( 'Y-m-d H:i:s' ),
			'user'   => $job ? absint( $job->user_id ) : get_current_user_id(),
			'file'   => self::job_file_name( $job ),
		];

		// A resumed job can handle the same row twice: keep one event for it.
		$last = $events ? end( $events ) : null;
		if ( is_array( $last ) && (int) ( $last['job'] ?? 0 ) === $job_id && (int) ( $last['row'] ?? 0 ) === $row && $row > 0 ) {
			array_pop( $events );
		}

		$events[] = $event;
		$events   = array_slice( $events, -self::MAX_EVENTS );

		update_post_meta( $post_id, self::META_KEY, $events );
	}

	/**
	 * Events of a post, newest first. Posts imported before the history existed give one event
	 * built from the three old marks.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_events( $post_id ) {
		$post_id = absint( $post_id );
		$stored  = get_post_meta( $post_id, self::META_KEY, true );
		if ( is_array( $stored ) && $stored ) {
			return array_reverse( array_values( $stored ) );
		}
		$legacy = self::legacy_event( $post_id );
		return $legacy ? [ $legacy ] : [];
	}

	/**
	 * Event built from the old marks of a post (time unknown: the job's date is used).
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>|null
	 */
	private static function legacy_event( $post_id ) {
		$job_id = absint( get_post_meta( $post_id, '_rsl_ie_import_job_id', true ) );
		if ( $job_id <= 0 ) {
			return null;
		}
		$action = (string) get_post_meta( $post_id, '_rsl_ie_import_job_action', true );
		$job    = self::job( $job_id );
		$time   = '';
		if ( $job ) {
			$time = (string) ( $job->started_at ?: $job->created_at );
		}
		return [
			'job'    => $job_id,
			'action' => in_array( $action, [ 'created', 'updated' ], true ) ? $action : '',
			'row'    => absint( get_post_meta( $post_id, '_rsl_ie_import_row', true ) ),
			'time'   => $time,
			'user'   => $job ? absint( $job->user_id ) : 0,
			'file'   => self::job_file_name( $job ),
		];
	}

	/**
	 * Job row or null when the job no longer exists.
	 *
	 * @param int $job_id Job ID.
	 * @return object|null
	 */
	private static function job( $job_id ) {
		$job_id = absint( $job_id );
		if ( ! array_key_exists( $job_id, self::$jobs ) ) {
			try {
				$job = ( new \RockStarLab\ImportExport\Model\Job() )->find( $job_id );
			} catch ( \Throwable $e ) {
				$job = null;
			}
			self::$jobs[ $job_id ] = $job ? $job : false;
		}
		return self::$jobs[ $job_id ] ? self::$jobs[ $job_id ] : null;
	}

	/**
	 * Name of the imported file, from the job parameters.
	 *
	 * @param object|null $job Job row.
	 * @return string
	 */
	private static function job_file_name( $job ) {
		if ( ! $job ) {
			return '';
		}
		$params = is_string( $job->parameters ?? null ) ? json_decode( $job->parameters, true ) : null;
		$name   = is_array( $params ) ? (string) ( $params['file_name'] ?? '' ) : '';
		if ( '' === $name && is_array( $params ) && ! empty( $params['source_url'] ) ) {
			$name = wp_basename( (string) wp_parse_url( (string) $params['source_url'], PHP_URL_PATH ) );
		}
		if ( '' === $name && ! empty( $job->file_path ) ) {
			$name = wp_basename( (string) $job->file_path );
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 200 ) : substr( $name, 0, 200 );
	}

	/**
	 * Add the meta box when the post has history and the user is an administrator.
	 *
	 * @param string       $post_type Post type.
	 * @param \WP_Post|mixed $post    Post being edited.
	 * @return void
	 */
	public static function add_meta_box( $post_type, $post = null ) {
		if ( ! current_user_can( 'manage_options' ) || ! $post instanceof \WP_Post ) {
			return;
		}
		if ( ! self::get_events( $post->ID ) ) {
			return;
		}
		add_meta_box(
			'rsl-ie-import-history',
			__( 'Import history', 'import-export-by-rockstarlab' ),
			[ __CLASS__, 'render' ],
			$post_type,
			'side',
			'default'
		);
	}

	/**
	 * Meta box content.
	 *
	 * @param \WP_Post $post Post being edited.
	 * @return void
	 */
	public static function render( $post ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$events = self::get_events( $post->ID );
		if ( ! $events ) {
			return;
		}
		echo '<ol class="rsl-ie-import-history" style="margin:0;padding-left:1.2em;">';
		foreach ( $events as $event ) {
			$job_id = absint( $event['job'] ?? 0 );
			$job    = self::job( $job_id );
			$action = (string) ( $event['action'] ?? '' );
			if ( 'created' === $action ) {
				$action_label = __( 'Created', 'import-export-by-rockstarlab' );
			} elseif ( 'updated' === $action ) {
				$action_label = __( 'Updated', 'import-export-by-rockstarlab' );
			} elseif ( 'missing_draft' === $action ) {
				$action_label = __( 'Not in the file: moved to drafts', 'import-export-by-rockstarlab' );
			} elseif ( 'missing_trash' === $action ) {
				$action_label = __( 'Not in the file: moved to the trash', 'import-export-by-rockstarlab' );
			} elseif ( 'missing_out_of_stock' === $action ) {
				$action_label = __( 'Not in the file: set out of stock', 'import-export-by-rockstarlab' );
			} else {
				$action_label = __( 'Imported', 'import-export-by-rockstarlab' );
			}

			$time = (string) ( $event['time'] ?? '' );
			$ts   = '' !== $time ? strtotime( $time . ' UTC' ) : false;
			$date = $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : __( 'Date unknown', 'import-export-by-rockstarlab' );

			echo '<li style="margin-bottom:10px;">';
			echo '<strong>' . esc_html( $action_label ) . '</strong> ' . esc_html( $date ) . '<br>';
			if ( $job ) {
				$title = (string) ( $job->job_name ?? '' );
				$label = '' !== $title ? sprintf( /* translators: 1: job ID, 2: job name. */ __( 'Job #%1$d: %2$s', 'import-export-by-rockstarlab' ), $job_id, $title ) : sprintf( /* translators: %d: job ID. */ __( 'Job #%d', 'import-export-by-rockstarlab' ), $job_id );
				echo '<a href="' . esc_url( admin_url( 'admin.php?page=rsl-ie-jobs-log&job_id=' . $job_id ) ) . '">' . esc_html( $label ) . '</a><br>';
			} else {
				echo esc_html( sprintf( /* translators: %d: job ID. */ __( 'Job #%d: job deleted', 'import-export-by-rockstarlab' ), $job_id ) ) . '<br>';
			}
			$file = (string) ( $event['file'] ?? '' );
			if ( '' !== $file ) {
				echo esc_html( sprintf( /* translators: %s: file name. */ __( 'File: %s', 'import-export-by-rockstarlab' ), $file ) ) . '<br>';
			}
			$row = absint( $event['row'] ?? 0 );
			if ( $row > 0 ) {
				echo esc_html( sprintf( /* translators: %d: row number in the file. */ __( 'Row: %d', 'import-export-by-rockstarlab' ), $row ) ) . '<br>';
			}
			$user_id = absint( $event['user'] ?? 0 );
			$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
			if ( $user ) {
				echo esc_html( sprintf( /* translators: %s: user name. */ __( 'By: %s', 'import-export-by-rockstarlab' ), $user->display_name ) );
			}
			echo '</li>';
		}
		echo '</ol>';
	}
}
