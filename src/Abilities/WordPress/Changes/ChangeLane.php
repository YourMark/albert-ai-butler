<?php
/**
 * What an assistant may see and revert of the change history.
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Changes
 * @since      1.7.0
 */

namespace Albert\Abilities\WordPress\Changes;

defined( 'ABSPATH' ) || exit;

use Albert\OAuth\Server\ConnectionContext;
use Albert\Undo\Api;
use Albert\Undo\ChangeQuery;
use Albert\Undo\Storage\Repository;
use Albert\Undo\WindowContext;
use WP_Error;

/**
 * The chat lane: an assistant sees and reverts only the changes made through
 * its own connection, as the same user, while the journal keeps them. Content
 * only; settings, accounts and anything safe mode held stay with the owner.
 *
 * @since 1.7.0
 */
final class ChangeLane {

	/**
	 * The current connection's changes, its current session first.
	 *
	 * @param int $limit Most changes.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error Entry rows, newest first within each group.
	 * @since 1.7.0
	 */
	public static function own_changes( int $limit ) {
		$connection = self::connection();
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$repository = new Repository();
		$rows       = [];

		if ( $connection['session_id'] !== '' ) {
			$session = ( new ChangeQuery() )->where_client( $connection['client_id'] )->where_user( $connection['user_id'] )->where_session( $connection['session_id'] )->page( 1, $limit );
			$rows    = $repository->find( $session )['rows'];
		}

		$all  = ( new ChangeQuery() )->where_client( $connection['client_id'] )->where_user( $connection['user_id'] )->page( 1, $limit );
		$seen = array_column( $rows, 'id' );
		foreach ( $repository->find( $all )['rows'] as $row ) {
			if ( count( $rows ) >= $limit ) {
				break;
			}
			if ( ! in_array( $row['id'], $seen, true ) ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * A change, when it is this connection's own and may be reverted from chat.
	 *
	 * @param int $change_id The change.
	 *
	 * @return array<string, mixed>|WP_Error The entry.
	 * @since 1.7.0
	 */
	public static function own_change( int $change_id ) {
		$connection = self::connection();
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		$entry = ( new Repository() )->entry( $change_id );
		if ( $entry === null || (string) $entry['client_id'] !== $connection['client_id'] || (int) $entry['user_id'] !== $connection['user_id'] ) {
			return new WP_Error(
				'albert_changes_not_yours',
				__( 'You can only revert changes made through this connection. Use albert/find-changes to list them.', 'albert-ai-butler' ),
				[ 'status' => 404 ]
			);
		}

		if ( $entry['source'] === WindowContext::SOURCE_APPROVAL ) {
			return new WP_Error(
				'albert_changes_screen_only',
				sprintf(
					/* translators: %s: link to the Changes screen. */
					__( 'The site owner approved this change, so only they can revert it: %s', 'albert-ai-butler' ),
					self::screen_link( $change_id )
				),
				[ 'status' => 403 ]
			);
		}

		return $entry;
	}

	/**
	 * A plan as an assistant is shown it: a change that is not this
	 * connection's own is only an id and a time, never who made it or why.
	 *
	 * @param array<string, mixed> $plan {@see \Albert\Undo\Revert\RevertPlan::to_array()}.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public static function scoped( array $plan ): array {
		$connection = Api::connection();

		foreach ( [ 'changes', 'later' ] as $list ) {
			$plan[ $list ] = array_map(
				static fn( array $change ): array => $connection !== null
					&& ( $change['actor']['connection']['client_id'] ?? null ) === $connection['client_id']
					&& (int) ( $change['actor']['authorised_by']['id'] ?? 0 ) === $connection['user_id']
					? $change
					: [
						'id' => (int) $change['id'],
						'at' => $change['at'] ?? null,
					],
				(array) ( $plan[ $list ] ?? [] )
			);
		}

		return $plan;
	}

	/**
	 * Where the owner reverts a change.
	 *
	 * @param int $change_id The change.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function screen_link( int $change_id ): string {
		return admin_url( 'admin.php?page=albert-changes&change=' . $change_id );
	}

	/**
	 * The current connection, or why there is none.
	 *
	 * @return array{client_id: string, client_name: string, session_id: string, user_id: int}|WP_Error
	 */
	private static function connection() {
		$connection = Api::connection();
		if ( $connection === null || ConnectionContext::client_id() === null ) {
			return new WP_Error(
				'albert_changes_no_connection',
				__( 'Changes are listed per assistant connection, and this call has none.', 'albert-ai-butler' ),
				[ 'status' => 400 ]
			);
		}

		return $connection;
	}
}
