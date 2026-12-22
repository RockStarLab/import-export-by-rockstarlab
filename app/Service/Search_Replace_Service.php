<?php
/**
 * Search & Replace in the database of the current site (Tools screen, WP-CLI, dry-run ability).
 *
 * Only finds and replaces a text; never runs SQL from the user. Table names come only from
 * this site's table list, values go through prepared queries, serialized values stay valid
 * (Helper\Serialized::replace), and a live run is allowed only after a dry run with the same
 * settings (screen) or an explicit confirmation (WP-CLI).
 *
 * Batches: rows are read in primary-key order, BATCH_ROWS keys at a time (keyset pagination,
 * so the cost per batch does not grow with the offset), and one request works for at most
 * STEP_SECONDS. The browser (or the CLI loop) calls step() again until the run is finished.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Abilities\Access_Policy;
use RockStarLab\ImportExport\Helper\Serialized;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Search & replace reads and writes the site's own tables directly, uncached by design.

/** Database search & replace with dry run, batches and Jobs Log summary. */
class Search_Replace_Service {
	/** Primary keys read per batch. */
	const BATCH_ROWS = 1000;

	/** Seconds of work per step request. */
	const STEP_SECONDS = 5;

	/** Examples kept for the dry-run report. */
	const MAX_EXAMPLES = 20;

	/** Shortest search text (characters). */
	const MIN_SEARCH = 3;

	/** Longest search or replace text (bytes). */
	const MAX_TEXT = 2000;

	/** One run per site: current or last run (autoload off). */
	const RUN_OPTION = 'rsl_ie_search_replace_run';

	/** Short lock so two requests never process the same run at once. */
	const LOCK_OPTION = 'rsl_ie_search_replace_lock';

	/**
	 * Cancel request (run ID). A step reads it before every batch, so a Cancel that arrives while
	 * a step works stops the run without the two requests overwriting each other.
	 */
	const CANCEL_OPTION = 'rsl_ie_search_replace_cancel';

	/** A dry run can be used for a live run during this time. */
	const PREVIEW_TTL = 3600;

	/** A running run without a step for this long can be taken over or discarded. */
	const STALE_SECONDS = 120;

	/** Characters shown on each side of a match in examples. */
	const EXAMPLE_CONTEXT = 60;

	/** Network tables of a multisite (without prefix). */
	const NETWORK_TABLES = [ 'users', 'usermeta', 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log' ];

	/**
	 * Key columns: names of options and meta, logins and password hashes. A replacement in
	 * them renames settings or drops roles (wp_capabilities), so they are left alone unless
	 * WP-CLI asks for them (--include-key-columns).
	 */
	const KEY_COLUMNS = [ 'option_name', 'meta_key' ];

	/** Key columns of the users table. */
	const USER_KEY_COLUMNS = [ 'user_login', 'user_pass', 'user_activation_key' ];

	/**
	 * Where the service is used: 'screen' (Tools screen, AJAX, ability) or 'cli' (WP-CLI).
	 *
	 * @var string
	 */
	private $context;

	/**
	 * Service for the screen (default) or for WP-CLI.
	 *
	 * WP-CLI is server level: on a multisite network any administrator given with --user may
	 * run it, it sees tables of other installs in the database and may include key columns.
	 *
	 * @param string $context 'screen' or 'cli'.
	 */
	public function __construct( $context = 'screen' ) {
		$this->context = 'cli' === $context && defined( 'WP_CLI' ) && WP_CLI ? 'cli' : 'screen';
	}

	/**
	 * Whether the current user may use Search & Replace on the screen and through the ability.
	 *
	 * On a multisite network only a super admin may: a subsite administrator could otherwise
	 * change options that WordPress leaves to the super admin (active_plugins, siteurl, home,
	 * template, admin_email).
	 *
	 * @return bool
	 */
	public static function user_can_use() {
		return ! is_wp_error( Access_Policy::check_management() ) && ( ! is_multisite() || is_super_admin() );
	}

	/**
	 * Permission for every entry point: manage_options on this site; on a multisite network
	 * the screen and the ability also need a super admin.
	 *
	 * @return true|\WP_Error
	 */
	private function authorize() {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		if ( 'cli' !== $this->context && is_multisite() && ! is_super_admin() ) {
			return $this->error( 'super_admin', __( 'On a multisite network only a super admin can use Search & Replace. Ask the network administrator to run it.', 'import-export-by-rockstarlab' ), 403 );
		}
		return true;
	}

	/**
	 * Whether tables of other WordPress installs in the same database are offered.
	 *
	 * Off on the screen: on shared hosting an administrator of one site must not change
	 * another site's users or options. WP-CLI and the rsl_ie_search_replace_other_tables
	 * filter turn them on.
	 *
	 * @return bool
	 */
	private function other_tables() {
		/**
		 * Offer tables without this install's prefix (other installs in the same database)
		 * on the Tools screen. WP-CLI always offers them.
		 *
		 * @param bool $allow Default false.
		 */
		return 'cli' === $this->context || (bool) apply_filters( 'rsl_ie_search_replace_other_tables', false );
	}

	/**
	 * Error with HTTP status.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	private function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'rsl_ie_sr_' . $code, $message, [ 'status' => $status ] );
	}

	/**
	 * Tables of the database as the current user may see them.
	 *
	 * Groups: site (this site's prefix, selected by default), network (multisite network
	 * tables, super admin only), other (tables without this install's prefix: WP-CLI or the
	 * rsl_ie_search_replace_other_tables filter only), protected (this plugin's own tables: jobs, keys,
	 * tokens; listed, never changed). Tables of other subsites are never listed.
	 *
	 * @return array|\WP_Error List of [ name, group, rows, size, selectable, selected ].
	 */
	public function tables() {
		$access = $this->authorize();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		global $wpdb;
		$status = $wpdb->get_results( 'SHOW TABLE STATUS', ARRAY_A );
		$out    = [];
		$other  = $this->other_tables();
		foreach ( (array) $status as $row ) {
			$name  = (string) ( $row['Name'] ?? '' );
			$group = $this->group( $name );
			if ( 'other' === $group && ! $other ) {
				continue;
			}
			if ( '' === $group || ( 'VIEW' === strtoupper( (string) ( $row['Comment'] ?? '' ) ) && empty( $row['Engine'] ) ) ) {
				continue;
			}
			$out[] = [
				'name'       => $name,
				'group'      => $group,
				'rows'       => (int) ( $row['Rows'] ?? 0 ),
				'size'       => (int) ( $row['Data_length'] ?? 0 ) + (int) ( $row['Index_length'] ?? 0 ),
				'selectable' => 'protected' !== $group,
				'selected'   => 'site' === $group,
			];
		}
		return $out;
	}

	/**
	 * Group of one table for the current user, '' when the user may not see it.
	 *
	 * @param string $name Table name.
	 * @return string
	 */
	private function group( $name ) {
		global $wpdb;
		$prefix = $wpdb->prefix;
		$base   = $wpdb->base_prefix;
		$super  = ! is_multisite() || is_super_admin();
		if ( 0 === strpos( $name, $prefix . 'rsl_ie_' ) ) {
			return 'protected';
		}
		if ( ! is_multisite() ) {
			return 0 === strpos( $name, $prefix ) ? 'site' : 'other';
		}
		if ( 0 !== strpos( $name, $base ) ) {
			return $super ? 'other' : '';
		}
		$rest = substr( $name, strlen( $base ) );
		if ( in_array( $rest, self::NETWORK_TABLES, true ) ) {
			return $super ? 'network' : '';
		}
		if ( $prefix !== $base ) {
			// Subsite: only tables with its own prefix wp_N_.
			return 0 === strpos( $name, $prefix ) ? 'site' : '';
		}
		// Main site: base-prefix tables that are not another subsite's (wp_N_...).
		return preg_match( '/^\d+_/', $rest ) ? '' : 'site';
	}

	/**
	 * Selectable table names for the current user.
	 *
	 * @return array<string,string> Name => group.
	 */
	private function allowed_tables() {
		$tables = $this->tables();
		$out    = [];
		foreach ( is_wp_error( $tables ) ? [] : $tables as $table ) {
			if ( $table['selectable'] ) {
				$out[ $table['name'] ] = $table['group'];
			}
		}
		return $out;
	}

	/**
	 * Check and normalize the request of a run.
	 *
	 * @param array $input search, replace, tables, case_sensitive, skip_guid.
	 * @return array|\WP_Error
	 */
	public function normalize( array $input ) {
		$search  = isset( $input['search'] ) && is_scalar( $input['search'] ) ? (string) $input['search'] : '';
		$replace = isset( $input['replace'] ) && is_scalar( $input['replace'] ) ? (string) $input['replace'] : '';
		if ( '' === $search ) {
			return $this->error( 'empty_search', __( 'Enter the text to find.', 'import-export-by-rockstarlab' ) );
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $search, 'UTF-8' ) : strlen( $search );
		if ( $length < self::MIN_SEARCH ) {
			/* translators: %d: minimum number of characters. */
			return $this->error( 'short_search', sprintf( __( 'The text to find must be at least %d characters long.', 'import-export-by-rockstarlab' ), self::MIN_SEARCH ) );
		}
		if ( strlen( $search ) > self::MAX_TEXT || strlen( $replace ) > self::MAX_TEXT ) {
			/* translators: %d: maximum length in bytes. */
			return $this->error( 'long_text', sprintf( __( 'The text to find and the replacement can be at most %d bytes long.', 'import-export-by-rockstarlab' ), self::MAX_TEXT ) );
		}
		if ( false !== strpos( $search . $replace, "\0" ) ) {
			return $this->error( 'null_byte', __( 'The text cannot contain a null byte.', 'import-export-by-rockstarlab' ) );
		}
		$case = ! isset( $input['case_sensitive'] ) || rest_sanitize_boolean( $input['case_sensitive'] );
		if ( $case ? $search === $replace : strtolower( $search ) === strtolower( $replace ) ) {
			return $this->error( 'same_text', __( 'The replacement is the same as the text to find.', 'import-export-by-rockstarlab' ) );
		}
		$allowed = $this->allowed_tables();
		$tables  = $input['tables'] ?? null;
		if ( null === $tables || '' === $tables || [] === $tables ) {
			$tables = array_keys(
				array_filter(
					$allowed,
					static function ( $group ) {
						return 'site' === $group;
					}
				)
			);
		}
		if ( is_string( $tables ) ) {
			$tables = array_filter( array_map( 'trim', explode( ',', $tables ) ), 'strlen' );
		}
		if ( ! is_array( $tables ) ) {
			return $this->error( 'tables', __( 'Choose at least one table.', 'import-export-by-rockstarlab' ) );
		}
		$clean = [];
		foreach ( $tables as $table ) {
			if ( ! is_string( $table ) || ! isset( $allowed[ $table ] ) ) {
				// Only names from this site's table list: nothing from the request reaches SQL.
				return $this->error( 'table_forbidden', __( 'One of the tables is not a table of this site that you can change.', 'import-export-by-rockstarlab' ), 403 );
			}
			$clean[ $table ] = true;
		}
		if ( ! $clean ) {
			return $this->error( 'tables', __( 'Choose at least one table.', 'import-export-by-rockstarlab' ) );
		}
		$clean = array_keys( $clean );
		sort( $clean );
		return [
			'search'         => $search,
			'replace'        => $replace,
			'tables'         => $clean,
			'case_sensitive' => $case,
			'skip_guid'      => ! isset( $input['skip_guid'] ) || rest_sanitize_boolean( $input['skip_guid'] ),
			'key_columns'    => false,
		];
	}

	/**
	 * Fingerprint of the settings, to match a live run with its dry run.
	 *
	 * @param array $request Normalized request.
	 * @return string
	 */
	private function fingerprint( array $request ) {
		return hash( 'sha256', wp_json_encode( [ $request['search'], $request['replace'], $request['tables'], $request['case_sensitive'], $request['skip_guid'], ! empty( $request['key_columns'] ), get_current_blog_id() ] ) );
	}

	/**
	 * Whether the replacement changes the site address (siteurl or home).
	 *
	 * @param array $request Normalized request.
	 * @return bool
	 */
	public function touches_site_url( array $request ) {
		global $wpdb;
		if ( ! in_array( $wpdb->options, $request['tables'], true ) ) {
			return false;
		}
		foreach ( [ 'siteurl', 'home' ] as $name ) {
			$value = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
			if ( false !== ( $request['case_sensitive'] ? strpos( $value, $request['search'] ) : stripos( $value, $request['search'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Current or last run of this site, as shown to the user.
	 *
	 * @return array|null|\WP_Error
	 */
	public function current() {
		$access = $this->authorize();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$run = $this->load();
		return $run ? $this->output( $run ) : null;
	}

	/**
	 * Start a dry run or a live run.
	 *
	 * Live runs need either a finished dry run with the same settings (preview_id, screen and
	 * ability flow) or $options['confirmed'] (WP-CLI). A backup claimed by the caller is stored
	 * in the run and written to the Jobs Log.
	 *
	 * @param array $input   Request.
	 * @param bool  $dry_run Dry run.
	 * @param array $options preview_id, confirm_site_url, confirmed (CLI), backup (claimed),
	 *                       include_key_columns (WP-CLI only), source.
	 * @return array|\WP_Error Run output.
	 */
	public function start( array $input, $dry_run, array $options = [] ) {
		$access = $this->authorize();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$request = $this->normalize( $input );
		if ( is_wp_error( $request ) ) {
			return $request;
		}
		$request['key_columns'] = 'cli' === $this->context && ! empty( $options['include_key_columns'] );
		$busy                   = $this->load();
		$own_dry                = $busy && 'dry' === $busy['mode'] && get_current_user_id() === (int) $busy['user_id'];
		if ( 'ability' === ( $options['source'] ?? '' ) && $busy && 'dry' === $busy['mode'] && ! $own_dry && 'completed' === $busy['status'] && time() - (int) $busy['updated'] < self::PREVIEW_TTL ) {
			// An agent must not throw away the dry run another administrator is about to use for Replace.
			return $this->error( 'busy_preview', __( 'Another administrator has a recent dry run on this site that a replacement may still use. Try again later.', 'import-export-by-rockstarlab' ), 409 );
		}
		if ( $busy && 'running' === $busy['status'] && ! $own_dry && time() - (int) $busy['updated'] < self::STALE_SECONDS ) {
			return $this->error( 'busy', __( 'Another search and replace is running on this site. Wait until it finishes or cancel it.', 'import-export-by-rockstarlab' ), 409 );
		}
		if ( $busy && 'running' === $busy['status'] && 'live' === $busy['mode'] ) {
			return $this->error( 'unfinished', __( 'A replacement on this site stopped before it finished. Continue or cancel it first.', 'import-export-by-rockstarlab' ), 409 );
		}
		$fingerprint = $this->fingerprint( $request );
		$site_url    = $this->touches_site_url( $request );
		if ( ! $dry_run ) {
			if ( empty( $options['confirmed'] ) ) {
				$preview = $busy && (string) ( $options['preview_id'] ?? '' ) === $busy['id'] ? $busy : null;
				if ( ! $preview || 'dry' !== $preview['mode'] || 'completed' !== $preview['status'] || $preview['fingerprint'] !== $fingerprint || get_current_user_id() !== (int) $preview['user_id'] || time() - (int) $preview['updated'] > self::PREVIEW_TTL ) {
					return $this->error( 'preview_required', __( 'Run a dry run with the same settings first, then replace.', 'import-export-by-rockstarlab' ), 409 );
				}
			}
			if ( $site_url && empty( $options['confirm_site_url'] ) ) {
				return $this->error( 'site_url', __( 'This replacement changes the site address (siteurl or home). You may be logged out and the site may open at the new address only. Confirm to continue.', 'import-export-by-rockstarlab' ), 409 );
			}
		}
		$run = [
			'id'          => 'sr_' . wp_generate_password( 12, false ),
			'mode'        => $dry_run ? 'dry' : 'live',
			'user_id'     => get_current_user_id(),
			'blog_id'     => get_current_blog_id(),
			'request'     => $request,
			'fingerprint' => $fingerprint,
			'status'      => 'running',
			'created'     => time(),
			'updated'     => time(),
			'cursor'      => [
				'table' => 0,
				'last'  => null,
			],
			'meta'        => [],
			'results'     => [],
			'examples'    => [],
			'site_url'    => $site_url,
			'backup'      => isset( $options['backup'] ) && is_array( $options['backup'] ) ? $options['backup'] : null,
			'source'      => sanitize_key( (string) ( $options['source'] ?? 'screen' ) ),
			'errors'      => 0,
			'job_id'      => 0,
		];
		foreach ( $request['tables'] as $table ) {
			$run['results'][ $table ] = [
				'rows'     => 0,
				'matched'  => 0,
				'changes'  => 0,
				'changed'  => 0,
				'skipped'  => 0,
				'failed'   => 0,
				'warning'  => '',
				'done'     => false,
				'estimate' => $this->estimate( $table ),
			];
		}
		delete_option( self::CANCEL_OPTION );
		$this->save( $run );
		return $this->output( $run );
	}

	/**
	 * Estimated row count of a table (InnoDB statistics).
	 *
	 * @param string $table Allowed table.
	 * @return int
	 */
	private function estimate( $table ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A );
		return (int) ( $row['Rows'] ?? 0 );
	}

	/**
	 * Process the run for up to STEP_SECONDS.
	 *
	 * @param string $run_id Run ID.
	 * @param float  $budget Seconds of work (CLI may pass more).
	 * @return array|\WP_Error Run output.
	 */
	public function step( $run_id, $budget = self::STEP_SECONDS ) {
		$access = $this->authorize();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$run = $this->load();
		if ( ! $run || $run['id'] !== (string) $run_id ) {
			return $this->error( 'not_found', __( 'This search and replace run no longer exists. Start it again.', 'import-export-by-rockstarlab' ), 404 );
		}
		if ( 'running' !== $run['status'] ) {
			return $this->output( $run );
		}
		if ( ! $this->lock() ) {
			return $this->error( 'locked', __( 'This run is being processed by another request. Try again in a moment.', 'import-export-by-rockstarlab' ), 409 );
		}
		try {
			$run = $this->load();
			if ( ! $run || $run['id'] !== (string) $run_id ) {
				return $this->error( 'not_found', __( 'This search and replace run no longer exists. Start it again.', 'import-export-by-rockstarlab' ), 404 );
			}
			$deadline = microtime( true ) + max( 1, (float) $budget );
			$limit    = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
			$tables   = $run['request']['tables'];
			while ( 'running' === $run['status'] && microtime( true ) < $deadline ) {
				if ( $limit > 0 && memory_get_usage( true ) > $limit * 0.7 ) {
					break;
				}
				if ( $this->cancel_requested( $run['id'] ) ) {
					$this->finish( $run, 'cancelled' );
					break;
				}
				$index = (int) $run['cursor']['table'];
				if ( ! isset( $tables[ $index ] ) ) {
					$this->finish( $run, 'completed' );
					break;
				}
				$result = $this->batch( $run, $tables[ $index ] );
				if ( is_wp_error( $result ) ) {
					$run['results'][ $tables[ $index ] ]['warning'] = $result->get_error_message();
					$this->finish( $run, 'failed' );
					break;
				}
				$run['updated'] = time();
				$this->save( $run );
			}
		} finally {
			$this->unlock();
		}
		return $this->output( $run );
	}

	/**
	 * Cancel a run. A live run keeps the rows it already changed; the Jobs Log says how many.
	 *
	 * @param string $run_id Run ID.
	 * @return array|\WP_Error
	 */
	public function cancel( $run_id ) {
		$access = $this->authorize();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$run = $this->load();
		if ( ! $run || $run['id'] !== (string) $run_id ) {
			return $this->error( 'not_found', __( 'This search and replace run no longer exists. Start it again.', 'import-export-by-rockstarlab' ), 404 );
		}
		if ( 'running' !== $run['status'] ) {
			return $this->output( $run );
		}
		// Ask first: a step that is working now stops before its next batch and records the cancel.
		update_option( self::CANCEL_OPTION, $run['id'], false );
		$until = microtime( true ) + max( 0, (float) apply_filters( 'rsl_ie_search_replace_cancel_wait', self::STEP_SECONDS * 2 + 2 ) );
		do {
			if ( $this->lock() ) {
				// No step is working: record the cancel here, under the same lock the steps use.
				try {
					$run = $this->load();
					if ( $run && $run['id'] === (string) $run_id && 'running' === $run['status'] ) {
						$this->finish( $run, 'cancelled' );
					}
				} finally {
					$this->unlock();
				}
				break;
			}
			$now = $this->load();
			if ( ! $now || $now['id'] !== (string) $run_id || 'running' !== $now['status'] ) {
				break;
			}
			if ( microtime( true ) >= $until ) {
				break;
			}
			usleep( 200000 );
		} while ( true );
		$run = $this->load();
		if ( ! $run ) {
			return $this->error( 'not_found', __( 'This search and replace run no longer exists. Start it again.', 'import-export-by-rockstarlab' ), 404 );
		}
		return $this->output( $run );
	}

	/**
	 * Whether a Cancel was asked for this run (read from the database, not the option cache).
	 *
	 * @param string $run_id Run ID.
	 * @return bool
	 */
	private function cancel_requested( $run_id ) {
		global $wpdb;
		return (string) $run_id === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::CANCEL_OPTION ) );
	}

	/**
	 * Run start to end in this process (WP-CLI, ability).
	 *
	 * @param array    $input    Request.
	 * @param bool     $dry_run  Dry run.
	 * @param array    $options  See start().
	 * @param callable $progress Called with the output after each step.
	 * @param float    $max_time Stop and return the running run after this many seconds (0: no limit).
	 * @return array|\WP_Error
	 */
	public function run( array $input, $dry_run, array $options = [], $progress = null, $max_time = 0 ) {
		$run = $this->start( $input, $dry_run, $options );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		return $this->drive( $run['run_id'], $progress, $max_time );
	}

	/**
	 * Dry run for the ability: starts one (or continues run_id) and works up to 20 seconds.
	 * Never continues or starts a live run.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function preview( array $input ) {
		$access = $this->authorize();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$run_id = isset( $input['run_id'] ) ? (string) $input['run_id'] : '';
		if ( '' !== $run_id ) {
			$run = $this->load();
			if ( ! $run || $run['id'] !== $run_id || 'dry' !== $run['mode'] ) {
				return $this->error( 'not_found', __( 'This search and replace run no longer exists. Start it again.', 'import-export-by-rockstarlab' ), 404 );
			}
			$out = $this->drive( $run_id, null, 20 );
		} else {
			$out = $this->run( $input, true, [ 'source' => 'ability' ], null, 20 );
		}
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		$keys          = [ 'run_id', 'status', 'search', 'replace', 'progress', 'rows_checked', 'rows_matched', 'replacements', 'skipped', 'site_url', 'tables', 'examples' ];
		$out           = array_intersect_key( $out, array_flip( $keys ) );
		$out['tables'] = array_map(
			static function ( $t ) {
				return array_intersect_key( $t, array_flip( [ 'table', 'rows', 'matched', 'changes', 'skipped', 'warning', 'done', 'estimate' ] ) );
			},
			$out['tables']
		);
		return $out;
	}

	/**
	 * Step a run until it ends or the time is up.
	 *
	 * @param string   $run_id   Run ID.
	 * @param callable $progress Called with the output after each step.
	 * @param float    $max_time Seconds (0: no limit).
	 * @return array|\WP_Error
	 */
	public function drive( $run_id, $progress = null, $max_time = 0 ) {
		$started = microtime( true );
		do {
			$out = $this->step( $run_id, $max_time > 0 ? min( self::STEP_SECONDS * 2, $max_time ) : self::STEP_SECONDS * 2 );
			if ( is_wp_error( $out ) ) {
				return $out;
			}
			if ( $progress ) {
				call_user_func( $progress, $out );
			}
		} while ( 'running' === $out['status'] && ( ! $max_time || microtime( true ) - $started < $max_time ) );
		return $out;
	}

	/**
	 * Columns and primary key of a table.
	 *
	 * @param string $table Allowed table.
	 * @return array{pk:string[],cols:string[]}
	 */
	private function table_meta( $table ) {
		global $wpdb;
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), ARRAY_A );
		usort(
			$keys,
			static function ( $a, $b ) {
				return (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'];
			}
		);
		$pk   = array_values(
			array_map(
				static function ( $key ) {
					return (string) $key['Column_name'];
				},
				(array) $keys
			)
		);
		$cols = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ) as $column ) {
			$field = (string) $column['Field'];
			// Text columns only: numbers, dates, enums and binary data are never changed.
			if ( in_array( $field, $pk, true ) || ! preg_match( '/^(?:var)?char|^(?:tiny|medium|long)?text|^json/i', (string) $column['Type'] ) ) {
				continue;
			}
			$cols[] = $field;
		}
		return [
			'pk'   => $pk,
			'cols' => $cols,
		];
	}

	/**
	 * Process one batch of one table and move the cursor.
	 *
	 * @param array  $run   Run, changed in place.
	 * @param string $table Table.
	 * @return true|\WP_Error
	 */
	private function batch( array &$run, $table ) {
		global $wpdb;
		$request = $run['request'];
		$result  = &$run['results'][ $table ];
		if ( ! isset( $run['meta'][ $table ] ) ) {
			$run['meta'][ $table ] = $this->table_meta( $table );
		}
		$meta = $run['meta'][ $table ];
		$cols = $meta['cols'];
		if ( $request['skip_guid'] && $table === $wpdb->posts ) {
			$cols = array_values( array_diff( $cols, [ 'guid' ] ) );
		}
		if ( empty( $request['key_columns'] ) ) {
			$cols = array_values( array_diff( $cols, $table === $wpdb->users ? array_merge( self::KEY_COLUMNS, self::USER_KEY_COLUMNS ) : self::KEY_COLUMNS ) );
		}
		if ( ! $meta['pk'] || ! $cols ) {
			if ( ! $meta['pk'] ) {
				$result['warning'] = __( 'Skipped: the table has no primary key, so its rows cannot be changed one by one.', 'import-export-by-rockstarlab' );
			}
			$this->next_table( $run );
			return true;
		}
		$pk    = $meta['pk'];
		$size  = max( 50, (int) apply_filters( 'rsl_ie_search_replace_batch_rows', self::BATCH_ROWS ) );
		$after = $run['cursor']['last'];
		// 1. The next primary keys (index only, cheap even on a large table).
		$sql  = 'SELECT ' . $this->ident_list( $pk ) . ' FROM %i';
		$args = array_merge( $pk, [ $table ] );
		if ( null !== $after ) {
			$sql .= ' WHERE ' . $this->compare( $pk, '>' );
			$args = array_merge( $args, $pk, $after );
		}
		$sql .= ' ORDER BY ' . $this->ident_list( $pk ) . ' LIMIT %d';
		$args = array_merge( $args, $pk, [ $size ] );
		$keys = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built from %i/%s placeholders only.
		if ( $wpdb->last_error ) {
			return $this->error( 'db', $wpdb->last_error, 500 );
		}
		if ( ! $keys ) {
			$this->next_table( $run );
			return true;
		}
		$first = $keys[0];
		$last  = $keys[ count( $keys ) - 1 ];
		// 2. Rows of that key range that contain the text (the database pre-filters, PHP decides).
		$likes = [];
		$largs = [];
		foreach ( $this->needles( $request ) as $needle ) {
			$like = '%' . $wpdb->esc_like( $needle ) . '%';
			if ( ! $request['case_sensitive'] ) {
				// Upper and lower case letters have different \uXXXX codes: any code passes here.
				$like = preg_replace( '/(\\\\\\\\u)[0-9a-f]{4}/i', '$1____', $like );
			}
			foreach ( $cols as $col ) {
				$likes[] = $request['case_sensitive'] ? '%i LIKE %s' : 'LOWER(%i) LIKE %s';
				$largs[] = $col;
				$largs[] = $like;
			}
		}
		$select = array_merge( $pk, $cols );
		if ( $table === $wpdb->options && ! in_array( 'option_name', $select, true ) ) {
			$select[] = 'option_name';
		}
		$sql  = 'SELECT ' . $this->ident_list( $select ) . ' FROM %i WHERE ' . $this->compare( $pk, '>=' ) . ' AND ' . $this->compare( $pk, '<=' ) . ' AND (' . implode( ' OR ', $likes ) . ')';
		$args = array_merge( $select, [ $table ], $pk, $first, $pk, $last, $largs );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built from %i/%s placeholders only.
		if ( $wpdb->last_error ) {
			return $this->error( 'db', $wpdb->last_error, 500 );
		}
		foreach ( (array) $rows as $row ) {
			if ( $table === $wpdb->options && 0 === strpos( (string) $row['option_name'], 'rsl_ie_' ) ) {
				// This plugin's own settings: keys, tokens, encrypted server passwords, run state.
				continue;
			}
			$changes = [];
			foreach ( $cols as $col ) {
				if ( null === $row[ $col ] ) {
					continue;
				}
				$count   = 0;
				$skipped = '';
				$new     = Serialized::replace( $row[ $col ], $request['search'], $request['replace'], $request['case_sensitive'], $count, $skipped );
				if ( '' !== $skipped ) {
					++$result['skipped'];
				}
				if ( $count < 1 || $new === $row[ $col ] ) {
					continue;
				}
				$changes[ $col ]    = $new;
				$result['changes'] += $count;
				if ( count( $run['examples'] ) < self::MAX_EXAMPLES ) {
					$run['examples'][] = $this->example( $table, $col, $pk, $row, $row[ $col ], $new, $request );
				}
				if ( $table === $wpdb->options && in_array( $row['option_name'], [ 'siteurl', 'home' ], true ) ) {
					$run['site_url'] = true;
				}
			}
			if ( ! $changes ) {
				continue;
			}
			++$result['matched'];
			if ( 'live' !== $run['mode'] ) {
				continue;
			}
			$where = [];
			foreach ( $pk as $key ) {
				$where[ $key ] = $row[ $key ];
			}
			$updated = $wpdb->update( $table, $changes, $where, array_fill( 0, count( $changes ), '%s' ), array_fill( 0, count( $where ), '%s' ) );
			if ( false === $updated ) {
				++$result['failed'];
				++$run['errors'];
				continue;
			}
			++$result['changed'];
			if ( $table === $wpdb->options ) {
				wp_cache_delete( (string) $row['option_name'], 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
		}
		$result['rows']       += count( $keys );
		$run['cursor']['last'] = array_values( $last );
		if ( count( $keys ) < $size ) {
			$this->next_table( $run );
		}
		return true;
	}

	/**
	 * Move to the next table.
	 *
	 * @param array $run Run.
	 * @return void
	 */
	private function next_table( array &$run ) {
		$tables = $run['request']['tables'];
		$index  = (int) $run['cursor']['table'];
		if ( isset( $tables[ $index ] ) ) {
			$run['results'][ $tables[ $index ] ]['done'] = true;
		}
		$run['cursor'] = [
			'table' => $index + 1,
			'last'  => null,
		];
	}

	/**
	 * Texts the database pre-filter looks for (plain and JSON-escaped).
	 *
	 * @param array $request Request.
	 * @return string[]
	 */
	private function needles( array $request ) {
		$needles = array_merge( [ $request['search'] ], array_values( Serialized::json_spellings( $request['search'] ) ) );
		if ( ! $request['case_sensitive'] ) {
			$needles = array_map(
				static function ( $needle ) {
					return function_exists( 'mb_strtolower' ) ? mb_strtolower( $needle, 'UTF-8' ) : strtolower( $needle );
				},
				$needles
			);
		}
		return array_values( array_unique( $needles ) );
	}

	/**
	 * "%i, %i" for a column list (the names are passed to prepare()).
	 *
	 * @param string[] $cols Columns.
	 * @return string
	 */
	private function ident_list( array $cols ) {
		return implode( ', ', array_fill( 0, count( $cols ), '%i' ) );
	}

	/**
	 * Row comparison on the primary key: (%i, %i) > (%s, %s).
	 *
	 * @param string[] $pk Key columns.
	 * @param string   $op Operator.
	 * @return string
	 */
	private function compare( array $pk, $op ) {
		$cols = implode( ', ', array_fill( 0, count( $pk ), '%i' ) );
		$vals = implode( ', ', array_fill( 0, count( $pk ), '%s' ) );
		return 1 === count( $pk ) ? "%i $op %s" : "($cols) $op ($vals)";
	}

	/**
	 * One "before → after" example around the first match.
	 *
	 * @param string $table   Table.
	 * @param string $col     Column.
	 * @param array  $pk      Key columns.
	 * @param array  $row     Row.
	 * @param string $before  Old value.
	 * @param string $after   New value.
	 * @param array  $request Request.
	 * @return array
	 */
	private function example( $table, $col, array $pk, array $row, $before, $after, array $request ) {
		$key = [];
		foreach ( $pk as $name ) {
			$key[] = $name . '=' . $row[ $name ];
		}
		if ( isset( $row['option_name'] ) ) {
			$key[] = 'option_name=' . $row['option_name'];
		}
		// Page builders store letters as \u041f: show them readable.
		if ( preg_match( '/^\s*[\[{]/', $before ) ) {
			$readable = static function ( $text ) {
				return (string) preg_replace_callback(
					'/(?<!\\\\)(?:\\\\u(?!00[0-7])[0-9a-f]{4})+/i',
					static function ( $m ) {
						$letters = json_decode( '"' . $m[0] . '"' );
						return is_string( $letters ) ? $letters : $m[0];
					},
					$text
				);
			};
			$before   = $readable( $before );
			$after    = $readable( $after );
		}
		// Long values: the same window of both values, from just before the first difference.
		$same = 0;
		$max  = min( strlen( $before ), strlen( $after ) );
		while ( $same < $max && $before[ $same ] === $after[ $same ] ) {
			++$same;
		}
		$start = max( 0, $same - self::EXAMPLE_CONTEXT );
		$width = self::EXAMPLE_CONTEXT * 2 + max( strlen( $request['search'] ), strlen( $request['replace'] ) ) + 20;
		$cut   = static function ( $text ) use ( $start, $width ) {
			$part = substr( $text, $start, $width );
			// The window counts bytes: drop a letter cut in half at either end.
			if ( $start > 0 ) {
				$part = preg_replace( '/^[\x80-\xBF]{1,3}/', '', $part );
			}
			if ( $start + $width < strlen( $text ) ) {
				$part = preg_replace( '/(?:[\xC0-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF7][\x80-\xBF]{0,2})$/D', '', $part );
			}
			if ( function_exists( 'mb_scrub' ) ) {
				$part = mb_scrub( $part, 'UTF-8' );
			}
			return ( $start > 0 ? '…' : '' ) . $part . ( $start + $width < strlen( $text ) ? '…' : '' );
		};
		return [
			'table'  => $table,
			'column' => $col,
			'key'    => implode( ', ', $key ),
			'before' => $cut( $before ),
			'after'  => $cut( $after ),
			'length' => strlen( $before ),
		];
	}

	/**
	 * End a run: status, totals, Jobs Log entry for live runs, caches.
	 *
	 * @param array  $run    Run.
	 * @param string $status completed, cancelled or failed.
	 * @return void
	 */
	private function finish( array &$run, $status ) {
		$run['status']  = $status;
		$run['updated'] = time();
		delete_option( self::CANCEL_OPTION );
		if ( 'live' === $run['mode'] && empty( $run['job_id'] ) ) {
			wp_cache_flush();
			$run['job_id'] = $this->log_job( $run );
		}
		$this->save( $run );
	}

	/**
	 * Jobs Log entry of a live run with totals by table.
	 *
	 * @param array $run Run.
	 * @return int Job ID or 0.
	 */
	private function log_job( array $run ) {
		$request = $run['request'];
		$totals  = $this->totals( $run );
		$status  = $run['status'];
		$now     = current_time( 'mysql' );
		$id      = rsl_ie()->Model->job->create(
			[
				/* translators: 1: text found, 2: replacement. */
				'job_name'        => substr( sprintf( __( 'Search & Replace: %1$s → %2$s', 'import-export-by-rockstarlab' ), $request['search'], $request['replace'] ), 0, 250 ),
				'user_id'         => (int) $run['user_id'],
				'type'            => 'import',
				'data_type'       => 'search_replace',
				'file_format'     => 'db',
				'status'          => $status,
				'total_items'     => $this->total_rows( $run ),
				'processed_items' => $totals['rows'],
				'success_items'   => $totals['changed'],
				'failed_items'    => $totals['failed'],
				'progress'        => $this->percent( $run ),
				'parameters'      => wp_json_encode(
					[
						'search'         => $request['search'],
						'replace'        => $request['replace'],
						'tables'         => $request['tables'],
						'case_sensitive' => $request['case_sensitive'],
						'skip_guid'      => $request['skip_guid'],
						'source'         => $run['source'],
					]
				),
				'result'          => wp_json_encode(
					[
						'search_replace' => true,
						'replacements'   => $totals['changes'],
						'rows_changed'   => $totals['changed'],
						'rows_checked'   => $totals['rows'],
						'tables'         => array_map(
							static function ( $r ) {
								return array_intersect_key( $r, array_flip( [ 'rows', 'matched', 'changes', 'changed', 'skipped', 'failed', 'warning', 'done' ] ) );
							},
							$run['results']
						),
					]
				),
				'started_at'      => wp_date( 'Y-m-d H:i:s', (int) $run['created'] ),
				'completed_at'    => $now,
				'created_at'      => wp_date( 'Y-m-d H:i:s', (int) $run['created'] ),
				'updated_at'      => $now,
			]
		);
		if ( ! $id || is_wp_error( $id ) ) {
			return 0;
		}
		if ( $run['backup'] ) {
			Job_Log::write( (int) $id, 'info', $this->backup_line( $run['backup'] ) );
		} else {
			Job_Log::write( (int) $id, 'warning', __( 'No backup was made before this replacement.', 'import-export-by-rockstarlab' ) );
		}
		Job_Log::write(
			(int) $id,
			'info',
			sprintf(
				/* translators: 1: text found, 2: replacement, 3: yes/no, 4: yes/no. */
				__( 'Replace "%1$s" with "%2$s". Match case: %3$s. Skip the guid column: %4$s.', 'import-export-by-rockstarlab' ),
				$request['search'],
				$request['replace'],
				$request['case_sensitive'] ? __( 'yes', 'import-export-by-rockstarlab' ) : __( 'no', 'import-export-by-rockstarlab' ),
				$request['skip_guid'] ? __( 'yes', 'import-export-by-rockstarlab' ) : __( 'no', 'import-export-by-rockstarlab' )
			)
		);
		// One line per table with changes, warnings or failures; quiet tables are only counted,
		// so a run over 300 tables does not bury the few that matter.
		$quiet     = 0;
		$unchecked = 0;
		foreach ( $run['results'] as $table => $r ) {
			if ( ! $r['changed'] && ! $r['changes'] && ! $r['failed'] && ! $r['skipped'] && '' === (string) $r['warning'] ) {
				if ( $r['done'] ) {
					++$quiet;
				} else {
					++$unchecked;
				}
				continue;
			}
			$line = sprintf(
				/* translators: 1: table, 2: rows changed, 3: replacements, 4: rows checked. */
				__( '%1$s: %2$s rows changed, %3$s replacements, %4$s rows checked.', 'import-export-by-rockstarlab' ),
				$table,
				number_format_i18n( $r['changed'] ),
				number_format_i18n( $r['changes'] ),
				number_format_i18n( $r['rows'] )
			);
			if ( $r['failed'] ) {
				/* translators: %s: number of rows. */
				$line .= ' ' . sprintf( __( '%s rows could not be saved.', 'import-export-by-rockstarlab' ), number_format_i18n( $r['failed'] ) );
			}
			if ( $r['skipped'] ) {
				/* translators: %s: number of values. */
				$line .= ' ' . sprintf( __( '%s values left unchanged (unreadable serialized data, custom-serialized objects or encrypted secrets).', 'import-export-by-rockstarlab' ), number_format_i18n( $r['skipped'] ) );
			}
			if ( ! $r['done'] ) {
				$line .= ' ' . __( 'Not finished.', 'import-export-by-rockstarlab' );
			}
			Job_Log::write( (int) $id, $r['warning'] || $r['failed'] ? 'warning' : 'info', $line . ( $r['warning'] ? ' ' . $r['warning'] : '' ) );
		}
		if ( $quiet ) {
			/* translators: %s: number of tables. */
			Job_Log::write( (int) $id, 'info', sprintf( _n( '%s other table was checked: no matches.', '%s other tables were checked: no matches.', $quiet, 'import-export-by-rockstarlab' ), number_format_i18n( $quiet ) ) );
		}
		if ( $unchecked ) {
			/* translators: %s: number of tables. */
			Job_Log::write( (int) $id, 'warning', sprintf( _n( '%s table was not checked: the run stopped first.', '%s tables were not checked: the run stopped first.', $unchecked, 'import-export-by-rockstarlab' ), number_format_i18n( $unchecked ) ) );
		}
		if ( 'cancelled' === $run['status'] ) {
			Job_Log::write( (int) $id, 'warning', __( 'Cancelled. Rows changed before the cancel keep the new text; restore the backup to undo them.', 'import-export-by-rockstarlab' ) );
		}
		return (int) $id;
	}

	/**
	 * Jobs Log line about the backup made before this replacement.
	 *
	 * @param array $backup Claimed backup (provider, backup_id, completed_at, components).
	 * @return string
	 */
	private function backup_line( array $backup ) {
		return sprintf(
			/* translators: 1: backup plugin, 2: backup set ID, 3: date and time. */
			__( 'Backup before search and replace made with %1$s: backup set %2$s, finished %3$s, contains: database.', 'import-export-by-rockstarlab' ),
			'updraftplus' === ( $backup['provider'] ?? '' ) ? 'UpdraftPlus' : (string) ( $backup['provider'] ?? '' ),
			(string) ( $backup['backup_id'] ?? '' ),
			wp_date( 'Y-m-d H:i:s', (int) ( $backup['completed_at'] ?? time() ) )
		);
	}

	/**
	 * Sums over all tables.
	 *
	 * @param array $run Run.
	 * @return array{rows:int,matched:int,changes:int,changed:int,failed:int,skipped:int,estimate:int}
	 */
	private function totals( array $run ) {
		$sum = array_fill_keys( [ 'rows', 'matched', 'changes', 'changed', 'failed', 'skipped', 'estimate' ], 0 );
		foreach ( $run['results'] as $r ) {
			foreach ( $sum as $key => $value ) {
				$sum[ $key ] = $value + (int) $r[ $key ];
			}
		}
		return $sum;
	}

	/**
	 * Share of the work done, in percent: 100 when completed, at most 99 while running, and the
	 * real share for a cancelled or failed run.
	 *
	 * @param array $run Run.
	 * @return int
	 */
	private function percent( array $run ) {
		if ( 'completed' === $run['status'] ) {
			return 100;
		}
		$estimate = 0;
		$checked  = 0;
		foreach ( $run['results'] as $r ) {
			$estimate += (int) $r['estimate'];
			$checked  += $r['done'] ? max( (int) $r['rows'], (int) $r['estimate'] ) : (int) $r['rows'];
		}
		if ( $estimate <= 0 && $checked <= 0 ) {
			return 0;
		}
		$share = (int) floor( $checked * 100 / max( 1, $estimate, $checked ) );
		return 'running' === $run['status'] ? min( 99, $share ) : min( 100, $share );
	}

	/**
	 * Rows the run covers: rows checked, or the estimate of all tables while it is unfinished.
	 *
	 * @param array $run Run.
	 * @return int
	 */
	private function total_rows( array $run ) {
		$total = 0;
		foreach ( $run['results'] as $r ) {
			$total += $r['done'] ? (int) $r['rows'] : max( (int) $r['rows'], (int) $r['estimate'] );
		}
		return $total;
	}

	/**
	 * Run as returned to the screen, CLI and ability.
	 *
	 * @param array $run Run.
	 * @return array
	 */
	private function output( array $run ) {
		$totals = $this->totals( $run );
		$tables = [];
		foreach ( $run['results'] as $table => $r ) {
			$tables[] = [ 'table' => $table ] + $r;
		}
		$progress = $this->percent( $run );
		return [
			'run_id'       => $run['id'],
			'mode'         => $run['mode'],
			'status'       => $run['status'],
			'stale'        => 'running' === $run['status'] && time() - (int) $run['updated'] >= self::STALE_SECONDS,
			'search'       => $run['request']['search'],
			'replace'      => $run['request']['replace'],
			'options'      => [
				'tables'         => $run['request']['tables'],
				'case_sensitive' => $run['request']['case_sensitive'],
				'skip_guid'      => $run['request']['skip_guid'],
			],
			'progress'     => $progress,
			'rows_checked' => $totals['rows'],
			'rows_matched' => $totals['matched'],
			'replacements' => $totals['changes'],
			'rows_changed' => $totals['changed'],
			'rows_failed'  => $totals['failed'],
			'skipped'      => $totals['skipped'],
			'tables'       => $tables,
			'examples'     => $run['examples'],
			'site_url'     => (bool) $run['site_url'],
			'job_id'       => (int) $run['job_id'],
			'created'      => (int) $run['created'],
			'mine'         => get_current_user_id() === (int) $run['user_id'],
		];
	}

	/**
	 * Load the run of this site.
	 *
	 * @return array|null
	 */
	private function load() {
		wp_cache_delete( self::RUN_OPTION, 'options' );
		$run = get_option( self::RUN_OPTION, null );
		return is_array( $run ) && isset( $run['id'], $run['request'] ) ? $run : null;
	}

	/**
	 * Save the run of this site.
	 *
	 * @param array $run Run.
	 * @return void
	 */
	private function save( array $run ) {
		update_option( self::RUN_OPTION, $run, false );
	}

	/**
	 * Take the processing lock (atomic insert; a lock older than a minute is broken).
	 *
	 * @return bool
	 */
	private function lock() {
		global $wpdb;
		$now = time();
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, self::LOCK_OPTION, (string) $now ) ) ) {
			return true;
		}
		$held = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_OPTION ) );
		if ( $now - $held > 60 ) {
			return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, (string) $now, self::LOCK_OPTION, (string) $held ) );
		}
		return false;
	}

	/**
	 * Release the processing lock.
	 *
	 * @return void
	 */
	private function unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, [ 'option_name' => self::LOCK_OPTION ] );
		wp_cache_delete( self::LOCK_OPTION, 'options' );
	}
}
