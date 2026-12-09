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
	 * The replacement for an ability and the switched-on abilities it takes over, or null when there is nothing to switch to.
	 *
	 * @param string $from A deprecated ability.
	 *
	 * @return array{to: string, from: list<string>}|null `from` always starts with `$from`.
	 * @since 1.7.0
	 */
	public static function group( string $from ): ?array {
		$declared = Deprecations::declared();
		if ( ! isset( $declared[ $from ] ) || ! self::switchable( $from, $declared[ $from ] ) ) {
			return null;
		}

		$to       = $declared[ $from ]->replacement;
		$disabled = AbilitiesState::disabled();
		$ids      = [ $from ];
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
	 * What the Switch dialog shows for an ability, or null when there is nothing to switch to.
	 *
	 * @param string $from A deprecated ability.
	 *
	 * @return array{to: string, toLabel: string, from: list<array{id: string, label: string}>, items: list<array{id: string, label: string, detail: string, checked: bool, manual: list<string>}>, rulesNotCopied: bool}|null
	 * @since 1.7.0
	 */
	public static function offer( string $from ): ?array {
		$group = self::group( $from );
		if ( $group === null ) {
			return null;
		}

		$items = self::items( $group['from'], $group['to'] );

		return [
			'to'             => $group['to'],
			'toLabel'        => self::label( $group['to'] ),
			'from'           => array_map(
				static fn( string $id ): array => [
					'id'    => $id,
					'label' => self::label( $id ),
				],
				$group['from']
			),
			'items'          => $items,
			// An Albert Premium without the filter (before 1.2.0) leaves its rules behind.
			'rulesNotCopied' => $items === [] && array_filter( $group['from'], [ CoreAbilityOverlap::class, 'has_premium_rules' ] ) !== [],
		];
	}

	/**
	 * Switch the replacement on and the group off, then tell add-ons.
	 *
	 * @param string              $from    A deprecated ability.
	 * @param array<mixed, mixed> $choices The dialog's checkboxes, by item id; an item left out keeps its default.
	 *
	 * @return array{to: string, from: list<string>}|WP_Error The switched group.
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
		foreach ( self::items( $group['from'], $group['to'] ) as $item ) {
			$chosen[ $item['id'] ] = isset( $choices[ $item['id'] ] ) ? (bool) $choices[ $item['id'] ] : $item['checked'];
		}

		// Saving the toggles is what outranks a default-off replacement (CoreAbilityOverlap::off_by_default()).
		AbilitiesState::set_enabled_bulk( [ $group['to'] ], true );
		AbilitiesState::set_enabled_bulk( $group['from'], false );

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

		return $group;
	}

	/**
	 * The extra choices add-ons offer in the dialog, such as copying permission rules.
	 *
	 * @param list<string> $from_ids The abilities to switch off.
	 * @param string       $to_id    The replacement.
	 *
	 * @return list<array{id: string, label: string, detail: string, checked: bool, manual: list<string>}>
	 * @since 1.7.0
	 */
	private static function items( array $from_ids, string $to_id ): array {
		/**
		 * Filters the choices the Switch dialog offers, one checkbox each.
		 *
		 * Each item is `{ id, label, detail, checked, manual }`: `manual` lists
		 * what cannot be carried over and the owner sets by hand. The choices
		 * reach `albert/abilities/switched` keyed by `id`.
		 *
		 * @since 1.7.0
		 *
		 * @param array<mixed> $items    The items. Albert adds none.
		 * @param list<string> $from_ids The abilities to switch off.
		 * @param string       $to_id    The replacement.
		 */
		$filtered = apply_filters( 'albert/abilities/switch_items', [], $from_ids, $to_id );

		$items = [];
		foreach ( is_array( $filtered ) ? $filtered : [] as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['id'] ?? null ) || $item['id'] === '' || ! is_string( $item['label'] ?? null ) ) {
				continue;
			}
			$items[ $item['id'] ] = [
				'id'      => $item['id'],
				'label'   => $item['label'],
				'detail'  => is_string( $item['detail'] ?? null ) ? $item['detail'] : '',
				'checked' => (bool) ( $item['checked'] ?? true ),
				'manual'  => array_values( array_filter( (array) ( $item['manual'] ?? [] ), 'is_string' ) ),
			];
		}

		return array_values( $items );
	}

	/**
	 * Whether the assistant could be pointed from an ability to its registered replacement here.
	 *
	 * @param string      $id          The ability.
	 * @param Deprecation $deprecation Its deprecation.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function switchable( string $id, Deprecation $deprecation ): bool {
		return $id !== $deprecation->replacement && function_exists( 'wp_has_ability' ) && wp_has_ability( $id ) && in_array( $deprecation->state(), [ Deprecation::USE, Deprecation::SWITCH_ON ], true );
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
