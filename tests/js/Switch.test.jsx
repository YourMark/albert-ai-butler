/**
 * Switch, rendered in jsdom: the row action, the dialog, the request, Undo and focus.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import AbilitiesApp from '../../assets/src/abilities/AbilitiesApp';
import {
	fetchAbilities,
	fetchSwitchOffer,
	restoreUnreviewed,
	setAbilityEnabled,
	setAbilitiesEnabledBulk,
	switchToReplacement,
} from '../../assets/src/abilities/api';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '@wordpress/icons', () => ( {} ) );
jest.mock( '../../assets/src/abilities/api', () => ( {
	fetchAbilities: jest.fn(),
	fetchSwitchOffer: jest.fn(),
	markAbilitiesReviewed: jest.fn( () => Promise.resolve( {} ) ),
	restoreUnreviewed: jest.fn( () => Promise.resolve( {} ) ),
	setAbilityEnabled: jest.fn( () => new Promise( () => {} ) ),
	setAbilitiesEnabledBulk: jest.fn( () => Promise.resolve( {} ) ),
	switchToReplacement: jest.fn(),
} ) );

// The real package pulls in ESM-only dependencies Jest does not transform.
jest.mock( '@wordpress/components', () => {
	const { createElement, useId } = jest.requireActual( 'react' );
	const Nothing = () => null;
	const Button = ( { children, label, onClick, className, variant } ) =>
		createElement(
			'button',
			{
				type: 'button',
				onClick,
				className,
				'aria-label': label,
				'data-variant': variant,
			},
			children
		);
	const Modal = ( { title, children } ) =>
		createElement(
			'div',
			{ role: 'dialog', className: 'modal' },
			createElement( 'h1', null, title ),
			children
		);
	const CheckboxControl = ( { label, help, checked, onChange } ) => {
		const id = useId();
		return createElement(
			'span',
			null,
			createElement( 'input', {
				id,
				type: 'checkbox',
				checked,
				onChange: ( event ) => onChange( event.target.checked ),
			} ),
			createElement( 'label', { htmlFor: id }, label ),
			help
		);
	};
	const Notice = ( { children } ) =>
		createElement( 'div', { className: 'notice' }, children );
	const Snackbar = ( { children, actions } ) =>
		createElement(
			'div',
			{ className: 'snackbar' },
			children,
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
		{
			__esModule: true,
			Button,
			Modal,
			CheckboxControl,
			Notice,
			Snackbar,
			FormToggle,
		},
		{ get: ( target, key ) => target[ key ] ?? Nothing }
	);
} );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
window.CSS ??= { escape: ( value ) => value };
window.matchMedia = ( query ) => ( {
	matches: query.includes( 'reduce' ),
	media: query,
	addEventListener: () => {},
	removeEventListener: () => {},
} );

const offer = ( extra = {} ) => ( {
	to: 'core/users-query',
	toLabel: 'Query Users',
	from: [
		{ id: 'albert/find-users', label: 'Find Users' },
		{ id: 'albert/view-user', label: 'View User' },
	],
	items: [
		{
			id: 'rules',
			label: 'Copy the rules of Find Users to Query Users',
			ability: 'Find Users',
			detail: 'Editors may not use it.',
			copy: true,
			checked: true,
			manual: [ 'Allow roles: Editor', 'Refuse everyone else' ],
		},
	],
	rulesNotCopied: null,
	...extra,
} );

const row = ( id, label, { enabled = true, deprecated = false } = {} ) => ( {
	id,
	label,
	description: `${ label }.`,
	category: 'user',
	operation: 'read',
	source: id.split( '/' )[ 0 ],
	enabled,
	isNew: false,
	newSince: null,
	badges: deprecated
		? [ { id: 'deprecated', label: 'Deprecated', tone: 'warning' } ]
		: [],
	deprecated: deprecated
		? { replacement: 'core/users-query', message: 'Deprecated.' }
		: null,
	switch: deprecated
		? { to: 'core/users-query', toLabel: 'Query Users' }
		: null,
	annotations: [],
	lastUsed: null,
	inputs: [],
} );

const abilities = () => [
	row( 'albert/find-users', 'Find Users', { deprecated: true } ),
	row( 'albert/view-user', 'View User', { deprecated: true } ),
	row( 'core/users-query', 'Query Users', { enabled: false } ),
];

// What the server answers a switch with.
const switched = ( rows, extra = {} ) => ( {
	abilities: rows,
	wasOn: false,
	notCarried: [],
	...extra,
} );

let container;
let root;

const frame = () =>
	act( () => new Promise( ( resolve ) => requestAnimationFrame( resolve ) ) );

const load = async ( rows = abilities() ) => {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=albert-abilities'
	);
	fetchAbilities.mockResolvedValue( {
		abilities: rows,
		categories: [ { value: 'user', label: 'Users' } ],
		sources: [],
		roles: [],
		policy: null,
	} );
	await act( async () => root.render( <AbilitiesApp /> ) );
};

const button = ( name, scope = document.body ) =>
	[ ...scope.querySelectorAll( 'button' ) ].find(
		( element ) => element.textContent === name
	);
const dialog = () => document.querySelector( '[role="dialog"].modal' );

// Opens the dialog from the first row and waits for the server's offer.
const openDialog = async ( served = offer() ) => {
	fetchSwitchOffer.mockResolvedValue( served );
	await act( async () =>
		button(
			'Switch to Query Users',
			container.querySelector( '.albert-row-actions' )
		).click()
	);
};

beforeEach( () => {
	setAbilitiesEnabledBulk.mockClear();
	restoreUnreviewed.mockClear();
	fetchSwitchOffer.mockReset();
	switchToReplacement.mockReset();
	container = document.createElement( 'div' );
	document.body.append( container );
	root = createRoot( container );
} );

afterEach( async () => {
	// Focus moves one or two frames later; let it, or it lands in the next test.
	await act( async () => {
		await new Promise( window.requestAnimationFrame );
		await new Promise( window.requestAnimationFrame );
	} );
	act( () => root.unmount() );
	container.remove();
} );

test( 'a deprecated row offers Switch as a tertiary action', async () => {
	await load();

	const actions = [ ...container.querySelectorAll( '.albert-row-actions' ) ];
	expect( actions ).toHaveLength( 2 );
	expect(
		button( 'Switch to Query Users', actions[ 0 ] ).dataset.variant
	).toBe( 'tertiary' );
} );

test( 'the dialog says what switches on and off, and what carries over', async () => {
	await load();
	await openDialog();

	expect( fetchSwitchOffer ).toHaveBeenCalledWith( 'albert/find-users' );
	expect( speak ).toHaveBeenCalledWith( 'Switch details loaded.' );
	const text = dialog().textContent;
	expect( dialog().querySelector( 'h1' ).textContent ).toBe(
		'Switch to Query Users'
	);
	expect( text ).toContain( 'Switches onQuery Users core/users-query' );
	expect( text ).toContain( 'Find Users albert/find-users' );
	expect( text ).toContain( 'View User albert/view-user' );
	expect( text ).toContain( 'Set these by hand' );
	expect( text ).toContain( 'Carries over' );
	// Checkboxes first, then what to set by hand, with what that means right under it.
	expect( text ).toContain(
		'Editors may not use it.Set these by handFind Users: Allow roles: Editor. Refuse everyone else.Until you set them, Query Users does not apply these rules.'
	);
	expect( dialog().querySelector( 'a' ) ).toBeNull();
	expect( dialog().querySelector( 'input' ).checked ).toBe( true );
	expect( text ).not.toContain( 'are not copied' );
	expect( button( 'Switch', dialog() ).dataset.variant ).toBe( 'primary' );
	expect( button( 'Cancel', dialog() ).dataset.variant ).toBe( 'secondary' );

	act( () => button( 'Cancel', dialog() ).click() );
	expect( dialog() ).toBeNull();
	expect( switchToReplacement ).not.toHaveBeenCalled();
} );

test( 'the dialog shows what the server offers now, not the row from page load', async () => {
	await load();
	await openDialog(
		offer( {
			from: [ { id: 'albert/find-users', label: 'Find Users' } ],
			items: [],
		} )
	);

	expect( dialog().textContent ).not.toContain( 'View User' );
	expect( dialog().textContent ).not.toContain( 'Carries over' );
} );

test( 'an ability core shows less to some roles says Switch turns it off for everyone', async () => {
	await load();
	await openDialog(
		offer( {
			from: [
				{ id: 'albert/find-users', label: 'Find Users', perUser: true },
			],
			items: [],
		} )
	);
	expect( dialog().textContent ).toContain(
		'Switched off for everyone on this site, including roles'
	);
} );

test( 'without such an ability the dialog does not say so', async () => {
	await load();
	await openDialog(
		offer( {
			from: [ { id: 'albert/find-posts', label: 'Find Posts' } ],
			items: [],
		} )
	);
	expect( dialog().textContent ).not.toContain( 'Switched off for everyone' );
} );

test( 'an item with nothing to copy is a note, not a checkbox', async () => {
	await load();
	await openDialog(
		offer( {
			items: [
				{
					id: 'rules:find',
					label: 'The rules of Find Users cannot be copied to Query Users.',
					ability: 'Find Users',
					detail: '',
					copy: false,
					checked: false,
					manual: [ 'Allow roles: Editor', 'Refuse everyone else' ],
				},
			],
		} )
	);

	expect( dialog().querySelector( 'input' ) ).toBeNull();
	expect( dialog().querySelector( 'fieldset' ) ).toBeNull();
	expect(
		[ ...dialog().querySelectorAll( 'h2' ) ].map( ( h ) => h.textContent )
	).toEqual( [ 'Switches on', 'Switches off', 'Carries over' ] );
	expect( dialog().textContent ).toContain(
		'The rules of Find Users cannot be copied to Query Users.Set these by handFind Users: Allow roles: Editor. Refuse everyone else.'
	);
} );

test( 'copyable items come before notes', async () => {
	await load();
	await openDialog(
		offer( {
			items: [
				{
					id: 'rules:find',
					label: 'The rules of Find Users cannot be copied to Query Users.',
					ability: 'Find Users',
					detail: '',
					copy: false,
					checked: false,
					manual: [ 'Allow roles: Editor' ],
				},
				{
					id: 'rules:view',
					label: 'Copy the rules of View User to Query Users',
					ability: 'View User',
					detail: 'Refuse roles: Author.',
					copy: true,
					checked: true,
					manual: [],
				},
			],
		} )
	);

	const text = dialog().textContent;
	expect( dialog().querySelector( 'fieldset legend' ).textContent ).toBe(
		'Carries over'
	);
	expect( text.indexOf( 'Copy the rules of View User' ) ).toBeLessThan(
		text.indexOf( 'cannot be copied' )
	);
	expect( text ).toContain( 'Find Users: Allow roles: Editor.' );
} );

test( 'skills and rules carry over under one heading, each ticked by default and sent by id', async () => {
	await load();
	switchToReplacement.mockResolvedValue(
		switched( [ { ...row( 'core/users-query', 'Query Users' ) } ] )
	);
	await openDialog(
		offer( {
			items: [
				{
					id: 'albert/skill:house-style',
					label: 'Link the skill House style to Query Users',
					ability: '',
					detail: 'Now linked to Find Users; those links stay.',
					copy: true,
					checked: true,
					manual: [],
				},
				{
					id: 'albert/skill:writing-guide',
					label: 'The skill Writing guide is linked to Find Users and cannot be linked to Query Users here, so the assistant no longer gets it with them.',
					ability: '',
					detail: '',
					copy: false,
					checked: false,
					manual: [],
				},
				{
					id: 'rules',
					label: 'Copy the rules of Find Users to Query Users',
					ability: 'Find Users',
					detail: 'Editors may not use it.',
					copy: true,
					checked: true,
					manual: [],
				},
			],
		} )
	);

	expect( dialog().querySelector( 'fieldset legend' ).textContent ).toBe(
		'Carries over'
	);
	const boxes = [ ...dialog().querySelectorAll( 'input[type="checkbox"]' ) ];
	expect( boxes.map( ( box ) => box.checked ) ).toEqual( [ true, true ] );
	expect( dialog().textContent ).toContain(
		'Writing guide is linked to Find Users and cannot be linked'
	);
	expect( dialog().textContent ).not.toContain( 'Set these by hand' );

	act( () => boxes[ 1 ].click() );
	await act( async () => button( 'Switch', dialog() ).click() );
	expect( switchToReplacement ).toHaveBeenCalledWith( 'albert/find-users', {
		'albert/skill:house-style': true,
		rules: false,
	} );
} );

test( 'an older or inactive Albert Premium is named when its rules are not copied', async () => {
	await load();
	await openDialog( offer( { items: [], rulesNotCopied: 'update' } ) );

	expect( dialog().querySelector( '.notice' ).textContent ).toBe(
		'Albert Premium’s rules on these abilities are not copied. Update Albert Premium to copy them, or set them on Query Users by hand.'
	);
	expect( dialog().textContent ).not.toContain( 'Carries over' );
	act( () => button( 'Cancel', dialog() ).click() );

	await openDialog( offer( { items: [], rulesNotCopied: 'inactive' } ) );
	expect( dialog().querySelector( '.notice' ).textContent ).toBe(
		'Albert Premium’s rules on these abilities do not apply to Query Users.'
	);
} );

test( 'Switch sends the choices, shows the result, and Undo puts the switches back', async () => {
	await load();
	switchToReplacement.mockResolvedValue(
		switched( [
			{ ...row( 'core/users-query', 'Query Users' ) },
			{ ...row( 'albert/find-users', 'Find Users', { enabled: false } ) },
			{ ...row( 'albert/view-user', 'View User', { enabled: false } ) },
		] )
	);

	await openDialog();
	act( () => dialog().querySelector( 'input' ).click() );
	await act( async () => button( 'Switch', dialog() ).click() );

	expect( switchToReplacement ).toHaveBeenCalledWith( 'albert/find-users', {
		rules: false,
	} );
	expect( dialog() ).toBeNull();
	expect( container.querySelector( '.snackbar' ).textContent ).toContain(
		'Switched to Query Users.'
	);
	expect( container.querySelectorAll( '.albert-row-actions' ) ).toHaveLength(
		0
	);

	await frame();
	await frame();
	expect(
		document.activeElement.closest( '[data-item-id]' ).dataset.itemId
	).toBe( 'core/users-query' );

	await act( async () =>
		button( 'Undo', container.querySelector( '.snackbar' ) ).click()
	);
	// The replacement goes off first: a failed second request leaves less on.
	expect( setAbilitiesEnabledBulk.mock.calls ).toEqual( [
		[ [ 'core/users-query' ], false ],
		[ [ 'albert/find-users', 'albert/view-user' ], true ],
	] );
} );

test( 'Undo switches on only what the server switched off, and puts a new replacement back on the review list', async () => {
	const rows = abilities();
	rows[ 2 ] = { ...rows[ 2 ], isNew: true, newSince: 1700000000 };
	await load( rows );
	// View User was switched off since page load: the server leaves it out.
	switchToReplacement.mockResolvedValue(
		switched( [
			{ ...row( 'core/users-query', 'Query Users' ) },
			{ ...row( 'albert/find-users', 'Find Users', { enabled: false } ) },
		] )
	);

	await openDialog();
	await act( async () => button( 'Switch', dialog() ).click() );
	await act( async () =>
		button( 'Undo', container.querySelector( '.snackbar' ) ).click()
	);

	expect( setAbilitiesEnabledBulk.mock.calls ).toEqual( [
		[ [ 'core/users-query' ], false ],
		[ [ 'albert/find-users' ], true ],
	] );
	expect( restoreUnreviewed ).toHaveBeenCalledWith( {
		'core/users-query': 1700000000,
	} );
} );

test( 'with the replacement already on, the message says copied rules stay', async () => {
	const rows = abilities();
	rows[ 2 ] = { ...rows[ 2 ], enabled: true };
	await load( rows );
	switchToReplacement.mockResolvedValue(
		switched(
			[
				{ ...row( 'core/users-query', 'Query Users' ) },
				{
					...row( 'albert/find-users', 'Find Users', {
						enabled: false,
					} ),
				},
				{
					...row( 'albert/view-user', 'View User', {
						enabled: false,
					} ),
				},
			],
			{ wasOn: true }
		)
	);

	await openDialog();
	expect( dialog().textContent ).toContain( 'Stays on' );
	await act( async () => button( 'Switch', dialog() ).click() );

	expect( container.querySelector( '.snackbar' ).textContent ).toContain(
		'Switched to Query Users. Undo leaves what carried over to it in place.'
	);
	await act( async () =>
		button( 'Undo', container.querySelector( '.snackbar' ) ).click()
	);
	expect( setAbilitiesEnabledBulk.mock.calls ).toEqual( [
		[ [ 'albert/find-users', 'albert/view-user' ], true ],
	] );
} );

test( 'what did not carry over is named, and Undo stays', async () => {
	await load();
	switchToReplacement.mockResolvedValue(
		switched( [ row( 'core/users-query', 'Query Users' ) ], {
			notCarried: [ 'Copy the rules of Find Users to Query Users' ],
		} )
	);

	await openDialog();
	await act( async () => button( 'Switch', dialog() ).click() );

	expect( container.textContent ).toContain(
		'Switched to Query Users, but this did not carry over: Copy the rules of Find Users to Query Users. Set it by hand, or use Undo.'
	);
	expect(
		button( 'Undo', container.querySelector( '.snackbar' ) )
	).toBeTruthy();
	await act( () => new Promise( window.requestAnimationFrame ) );
	expect( document.activeElement.textContent ).toContain(
		'did not carry over'
	);

	await act( async () =>
		button( 'Undo', container.querySelector( '.snackbar' ) ).click()
	);
	expect( container.textContent ).not.toContain( 'did not carry over' );
} );

test( 'switching from the panel also leaves focus on what did not carry over', async () => {
	await load();
	switchToReplacement.mockResolvedValue(
		switched( [ row( 'core/users-query', 'Query Users' ) ], {
			notCarried: [ 'Copy the rules of Find Users to Query Users' ],
		} )
	);
	fetchSwitchOffer.mockResolvedValue( offer() );
	await act( async () =>
		container
			.querySelector(
				'[data-item-id="albert/find-users"] .albert-data-views__title-button'
			)
			.click()
	);
	const inPanel = [ ...document.querySelectorAll( 'button' ) ].find(
		( element ) =>
			/^Switch/.test( element.textContent ) &&
			! element.closest( '.albert-row-actions' )
	);
	await act( async () => inPanel.click() );
	await act( async () => button( 'Switch', dialog() ).click() );
	await frame();
	await frame();

	expect( document.activeElement.textContent ).toContain(
		'did not carry over'
	);
} );

test( 'under an environment policy a switch reloads what the policy says', async () => {
	await load();
	const served = {
		abilities: abilities(),
		categories: [],
		sources: [],
		roles: [],
		policy: {
			environment: 'staging',
			policy: 'all',
			source: 'filter',
			missesRules: [ 'Query Users' ],
		},
	};
	act( () => root.unmount() );
	root = createRoot( container );
	fetchAbilities.mockResolvedValue( served );
	await act( async () => root.render( <AbilitiesApp /> ) );
	expect( container.textContent ).toContain( 'follows its toggle too' );

	fetchAbilities.mockResolvedValue( {
		...served,
		policy: { ...served.policy, missesRules: [] },
	} );
	switchToReplacement.mockResolvedValue(
		switched( [ row( 'core/users-query', 'Query Users' ) ] )
	);
	await openDialog();
	await act( async () => button( 'Switch', dialog() ).click() );

	expect( container.textContent ).not.toContain( 'follows its toggle too' );
} );

test( 'a switch whose offer fails to load leaves focus on the reason', async () => {
	await load();
	fetchSwitchOffer.mockRejectedValueOnce( new Error( 'No offer.' ) );
	await openDialog();

	expect( dialog() ).toBeNull();
	expect( document.activeElement.textContent ).toContain( 'No offer.' );
} );

test( 'a switch that fails shows what the server has now', async () => {
	await load();
	const changed = jest.fn();
	document.addEventListener( 'albert:notifications-changed', changed );
	await openDialog();
	fetchAbilities.mockClear();
	fetchAbilities.mockResolvedValue( {
		abilities: [
			row( 'albert/find-users', 'Find Users', { enabled: false } ),
			row( 'core/users-query', 'Query Users' ),
		],
	} );
	switchToReplacement.mockRejectedValue( new Error( 'Timed out.' ) );
	await act( async () => button( 'Switch', dialog() ).click() );
	document.removeEventListener( 'albert:notifications-changed', changed );

	expect( dialog() ).toBeNull();
	expect( container.textContent ).toContain( 'Timed out.' );
	expect( fetchAbilities ).toHaveBeenCalledTimes( 1 );
	expect( changed ).toHaveBeenCalledTimes( 1 );
	expect( container.querySelectorAll( '.albert-row-actions' ) ).toHaveLength(
		0
	);
} );

test( 'an Undo during the refresh after a toggle is not overwritten', async () => {
	const rows = abilities();
	rows[ 2 ] = {
		...rows[ 2 ],
		isNew: true,
		newSince: 1700000000,
	};
	await load( rows );
	let answer;
	setAbilityEnabled.mockResolvedValueOnce(
		row( 'core/users-query', 'Query Users' )
	);
	fetchAbilities.mockReturnValueOnce(
		new Promise( ( resolve ) => {
			answer = resolve;
		} )
	);
	const toggle = () =>
		container.querySelector(
			'[data-item-id="core/users-query"] input[role="switch"]'
		);
	await act( async () => toggle().click() );
	await act( async () =>
		button( 'Undo', container.querySelector( '.snackbar' ) ).click()
	);
	await act( async () =>
		answer( { abilities: [ row( 'core/users-query', 'Query Users' ) ] } )
	);

	expect( toggle().checked ).toBe( false );
} );
