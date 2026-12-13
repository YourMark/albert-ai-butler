/**
 * Animate rows leaving the abilities list, with the browser's View Transitions.
 *
 * Every visible row gets a `view-transition-name` from its ability id for the
 * length of the transition, so a row that leaves fades out on its own and the
 * rows under it slide up into place. The `albert-row-transition` class on
 * <html> scopes the styles (admin-abilities.css) to this transition only, so
 * WordPress's own page transitions keep theirs. Without the API, under
 * `prefers-reduced-motion: reduce`, with the fly-in open or when no row
 * leaves, the update just happens.
 */
import { flushSync } from '@wordpress/element';

// A row in each layout: table, grid and list.
const ROW = [ 'tr', '.albert-data-grid__card', '.albert-data-list__item' ].join(
	', '
);

const SCOPE = 'albert-row-transition';

// Bumped per transition: a newer one skips the older, whose cleanup must not
// then undo the names and class the newer one set.
let latest = 0;

/**
 * Run a state update that removes rows, animated where the browser can.
 *
 * @param {Function} update  Synchronous state update, such as a `setItems` call.
 * @param {boolean}  leaving Whether rows leave the list on screen.
 * @return {void}
 */
export function withRowTransition( update, leaving = true ) {
	const reduce = window.matchMedia?.(
		'(prefers-reduced-motion: reduce)'
	).matches;

	// Under the fly-in the list is inert and dimmed, and the rows would be
	// drawn over the panel for the length of the transition.
	if (
		! leaving ||
		reduce ||
		typeof document.startViewTransition !== 'function' ||
		document.querySelector( '.albert-flyin' )
	) {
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
	document.documentElement.classList.add( SCOPE );
	const current = ++latest;

	const transition = document.startViewTransition( () =>
		flushSync( update )
	);

	// A skipped transition rejects `ready`; the update has run either way.
	transition.ready.catch( () => {} );
	transition.finished
		.catch( () => {} )
		.finally( () => {
			if ( current !== latest ) {
				return;
			}
			document.documentElement.classList.remove( SCOPE );
			rows.forEach( ( [ row ] ) => {
				row.style.viewTransitionName = '';
			} );
		} );
}
