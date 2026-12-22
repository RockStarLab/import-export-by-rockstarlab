/**
 * Bring the top of a wizard back into view after a step change.
 *
 * Long steps are left scrolled down, so the next step would open in the middle. Does
 * nothing when the top is already visible.
 *
 * @param {string} selector Wizard wrapper.
 * @return {void}
 */
export default function scrollToWizard( selector ) {
	const wizard = document.querySelector( selector );
	if ( ! wizard ) {
		return;
	}
	const adminBar = document.getElementById( 'wpadminbar' );
	const barHeight =
		adminBar && getComputedStyle( adminBar ).position === 'fixed'
			? adminBar.offsetHeight
			: 0;
	const top = wizard.getBoundingClientRect().top;
	if ( top < barHeight ) {
		window.scrollTo( {
			top: Math.max( 0, top + window.scrollY - barHeight - 10 ),
			behavior: 'instant',
		} );
	}
}
