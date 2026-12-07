<?php
/**
 * Attention items grouped by placement
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * The status and attention groups, and the counts drawn from them.
 *
 * The card's count, the panel's count and the bell count from here, so they
 * cannot disagree.
 *
 * @since 1.7.0
 */
final class NotificationSet {

	/**
	 * Bell badge states.
	 *
	 * @since 1.7.0
	 */
	public const BELL_PROBLEM = 'problem';
	public const BELL_WARNING = 'warning';
	public const BELL_NONE    = 'none';

	/**
	 * Build the set.
	 *
	 * @since 1.7.0
	 *
	 * @param array<int, array<string, mixed>> $status    Problems that stop assistants connecting, for the status card.
	 * @param array<int, array<string, mixed>> $attention Problems first, then warnings.
	 */
	public function __construct(
		public readonly array $status,
		public readonly array $attention
	) {}

	/**
	 * Group and sort items. Items with no placement are left out.
	 *
	 * Arrival order holds within each level, because `usort()` is stable.
	 *
	 * @since 1.7.0
	 *
	 * @param array<int, array<string, mixed>> $items Items from {@see Attention::items()}.
	 *
	 * @return self
	 */
	public static function from_items( array $items ): self {
		$status    = [];
		$attention = [];

		foreach ( $items as $item ) {
			$placement = Placement::of( $item );

			if ( $placement === Placement::STATUS ) {
				$status[] = $item;
			} elseif ( $placement === Placement::ATTENTION ) {
				$attention[] = $item;
			}
		}

		usort(
			$attention,
			static fn( array $a, array $b ): int => ( Placement::level( $a ) === 'urgent' ? 0 : 1 ) <=> ( Placement::level( $b ) === 'urgent' ? 0 : 1 )
		);

		return new self( $status, $attention );
	}

	/**
	 * Every item the panel lists: connection problems first, then the card's items.
	 *
	 * @since 1.7.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function panel_items(): array {
		return array_merge( $this->status, $this->attention );
	}

	/**
	 * Items in the card: the attention group, without the problems the status card shows.
	 *
	 * @since 1.7.0
	 *
	 * @return int
	 */
	public function attention_count(): int {
		return count( $this->attention );
	}

	/**
	 * Problems anywhere: connection problems plus problems in the attention group.
	 *
	 * @since 1.7.0
	 *
	 * @return int
	 */
	public function problem_count(): int {
		$problems = array_filter( $this->attention, static fn( array $item ): bool => Placement::level( $item ) === 'urgent' );

		return count( $this->status ) + count( $problems );
	}

	/**
	 * Warnings: the attention group's items that are not problems.
	 *
	 * @since 1.7.0
	 *
	 * @return int
	 */
	public function warning_count(): int {
		return $this->bell_count() - $this->problem_count();
	}

	/**
	 * The bell's number, and the panel's: every item the panel lists.
	 *
	 * @since 1.7.0
	 *
	 * @return int
	 */
	public function bell_count(): int {
		return count( $this->status ) + $this->attention_count();
	}

	/**
	 * The bell's badge state.
	 *
	 * @since 1.7.0
	 *
	 * @return string One of the BELL_* constants.
	 */
	public function bell_state(): string {
		if ( $this->problem_count() > 0 ) {
			return self::BELL_PROBLEM;
		}

		return $this->warning_count() > 0 ? self::BELL_WARNING : self::BELL_NONE;
	}
}
