/**
 * The allowed-users picker: who a search asks for, who is suggested, and how the count reads.
 */
const flush = () => new Promise( ( done ) => setTimeout( done, 0 ) );

const user = ( id ) => ( {
	id,
	name: 'User ' + id,
	email: id + '@example.test',
	roles: [ 'customer' ],
} );

let requests;

function respondWith( users, total ) {
	requests = [];
	window.fetch = jest.fn( ( url ) => {
		requests.push( new URL( url ).searchParams );

		return Promise.resolve( {
			ok: true,
			headers: { get: () => String( total ) },
			json: () => Promise.resolve( users ),
		} );
	} );
}

function load( config ) {
	document.body.innerHTML = `
		<button data-albert-open-userpicker></button>
		<dialog data-albert-userpicker><form>
			<input data-albert-picker-search />
			<p data-albert-picker-count></p>
			<ul data-albert-picker-results></ul>
		</form></dialog>`;
	document.querySelector( 'dialog' ).showModal = jest.fn();
	window.albertConnections = {
		usersUrl: 'https://example.test/wp-json/wp/v2/users',
		i18n: {
			matchesMany: '%1$d for %2$s',
			matchesFirst: 'first %1$d of %2$d for %3$s',
		},
		...config,
	};
	jest.isolateModules( () => {
		require( '../../assets/js/admin-connections.js' );
	} );
}

async function search( term ) {
	const input = document.querySelector( '[data-albert-picker-search]' );
	input.value = term;
	input.dispatchEvent( new Event( 'input' ) );
	jest.advanceTimersByTime( 300 );
	jest.useRealTimers();
	await flush();
}

const count = () =>
	document.querySelector( '[data-albert-picker-count]' ).textContent;

// One load for the file: the script listens on `document`, so a second would answer twice.
beforeAll( () => {
	load( { capability: '', suggestCapability: 'edit_posts' } );
} );

beforeEach( () => {
	jest.useFakeTimers();
} );

afterEach( () => {
	jest.useRealTimers();
} );

test( 'a search asks for everyone', async () => {
	respondWith( [ user( 1 ), user( 2 ) ], 2 );
	await search( 'user' );

	expect( requests ).toHaveLength( 1 );
	expect( requests[ 0 ].has( 'capabilities[]' ) ).toBe( false );
	expect( count() ).toBe( '2 for user' );
} );

test( 'a search with more matches than it shows says so', async () => {
	respondWith( [ user( 1 ), user( 2 ) ], 340 );
	await search( 'user' );

	expect( count() ).toBe( 'first 2 of 340 for user' );
} );

test( 'suggestions are administrators and people who can edit content', async () => {
	jest.useRealTimers();
	respondWith( [], 0 );
	document.querySelector( '[data-albert-open-userpicker]' ).click();
	await flush();

	expect( requests ).toHaveLength( 2 );
	expect( requests[ 0 ].getAll( 'roles[]' ) ).toEqual( [ 'administrator' ] );
	expect( requests[ 1 ].getAll( 'capabilities[]' ) ).toEqual( [
		'edit_posts',
	] );
} );
