<?php
/**
 * WordPress core abilities that overlap Albert's
 *
 * @package Albert
 * @subpackage Core
 * @since      1.7.0
 */

namespace Albert\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Gives an assistant one tool per job where WordPress 7.2's abilities overlap Albert's.
 *
 * Albert's ability is deprecated ({@see Deprecations}) and stays registered
 * and callable by name. Nothing switches on its own: the owner moves to
 * core's with Switch ({@see AbilitySwitch}).
 * - {@see self::SUPERSEDED}: core's does everything Albert's does.
 * - {@see self::PHASED_OUT}: core's does it as Albert's MCP layer extends it
 *   ({@see \Albert\MCP\CoreExtensions\Extensions}), where that returns
 *   what Albert's does.
 *
 * Decided by whether core's ability is registered, never by version: core
 * registers `core/content-query` only when a post type opts in, and a host can
 * unregister any of them.
 *
 * Reading Albert Premium's rule option is a deliberate exception to "core
 * never depends on add-ons", not a pattern to copy: Premium 1.0 and 1.1
 * cannot answer a new filter, and core's ability must start off while their
 * rules exist, or the assistant would be handed a tool past them. Every read
 * is guarded (`is_array()`) and answers "no rules" when Premium or its option
 * is missing; nothing else in Free reads it.
 *
 * @since 1.7.0
 */
class CoreAbilityOverlap {

	/**
	 * Albert's abilities that a core ability does the job of, when core has it, except on a network.
	 *
	 * On a network core's is stricter about whom a site administrator may see.
	 *
	 * @since 1.7.0
	 * @var array<string, string>
	 */
	public const SUPERSEDED = [
		'albert/view-user' => 'core/users-query',
	];

	/**
	 * Albert's abilities that a core ability does the job of as Albert's MCP layer extends it.
	 *
	 * Each with the core ability and, for content, the post type core's query must expose.
	 *
	 * @since 1.7.0
	 * @var array<string, array{core: string, type: string|null}>
	 */
	public const PHASED_OUT = [
		'albert/find-users' => [
			'core' => 'core/users-query',
			'type' => null,
		],
		'albert/find-posts' => [
			'core' => 'core/content-query',
			'type' => 'post',
		],
		'albert/find-pages' => [
			'core' => 'core/content-query',
			'type' => 'page',
		],
		'albert/view-post'  => [
			'core' => 'core/content-query',
			'type' => 'post',
		],
		'albert/view-page'  => [
			'core' => 'core/content-query',
			'type' => 'page',
		],
	];

	/**
	 * Core abilities off for connections unless the owner switches them on.
	 *
	 * A new tool that reads every exposed post type is the owner's to hand out;
	 * the phase-out of Albert's posts and pages abilities asks them to.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	public const OFF_BY_DEFAULT = [ 'core/content-query' ];

	/**
	 * The option Albert Premium keeps its per-ability rules in, keyed by ability id.
	 *
	 * Never written, and read only once {@see self::has_premium_rules()} found an
	 * entry of the expected shape: a guarded read of an add-on, see the class docblock.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const PREMIUM_RULES_OPTION = 'albert_premium_ability_permissions';

	/**
	 * Whether the assistant may be pointed from Albert's ability to core's, apart from core having it.
	 *
	 * The blockers a WordPress update does not lift: for a superseded ability,
	 * a network; the site's own opt-out. Albert Premium rules are not one: core's
	 * stays off by default while they exist ({@see self::off_by_default()}), and
	 * once it is on they only hold the pointer back
	 * ({@see self::premium_rules_stay_behind()}), so Switch stays on offer.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function would_prefer_core( string $albert_id ): bool {
		$superseded = isset( self::SUPERSEDED[ $albert_id ] );
		$core_id    = $superseded ? self::SUPERSEDED[ $albert_id ] : ( self::PHASED_OUT[ $albert_id ]['core'] ?? null );
		if ( $core_id === null || ( $superseded && is_multisite() ) ) {
			return false;
		}

		/**
		 * Filters whether the assistant is pointed to a core ability instead of Albert's.
		 *
		 * Albert's ability stays registered and callable either way. Return false
		 * to keep Albert's as the one to use, as before WordPress 7.2.
		 *
		 * @since 1.7.0
		 *
		 * @param bool   $prefer_core Whether to prefer core's ability. Default true.
		 * @param string $albert_id   Albert's ability id, e.g. `albert/view-user`.
		 * @param string $core_id     Core's ability id, e.g. `core/users-query`.
		 */
		return (bool) apply_filters( 'albert/core_overlap/prefer_core', true, $albert_id, $core_id );
	}

	/**
	 * The deprecation of an ability in {@see self::PHASED_OUT}.
	 *
	 * Announced where core's ability does the job ({@see self::phase_out_covers()}),
	 * pointing to it only where {@see self::would_prefer_core()} allows and no
	 * Albert Premium rule stays behind ({@see self::premium_rules_stay_behind()}).
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return Deprecation
	 * @since 1.7.0
	 */
	public static function phase_out( string $albert_id ): Deprecation {
		return new Deprecation(
			replacement: self::PHASED_OUT[ $albert_id ]['core'] ?? '',
			since: '1.7.0',
			condition: static fn(): bool => self::would_prefer_core( $albert_id ),
			announce_blocked: true,
			extended: true,
			covers: static fn(): bool => self::phase_out_covers( $albert_id ),
			per_user: ( self::PHASED_OUT[ $albert_id ]['type'] ?? null ) === null,
			ready: static fn(): bool => ! self::premium_rules_stay_behind( $albert_id )
		);
	}

	/**
	 * Whether core's ability, as Albert's MCP layer extends it, returns what Albert's does here.
	 *
	 * Users (Find Users and View User): only for a caller who may see every
	 * field of every user listed, as Albert's do; core leaves out the login,
	 * email and roles of a user the caller cannot edit, and on a network
	 * matches email only for a network administrator. Asked on every lookup
	 * for that request's user, so without one (cron, WP-CLI) neither is
	 * deprecated. Content: only where core's query exposes the post type,
	 * judged once core's ability is registered.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function phase_out_covers( string $albert_id ): bool {
		$core_id = self::PHASED_OUT[ $albert_id ]['core'] ?? self::SUPERSEDED[ $albert_id ] ?? null;
		$type    = self::PHASED_OUT[ $albert_id ]['type'] ?? null;
		if ( $core_id === null ) {
			return false;
		}

		if ( $type === null ) {
			return current_user_can( 'list_users' ) && current_user_can( 'edit_users' ) && ( ! is_multisite() || current_user_can( 'manage_network_users' ) );
		}

		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $core_id ) ) {
			return true;
		}

		$ability = wp_get_ability( $core_id );
		$types   = $ability !== null ? ( $ability->get_input_schema()['properties']['where']['properties']['type']['enum'] ?? [] ) : [];

		return is_array( $types ) && in_array( $type, $types, true );
	}

	/**
	 * Whether a core ability starts switched off for connections.
	 *
	 * Readonly abilities start on, but not one that would serve an Albert
	 * ability's job past Albert Premium rules stored for that ability.
	 *
	 * @param string $core_id Core's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function off_by_default( string $core_id ): bool {
		if ( in_array( $core_id, self::OFF_BY_DEFAULT, true ) ) {
			return true;
		}

		foreach ( self::sharing( $core_id ) as $albert_id ) {
			if ( self::has_premium_rules( $albert_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The Albert abilities a core ability replaces.
	 *
	 * @param string $core_id Core's ability id.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	private static function sharing( string $core_id ): array {
		$ids = array_keys( array_filter( self::SUPERSEDED, static fn( string $core ): bool => $core === $core_id ) );
		foreach ( self::PHASED_OUT as $albert_id => $phase_out ) {
			if ( $phase_out['core'] === $core_id ) {
				$ids[] = $albert_id;
			}
		}

		return $ids;
	}

	/**
	 * Whether Albert Premium rules on Albert's ability are not on core's replacement.
	 *
	 * Premium copies them to core's ability only through Switch, so until it
	 * has, or the owner set rules on core's ability, pointing the assistant
	 * there would bypass them. Switch also switches Albert's ability off, so a
	 * declined copy ends the question too.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function premium_rules_stay_behind( string $albert_id ): bool {
		$core_id = self::SUPERSEDED[ $albert_id ] ?? self::PHASED_OUT[ $albert_id ]['core'] ?? null;

		return $core_id !== null && self::has_premium_rules( $albert_id ) && ! self::has_premium_rules( $core_id );
	}

	/**
	 * Whether a core ability would do an Albert ability's job without the Albert Premium rules on it.
	 *
	 * @param string $core_id Core's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function misses_premium_rules( string $core_id ): bool {
		return array_filter( self::sharing( $core_id ), [ self::class, 'premium_rules_stay_behind' ] ) !== [];
	}

	/**
	 * Whether Albert Premium stores a custom rule for an ability, active or not.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function has_premium_rules( string $ability_id ): bool {
		$rules = get_option( self::PREMIUM_RULES_OPTION, [] );

		return is_array( $rules ) && is_array( $rules[ $ability_id ] ?? null ) && ( $rules[ $ability_id ]['mode'] ?? '' ) === 'custom';
	}
}
