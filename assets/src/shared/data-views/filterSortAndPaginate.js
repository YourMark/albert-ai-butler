/**
 * Field normalisation and the client-side data engine, with the same signature
 * and semantics as `filterSortAndPaginate` from `@wordpress/dataviews`.
 *
 * Kept free of WordPress imports so it runs under `node --test` as well as in
 * the bundle.
 */

/**
 * Fill in the defaults DataViews applies to a field definition.
 *
 * A field without `type` gets DataViews' "no type" defaults: sortable, not
 * hideable only when it says so, and not searched unless it opts in.
 *
 * @param {Array} fields Field definitions.
 * @return {Array} Normalised fields.
 */
export function normalizeFields( fields ) {
	return ( fields || [] ).map( ( field ) => {
		const getValue = field.getValue || ( ( { item } ) => item[ field.id ] );
		return {
			...field,
			label: field.label || field.id,
			header: field.header || field.label || field.id,
			getValue,
			enableSorting: field.enableSorting ?? true,
			enableHiding: field.enableHiding ?? true,
			enableGlobalSearch: field.enableGlobalSearch ?? false,
			sort: ( a, b, direction ) => {
				const aValue = getValue( { item: a } );
				const bValue = getValue( { item: b } );
				if ( field.sort ) {
					return field.sort( aValue, bValue, direction );
				}
				return compareValues( aValue, bValue, direction );
			},
		};
	} );
}

/**
 * DataViews' untyped sort: numeric when both values are numbers, otherwise a
 * locale-aware text compare.
 *
 * @param {*}      a         First value.
 * @param {*}      b         Second value.
 * @param {string} direction 'asc' or 'desc'.
 * @return {number} Comparator result.
 */
function compareValues( a, b, direction ) {
	if ( typeof a === 'number' && typeof b === 'number' ) {
		return direction === 'asc' ? a - b : b - a;
	}
	const left = String( a ?? '' );
	const right = String( b ?? '' );
	return direction === 'asc'
		? left.localeCompare( right )
		: right.localeCompare( left );
}

/**
 * Lower-case and strip diacritics, so "cafe" finds "Café" as DataViews does.
 *
 * @param {string} input Raw text.
 * @return {string} Comparable text.
 */
export function normalizeSearchInput( input = '' ) {
	return String( input )
		.trim()
		.toLowerCase()
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' );
}

// The operators these screens use, with DataViews' matching rules. A filter on
// any other operator is ignored, as DataViews ignores one a field cannot handle.
export const OPERATORS = {
	is: ( value, filterValue ) =>
		filterValue === undefined || filterValue === value,
	isNot: ( value, filterValue ) => filterValue !== value,
	isAny: ( value, filterValue ) => {
		if ( ! filterValue?.length ) {
			return true;
		}
		if ( Array.isArray( value ) ) {
			return filterValue.some( ( candidate ) =>
				value.includes( candidate )
			);
		}
		return typeof value === 'string' && filterValue.includes( value );
	},
	isNone: ( value, filterValue ) => {
		if ( ! filterValue?.length ) {
			return true;
		}
		if ( Array.isArray( value ) ) {
			return ! filterValue.some( ( candidate ) =>
				value.includes( candidate )
			);
		}
		return ! filterValue.includes( value );
	},
};

/**
 * Apply a view's search, filters, sort and page to the full dataset.
 *
 * @param {Array}  data   Every item.
 * @param {Object} view   The view: `search`, `filters`, `sort`, `page`, `perPage`.
 * @param {Array}  fields Field definitions.
 * @return {{data: Array, paginationInfo: {totalItems: number, totalPages: number}}}
 *         The visible page and the totals across all pages.
 */
export function filterSortAndPaginate( data, view, fields ) {
	if ( ! data ) {
		return { data: [], paginationInfo: { totalItems: 0, totalPages: 0 } };
	}

	const normalized = normalizeFields( fields );
	let result = [ ...data ];

	if ( view.search ) {
		const needle = normalizeSearchInput( view.search );
		const searchable = normalized.filter(
			( field ) => field.enableGlobalSearch
		);
		result = result.filter( ( item ) =>
			searchable.some( ( field ) => {
				const value = field.getValue( { item } );
				return ( Array.isArray( value ) ? value : [ value ] ).some(
					( entry ) =>
						normalizeSearchInput( String( entry ) ).includes(
							needle
						)
				);
			} )
		);
	}

	( view.filters || [] ).forEach( ( filter ) => {
		const field = normalized.find( ( { id } ) => id === filter.field );
		const matches = OPERATORS[ filter.operator ];
		if ( field && matches ) {
			result = result.filter( ( item ) =>
				matches( field.getValue( { item } ), filter.value )
			);
		}
	} );

	const sortField = view.sort?.field
		? normalized.find(
				( field ) =>
					field.enableSorting !== false &&
					field.id === view.sort.field
		  )
		: null;
	if ( sortField ) {
		result.sort( ( a, b ) =>
			sortField.sort( a, b, view.sort.direction ?? 'desc' )
		);
	}

	const totalItems = result.length;
	let totalPages = 1;
	if ( view.page !== undefined && view.perPage !== undefined ) {
		const start = ( view.page - 1 ) * view.perPage;
		totalPages = Math.ceil( totalItems / view.perPage );
		result = result.slice( start, start + view.perPage );
	}

	return { data: result, paginationInfo: { totalItems, totalPages } };
}
