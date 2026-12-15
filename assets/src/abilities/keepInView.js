/**
 * Keeps a row switched on or off in the filtered view it was switched in.
 *
 * A row that vanishes on a slip of the mouse takes focus and the chance to
 * notice with it (WCAG 3.2.2), so a row the active review list or Status
 * filter would now drop keeps filtering on its state from before the switch.
 * That lasts while the search, filters and sort stay as they are: any change
 * to them, Undo, or a review releases it.
 *
 * Pure, so the rules can be tested without the app.
 */
import { OPERATORS } from '../shared/data-views/filterSortAndPaginate.js';

/**
 * Nothing kept: the state to start from and to clear to.
 *
 * @type {{scope: string, rows: Object}}
 */
export const NOTHING_KEPT = { scope: '', rows: {} };

/**
 * The review field's value for a row: the lists it is in.
 *
 * @param {Object} row Ability row, or the state it is kept as.
 * @return {string[]} `'new'` while it awaits review, `'deprecated'` while it carries that badge.
 */
export const reviewValue = ( row ) => [
	...( row.isNew ? [ 'new' ] : [] ),
	...( ( row.badges || [] ).some( ( badge ) => badge.id === 'deprecated' )
		? [ 'deprecated' ]
		: [] ),
];

// A row with `change` applied. The server badges a deprecated ability only
// while it is switched on, so switching one off takes it off that list too.
function changed( row, change ) {
	const next = { ...row, ...change };
	return next.enabled
		? next
		: {
				...next,
				badges: ( next.badges || [] ).filter(
					( badge ) => badge.id !== 'deprecated'
				),
		  };
}

/**
 * The status field's value for a row.
 *
 * @param {Object} row Ability row, or the state it is kept as.
 * @return {string} 'enabled' or 'disabled'.
 */
export const statusValue = ( row ) => ( row.enabled ? 'enabled' : 'disabled' );

// The filters a switch or a review can change the answer of.
const LIVE = { review: reviewValue, status: statusValue };

/**
 * What a kept row belongs to: its view's search, filters and sort, not page or layout.
 *
 * @param {Object} view DataViews view.
 * @return {string} Scope key.
 */
export function scopeOf( view ) {
	return JSON.stringify( [
		view.search || '',
		view.filters || [],
		view.sort ?? null,
	] );
}

function passes( row, view ) {
	return ( view.filters || [] ).every( ( filter ) => {
		const matches = OPERATORS[ filter.operator ];
		return (
			! LIVE[ filter.field ] ||
			! matches ||
			matches( LIVE[ filter.field ]( row ), filter.value )
		);
	} );
}

// A kept set from another scope is stale, even before the app clears it.
function rowsIn( kept, view ) {
	return kept.scope === scopeOf( view ) ? kept.rows : {};
}

/**
 * Keep the rows the view would drop once `change` is applied to them.
 *
 * @param {Object} kept   Current kept state.
 * @param {Object} view   DataViews view the change is made in.
 * @param {Array}  rows   Rows as they are before the change.
 * @param {Object} change Keys the change sets on each row, e.g. `{ enabled }`.
 * @return {Object} New kept state.
 */
export function keep( kept, view, rows, change ) {
	const next = { ...rowsIn( kept, view ) };
	rows.forEach( ( row ) => {
		const was = next[ row.id ];
		if ( was ) {
			// Switched back to how it was: it filters as it is again.
			const now = changed( row, change );
			if ( was.isNew === now.isNew && was.enabled === now.enabled ) {
				delete next[ row.id ];
			}
			return;
		}
		if ( ! passes( row, view ) || passes( changed( row, change ), view ) ) {
			return;
		}
		next[ row.id ] = {
			isNew: row.isNew,
			enabled: row.enabled,
			newSince: row.newSince ?? null,
			badges: row.badges || [],
		};
	} );
	return { scope: scopeOf( view ), rows: next };
}

/**
 * Let rows filter as they are again.
 *
 * @param {Object}   kept Current kept state.
 * @param {string[]} ids  Row ids.
 * @return {Object} New kept state; the same object when none was kept.
 */
export function release( kept, ids ) {
	if ( ! ids.some( ( id ) => kept.rows[ id ] ) ) {
		return kept;
	}
	const rows = { ...kept.rows };
	ids.forEach( ( id ) => delete rows[ id ] );
	return { ...kept, rows };
}

/**
 * Whether a row is kept in this view.
 *
 * @param {Object} kept Current kept state.
 * @param {Object} view DataViews view.
 * @param {string} id   Row id.
 * @return {boolean} Whether it is.
 */
export function isKept( kept, view, id ) {
	return Boolean( rowsIn( kept, view )[ id ] );
}

/**
 * Kept new rows that switching to `enabled` returns to how they were, which
 * undoes their review too.
 *
 * @param {Object}  kept    Current kept state.
 * @param {Object}  view    DataViews view.
 * @param {Array}   rows    Rows being switched.
 * @param {boolean} enabled The state they are switched to.
 * @return {Object} `id => newSince` for each such row; empty when none.
 */
export function backToReview( kept, view, rows, enabled ) {
	const states = rowsIn( kept, view );
	return Object.fromEntries(
		rows
			.filter( ( row ) => {
				const was = states[ row.id ];
				return was?.isNew && was.enabled === enabled;
			} )
			.map( ( row ) => [ row.id, states[ row.id ].newSince ] )
	);
}

/**
 * Rows ready to filter: a kept row carries its kept state as `filterAs`.
 *
 * @param {Array}  items Ability rows.
 * @param {Object} kept  Current kept state.
 * @param {Object} view  DataViews view.
 * @return {Array} Rows; the same array when nothing is kept.
 */
export function applyFilterAs( items, kept, view ) {
	const rows = rowsIn( kept, view );
	if ( Object.keys( rows ).length === 0 ) {
		return items;
	}
	return items.map( ( row ) =>
		rows[ row.id ] ? { ...row, filterAs: rows[ row.id ] } : row
	);
}
