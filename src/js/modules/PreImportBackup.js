import { __, sprintf } from '@wordpress/i18n';
import Utils from './utils';

/**
 * Backup before an import through a backup plugin (UpdraftPlus).
 *
 * Reusable: the checkbox markup comes from app/View/settings/partials/pre-import-backup.php,
 * the stage panel is rendered here into any container. The import wizard uses it on
 * steps 5 and 6; Content Updater and the table editor can use the same calls.
 *
 * Usage:
 *   const backup = await PreImportBackup.run( $panel, { import_type, options } );
 *   // backup: { provider, job_id } | { skipped: true } | null (cancelled)
 */
const PreImportBackup = {
	/** Current operation, so Cancel can stop it. */
	current: null,
	cancelled: false,

	/**
	 * Checkbox wrapper.
	 *
	 * @return {jQuery} Wrapper.
	 */
	$root() {
		return jQuery( '.rsl-ie-pre-import-backup' ).first();
	},

	/**
	 * Whether a backup plugin can make the backup for this user.
	 *
	 * @return {boolean} Available.
	 */
	isAvailable() {
		return this.$root().data( 'available' ) === 1;
	},

	/**
	 * Whether a supported backup plugin is active, even if this user cannot use it.
	 *
	 * @return {boolean} Active.
	 */
	hasProvider() {
		return !! this.$root().data( 'provider' );
	},

	/**
	 * Whether the user asked for a backup.
	 *
	 * @return {boolean} Checked and available.
	 */
	isChecked() {
		return (
			this.isAvailable() &&
			this.$root()
				.find( '.rsl-ie-pre-import-backup-checkbox' )
				.is( ':checked' )
		);
	},

	/**
	 * Value to send with the import start so the server remembers the checkbox.
	 *
	 * @return {string} '1', '0' or '' (not available).
	 */
	preferenceValue() {
		if ( ! this.isAvailable() ) {
			return '';
		}
		return this.isChecked() ? '1' : '0';
	},

	/**
	 * Backup plugin name.
	 *
	 * @return {string} Name.
	 */
	providerName() {
		return this.$root().data( 'provider-name' ) || 'UpdraftPlus';
	},

	/**
	 * Link to the backup plugin screen.
	 *
	 * @return {string} URL.
	 */
	providerUrl() {
		return this.$root().data( 'provider-url' ) || '';
	},

	/**
	 * Make the backup, showing its progress in $panel. On failure, ask the user to retry
	 * or to start without a backup (explicit click only).
	 *
	 * @param {jQuery} $panel  Container for the stage panel.
	 * @param {Object} request { import_type, options } of the import.
	 * @return {Promise<Object|null>} { provider, job_id }, { skipped: true } or null if cancelled.
	 */
	async run( $panel, request ) {
		this.cancelled = false;
		this.render( $panel );
		for (;;) {
			const outcome = await this.attempt( $panel, request );
			if ( this.cancelled ) {
				return null;
			}
			if ( outcome.ok ) {
				return {
					provider: outcome.provider,
					job_id: outcome.job_id,
				};
			}
			const choice = await this.askAfterFailure(
				$panel,
				outcome.message
			);
			if ( choice === 'skip' ) {
				return { skipped: true };
			}
			if ( choice === 'cancel' || this.cancelled ) {
				return null;
			}
			this.render( $panel );
		}
	},

	/**
	 * One backup attempt.
	 *
	 * @param {jQuery} $panel  Stage panel.
	 * @param {Object} request Import request.
	 * @return {Promise<Object>} { ok, provider, job_id } or { ok: false, message }.
	 */
	async attempt( $panel, request ) {
		const started = Date.now();
		let job;
		try {
			job = await Utils.ajax( 'rsl_ie_import_backup_start', {
				import_type: request.import_type,
				options: {
					auto_import_media: request.options?.auto_import_media
						? 1
						: 0,
					download_images: request.options?.download_images ? 1 : 0,
				},
				mapping: request.mapping || [],
			} );
		} catch ( error ) {
			return { ok: false, message: String( error ) };
		}
		this.current = { provider: job.provider, job_id: job.job_id };
		this.update( $panel, job, started );
		while ( ! this.cancelled ) {
			await new Promise( ( resolve ) => setTimeout( resolve, 2000 ) );
			if ( this.cancelled ) {
				break;
			}
			try {
				job = await Utils.ajax( 'rsl_ie_import_backup_status', {
					provider: this.current.provider,
					backup_job_id: this.current.job_id,
				} );
			} catch ( error ) {
				return { ok: false, message: String( error ) };
			}
			this.update( $panel, job, started );
			if ( job.status === 'completed' ) {
				return {
					ok: true,
					provider: job.provider,
					job_id: job.job_id,
				};
			}
			if ( [ 'failed', 'cancelled' ].includes( job.status ) ) {
				return { ok: false, message: job.message };
			}
		}
		return { ok: false, message: '' };
	},

	/**
	 * Stop the running backup (Cancel on the import screen).
	 *
	 * @return {Promise<void>}
	 */
	async cancel() {
		this.cancelled = true;
		const current = this.current;
		this.current = null;
		if ( this.resolveChoice ) {
			this.resolveChoice( 'cancel' );
		}
		if ( ! current ) {
			return;
		}
		try {
			await Utils.ajax( 'rsl_ie_import_backup_cancel', {
				provider: current.provider,
				backup_job_id: current.job_id,
			} );
		} catch ( error ) {
			// The backup plugin screen still shows the job; nothing was imported.
		}
	},

	/**
	 * Draw the progress panel.
	 *
	 * @param {jQuery} $panel Container.
	 */
	render( $panel ) {
		const title = sprintf(
			/* translators: %s: backup plugin name, e.g. UpdraftPlus. */
			__(
				'Creating a backup with %s before the import…',
				'import-export-by-rockstarlab'
			),
			this.providerName()
		);
		$panel
			.empty()
			.prop( 'hidden', false )
			.append(
				jQuery(
					'<div class="rsl-ie-backup-stage" role="status" aria-live="polite"></div>'
				).append(
					jQuery(
						'<h3 class="rsl-ie-backup-stage-title"></h3>'
					).text( title ),
					jQuery(
						'<div class="rsl-ie-progress-bar"><div class="rsl-ie-progress-bar-fill rsl-ie-backup-stage-fill" style="width:0%"></div></div>'
					),
					jQuery( '<p class="rsl-ie-backup-stage-text"></p>' ).text(
						__( 'Queued…', 'import-export-by-rockstarlab' )
					),
					jQuery( '<p class="description"></p>' ).text(
						__(
							'Nothing is imported until the backup has finished.',
							'import-export-by-rockstarlab'
						)
					)
				)
			);
	},

	/**
	 * Show the progress of an operation.
	 *
	 * @param {jQuery} $panel  Container.
	 * @param {Object} job     Operation.
	 * @param {number} started Start time (ms).
	 */
	update( $panel, job, started ) {
		const stages = {
			queued: __( 'Queued…', 'import-export-by-rockstarlab' ),
			starting: __( 'Starting…', 'import-export-by-rockstarlab' ),
			begun: __( 'Starting…', 'import-export-by-rockstarlab' ),
			completed: __( 'Backup finished.', 'import-export-by-rockstarlab' ),
		};
		let text = stages[ job.stage ];
		if ( job.stage === 'queued' && Date.now() - started > 20000 ) {
			text = __(
				'Waiting for WP-Cron to start the backup (a busy site can take several minutes)…',
				'import-export-by-rockstarlab'
			);
		}
		if ( ! text ) {
			text = String( job.stage || '' ).startsWith( 'db' )
				? __(
						'Backing up the database…',
						'import-export-by-rockstarlab'
				  )
				: __(
						'Backing up the uploads folder…',
						'import-export-by-rockstarlab'
				  );
		}
		const elapsed = Utils.formatDuration(
			Math.round( ( Date.now() - started ) / 1000 )
		);
		$panel
			.find( '.rsl-ie-backup-stage-fill' )
			.css( 'width', ( job.progress || 0 ) + '%' );
		$panel
			.find( '.rsl-ie-backup-stage-text' )
			.text( `${ text } ${ job.progress || 0 }% · ${ elapsed }` );
	},

	/**
	 * Show why the backup failed and wait for the user's choice.
	 *
	 * @param {jQuery} $panel  Container.
	 * @param {string} message Reason.
	 * @return {Promise<string>} 'retry', 'skip' or 'cancel'.
	 */
	askAfterFailure( $panel, message ) {
		const $box = jQuery(
			'<div class="rsl-ie-backup-stage rsl-ie-backup-stage-failed notice notice-error inline" role="alert"></div>'
		).append(
			jQuery( '<h3></h3>' ).text(
				__(
					'The backup failed, so the import has not started.',
					'import-export-by-rockstarlab'
				)
			),
			jQuery( '<p class="rsl-ie-backup-stage-reason"></p>' ).text(
				message || __( 'Unknown error', 'import-export-by-rockstarlab' )
			),
			jQuery( '<p class="rsl-ie-backup-stage-actions"></p>' ).append(
				jQuery(
					'<button type="button" class="button button-primary rsl-ie-backup-retry"></button>'
				).text( __( 'Retry backup', 'import-export-by-rockstarlab' ) ),
				' ',
				jQuery(
					'<button type="button" class="button rsl-ie-backup-skip"></button>'
				).text(
					__(
						'Start import without backup',
						'import-export-by-rockstarlab'
					)
				),
				' ',
				jQuery(
					'<button type="button" class="button-link rsl-ie-backup-back"></button>'
				).text(
					__( 'Back to settings', 'import-export-by-rockstarlab' )
				)
			)
		);
		if ( this.providerUrl() ) {
			$box.append(
				jQuery( '<p></p>' ).append(
					jQuery( '<a target="_blank" rel="noopener"></a>' )
						.attr( 'href', this.providerUrl() )
						.text(
							sprintf(
								/* translators: %s: backup plugin name. */
								__( 'Open %s', 'import-export-by-rockstarlab' ),
								this.providerName()
							)
						)
				)
			);
		}
		$panel.empty().prop( 'hidden', false ).append( $box );
		this.current = null;
		return new Promise( ( resolve ) => {
			this.resolveChoice = ( choice ) => {
				this.resolveChoice = null;
				resolve( choice );
			};
			$box.find( '.rsl-ie-backup-retry' ).on( 'click', () =>
				this.resolveChoice( 'retry' )
			);
			$box.find( '.rsl-ie-backup-skip' ).on( 'click', () =>
				this.resolveChoice( 'skip' )
			);
			$box.find( '.rsl-ie-backup-back' ).on( 'click', () =>
				this.resolveChoice( 'cancel' )
			);
		} );
	},

	/**
	 * Line for the import result: which backup was made, with a link to the backup plugin.
	 *
	 * @param {jQuery} $target Container.
	 * @param {Object} backup  Claimed backup from the import start response.
	 */
	renderResult( $target, backup ) {
		$target.find( '.rsl-ie-backup-result' ).remove();
		if ( ! backup ) {
			return;
		}
		const $line = jQuery( '<p class="rsl-ie-backup-result"></p>' ).text(
			sprintf(
				/* translators: 1: backup plugin name, 2: backup set ID. */
				__(
					'Backup made before this import with %1$s (backup set %2$s). To restore it, use %1$s.',
					'import-export-by-rockstarlab'
				),
				this.providerName(),
				backup.backup_id
			) + ' '
		);
		if ( backup.url ) {
			$line.append(
				jQuery( '<a target="_blank" rel="noopener"></a>' )
					.attr( 'href', backup.url )
					.text(
						sprintf(
							/* translators: %s: backup plugin name. */
							__( 'Open %s', 'import-export-by-rockstarlab' ),
							this.providerName()
						)
					)
			);
		}
		$target.append( $line );
	},
};

export default PreImportBackup;
