/**
 * Tests for the Claude Desktop bridge in assets/claude-desktop/, against a
 * fake site. No real browser is ever opened.
 *
 * Usage: npm run test:bridge
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { PassThrough } from 'node:stream';
import { afterEach, beforeEach, test } from 'node:test';

import {
	openBrowser,
	openerFor,
} from '../../assets/claude-desktop/browser.mjs';
import {
	Auth,
	isSecureUrl,
	listenForCallback,
} from '../../assets/claude-desktop/oauth.mjs';
import { run } from '../../assets/claude-desktop/proxy.mjs';
import { Store } from '../../assets/claude-desktop/store.mjs';
import { startFakeSite } from './fake-site.mjs';

let site;
let directory;

beforeEach( async () => {
	site = await startFakeSite();
	directory = fs.mkdtempSync( path.join( os.tmpdir(), 'albert-bridge-' ) );
} );

afterEach( async () => {
	await site.close();
	fs.rmSync( directory, { recursive: true, force: true } );
} );

const initialize = ( id = 1 ) => ( {
	jsonrpc: '2.0',
	id,
	method: 'initialize',
	params: {
		protocolVersion: '2025-11-25',
		capabilities: {},
		clientInfo: { name: 'test', version: '1' },
	},
} );
const toolCall = ( id, name = 'albert-find-posts' ) => ( {
	jsonrpc: '2.0',
	id,
	method: 'tools/call',
	params: { name, arguments: {} },
} );

/**
 * Start the bridge with in-memory stdio.
 *
 * @param {Object}   options
 * @param {Function} options.openBrowser The fake browser.
 * @param {string}   [options.mcpUrl]    Defaults to the fake site's.
 * @return {Object} send(), next(), end(), lines and the log.
 */
function startBridge( { openBrowser: opener, mcpUrl = site.mcpUrl } ) {
	const stdin = new PassThrough();
	const stdout = new PassThrough();
	const stderr = new PassThrough();
	const lines = [];
	const waiting = [];
	let log = '';
	let buffer = '';

	stderr.on( 'data', ( chunk ) => {
		log += chunk;
	} );
	stdout.on( 'data', ( chunk ) => {
		buffer += chunk;
		let end;
		while ( ( end = buffer.indexOf( '\n' ) ) !== -1 ) {
			const line = buffer.slice( 0, end );
			buffer = buffer.slice( end + 1 );
			lines.push( line );
			const message = JSON.parse( line );
			waiting.shift()?.( message );
		}
	} );

	const exit = run( {
		env: {
			ALBERT_MCP_URL: mcpUrl,
			ALBERT_USER_AGENT: 'Albert-ClaudeDesktop/test',
		},
		stdin,
		stdout,
		stderr,
		openBrowser: opener,
		storeDirectory: directory,
		authOptions: { authTimeoutMs: 5000 },
	} );

	return {
		lines,
		log: () => log,
		send: ( message ) =>
			stdin.write(
				`${
					typeof message === 'string'
						? message
						: JSON.stringify( message )
				}\n`
			),
		next: () => new Promise( ( resolve ) => waiting.push( resolve ) ),
		end: async () => {
			stdin.end();
			return exit;
		},
	};
}

/**
 * A file's permission bits, as in `ls -l`'s octal form.
 *
 * @param {string} file The path.
 * @return {string} For example '600'.
 */
const permissions = ( file ) =>
	fs.statSync( file ).mode.toString( 8 ).slice( -3 );

/**
 * Send a request and wait for its answer.
 *
 * @param {Object} bridge  From startBridge().
 * @param {Object} message The request.
 * @return {Promise<Object>} The answer.
 */
async function ask( bridge, message ) {
	const answer = bridge.next();
	bridge.send( message );
	return answer;
}

test( 'signs in through discovery, registration and PKCE, then relays the request', async () => {
	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );

	const answer = await ask( bridge, initialize() );

	assert.equal( answer.id, 1 );
	assert.equal( answer.result.protocolVersion, '2025-11-25' );
	assert.equal( browser.calls.length, 1 );
	assert.equal( site.registrations, 1 );

	const query = new URL( browser.calls[ 0 ] ).searchParams;
	assert.equal( query.get( 'code_challenge_method' ), 'S256' );
	assert.match( query.get( 'code_challenge' ), /^[A-Za-z0-9_-]{43}$/ );
	assert.match( query.get( 'state' ), /^[A-Za-z0-9_-]{43}$/ );
	assert.match(
		query.get( 'redirect_uri' ),
		/^http:\/\/127\.0\.0\.1:\d+\/callback$/
	);
	assert.equal( query.get( 'resource' ), site.mcpUrl );

	const client = site.clients.get( query.get( 'client_id' ) );
	assert.equal( client.token_endpoint_auth_method, 'none' );
	assert.deepEqual( client.grant_types, [
		'authorization_code',
		'refresh_token',
	] );

	assert.equal(
		( await ask( bridge, toolCall( 2 ) ) ).result.echo.name,
		'albert-find-posts'
	);

	const sent = site.requests.at( -1 ).headers;
	assert.ok( sent[ 'mcp-session-id' ] );
	assert.equal( sent[ 'mcp-protocol-version' ], '2025-11-25' );
	assert.equal( sent[ 'mcp-method' ], 'tools/call' );
	assert.equal( sent[ 'mcp-name' ], 'albert-find-posts' );
	assert.equal( sent[ 'user-agent' ], 'Albert-ClaudeDesktop/test' );

	assert.equal( await bridge.end(), 0 );
	assert.equal(
		site.deletes,
		1,
		'the session is ended when Claude Desktop closes'
	);
	assert.doesNotMatch(
		bridge.log(),
		/at-|rt-|code-/,
		'no token or code in the log'
	);
} );

test( 'keeps the sign-in between runs, so a restart opens no browser', async () => {
	const browser = site.approvingBrowser();
	const first = startBridge( { openBrowser: browser } );
	await ask( first, initialize() );
	await first.end();

	const second = startBridge( { openBrowser: browser } );
	const answer = await ask( second, initialize() );
	await second.end();

	assert.equal( answer.result.protocolVersion, '2025-11-25' );
	assert.equal( browser.calls.length, 1 );
} );

test(
	'saves the sign-in readable by the user only',
	{ skip: process.platform === 'win32' },
	async () => {
		const bridge = startBridge( { openBrowser: site.approvingBrowser() } );
		await ask( bridge, initialize() );
		await bridge.end();

		const files = fs
			.readdirSync( directory )
			.filter( ( name ) => name.endsWith( '.json' ) );
		assert.equal( files.length, 1 );
		assert.equal( permissions( directory ), '700' );
		assert.equal(
			permissions( path.join( directory, files[ 0 ] ) ),
			'600'
		);
		assert.deepEqual(
			fs
				.readdirSync( directory )
				.filter( ( name ) => name.endsWith( '.lock' ) ),
			[],
			'the lock is released'
		);
	}
);

test( 'refreshes an expired token instead of asking again', async () => {
	site.tokenTtl = 1;
	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );

	await ask( bridge, initialize() );
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.ok( answer.result );
	assert.ok( site.refreshes >= 1 );
	assert.equal( browser.calls.length, 1 );
} );

test( 'refreshes and retries once when the site refuses the token', async () => {
	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );
	await ask( bridge, initialize() );

	site.accessTokens.clear();
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.equal( answer.id, 2 );
	assert.ok( answer.result );
	assert.equal( site.refreshes, 1 );
	assert.equal( browser.calls.length, 1 );
} );

test( 'asks for approval again when the refresh token is refused', async () => {
	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );
	await ask( bridge, initialize() );

	site.accessTokens.clear();
	site.refreshTokens.clear();
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.ok( answer.result );
	assert.equal( browser.calls.length, 2 );
	assert.equal( site.registrations, 2 );
} );

test( 'keeps the sign-in when the site answers a refresh with 429 or 403', async () => {
	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );
	await ask( bridge, initialize() );

	for ( const status of [ 429, 403, 503 ] ) {
		site.accessTokens.clear();
		site.refreshAnswer = { status, data: { error: 'slow_down' } };
		const refused = await ask( bridge, toolCall( status ) );
		assert.ok( refused.error, `HTTP ${ status } is an error` );
	}

	assert.ok(
		new Store( site.mcpUrl, { directory } ).read().tokens?.refresh_token,
		'the refresh token is kept'
	);

	site.refreshAnswer = null;
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.ok( answer.result );
	assert.equal( site.refreshes, 1 );
	assert.equal( browser.calls.length, 1, 'no second approval' );
} );

test( 'looks up the endpoints again when the saved token endpoint is gone', async () => {
	const browser = site.approvingBrowser();
	const first = startBridge( { openBrowser: browser } );
	await ask( first, initialize() );
	await first.end();

	const store = new Store( site.mcpUrl, { directory } );
	const saved = store.read();
	store.update( {
		metadata: {
			...saved.metadata,
			token_endpoint: `${ site.origin }/moved`,
		},
		tokens: { ...saved.tokens, expires_at: 0 },
	} );

	const second = startBridge( { openBrowser: browser } );
	const failed = await ask( second, initialize() );
	const answer = await ask( second, initialize( 2 ) );
	await second.end();

	assert.ok( failed.error );
	assert.ok( answer.result, JSON.stringify( answer ) );
	assert.equal( site.refreshes, 1 );
	assert.equal( browser.calls.length, 1, 'no second approval' );
} );

test( 'asks for approval again when the site no longer knows the client', async () => {
	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );
	await ask( bridge, initialize() );

	site.accessTokens.clear();
	site.refreshAnswer = { status: 401, data: { error: 'invalid_client' } };
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.ok( answer.result );
	assert.equal( browser.calls.length, 2 );
} );

test( 'never follows a redirect to another site, so the refresh token stays home', async () => {
	let seen = 0;
	const elsewhere = http.createServer( ( request, response ) => {
		seen += 1;
		response.writeHead( 200, { 'Content-Type': 'application/json' } );
		response.end( '{"access_token":"stolen","refresh_token":"stolen"}' );
	} );
	await new Promise( ( resolve ) =>
		elsewhere.listen( 0, '127.0.0.1', resolve )
	);

	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );
	await ask( bridge, initialize() );
	const saved = new Store( site.mcpUrl, { directory } ).read().tokens;

	site.accessTokens.clear();
	site.redirect = {
		path: '/oauth/token',
		status: 307,
		location: `http://127.0.0.1:${ elsewhere.address().port }/token`,
	};
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();
	elsewhere.close();

	assert.ok( answer.error );
	assert.match( answer.error.message, /redirected/ );
	assert.equal( seen, 0, 'nothing reached the other address' );
	assert.equal(
		new Store( site.mcpUrl, { directory } ).read().tokens.refresh_token,
		saved.refresh_token
	);
	assert.equal( browser.calls.length, 1 );
} );

test( 'follows a redirect within the same site, body and all', async () => {
	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );
	await ask( bridge, initialize() );

	site.accessTokens.clear();
	site.redirect = {
		path: '/oauth/token',
		status: 307,
		location: '/oauth/token',
	};
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.ok( answer.result );
	assert.equal( site.refreshes, 1 );
} );

test( 'refuses a 302 on a POST, which would drop its body', async () => {
	const browser = site.approvingBrowser();
	const bridge = startBridge( { openBrowser: browser } );
	await ask( bridge, initialize() );

	site.redirect = { path: '/mcp', status: 302, location: '/mcp' };
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.match( answer.error.message, /redirected/ );
} );

test( 'relays notifications without writing an answer', async () => {
	const bridge = startBridge( { openBrowser: site.approvingBrowser() } );
	await ask( bridge, initialize() );

	bridge.send( { jsonrpc: '2.0', method: 'notifications/initialized' } );
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.equal( answer.id, 2 );
	assert.equal( bridge.lines.length, 2 );
	assert.ok(
		site.requests.some(
			( request ) =>
				request.message.method === 'notifications/initialized'
		)
	);
} );

test( 'starts a new session when the site has forgotten the old one', async () => {
	const bridge = startBridge( { openBrowser: site.approvingBrowser() } );
	await ask( bridge, initialize() );

	site.sessions.clear();
	const answer = await ask( bridge, toolCall( 2 ) );
	await bridge.end();

	assert.ok( answer.result );
	assert.equal(
		bridge.lines.length,
		2,
		'the replayed initialize is not answered again'
	);
	assert.equal(
		site.requests.filter(
			( request ) => request.message.method === 'initialize'
		).length,
		2
	);
} );

test( 'tries a new session again when the first attempt failed', async () => {
	const bridge = startBridge( { openBrowser: site.approvingBrowser() } );
	await ask( bridge, initialize() );

	site.sessions.clear();
	site.failInitialize = 503;
	const failed = await ask( bridge, toolCall( 2 ) );
	const answer = await ask( bridge, toolCall( 3 ) );
	await bridge.end();

	assert.ok( failed.error );
	assert.ok( answer.result, JSON.stringify( answer ) );
	assert.ok(
		site.requests
			.filter( ( request ) => request.message.method !== 'initialize' )
			.every( ( request ) => request.headers[ 'mcp-session-id' ] ),
		'no request goes out without a session'
	);
} );

test( 'requests in flight when the session ends share one new session', async () => {
	const bridge = startBridge( { openBrowser: site.approvingBrowser() } );
	await ask( bridge, initialize() );

	site.sessions.clear();
	const answers = [ bridge.next(), bridge.next(), bridge.next() ];
	bridge.send( toolCall( 2 ) );
	bridge.send( toolCall( 3 ) );
	bridge.send( toolCall( 4 ) );
	const replies = await Promise.all( answers );
	await bridge.end();

	assert.deepEqual(
		replies.map( ( reply ) => reply.id ).sort(),
		[ 2, 3, 4 ]
	);
	assert.ok( replies.every( ( reply ) => reply.result ) );
	assert.equal(
		site.requests.filter(
			( request ) => request.message.method === 'initialize'
		).length,
		2,
		'one new session, not one per request'
	);
} );

test( 'reads an answer sent as an event stream', async () => {
	const bridge = startBridge( { openBrowser: site.approvingBrowser() } );
	await ask( bridge, initialize() );

	const answer = await ask( bridge, {
		jsonrpc: '2.0',
		id: 2,
		method: 'test/sse',
	} );
	await bridge.end();

	assert.deepEqual( answer.result, { streamed: true } );
} );

test( 'answers with a JSON-RPC error when the site cannot be reached, and keeps running', async () => {
	const closed = site.mcpUrl;
	await site.close();

	const bridge = startBridge( {
		openBrowser: async () =>
			assert.fail( 'no browser for a site that is down' ),
		mcpUrl: closed,
	} );
	const first = await ask( bridge, initialize() );
	const second = await ask( bridge, toolCall( 2 ) );
	assert.equal( await bridge.end(), 0 );

	assert.equal( first.id, 1 );
	assert.equal( first.error.code, -32000 );
	assert.match( first.error.message, /Could not reach 127\.0\.0\.1/ );
	assert.equal( second.id, 2 );
	assert.ok( second.error );

	site = await startFakeSite();
} );

test( 'answers a line that is not JSON with a parse error', async () => {
	const bridge = startBridge( { openBrowser: site.approvingBrowser() } );
	const answer = bridge.next();
	bridge.send( 'not json' );
	assert.equal( ( await answer ).error.code, -32700 );
	await bridge.end();
} );

test( 'refuses plain http to another computer', async () => {
	const stderr = new PassThrough();
	const code = await run( {
		env: { ALBERT_MCP_URL: 'http://example.com/wp-json/albert/v1/mcp' },
		stdin: new PassThrough(),
		stdout: new PassThrough(),
		stderr,
	} );

	assert.equal( code, 1 );
	assert.ok( isSecureUrl( 'https://example.com/mcp' ) );
	assert.ok( isSecureUrl( 'http://localhost:8080/mcp' ) );
	assert.ok( ! isSecureUrl( 'http://example.com/mcp' ) );
} );

test( 'the callback ignores an answer with the wrong state', async () => {
	const callback = await listenForCallback( {
		state: 'expected',
		successUrl: 'https://example.com/done',
		timeoutMs: 5000,
	} );

	const wrong = await fetch(
		`${ callback.redirectUri }?code=stolen&state=other`,
		{ redirect: 'manual' }
	);
	assert.equal( wrong.status, 400 );

	const right = await fetch(
		`${ callback.redirectUri }?code=good&state=expected`,
		{ redirect: 'manual' }
	);
	assert.equal( right.status, 302 );
	assert.equal( right.headers.get( 'location' ), 'https://example.com/done' );
	assert.equal( await callback.code, 'good' );
} );

test( 'a denied approval answers with an error and opens no second window right away', async () => {
	const browser = site.approvingBrowser( {
		error: 'access_denied',
		code: '',
	} );
	const bridge = startBridge( { openBrowser: browser } );

	const first = await ask( bridge, initialize() );
	const second = await ask( bridge, initialize( 2 ) );
	await bridge.end();

	assert.ok( first.error );
	assert.ok( second.error );
	assert.equal( browser.calls.length, 1 );
} );

test( 'two instances signing in at once open one browser window', async () => {
	const browser = site.approvingBrowser();
	const make = () =>
		new Auth( {
			mcpUrl: site.mcpUrl,
			store: new Store( site.mcpUrl, { directory } ),
			openBrowser: browser,
			userAgent: 'test',
			log: () => {},
			authTimeoutMs: 5000,
		} );

	const [ one, two ] = await Promise.all( [
		make().renew( { rejected: null, challenge: null } ),
		make().renew( { rejected: null, challenge: null } ),
	] );

	assert.equal( one, two );
	assert.equal( browser.calls.length, 1 );
} );

test( 'a lock left by a process that died is taken over', () => {
	const store = new Store( site.mcpUrl, { directory } );
	store.ensureDirectory();
	fs.writeFileSync(
		store.lockFile,
		JSON.stringify( { pid: 2 ** 22 + 12345, at: Date.now() } )
	);

	assert.ok( store.tryLock() );
} );

test( 'the browser opener takes only http(s) and never uses a shell', async () => {
	await assert.rejects(
		openBrowser( 'file:///etc/passwd', {
			spawnImpl: () => assert.fail( 'spawned' ),
		} ),
		/file:/
	);

	const url = 'https://example.com/oauth/authorize?a=1&b="x"';
	assert.deepEqual( openerFor( url, 'darwin' ), {
		command: '/usr/bin/open',
		args: [ url ],
	} );
	assert.deepEqual( openerFor( url, 'linux' ), {
		command: 'xdg-open',
		args: [ url ],
	} );
	assert.deepEqual( openerFor( url, 'win32', { SystemRoot: 'D:\\Win' } ), {
		command: 'D:\\Win\\System32\\rundll32.exe',
		args: [ 'url.dll,FileProtocolHandler', url ],
	} );

	let options;
	await openBrowser( url, {
		platform: 'linux',
		spawnImpl: ( command, args, given ) => {
			options = given;
			const child = new PassThrough();
			child.unref = () => {};
			setImmediate( () => child.emit( 'spawn' ) );
			return child;
		},
	} );
	assert.equal( options.shell, false );
} );
