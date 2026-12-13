/**
 * Relays MCP between Claude Desktop (JSON-RPC lines on stdin and stdout)
 * and an Albert site (Streamable HTTP).
 *
 * Albert answers every POST with plain JSON, so the bridge needs no event
 * stream and no GET stream; an event-stream answer is still read whole, in
 * case a proxy in front of the site sends one.
 */

import readline from 'node:readline';
import { Auth, fetchSameOrigin, isSecureUrl } from './oauth.mjs';
import { openBrowser as systemOpenBrowser } from './browser.mjs';
import { Store } from './store.mjs';

const SERVER_ERROR = -32000;
const PARSE_ERROR = -32700;

/**
 * Whether a value is a JSON-RPC message.
 *
 * @param {*} value The value.
 * @return {boolean} True when it is.
 */
const isMessage = ( value ) =>
	!! value && typeof value === 'object' && value.jsonrpc === '2.0';

/**
 * Whether Claude Desktop waits for an answer to this message.
 *
 * @param {Object} message The message.
 * @return {boolean} True for a request.
 */
const isRequest = ( message ) =>
	typeof message.method === 'string' &&
	message.id !== undefined &&
	message.id !== null;

/**
 * A JSON-RPC error answer.
 *
 * @param {string|number|null} id      The request ID.
 * @param {number}             code    The error code.
 * @param {string}             message The text Claude Desktop shows.
 * @return {Object} The answer.
 */
const errorReply = ( id, code, message ) => ( {
	jsonrpc: '2.0',
	id,
	error: { code, message },
} );

/**
 * A header value the adapter accepts: printable ASCII as is, anything else
 * base64 in the form its 2026-07-28 transport decodes.
 *
 * @param {string} value The value.
 * @return {string} The header value.
 */
const headerValue = ( value ) =>
	/^[\x20-\x7E]*$/.test( value )
		? value
		: `=?base64?${ Buffer.from( value ).toString( 'base64' ) }?=`;

/**
 * The JSON-RPC messages in an HTTP answer.
 *
 * @param {Response} response The answer.
 * @return {Promise<Object[]>} The messages; empty when there are none.
 */
export async function readMessages( response ) {
	const text = await response.text();

	if ( ! text.trim() ) {
		return [];
	}

	let values = [];
	try {
		if (
			( response.headers.get( 'content-type' ) || '' ).includes(
				'text/event-stream'
			)
		) {
			values = text
				.split( /\r?\n\r?\n/ )
				.map( ( event ) =>
					event
						.split( /\r?\n/ )
						.filter( ( line ) => line.startsWith( 'data:' ) )
						.map( ( line ) => line.slice( 5 ).trimStart() )
						.join( '\n' )
				)
				.filter( Boolean )
				.map( ( data ) => JSON.parse( data ) );
		} else {
			values = [ JSON.parse( text ) ];
		}
	} catch {
		return [];
	}

	return values.flat().filter( isMessage );
}

export class Bridge {
	/**
	 * @param {Object}   options
	 * @param {string}   options.mcpUrl             The MCP URL.
	 * @param {Auth}     options.auth               The sign-in.
	 * @param {string}   options.userAgent          User-Agent header.
	 * @param {Function} options.write              Sends a message to Claude Desktop.
	 * @param {Function} options.log                Writes a line to stderr.
	 * @param {Function} [options.fetchImpl]        fetch.
	 * @param {number}   [options.requestTimeoutMs] How long one request may take.
	 */
	constructor( {
		mcpUrl,
		auth,
		userAgent,
		write,
		log,
		fetchImpl = globalThis.fetch,
		requestTimeoutMs = 5 * 60 * 1000,
	} ) {
		Object.assign( this, {
			mcpUrl,
			auth,
			userAgent,
			write,
			log,
			fetchImpl,
			requestTimeoutMs,
		} );
		this.host = new URL( mcpUrl ).host;
		this.sessionId = null;
		this.protocolVersion = null;
		this.initializeMessage = null;
		this.initializing = null;
		this.reconnecting = null;
		this.reconnects = 0;
	}

	/**
	 * Relay one message from Claude Desktop and write the answers. A request
	 * always gets an answer, an error when the site gave none.
	 *
	 * @param {Object} message The message.
	 * @return {Promise<void>}
	 */
	async handle( message ) {
		try {
			let replies;

			if ( message.method === 'initialize' ) {
				this.initializing = this.exchange( message );
				replies = await this.initializing;
			} else {
				await this.initializing?.catch( () => {} );
				replies = await this.exchange( message );
			}

			if ( isRequest( message ) && replies.length === 0 ) {
				throw new Error( `${ this.host } sent no answer.` );
			}

			replies.forEach( ( reply ) => this.write( reply ) );
		} catch ( error ) {
			this.log(
				`${ message.method || 'response' } failed: ${ error.message }`
			);

			if ( isRequest( message ) ) {
				this.write(
					errorReply( message.id, SERVER_ERROR, error.message )
				);
			}
		}
	}

	/**
	 * POST a message and read the answers, signing in again on a 401 and
	 * starting a new session when the site forgot the old one.
	 *
	 * @param {Object} message   The message.
	 * @param {Object} [retried] Which recoveries were already tried; `replay`
	 *                           marks the messages of a reconnect itself.
	 * @return {Promise<Object[]>} The answers.
	 */
	async exchange( message, retried = {} ) {
		// Wait for a new session rather than post without one.
		if ( this.reconnecting && ! retried.replay ) {
			await this.reconnecting.catch( () => {} );
		}

		// A new session that failed to start is tried again, not left out.
		if (
			! this.sessionId &&
			this.initializeMessage &&
			message.method !== 'initialize' &&
			! retried.replay
		) {
			this.reconnecting ??= this.reconnect().finally( () => {
				this.reconnecting = null;
			} );
			await this.reconnecting;
		}

		if ( message.method === 'initialize' ) {
			this.sessionId = null;
			this.protocolVersion = null;
		}

		const token = await this.auth.accessToken();
		const sentSession = this.sessionId;
		const response = await this.post( message, token );

		if ( response.status === 401 && ! retried.auth ) {
			await response.body?.cancel();
			await this.auth.renew( {
				rejected: token,
				challenge: response.headers.get( 'www-authenticate' ),
			} );
			return this.exchange( message, { ...retried, auth: true } );
		}

		// The adapter forgets a session after a day without use.
		if (
			response.status === 404 &&
			sentSession &&
			this.initializeMessage &&
			message.method !== 'initialize' &&
			! retried.session &&
			! retried.replay
		) {
			await response.body?.cancel();
			// Requests in flight at once share one new session, and one that
			// failed on the old session after it was replaced only retries.
			if ( this.sessionId === sentSession ) {
				this.log( 'The site ended the session; starting a new one.' );
				this.reconnecting ??= this.reconnect().finally( () => {
					this.reconnecting = null;
				} );
			}
			await this.reconnecting;
			return this.exchange( message, { ...retried, session: true } );
		}

		const replies = await readMessages( response );

		if ( message.method === 'initialize' && response.ok ) {
			this.sessionId = response.headers.get( 'mcp-session-id' );
			this.protocolVersion =
				replies.find( ( reply ) => reply.id === message.id )?.result
					?.protocolVersion ?? null;
			this.initializeMessage = message;
		}

		if ( replies.length === 0 && ! response.ok ) {
			throw new Error(
				`${ this.host } answered HTTP ${ response.status }.`
			);
		}

		return replies;
	}

	/**
	 * Replay Claude Desktop's initialize for a new session, without
	 * answering it again.
	 *
	 * @return {Promise<void>}
	 */
	async reconnect() {
		this.reconnects += 1;
		await this.exchange(
			{
				...this.initializeMessage,
				id: `albert-reconnect-${ this.reconnects }`,
			},
			{ replay: true }
		);
		await this.exchange(
			{
				jsonrpc: '2.0',
				method: 'notifications/initialized',
			},
			{ replay: true }
		);
	}

	/**
	 * Send one message.
	 *
	 * @param {Object}      message The message.
	 * @param {string|null} token   The access token.
	 * @return {Promise<Response>} The answer.
	 */
	async post( message, token ) {
		const headers = {
			Accept: 'application/json, text/event-stream',
			'Content-Type': 'application/json',
			'User-Agent': this.userAgent,
		};

		if ( token ) {
			headers.Authorization = `Bearer ${ token }`;
		}
		if ( this.sessionId ) {
			headers[ 'Mcp-Session-Id' ] = this.sessionId;
		}

		// A 2026-07-28 request names its own version; otherwise the one
		// initialize settled on. Initialize itself is sent without.
		const version =
			message.params?._meta?.[
				'io.modelcontextprotocol/protocolVersion'
			] ||
			( message.method !== 'initialize' && this.protocolVersion );
		if ( typeof version === 'string' ) {
			headers[ 'MCP-Protocol-Version' ] = version;
		}

		if ( typeof message.method === 'string' ) {
			headers[ 'Mcp-Method' ] = message.method;
			const name =
				message.method === 'resources/read'
					? message.params?.uri
					: message.params?.name;
			if (
				[ 'tools/call', 'resources/read', 'prompts/get' ].includes(
					message.method
				) &&
				typeof name === 'string'
			) {
				headers[ 'Mcp-Name' ] = headerValue( name );
			}
		}

		try {
			return await fetchSameOrigin( this.fetchImpl, this.mcpUrl, {
				method: 'POST',
				headers,
				body: JSON.stringify( message ),
				signal: AbortSignal.timeout( this.requestTimeoutMs ),
			} );
		} catch ( error ) {
			const reason =
				error.name === 'TimeoutError'
					? 'no answer in time'
					: error.cause?.code ||
					  error.cause?.message ||
					  error.message;
			throw new Error( `Could not reach ${ this.host } (${ reason }).` );
		}
	}

	/**
	 * End the session on the site, so it does not count against the user's
	 * limit until it expires. Best effort: Claude Desktop is already gone.
	 *
	 * @return {Promise<void>}
	 */
	async close() {
		if ( ! this.sessionId ) {
			return;
		}

		try {
			const token = this.auth.store.read().tokens?.access_token;
			const headers = {
				'Mcp-Session-Id': this.sessionId,
				'User-Agent': this.userAgent,
			};
			if ( token ) {
				headers.Authorization = `Bearer ${ token }`;
			}
			if ( this.protocolVersion ) {
				headers[ 'MCP-Protocol-Version' ] = this.protocolVersion;
			}
			const response = await fetchSameOrigin(
				this.fetchImpl,
				this.mcpUrl,
				{
					method: 'DELETE',
					headers,
					signal: AbortSignal.timeout( 2000 ),
				}
			);
			await response.body?.cancel();
		} catch {
			// Nothing to tell anyone.
		}
	}
}

/**
 * Run the bridge until Claude Desktop closes stdin.
 *
 * Everything that touches the outside world can be passed in, so tests run
 * it against a fake site with a fake browser.
 *
 * @param {Object}                         [options]
 * @param {Object}                         [options.env]            Environment variables.
 * @param {import('node:stream').Readable} [options.stdin]          Messages from Claude Desktop.
 * @param {import('node:stream').Writable} [options.stdout]         Messages to Claude Desktop; nothing else is written here.
 * @param {import('node:stream').Writable} [options.stderr]         Log lines.
 * @param {Function}                       [options.fetchImpl]      fetch.
 * @param {Function}                       [options.openBrowser]    Opens the approval page.
 * @param {string}                         [options.storeDirectory] Where the sign-in is kept.
 * @param {Object}                         [options.authOptions]    Extra Auth options, such as timeouts.
 * @return {Promise<number>} The exit code.
 */
export async function run( {
	env = process.env,
	stdin = process.stdin,
	stdout = process.stdout,
	stderr = process.stderr,
	fetchImpl = globalThis.fetch,
	openBrowser = systemOpenBrowser,
	storeDirectory,
	authOptions = {},
} = {} ) {
	const log = ( text ) => stderr.write( `[albert] ${ text }\n` );
	const write = ( message ) =>
		stdout.write( `${ JSON.stringify( message ) }\n` );
	const mcpUrl = env.ALBERT_MCP_URL;

	if ( ! mcpUrl ) {
		log(
			'No site address configured. Download the extension again from the site.'
		);
		return 1;
	}

	// A token sent over plain http to another computer can be read on the way.
	if ( ! isSecureUrl( mcpUrl ) ) {
		log(
			`${ mcpUrl } is not https. Albert connects over plain http only to this computer.`
		);
		return 1;
	}

	let successUrl = env.ALBERT_AUTH_SUCCESS_URL || null;
	if ( successUrl && ! /^https?:\/\//i.test( successUrl ) ) {
		successUrl = null;
	}

	const userAgent = env.ALBERT_USER_AGENT || 'Albert-ClaudeDesktop';
	const store = new Store(
		mcpUrl,
		storeDirectory ? { directory: storeDirectory } : {}
	);
	const auth = new Auth( {
		mcpUrl,
		store,
		openBrowser,
		userAgent,
		log,
		fetchImpl,
		successUrl,
		...authOptions,
	} );
	const bridge = new Bridge( {
		mcpUrl,
		auth,
		userAgent,
		write,
		log,
		fetchImpl,
	} );

	for await ( const line of readline.createInterface( {
		input: stdin,
		crlfDelay: Infinity,
	} ) ) {
		if ( ! line.trim() ) {
			continue;
		}

		let message;
		try {
			message = JSON.parse( line );
		} catch {
			write( errorReply( null, PARSE_ERROR, 'Not valid JSON.' ) );
			continue;
		}

		if ( ! isMessage( message ) ) {
			write(
				errorReply(
					message?.id ?? null,
					-32600,
					'Not a JSON-RPC 2.0 message.'
				)
			);
			continue;
		}

		// Not awaited: a slow tool call must not hold up the next request.
		bridge.handle( message );
	}

	await bridge.close();

	return 0;
}
