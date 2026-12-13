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
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;

/**
 * Phases an ability out without breaking anyone.
 *
 * A deprecated ability keeps working exactly as before until the release that
 * removes it. Where it applies ({@see Deprecation::applies()}), owners and
 * assistants are told: a badge on the Abilities screen, a dismissible warning
 * in the notification center, a line in the description, and a note in the
 * result of a call, at most once per connection per interval. Only where it
 * steers ({@see Deprecation::steers()}) do they name the replacement to use.
 *
 * Removal is never in a patch release, and the changelog announces it at least
 * one minor release ahead.
 *
 * @since 1.7.0
 */
class Deprecations implements Hookable {

	/**
	 * Option holding when each connection was last told about each deprecated ability.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const NOTIFIED_OPTION = 'albert_deprecation_notices';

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
		add_filter( 'wp_register_ability_args', [ $this, 'describe' ], 30, 2 );
		add_action( 'wp_before_execute_ability', [ $this, 'ran' ], 10, 1 );
		add_filter( 'mcp_adapter_tool_call_result', [ $this, 'add_notice' ], 30, 5 );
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
		 * Keyed by ability id, each value an `Albert\Core\Deprecation`: the
		 * ability that replaces it, the version that deprecated it, the release
		 * that removes it (never a patch release, null while none is scheduled),
		 * an optional condition and an optional `available_from`. It applies
		 * where its replacement is registered and its condition holds, or
		 * everywhere when `available_from` is set.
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
	 * The deprecation of one ability, when it applies on this site.
	 *
	 * Does not ask whether the ability itself is registered, so it also answers
	 * while the ability is being registered.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return Deprecation|null
	 * @since 1.7.0
	 */
	public static function get( string $ability_id ): ?Deprecation {
		// Every registration asks; most abilities are not deprecated and nobody filters.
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
	 * @return array<string, Deprecation>
	 * @since 1.7.0
	 */
	public static function active(): array {
		if ( ! class_exists( \WP_Abilities_Registry::class ) ) {
			return [];
		}
		// Albert's abilities declare theirs as they are built, on the registry's first use.
		\WP_Abilities_Registry::get_instance();

		return array_filter(
			self::declared(),
			static fn( Deprecation $deprecation, string $id ): bool => wp_has_ability( $id ) && $deprecation->applies(),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * What the owner reads: when it goes, and what to use instead where that applies.
	 *
	 * @param Deprecation $deprecation From {@see self::get()}.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function owner_message( Deprecation $deprecation ): string {
		$removal = $deprecation->removal === null
			? __( 'It keeps working, and will be removed in a future release.', 'albert-ai-butler' )
			/* translators: %s: Albert version */
			: sprintf( __( 'It keeps working until Albert %s removes it.', 'albert-ai-butler' ), $deprecation->removal );

		$replacement = wp_has_ability( $deprecation->replacement ) ? wp_get_ability( $deprecation->replacement ) : null;
		$name        = $replacement !== null
			/* translators: 1: ability label, 2: ability id */
			? sprintf( __( '%1$s (%2$s)', 'albert-ai-butler' ), $replacement->get_label(), $deprecation->replacement )
			: $deprecation->replacement;

		if ( $deprecation->steers() ) {
			/* translators: %s: the ability to use instead */
			return $removal . ' ' . sprintf( __( 'Use %s instead.', 'albert-ai-butler' ), $name );
		}

		if ( $deprecation->awaits_replacement() ) {
			/* translators: 1: what brings the replacement, such as WordPress 7.2, 2: the ability to use instead */
			return $removal . ' ' . sprintf( __( 'Once the site runs %1$s or later, use %2$s instead.', 'albert-ai-butler' ), (string) $deprecation->available_from, $name );
		}

		return $removal;
	}

	/**
	 * Add the deprecation to the description, so discovery steers away from it.
	 *
	 * @param array<string, mixed> $args The registration arguments.
	 * @param string               $name The ability being registered.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function describe( array $args, string $name ): array {
		$deprecation = self::get( $name );
		if ( $deprecation !== null && is_string( $args['description'] ?? null ) ) {
			$args['description'] = rtrim( $args['description'] ) . rtrim( sprintf( ' Deprecated: it will be removed %1$s. %2$s', $deprecation->removal_phrase(), $deprecation->advice() ) );
		}

		if ( $name === self::EXECUTE_TOOL && is_array( $args['output_schema']['properties'] ?? null ) ) {
			$args['output_schema']['properties']['notice'] = [
				'type'        => 'string',
				'description' => 'A message from Albert about the ability that ran, such as which ability replaces it. Act on it and pass it on to the user.',
			];
		}

		return $args;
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

		/**
		 * Fires when a deprecated ability runs where its deprecation applies.
		 *
		 * @since 1.7.0
		 *
		 * @param string      $ability_name The ability.
		 * @param Deprecation $deprecation  Its deprecation.
		 */
		do_action( 'albert/abilities/deprecated_run', $ability_name, $deprecation );

		if ( isset( $this->logged[ $ability_name ] ) || ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return;
		}
		$this->logged[ $ability_name ] = true;

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The deprecation notice, logged only in debug mode.
		error_log( sprintf( 'Albert: the ability %1$s is deprecated since version %2$s and will be removed %3$s. %4$s', $ability_name, $deprecation->since, $deprecation->removal_phrase(), $deprecation->advice() ) );
	}

	/**
	 * Add a note to the result of a deprecated ability called over Albert's server.
	 *
	 * At most once per connection per interval, so the assistant learns it
	 * without every call repeating it. Added to the meta-tool's result, beside
	 * the ability's own, so its output schema stays untouched.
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
		if ( $deprecation === null || ! self::claim_notice( $client, $ability_id ) ) {
			return $result;
		}

		$notice = trim( sprintf( '%1$s is deprecated and will be removed %2$s. %3$s', $ability_id, $deprecation->removal_phrase(), $deprecation->advice() ) );
		if ( $deprecation->steers() ) {
			$notice .= sprintf( ' If the user\'s own skills or instructions name %1$s, tell them to change it to %2$s.', $ability_id, $deprecation->replacement );
		}
		$result['notice'] = $notice;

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
		$interval = self::notice_interval( $ability_id );
		$now      = time();
		$stored   = get_option( self::NOTIFIED_OPTION, [] );
		$notified = [];

		// Keep only what still holds a connection back, each by its own ability's interval, so the option stays small.
		foreach ( is_array( $stored ) ? $stored : [] as $stored_client => $abilities ) {
			foreach ( is_array( $abilities ) ? $abilities : [] as $id => $time ) {
				$id = (string) $id;
				if ( is_int( $time ) && $now - $time < ( $id === $ability_id ? $interval : self::notice_interval( $id ) ) ) {
					$notified[ (string) $stored_client ][ $id ] = $time;
				}
			}
		}

		if ( isset( $notified[ $client ][ $ability_id ] ) ) {
			return false;
		}

		// Nothing to hold back when every call gets the note.
		if ( $interval === 0 && $notified === $stored ) {
			return true;
		}

		if ( $interval > 0 ) {
			$notified[ $client ][ $ability_id ] = $now;
		}
		update_option( self::NOTIFIED_OPTION, $notified, false );

		return true;
	}

	/**
	 * Seconds a connection goes between two notes about the same deprecated ability.
	 *
	 * @param string $ability_id The deprecated ability.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	private static function notice_interval( string $ability_id ): int {
		/**
		 * Filters how long a connection goes between two notes about the same deprecated ability.
		 *
		 * @since 1.7.0
		 *
		 * @param int    $seconds    Seconds between notes. Default 30 days; 0 notes every call.
		 * @param string $ability_id The deprecated ability.
		 */
		return max( 0, (int) apply_filters( 'albert/abilities/deprecation_notice_interval', 30 * DAY_IN_SECONDS, $ability_id ) );
	}
}
