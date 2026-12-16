/**
 * Selection rules for bulk actions, matching DataViews: an item is selectable
 * when at least one bulk action is eligible for it, and a bulk action is
 * offered when it is eligible for at least one selected item.
 *
 * Pure functions, so they run under `node --test`.
 */

/**
 * @param {Array} actions Action definitions.
 * @return {Array} The actions that apply to a selection.
 */
export function getBulkActions( actions ) {
	return ( actions || [] ).filter( ( action ) => action.supportsBulk );
}

/**
 * @param {Object} action An action.
 * @param {Object} item   A row.
 * @return {boolean} Whether the action may run on the row.
 */
function isEligible( action, item ) {
	return ! action.isEligible || action.isEligible( item );
}

/**
 * @param {Array} data    The rows on this page.
 * @param {Array} actions Action definitions.
 * @return {Array} The rows a bulk action can act on.
 */
export function getSelectableItems( data, actions ) {
	const bulk = getBulkActions( actions );
	return bulk.length === 0
		? []
		: data.filter( ( item ) =>
				bulk.some( ( action ) => isEligible( action, item ) )
		  );
}

/**
 * @param {Array}    data      The rows on this page.
 * @param {Array}    actions   Action definitions.
 * @param {Array}    selection Selected ids.
 * @param {Function} getItemId Row to id.
 * @return {Array} The selected rows that are still selectable.
 */
export function getSelectedItems( data, actions, selection, getItemId ) {
	return getSelectableItems( data, actions ).filter( ( item ) =>
		selection.includes( getItemId( item ) )
	);
}

/**
 * @param {Array} actions       Action definitions.
 * @param {Array} selectedItems Selected rows.
 * @return {Array} The bulk actions to offer for this selection.
 */
export function getActionsForSelection( actions, selectedItems ) {
	return getBulkActions( actions ).filter( ( action ) =>
		selectedItems.some( ( item ) => isEligible( action, item ) )
	);
}

/**
 * As in DataViews, a bulk action runs on the selected rows it applies to only.
 *
 * @param {Object} action        An action.
 * @param {Array}  selectedItems Selected rows.
 * @return {Array} The rows to pass to the action's callback.
 */
export function getEligibleItems( action, selectedItems ) {
	return selectedItems.filter( ( item ) => isEligible( action, item ) );
}

/**
 * @param {Array}  selection Selected ids.
 * @param {string} id        Id to flip.
 * @return {Array} The new selection.
 */
export function toggleId( selection, id ) {
	return selection.includes( id )
		? selection.filter( ( selected ) => selected !== id )
		: [ ...selection, id ];
}

/**
 * The "select all" checkbox state for the rows on this page.
 *
 * @param {Array} selection     Selected ids.
 * @param {Array} selectableIds Ids that can be selected on this page.
 * @return {string} 'all', 'some' or 'none'.
 */
export function getSelectAllState( selection, selectableIds ) {
	const count = selectableIds.filter( ( id ) =>
		selection.includes( id )
	).length;
	if ( count === 0 ) {
		return 'none';
	}
	return count === selectableIds.length ? 'all' : 'some';
}

/**
 * Select every selectable row on this page, or clear them when all already are.
 *
 * @param {Array} selection     Selected ids.
 * @param {Array} selectableIds Ids that can be selected on this page.
 * @return {Array} The new selection.
 */
export function toggleAll( selection, selectableIds ) {
	if ( getSelectAllState( selection, selectableIds ) === 'all' ) {
		return selection.filter( ( id ) => ! selectableIds.includes( id ) );
	}
	return [ ...new Set( [ ...selection, ...selectableIds ] ) ];
}

/**
 * Sort a field: a click on the sorted column flips its direction, a click on
 * any other column sorts it ascending.
 *
 * @param {Object} view    The current view.
 * @param {string} fieldId The column clicked.
 * @return {Object} The view's new `sort`.
 */
export function nextSort( view, fieldId ) {
	if ( view.sort?.field === fieldId ) {
		return {
			field: fieldId,
			direction: view.sort.direction === 'asc' ? 'desc' : 'asc',
		};
	}
	return { field: fieldId, direction: 'asc' };
}
