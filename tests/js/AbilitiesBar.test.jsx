/**
 * The Abilities screen's one bar, rendered in jsdom: the review state, the
 * selection state, focus and what is spoken, and the summary's review link.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import AbilitiesApp from '../../assets/src/abilities/AbilitiesApp';
import { fetchAbilities } from '../../assets/src/abilities/api';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '@wordpress/icons', () => ( {} ) );
jest.mock( '../../assets/src/abilities/api', () => ( {
	fetchAbilities: jest.fn(),
	markAbilitiesReviewed: jest.fn( () => Promise.resolve( {} ) ),
	restoreUnreviewed: jest.fn( () => Promise.resolve( {} ) ),
	setAbilityEnabled: jest.fn( () => new Promise( () => {} ) ),
	setAbilitiesEnabledBulk: jest.fn( () => Promise.resolve( {} ) ),
} ) );

// The real package pulls in ESM-only dependencies Jest does not transform.
// Button and SelectControl render as their elements; the rest renders nothing.
jest.mock( '@wordpress/components', () => {
	const { createElement, useId } = jest.requireActual( 'react' );
	const Nothing = () => null;
	const Button = ( {
		children,
		label,
		onClick,
		className,
		variant,
		size,
		disabled,
	} ) =>
		createElement(
			'button',
			{
				type: 'button',
				onClick,
				className,
				disabled,
				'aria-label': label,
				'data-variant': variant,
				'data-size': size,
			},
			children
		);
	const SelectControl = ( { label, value, options, onChange, className } ) => {
		const id = useId();
		return createElement(
			'div',
			{ className },
			createElement( 'label', { htmlFor: id }, label ),
			createElement(
				'select',
				{
					id,
					value,
					onChange: ( event ) => onChange( event.target.value ),
				},
				options.map( ( option ) =>
					createElement(
						'option',
						{ key: option.value, value: option.value },
						option.label
					)
				)
			)
		);
	};
	const Snackbar = ( { children } ) =>
		createElement( 'div', { className: 'snackbar' }, children );
	return new Proxy(
		{ __esModule: true, Button, SelectControl, Snackbar },
		{ get: ( target, key ) => target[ key ] ?? Nothing }
	);
} );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
window.CSS ??= { escape: ( value ) => value };
// Reduced motion: a review updates at once, without a view transition.
window.matchMedia = ( query ) => ( {
	matches: query.includes( 'reduce' ),
	media: query,
	addEventListener: () => {},
	removeEventListener: () => {},
} );

const row = ( id, label, { enabled = false, isNew = false } = {} ) => ( {
	id,
	label,
	description: `${ label }.`,
	category: 'content',
	operation: 'read',
	source: 'albert',
	enabled,
	isNew,
	newSince: isNew ? 1000 : null,
	badges: [],
	annotations: [],
	lastUsed: null,
} );

const abilities = () => [
	row( 'albert/find-plugins', 'Find Plugins', { isNew: true } ),
	row( 'albert/find-posts', 'Find Posts', { enabled: true } ),
	row( 'albert/find-revisions', 'Find Revisions', { isNew: true } ),
	row( 'albert/find-users', 'Find Users', { enabled: true } ),
];

let container;
let root;

const frame = () =>
	act( () => new Promise( ( resolve ) => requestAnimationFrame( resolve ) ) );

const load = async ( search ) => {
	window.history.replaceState( null, '', `/wp-admin/admin.php${ search }` );
	fetchAbilities.mockResolvedValue( {
		abilities: abilities(),
		categories: [ { value: 'content', label: 'Content' } ],
		sources: [ { value: 'albert', label: 'Albert' } ],
		roles: [],
		policy: null,
	} );
	await act( async () => root.render( <AbilitiesApp /> ) );
};

beforeEach( () => {
	speak.mockClear();
	container = document.createElement( 'div' );
	document.body.append( container );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
} );

const bars = () => container.querySelectorAll( '.albert-abilities__bar' );
const barText = () => bars()[ 0 ]?.textContent;
const button = ( name, scope = container ) =>
	[ ...scope.querySelectorAll( 'button' ) ].find(
		( element ) => element.textContent === name
	);
const click = ( element ) => act( () => element.click() );
const rowBox = ( label ) =>
	container.querySelector( `table input[aria-label="Select ${ label }"]` );

test( 'the review list: the review state, then a selection, never both', async () => {
	await load( '?page=albert-abilities&review=new' );

	expect( bars() ).toHaveLength( 1 );
	expect( barText() ).toContain(
		'2 new abilities are switched off until you review them.'
	);
	expect( barText() ).toContain(
		'Switch on the ones you want assistants to use, then mark the rest as reviewed.'
	);
	expect(
		bars()[ 0 ].querySelector( 'svg' ).getAttribute( 'aria-hidden' )
	).toBe( 'true' );
	expect( button( 'Mark all as reviewed' ).dataset ).toMatchObject( {
		variant: 'secondary',
		size: 'small',
	} );
	expect( container.querySelector( '.notice-warning' ) ).toBeNull();
	expect( container.querySelector( '.notice-dismiss' ) ).toBeNull();
	expect(
		container.querySelector( '.albert-abilities__review-link' )
	).toBeNull();
	expect(
		container.querySelector( '.albert-abilities__summary' ).textContent
	).toContain( '2 new, to review' );

	click( rowBox( 'Find Plugins' ) );

	expect( bars() ).toHaveLength( 1 );
	expect( barText() ).toContain( '1 of 2 selected' );
	expect( barText() ).not.toContain( 'switched off' );
	expect( speak ).toHaveBeenLastCalledWith(
		'1 of 2 selected. Bulk actions are above the list.'
	);
	expect( button( 'Enable' ).dataset.variant ).toBe( 'secondary' );
	expect( button( 'Clear selection' ) ).toBeDefined();
	expect(
		container.querySelector( '.albert-data-views__count' ).textContent
	).not.toContain( 'selected' );
} );

test( 'after an action, focus goes to the bar, else a row, else the filter', async () => {
	await load( '?page=albert-abilities&review=new' );

	click( rowBox( 'Find Plugins' ) );
	click( button( 'Enable' ) );
	await frame();

	expect( container.querySelector( '.snackbar' ).textContent ).toBe(
		'1 ability enabled. 1 new ability marked as reviewed.'
	);
	expect( barText() ).toContain(
		'1 new ability is switched off until you review it.'
	);
	expect( document.activeElement ).toBe( button( 'Mark all as reviewed' ) );

	click( button( 'Mark all as reviewed' ) );
	await frame();

	expect( container.querySelector( '.snackbar' ).textContent ).toBe(
		'All new abilities reviewed.'
	);
	expect( bars() ).toHaveLength( 0 );
	expect(
		container.querySelector( '.albert-abilities__summary' ).textContent
	).not.toContain( 'new, to review' );
	// The row switched on here stays in the list until the page reloads.
	expect( document.activeElement.textContent ).toBe( 'Find Plugins' );
} );

test( 'with the list emptied, focus goes to the review filter', async () => {
	await load( '?page=albert-abilities&review=new' );

	click( rowBox( 'Find Plugins' ) );
	click( rowBox( 'Find Revisions' ) );
	click( button( 'Mark as reviewed' ) );
	await frame();

	expect( container.querySelector( '.snackbar' ).textContent ).toBe(
		'2 abilities marked as reviewed.'
	);
	expect( bars() ).toHaveLength( 0 );
	expect( document.activeElement ).toBe(
		container.querySelector( '.albert-abilities__review-filter select' )
	);
} );

test( 'a result without a review is spoken', async () => {
	await load( '?page=albert-abilities' );

	click( rowBox( 'Find Posts' ) );
	click( rowBox( 'Find Users' ) );
	expect( speak ).toHaveBeenLastCalledWith( '2 of 4 selected.' );

	click( button( 'Disable' ) );
	expect( speak ).toHaveBeenLastCalledWith( '2 abilities disabled.' );
	await frame();
	expect( bars() ).toHaveLength( 0 );
	expect( document.activeElement.textContent ).toBe( 'Find Plugins' );
} );

test( 'off the review list, the count is a link that sets the filter', async () => {
	await load( '?page=albert-abilities' );

	expect( bars() ).toHaveLength( 0 );
	const link = container.querySelector( '.albert-abilities__review-link' );
	expect( link.textContent ).toBe( '2 new, to review' );

	click( link );

	expect(
		container.querySelector( '.albert-abilities__review-link' )
	).toBeNull();
	expect( barText() ).toContain(
		'2 new abilities are switched off until you review them.'
	);
	expect(
		container.querySelector( '.albert-abilities__review-filter select' )
			.value
	).toBe( 'new' );
	expect( window.location.search ).toContain( 'review=new' );
} );

test( 'Enable all and Disable all are tertiary', async () => {
	await load( '?page=albert-abilities' );

	expect( button( 'Enable all' ).dataset.variant ).toBe( 'tertiary' );
	expect( button( 'Disable all' ).dataset.variant ).toBe( 'tertiary' );
} );
