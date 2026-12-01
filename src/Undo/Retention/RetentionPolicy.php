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
 * Free's rule is {@see FreeRetentionPolicy}. Replacing it means registering a
 * class implementing this interface through
 * `albert/undo/register_retention_policy`; the registered policy is the whole
 * rule, nothing of Free's is applied on top.
 *
 * @since 1.7.0
 */
interface RetentionPolicy {

	/**
	 * Days a session stays revertable, counted from its last call; 0 for no time limit.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public function max_age_days(): int;

	/**
	 * Sessions kept per changed item ({@see \Albert\Undo\Thing}), newest first; 0 for no limit.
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
