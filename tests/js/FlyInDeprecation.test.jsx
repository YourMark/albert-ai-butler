/**
 * The fly-in's deprecation buttons, rendered in jsdom.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import FlyInPanel from '../../assets/src/abilities/FlyInPanel';

// The real packages pull in ESM-only dependencies Jest does not transform.
jest.mock( '@wordpress/components', () => {
	const { createElement, forwardRef } = jest.requireActual( 'react' );
	const Nothing = () => null;
	const Button = forwardRef( ( { children, onClick }, ref ) =>
		createElement( 'button', { type: 'button', onClick, ref }, children )
	);
	return new Proxy(
		{ __esModule: true, Button },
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

const ability = ( deprecated ) => ( {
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
} );

const deprecation = ( offer ) => ( {
	replacement: 'core/content-query',
	replacementLabel: 'Query Content',
	message: 'It keeps working, and will be removed in a future release.',
	offerReplacementSwitch: offer,
} );

const replacementRow = ( enabled ) => ( {
	id: 'core/content-query',
	label: 'Query Content',
	enabled,
} );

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
	it( 'offers to switch the replacement on while only its switch is in the way', () => {
		const onToggle = jest.fn();
		render( {
			ability: ability( deprecation( true ) ),
			replacement: replacementRow( false ),
			onToggle,
		} );

		expect( buttons() ).toEqual( [
			'Switch on Query Content',
			'Switch off Find Posts',
		] );

		act( () =>
			container
				.querySelector( '.albert-flyin__deprecated button' )
				.click()
		);
		expect( onToggle ).toHaveBeenCalledWith(
			replacementRow( false ),
			true
		);
	} );

	it( 'offers only to switch it off once the replacement is on', () => {
		render( {
			ability: ability( deprecation( true ) ),
			replacement: replacementRow( true ),
			onToggle: () => {},
		} );

		expect( buttons() ).toEqual( [ 'Switch off Find Posts' ] );
	} );

	it( 'offers only to switch it off where the replacement would not be steered to', () => {
		render( {
			ability: ability( deprecation( false ) ),
			replacement: replacementRow( false ),
			onToggle: () => {},
		} );

		expect( buttons() ).toEqual( [ 'Switch off Find Posts' ] );
	} );

	it( 'switches the ability itself off', () => {
		const onToggle = jest.fn();
		const row = ability( deprecation( false ) );
		render( { ability: row, replacement: null, onToggle } );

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
			replacement: null,
			onToggle: () => {},
		} );

		expect( container.querySelector( '.albert-flyin__deprecated' ) ).toBe(
			null
		);
	} );
} );
