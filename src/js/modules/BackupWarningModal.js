import { __, sprintf } from '@wordpress/i18n';
import PreImportBackup from './PreImportBackup';
/**
 * Backup Warning Modal
 *
 * Asks for a backup before an import or a Content Updater / table editor run (PRO uses this
 * module too). Continue needs the "I have a fresh backup" checkbox. Without a backup plugin it
 * recommends UpdraftPlus; with one it points to the "Back up the site" checkbox instead.
 */

const BackupWarningModal = {
	/**
	 * Show backup warning modal
	 *
	 * @param {Function} onConfirm Callback when user confirms
	 * @param {Function} onCancel  Callback when user cancels
	 * @param {Object}   options   providerHint: false when the caller already offered the backup checkbox.
	 */
	show( onConfirm, onCancel, { providerHint = true } = {} ) {
		// Check if user has disabled the warning
		if ( this.isWarningDisabled() ) {
			if ( typeof onConfirm === 'function' ) {
				onConfirm();
			}
			return;
		}

		// Already open (a second click or Enter on the start button): keep the one window.
		if ( jQuery( '.rsl-ie-backup-warning-overlay' ).length ) {
			return;
		}

		// Create modal HTML
		const modalHtml = this.getModalHtml( providerHint );

		// Add to DOM
		jQuery( 'body' ).append( modalHtml );

		// Get modal elements
		const $overlay = jQuery( '.rsl-ie-backup-warning-overlay' );
		const $modal = jQuery( '.rsl-ie-backup-warning-modal' );
		const $confirmBtn = $modal.find( '.rsl-ie-backup-confirm' );
		const $cancelBtn = $modal.find( '.rsl-ie-backup-cancel' );
		const $dontShowCheckbox = $modal.find( '#rsl-ie-backup-dont-show' );
		const $backupCheckbox = $modal.find( '#rsl-ie-backup-created' );

		$backupCheckbox.on( 'change', () =>
			$confirmBtn.prop( 'disabled', ! $backupCheckbox.is( ':checked' ) )
		);
		// Focus inside the window, so Enter no longer reaches the button behind it.
		$backupCheckbox.trigger( 'focus' );

		// Handle confirm
		$confirmBtn.on( 'click', () => {
			// Save "don't show again" preference
			if ( $dontShowCheckbox.is( ':checked' ) ) {
				this.disableWarning();
			}

			// Close modal
			this.close();

			// Call confirm callback
			if ( typeof onConfirm === 'function' ) {
				onConfirm();
			}
		} );

		// Handle cancel
		$cancelBtn.on( 'click', () => {
			this.close();

			if ( typeof onCancel === 'function' ) {
				onCancel();
			}
		} );

		// Handle overlay click (close)
		$overlay.on( 'click', ( e ) => {
			if ( e.target === $overlay[ 0 ] ) {
				this.close();

				if ( typeof onCancel === 'function' ) {
					onCancel();
				}
			}
		} );

		// Handle ESC key
		jQuery( document ).on( 'keydown.rsl-ie-backup-modal', ( e ) => {
			if ( e.key === 'Escape' ) {
				this.close();

				if ( typeof onCancel === 'function' ) {
					onCancel();
				}
			}
		} );

		// Prevent body scroll
		jQuery( 'body' ).css( 'overflow', 'hidden' );
	},

	/**
	 * Close modal
	 */
	close() {
		jQuery( '.rsl-ie-backup-warning-overlay' ).fadeOut( 200, function () {
			jQuery( this ).remove();
		} );
		jQuery( 'body' ).css( 'overflow', '' );
		jQuery( document ).off( 'keydown.rsl-ie-backup-modal' );
	},

	/**
	 * Check if warning is disabled
	 *
	 * @return {boolean}
	 */
	isWarningDisabled() {
		return (
			localStorage.getItem( 'rsl_ie_backup_warning_disabled' ) === 'true'
		);
	},

	/**
	 * Disable warning (don't show again)
	 */
	disableWarning() {
		localStorage.setItem( 'rsl_ie_backup_warning_disabled', 'true' );
	},

	/**
	 * Enable warning (reset)
	 */
	enableWarning() {
		localStorage.removeItem( 'rsl_ie_backup_warning_disabled' );
	},

	/**
	 * Get modal HTML
	 *
	 * @return {string}
	 */
	getModalHtml( providerHint = true ) {
		return `
			<div class="rsl-ie-backup-warning-overlay">
				<div class="rsl-ie-backup-warning-modal" role="dialog" aria-modal="true" aria-labelledby="rsl-ie-backup-warning-title">
					<div class="rsl-ie-backup-warning-header">
						<div class="rsl-ie-warning-icon"><span class="dashicons dashicons-backup" aria-hidden="true"></span></div>
						<h2 id="rsl-ie-backup-warning-title">${ __(
							'Make a backup first',
							'import-export-by-rockstarlab'
						) }</h2>
						<p>${ __(
							'This changes content that is already on the site: it can overwrite posts, pages and their fields, and this cannot always be undone. With a fresh backup you can always go back.',
							'import-export-by-rockstarlab'
						) }</p>
					</div>

					<div class="rsl-ie-backup-warning-body">
						<div class="rsl-ie-backup-checkbox rsl-ie-checkbox-required">
							<input type="checkbox" id="rsl-ie-backup-created">
							<label for="rsl-ie-backup-created">${ __(
								'I have a fresh backup',
								'import-export-by-rockstarlab'
							) }</label>
						</div>
						${ this.getBackupOptionHtml( providerHint ) }
						<div class="rsl-ie-backup-checkbox">
							<input type="checkbox" id="rsl-ie-backup-dont-show">
							<label for="rsl-ie-backup-dont-show">${ __(
								"Don't show this again",
								'import-export-by-rockstarlab'
							) }</label>
						</div>
					</div>

					<div class="rsl-ie-backup-warning-footer">
						<button type="button" class="rsl-ie-button rsl-ie-button-secondary rsl-ie-backup-cancel">
							${ __( 'Cancel', 'import-export-by-rockstarlab' ) }
						</button>
						<button type="button" class="rsl-ie-button rsl-ie-button-primary rsl-ie-backup-confirm" disabled>
							${ __( 'Continue', 'import-export-by-rockstarlab' ) }
						</button>
					</div>
				</div>
			</div>
		`;
	},

	/**
	 * UpdraftPlus card: what to do with it when it is active, a recommendation otherwise.
	 *
	 * @param {boolean} providerHint Point to the backup checkbox when a backup plugin is active.
	 * @return {string} HTML.
	 */
	getBackupOptionHtml( providerHint ) {
		if ( PreImportBackup.$root().data( 'provider' ) ) {
			if ( ! providerHint ) {
				return '';
			}
			return `<div class="rsl-ie-backup-option">
				<p>${ sprintf(
					/* translators: %s: backup plugin name, e.g. UpdraftPlus. */
					__(
						'%s is active. Tick "Back up the site before import" and the plugin will make a backup right before it starts.',
						'import-export-by-rockstarlab'
					),
					PreImportBackup.providerName()
				) }</p>
			</div>`;
		}
		return `<div class="rsl-ie-backup-option">
			<h4>
				<span>UpdraftPlus</span>
				<span class="rsl-ie-badge rsl-ie-badge-free">${ __(
					'Free',
					'import-export-by-rockstarlab'
				) }</span>
			</h4>
			<p>${ __(
				'We highly recommend UpdraftPlus for backups. Once it is active, our plugin can make a backup for you right before the import.',
				'import-export-by-rockstarlab'
			) }</p>
			<a href="https://teamupdraft.com/ref/3832/" target="_blank" rel="sponsored noopener" class="rsl-ie-backup-link">${ __(
				'Get UpdraftPlus',
				'import-export-by-rockstarlab'
			) }</a>
			<span class="rsl-ie-backup-link-note">${ __(
				'(affiliate link)',
				'import-export-by-rockstarlab'
			) }</span>
		</div>
		<p class="rsl-ie-backup-hosting-note">${ __(
			'A backup made by your hosting provider works too.',
			'import-export-by-rockstarlab'
		) }</p>`;
	},
};

export default BackupWarningModal;
