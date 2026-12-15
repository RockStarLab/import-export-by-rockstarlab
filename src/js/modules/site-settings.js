import { __, sprintf } from '@wordpress/i18n';
import PreImportBackup from './PreImportBackup';

/**
 * Import → Site settings: check a site settings file, dry run, import (T-066).
 *
 * Server: Site_Settings_Controller (AJAX site_settings_inspect, site_settings_apply).
 * The file is sent again with each request; nothing is stored on the server.
 */
const SiteSettingsModule = {
	init() {
		this.$root = jQuery( '#rsl-ie-site-settings-import' );
		if ( ! this.$root.length ) {
			return;
		}
		this.maxBytes = parseInt( this.$root.data( 'max-bytes' ), 10 ) || 0;
		this.$file = this.$root.find( '#rsl-ie-site-settings-file' );
		this.$message = this.$root.find( '.rsl-ie-site-settings-message' );
		this.$preview = this.$root.find( '.rsl-ie-site-settings-preview' );
		this.$result = this.$root.find( '.rsl-ie-site-settings-result' );

		this.$root.on( 'click', '#rsl-ie-site-settings-check', () =>
			this.check()
		);
		this.$root.on( 'click', '#rsl-ie-site-settings-dry-run', () =>
			this.run( true )
		);
		this.$root.on( 'click', '#rsl-ie-site-settings-apply', () =>
			this.run( false )
		);
		this.$file.on( 'change', () => {
			this.$preview.prop( 'hidden', true );
			this.$result.prop( 'hidden', true ).empty();
			this.$message.empty();
		} );
	},

	/**
	 * Chosen file.
	 *
	 * @return {File|null} File.
	 */
	file() {
		const input = this.$file.get( 0 );
		return input && input.files && input.files[ 0 ]
			? input.files[ 0 ]
			: null;
	},

	/**
	 * Show a notice above the preview.
	 *
	 * @param {string} type    error|warning|success|info.
	 * @param {string} message Text.
	 */
	notice( type, message ) {
		this.$message.empty().append(
			jQuery( '<div class="notice inline"></div>' )
				.addClass( 'notice-' + type )
				.append( jQuery( '<p></p>' ).text( message ) )
		);
	},

	/**
	 * Busy state of the buttons.
	 *
	 * @param {boolean} busy Busy.
	 */
	busy( busy ) {
		this.$root
			.find( 'button' )
			.not(
				'.rsl-ie-backup-retry, .rsl-ie-backup-skip, .rsl-ie-backup-back'
			)
			.prop( 'disabled', busy );
		this.$root.find( '.spinner' ).toggleClass( 'is-active', busy );
	},

	/**
	 * Send the file to an AJAX action.
	 *
	 * @param {string} action AJAX action.
	 * @param {Object} extra  Extra fields (arrays are sent as name[]).
	 * @return {Promise<Object>} Response data.
	 */
	send( action, extra = {} ) {
		const data = new FormData();
		data.append( 'action', action );
		data.append( 'settings_file', this.file() );
		Object.keys( extra ).forEach( ( key ) => {
			const value = extra[ key ];
			if ( Array.isArray( value ) ) {
				value.forEach( ( item ) => data.append( key + '[]', item ) );
			} else {
				data.append( key, value );
			}
		} );
		return new Promise( ( resolve, reject ) => {
			jQuery
				.ajax( {
					url: window.rslIeData.ajaxUrl,
					type: 'POST',
					data,
					processData: false,
					contentType: false,
					dataType: 'json',
				} )
				.done( ( response ) => {
					if ( response && response.success ) {
						resolve( response.data || {} );
					} else {
						reject(
							( response && response.message ) ||
								__(
									'Request failed',
									'import-export-by-rockstarlab'
								)
						);
					}
				} )
				.fail( ( xhr ) => {
					const body = xhr && xhr.responseJSON;
					reject(
						( body && ( body.message || body.data?.message ) ) ||
							( xhr && xhr.status === 413
								? __(
										'The file is too large for this server.',
										'import-export-by-rockstarlab'
								  )
								: __(
										'Request failed',
										'import-export-by-rockstarlab'
								  ) )
					);
				} );
		} );
	},

	/**
	 * Check the file and show what it holds.
	 */
	async check() {
		const file = this.file();
		this.$preview.prop( 'hidden', true );
		this.$result.prop( 'hidden', true ).empty();
		if ( ! file ) {
			this.notice(
				'error',
				__(
					'Choose a site settings file first.',
					'import-export-by-rockstarlab'
				)
			);
			return;
		}
		if ( this.maxBytes && file.size > this.maxBytes ) {
			this.notice(
				'error',
				__(
					'The file is too large. A site settings file is at most 5 MB (JSON) or 30 MB (ZIP with images). Nothing was changed.',
					'import-export-by-rockstarlab'
				)
			);
			return;
		}
		this.busy( true );
		try {
			const data = await this.send( 'rsl_ie_site_settings_inspect' );
			this.$message.empty();
			this.showPreview( data );
		} catch ( message ) {
			this.notice( 'error', String( message ) );
		} finally {
			this.busy( false );
		}
	},

	/**
	 * Draw the sections of the file.
	 *
	 * @param {Object} data Inspect result.
	 */
	showPreview( data ) {
		const $body = this.$preview.find( '.rsl-ie-site-settings-table tbody' );
		$body.empty();
		( data.sections || [] ).forEach( ( section ) => {
			$body.append(
				jQuery( '<tr></tr>' ).append(
					jQuery(
						'<th scope="row" class="check-column"></th>'
					).append(
						jQuery(
							'<input type="checkbox" class="rsl-ie-site-settings-section" checked>'
						)
							.val( section.key )
							.attr( 'aria-label', section.label )
					),
					jQuery( '<td></td>' ).append(
						jQuery( '<strong></strong>' ).text( section.label )
					),
					jQuery( '<td></td>' ).text( section.summary ),
					jQuery( '<td></td>' ).text( section.current )
				)
			);
		} );
		const source = data.source || {};
		this.$preview.find( '.rsl-ie-site-settings-source' ).text(
			sprintf(
				/* translators: 1: site address, 2: theme name, 3: date, 4: number of images. */
				__(
					'From %1$s (theme %2$s), made %3$s. Images in the file: %4$d.',
					'import-export-by-rockstarlab'
				),
				source.home_url || '?',
				source.theme_name || source.theme || '?',
				data.created_at || '?',
				data.images || 0
			)
		);
		const theme = data.theme || {};
		const $theme = this.$preview.find( '.rsl-ie-site-settings-theme' );
		$theme.empty().prop( 'hidden', !! theme.match );
		if ( ! theme.match ) {
			$theme.append(
				jQuery( '<p></p>' ).append(
					jQuery( '<strong></strong>' ).text(
						sprintf(
							/* translators: 1: theme of the file, 2: active theme. */
							__(
								'The file is from the theme %1$s, the active theme here is %2$s.',
								'import-export-by-rockstarlab'
							),
							theme.file_name || theme.file,
							theme.active_name || theme.active
						)
					)
				),
				jQuery( '<p></p>' ).text(
					__(
						'Customizer settings, Additional CSS and menu locations belong to one theme. What should happen with them?',
						'import-export-by-rockstarlab'
					)
				),
				jQuery( '<p></p>' ).append(
					jQuery( '<label></label>' ).append(
						jQuery(
							'<input type="radio" name="rsl_ie_ss_theme_mods" value="skip" checked>'
						),
						' ',
						__(
							'Skip these sections',
							'import-export-by-rockstarlab'
						)
					),
					jQuery( '<br>' ),
					jQuery( '<label></label>' ).append(
						jQuery(
							'<input type="radio" name="rsl_ie_ss_theme_mods" value="store">'
						),
						' ',
						sprintf(
							/* translators: %s: theme name. */
							__(
								'Save them for the theme %s (they apply when that theme is activated)',
								'import-export-by-rockstarlab'
							),
							theme.file_name || theme.file
						)
					)
				)
			);
		}
		const unknown = data.unknown || [];
		const $unknown = this.$preview.find( '.rsl-ie-site-settings-unknown' );
		$unknown.empty().prop( 'hidden', ! unknown.length );
		if ( unknown.length ) {
			$unknown.append(
				jQuery( '<p></p>' ).text(
					sprintf(
						/* translators: 1: number, 2: list of names. */
						__(
							'The file has %1$d settings that are not part of these sections; they will be skipped: %2$s',
							'import-export-by-rockstarlab'
						),
						unknown.length,
						unknown.slice( 0, 20 ).join( ', ' )
					)
				)
			);
		}
		this.$preview.prop( 'hidden', false );
	},

	/**
	 * Request fields from the screen.
	 *
	 * @return {Object} Fields.
	 */
	choices() {
		return {
			sections: this.$preview
				.find( '.rsl-ie-site-settings-section:checked' )
				.map( ( i, el ) => el.value )
				.get(),
			theme_mods:
				this.$preview
					.find( 'input[name="rsl_ie_ss_theme_mods"]:checked' )
					.val() || 'skip',
		};
	},

	/**
	 * Dry run or import.
	 *
	 * @param {boolean} dry Dry run.
	 */
	async run( dry ) {
		const choices = this.choices();
		if ( ! choices.sections.length ) {
			this.notice(
				'error',
				__(
					'Choose at least one section.',
					'import-export-by-rockstarlab'
				)
			);
			return;
		}
		if (
			! dry &&
			// eslint-disable-next-line no-alert
			! window.confirm(
				__(
					'Import the chosen sections? Each of them replaces the same section on this site.',
					'import-export-by-rockstarlab'
				)
			)
		) {
			return;
		}
		this.busy( true );
		this.$message.empty();
		this.$result.prop( 'hidden', true ).empty();
		try {
			const extra = { ...choices, dry_run: dry ? '1' : '' };
			if ( ! dry ) {
				extra.backup_before_import = PreImportBackup.preferenceValue();
				if ( PreImportBackup.isChecked() ) {
					const backup = await PreImportBackup.run(
						this.$root.find( '.rsl-ie-pre-import-backup-stage' ),
						{ import_type: 'site_settings', options: {} }
					);
					this.$root
						.find( '.rsl-ie-pre-import-backup-stage' )
						.prop( 'hidden', true )
						.empty();
					if ( ! backup ) {
						return;
					}
					if ( ! backup.skipped ) {
						extra.backup_provider = backup.provider;
						extra.backup_job_id = backup.job_id;
					}
				}
			}
			const data = await this.send( 'rsl_ie_site_settings_apply', extra );
			this.showResult( data );
		} catch ( message ) {
			this.notice( 'error', String( message ) );
		} finally {
			this.busy( false );
		}
	},

	/**
	 * Draw the result (or the dry run): before → after by section.
	 *
	 * @param {Object} data Apply result.
	 */
	showResult( data ) {
		const statuses = {
			planned: __( 'Will be replaced', 'import-export-by-rockstarlab' ),
			applied: __( 'Imported', 'import-export-by-rockstarlab' ),
			skipped: __( 'Skipped', 'import-export-by-rockstarlab' ),
			failed: __( 'Not imported', 'import-export-by-rockstarlab' ),
		};
		const $out = this.$result.empty();
		$out.append(
			jQuery( '<h3></h3>' ).text(
				data.dry_run
					? __(
							'Dry run: nothing was changed',
							'import-export-by-rockstarlab'
					  )
					: __(
							'Site settings imported',
							'import-export-by-rockstarlab'
					  )
			)
		);
		const $table = jQuery(
			'<table class="widefat striped rsl-ie-site-settings-changes"></table>'
		).append(
			jQuery( '<thead></thead>' ).append(
				jQuery( '<tr></tr>' ).append(
					jQuery( '<th></th>' ).text(
						__( 'Section', 'import-export-by-rockstarlab' )
					),
					jQuery( '<th></th>' ).text(
						__( 'Setting', 'import-export-by-rockstarlab' )
					),
					jQuery( '<th></th>' ).text(
						data.dry_run
							? __( 'Now', 'import-export-by-rockstarlab' )
							: __( 'Before', 'import-export-by-rockstarlab' )
					),
					jQuery( '<th></th>' ).text(
						__( 'After import', 'import-export-by-rockstarlab' )
					)
				)
			)
		);
		const $body = jQuery( '<tbody></tbody>' ).appendTo( $table );
		( data.sections || [] ).forEach( ( section ) => {
			const changes = section.changes || [];
			const status = statuses[ section.status ] || section.status;
			if ( ! changes.length ) {
				$body.append(
					jQuery( '<tr></tr>' ).append(
						jQuery( '<td></td>' ).append(
							jQuery( '<strong></strong>' ).text( section.label ),
							jQuery( '<br>' ),
							jQuery( '<span class="description"></span>' ).text(
								status
							)
						),
						jQuery( '<td colspan="3"></td>' ).text( '—' )
					)
				);
			}
			changes.forEach( ( change, index ) => {
				const $row = jQuery( '<tr></tr>' );
				$row.append(
					index === 0
						? jQuery( '<td></td>' )
								.attr( 'rowspan', changes.length )
								.append(
									jQuery( '<strong></strong>' ).text(
										section.label
									),
									jQuery( '<br>' ),
									jQuery(
										'<span class="description"></span>'
									).text( status )
								)
						: null,
					jQuery( '<td></td>' ).text( change.label ),
					jQuery( '<td></td>' ).text( change.before ),
					jQuery( '<td></td>' ).text( change.after )
				);
				$body.append( $row );
			} );
			( section.warnings || [] ).forEach( ( warning ) => {
				$body.append(
					jQuery(
						'<tr class="rsl-ie-site-settings-warning"></tr>'
					).append(
						jQuery( '<td colspan="4"></td>' ).append(
							jQuery(
								'<span class="dashicons dashicons-warning" aria-hidden="true"></span>'
							),
							' ',
							jQuery( '<span></span>' ).text(
								section.label + ': ' + warning
							)
						)
					)
				);
			} );
		} );
		$out.append( $table );
		const media = data.media || {};
		if ( media.added || media.reused || media.failed ) {
			$out.append(
				jQuery( '<p></p>' ).text(
					sprintf(
						/* translators: 1: images added, 2: images already on the site, 3: images that failed. */
						data.dry_run
							? __(
									'Images: %1$d will be added to the Media Library, %2$d are already here, %3$d cannot be added.',
									'import-export-by-rockstarlab'
							  )
							: __(
									'Images: %1$d added to the Media Library, %2$d already here, %3$d not added.',
									'import-export-by-rockstarlab'
							  ),
						media.added || 0,
						media.reused || 0,
						media.failed || 0
					)
				)
			);
		}
		( data.warnings || [] ).forEach( ( warning ) => {
			$out.append(
				jQuery(
					'<div class="notice notice-warning inline"></div>'
				).append( jQuery( '<p></p>' ).text( warning ) )
			);
		} );
		if ( data.backup ) {
			PreImportBackup.renderResult( $out, data.backup );
		}
		$out.prop( 'hidden', false );
	},
};

export default SiteSettingsModule;
