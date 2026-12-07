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
 * Resolves an item to one place on screen, so a message is said once.
 *
 * - `status`: a problem flagged `blocks_connections`. The status card at the
 *   top of the Dashboard, and the notification panel.
 * - `attention`: every other problem and every warning. The "Needs your
 *   attention" card and the notification panel.
 *
 * Any other tone is not shown. A problem has no cross: it goes when it is
 * fixed. A warning may be dismissed when it says so.
 *
 * @since 1.7.0
 */
final class Placement {

	public const STATUS    = 'status';
	public const ATTENTION = 'attention';

	/**
	 * The placement of one item, or null when it is not shown.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return string|null One of the class constants.
	 */
	public static function of( array $item ): ?string {
		return match ( $item['tone'] ?? null ) {
			'danger'  => empty( $item['blocks_connections'] ) ? self::ATTENTION : self::STATUS,
			'warning' => self::ATTENTION,
			default   => null,
		};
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
		return ( $item['tone'] ?? null ) === 'danger' ? 'urgent' : 'attention';
	}

	/**
	 * Whether the item has a cross: a warning that declares `dismissible`.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return bool
	 */
	public static function is_dismissible( array $item ): bool {
		return ( $item['tone'] ?? null ) === 'warning' && ! empty( $item['dismissible'] );
	}
}
