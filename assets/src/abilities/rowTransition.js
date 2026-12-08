/**
 * Animate rows leaving the abilities list, with the browser's View Transitions.
 *
 * Every visible row gets a `view-transition-name` from its ability id for the
 * length of the transition, so a row that leaves fades out on its own and the
 * rows under it slide up into place (see admin-abilities.css). Without the API,
 * or under `prefers-reduced-motion: reduce`, the update just happens.
 */
import { flushSync } from '@wordpress/element';

// A row in each layout, table, grid and list, in DataViews and in Albert's
// own data table.
const ROW = [
	'tr',
	'.dataviews-view-grid__card',
	'.dataviews-view-list__item-wrapper',
	'.albert-data-grid__card',
	'.albert-data-list__item',
].join( ', ' );

/**
 * Run a state update that removes rows, animated where the browser can.
 *
 * @param {Function} update Synchronous state update, such as a `setItems` call.
 * @return {void}
 */
export function withRowTransition( update ) {
	const reduce = window.matchMedia?.(
		'(prefers-reduced-motion: reduce)'
	).matches;

	if ( reduce || typeof document.startViewTransition !== 'function' ) {
		update();
		return;
	}

	const rows = [
		...document.querySelectorAll(
			'.albert-abilities__card .albert-ability-cell__id'
		),
	]
		.map( ( id ) => [ id.closest( ROW ), id.textContent ] )
		.filter( ( [ row ] ) => row );

	rows.forEach( ( [ row, id ] ) => {
		row.style.viewTransitionName = `albert-ability-${ window.CSS.escape(
			id
		) }`;
	} );

	const transition = document.startViewTransition( () =>
		flushSync( update )
	);

	// A skipped transition rejects; the update has run either way.
	transition.finished
		.catch( () => {} )
		.finally( () =>
			rows.forEach( ( [ row ] ) => {
				row.style.viewTransitionName = '';
			} )
		);
}
