<?php
/**
 * Options for planning a revert.
 *
 * @package Albert
 * @subpackage Undo\Revert
 * @since      1.7.0
 */

namespace Albert\Undo\Revert;

defined( 'ABSPATH' ) || exit;

/**
 * How {@see Reverter::plan()} plans.
 *
 * @api
 * @since 1.7.0
 */
final class PlanOptions {

	/**
	 * Build options.
	 *
	 * @param bool $include_later Add later assistant changes on the same parts to the batch.
	 * @param bool $with_preview  Include short was/now previews.
	 * @param int  $actor_id      Who will revert; capabilities are reported for this user. 0 is the current user.
	 * @param bool $assistant     Plan for an assistant (the chat lane): screen-only things cannot be reverted.
	 */
	public function __construct(
		public bool $include_later = false,
		public bool $with_preview = true,
		public int $actor_id = 0,
		public bool $assistant = false,
	) {}
}
