/**
 * The permissions section without Premium's editor, per Premium state.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import AdvancedPermissionsUpsell from '../../assets/src/abilities/AdvancedPermissionsUpsell';

// The real packages pull in ESM-only dependencies Jest does not transform.
jest.mock( '@wordpress/components', () => {
	const { createElement } = jest.requireActual( 'react' );
	const Button = ( { children, href } ) =>
		createElement( 'a', { href }, children );
	const ToggleControl = () => createElement( 'input', { type: 'checkbox' } );
	return { __esModule: true, Button, ToggleControl };
} );

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const render = ( premium ) => {
	window.albertAbilities = premium ? { premium } : {};
	const container = document.createElement( 'div' );
	act( () => createRoot( container ).render( <AdvancedPermissionsUpsell /> ) );
	return container;
};

const PLUGINS = 'http://example.test/wp-admin/plugins.php';

describe( 'AdvancedPermissionsUpsell', () => {
	afterEach( () => {
		delete window.albertAbilities;
	} );

	test( 'offers Premium when it is not installed', () => {
		const text = render( { state: 'absent' } ).textContent;
		expect( text ).toContain( 'Upgrade to Premium' );
	} );

	test( 'offers Premium when the screen passes no state', () => {
		expect( render( null ).textContent ).toContain( 'Upgrade to Premium' );
	} );

	test( 'links to the Plugins screen when Premium is switched off and the user may switch it on', () => {
		const container = render( {
			state: 'inactive',
			activateUrl: PLUGINS,
			multisite: true,
		} );
		expect( container.textContent ).not.toContain( 'Upgrade to Premium' );
		expect( container.textContent ).toContain( 'switched off on this site' );
		expect( container.querySelector( 'a' ).getAttribute( 'href' ) ).toBe(
			PLUGINS
		);
	} );

	test( 'sends a site administrator on a network to the network administrator', () => {
		const container = render( {
			state: 'inactive',
			activateUrl: '',
			multisite: true,
		} );
		expect( container.textContent ).toContain(
			'Ask your network administrator'
		);
		expect( container.querySelector( 'a' ) ).toBeNull();
	} );

	test( 'says the editor did not load when Premium is active', () => {
		const container = render( {
			state: 'active',
			activateUrl: PLUGINS,
			multisite: false,
		} );
		expect( container.textContent ).not.toContain( 'Upgrade to Premium' );
		expect( container.textContent ).toContain( 'did not load' );
		expect( container.querySelector( 'a' ) ).toBeNull();
	} );
} );
