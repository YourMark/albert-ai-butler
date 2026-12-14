import { test } from 'node:test';
import assert from 'node:assert/strict';
import { filterSortAndPaginate } from '../../assets/src/shared/data-views/filterSortAndPaginate.js';

const items = [
	{
		id: 'a/one',
		label: 'Créer',
		category: 'content',
		used: 30,
		badges: [ 'pro' ],
	},
	{ id: 'a/two', label: 'Delete', category: 'users', used: 10, badges: [] },
	{
		id: 'b/three',
		label: 'apply',
		category: 'content',
		used: 20,
		badges: [ 'pro', 'beta' ],
	},
];

const fields = [
	{
		id: 'label',
		enableGlobalSearch: true,
		getValue: ( { item } ) => item.label,
	},
	{
		id: 'identifier',
		enableGlobalSearch: true,
		getValue: ( { item } ) => item.id,
	},
	{ id: 'category' },
	{ id: 'used', getValue: ( { item } ) => item.used },
	{
		id: 'badges',
		enableSorting: false,
		getValue: ( { item } ) => item.badges,
	},
];

const view = ( extra = {} ) => ( {
	search: '',
	filters: [],
	page: 1,
	perPage: 10,
	...extra,
} );
const ids = ( result ) => result.data.map( ( item ) => item.id );

test( 'returns everything with totals when nothing is applied', () => {
	const result = filterSortAndPaginate( items, view(), fields );
	assert.deepEqual( ids( result ), [ 'a/one', 'a/two', 'b/three' ] );
	assert.deepEqual( result.paginationInfo, { totalItems: 3, totalPages: 1 } );
} );

test( 'handles missing data like DataViews', () => {
	assert.deepEqual( filterSortAndPaginate( undefined, view(), fields ), {
		data: [],
		paginationInfo: { totalItems: 0, totalPages: 0 },
	} );
} );

test( 'search ignores case, accents and surrounding space', () => {
	assert.deepEqual(
		ids(
			filterSortAndPaginate(
				items,
				view( { search: '  CREER ' } ),
				fields
			)
		),
		[ 'a/one' ]
	);
} );

test( 'search reaches search-only fields but not unsearchable ones', () => {
	assert.deepEqual(
		ids(
			filterSortAndPaginate( items, view( { search: 'b/thr' } ), fields )
		),
		[ 'b/three' ]
	);
	assert.deepEqual(
		ids(
			filterSortAndPaginate( items, view( { search: 'users' } ), fields )
		),
		[]
	);
} );

test( 'is matches a single value', () => {
	const result = filterSortAndPaginate(
		items,
		view( {
			filters: [
				{ field: 'category', operator: 'is', value: 'content' },
			],
		} ),
		fields
	);
	assert.deepEqual( ids( result ), [ 'a/one', 'b/three' ] );
} );

test( 'isAny matches membership of an array value', () => {
	const result = filterSortAndPaginate(
		items,
		view( {
			filters: [
				{ field: 'badges', operator: 'isAny', value: [ 'beta' ] },
			],
		} ),
		fields
	);
	assert.deepEqual( ids( result ), [ 'b/three' ] );
} );

test( 'isAny with an empty value filters nothing', () => {
	const result = filterSortAndPaginate(
		items,
		view( {
			filters: [ { field: 'badges', operator: 'isAny', value: [] } ],
		} ),
		fields
	);
	assert.equal( result.data.length, 3 );
} );

test( 'isNot and isNone exclude', () => {
	const isNot = filterSortAndPaginate(
		items,
		view( {
			filters: [
				{ field: 'category', operator: 'isNot', value: 'content' },
			],
		} ),
		fields
	);
	assert.deepEqual( ids( isNot ), [ 'a/two' ] );
	const isNone = filterSortAndPaginate(
		items,
		view( {
			filters: [
				{ field: 'badges', operator: 'isNone', value: [ 'pro' ] },
			],
		} ),
		fields
	);
	assert.deepEqual( ids( isNone ), [ 'a/two' ] );
} );

test( 'filters on unknown fields or operators are ignored', () => {
	const result = filterSortAndPaginate(
		items,
		view( {
			filters: [
				{ field: 'nope', operator: 'is', value: 'x' },
				{ field: 'category', operator: 'between', value: 'x' },
			],
		} ),
		fields
	);
	assert.equal( result.data.length, 3 );
} );

test( 'sorts text with the locale and numbers numerically', () => {
	const asc = filterSortAndPaginate(
		items,
		view( { sort: { field: 'label', direction: 'asc' } } ),
		fields
	);
	assert.deepEqual( ids( asc ), [ 'b/three', 'a/one', 'a/two' ] );
	const desc = filterSortAndPaginate(
		items,
		view( { sort: { field: 'used', direction: 'desc' } } ),
		fields
	);
	assert.deepEqual( ids( desc ), [ 'a/one', 'b/three', 'a/two' ] );
} );

test( 'sorts descending when the direction is missing, as DataViews does', () => {
	const result = filterSortAndPaginate(
		items,
		view( { sort: { field: 'used' } } ),
		fields
	);
	assert.deepEqual( ids( result ), [ 'a/one', 'b/three', 'a/two' ] );
} );

test( 'does not sort on a field that opts out', () => {
	const result = filterSortAndPaginate(
		items,
		view( { sort: { field: 'badges', direction: 'asc' } } ),
		fields
	);
	assert.deepEqual( ids( result ), [ 'a/one', 'a/two', 'b/three' ] );
} );

test( 'paginates after filtering and reports totals across pages', () => {
	const result = filterSortAndPaginate(
		items,
		view( {
			page: 2,
			perPage: 2,
			sort: { field: 'used', direction: 'asc' },
		} ),
		fields
	);
	assert.deepEqual( ids( result ), [ 'a/one' ] );
	assert.deepEqual( result.paginationInfo, { totalItems: 3, totalPages: 2 } );
} );

test( 'does not mutate the input', () => {
	const copy = [ ...items ];
	filterSortAndPaginate(
		items,
		view( { sort: { field: 'used', direction: 'asc' } } ),
		fields
	);
	assert.deepEqual( items, copy );
} );
