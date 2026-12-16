<?php
/**
 * Abilities offered as their own MCP tool.
 *
 * @package Albert
 * @subpackage MCP
 * @since      1.7.0
 */

namespace Albert\MCP;

defined( 'ABSPATH' ) || exit;

use Albert\Logging\ExecutionLogMarker;
use Albert\Contracts\Interfaces\Hookable;
use Albert\Core\AbilitiesState;
use WP_Error;

/**
 * Abilities listed in tools/list beside the three meta-tools.
 *
 * Only a tool's own result can be an MCP image block: execute-ability wraps
 * every result in JSON text, so an image sent through it arrives as base64
 * characters the assistant cannot see.
 *
 * @since 1.7.0
 */
class DirectTools implements Hookable {

	/**
	 * The abilities that are their own tool.
	 *
	 * @since 1.7.0
	 * @var array<int, string>
	 */
	public const ABILITIES = [
		'albert/view-image',
	];

	/**
	 * Direct tools whose call this request is logged already, or needs no row.
	 *
	 * @since 1.7.0
	 * @var array<string, true>
	 */
	private static array $reported = [];

	/**
	 * Register the adapter filters.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'mcp_adapter_pre_tool_call', [ $this, 'refuse_through_execute' ], 10, 4 );
		add_filter( 'mcp_adapter_pre_tool_call', [ $this, 'refuse_switched_off' ], 10, 4 );
		add_action( 'albert/abilities/after_execute', [ self::class, 'note_failure' ], 10, 3 );
		add_action( 'wp_ability_invoked', [ self::class, 'note_invoked' ], 10, 1 );
		add_filter( 'wp_ability_validate_input', [ $this, 'note_input_error' ], PHP_INT_MAX, 3 );
		add_filter( 'mcp_adapter_tool_call_result', [ $this, 'name_the_tool' ], 20, 5 );
	}

	/**
	 * Tell the assistant, where it discovers a direct tool's ability, to call the tool itself.
	 *
	 * Added here and not to the ability's description, which owners read on the Abilities screen.
	 *
	 * @param mixed  $result    The meta-tool's result.
	 * @param mixed  $args      The tool arguments (unused).
	 * @param string $tool_name The tool that ran.
	 * @param mixed  $mcp_tool  The adapter's tool instance (unused).
	 * @param mixed  $server    The MCP server firing the filter.
	 *
	 * @return mixed The result, with the hint on each direct tool's description.
	 * @since 1.7.0
	 */
	public function name_the_tool( $result, $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( ! is_array( $result ) || ! Server::is_albert_server( $server ) ) {
			return $result;
		}

		$tool = str_replace( '/', '-', $tool_name );

		if ( $tool === 'mcp-adapter-get-ability-info' ) {
			return self::with_hint( $result );
		}

		if ( $tool === 'mcp-adapter-discover-abilities' && isset( $result['abilities'] ) && is_array( $result['abilities'] ) ) {
			$result['abilities'] = array_map( [ self::class, 'with_hint' ], $result['abilities'] );
		}

		return $result;
	}

	/**
	 * An ability entry with the call-it-directly hint, when it is a direct tool.
	 *
	 * @param mixed $entry An ability as discover-abilities or get-ability-info returns it.
	 *
	 * @return mixed
	 * @since 1.7.0
	 */
	private static function with_hint( $entry ): mixed {
		if ( ! is_array( $entry ) || ! is_string( $entry['name'] ?? null ) || ! is_string( $entry['description'] ?? null ) ) {
			return $entry;
		}

		$ability = self::ability_for( $entry['name'] );
		if ( $ability === null ) {
			return $entry;
		}

		$entry['description'] .= ' ' . sprintf(
			/* translators: %s: MCP tool name, such as albert-view-image. execute-ability is a tool name: keep it as it is. */
			__( 'Call it as its own tool, %s, not through execute-ability.', 'albert-ai-butler' ),
			str_replace( '/', '-', $ability )
		);

		return $entry;
	}

	/**
	 * Remember a direct tool whose ability was invoked.
	 *
	 * From there its outcome is logged as any call's is, and an input
	 * rejection gets no row, so the request's own error must not add one.
	 *
	 * @param string $ability_name The ability.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function note_invoked( string $ability_name ): void {
		if ( in_array( $ability_name, self::ABILITIES, true ) ) {
			self::$reported[ $ability_name ] = true;
			// Also by the tool's own name, which is all Albert Premium 1.1.0's handler compares.
			ExecutionLogMarker::mark( str_replace( '/', '-', $ability_name ) );
		}
	}

	/**
	 * Remember a direct tool whose input was refused, which needs no log row.
	 *
	 * From MCP Adapter 0.7.2 that happens in the permission check, before the
	 * ability is invoked.
	 *
	 * @param mixed  $validity     Whether the input is valid, or a WP_Error.
	 * @param mixed  $input        The input (unused).
	 * @param string $ability_name The ability.
	 *
	 * @return mixed The validity, unchanged.
	 * @since 1.7.0
	 */
	public function note_input_error( $validity, $input, string $ability_name ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( $validity === false || is_wp_error( $validity ) ) {
			self::note_invoked( $ability_name );
		}

		return $validity;
	}

	/**
	 * Remember a direct tool's failure that has its log row already.
	 *
	 * @param string $ability_name The ability.
	 * @param mixed  $input        Its input (unused).
	 * @param mixed  $result       Its result.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function note_failure( string $ability_name, $input = null, $result = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( is_wp_error( $result ) && in_array( $ability_name, self::ABILITIES, true ) ) {
			self::$reported[ $ability_name ] = true;
		}
	}

	/**
	 * The direct tools whose call is logged already or needs no row, forgotten once asked.
	 *
	 * {@see \Albert\Logging\ObservabilityHandler} asks at the end of each MCP
	 * request, so a failure is not logged a second time as an error. A denial
	 * by the adapter's own permission check has no row yet, and still gets one.
	 *
	 * @return array<string, true>
	 * @since 1.7.0
	 */
	public static function take_reported(): array {
		$reported       = self::$reported;
		self::$reported = [];

		return $reported;
	}

	/**
	 * The registered abilities to add to the server's tools.
	 *
	 * @return array<int, string>
	 * @since 1.7.0
	 */
	public static function registered(): array {
		if ( ! function_exists( 'wp_has_ability' ) ) {
			return [];
		}

		return array_values( array_filter( self::ABILITIES, 'wp_has_ability' ) );
	}

	/**
	 * The ability behind a tool name, in either spelling, or null when it is not a direct tool.
	 *
	 * @param string $tool_name `albert/view-image` or the MCP form `albert-view-image`.
	 *
	 * @return string|null
	 * @since 1.7.0
	 */
	public static function ability_for( string $tool_name ): ?string {
		foreach ( self::ABILITIES as $ability ) {
			if ( $tool_name === $ability || $tool_name === str_replace( '/', '-', $ability ) ) {
				return $ability;
			}
		}

		return null;
	}

	/**
	 * Whether the connected user sees the tool in tools/list: registered, switched on and permitted.
	 *
	 * The meta-tools are always listed and filter what they proxy; a direct
	 * tool is the ability itself, so it is filtered here.
	 *
	 * @param string $ability The ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function is_listed( string $ability ): bool {
		return function_exists( 'wp_has_ability' )
			&& wp_has_ability( $ability )
			&& AbilitiesState::is_enabled( $ability )
			&& PermittedAbilities::permits( $ability );
	}

	/**
	 * Refuse a switched-off direct tool, as {@see DisabledAbilities::refuse()} does through the meta-tools.
	 *
	 * The ability refuses itself too; this stops the call before it runs.
	 *
	 * @param mixed  $args      The tool arguments.
	 * @param string $tool_name The tool being called.
	 * @param mixed  $mcp_tool  The adapter's tool instance (unused).
	 * @param mixed  $server    The MCP server firing the filter.
	 *
	 * @return mixed The arguments unchanged, or a WP_Error that stops the call.
	 * @since 1.7.0
	 */
	public function refuse_switched_off( $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( is_wp_error( $args ) || ! is_array( $args ) || ! Server::is_albert_server( $server ) ) {
			return $args;
		}

		$ability = self::ability_for( $tool_name );
		if ( $ability === null || AbilitiesState::is_enabled( $ability ) ) {
			return $args;
		}

		$error = AbilitiesState::switched_off_error( $ability );

		/** This action is documented in src/Abstracts/BaseAbility.php */
		do_action( 'albert/abilities/after_execute', $ability, $args, $error, get_current_user_id() );

		return $error;
	}

	/**
	 * Refuse a direct tool's ability through execute-ability, naming the tool to call.
	 *
	 * @param mixed  $args      The tool arguments.
	 * @param string $tool_name The tool being called.
	 * @param mixed  $mcp_tool  The adapter's tool instance (unused).
	 * @param mixed  $server    The MCP server firing the filter.
	 *
	 * @return mixed The arguments unchanged, or a WP_Error that stops the call.
	 * @since 1.7.0
	 */
	public function refuse_through_execute( $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		if ( is_wp_error( $args ) || ! is_array( $args ) || ! Server::is_albert_server( $server ) ) {
			return $args;
		}

		if ( str_replace( '/', '-', $tool_name ) !== 'mcp-adapter-execute-ability' ) {
			return $args;
		}

		$ability = is_string( $args['ability_name'] ?? null ) ? self::ability_for( $args['ability_name'] ) : null;
		if ( $ability === null ) {
			return $args;
		}

		$error = new WP_Error(
			'albert_direct_tool',
			sprintf(
				/* translators: %s: MCP tool name, such as albert-view-image. */
				__( 'Call the %s tool itself, not through execute-ability: only there does its image reach you as a picture.', 'albert-ai-butler' ),
				str_replace( '/', '-', $ability )
			)
		);

		// The call ends before the ability runs, so ExecutionObserver never logs it.
		$parameters = $args['parameters'] ?? [];

		/** This action is documented in src/Abstracts/BaseAbility.php */
		do_action( 'albert/abilities/after_execute', $ability, is_array( $parameters ) ? $parameters : [], $error, get_current_user_id() );

		return $error;
	}
}
