<?php
/**
 * Albert Free's retention rule.
 *
 * @package Albert
 * @subpackage Undo\Retention
 * @since      1.7.0
 */

namespace Albert\Undo\Retention;

defined( 'ABSPATH' ) || exit;

/**
 * The last three sessions that changed each item, with no time or size limit.
 *
 * A fourth, newer session changing an item drops the oldest one's records of
 * it, so the journal grows with the site, not with how busy the assistants
 * are. Three, not one: "rewrite the intro, fix the headings, no, the intro was
 * better" still reaches the first chat.
 * Constants with no hook around them, by design: Free never stores more than
 * it lets the owner revert, so there is nothing kept here that a setting
 * elsewhere would unlock (WordPress.org guideline 5).
 *
 * @since 1.7.0
 */
final class FreeRetentionPolicy implements RetentionPolicy {

	/**
	 * Sessions kept per item.
	 *
	 * @var int
	 */
	public const SESSIONS_PER_ITEM = 3;

	/**
	 * {@inheritDoc}
	 */
	public function max_age_days(): int {
		return 0;
	}

	/**
	 * {@inheritDoc}
	 */
	public function sessions_per_item(): int {
		return self::SESSIONS_PER_ITEM;
	}

	/**
	 * Sessions per item after which records go whatever their age: a
	 * registered policy keeps more, never fewer than Free.
	 *
	 * @param RetentionPolicy $policy The policy in force.
	 *
	 * @return int 0 for no count limit; age then decides past Free's floor.
	 * @since 1.7.0
	 */
	public static function sessions_kept( RetentionPolicy $policy ): int {
		$count = $policy->sessions_per_item();

		return $count <= 0 ? 0 : max( self::SESSIONS_PER_ITEM, $count );
	}
}
