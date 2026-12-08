<?php
/**
 * A handler that can put its own entities back.
 *
 * @package Albert
 * @subpackage Undo\Handlers
 * @since      1.7.0
 */

namespace Albert\Undo\Handlers;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Optional for a {@see Handler}: reverting its entities. Without it, a change
 * to one of the handler's entities is listed and cannot be reverted.
 *
 * @since 1.7.0
 */
interface Reverts {

	/**
	 * Whether a user may revert one of this handler's entities, as the user
	 * could change it directly.
	 *
	 * @param string $key     The handler's own key.
	 * @param int    $user_id The user.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function can_revert( string $key, int $user_id ): bool;

	/**
	 * Put an entity back to a recorded state, through the plugin's own API.
	 *
	 * Called only when the entity's live state still hashes to
	 * `$expected_after_hashes`, so a person's later edit is never overwritten.
	 *
	 * @param string                $key                   The handler's own key.
	 * @param array<string, mixed>  $before                The state to put back, as {@see Handler::read()} returned it.
	 * @param array<string, string> $expected_after_hashes Field hashes the live state had when the revert was planned.
	 *
	 * @return bool|WP_Error
	 * @since 1.7.0
	 */
	public function restore( string $key, array $before, array $expected_after_hashes ): bool|WP_Error;
}
