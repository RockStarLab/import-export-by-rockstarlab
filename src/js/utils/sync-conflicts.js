/**
 * Content Sync: records that were not overwritten because they were changed on the receiving
 * site after the last sync (T-056). Renders the warning list and the "Push anyway" / "Pull anyway"
 * button in the sync dialog.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

const escapeHtml = ( text ) =>
	String( text ?? '' )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' )
		.replace( /'/g, '&#039;' );

/**
 * Conflicts of a sync response.
 *
 * @param {Object} response AJAX response.
 * @return {Array} Conflicts.
 */
export const responseConflicts = ( response ) => {
	const list = response?.data?.conflicts ?? response?.conflicts;
	return Array.isArray( list ) ? list.filter( Boolean ) : [];
};

/**
 * Selection for repeating the sync of the skipped records only.
 *
 * @param {string} direction   push or pull.
 * @param {Array}  conflicts   Conflicts.
 * @param {Object} postMapping Mapping used by the sync (local ID => remote ID).
 * @return {{postIds: number[], postMapping: Object}} IDs and mapping.
 */
export const conflictSelection = ( direction, conflicts, postMapping = {} ) => {
	const local = conflicts.map( ( c ) => parseInt( c.post_id, 10 ) );
	const remote = conflicts.map( ( c ) => parseInt( c.remote_id, 10 ) );
	const mapping = {};
	Object.keys( postMapping || {} ).forEach( ( key ) => {
		const value = postMapping[ key ];
		if ( 'push' === direction && local.includes( parseInt( key, 10 ) ) ) {
			mapping[ key ] = value;
		}
		if (
			'pull' === direction &&
			remote.includes( parseInt( value, 10 ) )
		) {
			mapping[ key ] = value;
		}
	} );
	return {
		postIds: ( 'push' === direction ? local : remote ).filter(
			( id ) => id > 0
		),
		postMapping: mapping,
	};
};

/**
 * HTML of the warning: the result message, one line per skipped record and the button.
 *
 * @param {string} direction push or pull.
 * @param {string} message   Result message (plain text).
 * @param {Array}  conflicts Conflicts.
 * @return {string} HTML.
 */
export const conflictsHtml = ( direction, message, conflicts ) => {
	const heading = sprintf(
		/* translators: %d: number of records */
		_n(
			'%d record was not overwritten because it was changed after the last sync:',
			'%d records were not overwritten because they were changed after the last sync:',
			conflicts.length,
			'import-export-by-rockstarlab'
		),
		conflicts.length
	);
	const items = conflicts
		.map(
			( c ) =>
				`<li class="rsl-ie-sync-conflict" data-post-id="${ parseInt(
					c.post_id,
					10
				) }"><strong>${ escapeHtml(
					c.title ||
						sprintf(
							/* translators: %d: post ID */
							__( 'ID %d', 'import-export-by-rockstarlab' ),
							parseInt( c.post_id, 10 )
						)
				) }</strong> (ID ${ parseInt( c.post_id, 10 ) }): ${ escapeHtml(
					c.message || ''
				) }</li>`
		)
		.join( '' );
	const button =
		'push' === direction
			? __( 'Push anyway', 'import-export-by-rockstarlab' )
			: __( 'Pull anyway', 'import-export-by-rockstarlab' );
	const hint =
		'push' === direction
			? __(
					'"Push anyway" replaces these records on the other site with the version from this site.',
					'import-export-by-rockstarlab'
			  )
			: __(
					'"Pull anyway" replaces these records on this site with the version from the other site.',
					'import-export-by-rockstarlab'
			  );
	return `<p>${ escapeHtml( message ) }</p>
		<p><strong>${ escapeHtml( heading ) }</strong></p>
		<ul class="rsl-ie-sync-conflicts">${ items }</ul>
		<p class="description">${ escapeHtml( hint ) }</p>
		<p><button type="button" class="button button-primary rsl-ie-sync-overwrite" data-direction="${ escapeHtml(
			direction
		) }">${ escapeHtml( button ) }</button></p>`;
};
