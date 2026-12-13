/**
 * A fake Albert site for the bridge tests: the MCP endpoint and the OAuth
 * server, on a loopback port, with switches to break each part.
 */

import { createHash, randomBytes } from 'node:crypto';
import http from 'node:http';

const id = () => randomBytes( 8 ).toString( 'hex' );

/**
 * Read a request body.
 *
 * @param {http.IncomingMessage} request The request.
 * @return {Promise<string>} The body.
 */
async function body( request ) {
	let text = '';
	for await ( const chunk of request ) {
		text += chunk;
	}
	return text;
}

/**
 * Start a fake site.
 *
 * @param {Object} [options]
 * @param {number} [options.tokenTtl] Access token lifetime in seconds.
 * @return {Promise<Object>} The site: its URLs, what it saw, and switches.
 */
export async function startFakeSite( { tokenTtl = 3600 } = {} ) {
	const site = {
		tokenTtl,
		clients: new Map(),
		codes: new Map(),
		accessTokens: new Set(),
		refreshTokens: new Map(),
		sessions: new Set(),
		requests: [],
		registrations: 0,
		refreshes: 0,
		deletes: 0,
		// { path, status, location }: answer the next request to path with a redirect.
		redirect: null,
		// { status, data }: answer refresh requests with this instead.
		refreshAnswer: null,
		// Answer the next initialize with this HTTP status instead.
		failInitialize: null,
	};

	const json = ( response, status, data, headers = {} ) => {
		response.writeHead( status, {
			'Content-Type': 'application/json',
			...headers,
		} );
		response.end( data === null ? '' : JSON.stringify( data ) );
	};

	const issue = ( clientId ) => {
		const access = `at-${ id() }`;
		const refresh = `rt-${ id() }`;
		site.accessTokens.add( access );
		site.refreshTokens.set( refresh, clientId );
		return {
			access_token: access,
			refresh_token: refresh,
			token_type: 'Bearer',
			expires_in: site.tokenTtl,
		};
	};

	const server = http.createServer( async ( request, response ) => {
		const url = new URL( request.url, site.origin );
		const text = await body( request );

		if ( site.redirect?.path === url.pathname ) {
			const { status, location } = site.redirect;
			site.redirect = null;
			response.writeHead( status, { Location: location } );
			return response.end();
		}

		if ( url.pathname === '/.well-known/oauth-protected-resource' ) {
			return json( response, 200, {
				resource: site.mcpUrl,
				authorization_servers: [ `${ site.origin }/oauth` ],
				scopes_supported: [ 'default' ],
			} );
		}

		if (
			url.pathname === '/oauth/.well-known/oauth-authorization-server'
		) {
			return json( response, 200, {
				issuer: `${ site.origin }/oauth`,
				authorization_endpoint: `${ site.origin }/oauth/authorize`,
				token_endpoint: `${ site.origin }/oauth/token`,
				registration_endpoint: `${ site.origin }/oauth/register`,
				code_challenge_methods_supported: [ 'S256' ],
			} );
		}

		if ( url.pathname === '/oauth/register' && request.method === 'POST' ) {
			const data = JSON.parse( text );
			const clientId = `client-${ id() }`;
			site.registrations += 1;
			site.clients.set( clientId, data );
			return json( response, 201, {
				client_id: clientId,
				redirect_uris: data.redirect_uris,
				token_endpoint_auth_method: 'none',
			} );
		}

		if ( url.pathname === '/oauth/token' && request.method === 'POST' ) {
			const form = new URLSearchParams( text );

			if ( form.get( 'grant_type' ) === 'authorization_code' ) {
				const code = site.codes.get( form.get( 'code' ) );
				site.codes.delete( form.get( 'code' ) );
				const verified =
					code &&
					code.clientId === form.get( 'client_id' ) &&
					code.redirectUri === form.get( 'redirect_uri' ) &&
					code.challenge ===
						createHash( 'sha256' )
							.update( form.get( 'code_verifier' ) || '' )
							.digest( 'base64url' );

				return verified
					? json( response, 200, issue( code.clientId ) )
					: json( response, 400, { error: 'invalid_grant' } );
			}

			if ( form.get( 'grant_type' ) === 'refresh_token' ) {
				if ( site.refreshAnswer ) {
					return json(
						response,
						site.refreshAnswer.status,
						site.refreshAnswer.data
					);
				}
				const clientId = site.refreshTokens.get(
					form.get( 'refresh_token' )
				);
				if ( ! clientId || clientId !== form.get( 'client_id' ) ) {
					return json( response, 400, {
						error: 'invalid_grant',
						error_description: 'The refresh token is invalid.',
					} );
				}
				site.refreshes += 1;
				site.refreshTokens.delete( form.get( 'refresh_token' ) );
				return json( response, 200, issue( clientId ) );
			}

			return json( response, 400, { error: 'unsupported_grant_type' } );
		}

		if ( url.pathname === '/mcp' ) {
			const token = ( request.headers.authorization || '' ).replace(
				/^Bearer /,
				''
			);

			if ( ! site.accessTokens.has( token ) ) {
				return json(
					response,
					401,
					{ code: 'unauthorized', message: 'Unauthorized' },
					{
						'WWW-Authenticate': `Bearer realm="MCP", resource_metadata="${ site.origin }/.well-known/oauth-protected-resource"`,
					}
				);
			}

			if ( request.method === 'DELETE' ) {
				site.deletes += 1;
				site.sessions.delete( request.headers[ 'mcp-session-id' ] );
				return json( response, 200, null );
			}

			const message = JSON.parse( text );
			site.requests.push( { message, headers: request.headers } );

			if ( message.method === 'initialize' && site.failInitialize ) {
				const status = site.failInitialize;
				site.failInitialize = null;
				return json( response, status, null );
			}

			if ( message.method === 'initialize' ) {
				const session = `session-${ id() }`;
				site.sessions.add( session );
				return json(
					response,
					200,
					{
						jsonrpc: '2.0',
						id: message.id,
						result: {
							protocolVersion: '2025-11-25',
							capabilities: { tools: {} },
							serverInfo: { name: 'fake', version: '1' },
						},
					},
					{ 'Mcp-Session-Id': session }
				);
			}

			if ( ! site.sessions.has( request.headers[ 'mcp-session-id' ] ) ) {
				return json(
					response,
					404,
					message.id === undefined
						? null
						: {
								jsonrpc: '2.0',
								id: message.id,
								error: {
									code: -32001,
									message: 'Session not found',
								},
						  }
				);
			}

			if ( message.id === undefined ) {
				return json( response, 202, null );
			}

			if ( message.method === 'test/sse' ) {
				response.writeHead( 200, {
					'Content-Type': 'text/event-stream',
				} );
				return response.end(
					`event: message\ndata: ${ JSON.stringify( {
						jsonrpc: '2.0',
						id: message.id,
						result: { streamed: true },
					} ) }\n\n`
				);
			}

			return json( response, 200, {
				jsonrpc: '2.0',
				id: message.id,
				result: { echo: message.params ?? null },
			} );
		}

		json( response, 404, { error: 'not_found' } );
	} );

	await new Promise( ( resolve ) =>
		server.listen( 0, '127.0.0.1', resolve )
	);

	site.origin = `http://127.0.0.1:${ server.address().port }`;
	site.mcpUrl = `${ site.origin }/mcp`;
	site.close = () =>
		new Promise( ( resolve ) => {
			server.closeAllConnections();
			server.close( resolve );
		} );

	/**
	 * A browser that approves: checks the request like Albert's page does,
	 * then follows the redirect to the bridge's callback.
	 *
	 * @param {Object} [overrides] Query values to send back instead.
	 * @return {Function} An openBrowser replacement that records its calls.
	 */
	site.approvingBrowser = ( overrides = {} ) => {
		const opener = async ( address ) => {
			opener.calls.push( address );
			const query = new URL( address ).searchParams;
			const client = site.clients.get( query.get( 'client_id' ) );

			if (
				! client ||
				! client.redirect_uris.includes(
					query.get( 'redirect_uri' )
				) ||
				query.get( 'code_challenge_method' ) !== 'S256'
			) {
				throw new Error(
					'The fake site refused the authorization request.'
				);
			}

			const code = `code-${ id() }`;
			site.codes.set( code, {
				clientId: query.get( 'client_id' ),
				redirectUri: query.get( 'redirect_uri' ),
				challenge: query.get( 'code_challenge' ),
			} );

			const callback = new URL( query.get( 'redirect_uri' ) );
			callback.searchParams.set( 'code', code );
			callback.searchParams.set( 'state', query.get( 'state' ) );
			for ( const [ key, value ] of Object.entries( overrides ) ) {
				callback.searchParams.set( key, value );
			}

			// Like a browser: the bridge's callback answers after the code arrives.
			setImmediate( () =>
				fetch( callback, { redirect: 'manual' } ).catch( () => {} )
			);
		};
		opener.calls = [];

		return opener;
	};

	return site;
}
