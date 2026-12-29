<?php
/**
 * Where an attention item is shown, and whether it can be dismissed
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves an item to its group, which decides its order and the status card.
 *
 * - `status`: a problem flagged `blocks_connections`. Listed first in the
 *   "Needs your attention" card and the notification panel, and the status
 *   card at the top of the Dashboard shows its title as a state.
 * - `attention`: every other problem and every warning, in the card and the
 *   panel after the connection problems.
 *
 * Any tone but `danger` is a warning, so an item with `info` or no tone, which
 * 1.6.0 showed, still shows. An item may be dismissed when it says so. Albert's
 * own problems never do: they go when fixed. A `danger` item that declares
 * `dismissible` keeps its cross, as in 1.6.0.
 *
 * @since 1.7.0
 */
final class Placement {

	/**
	 * On the status card: assistants cannot connect.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const STATUS = 'status';

	/**
	 * In Needs your attention.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const ATTENTION = 'attention';

	/**
	 * The placement of one item.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return string One of the class constants.
	 */
	public static function of( array $item ): string {
		return self::is_problem( $item ) && ! empty( $item['blocks_connections'] ) ? self::STATUS : self::ATTENTION;
	}

	/**
	 * The level modifier the item markup carries: urgent for a problem, attention for a warning.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return string urgent|attention.
	 */
	public static function level( array $item ): string {
		return self::is_problem( $item ) ? 'urgent' : 'attention';
	}

	/**
	 * Whether the item has a cross: any item that declares `dismissible`.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return bool
	 */
	public static function is_dismissible( array $item ): bool {
		return ! empty( $item['dismissible'] );
	}

	/**
	 * Whether the item is a problem rather than a warning.
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function is_problem( array $item ): bool {
		return ( $item['tone'] ?? null ) === 'danger';
	}
}
