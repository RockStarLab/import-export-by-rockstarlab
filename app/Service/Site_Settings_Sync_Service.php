<?php
/**
 * Content Sync of site settings (T-067): push or pull widgets, Customizer, Additional CSS,
 * menu locations, site identity, reading and permalinks between connected sites.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

use RockStarLab\ImportExport\Abilities\Access_Policy;
use RockStarLab\ImportExport\Helper\Content_Sync_Media;
use RockStarLab\ImportExport\Helper\Media_Download;
use RockStarLab\ImportExport\Helper\Remote_API;
use RockStarLab\ImportExport\Model\Connected_Site;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the sections of Site_Settings_Service to a connected site, or gets them from it.
 *
 * The section rules (white list, cleaning, links by slug, images, address replacement) live only in
 * Site_Settings_Service: this class moves its build() data over the Content Sync connection and
 * calls its apply() on the receiving site. The receiving site accepts the request only with its
 * site key (Sync_Authentication) and runs it as the administrator the key is bound to.
 *
 * Overwrite protection (as T-056 for posts): after a sync the receiving site remembers a fingerprint
 * of each written section. When the section was changed there afterwards, a new sync skips it and
 * reports it, unless the user chooses to replace it anyway.
 */
class Site_Settings_Sync_Service {
	/** REST route on the other site (below rsl-ie/v1). */
	const ROUTE = 'site-settings';

	/** First plugin version with this route. */
	const MIN_VERSION = '2.3.25';

	/** Protocol version of the route. */
	const PROTOCOL = 1;

	/** Fingerprints of the sections written by the last sync: section => [hash, at]. */
	const STATE_OPTION = 'rsl_ie_site_settings_sync_state';

	/*
	 * ---------------------------------------------------------------------
	 * This site starts the sync
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Run an ability (site-settings-sync-preview, site-settings-sync).
	 *
	 * @param string $name  Ability name without namespace.
	 * @param array  $input Input.
	 * @return array|\WP_Error
	 */
	public function execute( $name, array $input ) {
		return 'site-settings-sync-preview' === $name ? $this->preview( $input ) : $this->run( $input );
	}

	/**
	 * What a sync would change on the receiving site; nothing is written.
	 *
	 * @param array $input site_id, direction (push|pull), sections.
	 * @return array|\WP_Error
	 */
	public function preview( array $input ) {
		return $this->start( $input, true );
	}

	/**
	 * Push or pull the chosen sections and write a Jobs Log row.
	 *
	 * @param array $input site_id, direction, sections, overwrite_changed.
	 * @return array|\WP_Error
	 */
	public function run( array $input ) {
		return $this->start( $input, false );
	}

	/**
	 * Shared start: checks, connection lock, then push or pull.
	 *
	 * @param array $input Input.
	 * @param bool  $dry   Preview only.
	 * @return array|\WP_Error
	 */
	private function start( array $input, $dry ) {
		$access = self::can_write();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$direction = (string) ( $input['direction'] ?? '' );
		if ( ! in_array( $direction, [ 'push', 'pull' ], true ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_sync_direction', __( 'Choose push (send the settings of this site) or pull (get the settings of the other site).', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$sections = self::sections( $input['sections'] ?? [] );
		if ( is_wp_error( $sections ) ) {
			return $sections;
		}
		$site_id = absint( $input['site_id'] ?? 0 );
		$site    = $site_id ? Connected_Site::get_by_id( $site_id ) : null;
		if ( ! $site ) {
			return new \WP_Error( 'rsl_ie_connection_unavailable', __( 'This connection no longer exists. Choose another site.', 'import-export-by-rockstarlab' ), [ 'status' => 409 ] );
		}
		if ( 'active' !== $site['status'] ) {
			return new \WP_Error( 'rsl_ie_connection_unavailable', __( 'The last check of this connection failed (for example, the other site changed its API key or could not be reached). Open Content Sync, Import, Export > Content Sync, fix the connection with Edit if needed and click Test Connection.', 'import-export-by-rockstarlab' ), [ 'status' => 409 ] );
		}
		if ( ! in_array( $site['direction'], [ $direction, 'bidirectional' ], true ) ) {
			return new \WP_Error(
				'rsl_ie_connection_unavailable',
				'push' === $direction
					? __( 'This connection only receives content from the other site. To send as well, click Edit for this site in Content Sync and save it: saved connections work in both directions.', 'import-export-by-rockstarlab' )
					: __( 'This connection only sends content to the other site. To receive as well, click Edit for this site in Content Sync and save it: saved connections work in both directions.', 'import-export-by-rockstarlab' ),
				[ 'status' => 409 ]
			);
		}
		$guard = apply_filters( 'rsl_ie_sync_connection_guard', true, $site );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		$lock = Job_Lock::acquire_resource( 'connection', $site_id, 5 );
		if ( false === $lock || is_wp_error( $lock ) ) {
			return new \WP_Error( 'rsl_ie_connection_busy', __( 'This connection is already in use. Try again later.', 'import-export-by-rockstarlab' ), [ 'status' => 409 ] );
		}
		$job_id = 0;
		try {
			if ( ! $dry ) {
				$job_id = $this->create_job( $direction, $site, $sections );
			}
			$overwrite = ! empty( $input['overwrite_changed'] );
			$result    = 'push' === $direction ? $this->push( $site, $sections, $dry, $overwrite ) : $this->pull( $site, $sections, $dry, $overwrite );
			if ( is_wp_error( $result ) ) {
				if ( $job_id ) {
					$this->fail_job( $job_id, $result->get_error_message() );
					$result->add_data( [ 'job_id' => $job_id ] + (array) $result->get_error_data() );
				}
				return $result;
			}
			$result = [
				'direction' => $direction,
				'site'      => [
					'id'   => (int) $site['id'],
					'name' => (string) $site['name'],
					'url'  => (string) $site['remote_url'],
				],
				'job_id'    => $job_id,
			] + $result;
			if ( $job_id ) {
				$this->complete_job( $job_id, $result );
				Connected_Site::update_last_sync( $site_id );
			}
			return $result;
		} catch ( \Throwable $e ) {
			if ( $job_id ) {
				$this->fail_job( $job_id, __( 'Site settings sync stopped unexpectedly. Check the sections on both sites before repeating.', 'import-export-by-rockstarlab' ) );
			}
			return new \WP_Error( 'rsl_ie_site_settings_sync_failed', __( 'Site settings sync stopped unexpectedly. Check the sections on both sites before repeating.', 'import-export-by-rockstarlab' ), [ 'status' => 500, 'job_id' => $job_id ] );
		} finally {
			Job_Lock::release( $lock );
		}
	}

	/**
	 * Push: build here, check on the other site, send the images, apply there.
	 *
	 * @param array    $site      Connection.
	 * @param string[] $sections  Sections.
	 * @param bool     $dry       Preview only.
	 * @param bool     $overwrite Replace sections changed on the other site after the last sync.
	 * @return array|\WP_Error
	 */
	private function push( array $site, array $sections, $dry, $overwrite ) {
		$service = new Site_Settings_Service();
		$data    = $service->build( $sections );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		// The other site says which theme is active and which images it still needs.
		$check = $this->remote(
			$site,
			[
				'action'   => 'preview',
				'settings' => $data,
				'sections' => $sections,
			]
		);
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$remote  = (array) ( $check['data'] ?? [] );
		$skipped = $this->theme_skips( (string) ( $remote['theme']['active'] ?? '' ), (string) ( $remote['theme']['active_name'] ?? '' ), get_stylesheet(), (string) wp_get_theme()->get( 'Name' ), $sections );
		$send    = array_values( array_diff( $sections, array_column( $skipped, 'key' ) ) );
		if ( ! $send ) {
			return $this->output( $dry, [], $skipped, [], [], (string) $site['name'], 'push' );
		}
		if ( $skipped ) {
			$data['sections'] = array_intersect_key( $data['sections'], array_flip( $send ) );
			$check            = $this->remote(
				$site,
				[
					'action'   => 'preview',
					'settings' => $data,
					'sections' => $send,
				]
			);
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$remote = (array) ( $check['data'] ?? [] );
		}
		if ( $dry ) {
			return $this->output( true, $remote, $skipped, (array) ( $remote['conflicts'] ?? [] ), [], (string) $site['name'], 'push' );
		}
		$warnings = [];
		$map      = $this->push_media( $site, $data, $send, array_map( 'strval', (array) ( $remote['need_media'] ?? [] ) ), $warnings );
		$applied  = $this->remote(
			$site,
			[
				'action'            => 'apply',
				'settings'          => $data,
				'sections'          => $send,
				'media_map'         => $map ? $map : new \stdClass(),
				'media_since'       => (int) ( $remote['now'] ?? 0 ),
				'overwrite_changed' => (bool) $overwrite,
			],
			300
		);
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}
		$remote = (array) ( $applied['data'] ?? [] );
		return $this->output( false, $remote, $skipped, (array) ( $remote['conflicts'] ?? [] ), $warnings, (string) $site['name'], 'push' );
	}

	/**
	 * Pull: get the sections from the other site, apply them here.
	 *
	 * @param array    $site      Connection.
	 * @param string[] $sections  Sections.
	 * @param bool     $dry       Preview only.
	 * @param bool     $overwrite Replace sections changed here after the last sync.
	 * @return array|\WP_Error
	 */
	private function pull( array $site, array $sections, $dry, $overwrite ) {
		$response = $this->remote(
			$site,
			[
				'action'   => 'send',
				'sections' => $sections,
			]
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = ( new Site_Settings_Service() )->check_data( $response['data']['settings'] ?? null );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$file_theme = is_string( $data['source']['theme'] ?? null ) ? $data['source']['theme'] : '';
		$skipped    = $this->theme_skips( get_stylesheet(), (string) wp_get_theme()->get( 'Name' ), $file_theme, sanitize_text_field( (string) ( $data['source']['theme_name'] ?? $file_theme ) ), $sections );
		$take       = array_values( array_diff( $sections, array_column( $skipped, 'key' ) ) );
		if ( ! $take ) {
			return $this->output( $dry, [], $skipped, [], [], (string) $site['name'], 'pull' );
		}
		$data['sections'] = array_intersect_key( $data['sections'], array_flip( $take ) );
		$started          = time();
		$resolver         = static function ( array $entry ) use ( $site, $started ) {
			$image = [
				'attachment_id' => (int) $entry['id'],
				'url'           => (string) $entry['url'],
				'source_urls'   => [ 'full' => (string) $entry['url'] ],
				'title'         => (string) $entry['title'],
				'alt_text'      => (string) $entry['alt'],
				'upload_subdir' => (string) $entry['subdir'],
			];
			$id    = ( new Media_Transport_Service() )->pull_image( $image, $site );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			$result = self::attachment_result( (int) $id, $started );
			// A file that is not an image is refused by the settings import: the copy added just now goes.
			if ( $result > 0 && 0 !== strpos( (string) get_post_mime_type( $result ), 'image/' ) ) {
				wp_delete_attachment( $result, true );
				return new \WP_Error( 'rsl_ie_site_settings_image_missing', __( 'the file is not an image of this site.', 'import-export-by-rockstarlab' ) );
			}
			return $result;
		};
		$local            = $this->receive( $data, $take, $dry, $overwrite, $resolver );
		if ( is_wp_error( $local ) ) {
			return $local;
		}
		return $this->output( $dry, $local, $skipped, (array) $local['conflicts'], [], (string) $site['name'], 'pull' );
	}

	/**
	 * Theme sections are left out when the two sites use different themes.
	 *
	 * @param string   $target      Theme of the receiving site.
	 * @param string   $target_name Its name.
	 * @param string   $source      Theme of the sending site.
	 * @param string   $source_name Its name.
	 * @param string[] $sections    Chosen sections.
	 * @return array[] key, label, reason.
	 */
	private function theme_skips( $target, $target_name, $source, $source_name, array $sections ) {
		if ( '' === $target || '' === $source || $target === $source ) {
			return [];
		}
		$labels = Site_Settings_Service::labels();
		$out    = [];
		foreach ( array_intersect( $sections, Site_Settings_Service::THEME_SECTIONS ) as $key ) {
			$out[] = [
				'key'    => $key,
				'label'  => $labels[ $key ],
				'reason' => sprintf(
					/* translators: 1: theme of the sending site, 2: theme of the receiving site. */
					__( 'Not sent: the sites use different themes (%1$s → %2$s). Customizer settings, Additional CSS and menu locations belong to a theme. Activate the same theme on both sites to sync them.', 'import-export-by-rockstarlab' ),
					'' !== $source_name ? $source_name : $source,
					'' !== $target_name ? $target_name : $target
				),
			];
		}
		return $out;
	}

	/**
	 * Send the images of the sections to the other site through the Content Sync media transport.
	 *
	 * @param array    $site     Connection.
	 * @param array    $data     Built settings.
	 * @param string[] $sections Sections being sent.
	 * @param string[] $need     Refs the other site does not have (empty: send all).
	 * @param string[] $warnings Filled with images that could not be sent.
	 * @return array ref => [id, created].
	 */
	private function push_media( array $site, array $data, array $sections, array $need, array &$warnings ) {
		$map       = [];
		$transport = new Media_Transport_Service();
		foreach ( (array) $data['media'] as $entry ) {
			$ref = (string) ( $entry['ref'] ?? '' );
			if ( '' === $ref || ! in_array( $ref, $need, true ) ) {
				continue;
			}
			if ( ! empty( $entry['sections'] ) && ! array_intersect( (array) $entry['sections'], $sections ) ) {
				continue;
			}
			$image = (int) ( $entry['id'] ?? 0 ) ? Content_Sync_Media::prepare_image_data( (int) $entry['id'] ) : null;
			if ( ! $image ) {
				continue; // The other site downloads it from its URL.
			}
			$id = $transport->push_image( $image, $site );
			if ( is_wp_error( $id ) || (int) $id < 1 ) {
				/* translators: 1: file name, 2: reason. */
				$warnings[] = sprintf( __( 'Image %1$s was not sent: %2$s', 'import-export-by-rockstarlab' ), wp_basename( (string) $entry['url'] ), is_wp_error( $id ) ? $id->get_error_message() : __( 'the other site did not accept it.', 'import-export-by-rockstarlab' ) );
				continue;
			}
			$map[ $ref ] = [
				'id'      => (int) $id,
				'created' => true,
			];
		}
		return $map;
	}

	/**
	 * One result shape for the screen, abilities and CLI.
	 *
	 * @param bool   $dry       Preview.
	 * @param array  $receiver  Answer of receive() (here or on the other site).
	 * @param array  $skipped   Sections left out here (theme).
	 * @param array  $conflicts Sections changed on the receiving site after the last sync.
	 * @param array  $warnings  Extra warnings (images not sent).
	 * @param string $site_name Other site.
	 * @param string $direction push|pull.
	 * @return array
	 */
	private function output( $dry, array $receiver, array $skipped, array $conflicts, array $warnings, $site_name, $direction ) {
		$where = 'push' === $direction ? $site_name : __( 'this site', 'import-export-by-rockstarlab' );
		$plan  = isset( $receiver['plan'] ) && is_array( $receiver['plan'] ) ? $receiver['plan'] : self::empty_plan( $dry );
		$plan['warnings'] = array_values( array_merge( $warnings, array_map( 'strval', (array) ( $plan['warnings'] ?? [] ) ) ) );
		$out_conflicts    = [];
		foreach ( $conflicts as $conflict ) {
			if ( ! is_array( $conflict ) || empty( $conflict['key'] ) ) {
				continue;
			}
			$at              = (int) ( $conflict['synced_at'] ?? 0 );
			$out_conflicts[] = [
				'key'         => sanitize_key( $conflict['key'] ),
				'label'       => sanitize_text_field( (string) ( $conflict['label'] ?? '' ) ),
				'synced_at'   => $at ? wp_date( 'Y-m-d H:i', $at ) : '',
				'overwritten' => ! empty( $conflict['overwritten'] ),
				'message'     => sprintf(
					/* translators: 1: site name or "this site", 2: date and time of the last sync. */
					__( 'Changed on %1$s after the last settings sync (%2$s).', 'import-export-by-rockstarlab' ),
					$where,
					$at ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at ) : '—'
				),
			];
		}
		return [
			'dry_run'   => (bool) $dry,
			'target'    => $where,
			'plan'      => $plan,
			'file'      => isset( $receiver['file'] ) && is_array( $receiver['file'] ) ? $receiver['file'] : null,
			'skipped'   => array_values( $skipped ),
			'conflicts' => $out_conflicts,
		];
	}

	/**
	 * Result of apply() when no section is applied.
	 *
	 * @param bool $dry Dry run.
	 * @return array
	 */
	private static function empty_plan( $dry ) {
		return [
			'dry_run'  => (bool) $dry,
			'sections' => [],
			'unknown'  => [],
			'media'    => [
				'added'  => 0,
				'reused' => 0,
				'failed' => 0,
			],
			'theme'    => [
				'file'        => '',
				'file_name'   => '',
				'active'      => get_stylesheet(),
				'active_name' => (string) wp_get_theme()->get( 'Name' ),
				'match'       => true,
				'installed'   => true,
			],
			'warnings' => [],
		];
	}

	/**
	 * POST to the site settings route of the other site.
	 *
	 * @param array $site    Connection.
	 * @param array $payload Body.
	 * @param int   $timeout Timeout.
	 * @return array|\WP_Error Decoded answer.
	 */
	private function remote( array $site, array $payload, $timeout = 120 ) {
		$response = Remote_API::post(
			(string) $site['remote_url'],
			self::ROUTE,
			[
				'timeout' => $timeout,
				'headers' => [
					'Authorization' => 'Bearer ' . $site['api_key'],
					'Content-Type'  => 'application/json',
				],
				'body'    => wp_json_encode( $payload + [ 'protocol' => self::PROTOCOL ] ),
			]
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'rsl_ie_remote_error', Remote_API::failure_message( $response ), [ 'status' => 502 ] );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 404 === $code && is_array( $body ) && 'rest_no_route' === ( $body['code'] ?? '' ) ) {
			return self::old_peer();
		}
		if ( 200 !== $code ) {
			$message = is_array( $body ) && ! empty( $body['message'] ) && is_scalar( $body['message'] )
				? (string) $body['message']
				/* translators: %d: HTTP status code. */
				: sprintf( __( 'Request failed with status code: %d', 'import-export-by-rockstarlab' ), $code );
			return new \WP_Error( 'rsl_ie_remote_status', $message, [ 'status' => in_array( $code, [ 400, 403, 409, 413 ], true ) ? $code : 502 ] );
		}
		if ( ! is_array( $body ) || empty( $body['success'] ) ) {
			return new \WP_Error( 'rsl_ie_remote_invalid', __( 'Remote site returned invalid data.', 'import-export-by-rockstarlab' ), [ 'status' => 502 ] );
		}
		return $body;
	}

	/**
	 * The other site has a plugin version without this route.
	 *
	 * @return \WP_Error
	 */
	public static function old_peer() {
		return new \WP_Error(
			'rsl_ie_site_settings_sync_old_peer',
			/* translators: %s: plugin version. */
			sprintf( __( 'The other site needs Import Export by RockStarLab %s or newer to sync site settings. Update the plugin there and try again. Nothing was changed.', 'import-export-by-rockstarlab' ), self::MIN_VERSION ),
			[ 'status' => 409 ]
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Jobs Log
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Jobs Log row of a push or pull.
	 *
	 * @param string   $direction push|pull.
	 * @param array    $site      Connection.
	 * @param string[] $sections  Sections.
	 * @return int
	 */
	private function create_job( $direction, array $site, array $sections ) {
		$id = rsl_ie()->Model->job->create(
			[
				'job_name'        => substr(
					'push' === $direction
						/* translators: %s: site name. */
						? sprintf( __( 'Site settings: push to %s', 'import-export-by-rockstarlab' ), $site['name'] )
						/* translators: %s: site name. */
						: sprintf( __( 'Site settings: pull from %s', 'import-export-by-rockstarlab' ), $site['name'] ),
					0,
					250
				),
				'type'            => 'push' === $direction ? 'content_sync_push' : 'content_sync_pull',
				'data_type'       => 'site_settings',
				'file_format'     => 'json',
				'status'          => 'processing',
				'user_id'         => get_current_user_id(),
				'total_items'     => count( $sections ),
				'processed_items' => 0,
				'started_at'      => current_time( 'mysql' ),
				'parameters'      => wp_json_encode(
					[
						'direction'  => $direction,
						'site_id'    => (int) $site['id'],
						'remote_url' => (string) $site['remote_url'],
						'sections'   => array_values( $sections ),
					]
				),
			]
		);
		return is_wp_error( $id ) ? 0 : (int) $id;
	}

	/**
	 * Finish the Jobs Log row with one line per section.
	 *
	 * @param int   $job_id Job.
	 * @param array $result Result of start().
	 */
	private function complete_job( $job_id, array $result ) {
		$notes   = [];
		$counts  = [
			'applied' => 0,
			'skipped' => 0,
			'failed'  => 0,
		];
		$blocked = array_column( array_filter( $result['conflicts'], static function ( $c ) {
			return empty( $c['overwritten'] );
		} ), null, 'key' );
		foreach ( $result['plan']['sections'] as $section ) {
			$status = (string) ( $section['status'] ?? '' );
			if ( 'applied' === $status ) {
				++$counts['applied'];
				$text = __( 'Replaced', 'import-export-by-rockstarlab' );
			} elseif ( 'failed' === $status ) {
				++$counts['failed'];
				$text = __( 'Failed', 'import-export-by-rockstarlab' );
			} else {
				++$counts['skipped'];
				$text = __( 'Skipped', 'import-export-by-rockstarlab' );
			}
			$extra = array_map( 'strval', (array) ( $section['warnings'] ?? [] ) );
			$notes[] = [
				'label' => (string) $section['label'],
				'text'  => trim( $text . ( $extra ? ': ' . implode( ' ', $extra ) : '' ) ),
			];
		}
		foreach ( $result['skipped'] as $skip ) {
			++$counts['skipped'];
			$notes[] = [
				'label' => (string) $skip['label'],
				'text'  => (string) $skip['reason'],
			];
		}
		foreach ( $blocked as $conflict ) {
			++$counts['skipped'];
			$notes[] = [
				'label' => (string) $conflict['label'],
				'text'  => __( 'Skipped:', 'import-export-by-rockstarlab' ) . ' ' . (string) $conflict['message'],
			];
		}
		foreach ( $result['plan']['warnings'] as $warning ) {
			$notes[] = [
				'label' => __( 'Warning', 'import-export-by-rockstarlab' ),
				'text'  => (string) $warning,
			];
		}
		$media = (array) ( $result['plan']['media'] ?? [] );
		if ( ! empty( $media['added'] ) || ! empty( $media['reused'] ) || ! empty( $media['failed'] ) ) {
			$notes[] = [
				'label' => __( 'Images', 'import-export-by-rockstarlab' ),
				/* translators: 1: added, 2: already there, 3: not added. */
				'text'  => sprintf( __( '%1$d added, %2$d already there, %3$d not added', 'import-export-by-rockstarlab' ), (int) ( $media['added'] ?? 0 ), (int) ( $media['reused'] ?? 0 ), (int) ( $media['failed'] ?? 0 ) ),
			];
		}
		$total = $counts['applied'] + $counts['skipped'] + $counts['failed'];
		rsl_ie()->Model->job->update(
			$job_id,
			[
				'status'          => $counts['failed'] ? 'failed' : 'completed',
				'total_items'     => $total,
				'processed_items' => $total,
				'success_items'   => $counts['applied'],
				'imported_items'  => $counts['applied'],
				'skipped_items'   => $counts['skipped'],
				'failed_items'    => $counts['failed'],
				'error_items'     => $counts['failed'],
				'progress'        => 100,
				'completed_at'    => current_time( 'mysql' ),
				'updated_at'      => current_time( 'mysql' ),
				'result'          => wp_json_encode(
					[
						'site_settings' => true,
						'direction'     => $result['direction'],
						'sections'      => array_map(
							static function ( $s ) {
								return [
									'key'     => $s['key'],
									'status'  => $s['status'],
									'changes' => count( (array) $s['changes'] ),
								];
							},
							$result['plan']['sections']
						),
						'skipped'       => $result['skipped'],
						'conflicts'     => $result['conflicts'],
						'notes'         => $notes,
					]
				),
			]
		);
	}

	/**
	 * Mark the Jobs Log row failed.
	 *
	 * @param int    $job_id  Job.
	 * @param string $message Message.
	 */
	private function fail_job( $job_id, $message ) {
		rsl_ie()->Model->job->update(
			$job_id,
			[
				'status'       => 'failed',
				'failed_items' => 1,
				'error_items'  => 1,
				'progress'     => 100,
				'completed_at' => current_time( 'mysql' ),
				'updated_at'   => current_time( 'mysql' ),
				'result'       => wp_json_encode(
					[
						'site_settings' => true,
						'error'         => (string) $message,
						'notes'         => [
							[
								'label' => __( 'Error', 'import-export-by-rockstarlab' ),
								'text'  => (string) $message,
							],
						],
					]
				),
			]
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * This site receives (REST route of the other site, or a pull here)
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Handle the REST route rsl-ie/v1/site-settings (already authenticated with the site key and
	 * running as the bound administrator).
	 *
	 * @param array $params Request body.
	 * @return array|\WP_Error
	 */
	public function handle_peer( array $params ) {
		$action = (string) ( $params['action'] ?? '' );
		if ( ! in_array( $action, [ 'send', 'preview', 'apply' ], true ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_sync_action', __( 'Unknown site settings action.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		$access = 'send' === $action ? Access_Policy::check_management() : self::can_write();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$sections = self::sections( $params['sections'] ?? [] );
		if ( is_wp_error( $sections ) ) {
			return $sections;
		}
		if ( 'send' === $action ) {
			$data = ( new Site_Settings_Service() )->build( $sections );
			return is_wp_error( $data ) ? $data : [
				'settings' => $data,
				'protocol' => self::PROTOCOL,
			];
		}
		$settings = $params['settings'] ?? null;
		if ( strlen( (string) wp_json_encode( $settings ) ) > Site_Settings_Service::MAX_JSON_BYTES ) {
			return Site_Settings_Service::too_large();
		}
		$data = ( new Site_Settings_Service() )->check_data( $settings );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$map = [];
		foreach ( is_array( $params['media_map'] ?? null ) ? array_slice( $params['media_map'], 0, Site_Settings_Service::MAX_IMAGES, true ) : [] as $ref => $item ) {
			if ( is_string( $ref ) && preg_match( '/^m\d{1,4}$/', $ref ) && is_array( $item ) && isset( $item['id'] ) && is_numeric( $item['id'] ) && (int) $item['id'] > 0 ) {
				$map[ $ref ] = [
					'id'      => (int) $item['id'],
					'created' => ! empty( $item['created'] ),
				];
			}
		}
		// Images sent by this sync arrived after the preview: its time on this site comes back in
		// media_since, so an image this site already had counts as "already there", not "added".
		$since    = isset( $params['media_since'] ) && is_numeric( $params['media_since'] ) ? (int) $params['media_since'] : 0;
		$started  = $since > 0 ? min( time(), max( $since, time() - HOUR_IN_SECONDS ) ) : time() - 600;
		$resolver = static function ( array $entry ) use ( $map, $started ) {
			if ( isset( $map[ $entry['ref'] ] ) ) {
				return self::attachment_result( $map[ $entry['ref'] ]['id'], $started );
			}
			return '' !== $entry['url'] ? Media_Download::fetch( $entry['url'], 30 ) : new \WP_Error( 'rsl_ie_site_settings_image_missing', __( 'the image was not sent.', 'import-export-by-rockstarlab' ) );
		};
		return $this->receive( $data, $sections, 'preview' === $action, ! empty( $params['overwrite_changed'] ), $resolver );
	}

	/**
	 * Apply (or plan) received settings on this site, with the overwrite protection.
	 *
	 * @param array    $data      Checked settings data.
	 * @param string[] $sections  Sections.
	 * @param bool     $dry       Plan only.
	 * @param bool     $overwrite Replace sections changed here after the last sync.
	 * @param callable $resolver  Image resolver for Site_Settings_Service::apply().
	 * @return array|\WP_Error plan, file (preview), conflicts, need_media, theme.
	 */
	public function receive( array $data, array $sections, $dry, $overwrite, $resolver ) {
		$access = self::can_write();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$sections  = array_values( array_filter( $sections ?: Site_Settings_Service::SECTIONS, static function ( $s ) use ( $data ) {
			return isset( $data['sections'][ $s ] ) && is_array( $data['sections'][ $s ] );
		} ) );
		$service   = new Site_Settings_Service();
		$conflicts = $this->conflicts( $sections );
		$blocked   = $overwrite ? [] : array_column( $conflicts, 'key' );
		$apply     = $dry ? $sections : array_values( array_diff( $sections, $blocked ) );
		foreach ( $conflicts as $i => $conflict ) {
			$conflicts[ $i ]['overwritten'] = ! $dry && $overwrite;
		}
		$plan = self::empty_plan( $dry );
		if ( $apply ) {
			$plan = $service->apply(
				[ 'data' => $data ],
				[
					'sections'   => $apply,
					'theme_mods' => 'skip',
					'dry_run'    => (bool) $dry,
				],
				$resolver
			);
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
		}
		$reading = $data['sections']['reading'] ?? null;
		if ( in_array( 'reading', $apply, true ) && is_array( $reading ) && isset( $reading['blog_public'] ) && 0 === (int) $reading['blog_public'] && '0' !== (string) get_option( 'blog_public' ) ) {
			$plan['warnings'][] = __( 'Reading: search engines will be asked not to index the receiving site ("Discourage search engines" is on in the settings that are sent). Untick Reading if the receiving site is a live site.', 'import-export-by-rockstarlab' );
		}
		if ( ! $dry ) {
			$written = [];
			foreach ( (array) $plan['sections'] as $section ) {
				if ( 'applied' === ( $section['status'] ?? '' ) ) {
					$written[] = $section['key'];
				}
			}
			$this->remember( $written );
		}
		$theme = (array) ( $plan['theme'] ?? [] );
		return [
			'plan'       => $plan,
			'file'       => $dry ? $service->inspect( $data ) : null,
			'conflicts'  => $conflicts,
			'need_media' => $dry ? $this->missing_media( $data, $apply ) : [],
			'now'        => time(),
			'theme'      => [
				'active'      => get_stylesheet(),
				'active_name' => (string) wp_get_theme()->get( 'Name' ),
			] + $theme,
		];
	}

	/**
	 * Attachment ID for the image resolver: positive when the media transport has just added it,
	 * negative when it found the same image already here.
	 *
	 * @param int $id      Attachment ID.
	 * @param int $started Time the transfer started.
	 * @return int
	 */
	private static function attachment_result( $id, $started ) {
		$post = get_post( $id );
		return $post && strtotime( $post->post_date_gmt . ' UTC' ) >= $started ? $id : -$id;
	}

	/**
	 * Refs of the images that this site does not have yet (by the source address, as apply() looks them up).
	 *
	 * @param array    $data     Settings.
	 * @param string[] $sections Sections.
	 * @return string[]
	 */
	private function missing_media( array $data, array $sections ) {
		$out = [];
		foreach ( (array) $data['media'] as $ref => $entry ) {
			if ( $entry['sections'] && ! array_intersect( $entry['sections'], $sections ) ) {
				continue;
			}
			$found = get_posts(
				[
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_key'       => Site_Settings_Service::SOURCE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One lookup per image.
					'meta_value'     => md5( (string) $entry['url'] ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One lookup per image.
				]
			);
			if ( ! $found ) {
				$out[] = (string) $ref;
			}
		}
		return $out;
	}

	/**
	 * Sections changed on this site after the last sync wrote them.
	 *
	 * @param string[] $sections Sections.
	 * @return array[] key, label, synced_at.
	 */
	private function conflicts( array $sections ) {
		$state = get_option( self::STATE_OPTION, [] );
		$state = is_array( $state ) ? $state : [];
		$check = array_values( array_filter( $sections, static function ( $s ) use ( $state ) {
			return isset( $state[ $s ]['hash'] );
		} ) );
		if ( ! $check ) {
			return [];
		}
		$now    = $this->fingerprints( $check );
		$labels = Site_Settings_Service::labels();
		$out    = [];
		foreach ( $check as $section ) {
			if ( isset( $now[ $section ] ) && ! hash_equals( (string) $state[ $section ]['hash'], $now[ $section ] ) ) {
				$out[] = [
					'key'       => $section,
					'label'     => $labels[ $section ],
					'synced_at' => (int) ( $state[ $section ]['at'] ?? 0 ),
				];
			}
		}
		return $out;
	}

	/**
	 * Remember the state of the sections a sync has just written.
	 *
	 * @param string[] $sections Sections.
	 */
	private function remember( array $sections ) {
		if ( ! $sections ) {
			return;
		}
		$state = get_option( self::STATE_OPTION, [] );
		$state = is_array( $state ) ? $state : [];
		foreach ( $this->fingerprints( $sections ) as $section => $hash ) {
			$state[ $section ] = [
				'hash' => $hash,
				'at'   => time(),
			];
		}
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Fingerprint of each section as this site would export it now.
	 *
	 * @param string[] $sections Sections.
	 * @return array<string,string>
	 */
	private function fingerprints( array $sections ) {
		$data = ( new Site_Settings_Service() )->build( $sections );
		if ( is_wp_error( $data ) ) {
			return [];
		}
		$out = [];
		foreach ( $sections as $section ) {
			if ( isset( $data['sections'][ $section ] ) ) {
				$out[ $section ] = md5( (string) wp_json_encode( $data['sections'][ $section ] ) );
			}
		}
		return $out;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Shared checks
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Writing site settings needs manage_options and edit_theme_options.
	 *
	 * @return true|\WP_Error
	 */
	public static function can_write() {
		$access = Access_Policy::check_management();
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return new \WP_Error( 'rsl_ie_site_settings_forbidden', __( 'Syncing site settings needs an administrator who can manage options and change the theme options (manage_options and edit_theme_options). On the receiving site, the user bound to the site key needs these rights. Nothing was changed.', 'import-export-by-rockstarlab' ), [ 'status' => 403 ] );
		}
		return true;
	}

	/**
	 * Check the chosen sections.
	 *
	 * @param mixed $sections Section keys (empty: all).
	 * @return string[]|\WP_Error
	 */
	public static function sections( $sections ) {
		$sections = is_array( $sections ) ? array_values( array_unique( array_map( 'strval', $sections ) ) ) : [];
		$unknown  = array_diff( $sections, Site_Settings_Service::SECTIONS );
		if ( $unknown ) {
			return new \WP_Error(
				'rsl_ie_site_settings_unknown_section',
				/* translators: 1: unknown sections, 2: valid sections. */
				sprintf( __( 'Unknown section: %1$s. Sections: %2$s.', 'import-export-by-rockstarlab' ), implode( ', ', array_map( 'sanitize_key', $unknown ) ), implode( ', ', Site_Settings_Service::SECTIONS ) ),
				[ 'status' => 400 ]
			);
		}
		return $sections ? array_values( array_intersect( Site_Settings_Service::SECTIONS, $sections ) ) : Site_Settings_Service::SECTIONS;
	}
}
