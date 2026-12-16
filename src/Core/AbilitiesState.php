<?php
/**
 * Abilities State
 *
 * Single owner of the enabled/disabled state for registered abilities.
 *
 * @package Albert
 * @subpackage Core
 * @since      1.3.0
 */

namespace Albert\Core;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * AbilitiesState class
 *
 * Centralizes read/write access to the `albert_disabled_abilities` blocklist
 * option. The admin page, the REST API, and the legacy AJAX handler all go
 * through here so the option is mutated identically everywhere — there is one
 * place that knows the fresh-install default and the "saved" marker.
 *
 * @since 1.3.0
 */
class AbilitiesState {

	/**
	 * Option storing the disabled-abilities blocklist (array of ability IDs).
	 *
	 * @since 1.3.0
	 * @var string
	 */
	public const OPTION = 'albert_disabled_abilities';

	/**
	 * Option flag set once the admin has saved their toggles at least once.
	 *
	 * Until it is set, an empty blocklist means "use the fresh-install default"
	 * rather than "everything enabled".
	 *
	 * @since 1.3.0
	 * @var string
	 */
	public const SAVED_OPTION = 'albert_abilities_saved';

	/**
	 * The toggles as saved: what the Abilities screen shows and writes.
	 *
	 * On a fresh install (no saved toggles yet) returns the default blocklist
	 * (non-readonly abilities, and a few read-only ones) from
	 * {@see AbilitiesRegistry::get_default_disabled_abilities()}.
	 * Use {@see self::effective()} to decide what an assistant may use.
	 *
	 * @return array<int, string>
	 * @since 1.3.0
	 */
	public static function disabled(): array {
		$disabled = get_option( self::OPTION, [] );

		if ( empty( $disabled ) && ! get_option( self::SAVED_OPTION ) ) {
			return AbilitiesRegistry::get_default_disabled_abilities();
		}

		return array_values( array_map( 'strval', (array) $disabled ) );
	}

	/**
	 * The abilities switched off for assistants in this request.
	 *
	 * The saved toggles, narrowed by the {@see EnvironmentPolicy}, then through
	 * `albert/abilities/disabled_list`, minus the MCP transport tools. Kept apart
	 * from {@see self::disabled()} so neither reaches the screen's toggles or
	 * gets saved into them.
	 *
	 * @return array<int, string>
	 * @since 1.6.0
	 */
	public static function effective(): array {
		/**
		 * Filters which abilities are switched off for assistants.
		 *
		 * Switched-off abilities stay registered: they are left out of Albert's
		 * discovery and refused over Albert's MCP server, and nothing else on
		 * the site is affected. Add or remove ids for this request without
		 * writing the saved toggles.
		 *
		 * @since 1.2.0
		 * @since 1.6.0 Applies to Albert's own abilities too, no longer
		 *              unregisters anything, and receives the list after the
		 *              environment policy.
		 *
		 * @param array<int, string> $disabled Ability IDs switched off for assistants.
		 */
		$filtered = apply_filters( 'albert/abilities/disabled_list', EnvironmentPolicy::apply( self::disabled() ) );

		$filtered = array_values( array_unique( array_map( 'strval', (array) $filtered ) ) );

		return array_values( array_diff( $filtered, AbilitiesRegistry::get_protected_abilities() ) );
	}

	/**
	 * Whether assistants connected through Albert may use an ability.
	 *
	 * @param string $ability_id Ability ID.
	 *
	 * @return bool
	 * @since 1.3.0
	 * @since 1.6.0 Reads {@see self::effective()}, so the filter applies.
	 */
	public static function is_enabled( string $ability_id ): bool {
		return ! in_array( $ability_id, self::effective(), true );
	}

	/**
	 * The refusal an assistant gets for a switched-off ability.
	 *
	 * Names the replacement of a deprecated ability when that is on, so a
	 * skill or description that still names the old one leads somewhere.
	 *
	 * @param string $label      The ability's label, or its id when there is none.
	 * @param string $ability_id The ability, to name its replacement; empty for none.
	 *
	 * @return WP_Error Code `ability_disabled`, which the log records as Blocked.
	 * @since 1.6.0
	 * @since 1.7.0 Added `$ability_id`.
	 */
	public static function switched_off_error( string $label, string $ability_id = '' ): WP_Error {
		$message = sprintf(
			/* translators: %s: ability name */
			__( 'The ability "%s" is switched off on this site.', 'albert-ai-butler' ),
			$label
		);

		$deprecation = $ability_id !== '' ? Deprecations::get( $ability_id ) : null;
		if ( $deprecation !== null && $deprecation->steers() ) {
			$message .= ' ' . $deprecation->advice();
		}

		return new WP_Error( 'ability_disabled', $message, [ 'status' => 403 ] );
	}

	/**
	 * Enable or disable a single ability.
	 *
	 * Mutates only the requested ability so two concurrent toggles can't clobber
	 * each other, and records that toggles have been saved. Choosing a state is
	 * reviewing it, so the ability leaves the review list.
	 *
	 * @param string $ability_id Ability ID.
	 * @param bool   $enabled    Desired enabled state.
	 *
	 * @return void
	 * @since 1.3.0
	 * @since 1.7.0 Marks the ability as reviewed.
	 */
	public static function set_enabled( string $ability_id, bool $enabled ): void {
		$disabled = self::disabled();

		if ( $enabled ) {
			$disabled = array_values( array_diff( $disabled, [ $ability_id ] ) );
		} elseif ( ! in_array( $ability_id, $disabled, true ) ) {
			$disabled[] = $ability_id;
		}

		update_option( self::OPTION, $disabled );
		update_option( self::SAVED_OPTION, true );
		AbilityReview::mark_reviewed( [ $ability_id ] );
	}

	/**
	 * Enable or disable many abilities at once with a single option write, and
	 * mark them as reviewed.
	 *
	 * @param array<int, string> $ability_ids Ability IDs to change.
	 * @param bool               $enabled     Desired enabled state for all of them.
	 *
	 * @return void
	 * @since 1.3.0
	 * @since 1.7.0 Marks the abilities as reviewed.
	 */
	public static function set_enabled_bulk( array $ability_ids, bool $enabled ): void {
		if ( $enabled ) {
			self::set_switches( $ability_ids, [] );
		} else {
			self::set_switches( [], $ability_ids );
		}
	}

	/**
	 * Switch some abilities on and others off with a single option write, and mark them all as reviewed.
	 *
	 * @param array<int, string> $on_ids  Ability IDs to switch on.
	 * @param array<int, string> $off_ids Ability IDs to switch off; they win over `$on_ids`.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function set_switches( array $on_ids, array $off_ids ): void {
		if ( empty( $on_ids ) && empty( $off_ids ) ) {
			return;
		}

		$disabled = array_fill_keys( self::disabled(), true );

		foreach ( $on_ids as $ability_id ) {
			unset( $disabled[ $ability_id ] );
		}
		foreach ( $off_ids as $ability_id ) {
			$disabled[ $ability_id ] = true;
		}

		update_option( self::OPTION, array_values( array_map( 'strval', array_keys( $disabled ) ) ) );
		update_option( self::SAVED_OPTION, true );
		AbilityReview::mark_reviewed( array_values( array_unique( [ ...$on_ids, ...$off_ids ] ) ) );
	}
}
