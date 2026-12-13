/**
 * When a review animates, and that the styles are scoped to its transition.
 */
import { withRowTransition } from '../../assets/src/abilities/rowTransition';

window.CSS ??= { escape: ( value ) => value };
window.matchMedia = () => ( { matches: false } );

const settle = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

let transitions;

beforeEach( () => {
	transitions = [];
	document.body.innerHTML = `<div class="albert-abilities__card"><table><tbody>
		<tr><td><span class="albert-ability-cell__id">a/one</span></td></tr>
	</tbody></table></div>`;
	document.startViewTransition = ( callback ) => {
		callback();
		const transition = {};
		transition.ready = new Promise( ( resolve, reject ) => {
			transition.skip = () => reject( new Error( 'skipped' ) );
		} );
		transition.finished = new Promise(
			( resolve ) => ( transition.finish = resolve )
		);
		transitions.push( transition );
		return transition;
	};
} );

afterEach( () => {
	delete document.startViewTransition;
	document.documentElement.classList.remove( 'albert-row-transition' );
} );

const row = () => document.querySelector( 'tr' );
const scoped = () =>
	document.documentElement.classList.contains( 'albert-row-transition' );

test( 'scopes the styles to the transition and cleans up after it', async () => {
	const update = jest.fn();
	withRowTransition( update );

	expect( update ).toHaveBeenCalled();
	expect( scoped() ).toBe( true );
	expect( row().style.viewTransitionName ).toBe( 'albert-ability-a/one' );

	transitions[ 0 ].skip();
	transitions[ 0 ].finish();
	await settle();

	expect( scoped() ).toBe( false );
	expect( row().style.viewTransitionName ).toBe( '' );
} );

test( 'an older transition ending leaves a newer one alone', async () => {
	withRowTransition( () => {} );
	withRowTransition( () => {} );

	transitions[ 0 ].finish();
	await settle();
	expect( scoped() ).toBe( true );
	expect( row().style.viewTransitionName ).not.toBe( '' );

	transitions[ 1 ].finish();
	await settle();
	expect( scoped() ).toBe( false );
} );

test( 'no transition when no row leaves or the fly-in is open', () => {
	const update = jest.fn();
	withRowTransition( update, false );
	document.body.insertAdjacentHTML(
		'beforeend',
		'<div class="albert-flyin"></div>'
	);
	withRowTransition( update );

	expect( update ).toHaveBeenCalledTimes( 2 );
	expect( transitions ).toHaveLength( 0 );
	expect( scoped() ).toBe( false );
} );
