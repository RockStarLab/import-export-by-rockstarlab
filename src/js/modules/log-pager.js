/**
 * Pages of the log tables (Recent trigger runs, Recent notifications).
 */
import Utils from './utils';

const LogPagerModule = {
	init() {
		jQuery( document ).on( 'click', '.rsl-ie-log-pager [data-go]', ( e ) =>
			this.load( jQuery( e.currentTarget ) )
		);
	},

	/**
	 * Load the page of the clicked button.
	 *
	 * @param {Object} $button Pager button.
	 */
	async load( $button ) {
		const $log = $button.closest( '.rsl-ie-log' );
		const page = Number( $button.data( 'go' ) );
		const forward =
			page > Number( $log.find( '[data-page]' ).data( 'page' ) );
		if ( $log.attr( 'aria-busy' ) === 'true' ) {
			return;
		}
		$log.attr( 'aria-busy', 'true' );
		try {
			const data = await Utils.ajax( $log.data( 'action' ), { page } );
			$log.find( 'tbody' ).html( data.rows );
			$log.find( '.rsl-ie-log-pager' ).remove();
			$log.append( data.pager );
			// Keep the keyboard focus on the pager after it was replaced.
			const $go = $log.find( '[data-go]' );
			const $same = $go.eq( forward ? 1 : 0 );
			( $same.prop( 'disabled' ) ? $go.not( $same ) : $same ).trigger(
				'focus'
			);
		} catch ( error ) {
			Utils.showNotice( error.message, 'error' );
		} finally {
			$log.removeAttr( 'aria-busy' );
		}
	},
};

export default LogPagerModule;
