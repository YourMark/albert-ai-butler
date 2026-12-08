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
 * and callable by name. Per pair (comparison in `61-p2-overlap.md`):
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
	 * @since 1.7.0
	 * @var array<string, string>
	 */
	public const PHASED_OUT = [
		'albert/find-users' => 'core/users-query',
		'albert/find-posts' => 'core/content-query',
		'albert/find-pages' => 'core/content-query',
		'albert/view-post'  => 'core/content-query',
		'albert/view-page'  => 'core/content-query',
	];

	/**
	 * The post type each phased-out content ability reads, which core's query must expose.
	 *
	 * @since 1.7.0
	 * @var array<string, string>
	 */
	private const PHASED_OUT_TYPES = [
		'albert/find-posts' => 'post',
		'albert/find-pages' => 'page',
		'albert/view-post'  => 'post',
		'albert/view-page'  => 'page',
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
	 * Whether the assistant is steered from Albert's ability to core's on this site.
	 *
	 * Never on a network: there core's user query withholds email, login and
	 * roles from a site administrator who is not a super admin, which Albert's
	 * returns.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function is_superseded( string $albert_id ): bool {
		return self::replacement( $albert_id ) !== null;
	}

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
	 * Whether core's ability would be preferred here once it is registered.
	 *
	 * Everything {@see self::replacement()} asks except whether core has it:
	 * the blockers a WordPress update does not lift (a network, an Albert
	 * Premium whose rules would not carry over, the site's own opt-out).
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function would_prefer_core( string $albert_id ): bool {
		$core_id = self::SUPERSEDED[ $albert_id ] ?? null;

		if ( $core_id === null || is_multisite() ) {
			return false;
		}

		// Not a filter default: a filter must not be able to bypass the owner's rules.
		$carries_rules = class_exists( self::PREMIUM_SUPERSEDED_RULES );
		if ( ! self::premium_allows( defined( 'ALBERT_PREMIUM_VERSION' ) ? (string) constant( 'ALBERT_PREMIUM_VERSION' ) : null, $carries_rules, self::has_premium_rules( $albert_id ) ) ) {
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
	 * Announced on every WordPress version where core's ability does the job
	 * ({@see self::phase_out_covers()}), pointing to it only where nothing in
	 * {@see self::would_phase_out()} stands in the way. No removal is scheduled.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return Deprecation
	 * @since 1.7.0
	 */
	public static function phase_out( string $albert_id ): Deprecation {
		return new Deprecation(
			self::PHASED_OUT[ $albert_id ] ?? '',
			'1.7.0',
			null,
			static fn(): bool => self::would_phase_out( $albert_id ),
			'WordPress 7.2',
			true,
			static fn(): bool => self::phase_out_covers( $albert_id )
		);
	}

	/**
	 * Whether core's ability, as Albert's MCP layer extends it, returns what Albert's does for the current user.
	 *
	 * Asked each time a deprecation is looked up, including while abilities
	 * register, for the current user of that request: without one (cron,
	 * WP-CLI), Find Users is not deprecated, the safe default. Judged once
	 * core's ability is registered; before that nothing stands in the way. Users: only for a caller who may see every field of every user
	 * listed, as Find Users' edit context does: core leaves out the login,
	 * email and roles of a user the caller cannot edit, where Find Users leaves
	 * out the user, and on a network matches email only for a network
	 * administrator. Content: only where core's query exposes the post type.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function phase_out_covers( string $albert_id ): bool {
		$core_id = self::PHASED_OUT[ $albert_id ] ?? null;
		if ( $core_id === null ) {
			return false;
		}

		if ( $core_id === 'core/users-query' ) {
			return current_user_can( 'list_users' ) && current_user_can( 'edit_users' ) && ( ! is_multisite() || current_user_can( 'manage_network_users' ) );
		}

		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $core_id ) ) {
			return true;
		}

		$ability = wp_get_ability( $core_id );
		$types   = $ability !== null ? ( $ability->get_input_schema()['properties']['where']['properties']['type']['enum'] ?? [] ) : [];

		return is_array( $types ) && in_array( self::PHASED_OUT_TYPES[ $albert_id ] ?? '', $types, true );
	}

	/**
	 * Whether the assistant may be pointed from a phased-out ability to core's, apart from core having it.
	 *
	 * The blockers a WordPress update does not lift: Albert Premium rules on
	 * Albert's ability (they do not carry over to core's), an Albert Premium
	 * too old to rule on core's abilities, and the site's own opt-out.
	 *
	 * @param string $albert_id Albert's ability id.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function would_phase_out( string $albert_id ): bool {
		$core_id = self::PHASED_OUT[ $albert_id ] ?? null;
		if ( $core_id === null || self::has_premium_rules( $albert_id ) ) {
			return false;
		}

		$premium = defined( 'ALBERT_PREMIUM_VERSION' ) ? (string) constant( 'ALBERT_PREMIUM_VERSION' ) : null;
		if ( ! self::premium_allows( $premium, class_exists( self::PREMIUM_SUPERSEDED_RULES ) ) ) {
			return false;
		}

		/** This filter is documented in src/Core/CoreAbilityOverlap.php */
		return (bool) apply_filters( 'albert/core_overlap/prefer_core', true, $albert_id, $core_id );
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
