/**
 * The row transition, with document.startViewTransition stubbed in jsdom.
 */
import {
	SCOPE_CLASS,
	withRowTransition,
} from '../../assets/src/abilities/rowTransition';

function deferred() {
	let resolve;
	const promise = new Promise( ( done ) => {
		resolve = done;
	} );
	return { promise, resolve };
}

// Runs the update as the browser would, and finishes when told to.
function stubTransitions() {
	const runs = [];
	document.startViewTransition = jest.fn( ( callback ) => {
		const end = deferred();
		const done = Promise.resolve().then( callback );
		runs.push( end );
		return {
			ready: done,
			updateCallbackDone: done,
			finished: done.then( () => end.promise ),
		};
	} );
	return runs;
}

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

let container;

beforeEach( () => {
	document.body.innerHTML = `
		<div id="card">
			<ul>
				<li data-item-id="a/one"></li>
				<li data-item-id="a/two"></li>
			</ul>
		</div>`;
	container = document.getElementById( 'card' );
	window.matchMedia = jest.fn( () => ( { matches: false } ) );
} );

afterEach( () => {
	delete document.startViewTransition;
	document.documentElement.classList.remove( SCOPE_CLASS );
} );

const names = () =>
	[ ...container.querySelectorAll( '[data-item-id]' ) ].map(
		( row ) => row.style.viewTransitionName
	);

test( 'names the rows for the transition and clears them after', async () => {
	const runs = stubTransitions();
	let during;
	const update = jest.fn( () => {
		during = {
			names: names(),
			scoped: document.documentElement.classList.contains( SCOPE_CLASS ),
		};
	} );

	withRowTransition( container, update );
	await flush();

	expect( update ).toHaveBeenCalledTimes( 1 );
	expect( during ).toEqual( {
		names: [ 'albert-row-0', 'albert-row-1' ],
		scoped: true,
	} );

	runs[ 0 ].resolve();
	await flush();

	expect( names() ).toEqual( [ '', '' ] );
	expect( document.documentElement.classList.contains( SCOPE_CLASS ) ).toBe(
		false
	);
} );

test( 'an earlier transition ending leaves a later one alone', async () => {
	const runs = stubTransitions();
	withRowTransition( container, () => {} );
	withRowTransition( container, () => {} );
	await flush();

	runs[ 0 ].resolve();
	await flush();
	expect( names() ).toEqual( [ 'albert-row-0', 'albert-row-1' ] );
	expect( document.documentElement.classList.contains( SCOPE_CLASS ) ).toBe(
		true
	);

	runs[ 1 ].resolve();
	await flush();
	expect( names() ).toEqual( [ '', '' ] );
} );

test( 'reduced motion updates at once', () => {
	stubTransitions();
	window.matchMedia = jest.fn( () => ( { matches: true } ) );
	const update = jest.fn();

	withRowTransition( container, update );

	expect( update ).toHaveBeenCalledTimes( 1 );
	expect( document.startViewTransition ).not.toHaveBeenCalled();
	expect( names() ).toEqual( [ '', '' ] );
} );

test( 'without the API it updates at once', () => {
	const update = jest.fn();

	withRowTransition( container, update );

	expect( update ).toHaveBeenCalledTimes( 1 );
	expect( document.documentElement.classList.contains( SCOPE_CLASS ) ).toBe(
		false
	);
} );

test( 'behind the fly-in it updates at once', () => {
	stubTransitions();
	container.setAttribute( 'inert', '' );
	const update = jest.fn();

	withRowTransition( container, update );

	expect( update ).toHaveBeenCalledTimes( 1 );
	expect( document.startViewTransition ).not.toHaveBeenCalled();
} );

test( 'a skipped transition still cleans up', async () => {
	document.startViewTransition = jest.fn( ( callback ) => {
		callback();
		return {
			ready: Promise.reject( new Error( 'skipped' ) ),
			finished: Promise.resolve(),
		};
	} );

	withRowTransition( container, () => {} );
	await flush();

	expect( names() ).toEqual( [ '', '' ] );
	expect( document.documentElement.classList.contains( SCOPE_CLASS ) ).toBe(
		false
	);
} );
