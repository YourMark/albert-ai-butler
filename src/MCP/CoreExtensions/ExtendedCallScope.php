<?php
/**
 * Which MCP calls get Albert's extensions to core abilities
 *
 * @package Albert
 * @subpackage MCP\CoreExtensions
 * @since      1.7.0
 */

namespace Albert\MCP\CoreExtensions;

defined( 'ABSPATH' ) || exit;

use Albert\MCP\Server;

/**
 * Decides whether an MCP call is one Albert extends.
 *
 * Albert's own server, and the MCP Adapter's default server that sites
 * connected through before Albert had its own. Never another plugin's server,
 * and never REST or a direct `execute()`: those reach the registry, which
 * Albert leaves as core ships it.
 *
 * @since 1.7.0
 */
final class ExtendedCallScope {

	/**
	 * The MCP Adapter's own default server.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const DEFAULT_SERVER_ID = 'mcp-adapter-default-server';

	/**
	 * Whether a call on this server gets Albert's extensions.
	 *
	 * @param mixed $server The MCP server firing the adapter hook.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function applies( mixed $server ): bool {
		if ( Server::is_albert_server( $server ) ) {
			return true;
		}

		return is_object( $server ) && method_exists( $server, 'get_server_id' ) && $server->get_server_id() === self::DEFAULT_SERVER_ID;
	}
}
