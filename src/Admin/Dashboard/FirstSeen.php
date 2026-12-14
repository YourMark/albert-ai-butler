<?php
/**
 * When each notification first appeared
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * Gives every attention item a `date`: when it first appeared, unless its source knows better.
 *
 * Site-wide, like {@see Dismissed}: the time is recorded the first time an
 * item id is current, kept while it stays, and forgotten once it is gone, so a
 * returning item starts fresh. An item that brings its own `date` keeps it.
 *
 * @since 1.7.0
 */
final class FirstSeen {

	/**
	 * Option holding `item id => Unix time first seen`.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const OPTION = 'albert_attention_first_seen';

	/**
	 * Date every item, recording the ones seen for the first time and forgetting the ones gone.
	 *
	 * Pass every current item, dismissed ones included, so a dismissed item
	 * keeps its time for Undo.
	 *
	 * @since 1.7.0
	 *
	 * @param array<int, array<string, mixed>> $items Current items.
	 * @param int|null                         $now   Unix time. Null for now.
	 *
	 * @return array<int, array<string, mixed>> The items, each with a `date`.
	 */
	public static function stamp( array $items, ?int $now = null ): array {
		$now    = $now ?? time();
		$stored = self::all();
		$seen   = [];

		foreach ( $items as $i => $item ) {
			$id = (string) ( $item['id'] ?? '' );

			if ( $id === '' ) {
				continue;
			}

			$seen[ $id ] = $stored[ $id ] ?? $now;

			if ( ! is_numeric( $item['date'] ?? null ) || (int) $item['date'] <= 0 ) {
				$items[ $i ]['date'] = $seen[ $id ];
			}
		}

		if ( $seen != $stored ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Loose: a new order of the same items is no change.
			update_option( self::OPTION, $seen, false );
		}

		return $items;
	}

	/**
	 * Every recorded item, as `id => Unix time`.
	 *
	 * @since 1.7.0
	 *
	 * @return array<string, int>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION, [] );
		$all = [];

		// PHP stores a numeric id such as '123' as an int key; it is still an id.
		foreach ( is_array( $raw ) ? $raw : [] as $id => $time ) {
			if ( is_int( $time ) && $time > 0 ) {
				$all[ (string) $id ] = $time;
			}
		}

		return $all;
	}
}
