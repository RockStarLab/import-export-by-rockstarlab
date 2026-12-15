<?php
/**
 * Backup before an import through a supported backup plugin.
 *
 * The wizard (and later Content Updater and the table editor) only talks to this class.
 * A provider is a class with these static methods, see UpdraftPlus_Service:
 * pre_import_state(), start_pre_import_backup( $components, $label ),
 * pre_import_backup_status( $id ), cancel_pre_import_backup( $id ), claim_pre_import_backup( $id ),
 * release_pre_import_backup( $id ).
 *
 * Only interactive runs make a backup. Schedules, triggers, restarts from Jobs Log, WP-CLI
 * and abilities never do: the choice is not part of the import request, so it is not
 * stored in the job, in its replay payload or in a mapping template.
 *
 * @package RockStarLab\ImportExport\Service
 */

namespace RockStarLab\ImportExport\Service;

defined( 'ABSPATH' ) || exit;

/** Backup before an import: provider choice, parts to back up and the remembered checkbox. */
class Pre_Import_Backup {
	/** User meta with the remembered checkbox ('1' or '0'). */
	const PREFERENCE = 'rsl_ie_pre_import_backup';

	/** Import types that load files into uploads by themselves. */
	const FILE_TYPES = [ 'media', 'media_sync' ];

	/**
	 * Supported providers, in order of preference.
	 *
	 * @return array<string,string> Provider ID => class name.
	 */
	public static function providers() {
		return (array) apply_filters( 'rsl_ie_pre_import_backup_providers', [ 'updraftplus' => UpdraftPlus_Service::class ] );
	}

	/**
	 * State for the checkbox: the first usable provider, else the first one that is active,
	 * else "none installed" with a link to the plugin installer.
	 *
	 * @return array{available:bool,provider:string,name:string,reason:string,message:string,url:string,install_url:string,checked:bool}
	 */
	public static function state() {
		$fallback = null;
		foreach ( self::providers() as $id => $class ) {
			if ( ! is_string( $class ) || ! method_exists( $class, 'pre_import_state' ) ) {
				continue;
			}
			$state = $class::pre_import_state();
			if ( ! empty( $state['available'] ) ) {
				return self::with_common( $state, $id );
			}
			if ( null === $fallback && 'inactive' !== $state['reason'] ) {
				$fallback = self::with_common( $state, $id );
			}
		}
		if ( $fallback ) {
			return $fallback;
		}
		return self::with_common(
			[
				'available' => false,
				'name'      => '',
				'reason'    => 'inactive',
				'message'   => __( 'To back up the site before an import, install and activate a backup plugin, for example UpdraftPlus.', 'import-export-by-rockstarlab' ),
				'url'       => '',
			],
			''
		);
	}

	/**
	 * Add fields shared by all providers.
	 *
	 * @param array  $state Provider state.
	 * @param string $id    Provider ID.
	 * @return array
	 */
	private static function with_common( array $state, $id ) {
		$install = current_user_can( 'install_plugins' )
			? ( is_multisite() ? network_admin_url( 'plugin-install.php?s=UpdraftPlus&tab=search&type=term' ) : admin_url( 'plugin-install.php?s=UpdraftPlus&tab=search&type=term' ) )
			: '';
		return [
			'available'   => ! empty( $state['available'] ),
			'provider'    => $id,
			'name'        => (string) ( $state['name'] ?? '' ),
			'reason'      => (string) ( $state['reason'] ?? '' ),
			'message'     => (string) ( $state['message'] ?? '' ),
			'url'         => (string) ( $state['url'] ?? '' ),
			'install_url' => $install,
			'checked'     => ! empty( $state['available'] ) && self::preference(),
		];
	}

	/**
	 * Remembered checkbox of the current user. Off until the user turns it on.
	 *
	 * @return bool
	 */
	public static function preference() {
		return '1' === (string) get_user_meta( get_current_user_id(), self::PREFERENCE, true );
	}

	/**
	 * Remember the checkbox for the current user.
	 *
	 * @param bool $enabled Checked.
	 * @return void
	 */
	public static function remember( $enabled ) {
		update_user_meta( get_current_user_id(), self::PREFERENCE, $enabled ? '1' : '0' );
	}

	/**
	 * Parts to back up: the database always, uploads only when this import can change media.
	 *
	 * Media can change when the import type is a media import, or when downloading media is on
	 * and the mapping has an image or attachment field. Callers that do not know the mapping
	 * (empty array) keep the safe answer: uploads whenever downloading is on.
	 *
	 * @param string $import_type Import type.
	 * @param array  $options     Import options (auto_import_media, download_images).
	 * @param array  $mapping     Field mapping rows with 'target_field'.
	 * @return string[]
	 */
	public static function components( $import_type, array $options, array $mapping = [] ) {
		if ( in_array( (string) $import_type, self::FILE_TYPES, true ) ) {
			return [ 'db', 'uploads' ];
		}
		$downloads = rest_sanitize_boolean( $options['auto_import_media'] ?? false )
			|| rest_sanitize_boolean( $options['download_images'] ?? false );
		if ( ! $downloads ) {
			return [ 'db' ];
		}
		return ! $mapping || self::maps_media_field( $mapping ) ? [ 'db', 'uploads' ] : [ 'db' ];
	}

	/**
	 * Whether the mapping has a target field that holds an image or a file.
	 *
	 * @param array $mapping Field mapping rows.
	 * @return bool
	 */
	public static function maps_media_field( array $mapping ) {
		foreach ( $mapping as $row ) {
			$target = is_array( $row ) ? (string) ( $row['target_field'] ?? '' ) : '';
			if ( '' !== $target && preg_match( '/image|img|thumb|gallery|attachment|photo|picture|media|logo|avatar|cover|banner|icon|video|audio|pdf|upload|document|download/i', $target ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Provider class by ID.
	 *
	 * @param string $provider Provider ID.
	 * @return string|\WP_Error
	 */
	private static function provider( $provider ) {
		$providers = self::providers();
		$class     = $providers[ $provider ] ?? '';
		if ( ! is_string( $class ) || ! method_exists( $class, 'start_pre_import_backup' ) ) {
			return new \WP_Error( 'rsl_ie_backup_provider', __( 'This backup plugin is not supported.', 'import-export-by-rockstarlab' ), [ 'status' => 400 ] );
		}
		return $class;
	}

	/**
	 * Start the backup.
	 *
	 * @param string $import_type Import type.
	 * @param array  $options     Import options.
	 * @param array  $mapping     Field mapping rows.
	 * @return array|\WP_Error Operation with 'provider'.
	 */
	public static function start( $import_type, array $options, array $mapping = [] ) {
		$state = self::state();
		if ( ! $state['available'] ) {
			return new \WP_Error( 'rsl_ie_backup_unavailable', $state['message'], [ 'status' => 403 ] );
		}
		$class  = self::provider( $state['provider'] );
		$result = is_wp_error( $class ) ? $class : $class::start_pre_import_backup(
			self::components( $import_type, $options, $mapping ),
			/* translators: %s: date and time of the backup. */
			sprintf( __( 'Before import %s', 'import-export-by-rockstarlab' ), wp_date( 'Y-m-d H:i' ) )
		);
		return is_wp_error( $result ) ? $result : [ 'provider' => $state['provider'] ] + $result;
	}

	/**
	 * Run a provider operation by provider and backup operation ID.
	 *
	 * @param string $method   Provider method.
	 * @param string $provider Provider ID.
	 * @param string $id       Operation ID.
	 * @return array|\WP_Error
	 */
	private static function call( $method, $provider, $id ) {
		$class = self::provider( $provider );
		if ( is_wp_error( $class ) ) {
			return $class;
		}
		if ( ! self::state()['available'] ) {
			return new \WP_Error( 'rsl_ie_backup_unavailable', __( 'You cannot make backups on this site.', 'import-export-by-rockstarlab' ), [ 'status' => 403 ] );
		}
		$result = $class::$method( (string) $id );
		return is_wp_error( $result ) ? $result : [ 'provider' => $provider ] + $result;
	}

	/**
	 * Progress of the backup.
	 *
	 * @param string $provider Provider ID.
	 * @param string $id       Operation ID.
	 * @return array|\WP_Error
	 */
	public static function status( $provider, $id ) {
		return self::call( 'pre_import_backup_status', $provider, $id );
	}

	/**
	 * Cancel the backup.
	 *
	 * @param string $provider Provider ID.
	 * @param string $id       Operation ID.
	 * @return array|\WP_Error
	 */
	public static function cancel( $provider, $id ) {
		return self::call( 'cancel_pre_import_backup', $provider, $id );
	}

	/**
	 * Take the finished backup for one import.
	 *
	 * @param string $provider Provider ID.
	 * @param string $id       Operation ID.
	 * @return array|\WP_Error
	 */
	public static function claim( $provider, $id ) {
		return self::call( 'claim_pre_import_backup', $provider, $id );
	}

	/**
	 * Give a claimed backup back when the import did not start.
	 *
	 * @param string $provider Provider ID.
	 * @param string $id       Operation ID.
	 * @return array|\WP_Error
	 */
	public static function release( $provider, $id ) {
		return self::call( 'release_pre_import_backup', $provider, $id );
	}

	/**
	 * Line for the job log: which backup was made before this import.
	 *
	 * @param array $backup Claimed backup.
	 * @return string
	 */
	public static function log_line( array $backup ) {
		$names = [
			'db'      => __( 'database', 'import-export-by-rockstarlab' ),
			'uploads' => __( 'uploads folder', 'import-export-by-rockstarlab' ),
		];
		$parts = array_map(
			static function ( $part ) use ( $names ) {
				return $names[ $part ] ?? $part;
			},
			(array) $backup['components']
		);
		return sprintf(
			/* translators: 1: backup plugin, 2: backup set ID, 3: date and time, 4: list of backed up parts. */
			__( 'Backup before import made with %1$s: backup set %2$s, finished %3$s, contains: %4$s.', 'import-export-by-rockstarlab' ),
			'updraftplus' === $backup['provider'] ? 'UpdraftPlus' : $backup['provider'],
			$backup['backup_id'],
			wp_date( 'Y-m-d H:i:s', (int) $backup['completed_at'] ),
			implode( ', ', $parts )
		);
	}
}
