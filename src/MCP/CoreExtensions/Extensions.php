<?php
/**
 * Albert's extensions to core abilities, at the MCP boundary
 *
 * @package Albert
 * @subpackage MCP\CoreExtensions
 * @since      1.7.0
 */

namespace Albert\MCP\CoreExtensions;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Closure;
use WP_Error;

/**
 * Extends WordPress's core abilities on the MCP calls Albert serves, and nowhere else.
 *
 * Core's abilities stay in the registry exactly as core ships them, so REST,
 * other MCP servers and direct `execute()` callers see core unchanged. On a
 * call {@see ExtendedCallScope} accepts:
 *
 * - `get-ability-info` and `discover-abilities` describe the extra properties;
 * - `execute-ability` takes the extra input out of the parameters, so core
 *   validates and runs its own input, lets each extension shape core's query
 *   once core's permission check (and Albert Premium's rules) passed, and adds
 *   the extra output to the masked result.
 *
 * A property core or another plugin already declares at call time is theirs:
 * the extension leaves it alone, so a future core that adds it wins without a
 * release of Albert.
 *
 * @since 1.7.0
 */
class Extensions implements Hookable {

	/**
	 * The adapter's meta-tools, in the spelling a client sends.
	 *
	 * @since 1.7.0
	 * @var array<string, string>
	 */
	private const TOOLS = [
		'mcp-adapter-get-ability-info'   => 'info',
		'mcp-adapter-discover-abilities' => 'discover',
		'mcp-adapter-execute-ability'    => 'execute',
	];

	/**
	 * Extensions by the core ability they extend.
	 *
	 * @since 1.7.0
	 * @var array<string, CoreAbilityExtension>
	 */
	private array $extensions = [];

	/**
	 * The execute-ability call in progress.
	 *
	 * @since 1.7.0
	 * @var array{ability: string, input: array<string, mixed>, extra: array<string, mixed>, stop: Closure|null}|null
	 */
	private ?array $call = null;

	/**
	 * Set up the extensions.
	 *
	 * @param ExtendedCallScope          $scope      Which MCP calls are extended.
	 * @param list<CoreAbilityExtension> $extensions The extensions, one per core ability.
	 *
	 * @since 1.7.0
	 */
	public function __construct( private readonly ExtendedCallScope $scope, array $extensions ) {
		foreach ( $extensions as $extension ) {
			$this->extensions[ $extension->ability() ] = $extension;
		}
	}

	/**
	 * The extensions Albert ships.
	 *
	 * @return self
	 * @since 1.7.0
	 */
	public static function create(): self {
		return new self( new ExtendedCallScope(), [ new UsersQuerySearch(), new ContentQueryFilters() ] );
	}

	/**
	 * Register the adapter and ability hooks.
	 *
	 * Describing runs before {@see \Albert\MCP\SchemaPreparer} (10), so the extra
	 * schemas are prepared for the client too.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'mcp_adapter_tool_call_result', [ $this, 'describe' ], 5, 5 );
		// Last, so a call another filter refuses never leaves an extension waiting.
		add_filter( 'mcp_adapter_pre_tool_call', [ $this, 'take_extra_input' ], PHP_INT_MAX, 4 );
		// Last, so a hook before it that runs a query of its own never meets the shaping.
		add_action( 'wp_before_execute_ability', [ $this, 'start' ], PHP_INT_MAX, 1 );
		add_filter( 'mcp_adapter_tool_call_result', [ $this, 'finish' ], 5, 5 );
	}

	/**
	 * Add the extra properties and description lines to what an extended call returns.
	 *
	 * @param mixed  $result    The meta-tool result.
	 * @param mixed  $args      The meta-tool arguments.
	 * @param string $tool_name The tool called.
	 * @param mixed  $mcp_tool  The adapter's tool instance (unused).
	 * @param mixed  $server    The MCP server firing the filter.
	 *
	 * @return mixed
	 * @since 1.7.0
	 */
	public function describe( $result, $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		$tool = self::TOOLS[ str_replace( '/', '-', $tool_name ) ] ?? '';
		if ( ! is_array( $result ) || ! in_array( $tool, [ 'info', 'discover' ], true ) || ! $this->scope->applies( $server ) ) {
			return $result;
		}

		if ( $tool === 'discover' ) {
			foreach ( (array) ( $result['abilities'] ?? [] ) as $i => $entry ) {
				$extension = is_array( $entry ) ? $this->for_ability( (string) ( $entry['name'] ?? '' ) ) : null;
				$offered   = $extension !== null ? $this->offered( $extension ) : [];
				if ( $offered !== [] && is_string( $entry['description'] ?? null ) ) {
					$result['abilities'][ $i ]['description'] = rtrim( $entry['description'] ) . ' ' . $extension->description( self::names( $offered ) );
				}
			}

			return $result;
		}

		$extension = $this->for_ability( is_array( $args ) ? (string) ( $args['ability_name'] ?? '' ) : '' );
		$offered   = $extension !== null ? $this->offered( $extension ) : [];
		if ( $offered === [] || ! is_array( $result['input_schema'] ?? null ) ) {
			return $result;
		}

		foreach ( $offered as $location => $properties ) {
			if ( $location === '' ) {
				$result['input_schema']['properties'] = array_merge( (array) ( $result['input_schema']['properties'] ?? [] ), $properties );
				continue;
			}
			$result['input_schema']['properties'][ $location ]['properties'] = array_merge( (array) ( $result['input_schema']['properties'][ $location ]['properties'] ?? [] ), $properties );
		}

		$output = $this->offered_output( $extension );
		if ( $output !== [] && is_array( $result['output_schema'] ?? null ) ) {
			$result['output_schema']['properties'] = array_merge( (array) ( $result['output_schema']['properties'] ?? [] ), $output );
		}

		if ( is_string( $result['description'] ?? null ) ) {
			$result['description'] = rtrim( $result['description'] ) . ' ' . $extension->description( self::names( $offered ) );
		}

		return $result;
	}

	/**
	 * Take the extra input out of an extended execute-ability call, so core gets only its own.
	 *
	 * Runs after the meta-tool's permission check, which only reads core's
	 * filters. Invalid extra input refuses the call before anything runs.
	 *
	 * @param mixed  $args      The meta-tool arguments.
	 * @param string $tool_name The tool called.
	 * @param mixed  $mcp_tool  The adapter's tool instance (unused).
	 * @param mixed  $server    The MCP server firing the filter.
	 *
	 * @return mixed The arguments without the extra input, or a WP_Error.
	 * @since 1.7.0
	 */
	public function take_extra_input( $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		// A previous call that never reached its result, as when it threw, must not shape this one.
		if ( $this->call !== null && $this->call['stop'] !== null ) {
			( $this->call['stop'] )();
		}
		$this->call = null;

		if ( ( self::TOOLS[ str_replace( '/', '-', $tool_name ) ] ?? '' ) !== 'execute' || ! is_array( $args ) || ! is_array( $args['parameters'] ?? null ) ) {
			return $args;
		}

		$extension = $this->for_ability( (string) ( $args['ability_name'] ?? '' ) );
		if ( $extension === null || ! $this->scope->applies( $server ) ) {
			return $args;
		}

		$input = $args['parameters'];
		$extra = [];
		foreach ( $this->offered( $extension ) as $location => $properties ) {
			foreach ( $properties as $name => $schema ) {
				$holder = $location === '' ? $input : ( $input[ $location ] ?? null );
				if ( ! is_array( $holder ) || ! array_key_exists( $name, $holder ) ) {
					continue;
				}

				$valid = rest_validate_value_from_schema( $holder[ $name ], $schema, $name );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				$extra[ $name ] = rest_sanitize_value_from_schema( $holder[ $name ], $schema, $name );

				if ( $location === '' ) {
					unset( $input[ $name ] );
					continue;
				}
				unset( $input[ $location ][ $name ] );
				// A `where` left empty is the same request to core as none at all.
				if ( $input[ $location ] === [] ) {
					unset( $input[ $location ] );
				}
			}
		}

		if ( $extra === [] ) {
			return $args;
		}

		$refusal = $extension->check( $extra, $input );
		if ( $refusal !== null ) {
			return $refusal;
		}

		$this->call         = [
			'ability' => $extension->ability(),
			'input'   => $input,
			'extra'   => $extra,
			'stop'    => null,
		];
		$args['parameters'] = $input;

		return $args;
	}

	/**
	 * Start the extension as core's callback is about to run, after its permission check.
	 *
	 * @param string $ability_name The ability about to run.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function start( string $ability_name ): void {
		if ( $this->call === null || $this->call['stop'] !== null || $this->call['ability'] !== $ability_name ) {
			return;
		}

		$this->call['stop'] = $this->extensions[ $ability_name ]->start( $this->call['extra'], $this->call['input'] );
	}

	/**
	 * Stop the extension and add its output to a successful result.
	 *
	 * @param mixed  $result    The meta-tool result.
	 * @param mixed  $args      The meta-tool arguments (unused).
	 * @param string $tool_name The tool called.
	 * @param mixed  $mcp_tool  The adapter's tool instance (unused).
	 * @param mixed  $server    The MCP server firing the filter (unused).
	 *
	 * @return mixed
	 * @since 1.7.0
	 */
	public function finish( $result, $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Hook signature.
		if ( $this->call === null || ( self::TOOLS[ str_replace( '/', '-', $tool_name ) ] ?? '' ) !== 'execute' ) {
			return $result;
		}

		$call       = $this->call;
		$this->call = null;

		if ( $call['stop'] === null ) {
			// Refused before core's callback ran: nothing to stop, nothing to add.
			return $result;
		}
		( $call['stop'] )();

		if ( ! is_array( $result ) || ( $result['success'] ?? false ) !== true || ! is_array( $result['data'] ?? null ) ) {
			return $result;
		}

		// Only new keys the extension still offers: core's own output is never changed.
		$extension = $this->extensions[ $call['ability'] ];
		$offered   = $this->offered_output( $extension );
		foreach ( array_diff_key( $extension->apply( $call['extra'], $result['data'] ), $result['data'] ) as $key => $value ) {
			if ( isset( $offered[ $key ] ) ) {
				$result['data'][ $key ] = $value;
			}
		}

		return $result;
	}

	/**
	 * The extension for a core ability, if any.
	 *
	 * @param string $ability_name The ability.
	 *
	 * @return CoreAbilityExtension|null
	 * @since 1.7.0
	 */
	private function for_ability( string $ability_name ): ?CoreAbilityExtension {
		$extension = $this->extensions[ $ability_name ] ?? null;

		return $extension !== null && wp_has_ability( $ability_name ) ? $extension : null;
	}

	/**
	 * The extra input properties the registered schema does not already have.
	 *
	 * Read from the registry at call time, so core's own schema and every
	 * plugin's `wp_register_ability_args` additions count.
	 *
	 * @param CoreAbilityExtension $extension The extension.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 * @since 1.7.0
	 */
	private function offered( CoreAbilityExtension $extension ): array {
		$ability = wp_get_ability( $extension->ability() );
		$schema  = $ability !== null ? $ability->get_input_schema() : [];
		$offered = [];

		foreach ( $extension->input_properties() as $location => $properties ) {
			$taken = $location === '' ? ( $schema['properties'] ?? [] ) : ( $schema['properties'][ $location ]['properties'] ?? null );
			// Core's object must be there to extend: a `where` core dropped is not ours to bring back.
			if ( $location !== '' && ! is_array( $schema['properties'][ $location ] ?? null ) ) {
				continue;
			}
			$free = array_diff_key( $properties, is_array( $taken ) ? $taken : [] );
			if ( $free !== [] ) {
				$offered[ $location ] = $free;
			}
		}

		return $offered;
	}

	/**
	 * The extra output properties the registered output schema does not already have.
	 *
	 * @param CoreAbilityExtension $extension The extension.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	private function offered_output( CoreAbilityExtension $extension ): array {
		$ability = wp_get_ability( $extension->ability() );
		$schema  = $ability !== null ? $ability->get_output_schema() : [];

		return array_diff_key( $extension->output_properties(), is_array( $schema['properties'] ?? null ) ? $schema['properties'] : [] );
	}

	/**
	 * The property names in an offered set.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $offered From {@see self::offered()}.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	private static function names( array $offered ): array {
		return array_keys( array_merge( ...array_values( $offered ) ) );
	}
}
