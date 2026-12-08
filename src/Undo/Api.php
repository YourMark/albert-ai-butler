<?php
/**
 * What add-ons may use of the change journal.
 *
 * @package Albert
 * @subpackage Undo
 * @since      1.7.0
 */

namespace Albert\Undo;

defined( 'ABSPATH' ) || exit;

use Albert\OAuth\Server\ConnectionContext;

/**
 * The change journal's public surface for add-ons.
 *
 * Detect support with `class_exists( \Albert\Undo\Api::class ) && \Albert\Undo\Api::VERSION >= 1`.
 * The classes marked `@api` (this one, {@see ChangeQuery}, {@see History},
 * {@see Revert\Reverter}, the retention {@see Retention\Registrar} and
 * {@see Retention\RetentionPolicy}) are the only ones an add-on may use; everything else under `Albert\Undo` is internal.
 *
 * @api
 * @since 1.7.0
 */
final class Api {

	/**
	 * Bumped only on a breaking change to the classes and hooks above.
	 *
	 * @var int
	 */
	public const VERSION = 1;

	/**
	 * The assistant connection the current request runs through, or null
	 * when there is none (wp-admin, WP-CLI, cron).
	 *
	 * @return array{client_id: string, client_name: string, session_id: string, user_id: int}|null
	 * @since 1.7.0
	 */
	public static function connection(): ?array {
		$client_id = ConnectionContext::client_id();
		if ( $client_id === null ) {
			return null;
		}

		$session = isset( $_SERVER['HTTP_MCP_SESSION_ID'] ) ? substr( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_MCP_SESSION_ID'] ) ), 0, 191 ) : '';

		return [
			'client_id'   => $client_id,
			'client_name' => (string) ConnectionContext::client_name(),
			'session_id'  => $session,
			'user_id'     => get_current_user_id(),
		];
	}
}
