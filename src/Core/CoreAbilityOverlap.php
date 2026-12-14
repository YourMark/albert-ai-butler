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
 * Per pair:
 * - Where core's does everything Albert's does, Albert's is deprecated in
 *   favour of core's ({@see Deprecations}) but stays registered and callable
 *   by name, and core's inherits whether Albert's was on for connections.
 * - Where Albert's does more, both stay. Core's content query is off for
 *   connections by default; Albert's MCP layer extends both queries for its
 *   own connections ({@see \Albert\MCP\CoreExtensions\Extensions}).
 *
 * Decided by whether core's ability is registered, never by version: core
 * registers `core/content-query` only when a post type opts in, and a host can
 * unregister any of them.
 *
 * Reading Albert Premium's version constant, rule class and rule option is a
 * deliberate exception to "core never depends on add-ons", not a pattern to
 * copy: Premium 1.0 and 1.1 cannot answer a new filter, and pointing the
 * assistant past their rules would bypass them. The three reads are guarded
 * (`defined()`, `class_exists()`, `is_array()`) and answer "no Premium, no
 * rules" when Premium or its option is missing; nothing else in Free reads
 * them.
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
	 * Core abilities off for connections unless the owner switches them on.
	 *
	 * Albert's posts and pages abilities search, sort, read terms and blocks,
	 * which core's cannot; two tools for one job make an assistant guess.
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
	 * Only ever passed to `class_exists()`: a guarded read of an add-on, see the class docblock.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const PREMIUM_SUPERSEDED_RULES = 'AlbertPremium\\Permissions\\SupersededRules';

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

		if ( self::premium_rules_stay_behind( $albert_id ) ) {
			return false;
		}

		// Not a filter default: a filter must not be able to bypass the owner's rules.
		// The guarded add-on reads the class docblock allows; Premium missing means neither is there.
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
		return array_keys( array_filter( self::SUPERSEDED, static fn( string $core ): bool => $core === $core_id ) );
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
