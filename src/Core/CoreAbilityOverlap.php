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
 * and callable by name.
 * - {@see self::SUPERSEDED}: core's does everything Albert's does, and
 *   inherits whether Albert's was on for connections.
 * - {@see self::PHASED_OUT}: core's does it as Albert's MCP layer extends it
 *   ({@see \Albert\MCP\CoreExtensions\Extensions}), where that returns
 *   what Albert's does. The owner switches core's on.
 *
 * Decided by whether core's ability is registered, never by version: core
 * registers `core/content-query` only when a post type opts in, and a host can
 * unregister any of them.
 *
 * @since 1.7.0
 */
class CoreAbilityOverlap {

	/**
	 * Albert's abilities that a core ability does the job of, when core has it.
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
	 * Unlike {@see self::SUPERSEDED}, core's does not take over the switch or
	 * Albert Premium's rules: the owner switches core's on.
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
	 * The first Albert Premium that carries an ability's role and user rules over to core's.
	 *
	 * An older Premium enforces its rules on Albert's ability only, so pointing
	 * the assistant to core's would bypass them.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const PREMIUM_CARRIES_RULES = '1.2.0';

	/**
	 * Albert Premium's class that carries rules over to core's ability.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const PREMIUM_SUPERSEDED_RULES = 'AlbertPremium\\Permissions\\SupersededRules';

	/**
	 * The option Albert Premium keeps its per-ability rules in, keyed by ability id.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const PREMIUM_RULES_OPTION = 'albert_premium_ability_permissions';

	/**
	 * The core ability preferred over Albert's on this site, if any.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return string|null
	 * @since 1.7.0
	 */
	public static function replacement( string $albert_id ): ?string {
		$core_id = self::SUPERSEDED[ $albert_id ] ?? null;

		if ( $core_id === null || ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $core_id ) ) {
			return null;
		}

		return self::would_prefer_core( $albert_id ) ? $core_id : null;
	}

	/**
	 * Whether the assistant may be pointed from Albert's ability to core's, apart from core having it.
	 *
	 * The blockers a WordPress update does not lift: for a superseded ability,
	 * a network; an Albert Premium too old to rule on core's abilities; Premium
	 * rules that do not carry over on any Albert ability core's replaces
	 * (Premium 1.2.0 carries only the disable rules of {@see self::SUPERSEDED});
	 * the site's own opt-out.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function would_prefer_core( string $albert_id ): bool {
		$carried = isset( self::SUPERSEDED[ $albert_id ] );
		$core_id = $carried ? self::SUPERSEDED[ $albert_id ] : ( self::PHASED_OUT[ $albert_id ]['core'] ?? null );
		if ( $core_id === null || ( $carried && is_multisite() ) ) {
			return false;
		}

		// Core's ability does the job of every Albert ability it replaces, so each one's rules count.
		$has_rules = false;
		foreach ( self::sharing( $core_id ) as $id ) {
			if ( self::premium_rules_stay_behind( $id ) ) {
				return false;
			}
			$has_rules = $has_rules || self::has_premium_rules( $id );
		}

		// Not a filter default: a filter must not be able to bypass the owner's rules.
		$premium = defined( 'ALBERT_PREMIUM_VERSION' ) ? (string) constant( 'ALBERT_PREMIUM_VERSION' ) : null;
		if ( ! self::premium_allows( $premium, class_exists( self::PREMIUM_SUPERSEDED_RULES ), $has_rules ) ) {
			return false;
		}

		/**
		 * Filters whether the assistant is pointed to a core ability instead of Albert's.
		 *
		 * Albert's ability stays registered and callable either way. Return false
		 * to keep Albert's as the one to use, as before WordPress 7.2. Not asked
		 * while Albert Premium rules on Albert's ability would not carry over.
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
	 * pointing to it only where {@see self::would_prefer_core()} allows.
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
			wordpress: '7.2',
			extended: true,
			covers: static fn(): bool => self::phase_out_covers( $albert_id ),
			per_user: ( self::PHASED_OUT[ $albert_id ]['type'] ?? null ) === null
		);
	}

	/**
	 * Whether core's ability, as Albert's MCP layer extends it, returns what Albert's does here.
	 *
	 * Users: only for a caller who may see every field of every user listed,
	 * as Find Users does; core leaves out the login, email and roles of a user
	 * the caller cannot edit, and on a network matches email only for a network
	 * administrator. Asked on every lookup for that request's user, so without
	 * one (cron, WP-CLI) Find Users is not deprecated. Content: only where
	 * core's query exposes the post type, judged once core's ability is
	 * registered.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function phase_out_covers( string $albert_id ): bool {
		$core_id = self::PHASED_OUT[ $albert_id ]['core'] ?? null;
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
	 * Whether Albert Premium's rules, if any, still apply when core's ability is preferred.
	 *
	 * Premium before 1.2.0 looks its rules up by exact ability id, so a rule on
	 * Albert's ability would not reach core's.
	 *
	 * @param string|null $premium_version Albert Premium's version, or null when it is not active.
	 * @param bool        $carries_rules   Whether Premium's rule carry-over class is loaded.
	 * @param bool        $has_rules       Whether Premium rules are stored for Albert's ability.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function premium_allows( ?string $premium_version, bool $carries_rules = false, bool $has_rules = false ): bool {
		if ( $carries_rules && ( $premium_version === null || version_compare( $premium_version, self::PREMIUM_CARRIES_RULES, '>=' ) ) ) {
			return true;
		}

		// Without the carry-over: only when Premium is not active and has no rules waiting for it.
		return $premium_version === null && ! $has_rules;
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
	 * Whether Albert Premium rules on Albert's ability would not reach core's once preferred.
	 *
	 * Premium 1.2.0 carries over only the disable rules of a superseded
	 * ability, and lets everyone they do not name through to core's own check.
	 * So only an entry of disable rules that already does so is carried as
	 * it stands; an enable rule (an allow-list), no rules, or refusing everyone
	 * no rule names (every entry made before 1.2.0) would leave core's ability,
	 * which does more than Albert's, open to users the owner kept out.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function premium_rules_stay_behind( string $albert_id ): bool {
		if ( ! self::has_premium_rules( $albert_id ) ) {
			return false;
		}

		$entry = get_option( self::PREMIUM_RULES_OPTION, [] )[ $albert_id ];
		$rules = $entry['rules'] ?? [];
		if ( ! isset( self::SUPERSEDED[ $albert_id ] ) || ! is_array( $rules ) || $rules === [] || ( $entry['unmatched'] ?? '' ) !== 'default' ) {
			return true;
		}

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || ( $rule['action'] ?? '' ) !== 'disable' ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether Albert Premium stores a custom rule for an ability, active or not.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function has_premium_rules( string $ability_id ): bool {
		$rules = get_option( self::PREMIUM_RULES_OPTION, [] );

		return is_array( $rules ) && is_array( $rules[ $ability_id ] ?? null ) && ( $rules[ $ability_id ]['mode'] ?? '' ) === 'custom';
	}
}
