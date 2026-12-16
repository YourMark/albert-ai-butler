<?php
/**
 * Moving from deprecated abilities to their replacement
 *
 * @package Albert
 * @subpackage Core
 * @since      1.7.0
 */

namespace Albert\Core;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Switches a replacement on and every ability it takes over off, on the owner's say-so.
 *
 * Works for any declared {@see Deprecation} with a registered replacement,
 * Albert's or an add-on's. The group is every switched-on ability whose
 * deprecation points the assistant to the same replacement here, so a
 * deprecation is never left half done.
 *
 * @since 1.7.0
 */
final class AbilitySwitch {

	/**
	 * Albert Premium's class that copies its rules on a switch (1.2.0 and later).
	 *
	 * Only ever passed to `class_exists()`, as is Premium's main class below: a
	 * guarded read of an add-on, made for the same reason as the rule option's
	 * in {@see CoreAbilityOverlap}.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const PREMIUM_COPIES_RULES = 'AlbertPremium\\Permissions\\SwitchRules';

	/**
	 * The replacement for an ability and the switched-on abilities it takes over, or null when there is nothing to switch to.
	 *
	 * Null as well when `$from` is switched off, or when `albert/abilities/disabled_list`
	 * keeps the replacement off whatever its switch says.
	 *
	 * @param string $from A deprecated ability.
	 *
	 * @return array{to: string, from: list<string>}|null `from` always starts with `$from`.
	 * @since 1.7.0
	 */
	public static function group( string $from ): ?array {
		$declared = Deprecations::declared();
		$disabled = AbilitiesState::disabled();
		if ( ! isset( $declared[ $from ] ) || in_array( $from, $disabled, true ) || ! self::switchable( $from, $declared[ $from ] ) ) {
			return null;
		}

		$to = $declared[ $from ]->replacement;
		if ( self::forced_off( $to, $disabled ) ) {
			return null;
		}

		$ids = [ $from ];
		foreach ( $declared as $id => $deprecation ) {
			if ( $id !== $from && $deprecation->replacement === $to && ! in_array( $id, $disabled, true ) && self::switchable( $id, $deprecation ) ) {
				$ids[] = $id;
			}
		}

		return [
			'to'   => $to,
			'from' => $ids,
		];
	}

	/**
	 * Where Switch leads from an ability, for its row and panel button, or null when there is nothing to switch to.
	 *
	 * @param string $from A deprecated ability.
	 *
	 * @return array{to: string, toLabel: string}|null
	 * @since 1.7.0
	 */
	public static function target( string $from ): ?array {
		$group = self::group( $from );

		return $group === null ? null : [
			'to'      => $group['to'],
			'toLabel' => self::label( $group['to'] ),
		];
	}

	/**
	 * What the Switch dialog shows for an ability, or null when there is nothing to switch to.
	 *
	 * `perUser` marks an ability core's replacement shows less to some roles:
	 * Switch turns it off for everyone, them included.
	 *
	 * @param string $from A deprecated ability.
	 *
	 * @return array{to: string, toLabel: string, from: list<array{id: string, label: string, perUser: bool}>, items: list<array{id: string, label: string, ability: string, detail: string, copy: bool, checked: bool, manual: list<string>}>, rulesNotCopied: string|null}|null
	 * @since 1.7.0
	 */
	public static function offer( string $from ): ?array {
		$group = self::group( $from );
		if ( $group === null ) {
			return null;
		}

		$items    = self::items( $group['from'], $group['to'] );
		$declared = Deprecations::declared();

		return [
			'to'             => $group['to'],
			'toLabel'        => self::label( $group['to'] ),
			'from'           => array_map(
				static fn( string $id ): array => [
					'id'      => $id,
					'label'   => self::label( $id ),
					'perUser' => isset( $declared[ $id ] ) && $declared[ $id ]->per_user,
				],
				$group['from']
			),
			'items'          => $items,
			'rulesNotCopied' => self::rules_not_copied( $group['from'] ),
		];
	}

	/**
	 * Why Albert Premium's rules in the group are not copied: `update` for a Premium before 1.2.0, `inactive` when only its option remains; null when they are, or there are none.
	 *
	 * @param list<string> $from_ids The abilities to switch off.
	 *
	 * @return string|null
	 * @since 1.7.0
	 */
	private static function rules_not_copied( array $from_ids ): ?string {
		if ( class_exists( self::PREMIUM_COPIES_RULES ) || array_filter( $from_ids, [ CoreAbilityOverlap::class, 'has_premium_rules' ] ) === [] ) {
			return null;
		}

		return class_exists( 'AlbertPremium\\AlbertPremiumService' ) ? 'update' : 'inactive';
	}

	/**
	 * Switch the replacement on and the group off, then tell add-ons.
	 *
	 * @param string              $from    A deprecated ability.
	 * @param array<mixed, mixed> $choices The dialog's checkboxes, by item id; an item left out is unticked, so nothing copies that the owner did not see.
	 *
	 * @return array{to: string, from: list<string>, wasOn: bool, notCarried: list<string>}|WP_Error The switched group, whether the replacement was on before, and the labels of ticked items that did not carry over. An error when a listener threw: the switches are back as they were.
	 * @since 1.7.0
	 */
	public static function apply( string $from, array $choices = [] ): array|WP_Error {
		$group = self::group( $from );
		if ( $group === null ) {
			return new WP_Error(
				'switch_not_found',
				__( 'There is nothing to switch this ability to.', 'albert-ai-butler' ),
				[ 'status' => 404 ]
			);
		}

		$chosen = [];
		$labels = [];
		foreach ( self::items( $group['from'], $group['to'] ) as $item ) {
			$chosen[ $item['id'] ] = $item['copy'] && ! empty( $choices[ $item['id'] ] );
			$labels[ $item['id'] ] = $item['label'];
		}

		$disabled = AbilitiesState::disabled();
		$stored   = get_option( AbilitiesState::OPTION, null );
		$saved    = get_option( AbilitiesState::SAVED_OPTION );
		$pending  = array_intersect_key( AbilityReview::pending(), array_flip( [ $group['to'], ...$group['from'] ] ) );

		// Saving the toggles is what outranks a default-off replacement (CoreAbilityOverlap::off_by_default()).
		AbilitiesState::set_switches( [ $group['to'] ], $group['from'] );

		try {
			/**
			 * Fires after the owner switched from deprecated abilities to their replacement.
			 *
			 * @since 1.7.0
			 *
			 * @param list<string>        $from_ids The abilities switched off.
			 * @param string              $to_id    The replacement, switched on.
			 * @param array<string, bool> $choices  The dialog's checkboxes, by the id each `albert/abilities/switch_items` item gave.
			 */
			do_action( 'albert/abilities/switched', $group['from'], $group['to'], $chosen );
		} catch ( \Throwable $error ) {
			// Rules may be missing on the replacement, so it must not stay on.
			if ( $stored === null ) {
				delete_option( AbilitiesState::OPTION );
			} else {
				update_option( AbilitiesState::OPTION, $stored );
			}
			// Never saved before: the switches go back to following the defaults.
			if ( ! $saved ) {
				delete_option( AbilitiesState::SAVED_OPTION );
			}
			AbilityReview::restore( $pending );

			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- intentional error trail for addon authors.
				sprintf( '[Albert Switch] a listener of albert/abilities/switched threw %s: %s', $error::class, $error->getMessage() )
			);

			return new WP_Error(
				'switch_failed',
				__( 'Switching failed while carrying over your rules and skills, so your switches are back as they were. What already carried over stays.', 'albert-ai-butler' ),
				[ 'status' => 500 ]
			);
		}

		/**
		 * Filters which ticked items of a switch did not carry over.
		 *
		 * Asked right after `albert/abilities/switched`. Add the `id` of each
		 * item that failed: the owner is told which to set by hand.
		 *
		 * @since 1.7.0
		 *
		 * @param list<string>        $failed   Item ids.
		 * @param list<string>        $from_ids The abilities switched off.
		 * @param string              $to_id    The replacement, switched on.
		 * @param array<string, bool> $choices  The dialog's checkboxes, by item id.
		 */
		$failed = apply_filters( 'albert/abilities/switch_failures', [], $group['from'], $group['to'], $chosen );
		$failed = array_flip( array_filter( is_array( $failed ) ? $failed : [], 'is_string' ) );

		return $group + [
			'wasOn'      => ! in_array( $group['to'], $disabled, true ),
			'notCarried' => array_values( array_intersect_key( $labels, array_filter( $chosen ), $failed ) ),
		];
	}

	/**
	 * The extra choices add-ons offer in the dialog, such as copying permission rules.
	 *
	 * @param list<string> $from_ids The abilities to switch off.
	 * @param string       $to_id    The replacement.
	 *
	 * @return list<array{id: string, label: string, ability: string, detail: string, copy: bool, checked: bool, manual: list<string>}>
	 * @since 1.7.0
	 */
	private static function items( array $from_ids, string $to_id ): array {
		/**
		 * Filters the choices the Switch dialog offers, one checkbox each.
		 *
		 * Each item is `{ id, label, ability, detail, copy, checked, manual }`:
		 * `manual` lists what cannot be carried over and the owner sets by
		 * hand, under the label `ability` names, if any. An item
		 * with `copy` false has nothing to carry over and shows as a note, not
		 * a checkbox. The choices reach `albert/abilities/switched` keyed by `id`.
		 *
		 * @since 1.7.0
		 *
		 * @param array<mixed> $items    The items. Albert adds one per linked skill ({@see \Albert\MCP\Skills\SwitchSkills}).
		 * @param list<string> $from_ids The abilities to switch off.
		 * @param string       $to_id    The replacement.
		 */
		$filtered = apply_filters( 'albert/abilities/switch_items', [], $from_ids, $to_id );

		$items = [];
		foreach ( is_array( $filtered ) ? $filtered : [] as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) || $item['id'] === '' || ! is_string( $item['label'] ?? null ) ) {
				continue;
			}
			$copy                 = (bool) ( $item['copy'] ?? true );
			$items[ $item['id'] ] = [
				'id'      => $item['id'],
				'label'   => $item['label'],
				'ability' => is_string( $item['ability'] ?? null ) ? $item['ability'] : '',
				'detail'  => is_string( $item['detail'] ?? null ) ? $item['detail'] : '',
				'copy'    => $copy,
				'checked' => $copy && (bool) ( $item['checked'] ?? true ),
				'manual'  => array_values( array_filter( (array) ( $item['manual'] ?? [] ), 'is_string' ) ),
			];
		}

		return array_values( $items );
	}

	/**
	 * Whether the assistant could be pointed from an ability to its registered replacement here.
	 *
	 * Not for a per-user deprecation on a network: switching it off would
	 * reach users the replacement does not cover, such as site administrators.
	 *
	 * @param string      $id          The ability.
	 * @param Deprecation $deprecation Its deprecation.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function switchable( string $id, Deprecation $deprecation ): bool {
		return $id !== $deprecation->replacement
			&& ! ( $deprecation->per_user && is_multisite() )
			&& function_exists( 'wp_has_ability' ) && wp_has_ability( $id )
			&& in_array( $deprecation->state(), [ Deprecation::USE, Deprecation::SWITCH_ON ], true );
	}

	/**
	 * Whether `albert/abilities/disabled_list` keeps an ability off even with its switch on.
	 *
	 * @param string             $id       The ability.
	 * @param array<int, string> $disabled The saved toggles.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function forced_off( string $id, array $disabled ): bool {
		if ( AbilitiesState::is_enabled( $id ) ) {
			return false;
		}

		/** This filter is documented in src/Core/AbilitiesState.php */
		$filtered = apply_filters( 'albert/abilities/disabled_list', EnvironmentPolicy::apply( array_values( array_diff( $disabled, [ $id ] ) ) ) );

		return in_array( $id, array_map( 'strval', (array) $filtered ), true );
	}

	/**
	 * An ability's label, or its id.
	 *
	 * @param string $id The ability.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function label( string $id ): string {
		$ability = wp_has_ability( $id ) ? wp_get_ability( $id ) : null;

		return $ability !== null ? $ability->get_label() : $id;
	}
}
