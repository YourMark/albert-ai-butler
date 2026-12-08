<?php
/**
 * Integration tests for the change-journal retention prune.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Cron;

use Albert\Cron\ChangeJournalPrune;
use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\Tests\TestCase;
use Albert\Undo\Entity;
use Albert\Undo\FailureCounter;
use Albert\Undo\Retention\FreeRetentionPolicy;
use Albert\Undo\Retention\Registrar;
use Albert\Undo\Retention\RetentionPolicy;
use Albert\Undo\Storage\Repository;
use Albert\Undo\WindowContext;

/**
 * Retention tests.
 *
 * @covers \Albert\Cron\ChangeJournalPrune
 * @covers \Albert\Undo\Storage\Repository
 * @covers \Albert\Undo\Retention\Registrar
 */
class ChangeJournalPruneTest extends TestCase {

	/**
	 * Journal storage.
	 *
	 * @var Repository
	 */
	private Repository $journal;

	/**
	 * Fresh tables.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();

		global $wpdb;
		foreach ( [ Tables::changes(), Tables::change_items() ] as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Test reset.
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
		}

		$this->journal = new Repository();
	}

	/**
	 * Free keeps the last three sessions per item, with no time limit.
	 *
	 * @return void
	 */
	public function test_free_rule(): void {
		$policy = Registrar::current();

		$this->assertInstanceOf( FreeRetentionPolicy::class, $policy );
		$this->assertSame( 0, $policy->max_age_days() );
		$this->assertSame( 3, $policy->sessions_per_item() );
		$this->assertSame( 3, FreeRetentionPolicy::sessions_kept( $policy ) );
		$this->assertSame( [], Repository::cutoffs( $policy ) );
	}

	/**
	 * A policy's count only ever raises Free's: fewer than three, or none, is not less.
	 *
	 * @return void
	 */
	public function test_a_policy_count_never_goes_below_free(): void {
		$this->assertSame( 3, FreeRetentionPolicy::sessions_kept( $this->policy( 30, 1 ) ) );
		$this->assertSame( 10, FreeRetentionPolicy::sessions_kept( $this->policy( 0, 10 ) ) );
		$this->assertSame( 0, FreeRetentionPolicy::sessions_kept( $this->policy( 30, 0 ) ), 'No count limit: age decides, past the floor.' );
	}

	/**
	 * Only a registered policy class changes the rule.
	 *
	 * @return void
	 */
	public function test_a_registered_policy_is_used(): void {
		$policy = $this->policy( 90, 0 );

		$this->assertSame( $policy, $this->with_policy( $policy, static fn() => Registrar::current() ) );
	}

	/**
	 * A third newer session changing an item drops the oldest session's
	 * records of that item as the entry closes, and only of that item.
	 *
	 * @return void
	 */
	public function test_a_fourth_session_drops_the_oldest_one_for_that_item(): void {
		$older      = $this->record( 'client-a', Entity::post( 42 ), Entity::meta( 'post', 42, 'subtitle' ), Entity::option( 'blogname' ) );
		$older_more = $this->record( 'client-a', Entity::post( 42 ) );
		foreach ( [ 'client-b', 'client-c' ] as $client ) {
			ChangeJournalPrune::superseded_by( get_current_blog_id(), $this->record( $client, Entity::post( 42 ) ) );
		}

		$this->assertCount( 3, $this->stored( $older ), 'Two newer sessions keep it: Free keeps three.' );

		$newer = $this->record( 'client-d', Entity::post( 42 ) );
		ChangeJournalPrune::superseded_by( get_current_blog_id(), $newer );

		$this->assertSame( [ 'option' ], array_column( $this->journal->items( $older ), 'entity_type' ), 'The post and its meta are gone; the option stays.' );
		$this->assertNull( $this->journal->items( $older )[0]['pruned'] );
		$this->assertNull( $this->journal->entry( $older_more ), 'An entry left with nothing is deleted.' );
		$this->assertNotNull( $this->journal->entry( $older ) );
		$this->assertSame( [ null ], $this->stored( $newer ) );
	}

	/**
	 * Later calls in the same session keep the whole session's records of the
	 * item, so "revert this and later changes" still has its chain.
	 *
	 * @return void
	 */
	public function test_the_same_session_keeps_every_change_to_an_item(): void {
		$first  = $this->record( 'client-a', Entity::post( 42 ) );
		$second = $this->record( 'client-a', Entity::post( 42 ) );

		ChangeJournalPrune::superseded_by( get_current_blog_id(), $second );
		( new ChangeJournalPrune( $this->journal, new FreeRetentionPolicy() ) )->run();

		$this->assertSame( [ null ], $this->stored( $first ) );
		$this->assertSame( [ null ], $this->stored( $second ) );
	}

	/**
	 * With no time limit, a session nothing replaced stays revertable however old.
	 *
	 * @return void
	 */
	public function test_free_has_no_time_limit(): void {
		$old = $this->record( 'client-a', Entity::option( 'a' ) );
		$this->age( $old, 400 * DAY_IN_SECONDS );

		( new ChangeJournalPrune( $this->journal, new FreeRetentionPolicy() ) )->run();

		$this->assertNull( $this->item( $old )['pruned'] );
		$this->assertNotNull( $this->item( $old )['before'] );
	}

	/**
	 * A session that only reverted an item does not replace the session it
	 * reverted, so reverting one part leaves the rest revertable.
	 *
	 * @return void
	 */
	public function test_a_revert_does_not_replace_the_session_it_reverts(): void {
		$change = $this->record( 'client-a', Entity::post( 42 ), Entity::meta( 'post', 42, 'subtitle' ) );
		$revert = $this->record( 'client-b', Entity::post( 42 ) );
		$this->as_revert( $revert );

		ChangeJournalPrune::superseded_by( get_current_blog_id(), $revert );
		( new ChangeJournalPrune( $this->journal, new FreeRetentionPolicy() ) )->run();

		$this->assertSame( [ null, null ], $this->stored( $change ) );
		$this->assertSame( [ null ], $this->stored( $revert ) );

		foreach ( [ 'client-c', 'client-d', 'client-e' ] as $client ) {
			ChangeJournalPrune::superseded_by( get_current_blog_id(), $this->record( $client, Entity::post( 42 ) ) );
		}

		$this->assertNull( $this->journal->entry( $change ), 'Three newer assistant sessions replace both.' );
		$this->assertNull( $this->journal->entry( $revert ) );
	}

	/**
	 * The nightly prune catches up on what the write-time drop missed, in batches.
	 *
	 * @return void
	 */
	public function test_the_prune_drops_superseded_records_in_batches(): void {
		$entities = array_map( static fn( int $i ): Entity => Entity::option( 'opt_' . $i ), range( 1, 205 ) );
		$older    = $this->record( 'client-a', ...$entities );
		$kept     = $this->record( 'client-a2', Entity::option( 'untouched' ) );
		$this->record( 'client-b', ...$entities );
		$this->record( 'client-c', ...$entities );
		$newer = $this->record( 'client-d', ...$entities );

		( new ChangeJournalPrune( $this->journal, new FreeRetentionPolicy() ) )->run();

		$this->assertNull( $this->journal->entry( $older ) );
		$this->assertCount( 205, $this->stored( $newer ) );
		$this->assertSame( [ null ], $this->stored( $kept ) );
	}

	/**
	 * Before the drop has run, a superseded item already reads as gone.
	 *
	 * @return void
	 */
	public function test_the_rule_holds_without_the_prune(): void {
		$older = $this->record( 'client-a', Entity::post( 42 ), Entity::option( 'a' ) );
		$this->supersede( Entity::post( 42 ) );

		$items = $this->journal->items( $older );

		$this->assertSame( Repository::SUPERSEDED, $items[0]['pruned'] );
		$this->assertNull( $items[0]['before'] );
		$this->assertNull( $items[1]['pruned'], 'Its other item is untouched.' );
	}

	/**
	 * A registered policy keeps more than Free: with no per-item limit, an
	 * older session stays until the policy's own window ends.
	 *
	 * @return void
	 */
	public function test_a_registered_policy_keeps_what_free_would_drop(): void {
		$policy = $this->policy( 30, 0 );
		$older  = $this->record( 'client-a', Entity::post( 42 ) );
		$newer  = $this->supersede( Entity::post( 42 ) );

		$this->with_policy( $policy, static fn() => ChangeJournalPrune::superseded_by( get_current_blog_id(), $newer ) );
		( new ChangeJournalPrune( $this->journal, $policy ) )->run();

		$this->assertNull( $this->with_policy( $policy, fn() => $this->item( $older )['pruned'] ) );
		$this->assertSame( [ null ], $this->stored( $older ) );

		$this->age( $older, 30 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
		( new ChangeJournalPrune( $this->journal, $policy ) )->run();

		$this->assertSame( [ 'age' ], $this->stored( $older ) );
	}

	/**
	 * A registered count of ten keeps ten sessions per item.
	 *
	 * @return void
	 */
	public function test_a_registered_count_keeps_that_many_sessions(): void {
		$policy   = $this->policy( 0, 10 );
		$sessions = [];
		foreach ( range( 1, 12 ) as $n ) {
			$sessions[] = $this->record( 'client-' . $n, Entity::post( 42 ) );
		}

		$this->assertSame( Repository::SUPERSEDED, $this->with_policy( $policy, fn() => $this->item( $sessions[1] )['pruned'] ) );
		$this->assertNull( $this->with_policy( $policy, fn() => $this->item( $sessions[2] )['pruned'] ) );

		( new ChangeJournalPrune( $this->journal, $policy ) )->run();

		$this->assertNull( $this->journal->entry( $sessions[0] ) );
		$this->assertNull( $this->journal->entry( $sessions[1] ) );
		foreach ( array_slice( $sessions, 2 ) as $session ) {
			$this->assertSame( [ null ], $this->stored( $session ) );
		}
	}

	/**
	 * A policy that keeps fewer sessions than Free still keeps Free's three.
	 *
	 * @return void
	 */
	public function test_a_smaller_registered_count_keeps_free_three(): void {
		$policy   = $this->policy( 0, 1 );
		$sessions = [];
		foreach ( [ 'client-a', 'client-b', 'client-c' ] as $client ) {
			$sessions[] = $this->record( $client, Entity::post( 42 ) );
		}

		$newest = $sessions[2];
		$this->with_policy( $policy, static fn() => ChangeJournalPrune::superseded_by( get_current_blog_id(), $newest ) );
		( new ChangeJournalPrune( $this->journal, $policy ) )->run();

		foreach ( $sessions as $session ) {
			$this->assertSame( [ null ], $this->stored( $session ) );
			$this->assertNull( $this->with_policy( $policy, fn() => $this->item( $session )['pruned'] ) );
		}
	}

	/**
	 * A time limit never takes an item's last three sessions: a quiet item
	 * stays revertable under a 30-day policy as it would under Free.
	 *
	 * @return void
	 */
	public function test_a_time_limit_never_takes_free_floor(): void {
		$policy   = $this->policy( 30, 0 );
		$sessions = [];
		foreach ( [ 'client-a', 'client-b', 'client-c' ] as $client ) {
			$sessions[] = $this->record( $client, Entity::post( 42 ) );
		}
		foreach ( $sessions as $session ) {
			$this->age( $session, 400 * DAY_IN_SECONDS );
		}

		( new ChangeJournalPrune( $this->journal, $policy ) )->run();

		foreach ( $sessions as $session ) {
			$this->assertNotNull( $this->journal->entry( $session ) );
			$this->assertSame( [ null ], $this->stored( $session ) );
			$this->assertNotNull( $this->with_policy( $policy, fn() => $this->item( $session )['before'] ) );
		}
	}

	/**
	 * Under a policy with a time limit a session is pruned by age, counted
	 * from its last call, for the items it is no longer among Free's last
	 * three sessions of.
	 *
	 * @return void
	 */
	public function test_a_session_is_pruned_by_age_past_free_floor(): void {
		$policy = $this->policy( 14, 0 );
		$first  = $this->record( 'client-a', Entity::post( 42 ) );
		$last   = $this->record( 'client-a', Entity::option( 'b' ) );
		$this->supersede( Entity::post( 42 ) );
		$this->age( $first, 15 * DAY_IN_SECONDS );

		( new ChangeJournalPrune( $this->journal, $policy ) )->run();

		$this->assertSame( [ null ], $this->stored( $first ), 'Its session had a call within the window.' );

		$this->age( $last, 15 * DAY_IN_SECONDS );
		( new ChangeJournalPrune( $this->journal, $policy ) )->run();

		$this->assertSame( [ 'age' ], $this->stored( $first ) );
		$this->assertSame( [ null ], $this->stored( $last ), 'Nothing newer changed the option: Free keeps it.' );
		$this->assertSame( 'age', $this->with_policy( $policy, fn() => $this->item( $first )['pruned'] ) );
		$this->assertNull( $this->with_policy( $policy, fn() => $this->item( $last )['pruned'] ) );
	}

	/**
	 * On read, an age-expired session stays visible while fewer than three
	 * newer sessions changed the item, and reads as pruned once three have.
	 *
	 * @return void
	 */
	public function test_on_read_age_takes_only_what_free_floor_lets_go(): void {
		$policy = $this->policy( 30, 0 );
		$old    = $this->record( 'client-a', Entity::option( 'a' ) );
		$this->record( 'client-b', Entity::option( 'a' ) );
		$this->record( 'client-c', Entity::option( 'a' ) );
		$this->age( $old, 40 * DAY_IN_SECONDS );

		$item = $this->with_policy( $policy, fn() => $this->item( $old ) );
		$this->assertNull( $item['pruned'] );
		$this->assertNotNull( $item['before'] );

		$this->record( 'client-d', Entity::option( 'a' ) );

		$item = $this->with_policy( $policy, fn() => $this->item( $old ) );
		$this->assertSame( 'age', $item['pruned'] );
		$this->assertNull( $item['before'] );
	}

	/**
	 * A prune capped per pass handles that many old sessions, skips those
	 * with nothing left to prune, schedules itself to go on, and goes on
	 * where it stopped.
	 *
	 * @return void
	 */
	public function test_a_capped_prune_goes_on_where_it_stopped(): void {
		$policy = $this->policy( 14, 0 );
		$first  = $this->record( 'client-a', Entity::option( 'a' ) );
		$second = $this->record( 'client-b', Entity::option( 'b' ) );
		$this->supersede( Entity::option( 'a' ), Entity::option( 'b' ) );
		$this->age( $first, 14 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
		$this->age( $second, 14 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
		wp_clear_scheduled_hook( ChangeJournalPrune::HOOK );
		foreach ( [ 'prune', 'delete' ] as $step ) {
			delete_site_transient( ChangeJournalPrune::CURSOR . $step . '_' . get_current_blog_id() );
		}

		$prune = new ChangeJournalPrune( $this->journal, $policy, 1 );
		$prune->run();

		$this->assertSame( [ 'age' ], $this->stored( $first ) );
		$this->assertSame( [ null ], $this->stored( $second ) );
		$this->assertNotFalse( wp_next_scheduled( ChangeJournalPrune::HOOK ), 'More remain: it goes on soon.' );

		$this->assertSame( $second, $this->journal->prune_older_than( Repository::cutoff( 14 ), 0, 1 ), 'A session with nothing left to prune is not looked at again.' );

		$prune->run();
		$prune->run();

		$this->assertSame( [ 'age' ], $this->stored( $second ) );
		$this->assertFalse( get_site_transient( ChangeJournalPrune::CURSOR . 'prune_' . get_current_blog_id() ), 'Done: the next pass starts from the beginning.' );
	}

	/**
	 * A time limit holds at read time too, before the prune has run.
	 *
	 * @return void
	 */
	public function test_a_time_limit_holds_without_the_prune(): void {
		$old = $this->record( 'client-a', Entity::option( 'a' ) );
		$this->supersede( Entity::option( 'a' ) );
		$this->age( $old, 15 * DAY_IN_SECONDS );

		$item = $this->with_policy( $this->policy( 14, 0 ), fn() => $this->item( $old ) );

		$this->assertSame( 'age', $item['pruned'] );
		$this->assertNull( $item['before'] );
	}

	/**
	 * A call Albert could not record keeps nothing to revert, so under Free it
	 * is listed for a fixed number of days, then deleted.
	 *
	 * @return void
	 */
	public function test_an_unrecorded_call_goes_after_its_days(): void {
		$context = new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', 1, 'client-a' );
		$old     = $this->journal->not_recorded( $context );
		$recent  = $this->journal->not_recorded( $context );
		$kept    = $this->record( 'client-b', Entity::option( 'a' ) );
		$this->age( $old, ( ChangeJournalPrune::NOTHING_KEPT_DAYS + 1 ) * DAY_IN_SECONDS );
		$this->age( $recent, ( ChangeJournalPrune::NOTHING_KEPT_DAYS - 1 ) * DAY_IN_SECONDS );
		$this->age( $kept, 400 * DAY_IN_SECONDS );

		( new ChangeJournalPrune( $this->journal, new FreeRetentionPolicy() ) )->run();

		$this->assertNull( $this->journal->entry( (int) $old ) );
		$this->assertNotNull( $this->journal->entry( (int) $recent ) );
		$this->assertNotNull( $this->journal->entry( $kept ) );
	}

	/**
	 * A prune whose query fails does not stop the call, nor count as a change not recorded.
	 *
	 * @return void
	 */
	public function test_a_failing_prune_is_not_a_change_not_recorded(): void {
		delete_option( FailureCounter::OPTION );
		$break = static fn( $query ) => is_string( $query ) && str_contains( $query, 'HAVING COUNT(DISTINCT run_id)' ) ? 'SELECT broken FROM nowhere_at_all' : $query;

		add_filter( 'query', $break );
		$suppress = $GLOBALS['wpdb']->suppress_errors( true );
		try {
			( new ChangeJournalPrune( $this->journal, new FreeRetentionPolicy() ) )->run();
		} finally {
			$GLOBALS['wpdb']->suppress_errors( $suppress );
			remove_filter( 'query', $break );
		}

		$this->assertSame( 0, FailureCounter::get()['count'] );
	}

	/**
	 * The nightly event is scheduled once and fully removed on deactivation.
	 *
	 * @return void
	 */
	public function test_schedule_and_unschedule(): void {
		ChangeJournalPrune::unschedule();
		ChangeJournalPrune::schedule();
		ChangeJournalPrune::schedule();

		$this->assertNotFalse( wp_next_scheduled( ChangeJournalPrune::HOOK ) );
		$this->assertCount( 1, array_filter( _get_cron_array(), static fn( $hooks ) => isset( $hooks[ ChangeJournalPrune::HOOK ] ) ) );

		ChangeJournalPrune::unschedule();
		$this->assertFalse( wp_next_scheduled( ChangeJournalPrune::HOOK ) );
	}

	/**
	 * A request that recorded something prunes at its end, at most once an hour,
	 * so retention holds when WP-Cron never runs.
	 *
	 * @return void
	 */
	public function test_a_recording_request_prunes_at_most_hourly(): void {
		delete_transient( ChangeJournalPrune::SOON_LOCK );
		remove_all_actions( 'shutdown' );

		ChangeJournalPrune::soon();
		ChangeJournalPrune::soon();

		$this->assertSame( 1, count( $GLOBALS['wp_filter']['shutdown']->callbacks[ PHP_INT_MAX ] ?? [] ) );
		$this->assertNotFalse( get_transient( ChangeJournalPrune::SOON_LOCK ) );
	}

	/**
	 * Under a time limit, entries are deleted outright once long past the window.
	 *
	 * @return void
	 */
	public function test_entries_are_deleted_long_after_the_window(): void {
		$policy  = $this->policy( 14, 0 );
		$ancient = $this->record( 'client-a', Entity::option( 'a' ) );
		$pruned  = $this->record( 'client-b', Entity::option( 'b' ) );
		$quiet   = $this->record( 'client-c', Entity::option( 'c' ) );
		$this->supersede( Entity::option( 'a' ), Entity::option( 'b' ) );
		$this->age( $quiet, 400 * DAY_IN_SECONDS );
		$this->age( $ancient, ( 14 + ChangeJournalPrune::DELETE_AFTER_DAYS ) * DAY_IN_SECONDS + HOUR_IN_SECONDS );
		$this->age( $pruned, 14 * DAY_IN_SECONDS + HOUR_IN_SECONDS );

		( new ChangeJournalPrune( $this->journal, $policy ) )->run();

		$this->assertNull( $this->journal->entry( $ancient ) );
		$this->assertSame( [], $this->journal->items( $ancient ) );
		$this->assertNotNull( $this->journal->entry( $pruned ), 'Inside the grace day the row stays, without its image.' );
		$this->assertSame( [ 'age' ], $this->stored( $pruned ) );
		$this->assertSame( [ null ], $this->stored( $quiet ), 'Free\'s floor keeps a quiet item however old.' );
	}

	/**
	 * An entry stuck recording (the process died without shutdown) is closed.
	 *
	 * @return void
	 */
	public function test_an_abandoned_recording_is_closed(): void {
		$entry = $this->journal->create_entry( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', 1, 'client-a' ) );
		$this->age( $entry['id'], 2 * HOUR_IN_SECONDS );

		( new ChangeJournalPrune( $this->journal, new FreeRetentionPolicy() ) )->run();

		$this->assertSame( 'interrupted', $this->journal->entry( $entry['id'] )['status'] );
	}

	/**
	 * Record one call changing the given entities.
	 *
	 * @param string $client_id   Connection; distinct clients make distinct sessions.
	 * @param Entity ...$entities The entities.
	 *
	 * @return int Entry id.
	 */
	private function record( string $client_id, Entity ...$entities ): int {
		$entry = $this->journal->create_entry( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', 1, $client_id ) );
		foreach ( $entities as $entity ) {
			$this->journal->insert_item( $entry['id'], $entry['run_id'], $entity, Repository::encode( [ 'value' => str_repeat( 'x', 100 ) . $client_id ] ), 'update', [ 'value' => 'hash' ], 'hook', null );
		}
		$this->journal->finish_entry( $entry['id'], 'recorded', null, [], [], count( $entities ), null );

		return $entry['id'];
	}

	/**
	 * Three newer sessions changing the given entities, enough to supersede
	 * any older session's records of them under Free.
	 *
	 * @param Entity ...$entities The entities.
	 *
	 * @return int The last entry id.
	 */
	private function supersede( Entity ...$entities ): int {
		$last = 0;
		foreach ( [ 'client-x', 'client-y', 'client-z' ] as $client ) {
			$last = $this->record( $client, ...$entities );
		}

		return $last;
	}

	/**
	 * Each item's `pruned` column as stored, without the read-time check, so a
	 * test proves the prune itself ran.
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return array<int, string|null>
	 */
	private function stored( int $change_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Assertion read.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT pruned, before_image IS NULL AS emptied FROM %i WHERE change_id = %d ORDER BY id', Tables::change_items(), $change_id ), ARRAY_A );

		foreach ( $rows as $row ) {
			$this->assertSame( $row['pruned'] !== null, (bool) $row['emptied'], 'A pruned item has lost its before-image, and only then.' );
		}

		return array_column( $rows, 'pruned' );
	}

	/**
	 * An entry's single item.
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return array<string, mixed>
	 */
	private function item( int $change_id ): array {
		return $this->journal->items( $change_id )[0];
	}

	/**
	 * Move an entry back in time.
	 *
	 * @param int $change_id Entry id.
	 * @param int $seconds   How far.
	 *
	 * @return void
	 */
	private function age( int $change_id, int $seconds ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture.
		$wpdb->update( Tables::changes(), [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $seconds ) ], [ 'id' => $change_id ] );
	}

	/**
	 * A policy with a given rule.
	 *
	 * @param int $days     Days; 0 for no time limit.
	 * @param int $sessions Sessions per item; 0 for no limit.
	 *
	 * @return RetentionPolicy
	 */
	private function policy( int $days, int $sessions ): RetentionPolicy {
		return new class( $days, $sessions ) implements RetentionPolicy {

			/**
			 * Build.
			 *
			 * @param int $days     Days.
			 * @param int $sessions Sessions per item.
			 */
			public function __construct( private int $days, private int $sessions ) {}

			/**
			 * {@inheritDoc}
			 */
			public function max_age_days(): int {
				return $this->days;
			}

			/**
			 * {@inheritDoc}
			 */
			public function sessions_per_item(): int {
				return $this->sessions;
			}
		};
	}

	/**
	 * Mark an entry as a revert.
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return void
	 */
	private function as_revert( int $change_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture.
		$wpdb->update( Tables::changes(), [ 'source' => WindowContext::SOURCE_REVERT ], [ 'id' => $change_id ] );
	}

	/**
	 * Run a read with a policy registered.
	 *
	 * @param RetentionPolicy $policy The policy.
	 * @param callable        $read   The read.
	 *
	 * @return mixed What the read returned.
	 */
	private function with_policy( RetentionPolicy $policy, callable $read ) {
		$hook = static fn( Registrar $registrar ) => $registrar->register( $policy );

		add_action( 'albert/undo/register_retention_policy', $hook );
		try {
			return $read();
		} finally {
			remove_action( 'albert/undo/register_retention_policy', $hook );
		}
	}
}
