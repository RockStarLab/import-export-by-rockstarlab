import { __, _n, sprintf } from '@wordpress/i18n';
import Utils from './utils';

/**
 * Tools → Search & Replace.
 *
 * Dry run first, then Replace with the same settings. Both run in steps of about 5 seconds
 * (search_replace_step) until the server reports the run as finished. An optional backup is
 * made through the same AJAX endpoints as the backup before an import (UpdraftPlus).
 */
const SearchReplace = {
	init() {
		this.$root = jQuery( '#rsl-ie-search-replace-tool' );
		if ( ! this.$root.length ) {
			return;
		}
		this.preview = null;
		this.running = null;
		this.cancelled = false;
		this.cancelRequest = null;
		this.backupJob = null;
		this.$search = jQuery( '#rsl-ie-sr-search' );
		this.$replace = jQuery( '#rsl-ie-sr-replace' );
		this.$case = jQuery( '#rsl-ie-sr-case' );
		this.$guid = jQuery( '#rsl-ie-sr-skip-guid' );
		this.$tables = jQuery( '#rsl-ie-sr-tables' );
		this.$dry = jQuery( '#rsl-ie-sr-dry-run' );
		this.$go = jQuery( '#rsl-ie-sr-replace-button' );
		this.$cancel = jQuery( '#rsl-ie-sr-cancel' );
		this.$spinner = jQuery( '#rsl-ie-sr-spinner' );
		this.$progressWrap = jQuery( '#rsl-ie-sr-progress-wrap' );
		this.$progress = jQuery( '#rsl-ie-sr-progress' );
		this.$progressText = jQuery( '#rsl-ie-sr-progress-text' );
		this.$message = jQuery( '#rsl-ie-sr-message' );
		this.$result = jQuery( '#rsl-ie-sr-result' );
		this.$backup = jQuery( '#rsl-ie-sr-backup' );

		this.$dry.on( 'click', () => this.dryRun() );
		this.$go.on( 'click', () => this.replace() );
		this.$cancel.on( 'click', () => this.cancel() );
		jQuery( '#rsl-ie-sr-continue' ).on( 'click', () => this.continueRun() );
		jQuery( '#rsl-ie-sr-discard' ).on( 'click', () => this.discardRun() );
		jQuery( '#rsl-ie-sr-select-site' ).on( 'click', () => {
			this.$tables
				.find( 'input[data-group="site"]' )
				.prop( 'checked', true );
			this.invalidate();
		} );
		jQuery( '#rsl-ie-sr-select-none' ).on( 'click', () => {
			this.$tables
				.find( 'input[type="checkbox"]' )
				.prop( 'checked', false );
			this.invalidate();
		} );
		this.$root.on(
			'input change',
			'#rsl-ie-sr-search, #rsl-ie-sr-replace, #rsl-ie-sr-case, #rsl-ie-sr-skip-guid, .rsl-ie-sr-table',
			() => this.invalidate()
		);
		this.loadTables();
	},

	/**
	 * Settings of the form.
	 *
	 * @return {Object} Request.
	 */
	request() {
		return {
			search: this.$search.val(),
			replace: this.$replace.val(),
			case_sensitive: this.$case.is( ':checked' ) ? 1 : 0,
			skip_guid: this.$guid.is( ':checked' ) ? 1 : 0,
			tables: this.$tables
				.find( '.rsl-ie-sr-table:checked' )
				.map( ( i, el ) => el.value )
				.get(),
		};
	},

	/** A change of settings makes the dry run outdated. */
	invalidate() {
		if ( this.running ) {
			return;
		}
		if (
			this.preview &&
			JSON.stringify( this.request() ) !== this.preview.key
		) {
			this.preview = null;
			this.$go.prop( 'disabled', true );
			this.notice(
				'warning',
				__(
					'The settings changed: run the dry run again before replacing.',
					'import-export-by-rockstarlab'
				)
			);
		}
	},

	loadTables() {
		jQuery( '#rsl-ie-sr-tables-spinner' ).addClass( 'is-active' );
		Utils.ajax( 'search_replace_tables' )
			.then( ( data ) => {
				this.renderTables( data.tables || [] );
				this.showUnfinished( data.run );
			} )
			.catch( ( error ) => this.notice( 'error', String( error ) ) )
			.finally( () =>
				jQuery( '#rsl-ie-sr-tables-spinner' ).removeClass( 'is-active' )
			);
	},

	renderTables( tables ) {
		const groups = [
			[
				'site',
				__( 'Tables of this site', 'import-export-by-rockstarlab' ),
			],
			[
				'network',
				__(
					'Network tables (users and network settings, super admin only)',
					'import-export-by-rockstarlab'
				),
			],
			[
				'other',
				__(
					'Other tables in this database (not of this site, not selected)',
					'import-export-by-rockstarlab'
				),
			],
			[
				'protected',
				__(
					'Never changed: tables of this plugin (jobs, keys, tokens)',
					'import-export-by-rockstarlab'
				),
			],
		];
		const $table = jQuery(
			'<table class="widefat striped" style="border:0"></table>'
		);
		const $head = jQuery( '<thead><tr></tr></thead>' );
		$head
			.find( 'tr' )
			.append(
				jQuery( '<td class="check-column"></td>' ),
				jQuery( '<th></th>' ).text(
					__( 'Table', 'import-export-by-rockstarlab' )
				),
				jQuery( '<th></th>' ).text(
					__( 'Rows (approx.)', 'import-export-by-rockstarlab' )
				),
				jQuery( '<th></th>' ).text(
					__( 'Size', 'import-export-by-rockstarlab' )
				)
			);
		const $body = jQuery( '<tbody></tbody>' );
		groups.forEach( ( [ group, label ] ) => {
			const items = tables.filter( ( t ) => t.group === group );
			if ( ! items.length ) {
				return;
			}
			$body.append(
				jQuery( '<tr></tr>' ).append(
					jQuery( '<th colspan="4"></th>' ).append(
						jQuery( '<strong></strong>' ).text( label )
					)
				)
			);
			items.forEach( ( t ) => {
				const id = `rsl-ie-sr-t-${ t.name.replace(
					/[^A-Za-z0-9_-]/g,
					'_'
				) }`;
				const $check = jQuery(
					'<input type="checkbox" class="rsl-ie-sr-table">'
				)
					.attr( 'id', id )
					.attr( 'data-group', group )
					.val( t.name )
					.prop( 'checked', !! t.selected )
					.prop( 'disabled', ! t.selectable );
				$body.append(
					jQuery( '<tr></tr>' ).append(
						jQuery( '<th class="check-column"></th>' ).append(
							$check
						),
						jQuery( '<td></td>' ).append(
							jQuery( '<label></label>' )
								.attr( 'for', id )
								.append(
									jQuery( '<code></code>' ).text( t.name )
								)
						),
						jQuery( '<td></td>' ).text(
							Number( t.rows ).toLocaleString()
						),
						jQuery( '<td></td>' ).text(
							Utils.formatBytes
								? Utils.formatBytes( t.size )
								: `${ t.size }`
						)
					)
				);
			} );
		} );
		this.$tables.empty().append( $table.append( $head, $body ) );
	},

	/**
	 * A replacement that stopped (closed tab): offer to continue or cancel it.
	 *
	 * @param {Object|null} run Run.
	 */
	showUnfinished( run ) {
		const $box = jQuery( '#rsl-ie-sr-unfinished' );
		if ( ! run || run.status !== 'running' || run.mode !== 'live' ) {
			$box.prop( 'hidden', true );
			return;
		}
		this.unfinished = run;
		$box.find( '.rsl-ie-sr-unfinished-text' ).text(
			sprintf(
				/* translators: 1: text found, 2: replacement, 3: rows changed. */
				__(
					'A replacement of "%1$s" with "%2$s" stopped before it finished (%3$s rows changed so far). Continue it, or cancel it and restore your backup if needed.',
					'import-export-by-rockstarlab'
				),
				run.search,
				run.replace,
				Number( run.rows_changed ).toLocaleString()
			)
		);
		$box.prop( 'hidden', false );
	},

	async continueRun() {
		jQuery( '#rsl-ie-sr-unfinished' ).prop( 'hidden', true );
		this.resetCancel();
		await this.drive( this.unfinished );
	},

	async discardRun() {
		jQuery( '#rsl-ie-sr-unfinished' ).prop( 'hidden', true );
		try {
			const run = await Utils.ajax( 'search_replace_cancel', {
				run_id: this.unfinished.run_id,
			} );
			this.renderResult( run );
		} catch ( error ) {
			this.notice( 'error', String( error ) );
		}
	},

	async dryRun() {
		const request = this.request();
		this.preview = null;
		this.$go.prop( 'disabled', true );
		let run;
		this.resetCancel();
		this.busy( true );
		this.progressOf( {
			mode: 'dry',
			progress: 0,
			rows_checked: 0,
			replacements: 0,
		} );
		try {
			run = await Utils.ajax( 'search_replace_start', {
				...request,
				mode: 'dry',
			} );
		} catch ( error ) {
			this.busy( false );
			this.notice( 'error', String( error ) );
			return;
		}
		const done = await this.drive( run );
		if ( done && done.status === 'completed' ) {
			this.preview = {
				id: done.run_id,
				key: JSON.stringify( request ),
				siteUrl: done.site_url,
				replacements: done.replacements,
			};
			this.$go.prop( 'disabled', done.replacements < 1 );
		}
	},

	async replace() {
		if ( ! this.preview ) {
			return;
		}
		const request = this.request();
		const params = {
			...request,
			mode: 'live',
			preview_id: this.preview.id,
		};
		if ( this.preview.siteUrl ) {
			// eslint-disable-next-line no-alert
			const ok = window.confirm(
				__(
					'This replacement changes the site address (siteurl or home). You may be logged out and the site may open only at the new address. Continue?',
					'import-export-by-rockstarlab'
				)
			);
			if ( ! ok ) {
				return;
			}
			params.confirm_site_url = 1;
		}
		const withBackup =
			this.$backup.data( 'available' ) === 1 &&
			jQuery( '#rsl-ie-sr-backup-checkbox' ).is( ':checked' );
		if ( ! withBackup ) {
			// eslint-disable-next-line no-alert
			const ok = window.confirm(
				sprintf(
					/* translators: %s: number of replacements. */
					__(
						'Replace %s matches without a backup? This cannot be undone.',
						'import-export-by-rockstarlab'
					),
					Number( this.preview.replacements ).toLocaleString()
				)
			);
			if ( ! ok ) {
				return;
			}
			params.confirm_no_backup = 1;
		}
		// Cancel can be pressed from here on: during the backup, while start is on its way and
		// between the two. Every await below checks it.
		this.resetCancel();
		this.busy( true );
		if ( withBackup ) {
			const backup = await this.backup();
			if ( ! backup ) {
				if ( this.cancelled ) {
					this.cancelledBeforeStart();
				} else {
					this.busy( false );
				}
				return;
			}
			if ( this.cancelled ) {
				// The backup finished just as Cancel was pressed: do not start the replacement.
				this.cancelledBeforeStart();
				return;
			}
			params.backup_provider = backup.provider;
			params.backup_job_id = backup.job_id;
		}
		// Do not leave the text of the dry run on screen while start works.
		this.progressOf( {
			mode: 'live',
			progress: 0,
			rows_checked: 0,
			replacements: 0,
		} );
		let run;
		try {
			run = await Utils.ajax( 'search_replace_start', params );
		} catch ( error ) {
			this.busy( false );
			this.notice( 'error', String( error ) );
			return;
		}
		this.preview = null;
		this.$go.prop( 'disabled', true );
		await this.drive( run );
	},

	/**
	 * Backup through the backup plugin; nothing is replaced when it fails.
	 *
	 * @return {Promise<Object|null>} { provider, job_id } or null.
	 */
	async backup() {
		const name = this.$backup.data( 'provider-name' ) || 'UpdraftPlus';
		this.progress(
			0,
			sprintf(
				/* translators: %s: backup plugin name. */
				__(
					'Creating a database backup with %s…',
					'import-export-by-rockstarlab'
				),
				name
			)
		);
		let job;
		try {
			job = await Utils.ajax( 'rsl_ie_import_backup_start', {
				import_type: 'search_replace',
				options: { auto_import_media: 0, download_images: 0 },
			} );
		} catch ( error ) {
			this.backupFailed( String( error ) );
			return null;
		}
		this.backupJob = job;
		if ( this.cancelled ) {
			// Cancel was pressed while the backup was being started: stop that backup too.
			await this.cancelBackup();
			return null;
		}
		while ( ! this.cancelled ) {
			await new Promise( ( resolve ) => setTimeout( resolve, 2000 ) );
			if ( this.cancelled ) {
				break;
			}
			try {
				job = await Utils.ajax( 'rsl_ie_import_backup_status', {
					provider: job.provider,
					backup_job_id: job.job_id,
				} );
			} catch ( error ) {
				this.backupFailed( String( error ) );
				return null;
			}
			this.progress(
				job.progress || 0,
				sprintf(
					/* translators: 1: backup plugin name, 2: percent. */
					__(
						'Creating a database backup with %1$s… %2$s%%',
						'import-export-by-rockstarlab'
					),
					name,
					job.progress || 0
				)
			);
			if ( job.status === 'completed' ) {
				this.backupJob = null;
				return { provider: job.provider, job_id: job.job_id };
			}
			if ( [ 'failed', 'cancelled' ].includes( job.status ) ) {
				this.backupFailed( job.message || '' );
				return null;
			}
		}
		return null;
	},

	backupFailed( message ) {
		this.backupJob = null;
		this.$progressWrap.prop( 'hidden', true );
		this.notice(
			'error',
			sprintf(
				/* translators: %s: reason. */
				__(
					'The backup failed, so nothing was replaced. %s',
					'import-export-by-rockstarlab'
				),
				message
			)
		);
	},

	/**
	 * Step the run until it ends.
	 *
	 * @param {Object} run Run from start.
	 * @return {Promise<Object|null>} Last state.
	 */
	async drive( run ) {
		this.running = run;
		this.busy( true );
		this.$result.prop( 'hidden', true );
		this.$message.prop( 'hidden', true );
		let state = run;
		if ( this.cancelled && state.status === 'running' ) {
			// Cancel was pressed while start was on its way: stop the run before any step.
			this.requestCancel();
		}
		try {
			// No new step after Cancel: the server stops the step that is working now.
			while ( state.status === 'running' && ! this.cancelled ) {
				this.progressOf( state );
				state = await Utils.ajax( 'search_replace_step', {
					run_id: state.run_id,
				} );
				this.progressOf( state );
			}
		} catch ( error ) {
			if ( ! this.cancelled ) {
				this.notice(
					'error',
					sprintf(
						/* translators: %s: error message. */
						__(
							'The run stopped: %s. Open this tab again to continue it.',
							'import-export-by-rockstarlab'
						),
						String( error )
					)
				);
				state = null;
			}
		}
		if ( this.cancelRequest ) {
			// The answer of Cancel is the final state of the run (cancelled, or finished first).
			try {
				state = await this.cancelRequest;
			} catch ( error ) {
				this.notice( 'error', String( error ) );
			}
			this.cancelRequest = null;
		}
		this.running = null;
		this.busy( false );
		if ( state ) {
			this.renderResult( state );
		}
		return state;
	},

	async cancel() {
		this.cancelled = true;
		if ( this.backupJob ) {
			// replace() sees the cancel when backup() returns and starts nothing.
			this.$cancel.prop( 'disabled', true );
			await this.cancelBackup();
			return;
		}
		this.$cancel.prop( 'disabled', true );
		if ( this.running ) {
			this.requestCancel();
		}
		// Otherwise start is on its way (or about to be sent): drive() sends the cancel as soon
		// as the run has an ID, and replace() does not start after a finished backup.
	},

	/** Ask the backup plugin to stop the backup of this replacement. */
	async cancelBackup() {
		const job = this.backupJob;
		this.backupJob = null;
		if ( ! job ) {
			return;
		}
		try {
			await Utils.ajax( 'rsl_ie_import_backup_cancel', {
				provider: job.provider,
				backup_job_id: job.job_id,
			} );
		} catch ( error ) {
			// Nothing was replaced; the backup plugin still lists the job.
		}
	},

	/** Forget a Cancel of an earlier run (called before a new run starts). */
	resetCancel() {
		this.cancelled = false;
		this.cancelRequest = null;
	},

	/** Send search_replace_cancel once for the run being driven; drive() shows the answer. */
	requestCancel() {
		if ( ! this.running || this.cancelRequest ) {
			return;
		}
		this.$cancel.prop( 'disabled', true );
		this.cancelRequest = Utils.ajax( 'search_replace_cancel', {
			run_id: this.running.run_id,
		} );
		// drive() waits for this answer and shows it; errors are shown there.
		this.cancelRequest.catch( () => {} );
	},

	cancelledBeforeStart() {
		this.busy( false );
		this.$progressWrap.prop( 'hidden', true );
		this.notice(
			'info',
			__(
				'Cancelled. Nothing was replaced.',
				'import-export-by-rockstarlab'
			)
		);
	},

	busy( on ) {
		this.$dry.prop( 'disabled', on );
		if ( on ) {
			this.$go.prop( 'disabled', true );
		}
		this.$cancel.prop( 'hidden', ! on ).prop( 'disabled', false );
		this.$spinner.toggleClass( 'is-active', on );
		this.$root
			.find( 'input' )
			.not( '#rsl-ie-sr-backup-checkbox' )
			.prop( 'readonly', on );
	},

	progress( percent, text ) {
		this.$progressWrap.prop( 'hidden', false );
		this.$progress.val( percent );
		this.$progressText.text( text );
	},

	progressOf( state ) {
		this.progress(
			state.progress,
			sprintf(
				/* translators: 1: dry run or replacing, 2: rows checked, 3: matches, 4: percent. */
				__(
					'%1$s: %2$s rows checked, %3$s matches found (%4$s%%)',
					'import-export-by-rockstarlab'
				),
				state.mode === 'live'
					? __( 'Replacing', 'import-export-by-rockstarlab' )
					: __( 'Dry run', 'import-export-by-rockstarlab' ),
				Number( state.rows_checked ).toLocaleString(),
				Number( state.replacements ).toLocaleString(),
				state.progress
			)
		);
	},

	notice( type, text ) {
		this.$message
			.removeClass(
				'notice-error notice-success notice-warning notice-info'
			)
			.addClass( `notice-${ type }` )
			.prop( 'hidden', false )
			.find( 'p' )
			.text( text );
	},

	renderResult( state ) {
		this.$progressWrap.prop( 'hidden', true );
		const live = state.mode === 'live';
		let summary;
		if ( live ) {
			summary = sprintf(
				/* translators: 1: replacements, 2: rows changed, 3: rows checked. */
				__(
					'Replaced %1$s matches in %2$s rows (%3$s rows checked).',
					'import-export-by-rockstarlab'
				),
				Number( state.replacements ).toLocaleString(),
				Number( state.rows_changed ).toLocaleString(),
				Number( state.rows_checked ).toLocaleString()
			);
		} else {
			summary = sprintf(
				/* translators: 1: replacements, 2: rows, 3: rows checked. */
				__(
					'Dry run: %1$s matches in %2$s rows would be replaced (%3$s rows checked). Nothing was changed.',
					'import-export-by-rockstarlab'
				),
				Number( state.replacements ).toLocaleString(),
				Number( state.rows_matched ).toLocaleString(),
				Number( state.rows_checked ).toLocaleString()
			);
		}
		if ( state.status === 'cancelled' ) {
			summary =
				__( 'Cancelled.', 'import-export-by-rockstarlab' ) +
				' ' +
				summary +
				( live
					? ' ' +
					  __(
							'Rows changed before the cancel keep the new text; restore the backup to undo them.',
							'import-export-by-rockstarlab'
					  )
					: '' );
		} else if ( state.status === 'failed' ) {
			summary =
				__(
					'The run failed. See the table notes.',
					'import-export-by-rockstarlab'
				) +
				' ' +
				summary;
		}
		let type = 'success';
		if ( state.status !== 'completed' ) {
			type = 'error';
		} else if ( ! live && state.replacements < 1 ) {
			type = 'info';
		}
		this.notice( type, summary );
		if ( live && state.job_id ) {
			this.$message.find( 'p' ).append(
				' ',
				jQuery( '<a></a>' )
					.attr(
						'href',
						`admin.php?page=rsl-ie-jobs-log&job_id=${ Number(
							state.job_id
						) }`
					)
					.text( __( 'Jobs Log', 'import-export-by-rockstarlab' ) )
			);
		}

		const $out = jQuery( '<div></div>' );
		if ( state.site_url ) {
			$out.append(
				jQuery(
					'<div class="notice notice-warning inline"></div>'
				).append(
					jQuery( '<p></p>' ).text(
						__(
							'This replacement changes the site address (siteurl or home). You may be logged out and the site may open only at the new address.',
							'import-export-by-rockstarlab'
						)
					)
				)
			);
		}
		const $table = jQuery(
			'<table class="widefat striped" style="margin-top:12px"></table>'
		);
		const headers = [
			__( 'Table', 'import-export-by-rockstarlab' ),
			__( 'Rows checked', 'import-export-by-rockstarlab' ),
			live
				? __( 'Rows changed', 'import-export-by-rockstarlab' )
				: __( 'Rows to change', 'import-export-by-rockstarlab' ),
			live
				? __( 'Matches replaced', 'import-export-by-rockstarlab' )
				: __( 'Matches to replace', 'import-export-by-rockstarlab' ),
			__( 'Notes', 'import-export-by-rockstarlab' ),
		];
		$table.append(
			jQuery( '<thead><tr></tr></thead>' )
				.find( 'tr' )
				.append(
					headers.map( ( h ) => jQuery( '<th></th>' ).text( h ) )
				)
				.end()
		);
		const $body = jQuery( '<tbody></tbody>' );
		( state.tables || [] ).forEach( ( t ) => {
			const notes = [];
			if ( t.warning ) {
				notes.push( t.warning );
			}
			if ( t.skipped ) {
				notes.push(
					sprintf(
						/* translators: %s: number of values. */
						_n(
							'%s value left unchanged (unreadable serialized data, a custom-serialized object or an encrypted secret).',
							'%s values left unchanged (unreadable serialized data, custom-serialized objects or encrypted secrets).',
							t.skipped,
							'import-export-by-rockstarlab'
						),
						Number( t.skipped ).toLocaleString()
					)
				);
			}
			if ( t.failed ) {
				notes.push(
					sprintf(
						/* translators: %s: number of rows. */
						__(
							'%s rows could not be saved.',
							'import-export-by-rockstarlab'
						),
						Number( t.failed ).toLocaleString()
					)
				);
			}
			if ( ! t.done ) {
				notes.push(
					__( 'Not finished.', 'import-export-by-rockstarlab' )
				);
			}
			$body.append(
				jQuery( '<tr></tr>' ).append(
					jQuery( '<td></td>' ).append(
						jQuery( '<code></code>' ).text( t.table )
					),
					jQuery( '<td></td>' ).text(
						Number( t.rows ).toLocaleString()
					),
					jQuery( '<td></td>' ).text(
						Number( live ? t.changed : t.matched ).toLocaleString()
					),
					jQuery( '<td></td>' ).text(
						Number( t.changes ).toLocaleString()
					),
					jQuery( '<td></td>' ).text( notes.join( ' ' ) )
				)
			);
		} );
		$out.append( $table.append( $body ) );

		if ( ! live && ( state.examples || [] ).length ) {
			$out.append(
				jQuery( '<h3></h3>' ).text(
					sprintf(
						/* translators: %s: number of examples. */
						__(
							'Examples (first %s)',
							'import-export-by-rockstarlab'
						),
						state.examples.length
					)
				)
			);
			const $list = jQuery(
				'<table class="widefat striped rsl-ie-sr-examples"></table>'
			);
			$list.append(
				jQuery( '<thead><tr></tr></thead>' )
					.find( 'tr' )
					.append(
						[
							__( 'Where', 'import-export-by-rockstarlab' ),
							__( 'Before', 'import-export-by-rockstarlab' ),
							__( 'After', 'import-export-by-rockstarlab' ),
						].map( ( h ) => jQuery( '<th></th>' ).text( h ) )
					)
					.end()
			);
			const $tb = jQuery( '<tbody></tbody>' );
			state.examples.forEach( ( e ) => {
				$tb.append(
					jQuery( '<tr></tr>' ).append(
						jQuery( '<td></td>' ).append(
							jQuery( '<code></code>' ).text(
								`${ e.table }.${ e.column }`
							),
							jQuery( '<br>' ),
							jQuery( '<small></small>' ).text( e.key )
						),
						jQuery(
							'<td style="word-break:break-all"></td>'
						).append( jQuery( '<code></code>' ).text( e.before ) ),
						jQuery(
							'<td style="word-break:break-all"></td>'
						).append( jQuery( '<code></code>' ).text( e.after ) )
					)
				);
			} );
			$out.append( $list.append( $tb ) );
		}
		this.$result.empty().append( $out ).prop( 'hidden', false );
	},
};

export default SearchReplace;
