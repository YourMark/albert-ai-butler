/**
 * Unit tests for the environment policy notice.
 */
import { createElement, renderToString } from '@wordpress/element';

import PolicyNotice from '../../assets/src/abilities/PolicyNotice';

const render = ( policy ) =>
	renderToString(
		createElement( PolicyNotice, {
			policy: {
				environment: 'staging',
				policy: 'all',
				source: 'filter',
				missesRules: [],
				...policy,
			},
		} )
	);

test( 'names the abilities the policy leaves to their toggle for their missing rules', () => {
	expect( render( { missesRules: [ 'Query Users' ] } ) ).toContain(
		'Query Users follows its toggle too'
	);
	expect(
		render( { missesRules: [ 'Query Users', 'Query Content' ] } )
	).toContain( 'Query Users, Query Content follow their toggle too' );
	expect( render() ).not.toContain( 'Albert Premium' );
} );
