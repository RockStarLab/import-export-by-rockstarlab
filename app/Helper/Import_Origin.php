<?php
/**
 * Which import created a post: a mark that survives later runs of the same import.
 *
 * `_rsl_ie_import_job_id` names the last job that touched a post, and a restart, a schedule or a
 * trigger runs a fresh copy of the job. To tell "created by this import" from "created by hand or
 * by another import", every post created by an import gets the ID of the first job of its chain
 * (the origin). A restart, schedule or trigger run of a job keeps the origin of its source job.
 *
 * The mark is written once, when the post is created, and never changed. It starts with _rsl_ie_,
 * so exports and migration skip it; Content Sync never sends or accepts it (Import_History::is_mark()).
 *
 * @package RockStarLab\ImportExport\Helper
 */

namespace RockStarLab\ImportExport\Helper;

defined( 'ABSPATH' ) || exit;

class Import_Origin {

	/**
	 * Meta key with the origin job ID.
	 */
	const META_KEY = '_rsl_ie_import_origin';

	/**
	 * Per-request cache: job ID => origin job ID.
	 *
	 * @var array<int,int>
	 */
	private static $origins = [];

	/**
	 * Plugin meta key (_rsl_ie_*) that never comes from a file.
	 *
	 * The database finds a meta row by comparing keys with the collation of the meta_key column
	 * (no case, no accents, ſ = s, full-width = ASCII, zero-width characters ignored), so a key is
	 * a plugin key when the database would read it as one. Printable ASCII keys are checked here;
	 * any other key is asked of the database itself: the collation weights of its start against
	 * those of "_rsl_ie_". If the database cannot answer, a non-ASCII key is refused.
	 *
	 * @param mixed $key Meta key.
	 * @return bool
	 */
	public static function is_plugin_key( $key ) {
		if ( ! is_string( $key ) ) {
			return false;
		}
		// update_metadata() / add_metadata() unslash the key before they write it: check every form
		// the key takes on the way (once is what WordPress does; repeated in case it is unslashed again).
		for ( $i = 0; $i < 8; $i++ ) {
			if ( self::reads_as_plugin_key( $key ) ) {
				return true;
			}
			$next = wp_unslash( $key );
			if ( $next === $key ) {
				return false;
			}
			$key = $next;
		}
		return true;
	}

	/**
	 * Plugin key check of one exact string (see is_plugin_key()).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function reads_as_plugin_key( $key ) {
		if ( 0 === strpos( strtolower( trim( $key ) ), '_rsl_ie_' ) ) {
			return true;
		}
		if ( ! preg_match( '/[^\x20-\x7E]/', $key ) ) {
			return false;
		}
		static $cache = [];
		if ( ! isset( $cache[ $key ] ) ) {
			$cache[ $key ] = self::db_reads_as_plugin_key( $key );
		}
		return $cache[ $key ];
	}

	/**
	 * Net under every import path: while an import row or a Content Updater item is saved, WordPress
	 * refuses to write a meta key that it reads as a plugin key unless the plugin passed that exact key
	 * itself in its own form (lower-case ASCII, nothing changed between the call and the write).
	 * A key changed on the way (unslashed, other case, other characters the database reads as equal)
	 * never comes from the plugin's own marks.
	 *
	 * @param bool $on True when a row starts, false when it ends.
	 * @return void
	 */
	public static function guard_meta_writes( $on ) {
		static $hooked = false;
		if ( ! $hooked ) {
			$hooked = true;
			foreach ( [ 'post', 'user', 'term', 'comment' ] as $type ) {
				add_filter( "add_{$type}_metadata", [ __CLASS__, 'refuse_changed_plugin_key' ], 1, 3 );
				add_filter( "update_{$type}_metadata", [ __CLASS__, 'refuse_changed_plugin_key' ], 1, 3 );
			}
		}
		self::$guard = max( 0, self::$guard + ( $on ? 1 : -1 ) );
	}

	/**
	 * Rows being saved now (see guard_meta_writes()).
	 *
	 * @var int
	 */
	private static $guard = 0;

	/**
	 * Filter add_{$type}_metadata / update_{$type}_metadata (see guard_meta_writes()).
	 *
	 * @param mixed  $check     Null, or the short-circuit value of another filter.
	 * @param int    $object_id Object ID.
	 * @param string $meta_key  Key as WordPress will write it (already unslashed).
	 * @return mixed False to refuse the write.
	 */
	public static function refuse_changed_plugin_key( $check, $object_id, $meta_key ) {
		if ( null !== $check || self::$guard < 1 || ! self::is_plugin_key( $meta_key ) ) {
			return $check;
		}
		// The key as the caller passed it: update_metadata() has already unslashed its own copy, the
		// wrappers (update_post_meta() and the like) keep it as it came. A direct update_metadata() call
		// leaves only the unslashed key, checked for its own form below.
		$raw = null;
		foreach ( debug_backtrace( 0, 12 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( preg_match( '/^(update|add)_(post|user|term|comment)_meta$/', $frame['function'] ?? '' ) && isset( $frame['args'][1] ) ) {
				$raw = $frame['args'][1];
				break;
			}
		}
		$own = preg_match( '/^_rsl_ie_[a-z0-9_]+$/', (string) $meta_key ) && ( null === $raw || $raw === $meta_key );
		return $own ? $check : false;
	}

	/**
	 * Whether the database compares the start of a key equal to "_rsl_ie_" (see is_plugin_key()).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function db_reads_as_plugin_key( $key ) {
		global $wpdb;
		static $collations = null;
		if ( null === $collations ) {
			$tables     = [ $wpdb->postmeta, $wpdb->usermeta, $wpdb->termmeta, $wpdb->commentmeta ];
			$rows       = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT CHARACTER_SET_NAME AS cs, COLLATION_NAME AS co FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = %s AND TABLE_NAME IN (' . implode( ',', array_fill( 0, count( $tables ), '%s' ) ) . ')', array_merge( [ 'meta_key' ], $tables ) ) ); // phpcs:ignore WordPress.DB
			$collations = [];
			foreach ( $rows as $row ) {
				if ( preg_match( '/^\w+$/', (string) $row->cs ) && preg_match( '/^\w+$/', (string) $row->co ) ) {
					$collations[] = [ (string) $row->cs, (string) $row->co ];
				}
			}
			if ( ! $collations && $wpdb->charset && $wpdb->collate && preg_match( '/^\w+$/', $wpdb->charset . $wpdb->collate ) ) {
				$collations[] = [ $wpdb->charset, $wpdb->collate ];
			}
		}
		if ( ! $collations ) {
			return true;
		}
		foreach ( $collations as list( $cs, $co ) ) {
			$prefix = "WEIGHT_STRING(CONVERT('_rsl_ie_' USING $cs) COLLATE $co)";
			$same   = $wpdb->get_var( $wpdb->prepare( "SELECT LEFT(WEIGHT_STRING(CONVERT(%s USING $cs) COLLATE $co), LENGTH($prefix)) = $prefix", $key ) ); // phpcs:ignore WordPress.DB
			if ( null === $same || '1' === (string) $same ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Origin of a job: the first job of its chain (itself for a fresh import).
	 *
	 * @param int $job_id Job ID.
	 * @return int 0 when the job does not exist.
	 */
	public static function of_job( $job_id ) {
		$job_id = absint( $job_id );
		if ( $job_id < 1 ) {
			return 0;
		}
		if ( ! isset( self::$origins[ $job_id ] ) ) {
			$job    = rsl_ie()->Model->job->find( $job_id );
			$params = $job ? json_decode( (string) $job->parameters, true ) : null;
			$origin = is_array( $params ) ? absint( $params['import_origin'] ?? 0 ) : 0;
			self::$origins[ $job_id ] = $job ? ( $origin > 0 ? $origin : $job_id ) : 0;
		}
		return self::$origins[ $job_id ];
	}

	/**
	 * Mark a post created by an import job. Never call it during a dry run.
	 *
	 * @param int $post_id Created post.
	 * @param int $job_id  Import job.
	 * @return void
	 */
	public static function mark( $post_id, $job_id ) {
		$post_id = absint( $post_id );
		$origin  = self::of_job( $job_id );
		if ( $post_id > 0 && $origin > 0 ) {
			add_post_meta( $post_id, self::META_KEY, $origin, true );
		}
	}
}
