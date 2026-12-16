/**
 * Focus and ARIA state of the data views, rendered in jsdom.
 */
import { act } from 'react';
import { createRoot, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import { DataViews, focusItem } from '../../assets/src/shared/data-views';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

// The real package pulls in ESM-only dependencies Jest does not transform.
// Button is the one these tests press; every other component renders nothing.
jest.mock( '@wordpress/components', () => {
	const { createElement } = jest.requireActual( 'react' );
	const Nothing = () => null;
	const Button = ( { children, label, onClick, className, variant, size } ) =>
		createElement(
			'button',
			{
				type: 'button',
				onClick,
				className,
				'aria-label': label,
				'data-variant': variant,
				'data-size': size,
			},
			children
		);
	return new Proxy(
		{ __esModule: true, Button },
		{ get: ( target, key ) => target[ key ] ?? Nothing }
	);
} );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
// jsdom has no CSS.escape; the ids here need no escaping.
window.CSS ??= { escape: ( value ) => value };

const rows = [
	{ id: 'a', label: 'Alpha', description: 'First row' },
	{ id: 'b', label: 'Bravo', description: 'Second row' },
	{ id: 'c', label: 'Charlie', description: 'Third row' },
];

function NameCell( { item, OpenButton } ) {
	return (
		<div>
			<OpenButton item={ item }>
				<span>{ item.label }</span>
			</OpenButton>
			<span>{ item.description }</span>
		</div>
	);
}

const fields = [
	{ id: 'label', label: 'Name', render: NameCell },
	{ id: 'description', label: 'Description' },
];

const bulk = jest.fn();
const actions = [
	{ id: 'archive', label: 'Archive', supportsBulk: true, callback: bulk },
];

function Harness() {
	const [ view, setView ] = useState( {
		type: 'table',
		titleField: 'label',
		fields: [ 'description' ],
		sort: { field: 'label', direction: 'asc' },
		page: 1,
		perPage: 10,
	} );
	return (
		<DataViews
			data={ rows }
			fields={ fields }
			view={ view }
			onChangeView={ setView }
			actions={ actions }
			paginationInfo={ { totalItems: rows.length, totalPages: 1 } }
			onClickItem={ () => {} }
		>
			<DataViews.BulkActionToolbar />
			<DataViews.Layout />
			<DataViews.Footer />
		</DataViews>
	);
}

let container;
let root;

beforeEach( () => {
	speak.mockClear();
	bulk.mockClear();
	container = document.createElement( 'div' );
	document.body.append( container );
	root = createRoot( container );
	act( () => root.render( <Harness /> ) );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
} );

const click = ( element ) => act( () => element.click() );
const checkbox = ( name ) =>
	container.querySelector( `input[aria-label="${ name }"]` );
const bar = () =>
	container.querySelector( '[role="group"][aria-label="Bulk actions"]' );
const buttonNamed = ( name ) =>
	[ ...container.querySelectorAll( 'button' ) ].find(
		( button ) => button.textContent === name
	);

test( 'only the sorted column carries aria-sort', () => {
	const headers = [ ...container.querySelectorAll( 'th[scope="col"]' ) ];
	const sorted = headers.filter( ( th ) => th.hasAttribute( 'aria-sort' ) );
	expect( sorted ).toHaveLength( 1 );
	expect( sorted[ 0 ].getAttribute( 'aria-sort' ) ).toBe( 'ascending' );

	click( sorted[ 0 ].querySelector( 'button' ) );
	expect( sorted[ 0 ].getAttribute( 'aria-sort' ) ).toBe( 'descending' );
} );

test( 'the open button is named by the item name, not the whole cell', () => {
	const buttons = container.querySelectorAll(
		'th[scope="row"] .albert-data-views__title-button'
	);
	expect( [ ...buttons ].map( ( button ) => button.textContent ) ).toEqual( [
		'Alpha',
		'Bravo',
		'Charlie',
	] );
} );

test( 'selecting rows is spoken and sets the mixed state on Select all', () => {
	click( checkbox( 'Select Alpha' ) );
	expect( speak ).toHaveBeenLastCalledWith(
		'1 of 3 selected. Bulk actions are above the list.'
	);
	expect( checkbox( 'Select all' ).indeterminate ).toBe( true );
	expect( bar() ).not.toBeNull();

	click( checkbox( 'Select Bravo' ) );
	expect( speak ).toHaveBeenLastCalledWith( '2 of 3 selected.' );

	click( checkbox( 'Select Charlie' ) );
	expect( checkbox( 'Deselect all' ).checked ).toBe( true );
	expect( checkbox( 'Deselect all' ).indeterminate ).toBe( false );
} );

test( 'the bulk bar: x of y selected, secondary actions, Clear selection', () => {
	expect( bar() ).toBeNull();
	click( checkbox( 'Select Alpha' ) );

	expect( bar().querySelector( 'input' ) ).toBeNull();
	expect( bar().querySelector( '.albert-bulk-bar__count' ).textContent ).toBe(
		'1 of 3 selected'
	);
	expect( buttonNamed( 'Archive' ).dataset ).toMatchObject( {
		variant: 'secondary',
		size: 'small',
	} );
	expect( buttonNamed( 'Clear selection' ) ).toBeDefined();
	expect( bar().querySelector( 'button[aria-label="Cancel"]' ) ).toBeNull();
	expect(
		container.querySelector( '.albert-data-views__count' ).textContent
	).toBe( '3 items' );

	click( checkbox( 'Select all' ) );
	expect( bar().querySelector( '.albert-bulk-bar__count' ).textContent ).toBe(
		'3 of 3 selected'
	);

	click( buttonNamed( 'Clear selection' ) );
	expect( bar() ).toBeNull();
} );

test( 'a bulk action hands focus to Select all', async () => {
	click( checkbox( 'Select Alpha' ) );
	const archive = buttonNamed( 'Archive' );
	archive.focus();
	click( archive );
	expect( bulk ).toHaveBeenCalledWith( [ rows[ 0 ] ] );

	await act(
		() => new Promise( ( resolve ) => requestAnimationFrame( resolve ) )
	);
	expect( document.activeElement ).toBe( checkbox( 'Select all' ) );
} );

test( "focusItem focuses the row's open button, once a frame has passed", async () => {
	focusItem( 'b' );
	await act(
		() => new Promise( ( resolve ) => requestAnimationFrame( resolve ) )
	);
	expect( document.activeElement.textContent ).toBe( 'Bravo' );
	expect(
		document.activeElement.closest( '[data-item-id]' ).dataset.itemId
	).toBe( 'b' );
} );

test( 'the list layout leaves out a field that renders nothing for a row', () => {
	const listFields = [
		...fields,
		{
			id: 'flag',
			label: 'Flag',
			render: ( { item } ) => ( item.id === 'a' ? 'New' : null ),
		},
	];
	act( () =>
		root.render(
			<DataViews
				data={ rows }
				fields={ listFields }
				view={ {
					type: 'list',
					titleField: 'label',
					fields: [ 'flag' ],
					page: 1,
					perPage: 10,
				} }
				onChangeView={ () => {} }
				paginationInfo={ { totalItems: rows.length, totalPages: 1 } }
			>
				<DataViews.Layout />
			</DataViews>
		)
	);

	const labels = ( id ) =>
		[
			...container.querySelectorAll( `[data-item-id="${ id }"] dt` ),
		].map( ( dt ) => dt.textContent );
	expect( labels( 'a' ) ).toEqual( [ 'Flag' ] );
	expect( labels( 'b' ) ).toEqual( [] );
} );
