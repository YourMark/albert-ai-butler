<?php
/**
 * Privacy policy text for the change history.
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\Undo\Window;

/**
 * Suggests privacy policy text for the change history.
 *
 * The history keeps before-images of users and comments with no time limit,
 * so the owner needs words for their policy, not only the export and erase tools.
 *
 * @since 1.7.0
 */
class ChangeHistoryPrivacy implements Hookable {

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', [ $this, 'add_policy_content' ] );
	}

	/**
	 * Add the suggested text to Settings > Privacy > Policy Guide, unless the
	 * site switched the history off.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) || ! Window::enabled() ) {
			return;
		}

		wp_add_privacy_policy_content( 'Albert', wp_kses_post( wpautop( self::content(), false ) ) );
	}

	/**
	 * The suggested text, as paragraphs separated by blank lines.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function content(): string {
		return implode(
			"\n\n",
			[
				__( 'When an AI assistant changes something on this site through Albert, Albert keeps a change history so the change can be reverted. For each change it stores the values before the change, and a record of what changed. These can include personal data, such as a user\'s name or email address, or a comment and its author.', 'albert-ai-butler' ),
				__( 'By default Albert keeps the last three conversations that changed each item, with no time limit. An add-on can keep more, for example every change from a number of days. WordPress\'s personal data export includes the history, and its personal data eraser removes the personal data in it. An administrator can empty the history from Site Health, and it is deleted when Albert is uninstalled.', 'albert-ai-butler' ),
			]
		);
	}
}
