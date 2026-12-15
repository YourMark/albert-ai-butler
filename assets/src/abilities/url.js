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
// `review` is the list the summary line opens: one value at a time, held in
// an array because a row can be in more than one list.
const FILTERS = {
	category: { multiple: false, operator: 'is' },
	operation: { multiple: false, operator: 'is' },
	source: { multiple: false, operator: 'is' },
	status: { multiple: false, operator: 'is' },
	review: { multiple: true, operator: 'isAny' },
};

const DEFAULT_SORT = { field: 'label', direction: 'asc' };

// The lists `review=` can name.
const REVIEW_LISTS = [ 'new', 'deprecated' ];

// `badges=` filtered by badge before 1.7.0; it is ignored and dropped now.
const RETIRED_KEYS = [ 'badges' ];

/**
 * Build the initial view by applying URL query overrides onto the default view.
 *
 * `review=` keeps its first known list only, so two lists never combine into
 * the rows that are in both, and an unknown one shows all abilities.
 *
 * @param {Object} defaultView The baseline view.
 * @return {Object} The view with URL-derived overrides applied.
 */
export function viewFromUrl( defaultView ) {
	const view = sharedViewFromUrl( defaultView, { filters: FILTERS } );
	const filters = ( view.filters || [] )
		.map( ( filter ) =>
			filter.field === 'review'
				? {
						...filter,
						value: filter.value
							.filter( ( list ) => REVIEW_LISTS.includes( list ) )
							.slice( 0, 1 ),
				  }
				: filter
		)
		.filter(
			( filter ) => filter.field !== 'review' || filter.value.length > 0
		);
	return { ...view, filters };
}

/**
 * Mirror the meaningful parts of the view into the URL.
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
		ownedKeys: RETIRED_KEYS,
	} );
}
