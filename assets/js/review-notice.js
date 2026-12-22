/* global ajaxurl, rslIeReviewNotice */

jQuery( function ( $ ) {
	var nonce = window.rslIeReviewNotice ? rslIeReviewNotice.nonce : '';
	var asked = false;

	$( document ).on( 'click', '.rsl-ie-review-dismiss', function ( e ) {
		// Allow anchor tags to open the link normally, but still dismiss
		if ( ! $( this ).is( 'a' ) ) {
			e.preventDefault();
		}

		$.post( ajaxurl, {
			action: 'rsl_ie_dismiss_review_notice',
			nonce: nonce,
			mode: $( this ).data( 'mode' ) || '',
		} );

		$( '#rsl-ie-review-notice' ).fadeOut( 350, function () {
			$( this ).remove();
		} );
	} );

	// An import or export finished on this screen: the server decides whether to ask.
	$( document ).on( 'ajaxSuccess', function ( e, xhr, options, response ) {
		var data = options && 'string' === typeof options.data ? options.data : '';
		if (
			asked ||
			$( '#rsl-ie-review-notice' ).length ||
			! /(^|&)action=(rsl_ie_)?(import_process_batch|export_process_batch|export_get_progress)(&|$)/.test( data ) ||
			! response ||
			! response.success ||
			! response.data ||
			'completed' !== response.data.status
		) {
			return;
		}
		asked = true;

		$.post( ajaxurl, {
			action: 'rsl_ie_review_notice_after_job',
			nonce: nonce,
		} ).done( function ( result ) {
			if ( result && result.success && result.data.html ) {
				$( 'body' ).append( result.data.html );
			}
		} );
	} );
} );
