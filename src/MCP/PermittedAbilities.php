<?php
/**
 * Abilities the connected user may not run, on Albert's MCP server only.
 *
 * @package Albert
 * @subpackage MCP
 * @since      1.7.0
 */

namespace Albert\MCP;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\Core\AbilitiesRegistry;
use Albert\Logging\ExecutionObserver;
use Albert\OAuth\Server\ConnectionContext;
use Throwable;
use WP\MCP\Domain\Utils\AbilityArgumentNormalizer;
use WP_Ability;
use WP_Error;

/**
 * Makes an ability the connected user may not run look absent to them.
 *
 * Albert's server lists only the adapter's meta-tools, so `discover-abilities`
 * is where an assistant learns what it can do. The adapter lists every public
 * ability there and only refuses on execute, so an assistant was offered tools
 * it could never run. This leaves them out of discovery and answers get-info
 * and execute for them as for an unknown name.
 *
 * "May run" is the ability's own permission check with no input, the same
 * check discovery can make: may this user use this ability at all. Abilities
 * that also check per object (one post, one order) still do so on execute, and
 * keep their own message there.
 *
 * @since 1.7.0
 */
class PermittedAbilities implements Hookable {

	private const DISCOVER_TOOL = 'mcp-adapter/discover-abilities';
	private const GET_INFO_TOOL = 'mcp-adapter/get-ability-info';
	private const EXECUTE_TOOL  = 'mcp-adapter/execute-ability';

	/**
	 * Verdicts already reached this request, by ability name.
	 *
	 * @since 1.7.0
	 * @var array<string, bool>
	 */
	private static array $verdicts = [];

	/**
	 * Register the hooks.
	 *
	 * Discovery at 16: after {@see DisabledAbilities} (15), before
	 * {@see DiscoveryContext} (20) reads the final list. Execute's permission
	 * result before PHP_INT_MAX, where the loggers read it.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'mcp_adapter_tool_call_result', [ $this, 'hide_from_discovery' ], 16, 5 );
		add_filter( 'mcp_adapter_pre_tool_call', [ $this, 'refuse_info' ], 10, 4 );
		add_filter( 'wp_ability_permission_result', [ $this, 'refuse_execute' ], 10, 3 );
	}

	/**
	 * Leave abilities the user may not run out of the discovery result.
	 *
	 * @param mixed  $result    The tool execution result.
	 * @param mixed  $args      The tool arguments (unused, discovery takes none).
	 * @param string $tool_name The tool that was called.
	 * @param mixed  $mcp_tool  The adapter's tool instance (unused).
	 * @param mixed  $server    The MCP server firing the filter.
	 *
	 * @return mixed The result, without abilities the user may not run.
	 * @since 1.7.0
	 */
	public function hide_from_discovery( $result, $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Hook signature.
		if ( ! Server::is_albert_server( $server ) || ! self::is_tool( $tool_name, self::DISCOVER_TOOL ) ) {
			return $result;
		}

		if ( ! is_array( $result ) || ! isset( $result['abilities'] ) || ! is_array( $result['abilities'] ) ) {
			return $result;
		}

		$result['abilities'] = array_values(
			array_filter(
				$result['abilities'],
				static fn( $ability ): bool => ! is_array( $ability ) || ! is_string( $ability['name'] ?? null ) || self::permits( $ability['name'] )
			)
		);

		return $result;
	}

	/**
	 * Answer get-info for an ability the user may not run as for an unknown one.
	 *
	 * The adapter's get-info only checks that the ability is public, so without
	 * this an assistant could still read the schema of what discovery hid.
	 *
	 * @param mixed  $args      The tool arguments.
	 * @param string $tool_name The tool being called.
	 * @param mixed  $mcp_tool  The adapter's tool instance (unused).
	 * @param mixed  $server    The MCP server firing the filter.
	 *
	 * @return mixed The arguments unchanged, or a WP_Error that stops the call.
	 * @since 1.7.0
	 */
	public function refuse_info( $args, string $tool_name, $mcp_tool = null, $server = null ): mixed {
		if ( ! is_array( $args ) || ! Server::is_albert_server( $server ) || ! self::is_tool( $tool_name, self::GET_INFO_TOOL ) ) {
			return $args;
		}

		$ability_name = $args['ability_name'] ?? null;

		if ( ! is_string( $ability_name ) || $ability_name === '' || self::permits( $ability_name ) ) {
			return $args;
		}

		return self::not_found( $ability_name );
	}

	/**
	 * Turn execute's refusal into "not found" when the user may not run the ability at all.
	 *
	 * The adapter checks permission before any tool filter runs, so this is the
	 * only place to change what the assistant reads. Only the meta-tool's result
	 * changes: the inner ability's denial, which the loggers record, is untouched.
	 *
	 * @param mixed  $permission   The meta-tool's permission result.
	 * @param string $ability_name The ability whose permission was checked.
	 * @param mixed  $input        The meta-tool's input: `ability_name` and `parameters`.
	 *
	 * @return mixed The result unchanged, or the not-found error.
	 * @since 1.7.0
	 */
	public function refuse_execute( mixed $permission, string $ability_name, mixed $input = null ): mixed {
		if ( $permission === true || $ability_name !== self::EXECUTE_TOOL || ConnectionContext::client_id() === null ) {
			return $permission;
		}

		$target = is_array( $input ) ? ( $input['ability_name'] ?? null ) : null;

		// An unknown or private ability is already refused as not found.
		if ( ! is_string( $target ) || ! wp_has_ability( $target ) || self::permits( $target ) ) {
			return $permission;
		}

		return self::not_found( $target );
	}

	/**
	 * Whether the current user may use an ability at all.
	 *
	 * An ability that is not registered is not Albert's to hide: the adapter
	 * already answers for it.
	 *
	 * @param string $ability_name The ability name.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function permits( string $ability_name ): bool {
		if ( AbilitiesRegistry::is_transport_ability( $ability_name ) || ! wp_has_ability( $ability_name ) ) {
			return true;
		}

		$key = get_current_user_id() . ':' . $ability_name;

		if ( ! isset( self::$verdicts[ $key ] ) ) {
			$ability = wp_get_ability( $ability_name );

			self::$verdicts[ $key ] = $ability instanceof WP_Ability && self::check( $ability );
		}

		return self::$verdicts[ $key ];
	}

	/**
	 * Forget this request's verdicts.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function reset(): void {
		self::$verdicts = [];
	}

	/**
	 * Run the ability's permission check the way an MCP call with no arguments would.
	 *
	 * Unobserved: this is a question, not a call, so it must not be logged or
	 * replace the denial a real call left for the logger. A check that throws
	 * hides the ability, since a broken check is not a yes.
	 *
	 * @param WP_Ability $ability The ability.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function check( WP_Ability $ability ): bool {
		$input = class_exists( AbilityArgumentNormalizer::class )
			? AbilityArgumentNormalizer::normalize( $ability, null )
			: null;

		try {
			return ExecutionObserver::unobserved( static fn() => $ability->check_permissions( $input ) ) === true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The answer for an ability the user may not run: the same as for one that does not exist.
	 *
	 * @param string $ability_name The ability name the client asked for.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private static function not_found( string $ability_name ): WP_Error {
		return new WP_Error(
			'ability_not_found',
			sprintf(
				/* translators: %s: ability name */
				__( 'Ability "%s" not found on this WordPress site. Call the mcp-adapter-discover-abilities tool to see what you can use here, or tell the user this site cannot do it.', 'albert-ai-butler' ),
				$ability_name
			),
			[ 'status' => 404 ]
		);
	}

	/**
	 * Whether a tool name is the given meta-tool, in either spelling.
	 *
	 * @param string $tool_name The tool name as the adapter reports it.
	 * @param string $tool      The meta-tool's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function is_tool( string $tool_name, string $tool ): bool {
		return str_replace( '/', '-', $tool_name ) === str_replace( '/', '-', $tool );
	}
}
