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
use Albert\Logging\UnloggedInput;
use Albert\Privacy\ConnectedResultRedactor;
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
 *   the extra output to the masked result and its items, masked in turn.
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
	 * @var array<string, list<CoreAbilityExtension>>
	 */
	private array $extensions = [];

	/**
	 * The execute-ability call in progress: each extension given extra input, with that input.
	 *
	 * @since 1.7.0
	 * @var array{ability: string, input: array<string, mixed>, parts: list<array{extension: CoreAbilityExtension, extra: array<string, mixed>}>, reveal: bool, stops: list<Closure>|null}|null
	 */
	private ?array $call = null;

	/**
	 * Set up the extensions.
	 *
	 * @param ExtendedCallScope          $scope      Which MCP calls are extended.
	 * @param list<CoreAbilityExtension> $extensions The extensions; several may extend one ability.
	 *
	 * @since 1.7.0
	 */
	public function __construct( private readonly ExtendedCallScope $scope, array $extensions ) {
		foreach ( $extensions as $extension ) {
			$this->extensions[ $extension->ability() ][] = $extension;
		}
	}

	/**
	 * The extensions Albert ships.
	 *
	 * @return self
	 * @since 1.7.0
	 */
	public static function create(): self {
		return new self( new ExtendedCallScope(), [ new UsersQuerySearch(), new ContentQueryFilters(), new ContentQueryFields() ] );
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
		// First, on core's own result, so the log records a refusal as the failure it is.
		add_filter( 'wp_ability_execute_result', [ $this, 'verify' ], PHP_INT_MIN, 2 );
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
				$lines = is_array( $entry ) ? $this->description_lines( (string) ( $entry['name'] ?? '' ) ) : '';
				if ( $lines !== '' && is_string( $entry['description'] ?? null ) ) {
					$result['abilities'][ $i ]['description'] = rtrim( $entry['description'] ) . ' ' . $lines;
				}
			}

			return $result;
		}

		$ability = is_array( $args ) ? (string) ( $args['ability_name'] ?? '' ) : '';
		$lines   = $this->description_lines( $ability );
		if ( $lines === '' || ! is_array( $result['input_schema'] ?? null ) ) {
			return $result;
		}

		foreach ( $this->for_ability( $ability ) as $extension ) {
			foreach ( $this->offered( $extension ) as $location => $properties ) {
				if ( $location === '' ) {
					$result['input_schema']['properties'] = array_merge( (array) ( $result['input_schema']['properties'] ?? [] ), $properties );
					continue;
				}
				$result['input_schema']['properties'][ $location ]['properties'] = array_merge( (array) ( $result['input_schema']['properties'][ $location ]['properties'] ?? [] ), $properties );
			}

			if ( ! is_array( $result['output_schema'] ?? null ) ) {
				continue;
			}
			$output = $this->offered_output( $extension );
			if ( $output !== [] ) {
				$result['output_schema']['properties'] = array_merge( (array) ( $result['output_schema']['properties'] ?? [] ), $output );
			}
			$items = $this->offered_item_output( $extension );
			if ( $items !== [] && is_array( $result['output_schema']['properties']['items']['items'] ?? null ) ) {
				$result['output_schema']['properties']['items']['items']['properties'] = array_merge( (array) ( $result['output_schema']['properties']['items']['items']['properties'] ?? [] ), $items );
			}
		}

		if ( is_string( $result['description'] ?? null ) ) {
			$result['description'] = rtrim( $result['description'] ) . ' ' . $lines;
		}

		return $result;
	}

	/**
	 * The description lines of an ability's extensions that offer anything, joined.
	 *
	 * @param string $ability_name The ability.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private function description_lines( string $ability_name ): string {
		$lines = [];
		foreach ( $this->for_ability( $ability_name ) as $extension ) {
			$offered = $this->offered( $extension );
			if ( $offered !== [] ) {
				$lines[] = $extension->description( self::names( $offered ) );
			}
		}

		return implode( ' ', $lines );
	}

	/**
	 * Take the extra input out of an extended execute-ability call, so core gets only its own.
	 *
	 * Runs after the meta-tool's permission check, which only reads core's
	 * filters; {@see \Albert\MCP\InputErrors} lets the extra input past it.
	 * Invalid extra input refuses the call before anything runs.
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
		foreach ( $this->call['stops'] ?? [] as $stop ) {
			$stop();
		}
		$this->call = null;

		if ( ( self::TOOLS[ str_replace( '/', '-', $tool_name ) ] ?? '' ) !== 'execute' || ! is_array( $args ) || ! is_array( $args['parameters'] ?? null ) ) {
			return $args;
		}

		$ability    = (string) ( $args['ability_name'] ?? '' );
		$extensions = $this->for_ability( $ability );
		if ( $extensions === [] || ! $this->scope->applies( $server ) ) {
			return $args;
		}

		$input = $args['parameters'];
		$parts = [];
		foreach ( $extensions as $extension ) {
			$extra = [];
			foreach ( $this->offered( $extension ) as $location => $properties ) {
				foreach ( $properties as $name => $schema ) {
					$holder = $location === '' ? $input : ( $input[ $location ] ?? null );
					if ( ! is_array( $holder ) || ! array_key_exists( $name, $holder ) ) {
						continue;
					}

					$valid = rest_validate_value_from_schema( $holder[ $name ], $schema, $name );
					if ( is_wp_error( $valid ) ) {
						return self::refused( $ability, $args['parameters'], $valid );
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

			if ( $extra !== [] ) {
				$parts[] = [
					'extension' => $extension,
					'extra'     => $extra,
				];
			}
		}

		if ( $parts === [] ) {
			return $args;
		}

		// Checked once every extension took its input, so each sees only core's.
		foreach ( $parts as $part ) {
			$refusal = $part['extension']->check( $part['extra'], $input );
			if ( $refusal !== null ) {
				return self::refused( $ability, $args['parameters'], $refusal );
			}
		}

		$this->call         = [
			'ability' => $ability,
			'input'   => $input,
			'parts'   => $parts,
			'reveal'  => ! empty( $input[ ConnectedResultRedactor::REVEAL_INPUT ] ),
			'stops'   => null,
		];
		$args['parameters'] = $input;

		return $args;
	}

	/**
	 * Log a call refused for its extra input, which ends it before the ability is invoked.
	 *
	 * As {@see \Albert\MCP\DisabledAbilities} logs its refusals: the input
	 * masked, so a search term never reaches the log.
	 *
	 * @param string               $ability    The ability called.
	 * @param array<string, mixed> $parameters The input as sent.
	 * @param WP_Error             $error      The refusal.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private static function refused( string $ability, array $parameters, WP_Error $error ): WP_Error {
		/** This action is documented in src/Abstracts/BaseAbility.php */
		do_action( 'albert/abilities/after_execute', $ability, UnloggedInput::mask( $ability, $parameters ), $error, get_current_user_id() );

		return $error;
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
		if ( $this->call === null || $this->call['stops'] !== null || $this->call['ability'] !== $ability_name ) {
			return;
		}

		$this->call['stops'] = [];
		foreach ( $this->call['parts'] as $part ) {
			$this->call['stops'][] = $part['extension']->start( $part['extra'], $this->call['input'] );
		}
	}

	/**
	 * Refuse core's result when an extension could not shape the query behind it.
	 *
	 * @param mixed  $result       What core's callback returned.
	 * @param string $ability_name The ability that ran.
	 *
	 * @return mixed The result, or the extension's WP_Error.
	 * @since 1.7.0
	 */
	public function verify( mixed $result, string $ability_name = '' ): mixed {
		if ( ! is_array( $result ) || $this->call === null || $this->call['stops'] === null || $this->call['ability'] !== $ability_name ) {
			return $result;
		}

		foreach ( $this->call['parts'] as $part ) {
			$refusal = $part['extension']->verify( $result );
			if ( $refusal !== null ) {
				return $refusal;
			}
		}

		return $result;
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

		if ( $call['stops'] === null ) {
			// Refused before core's callback ran: nothing to stop, nothing to add.
			return $result;
		}
		foreach ( $call['stops'] as $stop ) {
			$stop();
		}

		if ( ! is_array( $result ) || ( $result['success'] ?? false ) !== true || ! is_array( $result['data'] ?? null ) ) {
			return $result;
		}

		// Only new keys the extension still offers: core's own output is never changed.
		$added = [];
		$items = [];
		foreach ( $call['parts'] as $part ) {
			$extension = $part['extension'];
			$offered   = $this->offered_output( $extension );
			foreach ( array_diff_key( $extension->apply( $part['extra'], $call['input'], $result['data'] ), $result['data'] ) as $key => $value ) {
				if ( isset( $offered[ $key ] ) ) {
					$added[ $key ] = $value;
				}
			}

			$per_item = $this->offered_item_output( $extension );
			if ( $per_item === [] || ! is_array( $result['data']['items'] ?? null ) ) {
				continue;
			}
			foreach ( $extension->apply_items( $part['extra'], $call['input'], $result['data']['items'] ) as $index => $fields ) {
				if ( is_array( $result['data']['items'][ $index ] ?? null ) ) {
					$items[ $index ] = array_merge( $items[ $index ] ?? [], array_intersect_key( array_diff_key( $fields, $result['data']['items'][ $index ] ), $per_item ) );
				}
			}
		}

		// Core's result was masked as core ran; what Albert adds is masked here.
		$masked         = ConnectedResultRedactor::redact_added(
			[
				'added' => $added,
				'items' => $items,
			],
			$call['ability'],
			$call['reveal']
		);
		$result['data'] = array_merge( $result['data'], is_array( $masked['added'] ?? null ) ? $masked['added'] : [] );
		foreach ( is_array( $masked['items'] ?? null ) ? $masked['items'] : [] as $index => $fields ) {
			if ( is_array( $fields ) ) {
				$result['data']['items'][ $index ] = array_merge( $result['data']['items'][ $index ], $fields );
			}
		}

		return $result;
	}

	/**
	 * The extensions for a core ability, while core has it.
	 *
	 * @param string $ability_name The ability.
	 *
	 * @return list<CoreAbilityExtension>
	 * @since 1.7.0
	 */
	private function for_ability( string $ability_name ): array {
		$extensions = $this->extensions[ $ability_name ] ?? [];

		return $extensions !== [] && wp_has_ability( $ability_name ) ? $extensions : [];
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
	 * The extra item properties the registered output schema's items do not already have.
	 *
	 * @param CoreAbilityExtension $extension The extension.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	private function offered_item_output( CoreAbilityExtension $extension ): array {
		$properties = $extension->item_properties();
		if ( $properties === [] ) {
			return [];
		}

		$ability = wp_get_ability( $extension->ability() );
		$schema  = $ability !== null ? $ability->get_output_schema() : [];
		$items   = $schema['properties']['items']['items'] ?? null;
		// Core's list of objects must be there to extend.
		if ( ! is_array( $items ) ) {
			return [];
		}

		return array_diff_key( $properties, is_array( $items['properties'] ?? null ) ? $items['properties'] : [] );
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
