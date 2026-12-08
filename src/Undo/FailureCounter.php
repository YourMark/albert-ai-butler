<?php
/**
 * Counts the journal's own failures.
 *
 * @package Albert
 * @subpackage Undo
 * @since      1.7.0
 */

namespace Albert\Undo;

defined( 'ABSPATH' ) || exit;

use Albert\Undo\Storage\Repository;

/**
 * How often a call could not be recorded at all, for the Dashboard to report.
 *
 * The journal swallows its own errors to keep the call alive, which would make
 * "nothing was recorded" look exactly like "nothing changed". A call that left
 * a row says so on its row; this counts the calls that left none, in the
 * window the Dashboard names. Housekeeping failures (prune, put-back) are not
 * unrecorded changes and are not counted. Written only once the window has
 * closed, so the write is never recorded as part of a call.
 *
 * @since 1.7.0
 */
final class FailureCounter {

	/**
	 * Option holding `{ count, last_at }`.
	 *
	 * @var string
	 */
	public const OPTION = 'albert_undo_failures';

	/**
	 * Count one call that could not be recorded. The count starts again when
	 * the last failure is older than {@see History::not_recorded_days()}.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function record(): void {
		try {
			$current = self::get();
			$recent  = $current['last_at'] !== null && $current['last_at'] >= Repository::cutoff( History::not_recorded_days() );

			update_option(
				self::OPTION,
				[
					'count'   => ( $recent ? $current['count'] : 0 ) + 1,
					'last_at' => gmdate( 'Y-m-d H:i:s' ),
				],
				false
			);
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * The count so far and when the last failure happened (UTC).
	 *
	 * @return array{count: int, last_at: string|null}
	 * @since 1.7.0
	 */
	public static function get(): array {
		$value = get_option( self::OPTION, [] );

		return [
			'count'   => is_array( $value ) ? (int) ( $value['count'] ?? 0 ) : 0,
			'last_at' => is_array( $value ) && is_string( $value['last_at'] ?? null ) ? $value['last_at'] : null,
		];
	}
}
