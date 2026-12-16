<?php
/**
 * Real requests to Albert's MCP route.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\Core\Plugin;
use Albert\Database\Tables;
use Albert\MCP\Server;
use Albert\OAuth\Entities\AccessTokenEntity;
use Albert\OAuth\Entities\ClientEntity;
use Albert\OAuth\Entities\ScopeEntity;
use Albert\OAuth\Repositories\AccessTokenRepository;
use Albert\OAuth\Repositories\ClientRepository;
use Albert\OAuth\Server\ConnectionContext;
use Albert\OAuth\Server\KeyManager;
use DateTimeImmutable;
use League\OAuth2\Server\CryptKey;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Transport\HttpTransport;
use WP_REST_Request;

/**
 * Sends requests with a connection's token through the adapter's own request handling.
 *
 * Use this, not the adapter's filters by hand, to test what an assistant gets:
 * the order in which the adapter checks and runs a call changes between versions.
 */
trait McpRequests {

	/**
	 * The connection's access token.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Register Albert's MCP route when an earlier test's hook reset dropped it.
	 *
	 * @return void
	 */
	private function ensure_route(): void {
		$route = '/' . Plugin::rest_namespace() . '/' . Server::ROUTE;
		if ( isset( rest_get_server()->get_routes()[ $route ] ) ) {
			return;
		}

		$server = McpAdapter::instance()->get_server( Server::SERVER_ID );
		$this->assertNotNull( $server, 'Albert\'s MCP server is created.' );

		new HttpTransport( $server->create_transport_context() );
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();
	}

	/**
	 * Send one JSON-RPC request to Albert's MCP route.
	 *
	 * @param string               $method The MCP method.
	 * @param array<string, mixed> $params Params besides `_meta`.
	 *
	 * @return array{status: int, data: array<string, mixed>, json: string}
	 */
	private function call( string $method, array $params = [] ): array {
		ConnectionContext::reset();
		wp_set_current_user( 0 );

		$body = [
			'jsonrpc' => '2.0',
			'id'      => 7,
			'method'  => $method,
			'params'  => $params + [
				'_meta' => [
					'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
					'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
					'io.modelcontextprotocol/clientInfo' => [
						'name'    => 'Test client',
						'version' => '1.0.0',
					],
				],
			],
		];

		$request = new WP_REST_Request( 'POST', '/albert/v1/mcp' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'mcp-protocol-version', '2026-07-28' );
		$request->set_header( 'mcp-method', $method );
		if ( isset( $params['name'] ) ) {
			$request->set_header( 'mcp-name', $params['name'] );
		}
		$request->set_header( 'authorization', 'Bearer ' . $this->token );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->token;
		$request->set_body( (string) wp_json_encode( $body ) );

		try {
			$response = rest_get_server()->dispatch( $request );
		} finally {
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
		}

		$json = (string) wp_json_encode( $response->get_data(), JSON_UNESCAPED_SLASHES );

		return [
			'status' => $response->get_status(),
			'data'   => (array) json_decode( $json, true ),
			'json'   => $json,
		];
	}

	/**
	 * Persist an access token for a user and return its JWT.
	 *
	 * @param int $user_id The token's user.
	 *
	 * @return string
	 */
	private function issue_token( int $user_id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test reset.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Tables::oauth()['clients'] ) );

		$created = ( new ClientRepository() )->createClient( 'Assistant', 'https://example.test/cb', true );

		$client = new ClientEntity();
		$client->setIdentifier( (string) $created['client_id'] );

		$token = new AccessTokenEntity();
		$token->setIdentifier( 'tok_' . $created['client_id'] );
		$token->setClient( $client );
		$token->setUserIdentifier( (string) $user_id );
		$token->setExpiryDateTime( new DateTimeImmutable( '+1 hour' ) );
		$token->addScope( new ScopeEntity( 'default' ) );
		$token->setPrivateKey( new CryptKey( KeyManager::get_private_key(), null, false ) );

		( new AccessTokenRepository() )->persistNewAccessToken( $token );

		return $token->toString();
	}
}
