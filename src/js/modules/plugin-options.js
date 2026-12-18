/**
 * Plugin Options Module
 *
 * Handles the Plugin Options settings page interactions.
 */

import Utils from './utils';
import FilePickerModule from './file-picker';

const PluginOptionsModule = {
	/**
	 * Initialize module.
	 */
	init() {
		this.initSettingsTransfer();

		if (
			! jQuery( '#rsl-ie-plugin-options' ).length &&
			! jQuery( '#rsl-ie-button-settings' ).length
		) {
			return;
		}

		this.bindEvents();
		this.initButtonLocationToggles();
	},

	/**
	 * Bind event handlers.
	 */
	bindEvents() {
		const $ = jQuery;

		// Toggle password visibility.
		$( document ).on( 'click', '.rsl-ie-toggle-password', function () {
			const targetId = $( this ).data( 'target' );
			const $input = $( `#${ targetId }` );
			const $icon = $( this ).find( '.dashicons' );

			if ( $input.attr( 'type' ) === 'password' ) {
				$input.attr( 'type', 'text' );
				$icon
					.removeClass( 'dashicons-visibility' )
					.addClass( 'dashicons-hidden' );
			} else {
				$input.attr( 'type', 'password' );
				$icon
					.removeClass( 'dashicons-hidden' )
					.addClass( 'dashicons-visibility' );
			}
		} );

		// Remove the stored key explicitly (the field itself is never pre-filled).
		$( document ).on( 'click', '.rsl-ie-remove-api-key', function () {
			if (
				! window.confirm( window.rslIeData.i18n.confirmRemoveApiKey )
			) {
				return;
			}
			$( '#rsl-ie-openai-api-key' ).val( '' );
			$( '#rsl-ie-settings-form' )
				.data( 'clearKey', 1 )
				.trigger( 'submit' );
		} );

		// Save settings.
		$( document ).on( 'submit', '#rsl-ie-settings-form', function ( e ) {
			e.preventDefault();

			const $form = $( this );
			const $submitBtn = $form.find( '.rsl-ie-save-settings' );
			const $status = $form.find( '.rsl-ie-settings-status' );

			$submitBtn.prop( 'disabled', true );
			$status.html( '<span class="spinner is-active"></span>' );

			$.ajax( {
				url: window.rslIeData.ajaxUrl,
				type: 'POST',
				data: {
					action: 'rsl_ie_settings_save',
					nonce: window.rslIeData.nonce,
					openai_api_key: $( '#rsl-ie-openai-api-key' ).val(),
					clear_key: $form.data( 'clearKey' ) ? 1 : '',
				},
			} )
				.done( function ( response ) {
					if ( response && response.success ) {
						$status.html(
							'<span class="rsl-ie-success-message"><span class="dashicons dashicons-yes-alt"></span> ' +
								( response.data && response.data.message
									? response.data.message
									: window.rslIeData.i18n.saved ) +
								'</span>'
						);
						setTimeout( function () {
							location.reload();
						}, 1500 );
					} else {
						const message =
							( response && response.message ) ||
							( response && response.data ) ||
							window.rslIeData.i18n.errorOccurred;

						$status.html(
							'<span class="rsl-ie-error-message"><span class="dashicons dashicons-warning"></span> ' +
								message +
								'</span>'
						);
						$submitBtn.prop( 'disabled', false );
					}
				} )
				.fail( function () {
					$status.html(
						'<span class="rsl-ie-error-message"><span class="dashicons dashicons-warning"></span> ' +
							window.rslIeData.i18n.errorOccurred +
							'</span>'
					);
					$submitBtn.prop( 'disabled', false );
				} );
		} );

		// Test the configured credential against the OpenAI API.
		$( document ).on( 'click', '.rsl-ie-test-api-key', function () {
			const $btn = $( this );
			const $result = $( '#rsl-ie-api-test-result' );
			const apiKey = ( $( '#rsl-ie-openai-api-key' ).val() || '' ).trim();

			$btn.prop( 'disabled', true );
			$result
				.html(
					'<div class="rsl-ie-info-box"><span class="spinner is-active"></span> ' +
						window.rslIeData.i18n.testingConnection +
						'</div>'
				)
				.show();

			Utils.ajax( 'test_openai_connection', { api_key: apiKey } )
				.then( function () {
					$result
						.empty()
						.append(
							$( '<div>' )
								.addClass( 'rsl-ie-info-box rsl-ie-success' )
								.text(
									window.rslIeData.i18n.connectionSuccessful
								)
						);
				} )
				.catch( function ( error ) {
					$result.empty().append(
						$( '<div>' )
							.addClass( 'rsl-ie-info-box rsl-ie-error' )
							.text(
								String(
									error || window.rslIeData.i18n.errorOccurred
								)
							)
					);
				} )
				.then( function () {
					$btn.prop( 'disabled', false );
				} );
		} );
	},

	/**
	 * Settings file: upload, preview the changes, then load them (Plugin Options → Settings).
	 * All texts come from the page (data-i18n) or the server; values are inserted as text.
	 */
	initSettingsTransfer() {
		const $ = jQuery;
		const $box = $( '#rsl-ie-settings-transfer' );

		if ( ! $box.length ) {
			return;
		}

		const i18n = $box.data( 'i18n' ) || {};
		const maxBytes = parseInt( $box.data( 'maxBytes' ), 10 ) || 0;
		const $file = $( '#rsl-ie-transfer-file' );
		const $replace = $( '#rsl-ie-transfer-replace' );
		const $upload = $( '#rsl-ie-transfer-upload' );
		const $spinner = $( '#rsl-ie-transfer-spinner' );
		const $message = $( '#rsl-ie-transfer-message' );
		const $preview = $( '#rsl-ie-transfer-preview' );

		const notice = function ( type, text ) {
			$message
				.empty()
				.append(
					$( '<div>' )
						.addClass( `notice notice-${ type } inline` )
						.append( $( '<p>' ).text( text ) )
				);
		};

		const busy = function ( on ) {
			$upload.prop( 'disabled', on );
			$preview.find( 'button' ).prop( 'disabled', on );
			$spinner.toggleClass( 'is-active', on );
		};

		const chosenFile = function () {
			const input = $file.get( 0 );
			return input && input.files && input.files[ 0 ]
				? input.files[ 0 ]
				: null;
		};

		const send = function ( action, extra ) {
			const file = chosenFile();
			const data = new FormData();
			data.append( 'action', action );
			data.append( 'settings_file', file );
			data.append( 'replace', $replace.is( ':checked' ) ? '1' : '' );
			Object.keys( extra || {} ).forEach( function ( key ) {
				data.append( key, extra[ key ] );
			} );
			return $.ajax( {
				url: window.rslIeData.ajaxUrl,
				type: 'POST',
				data,
				processData: false,
				contentType: false,
			} );
		};

		const errorText = function ( xhr ) {
			const body = xhr && xhr.responseJSON;
			return (
				( body && ( body.message || body.data?.message ) ) ||
				i18n.failed
			);
		};

		const renderTable = function ( data, withPasswords ) {
			const $table = $( '<table>' ).addClass(
				'widefat striped rsl-ie-transfer-table'
			);
			$table.append(
				$( '<thead>' ).append(
					$( '<tr>' )
						.append( $( '<th>' ).text( i18n.section ) )
						.append( $( '<th>' ).text( i18n.item ) )
						.append( $( '<th>' ).text( i18n.action ) )
						.append( $( '<th>' ).text( i18n.details ) )
				)
			);
			const $body = $( '<tbody>' );
			( data.rows || [] ).forEach( function ( row ) {
				const $details = $( '<td>' ).text( row.note || '' );
				if (
					withPasswords &&
					row.needs_password &&
					row.server_ref &&
					( row.action === 'add' || row.action === 'replace' )
				) {
					$details.append(
						$( '<div>' ).append(
							$( '<label>' )
								.text( i18n.password + ' ' )
								.append(
									$( '<input>' )
										.attr( {
											type: 'password',
											autocomplete: 'new-password',
											class: 'regular-text rsl-ie-transfer-password',
										} )
										.attr( 'data-ref', row.server_ref )
								)
						)
					);
				}
				if ( row.secret ) {
					$details.append(
						$( '<div>' )
							.text( i18n.token + ' ' )
							.append( $( '<code>' ).text( row.secret ) )
					);
				}
				$body.append(
					$( '<tr>' )
						.addClass( `rsl-ie-transfer-${ row.action }` )
						.append( $( '<td>' ).text( row.section_label || '' ) )
						.append( $( '<td>' ).text( row.name || '' ) )
						.append(
							$( '<td>' ).append(
								$( '<strong>' ).text( row.action_label || '' )
							)
						)
						.append( $details )
				);
			} );
			return $table.append( $body );
		};

		const sourceLine = function ( data ) {
			const source = data.source || {};
			if ( ! source.site_url ) {
				return null;
			}
			return $( '<p>' ).text(
				String( i18n.from || '' )
					.replace( '%1$s', source.site_url )
					.replace( '%2$s', data.created_at || '' )
			);
		};

		const showPreview = function ( data ) {
			$preview.empty();
			const rows = data.rows || [];
			if ( ! rows.length ) {
				notice( 'warning', i18n.nothing );
				return;
			}
			$message.empty();
			$preview
				.append( $( '<h3>' ).text( i18n.previewTitle ) )
				.append( sourceLine( data ) )
				.append( renderTable( data, true ) )
				.append(
					$( '<p>' )
						.append(
							$( '<button>' )
								.attr( {
									type: 'button',
									id: 'rsl-ie-transfer-apply',
								} )
								.addClass( 'button button-primary' )
								.text( i18n.apply )
						)
						.append( ' ' )
						.append(
							$( '<button>' )
								.attr( {
									type: 'button',
									id: 'rsl-ie-transfer-cancel',
								} )
								.addClass( 'button' )
								.text( i18n.cancel )
						)
				);
		};

		const showResult = function ( data ) {
			$preview
				.empty()
				.append( $( '<h3>' ).text( i18n.resultTitle ) )
				.append( sourceLine( data ) )
				.append( renderTable( data, false ) );
		};

		const preview = function () {
			const file = chosenFile();
			$preview.empty();
			if ( ! file ) {
				notice( 'error', i18n.chooseFile );
				return;
			}
			if ( maxBytes && file.size > maxBytes ) {
				notice( 'error', i18n.tooLarge );
				return;
			}
			busy( true );
			send( 'rsl_ie_settings_transfer_preview' )
				.done( function ( response ) {
					if ( response && response.success ) {
						showPreview( response.data || {} );
					} else {
						notice(
							'error',
							( response && response.message ) || i18n.failed
						);
					}
				} )
				.fail( function ( xhr ) {
					notice( 'error', errorText( xhr ) );
				} )
				.always( function () {
					busy( false );
				} );
		};

		$upload.on( 'click', preview );
		$file.on( 'change', function () {
			$preview.empty();
			$message.empty();
		} );
		$replace.on( 'change', function () {
			if ( $preview.find( '#rsl-ie-transfer-apply' ).length ) {
				preview();
			}
		} );

		$( document ).on( 'click', '#rsl-ie-transfer-cancel', function () {
			$preview.empty();
			$message.empty();
		} );

		$( document ).on( 'click', '#rsl-ie-transfer-apply', function () {
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( i18n.confirm ) ) {
				return;
			}
			const extra = {};
			$preview.find( '.rsl-ie-transfer-password' ).each( function () {
				const value = $( this ).val();
				if ( value ) {
					extra[ `server_passwords[${ $( this ).data( 'ref' ) }]` ] =
						value;
				}
			} );
			busy( true );
			send( 'rsl_ie_settings_transfer_apply', extra )
				.done( function ( response ) {
					if ( response && response.success ) {
						$message.empty();
						showResult( response.data || {} );
						$file.val( '' );
						FilePickerModule.refresh( $file.get( 0 ) );
					} else {
						notice(
							'error',
							( response && response.message ) || i18n.failed
						);
					}
				} )
				.fail( function ( xhr ) {
					notice( 'error', errorText( xhr ) );
				} )
				.always( function () {
					busy( false );
				} );
		} );
	},

	/**
	 * Initialize group-level toggle controls for the button settings page.
	 */
	initButtonLocationToggles() {
		const $ = jQuery;
		const $page = $( '#rsl-ie-button-settings' );

		if ( ! $page.length ) {
			return;
		}

		const updateToggleState = function ( $group, inputName ) {
			const $items = $group.find(
				`input[type="checkbox"][name="${ inputName }"]`
			);
			const $toggle = $group.find(
				`input[type="checkbox"][data-rsl-ie-toggle-group="${ inputName }"]`
			);

			if ( ! $items.length || ! $toggle.length ) {
				return;
			}

			const checkedCount = $items.filter( ':checked' ).length;

			$toggle
				.prop( 'checked', checkedCount === $items.length )
				.prop(
					'indeterminate',
					checkedCount > 0 && checkedCount < $items.length
				);
		};

		const updateAllToggleStates = function () {
			$page.find( '.rsl-ie-button-location-group' ).each( function () {
				const $group = $( this );
				updateToggleState( $group, 'export_button_locations[]' );
				updateToggleState( $group, 'sync_button_locations[]' );
			} );
		};

		updateAllToggleStates();

		$( document ).on(
			'change',
			'#rsl-ie-button-settings [data-rsl-ie-toggle-group]',
			function () {
				const $toggle = $( this );
				const inputName = $toggle.attr( 'data-rsl-ie-toggle-group' );
				const $group = $toggle.closest(
					'.rsl-ie-button-location-group'
				);

				$group
					.find( `input[type="checkbox"][name="${ inputName }"]` )
					.prop( 'checked', $toggle.prop( 'checked' ) );

				updateToggleState( $group, inputName );
			}
		);

		$( document ).on(
			'change',
			'#rsl-ie-button-settings input[name="export_button_locations[]"], #rsl-ie-button-settings input[name="sync_button_locations[]"]',
			function () {
				const $item = $( this );
				updateToggleState(
					$item.closest( '.rsl-ie-button-location-group' ),
					$item.attr( 'name' )
				);
			}
		);
	},
};

export default PluginOptionsModule;
