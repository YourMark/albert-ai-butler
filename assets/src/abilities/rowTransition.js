/**
 * Animate rows leaving the abilities list, with the browser's View Transitions.
 *
 * Every row in the container gets a `view-transition-name` for the length of
 * the transition, so a row that leaves fades out on its own and the rows under
 * it slide up into place. The class below on <html> scopes the styles
 * (admin-abilities.css) to this transition only, so WordPress's own view
 * transitions in wp-admin keep theirs. Without the API, under
 * `prefers-reduced-motion: reduce`, or behind the fly-in, the update just
 * happens.
 */
import { flushSync } from '@wordpress/element';

/**
 * Set on `<html>` during a transition. The CSS only applies under it.
 *
 * @type {string}
 */
export const SCOPE_CLASS = 'albert-row-transition';

// The latest transition, so an earlier one ending does not clear its names.
let latest = 0;
let named = [];

function clearNames() {
	named.forEach( ( row ) => {
		row.style.viewTransitionName = '';
	} );
	named = [];
}

/**
 * Run a state update that removes rows, animated where the browser can.
 *
 * @param {?Element} container Holds the rows, each marked `data-item-id`.
 * @param {Function} update    Synchronous state update, such as a `setItems` call.
 * @return {void}
 */
export function withRowTransition( container, update ) {
	const reduce = window.matchMedia?.(
		'(prefers-reduced-motion: reduce)'
	).matches;

	// Behind the fly-in the list is inert and dimmed, and the rows would be
	// drawn over the panel for the length of the transition.
	if (
		! container ||
		container.closest( '[inert]' ) ||
		reduce ||
		typeof document.startViewTransition !== 'function'
	) {
		update();
		return;
	}

	const run = ++latest;
	clearNames();
	named = [ ...container.querySelectorAll( '[data-item-id]' ) ];
	// The same element carries its name into the new state, so an index is
	// unique enough and needs no escaping.
	named.forEach( ( row, index ) => {
		row.style.viewTransitionName = `albert-row-${ index }`;
	} );
	document.documentElement.classList.add( SCOPE_CLASS );

	const transition = document.startViewTransition( () =>
		flushSync( update )
	);

	// `ready` rejects when the browser skips the transition; the update runs
	// anyway, and `finished` still settles.
	transition.ready.catch( () => {} );
	// An error thrown by the update rejects `finished` and is left to surface.
	transition.finished.finally( () => {
		if ( run !== latest ) {
			return;
		}
		clearNames();
		document.documentElement.classList.remove( SCOPE_CLASS );
	} );
}
