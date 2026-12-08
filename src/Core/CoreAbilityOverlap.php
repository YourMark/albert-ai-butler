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

use Albert\Contracts\Interfaces\Hookable;

/**
 * Gives an assistant one tool per job where WordPress 7.2's abilities overlap Albert's.
 *
 * Per pair (comparison in the 1.7.0 plan, `61-p2-overlap.md`):
 * - Where core's does everything Albert's does, core's is preferred: Albert's
 *   stays registered and callable by name, so callers, saved prompts and
 *   skills keep working, but its description points to core's, and core's
 *   inherits whether Albert's was on for connections.
 * - Where Albert's does more, both stay. Core's is off for connections by
 *   default, and its description says which of Albert's to use.
 *
 * Decided by whether core's ability is registered, never by version: core
 * registers `core/content-query` only when a post type opts in, and a host can
 * unregister any of them.
 *
 * @since 1.7.0
 */
class CoreAbilityOverlap implements Hookable {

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
	 * Register the description lines.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'wp_register_ability_args', [ $this, 'steer' ], 30, 2 );
	}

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

		if ( $core_id === null || is_multisite() || ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $core_id ) ) {
			return null;
		}

		// Not a filter default: a filter must not be able to bypass the owner's rules.
		$carries_rules = class_exists( self::PREMIUM_SUPERSEDED_RULES );
		if ( ! self::premium_allows( defined( 'ALBERT_PREMIUM_VERSION' ) ? (string) constant( 'ALBERT_PREMIUM_VERSION' ) : null, $carries_rules, self::has_premium_rules( $albert_id ) ) ) {
			return null;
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
		if ( ! apply_filters( 'albert/core_overlap/prefer_core', true, $albert_id, $core_id ) ) {
			return null;
		}

		return $core_id;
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

	/**
	 * Tell the assistant, and the owner on the Abilities screen, which tool to use.
	 *
	 * @param array<string, mixed> $args The registration arguments.
	 * @param string               $name The ability being registered.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function steer( array $args, string $name ): array {
		$replacement = self::replacement( $name );

		$line = match ( true ) {
			$replacement !== null          => 'WordPress\'s ' . $replacement . ' does this too. Prefer it.',
			$name === 'core/users-query'   => 'To search users by name or email, use albert/find-users. Ask for the fields you need: by default only the public profile is returned.',
			$name === 'core/content-query' => 'Albert\'s albert/find-posts, albert/view-post, albert/find-pages and albert/view-page do this too, and also search, sort and read blocks and terms. Prefer them.',
			default                        => '',
		};

		if ( $line !== '' && is_string( $args['description'] ?? null ) ) {
			$args['description'] = rtrim( $args['description'] ) . ' ' . $line;
		}

		return $args;
	}
}
