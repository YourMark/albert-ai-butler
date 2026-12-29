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

use Albert\Context\SiteContext;
use Albert\Contracts\Interfaces\Hookable;
use Albert\Core\AbilitiesRegistry;
use Albert\Core\AbilitiesState;
use Albert\Logging\ExecutionObserver;
use Albert\OAuth\Server\ConnectionContext;
use Throwable;
use WP\MCP\Abilities\AbilityNameSuggester;
use WP\MCP\Domain\Utils\AbilityArgumentNormalizer;
use WP_Ability;
use WP_Error;

/**
 * Leaves abilities the connected user may not run out of what they discover.
 *
 * Albert's server lists only the adapter's meta-tools, so `discover-abilities`
 * is where an assistant learns what it can do. The adapter lists every public
 * ability there and refuses only on execute. This leaves those abilities out of
 * discovery and of "did you mean" suggestions. Get-info and execute answer by
 * name as in 1.6.0. Off when `albert/mcp/hide_unauthorized_tools` returns false.
 *
 * @since 1.7.0
 */
class PermittedAbilities implements Hookable {

	/**
	 * The meta-tool that lists abilities.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const DISCOVER_TOOL = 'mcp-adapter/discover-abilities';

	/**
	 * The meta-tool that describes one ability.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const GET_INFO_TOOL = 'mcp-adapter/get-ability-info';

	/**
	 * The meta-tool that runs an ability.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const EXECUTE_TOOL = 'mcp-adapter/execute-ability';

	/**
	 * WordPress's content query, from 7.2.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const CONTENT_QUERY = 'core/content-query';

	/**
	 * Whether the last discovery result had abilities removed for this user.
	 *
	 * @since 1.7.0
	 * @var bool
	 */
	private static bool $hid_any = false;

	/**
	 * Register the hooks.
	 *
	 * Discovery at 16: after {@see DisabledAbilities} (15), before
	 * {@see DiscoveryContext} (20) reads the final list. The meta-tools'
	 * permission result before PHP_INT_MAX, where the loggers read it.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'mcp_adapter_tool_call_result', [ $this, 'hide_from_discovery' ], 16, 5 );
		add_filter( 'wp_ability_permission_result', [ $this, 'filter_suggestions' ], 10, 3 );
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
		if ( ! Server::is_albert_server( $server ) || ! self::is_tool( $tool_name, self::DISCOVER_TOOL ) || ! self::enabled() ) {
			return $result;
		}

		if ( ! is_array( $result ) || ! isset( $result['abilities'] ) || ! is_array( $result['abilities'] ) ) {
			return $result;
		}

		$kept = array_values(
			array_filter(
				$result['abilities'],
				static fn( $ability ): bool => ! is_array( $ability ) || ! is_string( $ability['name'] ?? null ) || self::permits( $ability['name'] )
			)
		);

		self::$hid_any       = count( $kept ) < count( $result['abilities'] );
		$result['abilities'] = $kept;

		return $result;
	}

	/**
	 * Whether the last discovery left out abilities this user may not run.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function hid_any(): bool {
		return self::$hid_any;
	}

	/**
	 * Suggest only abilities this user may run when a name is not found.
	 *
	 * This is the meta-tool's own permission result. A known name keeps the
	 * answer it had in 1.6.0, for get-info and execute alike, so a caller that
	 * names an ability still gets its real permission error.
	 *
	 * @param mixed  $permission   The meta-tool's permission result.
	 * @param string $ability_name The ability whose permission was checked.
	 * @param mixed  $input        The meta-tool's input: `ability_name` and `parameters`.
	 *
	 * @return mixed The result unchanged, or the not-found error with filtered suggestions.
	 * @since 1.7.0
	 */
	public function filter_suggestions( mixed $permission, string $ability_name, mixed $input = null ): mixed {
		if ( ( $ability_name !== self::EXECUTE_TOOL && $ability_name !== self::GET_INFO_TOOL ) || ConnectionContext::client_id() === null || ! self::enabled() ) {
			return $permission;
		}

		$target = is_array( $input ) ? ( $input['ability_name'] ?? null ) : null;

		if ( ! is_string( $target ) || $target === '' || ! is_wp_error( $permission ) || $permission->get_error_code() !== 'ability_not_found' ) {
			return $permission;
		}

		return self::not_found( $target );
	}

	/**
	 * Whether the current user may use an ability at all.
	 *
	 * The ability's permission check without input. A check that throws leaves
	 * the ability shown, and execute decides with the real input.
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

		$ability = wp_get_ability( $ability_name );

		if ( ! $ability instanceof WP_Ability ) {
			return true;
		}

		$visible = self::check( $ability );

		/**
		 * Filters whether an ability is shown to, and callable by, the connected user.
		 *
		 * For an ability whose permission check needs input to answer correctly.
		 * Execute still runs the ability's own check with the real input.
		 *
		 * @since 1.7.0
		 *
		 * @param bool   $visible      Whether the user may use the ability at all.
		 * @param string $ability_name The ability name.
		 * @param int    $user_id      The connected user.
		 */
		return (bool) apply_filters( 'albert/mcp/ability_visible', $visible, $ability_name, get_current_user_id() );
	}

	/**
	 * Run the ability's permission check the way an MCP call with no arguments would.
	 *
	 * Unobserved: this is a question, not a call, so it must not be logged or
	 * replace the denial a real call left for the logger. Core turns a callback
	 * that throws into `ability_callback_exception`; a filter that throws is
	 * caught here. Neither is a no, and nor is a refusal that {@see self::undecided()}.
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

		foreach ( self::probes( $ability->get_name(), $input ) as $probe ) {
			try {
				$result = ExecutionObserver::unobserved( static fn() => $ability->check_permissions( $probe ) );
			} catch ( Throwable ) {
				return true;
			}

			if ( $result === true || ( is_wp_error( $result ) && $result->get_error_code() === 'ability_callback_exception' ) ) {
				return true;
			}

			if ( self::undecided( $ability, $result ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a refusal may only mean that the check had no input to judge.
	 *
	 * Another plugin's check often looks at one item: WooCommerce refuses to
	 * update a product when asked without its ID, an administrator too. Such an
	 * ability stays listed, as in 1.6.0, and execute asks again with the ID.
	 * Only for people who work on the site, so a customer is not shown a shop's
	 * order tools. Albert's own abilities answer without input, and so does a
	 * rule of Albert Premium.
	 *
	 * @param WP_Ability $ability The ability.
	 * @param mixed      $result  What its check returned: false or an error.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function undecided( WP_Ability $ability, mixed $result ): bool {
		if ( $ability->get_name() === self::CONTENT_QUERY || preg_match( '#^albert(-[a-z]+)*/#', $ability->get_name() ) === 1 ) {
			return false;
		}

		if ( is_wp_error( $result ) && $result->get_error_code() === 'albert_permission_denied' ) {
			return false;
		}

		return SiteContext::for_editors() && self::requires_input( $ability->get_input_schema() );
	}

	/**
	 * Whether an input schema requires a property, itself or in one of its alternatives.
	 *
	 * @param array<string, mixed> $schema The ability's input schema.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function requires_input( array $schema ): bool {
		if ( ! empty( $schema['required'] ) ) {
			return true;
		}

		foreach ( [ 'anyOf', 'oneOf', 'allOf' ] as $key ) {
			foreach ( is_array( $schema[ $key ] ?? null ) ? $schema[ $key ] : [] as $part ) {
				if ( is_array( $part ) && ! empty( $part['required'] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The inputs to ask an ability's permission check with.
	 *
	 * Core's content query answers no without `where.type`, whoever asks, so it
	 * is asked once per post type it exposes: a user who may query any of them
	 * may use it.
	 *
	 * @param string $ability_name The ability name.
	 * @param mixed  $input        The input an MCP call with no arguments would pass.
	 *
	 * @return list<mixed>
	 * @since 1.7.0
	 */
	private static function probes( string $ability_name, mixed $input ): array {
		if ( $ability_name !== self::CONTENT_QUERY ) {
			return [ $input ];
		}

		$probes = [];
		foreach ( get_post_types( [ 'show_in_abilities' => true ] ) as $type ) {
			$probes[] = [ 'where' => [ 'type' => $type ] ];
		}

		return $probes !== [] ? $probes : [ $input ];
	}

	/**
	 * The adapter's answer for an unknown name, with suggestions this user may run.
	 *
	 * Built with the adapter's own wording so a hidden ability and an unknown
	 * one read the same.
	 *
	 * @param string $ability_name The ability name the client asked for.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private static function not_found( string $ability_name ): WP_Error {
		$suggestions = [];

		if ( class_exists( AbilityNameSuggester::class ) ) {
			$suggestions = array_slice(
				array_values(
					array_filter(
						AbilityNameSuggester::suggest( $ability_name, 10 ),
						static fn( string $name ): bool => AbilitiesState::is_enabled( $name ) && self::permits( $name )
					)
				),
				0,
				3
			);
		}

		return new WP_Error(
			'ability_not_found',
			self::not_found_message( $ability_name, $suggestions ),
			[ 'suggestions' => $suggestions ]
		);
	}

	/**
	 * The adapter's not-found message, word for word.
	 *
	 * Copied from `McpAbilityHelperTrait::ability_not_found_message()`, which is
	 * protected. Keep the two in step, or hidden and unknown names read differently.
	 *
	 * @param string        $ability_name The ability name the client asked for.
	 * @param array<string> $suggestions  Names to suggest.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function not_found_message( string $ability_name, array $suggestions ): string {
		if ( $suggestions !== [] ) {
			return sprintf(
				'Ability \'%1$s\' not found on this WordPress site. Closest abilities you can call: %2$s. Use one of these if it does what you need; guessing other spellings will not find \'%1$s\'.',
				$ability_name,
				implode( ', ', $suggestions )
			);
		}

		return sprintf(
			'Ability \'%s\' not found on this WordPress site, and no ability you can call has a similar name. Call the mcp-adapter-discover-abilities tool to see what this site offers, or tell the user this site cannot do it.',
			$ability_name
		);
	}

	/**
	 * Whether hiding is on: the 1.3.0 opt-out filter switches it off, discovery and get-info alike.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function enabled(): bool {
		/** This filter is documented in src/MCP/Server.php */
		return (bool) apply_filters( 'albert/mcp/hide_unauthorized_tools', true );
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
