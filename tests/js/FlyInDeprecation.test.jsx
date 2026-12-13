/**
 * The fly-in's deprecation buttons, rendered in jsdom.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { addFilter, removeFilter } from '@wordpress/hooks';
import FlyInPanel from '../../assets/src/abilities/FlyInPanel';

// The real packages pull in ESM-only dependencies Jest does not transform.
jest.mock( '@wordpress/components', () => {
	const { createElement, forwardRef } = jest.requireActual( 'react' );
	const Nothing = () => null;
	const Button = forwardRef( ( { children, onClick }, ref ) =>
		createElement( 'button', { type: 'button', onClick, ref }, children )
	);
	const Modal = ( { title, children } ) =>
		createElement( 'div', { role: 'dialog' }, title, children );
	return new Proxy(
		{ __esModule: true, Button, Modal },
		{ get: ( target, key ) => target[ key ] ?? Nothing }
	);
} );
jest.mock( '@wordpress/icons', () => ( { chevronRight: null } ) );
jest.mock( '../../assets/src/shared/FlyInShell', () => {
	const { createElement } = jest.requireActual( 'react' );
	const Pass = ( { children } ) => createElement( 'div', null, children );
	return { __esModule: true, default: Pass, Section: Pass };
} );
jest.mock( '../../assets/src/shared/InfoPopover', () => () => null );
jest.mock(
	'../../assets/src/abilities/AdvancedPermissionsUpsell',
	() => () => null
);

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const ability = ( deprecated, offer = null ) => ( {
	id: 'albert/find-posts',
	label: 'Find Posts',
	description: 'Finds posts.',
	operation: 'read',
	enabled: true,
	isNew: false,
	badges: [],
	inputs: [],
	output: null,
	deprecated,
	switch: offer,
} );

const deprecation = {
	replacement: 'core/content-query',
	message: 'It keeps working, and will be removed in a future release.',
};

const offer = {
	to: 'core/content-query',
	toLabel: 'Query Content',
	from: [ { id: 'albert/find-posts', label: 'Find Posts' } ],
	items: [],
	rulesNotCopied: false,
};

let container;
let root;

const render = ( props ) => {
	act( () => {
		root.render(
			<FlyInPanel
				roles={ [] }
				onClose={ () => {} }
				onMarkReviewed={ () => {} }
				{ ...props }
			/>
		);
	} );
};

const buttons = () =>
	[ ...container.querySelectorAll( '.albert-flyin__deprecated button' ) ].map(
		( button ) => button.textContent
	);

beforeEach( () => {
	container = document.createElement( 'div' );
	document.body.append( container );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
} );

describe( 'the deprecation in the fly-in', () => {
	it( 'offers to switch to the replacement, and to switch the ability off', () => {
		const onSwitch = jest.fn();
		const row = ability( deprecation, offer );
		render( { ability: row, onToggle: () => {}, onSwitch } );

		expect( buttons() ).toEqual( [
			'Switch to Query Content',
			'Switch off Find Posts',
		] );

		act( () =>
			container
				.querySelector( '.albert-flyin__deprecated button' )
				.click()
		);
		expect( onSwitch ).toHaveBeenCalledWith( row );
	} );

	it( 'offers only to switch it off where there is nothing to switch to', () => {
		render( {
			ability: ability( deprecation ),
			onToggle: () => {},
			onSwitch: () => {},
		} );

		expect( buttons() ).toEqual( [ 'Switch off Find Posts' ] );
	} );

	it( 'switches the ability itself off', () => {
		const onToggle = jest.fn();
		const row = ability( deprecation );
		render( { ability: row, onToggle, onSwitch: () => {} } );

		act( () =>
			container
				.querySelector( '.albert-flyin__deprecated button' )
				.click()
		);
		expect( onToggle ).toHaveBeenCalledWith( row, false );
	} );

	it( 'shows nothing for an ability that is not deprecated', () => {
		render( {
			ability: ability( null ),
			onToggle: () => {},
			onSwitch: () => {},
		} );

		expect( container.querySelector( '.albert-flyin__deprecated' ) ).toBe(
			null
		);
	} );
} );

describe( 'a close asked for from outside', () => {
	afterEach( () =>
		removeFilter( 'albert.abilities.permissions_section', 'test/guard' )
	);

	it( 'asks the add-on close guard, as the Close button does', () => {
		addFilter(
			'albert.abilities.permissions_section',
			'test/guard',
			( section, api ) => {
				api.registerCloseGuard( () => ( {
					title: 'Advanced permissions without rules',
					body: 'Keep them?',
					keepLabel: 'Keep',
					discardLabel: 'Discard',
				} ) );
				return section;
			}
		);
		const onClose = jest.fn();
		const props = {
			ability: ability( deprecation, offer ),
			onToggle: () => {},
			onSwitch: () => {},
			onClose,
		};
		render( { ...props, closeRequest: 0 } );
		render( { ...props, closeRequest: 1 } );

		expect( onClose ).not.toHaveBeenCalled();
		expect( container.querySelector( '[role="dialog"]' ).textContent ).toContain(
			'Advanced permissions without rules'
		);

		act( () =>
			[ ...container.querySelectorAll( '[role="dialog"] button' ) ]
				.find( ( button ) => button.textContent === 'Keep' )
				.click()
		);
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'closes without a guard, and not on the first render', () => {
		const onClose = jest.fn();
		const props = {
			ability: ability( deprecation, offer ),
			onToggle: () => {},
			onSwitch: () => {},
			onClose,
		};
		render( { ...props, closeRequest: 3 } );
		expect( onClose ).not.toHaveBeenCalled();

		render( { ...props, closeRequest: 4 } );
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );
} );
