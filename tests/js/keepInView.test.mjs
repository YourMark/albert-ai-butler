import { test } from 'node:test';
import assert from 'node:assert/strict';
import { filterSortAndPaginate } from '../../assets/src/shared/data-views/filterSortAndPaginate.js';
import {
	NOTHING_KEPT,
	applyFilterAs,
	backToReview,
	keep,
	release,
	reviewValue,
	statusValue,
} from '../../assets/src/abilities/keepInView.js';

// The review and status fields as fields.js defines them.
const fields = [
	{ id: 'label', getValue: ( { item } ) => item.label },
	{
		id: 'review',
		getValue: ( { item } ) => reviewValue( item.filterAs ?? item ),
	},
	{
		id: 'status',
		getValue: ( { item } ) => statusValue( item.filterAs ?? item ),
	},
	{ id: 'category', getValue: ( { item } ) => item.category },
];

const items = [
	{ id: 'a', label: 'A', isNew: true, enabled: false, newSince: 100 },
	{ id: 'b', label: 'B', isNew: true, enabled: false, newSince: 200 },
	{ id: 'c', label: 'C', isNew: false, enabled: true, newSince: null },
];

const reviewView = {
	search: '',
	page: 1,
	perPage: 20,
	filters: [ { field: 'review', operator: 'isAny', value: [ 'new' ] } ],
};

const statusView = {
	search: '',
	page: 1,
	perPage: 20,
	filters: [ { field: 'status', operator: 'is', value: 'disabled' } ],
};

const switchOn = { enabled: true, isNew: false };

function visible( rows, kept, view ) {
	return filterSortAndPaginate(
		applyFilterAs( rows, kept, view ),
		view,
		fields
	).data.map( ( row ) => row.id );
}

function apply( rows, ids, change ) {
	return rows.map( ( row ) =>
		ids.includes( row.id ) ? { ...row, ...change } : row
	);
}

test( 'a row switched on the review page stays on it', () => {
	const kept = keep( NOTHING_KEPT, reviewView, [ items[ 0 ] ], switchOn );
	const after = apply( items, [ 'a' ], switchOn );
	assert.deepEqual( visible( after, kept, reviewView ), [ 'a', 'b' ] );
	assert.deepEqual( kept.rows.a, {
		isNew: true,
		enabled: false,
		newSince: 100,
		badges: [],
	} );
} );

test( 'a row switched on under Status: Disabled stays in view', () => {
	const kept = keep( NOTHING_KEPT, statusView, [ items[ 1 ] ], switchOn );
	const after = apply( items, [ 'b' ], switchOn );
	assert.deepEqual( visible( after, kept, statusView ), [ 'a', 'b' ] );
} );

test( 'only rows the view would drop are kept', () => {
	const all = { search: '', page: 1, perPage: 20, filters: [] };
	assert.deepEqual( keep( NOTHING_KEPT, all, items, switchOn ).rows, {} );

	const category = {
		...all,
		filters: [ { field: 'category', operator: 'is', value: 'x' } ],
	};
	assert.deepEqual(
		keep( NOTHING_KEPT, category, items, switchOn ).rows,
		{}
	);

	// C is already on, so switching it on keeps it out of Disabled anyway.
	assert.deepEqual(
		Object.keys( keep( NOTHING_KEPT, statusView, items, switchOn ).rows ),
		[ 'a', 'b' ]
	);
} );

test( 'Undo and Mark as reviewed release the row', () => {
	const kept = keep( NOTHING_KEPT, reviewView, [ items[ 0 ] ], switchOn );
	const released = release( kept, [ 'a' ] );
	const after = apply( items, [ 'a' ], switchOn );
	assert.deepEqual( visible( after, released, reviewView ), [ 'b' ] );
	assert.equal( release( released, [ 'a' ] ), released );
} );

test( 'a change of filter or search releases every row', () => {
	const kept = keep( NOTHING_KEPT, reviewView, [ items[ 0 ] ], switchOn );
	const after = apply( items, [ 'a' ], switchOn );

	const otherFilter = {
		...reviewView,
		filters: [ { field: 'status', operator: 'is', value: 'enabled' } ],
	};
	assert.deepEqual( visible( after, kept, otherFilter ), [ 'a', 'c' ] );

	const searched = { ...reviewView, search: 'A' };
	assert.equal( applyFilterAs( after, kept, searched ), after );

	assert.deepEqual(
		keep( kept, otherFilter, [], switchOn ).rows,
		{},
		'keeping in another view starts afresh'
	);
} );

test( 'paging keeps the row; a sort releases it', () => {
	const kept = keep( NOTHING_KEPT, reviewView, [ items[ 0 ] ], switchOn );
	const after = apply( items, [ 'a' ], switchOn );
	assert.deepEqual(
		visible( after, kept, { ...reviewView, perPage: 1 } ),
		[ 'a' ],
		'Paging lists it still.'
	);

	const sorted = {
		...reviewView,
		sort: { field: 'label', direction: 'desc' },
	};
	assert.deepEqual( visible( after, kept, sorted ), [ 'b' ] );
} );

test( 'switching a kept row back releases it', () => {
	const enabledView = {
		...statusView,
		filters: [ { field: 'status', operator: 'is', value: 'enabled' } ],
	};
	const switchOff = { enabled: false };
	const kept = keep( NOTHING_KEPT, enabledView, [ items[ 2 ] ], switchOff );
	assert.deepEqual( Object.keys( kept.rows ), [ 'c' ] );

	const off = apply( items, [ 'c' ], switchOff );
	assert.deepEqual(
		keep( kept, enabledView, [ off[ 2 ] ], { enabled: true } ).rows,
		{}
	);
} );

test( 'a new row switched back is due back on the review list', () => {
	const kept = keep( NOTHING_KEPT, reviewView, items, switchOn );
	const on = apply( items, [ 'a', 'b' ], switchOn );
	assert.deepEqual( backToReview( kept, reviewView, on, false ), {
		a: 100,
		b: 200,
	} );
	assert.deepEqual( backToReview( kept, reviewView, on, true ), {} );
	assert.deepEqual(
		backToReview( kept, { ...reviewView, search: 'x' }, on, false ),
		{}
	);
} );

test( 'a deprecated row switched off stays in the Deprecated list', () => {
	const deprecated = [ { id: 'deprecated', label: 'Deprecated' } ];
	const rows = [
		{
			id: 'd',
			label: 'D',
			isNew: false,
			enabled: true,
			badges: deprecated,
		},
		{ id: 'e', label: 'E', isNew: false, enabled: true, badges: [] },
	];
	const view = {
		search: '',
		page: 1,
		perPage: 20,
		filters: [
			{ field: 'review', operator: 'isAny', value: [ 'deprecated' ] },
		],
	};
	const off = { enabled: false, isNew: false };
	const kept = keep( NOTHING_KEPT, view, [ rows[ 0 ] ], off );
	// The server sends the row back without its badge once it is off.
	const after = apply( rows, [ 'd' ], { ...off, badges: [] } );
	assert.deepEqual( visible( after, kept, view ), [ 'd' ] );
	assert.deepEqual( visible( after, NOTHING_KEPT, view ), [] );

	// Switching it on again keeps its badge, so nothing needs keeping.
	assert.deepEqual(
		keep( NOTHING_KEPT, view, [ rows[ 0 ] ], switchOn ).rows,
		{}
	);
} );
