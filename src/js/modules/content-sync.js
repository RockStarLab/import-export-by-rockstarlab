import { __, sprintf } from '@wordpress/i18n';
/**
 * Content Sync Module
 *
 * Handles content synchronization between sites
 */

const ContentSyncModule = {
	/**
	 * Initialize module
	 */
	init() {
		if ( ! jQuery( '#rsl-ie-content-sync' ).length ) {
			return;
		}

		this.bindEvents();
		this.loadSites();
		this.loadMySiteInfo();
	},

	/**
	 * Bind event handlers
	 */
	bindEvents() {
		const $ = jQuery;

		// Add site button
		$( '#rsl-ie-add-site-btn' ).on( 'click', () =>
			this.showAddSiteModal()
		);

		// Save site button
		$( '#rsl-ie-save-site-btn' ).on( 'click', () => this.saveSite() );

		// Modal close buttons
		$( '.rsl-ie-modal-close' ).on( 'click', function () {
			$( this ).closest( '.rsl-ie-modal' ).hide();
		} );

		// Close modal on outside click
		$( '.rsl-ie-modal' ).on( 'click', function ( e ) {
			if ( $( e.target ).hasClass( 'rsl-ie-modal' ) ) {
				$( this ).hide();
			}
		} );

		// Close the open connection modal on Escape, like the other plugin dialogs.
		$( document ).on( 'keydown.rslIeSiteModal', ( e ) => {
			if ( 'Escape' === e.key ) {
				$( '#rsl-ie-site-modal:visible' ).hide();
			}
		} );

		// Toggle my site info
		$( '#rsl-ie-toggle-my-site' ).on( 'click', () =>
			this.toggleMySiteInfo()
		);

		// Copy my API key
		$( '#rsl-ie-copy-my-key' ).on( 'click', () => this.copyMyApiKey() );

		// Regenerate my API key
		$( '#rsl-ie-regenerate-my-key' ).on( 'click', () =>
			this.regenerateMyApiKey()
		);

		// Delegated events for dynamic content
		$( document ).on( 'click', '.rsl-ie-edit-site', ( e ) => {
			const siteId = $( e.currentTarget ).data( 'site-id' );
			this.showEditSiteModal( siteId );
		} );

		$( document ).on( 'click', '.rsl-ie-delete-site', ( e ) => {
			const siteId = $( e.currentTarget ).data( 'site-id' );
			this.deleteSite( siteId );
		} );

		$( document ).on( 'click', '.rsl-ie-test-connection', ( e ) => {
			const siteId = $( e.currentTarget ).data( 'site-id' );
			this.testConnection( siteId );
		} );

		$( document ).on( 'click', '.rsl-ie-regenerate-key', ( e ) => {
			const siteId = $( e.currentTarget ).data( 'site-id' );
			this.regenerateKey( siteId );
		} );

		// Site settings push/pull (T-067).
		$( document ).on( 'click', '.rsl-ie-site-settings-sync', ( e ) => {
			this.openSiteSettingsSync( $( e.currentTarget ).data( 'site-id' ) );
		} );
		$( '#rsl-ie-ss-sync-preview-btn' ).on( 'click', () =>
			this.siteSettingsRequest( true )
		);
		$( '#rsl-ie-ss-sync-run-btn' ).on( 'click', () =>
			this.siteSettingsRequest( false )
		);
		$( '#rsl-ie-site-settings-sync-modal' ).on(
			'change',
			'input[name="rsl_ie_ss_direction"], input[name="rsl_ie_ss_sections[]"]',
			() => this.resetSiteSettingsPreview()
		);
		$( document ).on( 'keydown.rslIeSiteSettingsModal', ( e ) => {
			if ( 'Escape' === e.key ) {
				$( '#rsl-ie-site-settings-sync-modal:visible' ).hide();
			}
		} );
	},

	/**
	 * Open the site settings push/pull dialog of a connection.
	 *
	 * @param {number} siteId Connection ID.
	 */
	openSiteSettingsSync( siteId ) {
		const $ = jQuery;
		const site = ( this.sites && this.sites[ siteId ] ) || {};
		this.ssSiteId = siteId;
		const $modal = $( '#rsl-ie-site-settings-sync-modal' );
		$modal.find( '.rsl-ie-ss-sync-site' ).text( site.name || '' );
		this.resetSiteSettingsPreview();
		$modal.show();
		$modal
			.find( 'input[name="rsl_ie_ss_direction"]:checked' )
			.trigger( 'focus' );
	},

	/**
	 * Hide the preview: a new choice needs a new preview before replacing.
	 */
	resetSiteSettingsPreview() {
		const $ = jQuery;
		const $modal = $( '#rsl-ie-site-settings-sync-modal' );
		$modal.find( '.rsl-ie-ss-sync-preview' ).hide().empty();
		$modal.find( '.rsl-ie-ss-sync-notice' ).hide().empty();
		$( '#rsl-ie-ss-sync-run-btn' )
			.prop( 'disabled', true )
			.text( __( 'Replace settings', 'import-export-by-rockstarlab' ) );
	},

	/**
	 * Preview or run the site settings push/pull.
	 *
	 * @param {boolean} dry Preview only.
	 */
	siteSettingsRequest( dry ) {
		const $ = jQuery;
		const $modal = $( '#rsl-ie-site-settings-sync-modal' );
		const direction = $modal
			.find( 'input[name="rsl_ie_ss_direction"]:checked' )
			.val();
		const sections = $modal
			.find( 'input[name="rsl_ie_ss_sections[]"]:checked' )
			.map( ( i, el ) => el.value )
			.get();
		const $notice = $modal.find( '.rsl-ie-ss-sync-notice' );
		if ( ! sections.length ) {
			$notice
				.html(
					`<div class="notice notice-error inline"><p>${ this.escapeHtml(
						__(
							'Choose at least one section.',
							'import-export-by-rockstarlab'
						)
					) }</p></div>`
				)
				.show();
			return;
		}
		const overwrite = $modal
			.find( '.rsl-ie-ss-overwrite' )
			.is( ':checked' );
		if ( ! dry ) {
			const target = this.ssPreview ? this.ssPreview.target : '';
			if (
				! window.confirm(
					sprintf(
						__(
							'Replace the sections shown in the preview on %s? This cannot be undone.',
							'import-export-by-rockstarlab'
						),
						target
					)
				)
			) {
				return;
			}
		}
		const $buttons = $(
			'#rsl-ie-ss-sync-preview-btn, #rsl-ie-ss-sync-run-btn'
		).prop( 'disabled', true );
		$notice
			.html(
				`<p><span class="spinner is-active" style="float:none;margin:0 6px 0 0"></span>${ this.escapeHtml(
					dry
						? __(
								'Checking the settings on both sites…',
								'import-export-by-rockstarlab'
						  )
						: __(
								'Replacing the settings…',
								'import-export-by-rockstarlab'
						  )
				) }</p>`
			)
			.show();
		$.ajax( {
			url: ajaxurl,
			type: 'POST',
			data: {
				action: dry
					? 'rsl_ie_content_sync_site_settings_preview'
					: 'rsl_ie_content_sync_site_settings_run',
				nonce: rslIeContentSync.nonce,
				site_id: this.ssSiteId,
				direction,
				sections,
				overwrite_changed: overwrite ? 1 : 0,
			},
			success: ( response ) => {
				if ( ! response || ! response.success ) {
					this.siteSettingsError( response && response.message );
					$( '#rsl-ie-ss-sync-preview-btn' ).prop(
						'disabled',
						false
					);
					return;
				}
				$notice.hide().empty();
				$( '#rsl-ie-ss-sync-preview-btn' ).prop( 'disabled', false );
				if ( dry ) {
					this.ssPreview = response.data;
					this.renderSiteSettingsResult( response.data, true );
					const hasWork = ( response.data.plan.sections || [] )
						.length;
					$( '#rsl-ie-ss-sync-run-btn' )
						.prop( 'disabled', ! hasWork )
						.text(
							'push' === response.data.direction
								? sprintf(
										__(
											'Push to %s',
											'import-export-by-rockstarlab'
										),
										response.data.site.name
								  )
								: sprintf(
										__(
											'Pull from %s',
											'import-export-by-rockstarlab'
										),
										response.data.site.name
								  )
						);
				} else {
					this.renderSiteSettingsResult( response.data, false );
					this.loadSites();
				}
			},
			error: ( xhr ) => {
				const json = xhr.responseJSON || {};
				this.siteSettingsError(
					json.message || ( json.data && json.data.message )
				);
				$buttons.prop( 'disabled', false );
				$( '#rsl-ie-ss-sync-run-btn' ).prop( 'disabled', true );
			},
		} );
	},

	/**
	 * Show an error in the dialog.
	 *
	 * @param {string} message Message.
	 */
	siteSettingsError( message ) {
		jQuery( '#rsl-ie-site-settings-sync-modal .rsl-ie-ss-sync-notice' )
			.html(
				`<div class="notice notice-error inline"><p>${ this.escapeHtml(
					message ||
						__(
							'The site settings could not be synced.',
							'import-export-by-rockstarlab'
						)
				) }</p></div>`
			)
			.show();
	},

	/**
	 * Preview table or result of a site settings push/pull.
	 *
	 * @param {Object}  data Result.
	 * @param {boolean} dry  Preview.
	 */
	renderSiteSettingsResult( data, dry ) {
		const esc = ( t ) => this.escapeHtml( String( t ?? '' ) );
		const plan = data.plan || {};
		const fileSections = {};
		( ( data.file && data.file.sections ) || [] ).forEach( ( s ) => {
			fileSections[ s.key ] = s;
		} );
		const statusText = {
			planned: __( 'Will be replaced', 'import-export-by-rockstarlab' ),
			applied: __( 'Replaced', 'import-export-by-rockstarlab' ),
			skipped: __( 'Skipped', 'import-export-by-rockstarlab' ),
			failed: __( 'Failed', 'import-export-by-rockstarlab' ),
		};
		const held = {};
		( data.conflicts || [] ).forEach( ( c ) => {
			if ( c && c.key && ! c.overwritten ) {
				held[ c.key ] = true;
			}
		} );
		const rows = ( plan.sections || [] )
			.map( ( section ) => {
				const info = fileSections[ section.key ] || {};
				const status =
					dry && 'planned' === section.status && held[ section.key ]
						? __(
								'Will be skipped: changed there after the last sync (tick "Replace these sections anyway" to replace it)',
								'import-export-by-rockstarlab'
						  )
						: statusText[ section.status ] || section.status;
				const changes = section.changes || [];
				const shown = changes
					.slice( 0, 8 )
					.map(
						( c ) =>
							`<li>${ esc( c.label ) }: ${ esc(
								c.before
							) } → ${ esc( c.after ) }</li>`
					)
					.join( '' );
				const more =
					changes.length > 8
						? `<li>${ esc(
								sprintf(
									__(
										'and %d more',
										'import-export-by-rockstarlab'
									),
									changes.length - 8
								)
						  ) }</li>`
						: '';
				const warnings = ( section.warnings || [] )
					.map(
						( w ) =>
							`<p class="rsl-ie-ss-warning">${ esc( w ) }</p>`
					)
					.join( '' );
				return `<tr>
					<td><strong>${ esc( section.label ) }</strong>${
						dry && info.summary
							? `<br><span class="description">${ esc(
									info.summary
							  ) }</span>`
							: ''
					}</td>
					${ dry ? `<td>${ esc( info.current || '' ) }</td>` : '' }
					<td>${ esc( status ) }${
						changes.length
							? `<ul class="rsl-ie-ss-changes">${ shown }${ more }</ul>`
							: `<br><span class="description">${ esc(
									__(
										'No differences.',
										'import-export-by-rockstarlab'
									)
							  ) }</span>`
					}${ warnings }</td>
				</tr>`;
			} )
			.join( '' );
		const skipped = ( data.skipped || [] )
			.map(
				( s ) =>
					`<li><strong>${ esc( s.label ) }</strong>: ${ esc(
						s.reason
					) }</li>`
			)
			.join( '' );
		const conflicts = data.conflicts || [];
		const conflictList = conflicts
			.map(
				( c ) =>
					`<li><strong>${ esc( c.label ) }</strong>: ${ esc(
						c.message
					) }${
						! dry
							? ' ' +
							  esc(
									c.overwritten
										? __(
												'Replaced anyway.',
												'import-export-by-rockstarlab'
										  )
										: __(
												'Not replaced.',
												'import-export-by-rockstarlab'
										  )
							  )
							: ''
					}</li>`
			)
			.join( '' );
		const warnings = ( plan.warnings || [] )
			.map( ( w ) => `<li>${ esc( w ) }</li>` )
			.join( '' );
		const media = plan.media || {};
		const mediaLine =
			media.added || media.reused || media.failed
				? `<p>${ esc(
						sprintf(
							dry
								? __(
										'Images: %1$d will be added, %2$d already there, %3$d cannot be added.',
										'import-export-by-rockstarlab'
								  )
								: __(
										'Images: %1$d added, %2$d already there, %3$d not added.',
										'import-export-by-rockstarlab'
								  ),
							media.added || 0,
							media.reused || 0,
							media.failed || 0
						)
				  ) }</p>`
				: '';
		const heading = dry
			? sprintf(
					__(
						'These sections on %s will be replaced:',
						'import-export-by-rockstarlab'
					),
					data.target
			  )
			: __( 'Result', 'import-export-by-rockstarlab' );
		const html = `
			<h3>${ esc( heading ) }</h3>
			${
				rows
					? `<table class="widefat striped rsl-ie-ss-sync-table">
				<thead><tr>
					<th>${ esc( __( 'Section', 'import-export-by-rockstarlab' ) ) }</th>
					${
						dry
							? `<th>${ esc(
									sprintf(
										__(
											'On %s now',
											'import-export-by-rockstarlab'
										),
										data.target
									)
							  ) }</th>`
							: ''
					}
					<th>${ esc(
						dry
							? __(
									'Changes (before → after)',
									'import-export-by-rockstarlab'
							  )
							: __( 'Status', 'import-export-by-rockstarlab' )
					) }</th>
				</tr></thead>
				<tbody>${ rows }</tbody>
			</table>`
					: `<p>${ esc(
							__(
								'Nothing to sync in the chosen sections.',
								'import-export-by-rockstarlab'
							)
					  ) }</p>`
			}
			${ mediaLine }
			${
				skipped
					? `<div class="notice notice-warning inline"><p>${ esc(
							__( 'Not synced:', 'import-export-by-rockstarlab' )
					  ) }</p><ul>${ skipped }</ul></div>`
					: ''
			}
			${
				conflictList
					? `<div class="notice notice-warning inline"><ul>${ conflictList }</ul>${
							dry
								? `<p><label><input type="checkbox" class="rsl-ie-ss-overwrite"> ${ esc(
										__(
											'Replace these sections anyway',
											'import-export-by-rockstarlab'
										)
								  ) }</label></p><p class="description">${ esc(
										__(
											'Without this, the sections changed after the last sync are skipped and the other sections are synced.',
											'import-export-by-rockstarlab'
										)
								  ) }</p>`
								: ''
					  }</div>`
					: ''
			}
			${
				warnings
					? `<div class="notice notice-warning inline"><ul>${ warnings }</ul></div>`
					: ''
			}
			${
				! dry && data.job_id
					? `<p><a href="admin.php?page=rsl-ie-jobs-log&job_id=${ Number(
							data.job_id
					  ) }">${ esc(
							__(
								'Open in Jobs Log',
								'import-export-by-rockstarlab'
							)
					  ) }</a></p>`
					: ''
			}
		`;
		jQuery( '#rsl-ie-site-settings-sync-modal .rsl-ie-ss-sync-preview' )
			.html( html )
			.show();
	},

	/**
	 * Load all connected sites
	 */
	loadSites() {
		jQuery.ajax( {
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'rsl_ie_content_sync_get_sites',
				nonce: rslIeContentSync.nonce,
			},
			success: ( response ) => {
				if ( response.success ) {
					this.renderSites( response.data.sites );
					this.updateStats( response.data.stats );
				} else {
					this.showNotice(
						'error',
						response.message ||
							( response.data && response.data.message ) ||
							window.rslIeData.i18n.failedLoadSites
					);
				}
			},
			error: ( xhr ) => {
				this.showNotice(
					'error',
					( xhr.responseJSON &&
						( xhr.responseJSON.message ||
							( xhr.responseJSON.data &&
								xhr.responseJSON.data.message ) ) ) ||
						window.rslIeData.i18n.failedLoadSites
				);
			},
		} );
	},

	/**
	 * Load this site's information
	 */
	loadMySiteInfo() {
		jQuery.ajax( {
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'rsl_ie_content_sync_get_my_key',
				nonce: rslIeContentSync.nonce,
			},
			success: ( response ) => {
				if ( response.success ) {
					jQuery( '#rsl-ie-my-site-name' ).val(
						response.data.site_name
					);
					jQuery( '#rsl-ie-my-site-url' ).val(
						response.data.site_url
					);
					jQuery( '#rsl-ie-my-site-key' ).val(
						response.data.site_key
					);
					if ( response.data.notice ) {
						this.showNotice( 'info', response.data.notice );
					}
				}
			},
			error: ( xhr ) => {
				if ( xhr.responseJSON && xhr.responseJSON.message ) {
					this.showNotice( 'error', xhr.responseJSON.message );
				}
			},
		} );
	},

	/**
	 * Render sites table
	 */
	renderSites( sites ) {
		const $ = jQuery;
		const $tbody = $( '#rsl-ie-sites-list' );
		$tbody.empty();
		// Full connection data for the edit form (add-on fields such as automatic push).
		this.sites = {};
		( sites || [] ).forEach( ( site ) => {
			this.sites[ site.id ] = site;
		} );

		if ( ! sites || sites.length === 0 ) {
			$tbody.html( `
				<tr class="rsl-ie-no-sites">
					<td colspan="5" style="text-align: center; padding: 40px;">
						<span class="dashicons dashicons-admin-site" style="font-size: 48px; opacity: 0.3;"></span>
						<p style="margin-top: 40px">${
							window.rslIeData.i18n.noConnectedSites ||
							__(
								'No connected sites yet. Add your first connection!',
								'import-export-by-rockstarlab'
							)
						}</p>
					</td>
				</tr>
			` );
			return;
		}

		sites.forEach( ( site ) => {
			const statusClass = `rsl-ie-status-${ site.status }`;
			const lastSync = site.last_sync_at
				? new Date( site.last_sync_at ).toLocaleString()
				: window.rslIeData.i18n.never ||
				  __( 'Never', 'import-export-by-rockstarlab' );

			// Short lines from add-ons (PRO: "Auto push: Posts, Pages" or why it is paused).
			const notes = ( Array.isArray( site.notes ) ? site.notes : [] )
				.map(
					( note ) =>
						`<div class="rsl-ie-site-note rsl-ie-site-note-${ this.escapeHtml(
							String( note.type || 'info' )
						) }">${ this.escapeHtml(
							String( note.text || '' )
						) }</div>`
				)
				.join( '' );

			const row = `
				<tr data-site-id="${ site.id }">
					<td class="column-name">
						<strong>${ this.escapeHtml( site.name ) }</strong>
						${ notes }
					</td>
					<td class="column-url">
						<a href="${ this.escapeHtml(
							site.remote_url
						) }" target="_blank" rel="noopener noreferrer">
							${ this.escapeHtml( site.remote_url ) }
						</a>
					</td>
					<td class="column-status">
						<span class="rsl-ie-status-badge ${ statusClass }">
							${ this.escapeHtml(
								{
									active: __(
										'Active',
										'import-export-by-rockstarlab'
									),
									inactive: __(
										'Inactive',
										'import-export-by-rockstarlab'
									),
									error: __(
										'Error',
										'import-export-by-rockstarlab'
									),
								}[ site.status ] || site.status
							) }
						</span>
					</td>
					<td class="column-last-sync">
						${ lastSync }
					</td>
					<td class="column-actions">
						<button type="button" class="button button-small rsl-ie-test-connection" data-site-id="${
							site.id
						}" title="${
							window.rslIeData.i18n.testConnection ||
							__(
								'Test Connection',
								'import-export-by-rockstarlab'
							)
						}">
							<span class="dashicons dashicons-update"></span>
						</button>
						<button type="button" class="button button-small rsl-ie-site-settings-sync" data-site-id="${
							site.id
						}" title="${ this.escapeHtml(
							__(
								'Site settings: push or pull widgets, Customizer and other settings',
								'import-export-by-rockstarlab'
							)
						) }" aria-label="${ this.escapeHtml(
							__(
								'Site settings',
								'import-export-by-rockstarlab'
							)
						) }">
							<span class="dashicons dashicons-admin-appearance"></span>
						</button>
						<button type="button" class="button button-small rsl-ie-edit-site" data-site-id="${
							site.id
						}" title="${
							window.rslIeData.i18n.edit ||
							__( 'Edit', 'import-export-by-rockstarlab' )
						}">
							<span class="dashicons dashicons-edit"></span>
						</button>
						<button type="button" class="button button-small rsl-ie-delete-site" data-site-id="${
							site.id
						}" title="${
							window.rslIeData.i18n.delete ||
							__( 'Delete', 'import-export-by-rockstarlab' )
						}">
							<span class="dashicons dashicons-trash"></span>
						</button>
					</td>
				</tr>
			`;

			$tbody.append( row );
		} );
	},

	/**
	 * Update statistics
	 */
	updateStats( stats ) {
		jQuery( '#rsl-ie-stat-total' ).text( stats.total || 0 );
		jQuery( '#rsl-ie-stat-active' ).text( stats.active || 0 );
		jQuery( '#rsl-ie-stat-error' ).text( stats.error || 0 );
	},

	/**
	 * Show add site modal
	 */
	showAddSiteModal() {
		const $ = jQuery;
		$( '#rsl-ie-modal-title' ).text(
			window.rslIeData.i18n.addNewSite ||
				__( 'Add New Site', 'import-export-by-rockstarlab' )
		);
		$( '#rsl-ie-site-form' )[ 0 ].reset();
		$( '#rsl-ie-site-id' ).val( '' );
		$( '#rsl-ie-site-api-key' )
			.prop( 'required', true )
			.attr( 'placeholder', '' );
		$( '#rsl-ie-site-api-key' )
			.closest( '.rsl-ie-form-row' )
			.find( '.required' )
			.show();
		this.hideModalNotice();
		// Add-on fields fill themselves for a new connection.
		$( document ).trigger( 'rsl-ie-connection-modal', [ null ] );
		$( '#rsl-ie-site-modal' ).show();
	},

	/**
	 * Show edit site modal
	 */
	showEditSiteModal( siteId ) {
		const $ = jQuery;
		const $row = $( `tr[data-site-id="${ siteId }"]` );
		const site = this.getSiteFromRow( $row );

		if ( ! site ) return;

		$( '#rsl-ie-modal-title' ).text(
			window.rslIeData.i18n.editSite ||
				__( 'Edit Site', 'import-export-by-rockstarlab' )
		);
		$( '#rsl-ie-site-id' ).val( siteId );
		$( '#rsl-ie-site-name' ).val( site.name );
		$( '#rsl-ie-site-url' ).val( site.url );
		// The stored key is not sent to the browser: an empty field keeps it.
		$( '#rsl-ie-site-api-key' )
			.prop( 'required', false )
			.val( '' )
			.attr(
				'placeholder',
				window.rslIeData.i18n.keepCurrentKey ||
					__(
						'Leave empty to keep the current key',
						'import-export-by-rockstarlab'
					)
			);
		$( '#rsl-ie-site-api-key' )
			.closest( '.rsl-ie-form-row' )
			.find( '.required' )
			.hide();
		this.hideModalNotice();
		// Add-on fields (PRO: automatic push) fill themselves from the saved connection.
		$( document ).trigger( 'rsl-ie-connection-modal', [
			( this.sites && this.sites[ siteId ] ) || null,
		] );
		$( '#rsl-ie-site-modal' ).show();
	},

	/**
	 * Get site data from row
	 */
	getSiteFromRow( $row ) {
		if ( ! $row.length ) return null;

		return {
			name: $row.find( '.column-name strong' ).text(),
			url: $row.find( '.column-url a' ).attr( 'href' ),
		};
	},

	/**
	 * Save site (add or update)
	 */
	saveSite() {
		const $ = jQuery;
		const $form = $( '#rsl-ie-site-form' );
		const siteId = $( '#rsl-ie-site-id' ).val();
		const isEdit = !! siteId;

		// Basic validation
		if ( ! $form[ 0 ].checkValidity() ) {
			$form[ 0 ].reportValidity();
			return;
		}

		// Hide any previous notifications
		this.hideModalNotice();

		const data = {
			action: isEdit
				? 'rsl_ie_content_sync_update_site'
				: 'rsl_ie_content_sync_add_site',
			nonce: rslIeContentSync.nonce,
			name: $( '#rsl-ie-site-name' ).val(),
			remote_url: $( '#rsl-ie-site-url' ).val(),
			direction: 'bidirectional', // Always bidirectional
		};

		// Add-on fields (PRO: automatic push): "group[key]" and "group[list][]" names.
		$( '#rsl-ie-connection-extra-fields' )
			.find( ':input' )
			.filter( ':enabled' )
			.serializeArray()
			.forEach( ( field ) => {
				if ( field.name.endsWith( '[]' ) ) {
					const key = field.name.slice( 0, -2 );
					data[ key ] = ( data[ key ] || [] ).concat( field.value );
				} else {
					data[ field.name ] = field.value;
				}
			} );

		// Get API key value
		const apiKey = $( '#rsl-ie-site-api-key' ).val();

		if ( isEdit ) {
			data.site_id = siteId;
			// If API key was provided during edit, include it (to update/validate)
			if ( apiKey && apiKey.trim() !== '' ) {
				data.api_key = apiKey;
			}
		} else {
			data.api_key = apiKey;
		}

		const $saveBtn = $( '#rsl-ie-save-site-btn' );
		// Check if we're validating API key
		const hasApiKey = data.api_key && data.api_key.trim() !== '';
		const buttonText =
			isEdit && ! hasApiKey
				? window.rslIeData.i18n.updating ||
				  __( 'Updating...', 'import-export-by-rockstarlab' )
				: window.rslIeData.i18n.validatingSaving ||
				  __(
						'Validating & Saving...',
						'import-export-by-rockstarlab'
				  );
		$saveBtn.prop( 'disabled', true ).text( buttonText );

		// Show info message when validating API key
		if ( hasApiKey ) {
			this.showModalNotice(
				'info',
				window.rslIeData.i18n.validatingApiKey ||
					__(
						'Validating API key...',
						'import-export-by-rockstarlab'
					),
				window.rslIeData.i18n.pleaseWaitVerifying ||
					__(
						'Please wait while we verify the connection to the remote site.',
						'import-export-by-rockstarlab'
					)
			);
		}

		$.ajax( {
			url: ajaxurl,
			type: 'POST',
			data: data,
			success: ( response ) => {
				if ( response.success ) {
					const message =
						response.message ||
						( response.data && response.data.message ) ||
						window.rslIeData.i18n.operationCompleted ||
						__(
							'Operation completed successfully',
							'import-export-by-rockstarlab'
						);

					// Check if no changes were made
					if ( message.includes( 'No changes' ) ) {
						this.showModalNotice(
							'info',
							window.rslIeData.i18n.noChanges ||
								__(
									'No Changes',
									'import-export-by-rockstarlab'
								),
							message
						);
						// Close modal after delay
						setTimeout( () => {
							$( '#rsl-ie-site-modal' ).hide();
						}, 2000 );
					} else {
						this.showModalNotice(
							'success',
							window.rslIeData.i18n.success ||
								__(
									'Success!',
									'import-export-by-rockstarlab'
								),
							message
						);
						// Close modal after short delay
						setTimeout( () => {
							$( '#rsl-ie-site-modal' ).hide();
							this.loadSites();
							this.showNotice( 'success', message );
						}, 1500 );
					}
				} else {
					this.showModalNotice(
						'error',
						window.rslIeData.i18n.validationFailed ||
							__(
								'Validation Failed',
								'import-export-by-rockstarlab'
							),
						response.message ||
							( response.data && response.data.message ) ||
							window.rslIeData.i18n.failedSaveSiteConnection ||
							__(
								'Failed to save site connection',
								'import-export-by-rockstarlab'
							)
					);
				}
			},
			error: ( xhr ) => {
				let errorTitle =
					window.rslIeData.i18n.connectionError ||
					__( 'Connection Error', 'import-export-by-rockstarlab' );
				let errorMessage =
					window.rslIeData.i18n.unexpectedError ||
					__(
						'An unexpected error occurred while trying to save the site connection.',
						'import-export-by-rockstarlab'
					);
				let errorDetails = [];

				// Check if we have a response from the server with error message
				// WordPress AJAX sends: { success: false, message: "...", data: {...} }
				if ( xhr.responseJSON ) {
					// Try to get message from different possible locations
					if ( xhr.responseJSON.message ) {
						errorMessage = xhr.responseJSON.message;
					} else if (
						xhr.responseJSON.data &&
						xhr.responseJSON.data.message
					) {
						errorMessage = xhr.responseJSON.data.message;
					}

					// Parse specific error types and add helpful details
					if (
						errorMessage.includes( 'Cannot connect to remote site' )
					) {
						errorTitle =
							window.rslIeData.i18n.connectionFailed ||
							__(
								'Connection Failed',
								'import-export-by-rockstarlab'
							);
						errorDetails.push(
							window.rslIeData.i18n.possibleReasons ||
								__(
									'Possible reasons:',
									'import-export-by-rockstarlab'
								)
						);
						errorDetails.push(
							window.rslIeData.i18n.urlIncorrect ||
								__(
									'- The URL is incorrect or not accessible',
									'import-export-by-rockstarlab'
								)
						);
						errorDetails.push(
							window.rslIeData.i18n.remoteSiteOffline ||
								__(
									'- The remote site is offline',
									'import-export-by-rockstarlab'
								)
						);
						errorDetails.push(
							window.rslIeData.i18n.networkFirewall ||
								__(
									'- Network or firewall issues are blocking the connection',
									'import-export-by-rockstarlab'
								)
						);
					} else if ( errorMessage.includes( 'Invalid API key' ) ) {
						errorTitle =
							window.rslIeData.i18n.invalidApiKey ||
							__(
								'Invalid API Key',
								'import-export-by-rockstarlab'
							);
						errorDetails.push(
							window.rslIeData.i18n.toResolveIssue ||
								__(
									'To resolve this issue:',
									'import-export-by-rockstarlab'
								)
						);
						errorDetails.push(
							window.rslIeData.i18n.goToContentSync ||
								__(
									'- Go to Content Sync page on the remote site',
									'import-export-by-rockstarlab'
								)
						);
						errorDetails.push(
							window.rslIeData.i18n.clickShowDetails ||
								__(
									'- Click "Show Details" to reveal the API key',
									'import-export-by-rockstarlab'
								)
						);
						errorDetails.push(
							window.rslIeData.i18n.copyEntireKey ||
								__(
									'- Copy the entire key and paste it here',
									'import-export-by-rockstarlab'
								)
						);
					} else if (
						errorMessage.includes( 'plugin is not installed' ) ||
						errorMessage.includes( 'plugin is not active' )
					) {
						errorTitle =
							window.rslIeData.i18n.pluginNotFound ||
							__(
								'Plugin Not Found',
								'import-export-by-rockstarlab'
							);
						// No additional details needed, message is clear
					} else if ( errorMessage.includes( 'already connected' ) ) {
						errorTitle =
							window.rslIeData.i18n.duplicateConnection ||
							__(
								'Duplicate Connection',
								'import-export-by-rockstarlab'
							);
						errorDetails.push(
							window.rslIeData.i18n.siteAlreadyConnected ||
								__(
									'This site URL is already in your connected sites list.',
									'import-export-by-rockstarlab'
								)
						);
					} else if ( errorMessage.includes( 'required' ) ) {
						errorTitle =
							window.rslIeData.i18n.validationError ||
							__(
								'Validation Error',
								'import-export-by-rockstarlab'
							);
						// Field validation errors are clear enough
					} else {
						errorTitle =
							window.rslIeData.i18n.error ||
							__( 'Error', 'import-export-by-rockstarlab' );
						// Use the server message as-is for other errors
					}
				} else if ( xhr.status === 0 ) {
					errorTitle =
						window.rslIeData.i18n.networkError ||
						__( 'Network Error', 'import-export-by-rockstarlab' );
					errorMessage =
						window.rslIeData.i18n.unableConnectServer ||
						__(
							'Unable to connect to the server. Please check your internet connection.',
							'import-export-by-rockstarlab'
						);
				} else if ( xhr.status >= 500 ) {
					errorTitle =
						window.rslIeData.i18n.serverError ||
						__( 'Server Error', 'import-export-by-rockstarlab' );
					errorMessage = (
						window.rslIeData.i18n.serverReturnedError ||
						__(
							'The server returned an error (%s). Please try again later.',
							'import-export-by-rockstarlab'
						)
					).replace( '%s', xhr.status );
				} else if ( xhr.status === 404 ) {
					errorTitle =
						window.rslIeData.i18n.notFound ||
						__( 'Not Found', 'import-export-by-rockstarlab' );
					errorMessage =
						window.rslIeData.i18n.endpointNotFound ||
						__(
							'The requested endpoint was not found. Please check if the plugin is properly installed.',
							'import-export-by-rockstarlab'
						);
				}

				this.showModalNotice(
					'error',
					errorTitle,
					errorMessage,
					errorDetails
				);
			},
			complete: () => {
				$saveBtn
					.prop( 'disabled', false )
					.text(
						window.rslIeData.i18n.saveConnection ||
							__(
								'Save Connection',
								'import-export-by-rockstarlab'
							)
					);
			},
		} );
	},

	/**
	 * Delete site
	 */
	deleteSite( siteId ) {
		if ( ! confirm( window.rslIeData.i18n.confirmDeleteSiteConnection ) ) {
			return;
		}

		jQuery.ajax( {
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'rsl_ie_content_sync_delete_site',
				nonce: rslIeContentSync.nonce,
				site_id: siteId,
			},
			success: ( response ) => {
				if ( response.success ) {
					this.showNotice( 'success', response.data.message );
					this.loadSites();
				} else {
					this.showNotice(
						'error',
						response.message ||
							( response.data && response.data.message ) ||
							window.rslIeData.i18n.failedDeleteSite
					);
				}
			},
			error: ( xhr ) => {
				this.showNotice(
					'error',
					( xhr.responseJSON &&
						( xhr.responseJSON.message ||
							( xhr.responseJSON.data &&
								xhr.responseJSON.data.message ) ) ) ||
						window.rslIeData.i18n.failedDeleteSite
				);
			},
		} );
	},

	/**
	 * Test connection to remote site
	 */
	testConnection( siteId ) {
		const $ = jQuery;
		const $btn = $( `.rsl-ie-test-connection[data-site-id="${ siteId }"]` );
		$btn.prop( 'disabled', true );

		$.ajax( {
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'rsl_ie_content_sync_test_connection',
				nonce: rslIeContentSync.nonce,
				site_id: siteId,
			},
			success: ( response ) => {
				if ( response.success ) {
					this.showNotice( 'success', response.data.message );
				} else {
					this.showNotice(
						'error',
						response.message ||
							( response.data && response.data.message ) ||
							window.rslIeData.i18n.connectionTestFailed
					);
				}
				// Always reload sites to update stats
				this.loadSites();
			},
			error: ( xhr ) => {
				this.showNotice(
					'error',
					( xhr.responseJSON &&
						( xhr.responseJSON.message ||
							( xhr.responseJSON.data &&
								xhr.responseJSON.data.message ) ) ) ||
						window.rslIeData.i18n.connectionTestFailed
				);
				this.loadSites();
			},
			complete: () => {
				$btn.prop( 'disabled', false );
			},
		} );
	},

	/**
	 * Regenerate API key for a site
	 */
	regenerateKey( siteId ) {
		if ( ! confirm( window.rslIeData.i18n.confirmRegenerateSiteKey ) ) {
			return;
		}

		jQuery.ajax( {
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'rsl_ie_content_sync_regenerate_key',
				nonce: rslIeContentSync.nonce,
				site_id: siteId,
			},
			success: ( response ) => {
				if ( response.success ) {
					this.showNotice( 'success', response.data.message );
					alert(
						window.rslIeData.i18n.newApiKey + response.data.api_key
					);
				} else {
					this.showNotice(
						'error',
						response.message ||
							( response.data && response.data.message ) ||
							window.rslIeData.i18n.failedRegenerateKey
					);
				}
			},
			error: ( xhr ) => {
				this.showNotice(
					'error',
					( xhr.responseJSON &&
						( xhr.responseJSON.message ||
							( xhr.responseJSON.data &&
								xhr.responseJSON.data.message ) ) ) ||
						window.rslIeData.i18n.failedRegenerateKey
				);
			},
		} );
	},

	/**
	 * Toggle my site info visibility
	 */
	toggleMySiteInfo() {
		const $ = jQuery;
		const $info = $( '.rsl-ie-my-site-info' );
		const $btn = $( '#rsl-ie-toggle-my-site' );

		$info.slideToggle( 200, () => {
			if ( $info.is( ':visible' ) ) {
				$btn.html(
					`<span class="dashicons dashicons-hidden"></span> ${
						window.rslIeData.i18n.hideDetails ||
						__( 'Hide Details', 'import-export-by-rockstarlab' )
					}`
				);
			} else {
				$btn.html(
					`<span class="dashicons dashicons-visibility"></span> ${
						window.rslIeData.i18n.showDetails ||
						__( 'Show Details', 'import-export-by-rockstarlab' )
					}`
				);
			}
		} );
	},

	/**
	 * Copy this site's API key to clipboard
	 */
	copyMyApiKey() {
		const $ = jQuery;
		const $input = $( '#rsl-ie-my-site-key' );
		$input.select();
		document.execCommand( 'copy' );

		const $btn = $( '#rsl-ie-copy-my-key' );
		const originalText = $btn.html();

		$btn.html(
			`<span class="dashicons dashicons-yes"></span> ${
				window.rslIeData.i18n.copied ||
				__( 'Copied!', 'import-export-by-rockstarlab' )
			}`
		);

		setTimeout( () => {
			$btn.html( originalText );
		}, 2000 );

		this.showNotice( 'success', window.rslIeData.i18n.apiKeyCopied );
	},

	/**
	 * Regenerate this site's API key
	 */
	regenerateMyApiKey() {
		const $ = jQuery;

		// Confirm action
		if ( ! confirm( window.rslIeData.i18n.confirmRegenerateMyKey ) ) {
			return;
		}

		const $btn = $( '#rsl-ie-regenerate-my-key' );
		const originalText = $btn.html();
		$btn.prop( 'disabled', true ).html(
			`<span class="dashicons dashicons-update"></span> ${
				window.rslIeData.i18n.regenerating ||
				__( 'Regenerating...', 'import-export-by-rockstarlab' )
			}`
		);

		$.ajax( {
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'rsl_ie_content_sync_regenerate_my_key',
				nonce: rslIeContentSync.nonce,
			},
			success: ( response ) => {
				if ( response.success ) {
					// Update the API key field with new key
					$( '#rsl-ie-my-site-key' ).val( response.data.site_key );

					// Show success message
					this.showNotice( 'success', response.data.message );

					// Briefly show success state on button
					$btn.html(
						`<span class="dashicons dashicons-yes"></span> ${
							window.rslIeData.i18n.regenerated ||
							__( 'Regenerated!', 'import-export-by-rockstarlab' )
						}`
					);
					setTimeout( () => {
						$btn.html( originalText );
					}, 3000 );
				} else {
					this.showNotice(
						'error',
						response.message ||
							( response.data && response.data.message ) ||
							window.rslIeData.i18n.failedRegenerateApiKey
					);
					$btn.html( originalText );
				}
			},
			error: ( xhr ) => {
				this.showNotice(
					'error',
					( xhr.responseJSON &&
						( xhr.responseJSON.message ||
							( xhr.responseJSON.data &&
								xhr.responseJSON.data.message ) ) ) ||
						window.rslIeData.i18n.failedRegenerateApiKey
				);
				$btn.html( originalText );
			},
			complete: () => {
				$btn.prop( 'disabled', false );
			},
		} );
	},

	/**
	 * Show notice message in modal
	 */
	showModalNotice( type, title, message, details = [] ) {
		const $ = jQuery;
		const icons = {
			error: 'warning',
			success: 'yes-alt',
			warning: 'info',
			info: 'info-outline',
		};

		const icon = icons[ type ] || 'info';
		const noticeClass = `notice-${ type }`;

		let detailsHtml = '';
		if ( details.length > 0 ) {
			detailsHtml = '<ul>';
			details.forEach( ( detail ) => {
				detailsHtml += `<li>${ this.escapeHtml( detail ) }</li>`;
			} );
			detailsHtml += '</ul>';
		}

		const $notification = $( `
			<div class="rsl-ie-modal-notification ${ noticeClass }">
				<span class="dashicons dashicons-${ icon }"></span>
				<div class="rsl-ie-notification-content">
					<strong>${ this.escapeHtml( title ) }</strong>
					<p>${ this.escapeHtml( message ) }</p>
					${ detailsHtml }
				</div>
			</div>
		` );

		$( '#rsl-ie-modal-notification' ).html( $notification ).show();
	},

	/**
	 * Hide modal notice
	 */
	hideModalNotice() {
		jQuery( '#rsl-ie-modal-notification' ).hide().empty();
	},

	/**
	 * Show notice message
	 */
	showNotice( type, message ) {
		const $ = jQuery;
		const noticeClass =
			type === 'error'
				? 'notice-error'
				: type === 'success'
				? 'notice-success'
				: 'notice-info';

		const $notice = $( `
			<div class="notice ${ noticeClass } is-dismissible">
				<p>${ this.escapeHtml( message ) }</p>
			</div>
		` );

		$( '#rsl-ie-content-sync h1' ).after( $notice );

		// Auto-dismiss after 5 seconds
		setTimeout( () => {
			$notice.fadeOut( () => $notice.remove() );
		}, 5000 );

		// Make dismissible
		$notice.on( 'click', '.notice-dismiss', function () {
			$( this )
				.closest( '.notice' )
				.fadeOut( () => $( this ).remove() );
		} );
	},

	/**
	 * Escape HTML to prevent XSS
	 */
	escapeHtml( text ) {
		const div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	},
};

export default ContentSyncModule;
