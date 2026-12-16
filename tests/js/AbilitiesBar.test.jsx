/**
 * The Abilities screen's one bar, rendered in jsdom: the review state, the
 * selection state, focus and what is spoken, and the summary's review link.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import AbilitiesApp from '../../assets/src/abilities/AbilitiesApp';
import {
	fetchAbilities,
	restoreUnreviewed,
	setAbilityEnabled,
	setAbilitiesEnabledBulk,
} from '../../assets/src/abilities/api';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '@wordpress/icons', () => ( {} ) );
jest.mock( '../../assets/src/abilities/api', () => ( {
	fetchAbilities: jest.fn(),
	markAbilitiesReviewed: jest.fn( () => Promise.resolve( {} ) ),
	restoreUnreviewed: jest.fn( ( entries ) =>
		Promise.resolve( { restored: Object.keys( entries ).length } )
	),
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
	const SelectControl = ( {
		label,
		value,
		options,
		onChange,
		className,
	} ) => {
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
	const Snackbar = ( { children, actions = [], onRemove } ) =>
		createElement(
			'div',
			null,
			createElement( 'div', { className: 'snackbar' }, children ),
			actions.map( ( action ) =>
				createElement(
					'button',
					{
						key: action.label,
						type: 'button',
						onClick: action.onClick,
					},
					action.label
				)
			),
			createElement(
				'button',
				{ type: 'button', onClick: onRemove },
				'Close snackbar'
			)
		);
	const FormToggle = ( { checked, onChange, ...props } ) =>
		createElement( 'input', {
			type: 'checkbox',
			role: 'switch',
			checked,
			onChange,
			'aria-label': props[ 'aria-label' ],
		} );
	return new Proxy(
		{ __esModule: true, Button, SelectControl, Snackbar, FormToggle },
		{ get: ( target, key ) => target[ key ] ?? Nothing }
	);
} );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
// Icons::get( 'attention' ), as AbilitiesPage puts it on the page.
window.albertAbilities = {
	warningIcon:
		'<svg width="20" height="20" viewBox="0 0 20 20" aria-hidden="true" focusable="false"></svg>',
};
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

const load = async ( search, rows = abilities() ) => {
	window.history.replaceState( null, '', `/wp-admin/admin.php${ search }` );
	fetchAbilities.mockResolvedValue( {
		abilities: rows,
		categories: [ { value: 'content', label: 'Content' } ],
		sources: [ { value: 'albert', label: 'Albert' } ],
		roles: [],
		policy: null,
	} );
	await act( async () => root.render( <AbilitiesApp /> ) );
};

beforeEach( () => {
	speak.mockClear();
	setAbilitiesEnabledBulk.mockClear();
	restoreUnreviewed.mockClear();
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
const summary = () => container.querySelector( '.albert-abilities__summary' );
const current = () => summary().querySelector( '[aria-current="true"]' );
const links = () =>
	[ ...summary().querySelectorAll( 'a[href]' ) ].map(
		( a ) => a.textContent
	);
const link = ( text ) =>
	[ ...summary().querySelectorAll( 'a[href]' ) ].find(
		( a ) => a.textContent === text
	);
const statusSelect = () =>
	[ ...container.querySelectorAll( 'select' ) ].find(
		( select ) => select.labels[ 0 ]?.textContent === 'Filter by status'
	);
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
	expect( current().textContent ).toBe( '2 new, to review' );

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

test( 'after an action, focus goes to the bar, else a row, else the summary line', async () => {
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

test( 'with the list emptied, focus goes to the summary line', async () => {
	await load( '?page=albert-abilities&review=new' );

	click( rowBox( 'Find Plugins' ) );
	click( rowBox( 'Find Revisions' ) );
	click( button( 'Mark as reviewed' ) );
	await frame();

	expect( container.querySelector( '.snackbar' ).textContent ).toBe(
		'2 abilities marked as reviewed.'
	);
	expect( bars() ).toHaveLength( 0 );
	expect( document.activeElement ).toBe( summary() );

	// Nothing left to review: the list says so and offers every ability.
	const empty = container.querySelector( '.albert-abilities__empty' );
	expect( empty.textContent ).toContain( 'Nothing left to review.' );
	expect( empty.textContent ).not.toContain( 'No abilities match' );

	click( button( 'Show all abilities' ) );
	await frame();

	expect( container.querySelector( '.albert-abilities__empty' ) ).toBeNull();
	expect( current().textContent ).toBe( '4 registered' );
	expect( window.location.search ).not.toContain( 'review=' );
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

test( 'every summary count is a link that selects its Status in place', async () => {
	await load( '?page=albert-abilities' );

	expect( links() ).toEqual( [ '2 enabled', '2 new, to review' ] );
	expect( current().textContent ).toBe( '4 registered' );
	expect( bars() ).toHaveLength( 0 );

	click( link( '2 new, to review' ) );
	await frame();

	expect( current().textContent ).toBe( '2 new, to review' );
	expect( links() ).toEqual( [ '4 registered', '2 enabled' ] );
	expect( barText() ).toContain(
		'2 new abilities are switched off until you review them.'
	);
	expect( statusSelect().value ).toBe( '' );
	expect( window.location.search ).toContain( 'review=new' );
	expect( document.activeElement ).toBe( summary() );
	expect( speak ).toHaveBeenLastCalledWith( '2 abilities found.' );

	click( link( '2 enabled' ) );
	await frame();

	expect( current().textContent ).toBe( '2 enabled' );
	expect( statusSelect().value ).toBe( 'enabled' );
	expect( window.location.search ).not.toContain( 'review=' );
	expect( bars() ).toHaveLength( 0 );
	expect( speak ).toHaveBeenLastCalledWith( '2 abilities found.' );

	click( link( '4 registered' ) );
	await frame();

	expect( current().textContent ).toBe( '4 registered' );
	expect( statusSelect().value ).toBe( '' );
	expect( window.location.search ).not.toMatch( /status=|review=/ );
	expect( speak ).toHaveBeenLastCalledWith( '4 abilities found.' );
} );

test( 'the Status dropdown offers states only; a list combines with it', async () => {
	await load( '?page=albert-abilities&review=new&status=disabled' );

	expect(
		[ ...statusSelect().options ].map( ( option ) => option.textContent )
	).toEqual( [ 'All statuses', 'Enabled', 'Disabled' ] );
	expect(
		[ ...container.querySelectorAll( 'select option' ) ].filter(
			( option ) => /review|deprecated/i.test( option.textContent )
		)
	).toHaveLength( 0 );
	expect( statusSelect().value ).toBe( 'disabled' );
	expect( current().textContent ).toBe( '2 new, to review' );
	expect( barText() ).toContain( '2 new abilities' );
	expect( window.location.search ).toMatch( /review=new/ );
	expect( window.location.search ).toMatch( /status=disabled/ );
} );

test( 'an empty list says why and clears its filters', async () => {
	await load( '?page=albert-abilities&review=new&s=nothing-matches' );

	const empty = container.querySelector( '.albert-abilities__empty' );
	expect( empty.textContent ).toContain(
		'No abilities match search “nothing-matches”; List: New, to review.'
	);
	expect( bars() ).toHaveLength( 0 );
	expect( button( 'Clear filters' ).dataset ).toMatchObject( {
		variant: 'secondary',
		size: 'small',
	} );

	click( button( 'Clear filters' ) );
	await frame();

	expect( container.querySelector( '.albert-abilities__empty' ) ).toBeNull();
	expect( current().textContent ).toBe( '4 registered' );
	expect( speak ).toHaveBeenLastCalledWith( '4 abilities found.' );
	expect( document.activeElement ).toBe( summary() );
} );

test( 'an empty list names the Status filter as Status, not as its column', async () => {
	await load( '?page=albert-abilities&status=disabled&s=nothing-matches' );

	expect(
		container.querySelector( '.albert-abilities__empty' ).textContent
	).toContain(
		'No abilities match search “nothing-matches”; Status: Disabled.'
	);
} );

test( 'Enable all and Disable all are tertiary', async () => {
	await load( '?page=albert-abilities' );

	expect( button( 'Enable all' ).dataset.variant ).toBe( 'tertiary' );
	expect( button( 'Disable all' ).dataset.variant ).toBe( 'tertiary' );
} );

const withDeprecated = () => [
	...abilities(),
	{
		...row( 'albert/find-media', 'Find Media', { enabled: true } ),
		deprecated: { replacement: 'core/find-media' },
		badges: [ { id: 'deprecated', label: 'Deprecated', tone: 'warning' } ],
	},
];

test( 'a bulk change refreshes what the rows say about deprecation', async () => {
	await load( '?page=albert-abilities', withDeprecated() );
	expect( links() ).toContain( '1 deprecated' );

	// The server only says an ability is deprecated once it is switched on.
	const fresh = withDeprecated().map( ( item ) =>
		item.id === 'albert/find-plugins'
			? {
					...item,
					enabled: true,
					deprecated: { replacement: 'core/find-plugins' },
			  }
			: item
	);
	fetchAbilities.mockResolvedValueOnce( {
		abilities: fresh,
		categories: [],
		sources: [],
		roles: [],
		policy: null,
	} );

	click( rowBox( 'Find Plugins' ) );
	await act( async () => button( 'Enable' ).click() );
	await frame();

	expect( links() ).toContain( '2 deprecated' );
	expect( links() ).toContain( '1 new, to review' );
} );

test( 'the deprecated count opens its list', async () => {
	await load( '?page=albert-abilities', withDeprecated() );

	click( link( '1 deprecated' ) );
	await frame();

	expect( current().textContent ).toBe( '1 deprecated' );
	expect( window.location.search ).toContain( 'review=deprecated' );
	expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 1 );
	expect( bars() ).toHaveLength( 0 );
	expect(
		[ ...container.querySelectorAll( 'select option' ) ].filter(
			( option ) => /deprecated|review/i.test( option.textContent )
		)
	).toHaveLength( 0 );

	click( link( '2 new, to review' ) );
	await frame();

	expect( current().textContent ).toBe( '2 new, to review' );
	expect( links() ).toContain( '1 deprecated' );
	expect( window.location.search ).toContain( 'review=new' );
} );

test( 'a link naming both lists opens the review list; badges= is ignored', async () => {
	await load(
		'?page=albert-abilities&review=new,deprecated&badges=deprecated',
		withDeprecated()
	);

	expect( current().textContent ).toBe( '2 new, to review' );
	expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 2 );
	expect( container.querySelector( '.albert-abilities__empty' ) ).toBeNull();
	expect( barText() ).toContain( '2 new abilities' );
	expect( window.location.search ).toContain( 'review=new' );
	expect( window.location.search ).not.toMatch( /deprecated|badges=/ );
} );

test( 'badges=deprecated is ignored like any other badges= value', async () => {
	await load( '?page=albert-abilities&badges=deprecated', withDeprecated() );

	expect( current().textContent ).toBe( '5 registered' );
	expect( window.location.search ).not.toContain( 'badges=' );
} );

test( 'badges label rows; there is no badge filter and an old badges= link is ignored', async () => {
	const rows = abilities();
	rows[ 1 ] = {
		...rows[ 1 ],
		badges: [
			{ id: 'custom-access', label: 'Custom access', tone: 'info' },
		],
	};
	await load( '?page=albert-abilities&badges=custom-access', rows );

	expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 4 );
	expect( window.location.search ).not.toContain( 'badges=' );
	expect(
		[ ...container.querySelectorAll( 'select' ) ].filter( ( select ) =>
			/badge/i.test( select.labels[ 0 ]?.textContent )
		)
	).toHaveLength( 0 );
	expect(
		container.querySelector(
			'[data-item-id="albert/find-posts"] .albert-badge'
		).textContent
	).toBe( 'Custom access' );
} );

const snackbar = () => container.querySelector( '.snackbar' );
const toggle = ( label ) =>
	container.querySelector( `input[aria-label="${ label } enabled"]` );

test( 'a bulk action changes only the rows it applies to', async () => {
	await load( '?page=albert-abilities' );

	click( rowBox( 'Find Plugins' ) );
	click( rowBox( 'Find Posts' ) );
	click( button( 'Enable' ) );

	expect( setAbilitiesEnabledBulk ).toHaveBeenLastCalledWith(
		[ 'albert/find-plugins' ],
		true
	);
	expect( snackbar().textContent ).toBe(
		'1 ability enabled. 1 new ability marked as reviewed.'
	);
	await frame();

	click( rowBox( 'Find Revisions' ) );
	click( rowBox( 'Find Users' ) );
	click( button( 'Disable' ) );

	// The new, switched-off row is left alone: not sent, not reviewed.
	expect( setAbilitiesEnabledBulk ).toHaveBeenLastCalledWith(
		[ 'albert/find-users' ],
		false
	);
	expect( speak ).toHaveBeenLastCalledWith( '1 ability disabled.' );
	expect( current().textContent ).toBe( '4 registered' );
	expect( links() ).toContain( '1 new, to review' );
} );

test( 'a later change takes the Undo of an earlier review away', async () => {
	await load( '?page=albert-abilities' );

	click( rowBox( 'Find Plugins' ) );
	click( button( 'Mark as reviewed' ) );
	await frame();
	expect( snackbar().textContent ).toBe(
		'“Find Plugins” marked as reviewed.'
	);

	act( () => toggle( 'Find Plugins' ).click() );

	expect( toggle( 'Find Plugins' ).checked ).toBe( true );
	expect( snackbar() ).toBeNull();
} );

test( 'a review that empties the last page goes back a page', async () => {
	const rows = Array.from( { length: 21 }, ( _, index ) =>
		row(
			`albert/ability-${ String( index ).padStart( 2, '0' ) }`,
			`Ability ${ String( index ).padStart( 2, '0' ) }`,
			{ isNew: true }
		)
	);
	await load( '?page=albert-abilities&review=new&paged=2', rows );

	expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 1 );

	click( rowBox( 'Ability 20' ) );
	click( button( 'Mark as reviewed' ) );
	await frame();

	expect( container.querySelector( '.albert-abilities__empty' ) ).toBeNull();
	expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 20 );
	expect( window.location.search ).not.toContain( 'paged=' );
} );

test( 'the row header is the name; the id and description are a cell of their own', async () => {
	await load( '?page=albert-abilities' );

	const posts = container.querySelector(
		'[data-item-id="albert/find-posts"]'
	);
	expect( posts.querySelector( 'th[scope="row"]' ).textContent ).toBe(
		'Find Posts'
	);
	expect(
		posts.querySelector( 'td.albert-data-table__details' ).textContent
	).toBe( 'albert/find-postsFind Posts.' );
	expect(
		[ ...container.querySelectorAll( 'thead th' ) ].map(
			( th ) => th.textContent
		)
	).toContain( 'Description' );
} );

test( 'a modified click on a summary count is left to the browser', async () => {
	await load( '?page=albert-abilities' );

	// Seen last, then stopped: jsdom cannot follow the link.
	let prevented;
	const stop = ( event ) => {
		prevented = event.defaultPrevented;
		event.preventDefault();
	};
	window.addEventListener( 'click', stop );

	for ( const modifier of [ 'metaKey', 'ctrlKey', 'shiftKey', 'altKey' ] ) {
		act( () => {
			link( '2 enabled' ).dispatchEvent(
				new window.MouseEvent( 'click', {
					bubbles: true,
					cancelable: true,
					[ modifier ]: true,
				} )
			);
		} );
		expect( prevented ).toBe( false );
		expect( current().textContent ).toBe( '4 registered' );
	}

	window.removeEventListener( 'click', stop );
} );

test( 'a count stays one element as its list shows, without a link', async () => {
	await load( '?page=albert-abilities' );

	const enabled = link( '2 enabled' );
	click( enabled );
	await frame();

	expect( current() ).toBe( enabled );
	expect( enabled.hasAttribute( 'href' ) ).toBe( false );
} );

test( 'a new filter lists a switched row as it is now, so counts and list agree', async () => {
	await load( '?page=albert-abilities' );

	act( () => toggle( 'Find Plugins' ).click() );
	expect( links() ).toContain( '3 enabled' );

	click( link( '3 enabled' ) );
	await frame();

	expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 3 );
	expect( speak ).toHaveBeenLastCalledWith( '3 abilities found.' );
} );

test( 'a switched row stays in the review list until the list changes', async () => {
	await load( '?page=albert-abilities&review=new' );

	act( () => toggle( 'Find Plugins' ).click() );
	expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 2 );

	act( () => {
		statusSelect().value = 'enabled';
		statusSelect().dispatchEvent(
			new window.Event( 'change', { bubbles: true } )
		);
	} );
	expect( container.querySelectorAll( 'tbody tr' ) ).toHaveLength( 0 );
} );

test( 'a kept new row switched back is new again, to review', async () => {
	await load( '?page=albert-abilities&review=new' );

	act( () => toggle( 'Find Plugins' ).click() );
	expect( snackbar().textContent ).toContain( 'switched on' );

	setAbilityEnabled.mockImplementationOnce( () =>
		Promise.resolve( abilities()[ 0 ] )
	);
	await act( async () => toggle( 'Find Plugins' ).click() );

	expect( toggle( 'Find Plugins' ).checked ).toBe( false );
	expect( snackbar() ).toBeNull();
	expect( speak ).toHaveBeenCalledWith(
		'“Find Plugins” is back as it was, and new again, to review.'
	);
	expect( restoreUnreviewed ).toHaveBeenCalledWith( {
		'albert/find-plugins': 1000,
	} );
	expect( current().textContent ).toBe( '2 new, to review' );
} );

test( 'when the server puts back fewer than asked, the rows load again', async () => {
	await load( '?page=albert-abilities' );
	restoreUnreviewed.mockImplementationOnce( () =>
		Promise.resolve( { restored: 0 } )
	);
	setAbilityEnabled.mockImplementationOnce( () =>
		Promise.resolve( { ...abilities()[ 0 ], enabled: true, isNew: false } )
	);
	const loads = fetchAbilities.mock.calls.length;

	await act( async () => toggle( 'Find Plugins' ).click() );
	await act( async () => button( 'Undo' ).click() );

	expect( fetchAbilities.mock.calls.length ).toBe( loads + 1 );
} );

test( 'Undo waits for the switch it undoes, and a late answer does not win', async () => {
	let answer;
	setAbilityEnabled.mockImplementationOnce(
		() => new Promise( ( resolve ) => ( answer = resolve ) )
	);
	await load( '?page=albert-abilities' );

	act( () => toggle( 'Find Plugins' ).click() );
	click( button( 'Undo' ) );

	expect( toggle( 'Find Plugins' ).checked ).toBe( false );
	expect( links() ).toContain( '2 new, to review' );
	expect( setAbilitiesEnabledBulk ).not.toHaveBeenCalled();
	expect( speak ).toHaveBeenLastCalledWith(
		'Undone: “Find Plugins” switched on and marked as reviewed.'
	);
	await frame();
	expect( document.activeElement ).toBe( summary() );

	await act( async () =>
		answer( {
			...abilities()[ 0 ],
			enabled: true,
			isNew: false,
			newSince: null,
		} )
	);

	expect( toggle( 'Find Plugins' ).checked ).toBe( false );
	expect( setAbilitiesEnabledBulk ).toHaveBeenCalledWith(
		[ 'albert/find-plugins' ],
		false
	);
	expect( restoreUnreviewed ).toHaveBeenCalledWith( {
		'albert/find-plugins': 1000,
	} );
} );

test( 'Undo of a review leaves the switches alone', async () => {
	await load( '?page=albert-abilities' );

	click( rowBox( 'Find Plugins' ) );
	click( button( 'Mark as reviewed' ) );
	await frame();
	await act( async () => button( 'Undo' ).click() );

	expect( setAbilitiesEnabledBulk ).not.toHaveBeenCalled();
	expect( restoreUnreviewed ).toHaveBeenCalledWith( {
		'albert/find-plugins': 1000,
	} );
	expect( links() ).toContain( '2 new, to review' );
} );

test( 'closing the snackbar puts focus on the summary line', async () => {
	await load( '?page=albert-abilities' );

	click( rowBox( 'Find Plugins' ) );
	click( button( 'Mark as reviewed' ) );
	await frame();
	button( 'Close snackbar' ).focus();
	click( button( 'Close snackbar' ) );
	await frame();

	expect( snackbar() ).toBeNull();
	expect( document.activeElement ).toBe( summary() );
} );

test( 'the bell hears what this screen resolved', async () => {
	const heard = [];
	const listen = ( event ) => heard.push( event.detail );
	document.addEventListener( 'albert:notification', listen );
	await load( '?page=albert-abilities&review=new' );

	click( button( 'Mark all as reviewed' ) );
	await frame();
	click( button( 'Undo' ) );
	document.removeEventListener( 'albert:notification', listen );

	expect(
		heard.filter( ( detail ) => detail.id === 'abilities-to-review' )
	).toEqual( [
		{ id: 'abilities-to-review', resolved: false },
		{ id: 'abilities-to-review', resolved: true },
		{ id: 'abilities-to-review', resolved: false },
	] );
} );
