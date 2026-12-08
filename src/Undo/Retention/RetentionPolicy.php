<?php
/**
 * Change-journal retention contract.
 *
 * @package Albert
 * @subpackage Undo\Retention
 * @since      1.7.0
 */

namespace Albert\Undo\Retention;

defined( 'ABSPATH' ) || exit;

/**
 * How long recorded changes stay revertable.
 *
 * Free's rule is {@see FreeRetentionPolicy}. A class implementing this
 * interface, registered through `albert/undo/register_retention_policy`,
 * extends it and never shrinks it: an item always keeps the last
 * {@see FreeRetentionPolicy::SESSIONS_PER_ITEM} sessions that changed it, and
 * a record goes only when Free's rule and the policy both let it go. So a
 * policy can keep more, by age or by count, never less, and installing one
 * never makes a change unrevertable that Free would have kept.
 *
 * @api
 * @since 1.7.0
 */
interface RetentionPolicy {

	/**
	 * Days a session stays revertable, counted from its last call; 0 for no time limit.
	 *
	 * Past this age a session keeps only its records of items it is among
	 * Free's last sessions for.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public function max_age_days(): int;

	/**
	 * Sessions kept per changed item ({@see \Albert\Undo\Thing}), newest first; 0 for no limit.
	 *
	 * Below Free's count it has no effect: Free's floor applies.
	 *
	 * Once this many newer sessions changed an item, an older session's records
	 * of that item are deleted; its records of other items stay. A session that
	 * only reverted the item does not count as newer, so a partial revert never
	 * takes the rest of the change with it.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public function sessions_per_item(): int;
}
