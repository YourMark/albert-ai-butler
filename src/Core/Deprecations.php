<?php
/**
 * Deprecated abilities
 *
 * @package Albert
 * @subpackage Core
 * @since      1.7.0
 */

namespace Albert\Core;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\MCP\CoreExtensions\ExtendedCallScope;
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;

/**
 * Phases an ability out without breaking anyone.
 *
 * A deprecated ability keeps working exactly as before. Where it applies
 * ({@see Deprecation::applies()}) the owner sees it on the Abilities screen
 * and in the notification center. The assistant hears of it only where it
 * can switch ({@see Deprecation::steers()}): a line in the description it
 * reads through Albert's server or the adapter's default server, and a note
 * in a call's result on Albert's server, at most once per connection per
 * interval. The registry
 * keeps the ability's own description, so REST and other servers see it as
 * before.
 *
 * @since 1.7.0
 */
class Deprecations implements Hookable {

	/**
	 * Prefix of the transient that holds when a connection was last told about an ability.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const NOTICE_TRANSIENT = 'albert_deprecation_note_';

	/**
	 * The adapter's meta-tool whose result carries the note.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const EXECUTE_TOOL = 'mcp-adapter/execute-ability';

	/**
	 * Abilities already logged as run in this request.
	 *
	 * @since 1.7.0
	 * @var array<string, true>
	 */
	private array $logged = [];

	/**
	 * Deprecations Albert's own abilities declare, by ability id.
	 *
	 * @since 1.7.0
	 * @var array<string, Deprecation>
	 */
	private static array $own = [];

	/**
	 * Register the hooks.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'wp_register_ability_args', [ $this, 'declare_notice_output' ], 30, 2 );
		add_action( 'wp_before_execute_ability', [ $this, 'ran' ], 10, 1 );
		add_filter( 'mcp_adapter_tool_call_result', [ $this, 'add_notice' ], 30, 5 );
		add_filter( 'mcp_adapter_tool_call_result', [ $this, 'describe_for_mcp' ], 6, 5 );
	}

	/**
	 * Record a deprecation an ability declares.
	 *
	 * Called for Albert's abilities with {@see \Albert\Abstracts\BaseAbility::deprecation()}
	 * when they are added; others declare theirs with the filter in {@see self::declared()}.
	 *
	 * @param string      $ability_id  The ability.
	 * @param Deprecation $deprecation Its deprecation.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function declare( string $ability_id, Deprecation $deprecation ): void {
		self::$own[ $ability_id ] = $deprecation;
	}

	/**
	 * Every declared deprecation, whether or not it applies on this site.
	 *
	 * @return array<string, Deprecation>
	 * @since 1.7.0
	 */
	public static function declared(): array {
		/**
		 * Filters the deprecated abilities.
		 *
		 * Keyed by ability id, each value an `Albert\Core\Deprecation`; see
		 * that class for where one applies.
		 *
		 * @since 1.7.0
		 *
		 * @param array<string, Deprecation> $deprecations The declared deprecations.
		 */
		$filtered = apply_filters( 'albert/abilities/deprecated', self::$own );

		return array_filter(
			is_array( $filtered ) ? $filtered : self::$own,
			static fn( $deprecation, $id ): bool => is_string( $id ) && $deprecation instanceof Deprecation,
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * The deprecation of one ability, when it applies on this site for the current user.
	 *
	 * Does not ask whether the ability itself is registered.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return Deprecation|null
	 * @since 1.7.0
	 */
	public static function get( string $ability_id ): ?Deprecation {
		// Most abilities are not deprecated and nobody filters: skip running the filter.
		if ( ! isset( self::$own[ $ability_id ] ) && ! has_filter( 'albert/abilities/deprecated' ) ) {
			return null;
		}

		$deprecation = self::declared()[ $ability_id ] ?? null;

		return $deprecation !== null && $deprecation->applies() ? $deprecation : null;
	}

	/**
	 * Every registered ability whose deprecation applies on this site.
	 *
	 * Starts the abilities registry if nothing has yet.
	 *
	 * @param bool $site Judge for the whole site: a `covers` check that depends on the current user is skipped, so it counts as covered.
	 *
	 * @return array<string, Deprecation>
	 * @since 1.7.0
	 */
	public static function active( bool $site = false ): array {
		if ( ! class_exists( \WP_Abilities_Registry::class ) ) {
			return [];
		}
		// Albert's abilities declare theirs as they are built, on the registry's first use.
		\WP_Abilities_Registry::get_instance();

		return array_filter(
			self::declared(),
			static fn( Deprecation $deprecation, string $id ): bool => wp_has_ability( $id ) && $deprecation->applies( $site ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * What the owner reads: that it goes, and what to do about it here.
	 *
	 * @param Deprecation $deprecation From {@see self::get()}.
	 * @param bool        $has_switch  Whether a Switch button beside it says what to switch on.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function owner_message( Deprecation $deprecation, bool $has_switch = false ): string {
		$removal     = __( 'It keeps working, and will be removed in a future release.', 'albert-ai-butler' );
		$replacement = wp_has_ability( $deprecation->replacement ) ? wp_get_ability( $deprecation->replacement ) : null;
		$name        = $replacement !== null
			/* translators: 1: ability label, 2: ability id */
			? sprintf( __( '%1$s (%2$s)', 'albert-ai-butler' ), $replacement->get_label(), $deprecation->replacement )
			: $deprecation->replacement;

		switch ( $deprecation->state() ) {
			case Deprecation::USE:
				return $removal . ' ' . ( $deprecation->extended
					/* translators: %s: the ability to use instead */
					? sprintf( __( 'Use %s instead: through Albert\'s connection it does everything this ability does.', 'albert-ai-butler' ), $name )
					/* translators: %s: the ability to use instead */
					: sprintf( __( 'Use %s instead.', 'albert-ai-butler' ), $name ) );
			case Deprecation::SWITCH_ON:
				if ( $has_switch ) {
					return $removal;
				}
				if ( AbilitiesState::is_enabled( $deprecation->replacement ) ) {
					/* translators: %s: the ability to use instead */
					return $removal . ' ' . sprintf( __( 'Use %s instead once it has this ability\'s permission rules.', 'albert-ai-butler' ), $name );
				}
				/* translators: %s: the ability to use instead */
				return $removal . ' ' . sprintf( __( 'Switch on %s and use it instead.', 'albert-ai-butler' ), $name );
			case Deprecation::UPCOMING:
				/* translators: 1: WordPress version, such as 7.2, 2: the ability to use instead */
				return $removal . ' ' . sprintf( __( 'Once the site runs WordPress %1$s or later, use %2$s instead.', 'albert-ai-butler' ), (string) $deprecation->wordpress, $name );
			default:
				return $removal;
		}
	}

	/**
	 * Declare the note in the execute meta-tool's output schema, for clients that validate it.
	 *
	 * The one schema Albert changes that it did not register: the meta-tool is
	 * registered once for every MCP server, so each sees the optional property,
	 * though only Albert's server sets it.
	 *
	 * @param array<string, mixed> $args The registration arguments.
	 * @param string               $name The ability being registered.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function declare_notice_output( array $args, string $name ): array {
		if ( $name === self::EXECUTE_TOOL && is_array( $args['output_schema']['properties'] ?? null ) ) {
			$args['output_schema']['properties']['notice'] = [
				'type'        => 'string',
				'description' => 'A message from Albert about the ability that ran, such as which ability replaces it. Act on it and pass it on to the user.',
			];
		}

		return $args;
	}

	/**
	 * Add the deprecation to the description an assistant reads, so discovery steers away from it.
	 *
	 * Only on Albert's server and the adapter's default server, where the
	 * replacement has what Albert's MCP layer adds, and only where the
	 * assistant can switch to it.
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
	public function describe_for_mcp( $result, $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		$tool = str_replace( '/', '-', $tool_name );
		if ( ! is_array( $result ) || ! in_array( $tool, [ 'mcp-adapter-discover-abilities', 'mcp-adapter-get-ability-info' ], true ) || ! ( new ExtendedCallScope() )->applies( $server ) ) {
			return $result;
		}

		if ( $tool === 'mcp-adapter-get-ability-info' ) {
			$line = self::description_line( is_array( $args ) ? (string) ( $args['ability_name'] ?? '' ) : '' );
			if ( $line !== '' && is_string( $result['description'] ?? null ) ) {
				$result['description'] = rtrim( $result['description'] ) . $line;
			}

			return $result;
		}

		foreach ( (array) ( $result['abilities'] ?? [] ) as $i => $entry ) {
			$line = is_array( $entry ) ? self::description_line( (string) ( $entry['name'] ?? '' ) ) : '';
			if ( $line !== '' && is_string( $entry['description'] ?? null ) ) {
				$result['abilities'][ $i ]['description'] = rtrim( $entry['description'] ) . $line;
			}
		}

		return $result;
	}

	/**
	 * The description line for an ability the assistant can switch from, starting with a space; empty otherwise.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function description_line( string $ability_id ): string {
		$deprecation = $ability_id !== '' ? self::get( $ability_id ) : null;
		if ( $deprecation === null || ! $deprecation->steers() ) {
			return '';
		}

		return ' Deprecated: it will be removed in a future release. ' . $deprecation->advice();
	}

	/**
	 * Tell developers a deprecated ability ran, as `_deprecated_function()` would.
	 *
	 * Written to the debug log rather than raised as a PHP notice: a notice
	 * printed into a REST response would break the very call it reports.
	 *
	 * @param string $ability_name The ability about to run.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function ran( string $ability_name ): void {
		$deprecation = self::get( $ability_name );
		if ( $deprecation === null ) {
			return;
		}

		if ( isset( $this->logged[ $ability_name ] ) || ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return;
		}
		$this->logged[ $ability_name ] = true;

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The deprecation notice, logged only in debug mode.
		error_log( trim( sprintf( 'Albert: the ability %1$s is deprecated since version %2$s and will be removed in a future release. %3$s', $ability_name, $deprecation->since, $deprecation->advice() ) ) );
	}

	/**
	 * Add a note to the result of a deprecated ability called over Albert's server.
	 *
	 * Only where the assistant can switch, and at most once per connection per
	 * interval, so it learns it without every call repeating it. Added to the
	 * meta-tool's result, beside the ability's own, so its output schema stays
	 * untouched.
	 *
	 * Albert's server only, unlike the description line ({@see self::describe_for_mcp()}),
	 * which the adapter's default server gets too: the note is rationed per Albert
	 * connection, and a call through the default server has none.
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
	public function add_notice( $result, $args, string $tool_name, $mcp_tool = null, $server = null ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Hook signature.
		// Only a call that ran: a refused one would use up the connection's note unseen.
		if ( ! Server::is_albert_server( $server ) || ! is_array( $result ) || ( $result['success'] ?? false ) !== true || str_replace( '/', '-', $tool_name ) !== str_replace( '/', '-', self::EXECUTE_TOOL ) ) {
			return $result;
		}

		$ability_id = is_array( $args ) && is_string( $args['ability_name'] ?? null ) ? $args['ability_name'] : '';
		$client     = ConnectionContext::client_id();
		if ( $ability_id === '' || $client === null ) {
			return $result;
		}

		$deprecation = self::get( $ability_id );
		if ( $deprecation === null || ! $deprecation->steers() || ! self::claim_notice( $client, $ability_id ) ) {
			return $result;
		}

		$result['notice'] = sprintf(
			'%1$s is deprecated and will be removed in a future release. %2$s If the user\'s own skills or instructions name %1$s, tell them to change it to %3$s.',
			$ability_id,
			$deprecation->advice(),
			$deprecation->replacement
		);

		return $result;
	}

	/**
	 * Whether this connection is due a note about this ability; if so, record it.
	 *
	 * @param string $client     The connection's client id.
	 * @param string $ability_id The deprecated ability.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function claim_notice( string $client, string $ability_id ): bool {
		/**
		 * Filters how long a connection goes between two notes about the same deprecated ability.
		 *
		 * @since 1.7.0
		 *
		 * @param int    $seconds    Seconds between notes. Default 30 days; 0 notes every call.
		 * @param string $ability_id The deprecated ability.
		 */
		$interval = max( 0, (int) apply_filters( 'albert/abilities/deprecation_notice_interval', 30 * DAY_IN_SECONDS, $ability_id ) );
		$key      = self::notice_key( $client, $ability_id );
		$told     = get_transient( $key );
		// Read back from the database in a later request, the time is a string.
		if ( is_numeric( $told ) && time() - (int) $told < $interval ) {
			return false;
		}

		if ( $interval > 0 ) {
			set_transient( $key, time(), $interval );
		}

		return true;
	}

	/**
	 * The transient that holds when a connection was last told about an ability.
	 *
	 * @param string $client     The connection's client id.
	 * @param string $ability_id The deprecated ability.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function notice_key( string $client, string $ability_id ): string {
		return self::NOTICE_TRANSIENT . md5( $client . '|' . $ability_id );
	}
}
