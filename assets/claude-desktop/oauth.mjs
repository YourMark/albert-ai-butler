/**
 * Signs the bridge in to an Albert site, the way the MCP authorization spec
 * describes and Albert implements it: discovery, dynamic client
 * registration, authorization code with PKCE on a loopback redirect, and
 * refresh tokens.
 */

import { createHash, randomBytes } from 'node:crypto';
import http from 'node:http';

/**
 * The site answered with an OAuth error, as opposed to being unreachable.
 */
export class OAuthError extends Error {
	/**
	 * @param {string} code          The OAuth error code.
	 * @param {string} [description] The server's explanation.
	 * @param {number} [status]      The HTTP status, when it came from one.
	 */
	constructor( code, description, status = 0 ) {
		super( description ? `${ code }: ${ description }` : code );
		this.code = code;
		this.status = status;
	}

	/**
	 * Whether the site refused the saved sign-in itself, so only a new
	 * approval helps. A firewall's 403 or a rate limit's 429 is not that.
	 * `invalid_client` counts: the site deleted the registration, and no
	 * refresh token issued to it can work again.
	 *
	 * @return {boolean} True when the saved sign-in is dead.
	 */
	get rejectsSignIn() {
		return (
			( this.status === 400 || this.status === 401 ) &&
			( this.code === 'invalid_grant' || this.code === 'invalid_client' )
		);
	}
}

const REDIRECT_STATUSES = [ 301, 302, 303, 307, 308 ];

// Well under fetch's own 300 seconds: a hung endpoint holds the lock.
const REQUEST_TIMEOUT_MS = 30 * 1000;

/**
 * fetch, following a redirect only within the same origin.
 *
 * fetch follows redirects to any address by default, re-sending a POST body
 * (a refresh token, a code verifier, a tool call) to an address the https
 * check never saw. A 301 to 303 would also turn a POST into a GET without
 * its body, so only 307 and 308 are followed for one.
 *
 * @param {Function} fetchImpl fetch.
 * @param {string}   url       The URL.
 * @param {Object}   [init]    fetch options; `redirect` is always manual.
 * @param {number}   [hops]    Redirects still allowed.
 * @return {Promise<Response>} The final answer.
 */
export async function fetchSameOrigin( fetchImpl, url, init = {}, hops = 5 ) {
	const response = await fetchImpl( url, { ...init, redirect: 'manual' } );

	if ( ! REDIRECT_STATUSES.includes( response.status ) ) {
		return response;
	}

	await response.body?.cancel();

	const from = new URL( url );
	const location = response.headers.get( 'location' );
	let target = null;
	try {
		target = location ? new URL( location, from ) : null;
	} catch {
		target = null;
	}
	const keepsBody =
		( init.method || 'GET' ).toUpperCase() === 'GET' ||
		response.status === 307 ||
		response.status === 308;

	if (
		! target ||
		target.origin !== from.origin ||
		! isSecureUrl( target.href ) ||
		! keepsBody ||
		hops <= 0
	) {
		throw new Error(
			`${ from.host } redirected the request${
				target ? ` to ${ target.origin }` : ''
			}. Claude Desktop only follows a redirect within the same site; set the site address in the extension to where the site really answers.`
		);
	}

	return fetchSameOrigin( fetchImpl, target.href, init, hops - 1 );
}

/**
 * Whether a URL may carry a sign-in: https, or http to this computer only.
 * The same rule mcp-remote's SDK applied; Albert's guide relies on it.
 *
 * @param {string} url The URL.
 * @return {boolean} True when allowed.
 */
export function isSecureUrl( url ) {
	try {
		const { protocol, hostname } = new URL( url );
		return (
			protocol === 'https:' ||
			( protocol === 'http:' &&
				[ 'localhost', '127.0.0.1', '[::1]' ].includes( hostname ) )
		);
	} catch {
		return false;
	}
}

/**
 * The `resource_metadata` URL from a WWW-Authenticate header (RFC 9728 §5.1).
 *
 * @param {string|null} header The header value.
 * @return {string|null} The URL.
 */
export function resourceMetadataUrl( header ) {
	const match = /resource_metadata="([^"]+)"/.exec( header || '' );
	return match ? match[ 1 ] : null;
}

/**
 * A PKCE verifier and its S256 challenge (RFC 7636).
 *
 * @return {{verifier: string, challenge: string}} The pair.
 */
export function pkcePair() {
	const verifier = randomBytes( 32 ).toString( 'base64url' );
	const challenge = createHash( 'sha256' )
		.update( verifier )
		.digest( 'base64url' );

	return { verifier, challenge };
}

/**
 * GET a JSON document, or null when it is not there.
 *
 * @param {Function} fetchImpl fetch.
 * @param {string}   url       The URL.
 * @param {string}   userAgent User-Agent header.
 * @return {Promise<Object|null>} The document.
 */
async function getJson( fetchImpl, url, userAgent ) {
	const response = await fetchSameOrigin( fetchImpl, url, {
		headers: { Accept: 'application/json', 'User-Agent': userAgent },
		signal: AbortSignal.timeout( REQUEST_TIMEOUT_MS ),
	} );

	if ( ! response.ok ) {
		await response.body?.cancel();
		return null;
	}

	try {
		const data = await response.json();
		return data && typeof data === 'object' ? data : null;
	} catch {
		return null;
	}
}

/**
 * POST to an OAuth endpoint and read the JSON answer.
 *
 * @param {Function} fetchImpl fetch.
 * @param {string}   url       The endpoint.
 * @param {Object}   body      Form fields, or a JSON object when json is true.
 * @param {string}   userAgent User-Agent header.
 * @param {boolean}  [json]    Send JSON instead of a form.
 * @return {Promise<Object>} The answer.
 */
async function post( fetchImpl, url, body, userAgent, json = false ) {
	const response = await fetchSameOrigin( fetchImpl, url, {
		method: 'POST',
		headers: {
			Accept: 'application/json',
			'Content-Type': json
				? 'application/json'
				: 'application/x-www-form-urlencoded',
			'User-Agent': userAgent,
		},
		body: json
			? JSON.stringify( body )
			: new URLSearchParams( body ).toString(),
		signal: AbortSignal.timeout( REQUEST_TIMEOUT_MS ),
	} );

	let data = null;
	try {
		data = await response.json();
	} catch {
		data = null;
	}

	if ( response.ok && data && typeof data === 'object' ) {
		return data;
	}

	if ( response.status >= 400 && response.status < 500 ) {
		throw new OAuthError(
			data?.error || `http_${ response.status }`,
			data?.error_description || data?.message,
			response.status
		);
	}

	throw new Error(
		`${ new URL( url ).host } answered HTTP ${ response.status }.`
	);
}

/**
 * Find the site's authorization server.
 *
 * Albert's issuer is a path, and some hosts swallow a root `/.well-known/`,
 * so the issuer's own mid-path `.well-known` is tried before the RFC 8414
 * root form.
 *
 * @param {Object}      options
 * @param {Function}    options.fetchImpl fetch.
 * @param {string}      options.mcpUrl    The MCP URL.
 * @param {string|null} options.challenge The WWW-Authenticate header of a 401, if any.
 * @param {string}      options.userAgent User-Agent header.
 * @return {Promise<Object>} The endpoints, resource and scope.
 */
export async function discover( { fetchImpl, mcpUrl, challenge, userAgent } ) {
	const mcp = new URL( mcpUrl );
	// Albert serves its sign-in from the MCP URL's own origin. Holding every
	// discovered URL to it keeps a site's metadata from sending a code or
	// refresh token to another host, or to a port on this computer.
	const onSite = ( url ) => {
		try {
			return isSecureUrl( url ) && new URL( url ).origin === mcp.origin;
		} catch {
			return false;
		}
	};
	const trimmed = ( url ) => String( url ).replace( /\/$/, '' );
	const resourceCandidates = [
		resourceMetadataUrl( challenge ),
		`${ mcp.origin }/.well-known/oauth-protected-resource${ mcp.pathname }`,
		`${ mcp.origin }/.well-known/oauth-protected-resource`,
	].filter( Boolean );

	// RFC 9728 §3.3: a document about another resource is not this one's,
	// such as a root document a site answers for another MCP server.
	let resource = null;
	for ( const url of resourceCandidates ) {
		const candidate = onSite( url )
			? await getJson( fetchImpl, url, userAgent )
			: null;
		if (
			candidate &&
			( typeof candidate.resource !== 'string' ||
				trimmed( candidate.resource ) === trimmed( mcpUrl ) )
		) {
			resource = candidate;
			break;
		}
	}

	const named = resource?.authorization_servers?.[ 0 ];
	const issuer = trimmed( typeof named === 'string' ? named : mcp.origin );
	if ( ! onSite( issuer ) ) {
		throw new Error(
			`${ mcp.host } names a sign-in server on another site.`
		);
	}
	const issuerPath = new URL( issuer ).pathname.replace( /\/$/, '' );
	const issuerOrigin = new URL( issuer ).origin;
	const serverCandidates = [
		`${ issuer }/.well-known/oauth-authorization-server`,
		`${ issuerOrigin }/.well-known/oauth-authorization-server${ issuerPath }`,
		`${ issuer }/.well-known/openid-configuration`,
	];

	let server = null;
	for ( const url of serverCandidates ) {
		if ( ( server = await getJson( fetchImpl, url, userAgent ) ) ) {
			break;
		}
	}

	if ( ! server ) {
		throw new Error(
			`Could not find the sign-in details of ${ mcp.host }.`
		);
	}

	// RFC 8414 §3.3: the issuer must be the one the document was looked up for.
	// Without a protected resource document the issuer was a guess, so only
	// its origin is held to.
	if (
		named
			? trimmed( server.issuer ) !== issuer
			: ! onSite( String( server.issuer ) )
	) {
		throw new Error(
			`${ mcp.host } answered for another sign-in server (${ server.issuer }).`
		);
	}

	for ( const key of [
		'authorization_endpoint',
		'token_endpoint',
		'registration_endpoint',
	] ) {
		if ( typeof server[ key ] !== 'string' || ! onSite( server[ key ] ) ) {
			throw new Error( `${ mcp.host } has no usable ${ key }.` );
		}
	}

	const methods = server.code_challenge_methods_supported;
	if ( Array.isArray( methods ) && ! methods.includes( 'S256' ) ) {
		throw new Error( `${ mcp.host } does not support PKCE with S256.` );
	}

	return {
		authorization_endpoint: server.authorization_endpoint,
		token_endpoint: server.token_endpoint,
		registration_endpoint: server.registration_endpoint,
		resource:
			typeof resource?.resource === 'string' ? resource.resource : null,
		scope: Array.isArray( resource?.scopes_supported )
			? resource.scopes_supported.join( ' ' )
			: null,
	};
}

/**
 * A minimal page for the browser tab the sign-in ends in.
 *
 * @param {string} title The heading.
 * @param {string} text  The line below it.
 * @return {string} HTML.
 */
function page( title, text ) {
	return (
		`<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${ title }</title></head>` +
		`<body style="font-family: system-ui, sans-serif; max-width: 32rem; margin: 4rem auto; padding: 0 1rem;"><main><h1>${ title }</h1><p>${ text }</p></main></body></html>`
	);
}

/**
 * Listen on a free loopback port for the authorization server's redirect.
 *
 * A redirect with another state is answered and ignored, so a stray or
 * forged request cannot end the sign-in. The server closes after one valid
 * redirect, an error, or the timeout.
 *
 * @param {Object}      options
 * @param {string}      options.state      The state sent with the authorization request.
 * @param {string|null} options.successUrl Where to send the browser afterwards.
 * @param {number}      options.timeoutMs  How long to wait for approval.
 * @return {Promise<{redirectUri: string, code: Promise<string>, close: Function}>} The listener.
 */
export function listenForCallback( { state, successUrl, timeoutMs } ) {
	let settle;
	const code = new Promise( ( resolve, reject ) => {
		settle = { resolve, reject };
	} );
	// Read only once the browser is open; never an unhandled rejection before that.
	code.catch( () => {} );

	const server = http.createServer( ( request, response ) => {
		const url = new URL( request.url, 'http://127.0.0.1' );

		if ( request.method !== 'GET' || url.pathname !== '/callback' ) {
			response.writeHead( 404 ).end();
			return;
		}

		if ( url.searchParams.get( 'state' ) !== state ) {
			response.writeHead( 400, {
				'Content-Type': 'text/html; charset=utf-8',
			} );
			response.end(
				page(
					'Not this sign-in',
					'This answer does not belong to the sign-in Claude Desktop started. Close this tab.'
				)
			);
			return;
		}

		const error = url.searchParams.get( 'error' );
		const received = url.searchParams.get( 'code' );

		if ( error || ! received ) {
			response.writeHead( 200, {
				'Content-Type': 'text/html; charset=utf-8',
			} );
			response.end(
				page(
					'Not connected',
					'Claude Desktop was not connected. You can close this tab.'
				)
			);
			settle.reject(
				new OAuthError(
					error || 'invalid_request',
					url.searchParams.get( 'error_description' )
				)
			);
			return;
		}

		if ( successUrl ) {
			response.writeHead( 302, { Location: successUrl } ).end();
		} else {
			response.writeHead( 200, {
				'Content-Type': 'text/html; charset=utf-8',
			} );
			response.end(
				page(
					'Claude Desktop is connected',
					'You can close this tab and go back to Claude Desktop.'
				)
			);
		}
		settle.resolve( received );
	} );

	const timer = setTimeout(
		() =>
			settle.reject(
				new Error( 'Nobody approved the connection in time.' )
			),
		timeoutMs
	);
	const close = () => {
		clearTimeout( timer );
		server.close();
		server.closeAllConnections?.();
	};
	code.then( close, close );

	return new Promise( ( resolve, reject ) => {
		server.once( 'error', reject );
		server.listen( 0, '127.0.0.1', () => {
			resolve( {
				redirectUri: `http://127.0.0.1:${
					server.address().port
				}/callback`,
				code,
				close,
			} );
		} );
	} );
}

export class Auth {
	/**
	 * @param {Object}                      options
	 * @param {string}                      options.mcpUrl                The MCP URL.
	 * @param {import('./store.mjs').Store} options.store                 Where the sign-in is kept.
	 * @param {Function}                    options.openBrowser           Opens a URL; injected so tests never open one.
	 * @param {string}                      options.userAgent             User-Agent header.
	 * @param {Function}                    options.log                   Writes a line to stderr. Never given a secret.
	 * @param {Function}                    [options.fetchImpl]           fetch.
	 * @param {string|null}                 [options.successUrl]          Where the browser goes after approval.
	 * @param {number}                      [options.authTimeoutMs]       How long to wait for approval.
	 * @param {number}                      [options.retryAfterFailureMs] How long a failed approval stops a new browser window.
	 */
	constructor( {
		mcpUrl,
		store,
		openBrowser,
		userAgent,
		log,
		fetchImpl = globalThis.fetch,
		successUrl = null,
		authTimeoutMs = 5 * 60 * 1000,
		retryAfterFailureMs = 60 * 1000,
	} ) {
		Object.assign( this, {
			mcpUrl,
			store,
			openBrowser,
			userAgent,
			log,
			fetchImpl,
			successUrl,
			authTimeoutMs,
			retryAfterFailureMs,
		} );
		this.pending = null;
		this.metadata = null;
	}

	/**
	 * Whether a token is expired or about to be; a minute early, so it does
	 * not expire on the way.
	 *
	 * @param {Object} tokens Saved tokens.
	 * @return {boolean} True when expired.
	 */
	static isExpired( tokens ) {
		return (
			typeof tokens.expires_at === 'number' &&
			Date.now() > tokens.expires_at - 60 * 1000
		);
	}

	/**
	 * The access token to send, refreshed first when it has expired.
	 *
	 * @return {Promise<string|null>} The token, or null when not signed in.
	 */
	async accessToken() {
		const tokens = this.store.read().tokens;

		if ( ! tokens?.access_token ) {
			return null;
		}

		if ( Auth.isExpired( tokens ) && tokens.refresh_token ) {
			return this.renew( {
				rejected: tokens.access_token,
				challenge: null,
			} );
		}

		return tokens.access_token;
	}

	/**
	 * Get a new access token: from another instance, by refreshing, or by
	 * asking the user. Concurrent callers share one attempt.
	 *
	 * @param {Object}      options
	 * @param {string|null} options.rejected  The token the site refused, if any.
	 * @param {string|null} options.challenge The 401's WWW-Authenticate header, if any.
	 * @return {Promise<string>} The new access token.
	 */
	renew( { rejected, challenge } ) {
		if ( ! this.pending ) {
			this.pending = this.store
				.withLock( () => this.renewLocked( rejected, challenge ), {
					timeoutMs: this.authTimeoutMs + 30 * 1000,
				} )
				.finally( () => {
					this.pending = null;
				} );
		}

		return this.pending;
	}

	/**
	 * @param {string|null} rejected  The refused token.
	 * @param {string|null} challenge The WWW-Authenticate header.
	 * @return {Promise<string>} The new access token.
	 */
	async renewLocked( rejected, challenge ) {
		const saved = this.store.read();
		const tokens = saved.tokens;

		// Another instance renewed while this one waited for the lock.
		if (
			tokens?.access_token &&
			tokens.access_token !== rejected &&
			! Auth.isExpired( tokens )
		) {
			return tokens.access_token;
		}

		const metadata = await this.discover( saved, challenge );

		if ( tokens?.refresh_token && saved.client?.client_id ) {
			try {
				return await this.refresh(
					metadata,
					saved.client,
					tokens.refresh_token
				);
			} catch ( error ) {
				if (
					! ( error instanceof OAuthError && error.rejectsSignIn )
				) {
					// Keep the sign-in: the site may answer next time. A token
					// endpoint that moved is looked up again then.
					if ( error instanceof OAuthError && error.status === 404 ) {
						this.metadata = null;
						this.store.update( { metadata: undefined } );
					}
					throw error;
				}
				this.log(
					`The site refused the saved sign-in (${ error.code }); asking for approval again.`
				);
				this.store.update( { tokens: undefined } );
			}
		}

		// Do not open a window per request after the user closed or denied one.
		if (
			typeof saved.failed_at === 'number' &&
			Date.now() - saved.failed_at < this.retryAfterFailureMs
		) {
			throw new Error(
				'Claude Desktop is not connected to this site. Approve the connection in your browser, or try again in a minute.'
			);
		}

		try {
			return await this.authorize( metadata );
		} catch ( error ) {
			this.store.update( { failed_at: Date.now() } );
			throw error;
		}
	}

	/**
	 * The site's OAuth endpoints, discovered once per run; a saved copy is
	 * enough to refresh without a 401 to start from.
	 *
	 * @param {Object}      saved     The saved data.
	 * @param {string|null} challenge The WWW-Authenticate header.
	 * @return {Promise<Object>} The endpoints.
	 */
	async discover( saved, challenge ) {
		if ( this.metadata ) {
			return this.metadata;
		}

		if ( saved.metadata && ! challenge ) {
			return saved.metadata;
		}

		this.metadata = await discover( {
			fetchImpl: this.fetchImpl,
			mcpUrl: this.mcpUrl,
			challenge,
			userAgent: this.userAgent,
		} );
		this.store.update( { metadata: this.metadata } );

		return this.metadata;
	}

	/**
	 * Trade a refresh token for new tokens. Albert rotates refresh tokens, so
	 * the new one is saved before anything else can use the old one.
	 *
	 * @param {Object} metadata     The endpoints.
	 * @param {Object} client       The registered client.
	 * @param {string} refreshToken The refresh token.
	 * @return {Promise<string>} The new access token.
	 */
	async refresh( metadata, client, refreshToken ) {
		const fields = {
			grant_type: 'refresh_token',
			refresh_token: refreshToken,
			client_id: client.client_id,
		};
		if ( metadata.resource ) {
			fields.resource = metadata.resource;
		}

		const answer = await post(
			this.fetchImpl,
			metadata.token_endpoint,
			fields,
			this.userAgent
		);

		return this.save( answer, refreshToken );
	}

	/**
	 * Ask the user to approve in the browser, then trade the code for tokens.
	 *
	 * Registers a new client every time: approval is rare, and a saved client
	 * may have been removed on the site since, which would leave the user on
	 * an "unknown application" page with no way back.
	 *
	 * @param {Object} metadata The endpoints.
	 * @return {Promise<string>} The new access token.
	 */
	async authorize( metadata ) {
		const state = randomBytes( 32 ).toString( 'base64url' );
		const { verifier, challenge } = pkcePair();
		const callback = await listenForCallback( {
			state,
			successUrl: this.successUrl,
			timeoutMs: this.authTimeoutMs,
		} );

		try {
			const client = await post(
				this.fetchImpl,
				metadata.registration_endpoint,
				{
					client_name: 'Claude Desktop',
					redirect_uris: [ callback.redirectUri ],
					grant_types: [ 'authorization_code', 'refresh_token' ],
					response_types: [ 'code' ],
					token_endpoint_auth_method: 'none',
				},
				this.userAgent,
				true
			);

			if ( typeof client.client_id !== 'string' ) {
				throw new Error( 'The site did not register Claude Desktop.' );
			}
			this.store.update( { client: { client_id: client.client_id } } );

			const url = new URL( metadata.authorization_endpoint );
			const params = {
				response_type: 'code',
				client_id: client.client_id,
				redirect_uri: callback.redirectUri,
				state,
				code_challenge: challenge,
				code_challenge_method: 'S256',
			};
			if ( metadata.scope ) {
				params.scope = metadata.scope;
			}
			if ( metadata.resource ) {
				params.resource = metadata.resource;
			}
			for ( const [ key, value ] of Object.entries( params ) ) {
				url.searchParams.set( key, value );
			}

			this.log(
				`Approve the connection in your browser. If no window opened, visit: ${ url.href }`
			);
			try {
				await this.openBrowser( url.href );
			} catch ( error ) {
				this.log( `Could not open a browser: ${ error.message }` );
			}

			const code = await callback.code;
			const fields = {
				grant_type: 'authorization_code',
				code,
				redirect_uri: callback.redirectUri,
				client_id: client.client_id,
				code_verifier: verifier,
			};
			if ( metadata.resource ) {
				fields.resource = metadata.resource;
			}

			const answer = await post(
				this.fetchImpl,
				metadata.token_endpoint,
				fields,
				this.userAgent
			);
			this.log( 'Connected.' );

			return this.save( answer, null );
		} finally {
			callback.close();
		}
	}

	/**
	 * Save a token answer.
	 *
	 * @param {Object}      answer          The token endpoint's answer.
	 * @param {string|null} previousRefresh Kept when the answer has no new refresh token.
	 * @return {string} The access token.
	 */
	save( answer, previousRefresh ) {
		if ( typeof answer.access_token !== 'string' ) {
			throw new OAuthError(
				'invalid_token_response',
				'No access token in the answer.'
			);
		}

		const expiresIn = Number( answer.expires_in );
		this.store.update( {
			tokens: {
				access_token: answer.access_token,
				refresh_token:
					answer.refresh_token || previousRefresh || undefined,
				expires_at:
					expiresIn > 0 ? Date.now() + expiresIn * 1000 : undefined,
			},
			failed_at: undefined,
		} );

		return answer.access_token;
	}
}
