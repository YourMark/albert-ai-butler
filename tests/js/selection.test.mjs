import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	getActionsForSelection,
	getEligibleItems,
	getSelectableItems,
	getSelectAllState,
	getSelectedItems,
	nextSort,
	toggleAll,
	toggleId,
} from '../../assets/src/shared/data-views/selection.js';

const rows = [
	{ id: 'a', enabled: true, locked: false },
	{ id: 'b', enabled: false, locked: false },
	{ id: 'c', enabled: false, locked: true },
];

const actions = [
	{
		id: 'enable',
		supportsBulk: true,
		isEligible: ( item ) => ! item.enabled && ! item.locked,
	},
	{
		id: 'disable',
		supportsBulk: true,
		isEligible: ( item ) => item.enabled && ! item.locked,
	},
	{ id: 'open', supportsBulk: false },
];

const getItemId = ( item ) => item.id;

test( 'a row is selectable when any bulk action is eligible for it', () => {
	assert.deepEqual( getSelectableItems( rows, actions ).map( getItemId ), [
		'a',
		'b',
	] );
} );

test( 'nothing is selectable without bulk actions', () => {
	assert.deepEqual( getSelectableItems( rows, [ actions[ 2 ] ] ), [] );
	assert.deepEqual( getSelectableItems( rows, undefined ), [] );
} );

test( 'a bulk action without isEligible applies to every row', () => {
	assert.equal(
		getSelectableItems( rows, [ { id: 'x', supportsBulk: true } ] ).length,
		3
	);
} );

test( 'selected rows skip ids that are not selectable', () => {
	assert.deepEqual(
		getSelectedItems( rows, actions, [ 'a', 'c' ], getItemId ).map(
			getItemId
		),
		[ 'a' ]
	);
} );

test( 'only actions eligible for a selected row are offered', () => {
	assert.deepEqual(
		getActionsForSelection( actions, [ rows[ 1 ] ] ).map( ( a ) => a.id ),
		[ 'enable' ]
	);
	assert.deepEqual(
		getActionsForSelection( actions, rows.slice( 0, 2 ) ).map(
			( a ) => a.id
		),
		[ 'enable', 'disable' ]
	);
} );

test( 'a bulk action gets only the selected rows it applies to', () => {
	assert.deepEqual(
		getEligibleItems( actions[ 0 ], rows ).map( ( row ) => row.id ),
		[ 'b' ]
	);
	assert.deepEqual(
		getEligibleItems( { id: 'any' }, rows ).map( ( row ) => row.id ),
		[ 'a', 'b', 'c' ]
	);
} );

test( 'toggleId adds and removes', () => {
	assert.deepEqual( toggleId( [ 'a' ], 'b' ), [ 'a', 'b' ] );
	assert.deepEqual( toggleId( [ 'a', 'b' ], 'a' ), [ 'b' ] );
} );

test( 'select-all state is none, some or all', () => {
	assert.equal( getSelectAllState( [], [ 'a', 'b' ] ), 'none' );
	assert.equal( getSelectAllState( [ 'a' ], [ 'a', 'b' ] ), 'some' );
	assert.equal( getSelectAllState( [ 'b', 'a' ], [ 'a', 'b' ] ), 'all' );
} );

test( 'toggleAll selects the page, then clears only the page', () => {
	assert.deepEqual( toggleAll( [ 'a' ], [ 'a', 'b' ] ), [ 'a', 'b' ] );
	assert.deepEqual( toggleAll( [ 'x', 'a', 'b' ], [ 'a', 'b' ] ), [ 'x' ] );
} );

test( 'a header click flips the sorted column and sorts any other ascending', () => {
	const view = { sort: { field: 'label', direction: 'asc' } };
	assert.deepEqual( nextSort( view, 'label' ), {
		field: 'label',
		direction: 'desc',
	} );
	assert.deepEqual(
		nextSort( { sort: { field: 'label', direction: 'desc' } }, 'label' ),
		{ field: 'label', direction: 'asc' }
	);
	assert.deepEqual( nextSort( view, 'category' ), {
		field: 'category',
		direction: 'asc',
	} );
} );
