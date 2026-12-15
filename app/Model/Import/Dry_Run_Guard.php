<?php
/**
 * Safety net of the import dry run.
 *
 * @package RockStarLab\ImportExport\Model\Import
 */

namespace RockStarLab\ImportExport\Model\Import;

defined( 'ABSPATH' ) || exit;

/**
 * While a dry run batch runs, refuse every database write outside this plugin's own job tables,
 * every remote request and every email.
 *
 * The importers stop before they write (see Dry_Run_Importer). The guard is the second line: a
 * hook of another plugin, or an importer path that misses the flag, cannot change the site.
 * A transaction alone is not enough: it does not roll back files, MyISAM tables or emails.
 */
class Dry_Run_Guard {

	/**
	 * Nesting depth.
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Writes refused since the guard started.
	 *
	 * @var int
	 */
	private static $blocked = 0;

	/**
	 * Turn the guard on.
	 *
	 * @return void
	 */
	public static function start() {
		if ( 0 === self::$depth++ ) {
			self::$blocked = 0;
			add_filter( 'query', [ __CLASS__, 'filter_query' ], PHP_INT_MAX );
			add_filter( 'pre_http_request', [ __CLASS__, 'block_http' ], PHP_INT_MAX, 3 );
			add_filter( 'pre_wp_mail', [ __CLASS__, 'block_mail' ], PHP_INT_MAX, 2 );
		}
	}

	/**
	 * Turn the guard off.
	 *
	 * @return void
	 */
	public static function stop() {
		if ( self::$depth > 0 && 0 === --self::$depth ) {
			remove_filter( 'query', [ __CLASS__, 'filter_query' ], PHP_INT_MAX );
			remove_filter( 'pre_http_request', [ __CLASS__, 'block_http' ], PHP_INT_MAX );
			remove_filter( 'pre_wp_mail', [ __CLASS__, 'block_mail' ], PHP_INT_MAX );
		}
	}

	/**
	 * Whether the guard is on.
	 *
	 * @return bool
	 */
	public static function active() {
		return self::$depth > 0;
	}

	/**
	 * Writes refused so far.
	 *
	 * @return int
	 */
	public static function blocked() {
		return self::$blocked;
	}

	/**
	 * Let through only reads (SELECT, SHOW, DESCRIBE, EXPLAIN), transaction control and single-table
	 * writes into this plugin's own tables (jobs, job logs, prepared rows) that name no other table
	 * of the site. Everything else (multi-table writes, WITH, CALL, SET, LOAD DATA, HANDLER, DDL,
	 * executable comments, SELECT … INTO OUTFILE) is emptied; wpdb returns false for an empty query,
	 * as for a failed write. Comments are removed and string literals emptied before the check, the
	 * way MySQL reads the query, so neither can hide or fake a verb or a table.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public static function filter_query( $query ) {
		if ( ! is_string( $query ) ) {
			return $query;
		}
		$executable = false;
		$sql        = preg_replace_callback(
			'/\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|`(?:[^`]++|``)*+`|\/\*.*?\*\/|#[^\n]*+|--(?=\s|$)[^\n]*+/s',
			static function ( $token ) use ( &$executable ) {
				$token = $token[0];
				if ( '`' === $token[0] ) {
					return $token;
				}
				if ( "'" === $token[0] || '"' === $token[0] ) {
					return "''";
				}
				if ( 0 === strpos( $token, '/*!' ) || 0 === strpos( $token, '/*M!' ) ) {
					$executable = true;
				}
				return ' ';
			},
			$query
		);
		$sql = is_string( $sql ) && ! $executable ? trim( $sql ) : '';
		if ( '' !== $sql && self::allowed( $sql ) ) {
			return $query;
		}
		++self::$blocked;
		return '';
	}

	/**
	 * Whether a query, without comments and string literals, is one the dry run may run.
	 *
	 * @param string $sql SQL without comments, string literals emptied.
	 * @return bool
	 */
	private static function allowed( $sql ) {
		if ( preg_match( '/^\(*\s*SELECT\b/i', $sql ) ) {
			return ! preg_match( '/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/i', $sql );
		}
		if ( preg_match( '/^(?:SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $sql ) ) {
			return ! preg_match( '/\b(?:ANALYZE|INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql );
		}
		if ( preg_match( '/^(?:START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK)\s*;?$/i', $sql ) ) {
			return true;
		}
		global $wpdb;
		$prefix = preg_quote( (string) $wpdb->base_prefix, '/' );
		$own    = '`?' . $prefix . '(?:\d+_)?rsl_ie_(?:jobs|job_logs|import_rows|import_objects)`?';
		$write  = preg_match( '/^(?:INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?' . $own . '[\s(]/i', $sql )
			|| preg_match( '/^UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*' . $own . '\s+SET\s/i', $sql )
			|| preg_match( '/^DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*FROM\s+' . $own . '(?:\s+(?:WHERE|ORDER|LIMIT)\b|\s*;?$)/i', $sql );
		if ( ! $write ) {
			return false;
		}
		// Every table of the site the query names must be one of ours (no INSERT … SELECT from wp_posts).
		preg_match_all( '/(?<![\w$])`?' . $prefix . '[\w$]+`?/i', $sql, $tables );
		foreach ( $tables[0] as $table ) {
			if ( ! preg_match( '/^' . $own . '$/i', $table ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Refuse remote requests: images and files are not downloaded in a dry run.
	 *
	 * @param false|array|\WP_Error $response Short-circuit value.
	 * @param array                 $args     Request arguments.
	 * @param string                $url      URL.
	 * @return \WP_Error
	 */
	public static function block_http( $response, $args, $url ) {
		return new \WP_Error( 'rsl_ie_dry_run', __( 'Not downloaded: this is a dry run.', 'import-export-by-rockstarlab' ) );
	}

	/**
	 * Refuse emails (for example a new user notification).
	 *
	 * @param null|bool $result Short-circuit value.
	 * @param array     $atts   Mail arguments.
	 * @return bool
	 */
	public static function block_mail( $result, $atts ) {
		return false;
	}
}
