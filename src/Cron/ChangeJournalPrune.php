<?php
/**
 * Change-journal prune
 *
 * @package Albert
 * @subpackage Cron
 * @since      1.7.0
 */

namespace Albert\Cron;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\Undo\FailureCounter;
use Albert\Undo\Retention\FreeRetentionPolicy;
use Albert\Undo\Retention\Registrar;
use Albert\Undo\Retention\RetentionPolicy;
use Albert\Undo\Storage\Repository;

/**
 * Nightly WP-Cron job that holds the change journal to its retention policy.
 *
 * Drops each session's records of the items newer sessions changed, beyond
 * what Free and the policy keep per item. A policy with a time limit also
 * prunes sessions by age, except their records of items Free's floor keeps:
 * a pruned item keeps its row, so the entry can still say what happened, and
 * goes {@see self::DELETE_AFTER_DAYS} later.
 *
 * @since 1.7.0
 */
class ChangeJournalPrune implements Hookable {

	/**
	 * Cron hook name.
	 *
	 * @var string
	 */
	const HOOK = 'albert_prune_change_journal';

	/**
	 * Days after which an entry, already pruned by age, is deleted. Short, so
	 * "nothing older than the window is left" stays true of the rows too.
	 *
	 * @var int
	 */
	const DELETE_AFTER_DAYS = 1;

	/**
	 * Days an entry that kept nothing to revert (a call Albert could not
	 * record) stays listed when the policy has no time limit. Long enough to
	 * be seen and acted on; without it such rows would never go.
	 *
	 * @var int
	 */
	const NOTHING_KEPT_DAYS = 14;

	/**
	 * How long an entry may stay `recording` before it counts as abandoned, in seconds.
	 *
	 * @var int
	 */
	const ABANDONED_SECONDS = HOUR_IN_SECONDS;

	/**
	 * Least time between two prunes run at the end of a request.
	 *
	 * @var int
	 */
	const SOON_INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Transient that throttles {@see self::soon()}.
	 *
	 * @var string
	 */
	const SOON_LOCK = 'albert_undo_prune_lock';

	/**
	 * Old sessions one prune looks at per pass (pruning, then deleting), so a
	 * large journal never holds up a cron request. When more remain, the
	 * prune runs again shortly and goes on where it stopped.
	 *
	 * @var int
	 */
	const RUNS_PER_TICK = 500;

	/**
	 * Delay before a prune that stopped at its cap goes on.
	 *
	 * @var int
	 */
	const CONTINUE_AFTER = 5 * MINUTE_IN_SECONDS;

	/**
	 * Site transient prefix holding where a capped pass stopped, per blog.
	 *
	 * @var string
	 */
	const CURSOR = 'albert_undo_prune_cursor_';

	/**
	 * The journal store.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Wire the prune to its store and policy.
	 *
	 * @param Repository|null      $repository    The journal store.
	 * @param RetentionPolicy|null $policy        The policy; defaults to the registered one.
	 * @param int                  $runs_per_tick Old sessions per pass.
	 */
	public function __construct( ?Repository $repository = null, private ?RetentionPolicy $policy = null, private int $runs_per_tick = self::RUNS_PER_TICK ) {
		$this->repository = $repository ?? new Repository();
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_action( self::HOOK, [ $this, 'run' ] );
	}

	/**
	 * Apply the retention policy.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function run(): void {
		try {
			$policy = $this->policy ?? Registrar::current();
			$now    = time();

			$this->repository->close_abandoned( gmdate( 'Y-m-d H:i:s', $now - self::ABANDONED_SECONDS ) );
			$this->repository->drop_superseded( FreeRetentionPolicy::sessions_kept( $policy ) );
			$more = false;
			foreach ( Repository::cutoffs( $policy ) as $cutoff ) {
				$more = $this->pass( 'prune', fn( int $after ): int => $this->repository->prune_older_than( $cutoff, $after, $this->runs_per_tick ) ) || $more;
			}
			foreach ( Repository::cutoffs( $policy, self::DELETE_AFTER_DAYS ) as $cutoff ) {
				$more = $this->pass( 'delete', fn( int $after ): int => $this->repository->delete_older_than( $cutoff, $after, $this->runs_per_tick ) ) || $more;
			}
			if ( $more ) {
				wp_schedule_single_event( time() + self::CONTINUE_AFTER, self::HOOK );
			}
			if ( $policy->max_age_days() === 0 ) {
				$this->repository->delete_itemless_older_than( Repository::cutoff( self::NOTHING_KEPT_DAYS ) );
			}
		} catch ( \Throwable $e ) {
			// Counted, so retention that stopped working can be reported rather than go unseen.
			FailureCounter::record( 1 );
		}
	}

	/**
	 * One capped pass, from where the last one stopped.
	 *
	 * @param string   $step  `prune` or `delete`.
	 * @param callable $batch Runs the pass after a session id; returns where it stopped, or 0 when done.
	 *
	 * @return bool Whether sessions remain.
	 */
	private function pass( string $step, callable $batch ): bool {
		$key  = self::CURSOR . $step . '_' . $this->repository->blog_id();
		$last = (int) $batch( (int) get_site_transient( $key ) );

		if ( $last === 0 ) {
			delete_site_transient( $key );
			return false;
		}

		set_site_transient( $key, $last, DAY_IN_SECONDS );
		return true;
	}

	/**
	 * Drop what a just-recorded entry superseded: older sessions' records of
	 * the items it changed, beyond what the policy keeps per item.
	 *
	 * Right away rather than at the next prune, so the journal never holds,
	 * even for an hour, records the policy has already let go.
	 *
	 * @param int $blog_id   The blog whose journal recorded.
	 * @param int $change_id The entry.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function superseded_by( int $blog_id, int $change_id ): void {
		try {
			( new Repository( $blog_id ) )->drop_superseded_by( $change_id, FreeRetentionPolicy::sessions_kept( Registrar::current() ) );
		} catch ( \Throwable $e ) {
			// The nightly prune retries; the call it follows must not fail for it.
			FailureCounter::record( 1 );
		}
	}

	/**
	 * Also prune at the end of a request that recorded something, at most once
	 * per {@see self::SOON_INTERVAL}: WP-Cron only runs on traffic and can be
	 * switched off, and before-images are personal data that must not outlive
	 * the window because a cron never ran.
	 *
	 * @param int|null $blog_id The blog whose journal recorded; the current one by default.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function soon( ?int $blog_id = null ): void {
		$blog_id  = $blog_id ?? get_current_blog_id();
		$switched = is_multisite() && $blog_id !== get_current_blog_id() && switch_to_blog( $blog_id );

		try {
			if ( get_transient( self::SOON_LOCK ) !== false ) {
				return;
			}

			set_transient( self::SOON_LOCK, 1, self::SOON_INTERVAL );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}

		add_action( 'shutdown', [ new self( new Repository( $blog_id ) ), 'run' ], PHP_INT_MAX );
	}

	/**
	 * Schedule the nightly prune if not already scheduled.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Unschedule the nightly prune.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::HOOK );

		while ( $timestamp !== false ) {
			wp_unschedule_event( $timestamp, self::HOOK );
			$timestamp = wp_next_scheduled( self::HOOK );
		}
	}
}
