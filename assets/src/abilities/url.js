/**
 * URL <-> DataViews view synchronisation for the Abilities screen.
 *
 * The `page=albert-abilities` arg (and any other params already present) are
 * left untouched; see ../shared/urlState.js for what these two functions
 * actually do.
 */
import {
	viewFromUrl as sharedViewFromUrl,
	syncViewToUrl as sharedSyncViewToUrl,
	openIdFromUrl,
} from '../shared/urlState';

export { openIdFromUrl };

// The filterable fields and how each one's value serialises. Mirrors the
// filterBy config in fields.js — keep the two in sync if a filter is added.
// The list (`review`) is not here: it has its own rules, below.
const FILTERS = {
	category: { multiple: false, operator: 'is' },
	operation: { multiple: false, operator: 'is' },
	source: { multiple: false, operator: 'is' },
	status: { multiple: false, operator: 'is' },
	badges: { multiple: true, operator: 'isAny' },
};

const DEFAULT_SORT = { field: 'label', direction: 'asc' };

// The lists the summary line opens, as `review=…`. One at a time.
const LIST_PARAM = 'review';
export const LISTS = [ 'new', 'deprecated' ];

/**
 * The view showing one list, or all abilities with ''. Any other list goes,
 * so two never combine into the rows that are in both.
 *
 * @param {Object} view The view.
 * @param {string} list A value of {@see LISTS}, or ''.
 * @return {Object} The new view, on page 1.
 */
export function withList( view, list ) {
	const filters = ( view.filters || [] ).filter(
		( filter ) => filter.field !== 'review'
	);
	if ( list ) {
		filters.push( { field: 'review', operator: 'isAny', value: [ list ] } );
	}
	return { ...view, filters, page: 1 };
}

/**
 * The list the view shows.
 *
 * @param {Object} view The view.
 * @return {string} A value of {@see LISTS}, or '' for all abilities.
 */
export function listOf( view ) {
	return (
		view.filters?.find( ( filter ) => filter.field === 'review' )
			?.value?.[ 0 ] ?? ''
	);
}

/**
 * The list the URL asks for: `review=…`, else the older `badges=deprecated`
 * that notifications and add-ons link with. Asked for both, review wins, so
 * the list is never the empty mix of two.
 *
 * @param {URLSearchParams} params The query.
 * @return {string} A value of {@see LISTS}, or ''.
 */
function listFromParams( params ) {
	const list = params.get( LIST_PARAM );
	if ( LISTS.includes( list ) ) {
		return list;
	}
	return ( params.get( 'badges' ) || '' )
		.split( ',' )
		.includes( 'deprecated' )
		? 'deprecated'
		: '';
}

/**
 * Build the initial view by applying URL query overrides onto the default view.
 *
 * @param {Object} defaultView The baseline view.
 * @return {Object} The view with URL-derived overrides applied.
 */
export function viewFromUrl( defaultView ) {
	const parsed = sharedViewFromUrl( defaultView, { filters: FILTERS } );
	// Deprecated is a list, not a badge to filter by: the badge filter keeps the rest.
	const view = {
		...parsed,
		filters: ( parsed.filters || [] )
			.map( ( filter ) =>
				filter.field === 'badges'
					? {
							...filter,
							value: filter.value.filter(
								( id ) => id !== 'deprecated'
							),
					  }
					: filter
			)
			.filter(
				( filter ) =>
					filter.field !== 'badges' || filter.value.length > 0
			),
	};
	const list = listFromParams(
		new URLSearchParams( window.location.search )
	);
	return list ? { ...withList( view, list ), page: view.page } : view;
}

/**
 * Mirror the meaningful parts of the view into the URL, the list as `review=`.
 *
 * @param {Object}      view   The current DataViews view.
 * @param {string|null} openId The ability whose detail panel is open, if any.
 * @return {void}
 */
export function syncViewToUrl( view, openId = null ) {
	sharedSyncViewToUrl( view, {
		filters: FILTERS,
		defaultSort: DEFAULT_SORT,
		openId,
	} );
	const url = new URL( window.location.href );
	url.searchParams.delete( LIST_PARAM );
	const list = listOf( view );
	if ( list ) {
		url.searchParams.set( LIST_PARAM, list );
	}
	window.history.replaceState( window.history.state, '', url );
}
