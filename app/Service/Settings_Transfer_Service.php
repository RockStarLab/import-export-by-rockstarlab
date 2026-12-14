<?php
/**
 * Settings file: move plugin settings from one site to another.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Abilities\Access_Policy;
use RockStarLab\ImportExport\Abilities\Execution_Context;
use RockStarLab\ImportExport\Helper\Admin_Menu_Settings;
use RockStarLab\ImportExport\Helper\Button_Location_Settings;
use RockStarLab\ImportExport\Helper\Pro_Addon;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and applies the settings file (Plugin Options → Settings → Transfer settings).
 *
 * The file is untrusted input: only the sections below are read, every item goes through
 * the service that the admin screens use (same validation, same limits), and nothing in
 * the file names an option, a class or code. Passwords, tokens and keys are never written
 * to the file; Content Sync connections and the AI key are not part of it.
 * Schedules and triggers arrive paused, so loading a file cannot start an import.
 */
class Settings_Transfer_Service {
	/** File type marker. */
	const FORMAT = 'rsl-ie-settings';

	/** Format version this plugin writes and reads. */
	const VERSION = 1;

	/** Largest accepted file. */
	const MAX_BYTES = 5242880;

	/** Most items read from one list section. */
	const MAX_ITEMS = 500;

	/** Sections FREE reads; anything else is skipped unless an add-on handles it. */
	const SECTIONS = [ 'general', 'notifications', 'mapping_templates', 'remote_servers', 'source_jobs', 'schedules', 'triggers' ];

	/** Sections written by the PRO add-on (skipped with a note when it is not active). */
	const PRO_SECTIONS = [ 'functions' ];

	/** Import request keys that make up a job definition (no file paths, IDs or run state). */
	const IMPORT_KEYS = [ 'import_type', 'format', 'delimiter', 'encoding', 'mapping', 'options', 'source_url', 'file_name' ];

	/** Export request keys that make up a job definition. */
	const EXPORT_KEYS = [ 'export_type', 'format', 'options', 'filters', 'dynamic_filters', 'fields', 'custom_fields', 'field_functions', 'format_options' ];

	/**
	 * Section-wide results of one apply: new server IDs and new source jobs by file reference.
	 *
	 * @var array
	 */
	private $servers = [];

	/**
	 * Source jobs created in this apply, by file reference (ID or \WP_Error).
	 *
	 * @var array
	 */
	private $jobs = [];

	/**
	 * Created source jobs that a schedule or trigger now uses, by file reference.
	 *
	 * @var array
	 */
	private $used = [];

	/**
	 * Import file of each created source job, by file reference.
	 *
	 * @var array
	 */
	private $job_files = [];

	/*
	 * ---------------------------------------------------------------------
	 * Download
	 * ---------------------------------------------------------------------
	 */

	/**
	 * The settings file of the current site (current subsite on multisite).
	 *
	 * @return array|\WP_Error
	 */
	public function export() {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$sections = [
			'general'           => $this->export_general(),
			'notifications'     => $this->export_notifications(),
			'mapping_templates' => $this->export_templates(),
			'remote_servers'    => $this->export_servers(),
		];
		$schedules = $this->export_schedules();
		$triggers  = $this->export_triggers();
		$refs      = array_unique( array_merge( array_column( $schedules, 'source_job' ), array_column( $triggers, 'source_job' ) ) );
		$sections['source_jobs'] = [];
		foreach ( $refs as $ref ) {
			$sections['source_jobs'][] = $this->export_job( (int) $ref );
		}
		$sections['schedules'] = $schedules;
		$sections['triggers']  = $triggers;

		/**
		 * Add sections to the settings file (the PRO add-on adds "functions").
		 *
		 * Sections must not contain passwords, tokens or keys; a section in which secret_in()
		 * finds a web address with a login, key or token is left out whole, so check items
		 * yourself and leave out only those. A section is read on the other site only by a
		 * handler registered with rsl_ie_settings_transfer_handlers.
		 *
		 * @param array $sections Sections keyed by name.
		 */
		$extra = apply_filters( 'rsl_ie_settings_transfer_sections', [] );
		foreach ( is_array( $extra ) ? $extra : [] as $name => $data ) {
			$name = sanitize_key( (string) $name );
			// A section that holds a login, key or token in a web address is left out.
			if ( '' !== $name && ! isset( $sections[ $name ] ) && '' === self::secret_in( $data ) ) {
				$sections[ $name ] = $data;
			}
		}

		return [
			'format'         => self::FORMAT,
			'format_version' => self::VERSION,
			'created_at'     => gmdate( 'c' ),
			'source'         => [
				'site_url'       => '' === self::secret_in( home_url( '/' ) ) ? home_url( '/' ) : (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . (string) wp_parse_url( home_url(), PHP_URL_HOST ) . '/',
				'site_name'      => self::without_secrets( get_bloginfo( 'name' ) ),
				'plugin_version' => defined( 'RSL_IE_VERSION' ) ? RSL_IE_VERSION : '',
				'pro_version'    => defined( 'RSL_IE_PRO_VERSION' ) && Pro_Addon::is_pro_active() ? RSL_IE_PRO_VERSION : '',
				'multisite'      => is_multisite(),
			],
			'sections'       => $sections,
		];
	}

	/**
	 * File name for the download.
	 *
	 * @return string
	 */
	public static function file_name() {
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$site = sanitize_file_name( $host . ( '' !== $path ? '-' . str_replace( '/', '-', $path ) : '' ) );
		return 'import-export-settings-' . ( '' !== $site ? $site . '-' : '' ) . gmdate( 'Y-m-d' ) . '.json';
	}

	/**
	 * Menu, list and button settings.
	 *
	 * @return array
	 */
	private function export_general() {
		$settings = ( new Settings_Service() )->execute( 'settings-get' );
		if ( is_wp_error( $settings ) ) {
			return [];
		}
		$out = [
			'visible_items'           => array_values( $settings['visible_items'] ),
			'show_tree_action'        => (bool) $settings['show_tree_action'],
			'export_button_locations' => array_values( $settings['export_button_locations'] ),
			'sync_button_locations'   => array_values( $settings['sync_button_locations'] ),
		];
		// The default title follows the language of each site; only a custom title is carried.
		if ( Admin_Menu_Settings::default_menu_title() !== $settings['menu_title'] ) {
			$out = [ 'menu_title' => $settings['menu_title'] ] + $out;
		}
		return $out;
	}

	/**
	 * Notification settings without the Slack and webhook addresses or the signing secret.
	 *
	 * Both addresses carry access tokens (the screen shows them masked), so they stay here.
	 *
	 * @return array
	 */
	private function export_notifications() {
		$service = new Job_Notification_Service();
		$s       = $service->settings();
		$raw     = get_option( Job_Notification_Service::OPTION, [] );
		$raw     = is_array( $raw ) ? $raw : [];
		$out     = [
			'enabled'   => (bool) $s['enabled'],
			'when'      => (string) $s['when'],
			'job_types' => array_values( (array) $s['job_types'] ),
			'email'     => [
				'enabled'       => (bool) $s['email']['enabled'],
				'recipients'    => array_values( (array) $s['email']['recipients'] ),
				'attach_export' => ! empty( $s['email']['attach_export'] ),
			],
			'slack'     => [ 'enabled' => (bool) $s['slack']['enabled'] ],
			'webhook'   => [ 'enabled' => (bool) $s['webhook']['enabled'] ],
		];
		// Unedited texts stay empty in the option and follow the language of each site.
		foreach ( [ 'subject', 'message' ] as $key ) {
			if ( isset( $raw[ $key ] ) && '' !== trim( (string) $raw[ $key ] ) && '' === self::secret_in( (string) $s[ $key ] ) ) {
				$out[ $key ] = (string) $s[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Mapping templates.
	 *
	 * @return array
	 */
	private function export_templates() {
		$service = new Mapping_Template_Service();
		$out     = [];
		foreach ( $service->listing() as $row ) {
			$template = $service->get( $row['template_id'] );
			if ( is_wp_error( $template ) ) {
				continue;
			}
			$item = [
				'name'        => $template['name'],
				'import_type' => $template['import_type'],
				'mapping'     => array_values( $template['mapping'] ),
				'options'     => $template['options'],
				'parser'      => $template['parser'],
			];
			// A template whose values hold a login, key or token is listed by name only.
			$secret = self::secret_in( $item );
			if ( '' !== $secret ) {
				$item = [
					'name'        => '' === self::secret_in( $template['name'] ) ? $template['name'] : __( 'Mapping template', 'import-export-by-rockstarlab' ),
					'import_type' => $template['import_type'],
					'unavailable' => $secret,
				];
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * FTP, FTPS and SFTP servers without passwords or host keys.
	 *
	 * @return array
	 */
	private function export_servers() {
		$out = [];
		foreach ( Remote_File_Service::servers() as $server ) {
			$out[] = [
				'ref'      => (string) $server['id'],
				'label'    => self::without_secrets( (string) $server['label'] ),
				'protocol' => (string) $server['protocol'],
				'host'     => (string) $server['host'],
				'port'     => (int) $server['port'],
				'username' => (string) $server['username'],
				'passive'  => (bool) $server['passive'],
			];
		}
		return $out;
	}

	/**
	 * Schedules with their timing in their own time zone.
	 *
	 * @return array
	 */
	private function export_schedules() {
		$service = new Schedule_Service();
		$out     = [];
		for ( $page = 1; $page <= 50; $page++ ) {
			$list = $service->execute(
				'schedule-list',
				[
					'page'     => $page,
					'per_page' => 100,
				]
			);
			if ( is_wp_error( $list ) ) {
				break;
			}
			foreach ( $list['schedules'] as $row ) {
				try {
					$zone = new \DateTimeZone( $row['timezone'] );
				} catch ( \Exception $error ) {
					$zone = wp_timezone();
				}
				$out[] = [
					'name'          => self::without_secrets( $row['name'] ),
					'schedule_type' => $row['schedule_type'],
					'recurrence'    => $row['recurrence'],
					'start_at'      => wp_date( 'Y-m-d\TH:i', strtotime( $row['start_at_gmt'] . ' UTC' ), $zone ),
					'timezone'      => $zone->getName(),
					'changed_only'  => (bool) $row['changed_only'],
					'source_job'    => (int) $row['source_job_id'],
				];
			}
			if ( empty( $list['more'] ) ) {
				break;
			}
		}
		return array_reverse( $out );
	}

	/**
	 * Triggers without tokens.
	 *
	 * @return array
	 */
	private function export_triggers() {
		$list = ( new Trigger_Service() )->execute( 'trigger-list' );
		$out  = [];
		foreach ( is_wp_error( $list ) ? [] : $list['triggers'] as $t ) {
			$out[] = [
				'name'           => self::without_secrets( $t['name'] ),
				'event'          => $t['event'],
				'post_types'     => array_values( $t['post_types'] ),
				'delay'          => (int) $t['delay'],
				'allow_file_url' => (bool) $t['allow_file_url'],
				'settings'       => (array) ( $t['settings'] ?? [] ),
				'source_job'     => (int) $t['source_job_id'],
			];
			if ( ! $out[ count( $out ) - 1 ]['settings'] ) {
				unset( $out[ count( $out ) - 1 ]['settings'] );
			}
		}
		return $out;
	}

	/**
	 * The definition of a schedule or trigger source job, or why it cannot travel.
	 *
	 * Imports travel when they download their file from a URL or a saved server; the
	 * file itself does not travel (each run downloads the current one). Exports travel
	 * with their settings. Uploaded files and other job kinds stay on this site.
	 *
	 * @param int $id Job ID.
	 * @return array
	 */
	private function export_job( $id ) {
		$job  = rsl_ie()->Model->job->find( $id );
		$base = [ 'ref' => (int) $id ];
		if ( ! $job ) {
			return $base + [ 'unavailable' => 'missing' ];
		}
		$params = json_decode( (string) $job->parameters, true );
		$input  = json_decode( (string) ( $job->request_payload ?? '' ), true );
		$input  = is_array( $input ) ? $input : ( is_array( $params ) ? $params : [] );
		if ( in_array( $job->type, [ 'content_sync_push', 'content_sync_pull', 'sync_background' ], true ) ) {
			return $base + [ 'unavailable' => 'content_sync' ];
		}
		if ( ! Job_Service::supports( $job ) || ! is_array( $params ) || ! empty( $params['dry_run'] ) ) {
			return $base + [ 'unavailable' => 'unsupported' ];
		}
		if ( 'import' === $job->type ) {
			$url = (string) ( $params['source_url'] ?? $input['source_url'] ?? '' );
			if ( '' === $url ) {
				return $base + [ 'unavailable' => 'uploaded_file' ];
			}
			$definition               = array_intersect_key( $input, array_flip( self::IMPORT_KEYS ) );
			$definition['source_url'] = $url;
			$kind                     = 'import';
		} else {
			$url        = '';
			$definition = array_intersect_key( $input, array_flip( self::EXPORT_KEYS ) );
			$kind       = 'export';
		}
		$name = (string) ( $job->job_name ?? '' );
		// Nothing that can act as a login, key or token leaves the site: when the address or any
		// other value of the job looks like one, only the reason and the host go to the file.
		$secret = self::secret_in( [ $definition, $name ] );
		if ( '' !== $secret ) {
			$host = '' !== $url && ! Remote_File_Service::is_remote( $url ) ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
			return $base + [
				'unavailable' => $secret,
				'source'      => '' === $url ? 'export' : ( Remote_File_Service::is_remote( $url ) ? 'server' : 'url' ),
				'host'        => preg_match( '/^[a-z0-9.\-]+$/', $host ) ? $host : '',
			];
		}
		return $base + [
			'name'       => $name,
			'kind'       => $kind,
			'definition' => $definition,
		];
	}

	/**
	 * Why a value cannot go into a settings file: it holds a web address with a login, parameters,
	 * a fragment, a private share link or a part that looks like a key, or a key-like feed name.
	 *
	 * @param mixed $value Value, searched recursively (keys and strings).
	 * @return string '' or a reason: url_login, url_query, url_share, url_secret_path, secret_value.
	 */
	public static function secret_in( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$found = self::secret_in( is_string( $key ) ? $key : '' );
				if ( '' === $found && 'public_feed' === $key && is_string( $item ) && self::token_like( $item ) ) {
					$found = 'secret_value';
				}
				// An HTTP POST destination: its address (a Zapier or Make address works as a key) and the authorization header (stored reference or typed value).
				if ( '' === $found && in_array( $key, [ 'http_post_url', 'http_post_secret', 'http_post_header_value' ], true ) && is_scalar( $item ) && '' !== (string) $item ) {
					$found = 'secret_value';
				}
				if ( '' === $found ) {
					$found = self::secret_in( $item );
				}
				if ( '' !== $found ) {
					return $found;
				}
			}
			return '';
		}
		if ( ! is_string( $value ) || false === strpos( $value, '//' ) ) {
			return '';
		}
		foreach ( self::urls_in( $value ) as $url ) {
			$reason = self::secret_in_url( $url );
			if ( '' !== $reason ) {
				return $reason;
			}
		}
		return '';
	}

	/**
	 * A name or text without the web addresses that hold a login, key or token: each such
	 * address is replaced with its host, so "Feed https://TOKEN@host/f.csv" becomes "Feed host".
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function without_secrets( $text ) {
		$text = (string) $text;
		if ( '' === self::secret_in( $text ) ) {
			return $text;
		}
		$text = (string) preg_replace_callback(
			self::URL_PATTERN,
			static function ( $m ) {
				$url = 0 === strpos( $m[0], '//' ) ? 'http:' . $m[0] : $m[0];
				if ( '' === self::secret_in_url( $url ) ) {
					return $m[0];
				}
				$host = (string) preg_replace( '/^.*@/s', '', self::authority( $url ) );
				return preg_match( '/^[a-z0-9.\-]+(:\d+)?$/i', $host ) ? strtolower( $host ) : '…';
			},
			$text
		);
		// Whatever the pattern could not take apart stays out.
		return '' === self::secret_in( $text ) ? $text : '…';
	}

	/** Web addresses with a scheme (https://…) or without one (//host/…). */
	const URL_PATTERN = '#(?<![a-z0-9+.\-])[a-z][a-z0-9+.\-]*://[^\s"\'<>]+|(?<![a-z0-9+.\-:/])//[^\s"\'<>/][^\s"\'<>]*#i';

	/**
	 * Web addresses in a text; an address without a scheme gets http: in front.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function urls_in( $text ) {
		if ( ! preg_match_all( self::URL_PATTERN, (string) $text, $matches ) ) {
			return [];
		}
		$out = [];
		foreach ( $matches[0] as $url ) {
			$out[] = 0 === strpos( $url, '//' ) ? 'http:' . $url : $url;
		}
		return $out;
	}

	/**
	 * The part of an address between the scheme and the path (extra slashes after :// skipped).
	 *
	 * @param string $url Address with a scheme.
	 * @return string
	 */
	private static function authority( $url ) {
		$rest = ltrim( (string) substr( $url, strpos( $url, '://' ) + 3 ), '/\\' );
		return (string) preg_replace( '#[/?\#\\\\].*$#s', '', $rest );
	}

	/**
	 * Why one web address cannot go into a settings file.
	 *
	 * @param string $url Address.
	 * @return string '' or a reason.
	 */
	private static function secret_in_url( $url ) {
		// Extra slashes (https:////TOKEN@host) do not hide the user info.
		$rest      = ltrim( (string) substr( $url, strpos( $url, '://' ) + 3 ), '/\\' );
		$authority = self::authority( $url );
		// User info in any form: user@, user:@, :pass@, encoded %40 before the host.
		if ( false !== strpos( $authority, '@' ) || '' !== (string) wp_parse_url( $url, PHP_URL_USER ) || '' !== (string) wp_parse_url( $url, PHP_URL_PASS ) ) {
			return 'url_login';
		}
		if ( false !== strpos( $rest, '?' ) || false !== strpos( $rest, '#' ) ) {
			return 'url_query';
		}
		$host = strtolower( $authority );
		$path = substr( $rest, strlen( $authority ) );
		if ( 0 === stripos( $url, Remote_File_Service::SCHEME ) ) {
			return '';
		}
		if ( preg_match( '/(^|\.)(docs\.google\.com|drive\.google\.com|drive\.usercontent\.google\.com|dropbox\.com|dropboxusercontent\.com|1drv\.ms|onedrive\.live\.com|sharepoint\.com|box\.com|wetransfer\.com|we\.tl)(:\d+)?$/', $host ) ) {
			return 'url_share';
		}
		foreach ( explode( '/', rawurldecode( $path ) ) as $segment ) {
			if ( self::token_like( (string) preg_replace( '/\.[a-z0-9]{1,5}$/i', '', $segment ) ) ) {
				return 'url_secret_path';
			}
		}
		return '';
	}

	/**
	 * A value that looks like a generated key or token: long, letters and digits, mixed case or hex.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function token_like( $value ) {
		$value = (string) $value;
		if ( strlen( $value ) < 20 || ! preg_match( '/^[A-Za-z0-9_\-]+$/', $value ) || ! preg_match( '/\d/', $value ) ) {
			return false;
		}
		$separators = preg_match_all( '/[_\-]/', $value );
		if ( $separators > strlen( $value ) / 8 ) {
			return false;
		}
		return ( preg_match( '/[a-z]/', $value ) && preg_match( '/[A-Z]/', $value ) ) || preg_match( '/^[0-9a-f]{32,}$/i', (string) preg_replace( '/[_\-]/', '', $value ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Upload: read, preview, apply
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Read and check an uploaded settings file.
	 *
	 * @param string $json File contents.
	 * @return array|\WP_Error The file with a checked structure.
	 */
	public function parse( $json ) {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$json = (string) $json;
		if ( strlen( $json ) > self::MAX_BYTES ) {
			return $this->error( 'too_large', sprintf( /* translators: %s: size such as 5 MB. */ __( 'The file is too large. A settings file is at most %s.', 'import-export-by-rockstarlab' ), size_format( self::MAX_BYTES ) ) );
		}
		$json = preg_replace( '/^\xEF\xBB\xBF/', '', $json );
		$data = json_decode( $json, true, 64 );
		if ( ! is_array( $data ) ) {
			return $this->error( 'not_json', __( 'This is not a settings file: it is not valid JSON. Choose the file downloaded with "Download settings file".', 'import-export-by-rockstarlab' ) );
		}
		if ( self::FORMAT !== ( $data['format'] ?? null ) || ! isset( $data['format_version'] ) || ! is_int( $data['format_version'] ) || $data['format_version'] < 1 || ! isset( $data['sections'] ) || ! is_array( $data['sections'] ) ) {
			return $this->error( 'not_settings', __( 'This is not a settings file of Import Export by RockStarLab. Choose the file downloaded with "Download settings file".', 'import-export-by-rockstarlab' ) );
		}
		if ( $data['format_version'] > self::VERSION ) {
			return $this->error( 'newer_version', __( 'This settings file was made by a newer version of Import Export by RockStarLab. Update the plugin on this site, then upload the file again.', 'import-export-by-rockstarlab' ) );
		}
		$source = is_array( $data['source'] ?? null ) ? $data['source'] : [];
		$text   = static function ( $value ) {
			return is_scalar( $value ) ? substr( sanitize_text_field( (string) $value ), 0, 200 ) : '';
		};
		return [
			'created_at' => $text( $data['created_at'] ?? '' ),
			'source'     => [
				'site_url'       => esc_url_raw( $text( $source['site_url'] ?? '' ) ),
				'site_name'      => $text( $source['site_name'] ?? '' ),
				'plugin_version' => $text( $source['plugin_version'] ?? '' ),
				'pro_version'    => $text( $source['pro_version'] ?? '' ),
			],
			'sections'   => $data['sections'],
		];
	}

	/**
	 * What applying the file would do, without changing anything.
	 *
	 * @param array $file    Parsed file.
	 * @param bool  $replace Replace items with the same name.
	 * @return array
	 */
	public function preview( array $file, $replace ) {
		return $this->run( $file, (bool) $replace, [], false );
	}

	/**
	 * Apply the file.
	 *
	 * @param array $file      Parsed file.
	 * @param bool  $replace   Replace items with the same name.
	 * @param array $passwords Server passwords entered on the preview, by server reference.
	 * @return array|\WP_Error
	 */
	public function apply( array $file, $replace, array $passwords = [] ) {
		$lock = Job_Lock::acquire_resource( 'settings_transfer', 'current' );
		if ( ! $lock || is_wp_error( $lock ) ) {
			return $this->error( 'busy', __( 'Settings are being transferred in another tab. Wait a moment and try again.', 'import-export-by-rockstarlab' ), 409 );
		}
		try {
			return $this->run( $file, (bool) $replace, $passwords, true );
		} finally {
			Job_Lock::release( $lock );
		}
	}

	/**
	 * Walk all sections in dependency order.
	 *
	 * @param array $file      Parsed file.
	 * @param bool  $replace   Replace items with the same name.
	 * @param array $passwords Server passwords by reference.
	 * @param bool  $write     Apply (true) or only describe (false).
	 * @return array
	 */
	private function run( array $file, $replace, array $passwords, $write ) {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return [
				'source' => $file['source'] ?? [],
				'rows'   => [ $this->row( 'file', '', 'failed', $access->get_error_message() ) ],
			];
		}
		$this->servers   = [];
		$this->jobs      = [];
		$this->used      = [];
		$this->job_files = [];
		$sections        = $file['sections'];
		$rows            = [];

		/**
		 * Handlers for add-on sections of the settings file.
		 *
		 * Each handler is [ 'label' => string, 'callback' => callable( $data, $replace, $write, $sections ) ]
		 * and returns rows like [ 'name' => ..., 'action' => add|replace|skip|added|replaced|skipped|failed, 'note' => ... ].
		 * The callback must validate the data itself, through the services that own it.
		 * Add-on sections run first: templates and jobs below may use what they add (PRO functions).
		 *
		 * @param array $handlers Handlers keyed by section name.
		 */
		$handlers = apply_filters( 'rsl_ie_settings_transfer_handlers', [] );
		$handlers = is_array( $handlers ) ? $handlers : [];
		foreach ( $sections as $name => $data ) {
			$name = (string) $name;
			if ( in_array( $name, self::SECTIONS, true ) ) {
				continue;
			}
			$key = sanitize_key( $name );
			if ( $key === $name && isset( $handlers[ $key ]['callback'] ) && is_callable( $handlers[ $key ]['callback'] ) ) {
				$label  = isset( $handlers[ $key ]['label'] ) && is_string( $handlers[ $key ]['label'] ) ? $handlers[ $key ]['label'] : $key;
				$result = call_user_func( $handlers[ $key ]['callback'], $data, $replace, $write, $sections );
				foreach ( is_array( $result ) ? $result : [] as $row ) {
					if ( is_array( $row ) ) {
						$rows[] = $this->row( $key, (string) ( $row['name'] ?? '' ), (string) ( $row['action'] ?? 'skip' ), (string) ( $row['note'] ?? '' ), $label, (string) ( $row['secret'] ?? '' ) );
					}
				}
				continue;
			}
			if ( in_array( $name, self::PRO_SECTIONS, true ) ) {
				$note   = Pro_Addon::is_pro_active()
					? __( 'The PRO add-on on this site cannot read this section yet. Update it and upload the file again.', 'import-export-by-rockstarlab' )
					: __( 'Needs the PRO add-on on this site. Activate it and upload the file again to add this section.', 'import-export-by-rockstarlab' );
				$rows[] = $this->row( $key, '', $write ? 'skipped' : 'skip', $note, __( 'Functions (PRO)', 'import-export-by-rockstarlab' ) );
				continue;
			}
			$rows[] = $this->row( 'unknown', '', $write ? 'skipped' : 'skip', sprintf( /* translators: %s: section name from the file. */ __( 'Unknown section "%s": not read.', 'import-export-by-rockstarlab' ), substr( sanitize_text_field( $name ), 0, 60 ) ), __( 'Other', 'import-export-by-rockstarlab' ) );
		}

		/**
		 * Adjust the sections of the file before they are applied, after the add-on sections.
		 *
		 * The PRO add-on points function IDs in templates and job definitions at the functions
		 * of this site, or marks the item `unavailable: functions` when its function is not here.
		 * Only the sections this plugin reads are taken from the result.
		 *
		 * @param array $sections Sections of the file.
		 * @param bool  $replace  Replace items with the same name.
		 * @param bool  $write    Apply (true) or only describe (false).
		 */
		$prepared = apply_filters( 'rsl_ie_settings_transfer_prepare', $sections, $replace, $write );
		if ( is_array( $prepared ) ) {
			foreach ( self::SECTIONS as $name ) {
				if ( array_key_exists( $name, $prepared ) ) {
					$sections[ $name ] = $prepared[ $name ];
				}
			}
		}
		$jobs = $this->job_definitions( $sections['source_jobs'] ?? [] );

		$rows = array_merge( $rows, $this->general( $sections['general'] ?? null, $replace, $write ) );
		$rows = array_merge( $rows, $this->notifications( $sections['notifications'] ?? null, $replace, $write ) );
		$rows = array_merge( $rows, $this->templates( $sections['mapping_templates'] ?? null, $replace, $write ) );
		$rows = array_merge( $rows, $this->remote_servers( $sections['remote_servers'] ?? null, $replace, $passwords, $write ) );
		$rows = array_merge( $rows, $this->schedules( $sections['schedules'] ?? null, $jobs, $replace, $write ) );
		$rows = array_merge( $rows, $this->triggers( $sections['triggers'] ?? null, $jobs, $replace, $write ) );
		// A source job whose schedule or trigger was not saved would only clutter the Jobs Log.
		foreach ( $this->jobs as $ref => $job_id ) {
			if ( ! is_wp_error( $job_id ) && empty( $this->used[ $ref ] ) ) {
				rsl_ie()->Model->job->delete( $job_id );
				if ( ! empty( $this->job_files[ $ref ] ) ) {
					File_Store::remove( $this->job_files[ $ref ] );
				}
			}
		}

		return [
			'source'     => $file['source'] ?? [],
			'created_at' => $file['created_at'] ?? '',
			'rows'       => $rows,
		];
	}

	/**
	 * General settings: menu, list and button options.
	 *
	 * @param mixed $data    Section.
	 * @param bool  $replace Replace this site's own settings.
	 * @param bool  $write   Apply.
	 * @return array Rows.
	 */
	private function general( $data, $replace, $write ) {
		if ( null === $data ) {
			return [];
		}
		$label = __( 'General settings', 'import-export-by-rockstarlab' );
		$name  = __( 'Admin menu, content lists, export and sync buttons', 'import-export-by-rockstarlab' );
		if ( ! is_array( $data ) || ( $data && array_keys( $data ) === range( 0, count( $data ) - 1 ) ) ) {
			return [ $this->row( 'general', $name, $write ? 'failed' : 'skip', __( 'The section is damaged and was not read.', 'import-export-by-rockstarlab' ), $label ) ];
		}
		$service = new Settings_Service();
		$current = $service->execute( 'settings-get' );
		if ( is_wp_error( $current ) ) {
			return [ $this->row( 'general', $name, $write ? 'failed' : 'skip', $current->get_error_message(), $label ) ];
		}
		$notes   = [];
		$patch   = [];
		$known   = [ 'menu_title', 'visible_items', 'show_tree_action', 'export_button_locations', 'sync_button_locations' ];
		$unknown = array_diff( array_map( 'strval', array_keys( $data ) ), $known );
		if ( $unknown ) {
			/* translators: %s: setting names from the file. */
			$notes[] = sprintf( __( 'Unknown settings ignored: %s.', 'import-export-by-rockstarlab' ), implode( ', ', array_map( 'sanitize_text_field', array_slice( $unknown, 0, 10 ) ) ) );
		}
		if ( isset( $data['menu_title'] ) && is_string( $data['menu_title'] ) ) {
			$patch['menu_title'] = substr( $data['menu_title'], 0, 100 );
		}
		if ( isset( $data['show_tree_action'] ) && is_bool( $data['show_tree_action'] ) ) {
			$patch['show_tree_action'] = $data['show_tree_action'];
		}
		$lists = [
			'visible_items'           => 'available_menu_items',
			'export_button_locations' => 'available_button_locations',
			'sync_button_locations'   => 'available_button_locations',
		];
		$left_out = 0;
		foreach ( $lists as $key => $available ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}
			if ( ! is_array( $data[ $key ] ) ) {
				$notes[] = sprintf( /* translators: %s: setting name. */ __( '"%s" is damaged and was ignored.', 'import-export-by-rockstarlab' ), $key );
				continue;
			}
			$values = array_values( array_unique( array_filter( array_slice( $data[ $key ], 0, 1000 ), 'is_string' ) ) );
			$kept   = array_values( array_intersect( $values, $current[ $available ] ) );
			$left_out     += count( $values ) - count( $kept );
			$patch[ $key ] = $kept;
		}
		if ( $left_out ) {
			/* translators: %d: number of choices. */
			$notes[] = sprintf( _n( '%d choice does not exist on this site (for example a post type or PRO screen) and was left out.', '%d choices do not exist on this site (for example a post type or PRO screen) and were left out.', $left_out, 'import-export-by-rockstarlab' ), $left_out );
		}
		foreach ( $patch as $key => $value ) {
			$now = $current[ $key ];
			if ( is_array( $value ) ) {
				$a = $value;
				$b = (array) $now;
				sort( $a );
				sort( $b );
				$same = $a === $b;
			} else {
				$same = $value === $now;
			}
			if ( $same ) {
				unset( $patch[ $key ] );
			}
		}
		if ( ! $patch ) {
			return [ $this->row( 'general', $name, $write ? 'skipped' : 'skip', trim( __( 'Already the same on this site.', 'import-export-by-rockstarlab' ) . ' ' . implode( ' ', $notes ) ), $label ) ];
		}
		$own = false !== get_option( Admin_Menu_Settings::OPTION_NAME, false ) || false !== get_option( Button_Location_Settings::OPTION_NAME, false );
		if ( $own && ! $replace ) {
			return [ $this->row( 'general', $name, $write ? 'skipped' : 'skip', trim( __( 'This site already has its own general settings. Tick "Replace existing" to overwrite them.', 'import-export-by-rockstarlab' ) . ' ' . implode( ' ', $notes ) ), $label ) ];
		}
		$action = $own ? 'replace' : 'add';
		if ( ! $write ) {
			return [ $this->row( 'general', $name, $action, implode( ' ', $notes ), $label ) ];
		}
		$result = $service->execute( 'settings-update', $patch );
		if ( is_wp_error( $result ) ) {
			return [ $this->row( 'general', $name, 'failed', $result->get_error_message(), $label ) ];
		}
		return [ $this->row( 'general', $name, $own ? 'replaced' : 'added', implode( ' ', $notes ), $label ) ];
	}

	/**
	 * Notification settings.
	 *
	 * @param mixed $data    Section.
	 * @param bool  $replace Replace this site's own settings.
	 * @param bool  $write   Apply.
	 * @return array Rows.
	 */
	private function notifications( $data, $replace, $write ) {
		if ( null === $data ) {
			return [];
		}
		$label = __( 'Notifications', 'import-export-by-rockstarlab' );
		$name  = __( 'Job notifications', 'import-export-by-rockstarlab' );
		if ( ! is_array( $data ) ) {
			return [ $this->row( 'notifications', $name, $write ? 'failed' : 'skip', __( 'The section is damaged and was not read.', 'import-export-by-rockstarlab' ), $label ) ];
		}
		$input = [];
		$notes = [];
		if ( isset( $data['enabled'] ) && is_bool( $data['enabled'] ) ) {
			$input['enabled'] = $data['enabled'];
		}
		if ( isset( $data['when'] ) && is_string( $data['when'] ) ) {
			$input['when'] = $data['when'];
		}
		if ( isset( $data['job_types'] ) && is_array( $data['job_types'] ) ) {
			$input['job_types'] = array_values( array_filter( array_slice( $data['job_types'], 0, 10 ), 'is_string' ) );
		}
		if ( isset( $data['email'] ) && is_array( $data['email'] ) ) {
			$input['email'] = [
				'enabled'       => ! empty( $data['email']['enabled'] ),
				'recipients'    => is_array( $data['email']['recipients'] ?? null ) ? array_values( array_filter( array_slice( $data['email']['recipients'], 0, 20 ), 'is_string' ) ) : [],
				'attach_export' => ! empty( $data['email']['attach_export'] ),
			];
		}
		foreach ( [ 'subject', 'message' ] as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$input[ $key ] = $data[ $key ];
			}
		}
		// Addresses with access tokens stay on the source site: these channels come off here.
		$input['slack']   = [ 'enabled' => false ];
		$input['webhook'] = [ 'enabled' => false ];
		if ( ! empty( $data['slack']['enabled'] ) ) {
			$notes[] = __( 'Slack was on there: paste its webhook address on the Notifications screen to turn it on here.', 'import-export-by-rockstarlab' );
		}
		if ( ! empty( $data['webhook']['enabled'] ) ) {
			$notes[] = __( 'The webhook was on there: enter its address on the Notifications screen to turn it on here (it gets a new signing secret).', 'import-export-by-rockstarlab' );
		}
		$own = false !== get_option( Job_Notification_Service::OPTION, false );
		if ( $own && ! $replace ) {
			return [ $this->row( 'notifications', $name, $write ? 'skipped' : 'skip', __( 'This site already has its own notification settings. Tick "Replace existing" to overwrite them.', 'import-export-by-rockstarlab' ), $label ) ];
		}
		if ( ! $write ) {
			return [ $this->row( 'notifications', $name, $own ? 'replace' : 'add', implode( ' ', $notes ), $label ) ];
		}
		$result = ( new Job_Notification_Service() )->execute( 'notification-settings-update', $input );
		if ( is_wp_error( $result ) ) {
			return [ $this->row( 'notifications', $name, 'failed', $result->get_error_message(), $label ) ];
		}
		return [ $this->row( 'notifications', $name, $own ? 'replaced' : 'added', implode( ' ', $notes ), $label ) ];
	}

	/**
	 * Mapping templates.
	 *
	 * @param mixed $data    Section.
	 * @param bool  $replace Replace templates with the same name and type.
	 * @param bool  $write   Apply.
	 * @return array Rows.
	 */
	private function templates( $data, $replace, $write ) {
		$label = __( 'Mapping templates', 'import-export-by-rockstarlab' );
		$items = $this->items( $data, 'mapping_templates', $label, $write );
		if ( ! isset( $items['list'] ) ) {
			return isset( $items['error'] ) ? [ $items['error'] ] : [];
		}
		$items = $items['list'];
		$service  = new Mapping_Template_Service();
		$existing = [];
		foreach ( $service->listing() as $row ) {
			$existing[ $row['import_type'] . "\0" . strtolower( $row['name'] ) ] = true;
		}
		$seen = [];
		$rows = [];
		foreach ( $items as $item ) {
			$name = $this->name( $item['name'] ?? '' );
			$type = is_string( $item['import_type'] ?? null ) ? sanitize_key( $item['import_type'] ) : '';
			$key  = $type . "\0" . strtolower( $name );
			if ( '' === $name || '' === $type ) {
				$rows[] = $this->row( 'mapping_templates', $name, $write ? 'failed' : 'skip', __( 'The template has no name or content type.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				$rows[] = $this->row( 'mapping_templates', $name, $write ? 'skipped' : 'skip', __( 'The file lists this name twice; the first one is used.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$seen[ $key ] = true;
			if ( isset( $item['unavailable'] ) ) {
				$note   = 'functions' === $item['unavailable']
					? __( 'Not transferred: the template uses a PRO function that was not added to this site (see the Functions rows). Add the function, then upload the file again.', 'import-export-by-rockstarlab' )
					: __( 'Not transferred: the template contains a web address with a login, key or token, and settings files do not carry them. Create the template again here.', 'import-export-by-rockstarlab' );
				$rows[] = $this->row( 'mapping_templates', $name, $write ? 'skipped' : 'skip', $note, $label );
				continue;
			}
			if ( ! $this->import_type_available( $type ) ) {
				$rows[] = $this->row(
					'mapping_templates',
					$name,
					$write ? 'skipped' : 'skip',
					/* translators: %s: content type from the file. */
					sprintf( __( 'Content type "%s" is not available on this site.', 'import-export-by-rockstarlab' ), $type ),
					$label
				);
				continue;
			}
			$exists       = isset( $existing[ $key ] );
			if ( $exists && ! $replace ) {
				$rows[] = $this->row( 'mapping_templates', $name, $write ? 'skipped' : 'skip', __( 'A template with this name already exists for this content type.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$input = [
				'name'        => $name,
				'import_type' => $type,
				'mapping'     => is_array( $item['mapping'] ?? null ) ? array_values( $item['mapping'] ) : [],
				'overwrite'   => $exists,
			];
			if ( isset( $item['options'] ) && is_array( $item['options'] ) ) {
				$input['options'] = $item['options'];
			}
			if ( isset( $item['parser'] ) && is_array( $item['parser'] ) ) {
				$input['parser'] = $item['parser'];
			}
			// The preview checks the template as the save will, so it does not promise what fails later.
			$valid = rest_validate_value_from_schema( $input, \RockStarLab\ImportExport\Abilities\Mapping_Template_Catalog::definitions()['mapping-template-save']['input'], 'input' );
			if ( is_wp_error( $valid ) ) {
				$rows[] = $this->row( 'mapping_templates', $name, $write ? 'failed' : 'skip', sprintf( /* translators: %s: reason. */ __( 'Will not be added: %s', 'import-export-by-rockstarlab' ), $this->message( $valid ) ), $label );
				continue;
			}
			if ( ! $write ) {
				$count  = count( $input['mapping'] );
				$rows[] = $this->row( 'mapping_templates', $name, $exists ? 'replace' : 'add', sprintf( /* translators: 1: content type, 2: number of mapped fields. */ _n( '%1$s, %2$d field', '%1$s, %2$d fields', $count, 'import-export-by-rockstarlab' ), $type, $count ), $label );
				continue;
			}
			$result = $service->execute( 'mapping-template-save', $input );
			$rows[] = is_wp_error( $result )
				? $this->row( 'mapping_templates', $name, 'failed', $this->message( $result ), $label )
				: $this->row( 'mapping_templates', $result['name'], $exists ? 'replaced' : 'added', '', $label );
		}
		return $rows;
	}

	/**
	 * FTP, FTPS and SFTP servers; saved without a password unless one was entered.
	 *
	 * @param mixed $data      Section.
	 * @param bool  $replace   Replace servers with the same name.
	 * @param array $passwords Passwords entered on the preview, by reference.
	 * @param bool  $write     Apply.
	 * @return array Rows.
	 */
	private function remote_servers( $data, $replace, array $passwords, $write ) {
		$label = __( 'FTP/SFTP servers', 'import-export-by-rockstarlab' );
		$items = $this->items( $data, 'remote_servers', $label, $write );
		if ( ! isset( $items['list'] ) ) {
			return isset( $items['error'] ) ? [ $items['error'] ] : [];
		}
		$items = $items['list'];
		$existing = [];
		foreach ( Remote_File_Service::servers() as $server ) {
			$existing[ strtolower( $server['label'] ) ] = $server;
		}
		$rows = [];
		foreach ( $items as $item ) {
			$ref  = is_string( $item['ref'] ?? null ) ? sanitize_key( $item['ref'] ) : '';
			$name = $this->name( $item['label'] ?? ( $item['host'] ?? '' ) );
			$have = $existing[ strtolower( $name ) ] ?? null;
			$pass = '' !== $ref && isset( $passwords[ $ref ] ) && is_string( $passwords[ $ref ] ) ? $passwords[ $ref ] : '';
			if ( '' === $ref || '' === $name ) {
				$rows[] = $this->row( 'remote_servers', $name, $write ? 'failed' : 'skip', __( 'The server has no name.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			if ( isset( $this->servers[ $ref ] ) ) {
				$rows[] = $this->row( 'remote_servers', $name, $write ? 'skipped' : 'skip', __( 'The file lists this server twice; the first one is used.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			if ( $have && ! $replace ) {
				// Schedules of this server use the server with the same name here.
				$this->servers[ $ref ] = [
					'id'           => $have['id'],
					'label'        => $have['label'],
					'has_password' => $have['has_password'],
				];
				$rows[] = $this->row( 'remote_servers', $name, $write ? 'skipped' : 'skip', __( 'A server with this name already exists; it is used for the schedules and triggers of this file.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$input = [
				'label'          => $name,
				'protocol'       => is_string( $item['protocol'] ?? null ) ? $item['protocol'] : '',
				'host'           => is_string( $item['host'] ?? null ) ? $item['host'] : '',
				'port'           => is_int( $item['port'] ?? null ) ? $item['port'] : 0,
				'username'       => is_string( $item['username'] ?? null ) ? $item['username'] : '',
				'passive'        => ! isset( $item['passive'] ) || ! empty( $item['passive'] ),
				'password'       => $pass,
				'password_later' => true,
			];
			if ( $have ) {
				$input['id'] = $have['id'];
			}
			$address = $this->server_address( $input['protocol'], $input['host'], $input['port'], $input['username'] );
			// Replacing a server with another address drops its saved password (Remote_File_Service::save).
			$moved        = $have && Remote_File_Service::endpoint_changed( $have, strtolower( $input['protocol'] ), strtolower( trim( $input['host'] ) ), $address['port'], $address['user'] );
			$has_password = '' !== $pass || ( $have && $have['has_password'] && ! $moved );
			$row          = [
				'server_ref'     => $ref,
				'needs_password' => ! $has_password,
			];
			if ( ! $write ) {
				$this->servers[ $ref ] = [
					'id'           => $have ? $have['id'] : '',
					'label'        => $name,
					'has_password' => $has_password,
					// The preview offers a password field for this server.
					'offered'      => ! $has_password,
				];
				$note = $address['text'];
				if ( $moved ) {
					$was   = $this->server_address( $have['protocol'], $have['host'], $have['port'], $have['username'] );
					$note .= ' · ' . sprintf(
						/* translators: %s: address of the server saved on this site. */
						__( 'Warning: the saved server here connects to %s. Its saved password is removed and not sent to the new address.', 'import-export-by-rockstarlab' ),
						$was['text']
					);
				}
				$note  .= $has_password ? '' : ' · ' . __( 'A password is needed: enter it below or later on the Servers screen.', 'import-export-by-rockstarlab' );
				$rows[] = $this->row( 'remote_servers', $name, $have ? 'replace' : 'add', sanitize_text_field( $note ), $label ) + $row;
				continue;
			}
			$result = Remote_File_Service::save( $input );
			if ( is_wp_error( $result ) ) {
				$rows[] = $this->row( 'remote_servers', $name, 'failed', $this->message( $result ), $label );
				continue;
			}
			$this->servers[ $ref ] = [
				'id'           => $result['id'],
				'label'        => $result['label'],
				'has_password' => (bool) $result['has_password'],
			];
			$rows[] = $this->row( 'remote_servers', $result['label'], $have ? 'replaced' : 'added', $result['has_password'] ? '' : __( 'Password needed: enter it on the Servers screen.', 'import-export-by-rockstarlab' ), $label ) + [
				'server_ref'     => $ref,
				'needs_password' => ! $result['has_password'],
			];
		}
		return $rows;
	}

	/**
	 * Whether templates of this content type can be used here (importer, post type or taxonomy).
	 *
	 * @param string $type Content type key.
	 * @return bool
	 */
	private function import_type_available( $type ) {
		if ( \RockStarLab\ImportExport\Model\Import\Importer_Factory::is_supported( $type ) ) {
			return true;
		}
		$permission = Access_Policy::check_content_type( $type, 'import', [ 'options' => [] ] );
		if ( ! is_wp_error( $permission ) && \RockStarLab\ImportExport\Model\Import\Importer_Factory::is_supported( (string) $permission['type'] ) ) {
			return true;
		}
		return post_type_exists( $type ) || taxonomy_exists( $type );
	}

	/**
	 * Full server address for the preview: protocol://user@host:port.
	 *
	 * @param string $protocol Protocol.
	 * @param string $host     Host.
	 * @param int    $port     Port; 0 means the protocol default.
	 * @param string $user     User name.
	 * @return array{text: string, port: int, user: string}
	 */
	private function server_address( $protocol, $host, $port, $user ) {
		$protocol = strtolower( (string) $protocol );
		$port     = (int) $port;
		$port     = $port > 0 && $port < 65536 ? $port : ( 'sftp' === $protocol ? 22 : 21 );
		$user     = trim( sanitize_text_field( (string) $user ) );
		return [
			'text' => sanitize_text_field( $protocol . '://' . ( '' !== $user ? $user . '@' : '' ) . strtolower( trim( (string) $host ) ) . ':' . $port ),
			'port' => $port,
			'user' => $user,
		];
	}

	/**
	 * Schedules: created paused, each with a fresh copy of its source job.
	 *
	 * @param mixed $data    Section.
	 * @param array $jobs    Source job definitions by reference.
	 * @param bool  $replace Replace schedules with the same name.
	 * @param bool  $write   Apply.
	 * @return array Rows.
	 */
	private function schedules( $data, array $jobs, $replace, $write ) {
		$label = __( 'Schedules', 'import-export-by-rockstarlab' );
		$items = $this->items( $data, 'schedules', $label, $write );
		if ( ! isset( $items['list'] ) ) {
			return isset( $items['error'] ) ? [ $items['error'] ] : [];
		}
		$items = $items['list'];
		$service  = new Schedule_Service();
		$existing = [];
		for ( $page = 1; $page <= 50; $page++ ) {
			$list = $service->execute(
				'schedule-list',
				[
					'page'     => $page,
					'per_page' => 100,
				]
			);
			if ( is_wp_error( $list ) ) {
				break;
			}
			foreach ( $list['schedules'] as $row ) {
				$existing[ strtolower( $row['name'] ) ] = (int) $row['id'];
			}
			if ( empty( $list['more'] ) ) {
				break;
			}
		}
		$seen = [];
		$rows = [];
		foreach ( $items as $item ) {
			$name = $this->name( $item['name'] ?? '' );
			if ( '' === $name ) {
				$rows[] = $this->row( 'schedules', $name, $write ? 'failed' : 'skip', __( 'The schedule has no name.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			if ( isset( $seen[ strtolower( $name ) ] ) ) {
				$rows[] = $this->row( 'schedules', $name, $write ? 'skipped' : 'skip', __( 'The file lists this name twice; the first one is used.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$seen[ strtolower( $name ) ] = true;
			$exists                      = $existing[ strtolower( $name ) ] ?? 0;
			if ( $exists && ! $replace ) {
				$rows[] = $this->row( 'schedules', $name, $write ? 'skipped' : 'skip', __( 'A schedule with this name already exists.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$source = $this->source( $item['source_job'] ?? 0, $jobs, $write );
			if ( is_wp_error( $source ) ) {
				$rows[] = $this->row( 'schedules', $name, 'failed', $this->message( $source ), $label );
				continue;
			}
			$input = [
				'name'          => $name,
				'schedule_type' => is_string( $item['schedule_type'] ?? null ) ? $item['schedule_type'] : 'once',
				'recurrence'    => is_string( $item['recurrence'] ?? null ) ? $item['recurrence'] : 'once',
				'start_at'      => is_string( $item['start_at'] ?? null ) ? $item['start_at'] : '',
				'timezone'      => is_string( $item['timezone'] ?? null ) ? $item['timezone'] : wp_timezone_string(),
				'status'        => 'paused',
			];
			if ( ! empty( $item['changed_only'] ) ) {
				$input['changed_only'] = true;
			}
			if ( ! $write ) {
				$rows[] = $this->row( 'schedules', $name, $exists ? 'replace' : 'add', $source['note'] . ' ' . __( 'Arrives paused.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$input['source_job_id'] = $source['job_id'];
			$result                 = $exists ? $service->execute( 'schedule-update', $input + [ 'schedule_id' => $exists ] ) : $service->execute( 'schedule-create', $input );
			if ( ! is_wp_error( $result ) ) {
				$this->used[ $item['source_job'] ] = true;
			}
			$rows[]                 = is_wp_error( $result )
				? $this->row( 'schedules', $name, 'failed', $this->message( $result ), $label )
				: $this->row( 'schedules', $result['name'], $exists ? 'replaced' : 'added', sprintf( /* translators: %d: job ID. */ __( 'Paused. Runs a copy of job #%d. Turn it on on the Schedules screen.', 'import-export-by-rockstarlab' ), $source['job_id'] ), $label );
		}
		return $rows;
	}

	/**
	 * Triggers: created paused; webhook triggers get a new token, shown once.
	 *
	 * @param mixed $data    Section.
	 * @param array $jobs    Source job definitions by reference.
	 * @param bool  $replace Replace triggers with the same name.
	 * @param bool  $write   Apply.
	 * @return array Rows.
	 */
	private function triggers( $data, array $jobs, $replace, $write ) {
		$label = __( 'Triggers', 'import-export-by-rockstarlab' );
		$items = $this->items( $data, 'triggers', $label, $write );
		if ( ! isset( $items['list'] ) ) {
			return isset( $items['error'] ) ? [ $items['error'] ] : [];
		}
		$items = $items['list'];
		$service  = new Trigger_Service();
		$existing = [];
		$list     = $service->execute( 'trigger-list' );
		foreach ( is_wp_error( $list ) ? [] : $list['triggers'] as $t ) {
			$existing[ strtolower( $t['name'] ) ] = $t['trigger_id'];
		}
		$seen = [];
		$rows = [];
		foreach ( $items as $item ) {
			$name = $this->name( $item['name'] ?? '' );
			if ( '' === $name ) {
				$rows[] = $this->row( 'triggers', $name, $write ? 'failed' : 'skip', __( 'The trigger has no name.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			if ( isset( $seen[ strtolower( $name ) ] ) ) {
				$rows[] = $this->row( 'triggers', $name, $write ? 'skipped' : 'skip', __( 'The file lists this name twice; the first one is used.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$seen[ strtolower( $name ) ] = true;
			$exists                      = $existing[ strtolower( $name ) ] ?? '';
			if ( '' !== $exists && ! $replace ) {
				$rows[] = $this->row( 'triggers', $name, $write ? 'skipped' : 'skip', __( 'A trigger with this name already exists.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$event = is_string( $item['event'] ?? null ) ? $item['event'] : '';
			if ( ! in_array( $event, Trigger_Service::event_keys(), true ) ) {
				$rows[] = $this->row( 'triggers', $name, $write ? 'failed' : 'skip', __( 'Unknown trigger event.', 'import-export-by-rockstarlab' ), $label );
				continue;
			}
			$source = $this->source( $item['source_job'] ?? 0, $jobs, $write );
			if ( is_wp_error( $source ) ) {
				$rows[] = $this->row( 'triggers', $name, 'failed', $this->message( $source ), $label );
				continue;
			}
			$input = [
				'name'  => $name,
				'event' => $event,
			];
			if ( isset( $item['post_types'] ) && is_array( $item['post_types'] ) ) {
				$input['post_types'] = array_values( array_filter( array_slice( $item['post_types'], 0, 50 ), 'is_string' ) );
			}
			if ( isset( $item['delay'] ) && is_int( $item['delay'] ) ) {
				$input['delay'] = $item['delay'];
			}
			if ( ! empty( $item['allow_file_url'] ) ) {
				$input['allow_file_url'] = true;
			}
			// Settings of an add-on event (checked by the add-on when the trigger is created).
			if ( isset( $item['settings'] ) && is_array( $item['settings'] ) && $item['settings'] ) {
				$input['settings'] = $item['settings'];
			}
			if ( ! $write ) {
				$note   = $source['note'] . ' ' . __( 'Arrives paused.', 'import-export-by-rockstarlab' ) . ( 'webhook' === $event ? ' ' . __( 'Gets a new token, shown once after loading.', 'import-export-by-rockstarlab' ) : '' );
				$rows[] = $this->row( 'triggers', $name, '' !== $exists ? 'replace' : 'add', $note, $label );
				continue;
			}
			$input['source_job_id'] = $source['job_id'];
			$valid                  = rest_validate_value_from_schema( $input, \RockStarLab\ImportExport\Abilities\Trigger_Catalog::definitions()['trigger-create']['input'], 'input' );
			if ( is_wp_error( $valid ) ) {
				$rows[] = $this->row( 'triggers', $name, 'failed', $this->message( $valid ), $label );
				continue;
			}
			if ( '' !== $exists ) {
				$deleted = $service->execute( 'trigger-delete', [ 'trigger_id' => $exists ] );
				if ( is_wp_error( $deleted ) ) {
					$rows[] = $this->row( 'triggers', $name, 'failed', $this->message( $deleted ), $label );
					continue;
				}
			}
			$created = $service->execute( 'trigger-create', $input );
			if ( is_wp_error( $created ) ) {
				$rows[] = $this->row( 'triggers', $name, 'failed', $this->message( $created ), $label );
				continue;
			}
			$paused = $service->execute(
				'trigger-update',
				[
					'trigger_id' => $created['trigger_id'],
					'status'     => 'paused',
				]
			);
			if ( is_wp_error( $paused ) ) {
				// Never leave a trigger running that the person did not turn on.
				$service->execute( 'trigger-delete', [ 'trigger_id' => $created['trigger_id'] ] );
				$rows[] = $this->row( 'triggers', $name, 'failed', $this->message( $paused ), $label );
				continue;
			}
			$this->used[ $item['source_job'] ] = true;
			$note                              = sprintf( /* translators: %d: job ID. */ __( 'Paused. Runs a copy of job #%d. Turn it on on the Triggers screen.', 'import-export-by-rockstarlab' ), $source['job_id'] );
			if ( ! empty( $created['token'] ) ) {
				$note .= ' ' . sprintf( /* translators: %s: webhook URL. */ __( 'New webhook URL: %s. Copy the token now, it is not shown again.', 'import-export-by-rockstarlab' ), $created['webhook_url'] );
			}
			$rows[] = $this->row( 'triggers', $created['name'], '' !== $exists ? 'replaced' : 'added', $note, $label, (string) ( $created['token'] ?? '' ) );
		}
		return $rows;
	}

	/**
	 * Index the source job definitions of the file.
	 *
	 * @param mixed $data Section.
	 * @return array Definitions by reference.
	 */
	private function job_definitions( $data ) {
		$out = [];
		if ( ! is_array( $data ) ) {
			return $out;
		}
		foreach ( array_slice( $data, 0, self::MAX_ITEMS ) as $item ) {
			if ( is_array( $item ) && isset( $item['ref'] ) && is_int( $item['ref'] ) && $item['ref'] > 0 && ! isset( $out[ $item['ref'] ] ) ) {
				$out[ $item['ref'] ] = $item;
			}
		}
		return $out;
	}

	/**
	 * The source job of a schedule or trigger: described (preview) or created (apply).
	 *
	 * @param mixed $ref   File reference of the source job.
	 * @param array $jobs  Definitions by reference.
	 * @param bool  $write Create the job.
	 * @return array|\WP_Error [ 'job_id' => int, 'note' => string ].
	 */
	private function source( $ref, array $jobs, $write ) {
		$ref = is_int( $ref ) ? $ref : 0;
		$def = $jobs[ $ref ] ?? null;
		if ( ! $def ) {
			return $this->error( 'source_missing', __( 'Not transferred: the file has no source job for it.', 'import-export-by-rockstarlab' ) );
		}
		$reasons = [
			'uploaded_file' => __( 'Not transferred: the source file was uploaded and stays on the source site. Import the file here once and create the schedule or trigger from that job.', 'import-export-by-rockstarlab' ),
			'content_sync'  => __( 'Not transferred: it runs a Content Sync job, and site connections are not part of the settings file.', 'import-export-by-rockstarlab' ),
			'url_password'  => __( 'Not transferred: the file address contains a password, and settings files do not carry passwords.', 'import-export-by-rockstarlab' ),
			'missing'       => __( 'Not transferred: its source job was deleted on the source site.', 'import-export-by-rockstarlab' ),
			'unsupported'   => __( 'Not transferred: jobs of this kind cannot be moved to another site.', 'import-export-by-rockstarlab' ),
			'functions'     => __( 'Not transferred: its job uses a PRO function that was not added to this site (see the Functions rows). Add the function, then upload the file again.', 'import-export-by-rockstarlab' ),
		];
		$secret_reasons = [
			'url_login'       => __( 'the file address contains a user name, password or token before the host', 'import-export-by-rockstarlab' ),
			'url_query'       => __( 'the file address has parameters after "?" or "#", which often hold a key or token', 'import-export-by-rockstarlab' ),
			'url_share'       => __( 'the file address is a private share link (Google, Dropbox, OneDrive and similar), which works as a key', 'import-export-by-rockstarlab' ),
			'url_secret_path' => __( 'the file address contains a part that looks like a key or token', 'import-export-by-rockstarlab' ),
			'secret_value'    => __( 'its settings contain a value that looks like a key or token', 'import-export-by-rockstarlab' ),
		];
		$unavailable = is_string( $def['unavailable'] ?? null ) ? $def['unavailable'] : '';
		if ( isset( $secret_reasons[ $unavailable ] ) ) {
			$host = is_string( $def['host'] ?? null ) && preg_match( '/^[a-z0-9.\-]{1,253}$/', $def['host'] ) ? $def['host'] : '';
			return $this->error(
				'source_unavailable',
				sprintf(
					'export' === ( $def['source'] ?? '' )
						/* translators: 1: reason, 2: " (host example.com)" or empty. */
						? __( 'Not transferred: %1$s%2$s, and settings files carry no logins, keys or tokens. Run the export here once and enter the address of the receiver (Send to URL) and its header again, then create the schedule or trigger from that job.', 'import-export-by-rockstarlab' )
						/* translators: 1: reason, 2: " (host example.com)" or empty. */
						: __( 'Not transferred: %1$s%2$s, and settings files carry no logins, keys or tokens. Import from the full address here once and create the schedule or trigger from that job.', 'import-export-by-rockstarlab' ),
					$secret_reasons[ $unavailable ],
					/* translators: %s: host name. */
					'' !== $host ? sprintf( __( ' (host %s)', 'import-export-by-rockstarlab' ), $host ) : ''
				)
			);
		}
		if ( isset( $def['unavailable'] ) ) {
			return $this->error( 'source_unavailable', $reasons[ is_string( $def['unavailable'] ) && isset( $reasons[ $def['unavailable'] ] ) ? $def['unavailable'] : 'unsupported' ] );
		}
		$kind       = $def['kind'] ?? '';
		$definition = is_array( $def['definition'] ?? null ) ? $def['definition'] : null;
		if ( ! in_array( $kind, [ 'import', 'export' ], true ) || ! $definition ) {
			return $this->error( 'source_damaged', __( 'Not transferred: its source job in the file is damaged.', 'import-export-by-rockstarlab' ) );
		}
		$note = '';
		if ( 'import' === $kind ) {
			$url = is_string( $definition['source_url'] ?? null ) ? $definition['source_url'] : '';
			if ( '' === $url ) {
				return $this->error( 'source_damaged', __( 'Not transferred: its source job in the file is damaged.', 'import-export-by-rockstarlab' ) );
			}
			if ( Remote_File_Service::is_remote( $url ) ) {
				$parsed = $this->remote_ref( $url );
				$server = $parsed ? ( $this->servers[ $parsed['ref'] ] ?? null ) : null;
				if ( ! $server ) {
					return $this->error( 'source_server', __( 'Not transferred: the FTP/SFTP server of its import is not in the file or was not added.', 'import-export-by-rockstarlab' ) );
				}
				if ( ! $server['has_password'] && ! $write && ! empty( $server['offered'] ) ) {
					return [
						'job_id' => 0,
						/* translators: %s: server name. */
						'note'   => sprintf( __( 'Import from server "%s": added only if you enter its password above; otherwise it is not transferred.', 'import-export-by-rockstarlab' ), $server['label'] ),
					];
				}
				if ( ! $server['has_password'] ) {
					/* translators: %s: server name. */
					return $this->error( 'source_server_password', sprintf( __( 'Not transferred yet: server "%s" needs its password. Enter it here before loading, or on the Servers screen, then upload the file again.', 'import-export-by-rockstarlab' ), $server['label'] ) );
				}
				/* translators: %s: server name. */
				$note = sprintf( __( 'Import from server "%s"; the file is downloaded again on each run.', 'import-export-by-rockstarlab' ), $server['label'] );
				if ( $write ) {
					$definition['source_url'] = Remote_File_Service::address( $server['id'], $parsed['path'] );
				}
			} else {
				/* translators: %s: URL. */
				$note = sprintf( __( 'Import from %s; the file is downloaded again on each run.', 'import-export-by-rockstarlab' ), esc_url_raw( $url ) );
			}
		} else {
			/* translators: %s: content type. */
			$note        = sprintf( __( 'Export of %s.', 'import-export-by-rockstarlab' ), sanitize_text_field( is_string( $definition['export_type'] ?? null ) ? $definition['export_type'] : '' ) );
			$destination = is_string( $definition['options']['remote_destination'] ?? null ) ? trim( $definition['options']['remote_destination'] ) : '';
			if ( '' !== $destination ) {
				// Exports that upload their file to a saved server use the same server here.
				$parsed = $this->remote_ref( $destination );
				$server = $parsed ? ( $this->servers[ $parsed['ref'] ] ?? null ) : null;
				if ( ! $server ) {
					return $this->error( 'source_server', __( 'Not transferred: the FTP/SFTP server of its export is not in the file or was not added.', 'import-export-by-rockstarlab' ) );
				}
				/* translators: %s: server name. */
				$note .= ' ' . sprintf( __( 'Uploads to server "%s".', 'import-export-by-rockstarlab' ), $server['label'] ) . ( $server['has_password'] ? '' : ' ' . __( 'Enter the server password before turning it on.', 'import-export-by-rockstarlab' ) );
				if ( $write ) {
					$definition['options']['remote_destination'] = Remote_File_Service::address( $server['id'], $parsed['path'] );
				}
			}
		}
		if ( ! $write ) {
			// The same refusal as when applying (no WooCommerce, no PRO license): saying "Will be added" here and "Not transferred" there misleads.
			$check = 'import' === $kind
				? \RockStarLab\ImportExport\Abilities\Access_Policy::check_content_type( (string) ( $definition['import_type'] ?? '' ), 'import', [ 'options' => [] ] )
				: Export_Request::normalize( array_intersect_key( $definition, array_flip( self::EXPORT_KEYS ) ) );
			if ( is_wp_error( $check ) ) {
				return $this->error( 'source_unavailable', $this->message( $check ) );
			}
			return [
				'job_id' => 0,
				'note'   => $note,
			];
		}
		if ( ! isset( $this->jobs[ $ref ] ) ) {
			$this->jobs[ $ref ] = $this->create_job( $kind, $definition, is_string( $def['name'] ?? null ) ? $def['name'] : '', $ref );
		}
		if ( is_wp_error( $this->jobs[ $ref ] ) ) {
			return $this->jobs[ $ref ];
		}
		return [
			'job_id' => $this->jobs[ $ref ],
			'note'   => $note,
		];
	}

	/**
	 * Save a job definition as a job that never ran (status cancelled), so schedules and
	 * triggers can repeat it. Imports download their file once now: the same checks as
	 * the import screen run on it, and later runs download the current file again.
	 *
	 * @param string $kind       import|export.
	 * @param array  $definition Definition from the file.
	 * @param string $name       Job name.
	 * @param int    $ref        File reference of the job.
	 * @return int|\WP_Error Job ID.
	 */
	private function create_job( $kind, array $definition, $name, $ref ) {
		$context = Execution_Context::capture();
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$name = substr( sanitize_text_field( $name ), 0, 190 );
		if ( 'import' === $kind ) {
			$definition = array_intersect_key( $definition, array_flip( self::IMPORT_KEYS ) );
			$parser     = [
				'delimiter'  => is_string( $definition['delimiter'] ?? null ) ? $definition['delimiter'] : ',',
				'has_header' => ! isset( $definition['options']['has_header'] ) || ! empty( $definition['options']['has_header'] ),
				'encoding'   => is_string( $definition['encoding'] ?? null ) ? $definition['encoding'] : 'auto',
			];
			if ( isset( $definition['options']['sheet'] ) && is_string( $definition['options']['sheet'] ) ) {
				$parser['sheet'] = $definition['options']['sheet'];
			}
			$file = ( new File_Service() )->from_url( (string) $definition['source_url'], $parser );
			if ( is_wp_error( $file ) ) {
				/* translators: %s: error message. */
				return $this->error( 'source_download', sprintf( __( 'Not transferred: the import file could not be downloaded here (%s).', 'import-export-by-rockstarlab' ), $file->get_error_message() ) );
			}
			unset( $definition['source_url'], $definition['file_name'] );
			$definition['file_id']   = $file['file_id'];
			$this->job_files[ $ref ] = $file['file_id'];
			$request               = ( new Import_Service() )->check_request( $definition );
			if ( is_wp_error( $request ) ) {
				File_Store::remove( $file['file_id'] );
				return $request;
			}
			$file_path = $request['file_path'];
			$payload   = $request;
			unset( $request['file_path'] );
			$request['execution_context'] = $context->to_storage();
			$request['settings_transfer'] = true;
			$data                         = [
				'type'            => 'import',
				'data_type'       => $request['import_type'],
				'file_format'     => $request['format'],
				'file_path'       => $file_path,
				'parameters'      => wp_json_encode( $request ),
				'request_payload' => wp_json_encode( $payload ),
			];
		} else {
			$definition = array_intersect_key( $definition, array_flip( self::EXPORT_KEYS ) );
			$request    = Export_Request::normalize( $definition );
			if ( is_wp_error( $request ) ) {
				return $request;
			}
			$params                      = $request;
			$params['execution_context'] = $context->to_storage();
			$params['settings_transfer'] = true;
			$data                        = [
				'type'            => 'export',
				'data_type'       => (string) $request['export_type'],
				'file_format'     => (string) $request['format'],
				'parameters'      => wp_json_encode( $params ),
				'request_payload' => wp_json_encode( $definition ),
			];
		}
		$now = current_time( 'mysql' );
		$id  = rsl_ie()->Model->job->create(
			$data + [
				'job_name'     => $name,
				'status'       => 'cancelled',
				'user_id'      => get_current_user_id(),
				'completed_at' => $now,
			]
		);
		if ( ! $id || is_wp_error( $id ) ) {
			if ( isset( $file['file_id'] ) ) {
				File_Store::remove( $file['file_id'] );
			}
			return $this->error( 'source_save', __( 'Not transferred: the source job could not be saved.', 'import-export-by-rockstarlab' ), 500 );
		}
		Job_Log::write( (int) $id, 'info', __( 'Created from a settings file: this job holds the settings that schedules and triggers repeat. Nothing was imported or exported.', 'import-export-by-rockstarlab' ) );
		return (int) $id;
	}

	/**
	 * Server reference and path of an rsl-remote:// address from another site.
	 *
	 * @param string $address Address.
	 * @return array|null [ 'ref' => string, 'path' => string ].
	 */
	private function remote_ref( $address ) {
		if ( ! preg_match( '#^' . Remote_File_Service::SCHEME . '://([a-z0-9]{8,32})(/.*)?$#', trim( (string) $address ), $m ) ) {
			return null;
		}
		$path = Remote_File_Service::clean_path( $m[2] ?? '/' );
		return is_wp_error( $path ) ? null : [
			'ref'  => $m[1],
			'path' => $path,
		];
	}

	/**
	 * Items of a list section, or a row explaining why the section was not read.
	 *
	 * @param mixed  $data  Section.
	 * @param string $key   Section key.
	 * @param string $label Section label.
	 * @param bool   $write Apply.
	 * @return array|null [ 'list' => items ] or [ 'error' => row ]; null when the section is absent.
	 */
	private function items( $data, $key, $label, $write ) {
		if ( null === $data ) {
			return null;
		}
		if ( ! is_array( $data ) || ( $data && array_keys( $data ) !== range( 0, count( $data ) - 1 ) ) ) {
			return [ 'error' => $this->row( $key, '', $write ? 'failed' : 'skip', __( 'The section is damaged and was not read.', 'import-export-by-rockstarlab' ), $label ) ];
		}
		if ( count( $data ) > self::MAX_ITEMS ) {
			/* translators: %d: number of items. */
			return [ 'error' => $this->row( $key, '', $write ? 'failed' : 'skip', sprintf( __( 'The section has more than %d items and was not read.', 'import-export-by-rockstarlab' ), self::MAX_ITEMS ), $label ) ];
		}
		$list = [];
		foreach ( $data as $item ) {
			$list[] = is_array( $item ) ? $item : [];
		}
		return [ 'list' => $list ];
	}

	/**
	 * A display name from the file.
	 *
	 * @param mixed $name Name.
	 * @return string
	 */
	private function name( $name ) {
		$name = is_scalar( $name ) ? trim( sanitize_text_field( (string) $name ) ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100 ) : substr( $name, 0, 100 );
	}

	/**
	 * One row of the preview or result list.
	 *
	 * @param string $section Section key.
	 * @param string $name    Item name.
	 * @param string $action  add|replace|skip (preview) or added|replaced|skipped|failed (result).
	 * @param string $note    Reason or details.
	 * @param string $label   Section label.
	 * @param string $secret  Value shown once (webhook token).
	 * @return array
	 */
	private function row( $section, $name, $action, $note, $label = '', $secret = '' ) {
		$labels = [
			'add'      => __( 'Will be added', 'import-export-by-rockstarlab' ),
			'replace'  => __( 'Will replace the existing one', 'import-export-by-rockstarlab' ),
			'skip'     => __( 'Skipped', 'import-export-by-rockstarlab' ),
			'added'    => __( 'Added', 'import-export-by-rockstarlab' ),
			'replaced' => __( 'Replaced', 'import-export-by-rockstarlab' ),
			'skipped'  => __( 'Skipped', 'import-export-by-rockstarlab' ),
			'failed'   => __( 'Not transferred', 'import-export-by-rockstarlab' ),
		];
		$action = isset( $labels[ $action ] ) ? $action : 'skip';
		$out    = [
			'section'       => $section,
			'section_label' => '' !== $label ? $label : $section,
			'name'          => sanitize_text_field( $name ),
			'action'        => $action,
			'action_label'  => $labels[ $action ],
			'note'          => trim( sanitize_text_field( $note ) ),
		];
		if ( '' !== $secret ) {
			$out['secret'] = $secret;
		}
		return $out;
	}

	/**
	 * A readable message for an error, including the first invalid field of schema errors.
	 *
	 * @param \WP_Error $error Error.
	 * @return string
	 */
	private function message( \WP_Error $error ) {
		$message = $error->get_error_message();
		if ( 'rest_too_many_items' === $error->get_error_code() || false !== strpos( (string) $message, 'at most' ) ) {
			return sprintf( /* translators: %s: original message. */ __( 'Too many entries: %s', 'import-export-by-rockstarlab' ), $message );
		}
		return (string) $message;
	}

	/**
	 * Error with a status.
	 *
	 * @param string $code    Code suffix.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return \WP_Error
	 */
	private function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'rsl_ie_settings_transfer_' . $code, $message, [ 'status' => $status ] );
	}
}
