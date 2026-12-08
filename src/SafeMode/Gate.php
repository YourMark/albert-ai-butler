<?php
/**
 * Safe-mode gate rule.
 *
 * @package Albert
 * @subpackage SafeMode
 * @since      1.5.0
 */

namespace Albert\SafeMode;

defined( 'ABSPATH' ) || exit;

use Albert\Database\Tables;
use Albert\Settings\Value;
use Albert\Undo\Window;
use WP_Ability;

/**
 * Decides whether a given ability call must be held for approval.
 *
 * Two questions, both of which must be yes: is safe mode on, and is this call
 * one safe mode gates? The second is answered on two axes — the annotation
 * ({@see self::is_gated_ability()}) and the risk of the call itself
 * ({@see RiskPolicy}) — because the annotation alone lets privilege changes and
 * foundational-option writes through under a `destructive: false` preset.
 *
 * @since 1.5.0
 */
class Gate {

	/**
	 * The setting that turns safe mode on or off.
	 *
	 * Read through {@see Value} so a `wp-config.php` constant
	 * (`ALBERT_SAFE_MODE`) or the `albert/settings/value/albert_safe_mode`
	 * filter can pin it across a fleet, exactly like the privacy mode.
	 *
	 * @since 1.5.0
	 * @var string
	 */
	public const OPTION = 'albert_safe_mode';

	/**
	 * On unless a site says otherwise.
	 *
	 * Gating destructive calls is the point of the feature, and a safety default
	 * that ships off protects nobody who never finds the setting.
	 *
	 * @since 1.5.0
	 * @var string
	 */
	public const DEFAULT_VALUE = 'on';

	/**
	 * Abilities safe mode does not hold unless a site says otherwise.
	 * `albert/revert-change` only takes out what the same connection put in,
	 * so holding it would make an owner approve undoing a mistake.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	public const DEFAULT_EXEMPT = [ 'albert/revert-change' ];

	/**
	 * Abilities whose call without `force` only moves the item to the trash.
	 *
	 * Each refuses, through core's REST delete, rather than purges when the site has no trash.
	 *
	 * @since 1.6.0
	 * @var string[]
	 */
	private const TRASH_ABILITIES = [ 'albert/delete-post', 'albert/delete-page', 'albert/delete-pattern', 'albert/delete-comment' ];

	/**
	 * Abilities {@see self::revert_covers()} can release, for the Abilities screen.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	public const REVERT_COVERED = [ 'albert/restore-revision', 'albert/moderate-comment' ];

	/**
	 * Classifies a call's risk beyond its annotation.
	 *
	 * @since 1.5.0
	 * @var RiskPolicy
	 */
	private RiskPolicy $risk;

	/**
	 * Wire the gate to its risk policy.
	 *
	 * @param RiskPolicy|null $risk Risk classifier; defaults to a fresh one.
	 */
	public function __construct( ?RiskPolicy $risk = null ) {
		$this->risk = $risk ?? new RiskPolicy();
	}

	/**
	 * Whether safe mode is switched on.
	 *
	 * @return bool
	 * @since 1.5.0
	 */
	public function is_enabled(): bool {
		// Asks "did somebody turn this off", never "is it exactly the string
		// on". A boolean true from a constant is not the string `on`, and a
		// straight equality check read it as off, which is the wrong direction
		// to be wrong in for a safety switch.
		return ! self::means_off( Value::get( self::OPTION, self::DEFAULT_VALUE ) );
	}

	/**
	 * Coerce a stored value to `on` or `off`.
	 *
	 * The setting's `sanitize_callback`, so an unrecognised value is stored as the
	 * secure default rather than as itself. A malformed value would otherwise read
	 * as "not on" and silently disable the gate.
	 *
	 * @param mixed $value The submitted value.
	 *
	 * @return string `on` or `off`.
	 * @since 1.5.0
	 */
	public static function sanitize( $value ): string {
		return self::means_off( $value ) ? 'off' : self::DEFAULT_VALUE;
	}

	/**
	 * Whether a value asks for safe mode to be off.
	 *
	 * Booleans count, because `define( 'ALBERT_SAFE_MODE', false )` is the
	 * obvious spelling. Only an explicit off wins: anything unrecognised means
	 * on, so a typo fails towards the gate.
	 *
	 * @param mixed $value The submitted or configured value.
	 *
	 * @return bool
	 * @since 1.5.0
	 */
	public static function means_off( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value === false;
		}

		if ( is_int( $value ) ) {
			return $value === 0;
		}

		return is_string( $value ) && in_array( strtolower( trim( $value ) ), [ 'off', 'false', 'no', '0' ], true );
	}

	/**
	 * Whether a value is a recognised setting for this option.
	 *
	 * The override validator, so a constant or filter Albert cannot read is
	 * skipped rather than pinning the site to something it did not mean. Shares
	 * {@see self::means_off()} with the sanitiser so the two cannot drift.
	 *
	 * @param mixed $value The configured value.
	 *
	 * @return bool
	 * @since 1.5.0
	 */
	public static function is_valid( $value ): bool {
		if ( is_bool( $value ) || is_int( $value ) ) {
			return true;
		}

		return is_string( $value )
			&& in_array( strtolower( trim( $value ) ), [ 'on', 'off', 'true', 'false', 'yes', 'no', '1', '0' ], true );
	}

	/**
	 * Whether this ability call must be staged for approval instead of run.
	 *
	 * Held when safe mode is on and the call is either high-risk by its input
	 * ({@see RiskPolicy}) or destructive/unannotated by its annotation. The risk
	 * axis is what catches a privilege change or an option write that the
	 * annotation preset marks `destructive: false`. An add-on can then add a
	 * hold of its own through `albert/safe_mode/should_hold`.
	 *
	 * @param WP_Ability           $ability The ability about to execute.
	 * @param array<string, mixed> $input   Its captured input.
	 *
	 * @return bool
	 * @since 1.5.0
	 * @since 1.6.0 Add-ons can hold a call through `albert/safe_mode/should_hold`.
	 * @since 1.6.0 A trash-only call is not held ({@see self::is_trash_only()}).
	 * @since 1.7.0 A call Revert covers is not held by name ({@see self::revert_covers()}).
	 */
	public function must_gate( WP_Ability $ability, array $input = [] ): bool {
		if ( ! $this->is_enabled() ) {
			return false;
		}

		$name = $ability->get_name();

		if ( $this->is_exempt( $name ) ) {
			return false;
		}

		$hold = $this->risk->must_hold( $ability, $input, ! $this->revert_covers( $ability, $input ) )
			|| ( $this->is_gated_ability( $ability ) && ! $this->is_trash_only( $ability, $input ) );

		/**
		 * Filters whether safe mode holds this call for approval.
		 *
		 * Runs after both of Albert's axes, so an add-on can hold a call on its
		 * input. It can add a hold, never release one: Albert's own decision is
		 * OR-ed with the result. Not called when safe mode is off or the ability
		 * is exempt.
		 *
		 * @since 1.6.0
		 *
		 * @param bool                 $hold    Whether Albert's own policy holds the call.
		 * @param string               $ability The ability id.
		 * @param array<string, mixed> $input   The call's captured input.
		 * @param int                  $user_id The user making the call.
		 */
		$filtered = apply_filters( 'albert/safe_mode/should_hold', $hold, $name, $input, get_current_user_id() );

		return $hold || (bool) $filtered;
	}

	/**
	 * Whether an owner has excused this ability from the gate in code.
	 *
	 * The relief valve: without one, an owner with a noisy ability they trust
	 * switches safe mode off entirely.
	 *
	 * Excuses *staging* and nothing else. Permission checks still run, and
	 * {@see ConnectionGuard} still refuses writes to Albert's own control
	 * options whatever is listed, so this cannot open the gate from inside.
	 *
	 * @param string $ability_name The ability id.
	 *
	 * @return bool
	 * @since 1.5.0
	 */
	public function is_exempt( string $ability_name ): bool {
		/**
		 * Filters the abilities safe mode never holds.
		 *
		 * Wins over `albert/safe_mode/high_risk_abilities`: naming an ability
		 * here is a statement about this site, where the risk list is a general
		 * default.
		 *
		 * @since 1.5.0
		 *
		 * @param list<string> $abilities Ability ids to let through ungated.
		 */
		$exempt = apply_filters( 'albert/safe_mode/exempt_abilities', self::DEFAULT_EXEMPT );

		return is_array( $exempt ) && in_array( $ability_name, $exempt, true );
	}

	/**
	 * Whether an ability is destructive, or does not say.
	 *
	 * The rule is deliberately `destructive !== false`, never `=== true`: an
	 * ability that has not declared itself is gated, not waved through. A
	 * third-party ability with no annotations is an unknown, and an unknown
	 * that might delete data is exactly what a person should get to see first.
	 * Only an explicit `destructive: false` — which every read, create and
	 * update ability sets — is trusted to run unattended.
	 *
	 * **Do not weaken this to `=== true`.** That inverts the safety property
	 * from fail-safe to fail-open: every unannotated ability would then run
	 * without approval, which is the one outcome this gate exists to prevent.
	 *
	 * `readonly: true` is **not** an escape either, and that is deliberate. It is
	 * tempting, since a read cannot be destructive and some plugins annotate only
	 * that key, but it makes a single self-reported flag sufficient to skip the
	 * gate. `destructive: false` is the one claim this trusts, and an ability
	 * that means "read" can make it.
	 *
	 * The MCP transport wrapper (`mcp-adapter/execute-ability`) is itself
	 * annotated `destructive: true`, so it would gate here — but it never
	 * reaches this method, because {@see \Albert\Execution\InterceptorDecision}
	 * skips that firing and lets the real ability it wraps arrive instead.
	 *
	 * @param WP_Ability $ability The ability to classify.
	 *
	 * @return bool True when destructive or unannotated.
	 * @since 1.5.0
	 */
	public function is_gated_ability( WP_Ability $ability ): bool {
		$annotations = $ability->get_meta_item( 'annotations', [] );
		$destructive = is_array( $annotations ) ? ( $annotations['destructive'] ?? null ) : null;

		return $destructive !== false;
	}

	/**
	 * Whether this call only moves a post, page, pattern or comment to the trash.
	 *
	 * Trash is core's own undo, so only the permanent call needs a person. Anything but
	 * an absent or exactly `false` `force` is held, a string `"false"` included.
	 *
	 * @param WP_Ability           $ability The ability about to execute.
	 * @param array<string, mixed> $input   Its captured input.
	 *
	 * @return bool
	 * @since 1.6.0
	 */
	public function is_trash_only( WP_Ability $ability, array $input ): bool {
		return in_array( $ability->get_name(), self::TRASH_ABILITIES, true )
			&& ( ! array_key_exists( 'force', $input ) || $input['force'] === false );
	}

	/**
	 * Whether Revert can put this call back, so its ability is not held by name.
	 *
	 * A literal list, like {@see self::is_trash_only()}, so a third party cannot
	 * release itself; each entry is here because its revert is tested end to end.
	 * Only while the journal records the call: without the record there is
	 * nothing to revert. The input axis of {@see RiskPolicy} still applies.
	 *
	 * @param WP_Ability           $ability The ability about to execute.
	 * @param array<string, mixed> $input   Its captured input.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function revert_covers( WP_Ability $ability, array $input ): bool {
		$name = $ability->get_name();
		// The list the Abilities screen shows is the one that decides; PHPStan
		// flags a name added to it without an arm below.
		if ( ! in_array( $name, self::REVERT_COVERED, true ) ) {
			return false;
		}

		$covered = match ( $name ) {
			// A post's title, content, excerpt and revisioned meta change, and core keeps the revision too.
			'albert/restore-revision' => true,
			// Hold and spam set a status back. Approve publishes a visitor's text at
			// once, which no revert takes back; one call sets one status for all its ids.
			// Akismet reports spam to its service as it happens, which no revert takes back either.
			'albert/moderate-comment' => $this->covers_status( $input['status'] ?? null ),
		};

		if ( ! $covered || ! self::journal_records() ) {
			return false;
		}

		/**
		 * Filters whether safe mode lets a call through because Revert covers it.
		 *
		 * Can keep a call held, never release one: Albert's own answer is AND-ed
		 * with the result. Only asked for a call Albert would release.
		 *
		 * @since 1.7.0
		 *
		 * @param bool                 $covers  Always true when asked.
		 * @param string               $ability The ability id.
		 * @param array<string, mixed> $input   The call's captured input.
		 */
		return (bool) apply_filters( 'albert/safe_mode/revert_covers', true, $name, $input );
	}

	/**
	 * Whether a moderation status is one Revert takes back.
	 *
	 * Exactly `hold`, or `spam` without Akismet; anything else, a different
	 * spelling included, is held.
	 *
	 * @param mixed $status The captured status.
	 *
	 * @return bool
	 */
	private function covers_status( $status ): bool {
		return $status === 'hold' || ( $status === 'spam' && ! self::akismet_active() );
	}

	/**
	 * Whether Akismet is active, on this site or the network.
	 *
	 * @return bool
	 */
	private static function akismet_active(): bool {
		if ( class_exists( 'Akismet', false ) ) {
			return true;
		}

		$plugin = 'akismet/akismet.php';

		return in_array( $plugin, (array) get_option( 'active_plugins', [] ), true )
			|| ( is_multisite() && isset( ( (array) get_site_option( 'active_sitewide_plugins', [] ) )[ $plugin ] ) );
	}

	/**
	 * Whether the change journal is recording the current call.
	 *
	 * The window opens before the ability runs and writes its entry lazily, so
	 * the tables are checked too: a missing one fails only after the change.
	 * A failure after this check leaves the change unrecorded; the failure
	 * counter is what says so.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function journal_records(): bool {
		global $wpdb;

		$recorder = Window::recorder();
		if ( $recorder === null || $recorder->is_failed() ) {
			return false;
		}

		foreach ( [ Tables::changes(), Tables::change_items() ] as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the table exists now; a cached answer could release a call nothing records.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				return false;
			}
		}

		return true;
	}
}
