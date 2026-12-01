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
 * The last session that changed each item, with no time or size limit.
 *
 * A newer session changing an item drops the older one's records of it, so
 * the journal grows with the site, not with how busy the assistants are.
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
	public const SESSIONS_PER_ITEM = 1;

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
}
