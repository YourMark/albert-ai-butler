<?php
/**
 * Integration tests for the Dashboard's attention items.
 *
 * The card holds standing conditions: things that are true right now and have
 * an action that resolves them. It used to also report any ability whose last
 * run had failed, which on a real install meant red rows about one-off
 * experiments from months earlier — and, more to the point, restated what the
 * activity log directly beneath it already said. Failures are the log's job;
 * this card's job is the things the log will never mention.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin\Dashboard;

use Albert\Admin\Dashboard\Attention;
use Albert\Admin\Dashboard\Dismissed;
use Albert\Admin\Dashboard\FirstSeen;
use Albert\Admin\Dashboard\Placement;
use Albert\Admin\NotificationCenter;
use Albert\Core\AbilityReview;
use Albert\Tests\TestCase;

/**
 * Attention item tests.
 *
 * @covers \Albert\Admin\Dashboard\Attention
 */
class AttentionTest extends TestCase {

	/**
	 * Dismissing is per finding: dismissing one never hides another.
	 *
	 * @return void
	 */
	public function test_dismissing_is_scoped_to_the_finding(): void {
		$this->add_item( 'scoped-thing' );
		$this->add_item( 'some-other-finding' );

		Dismissed::dismiss( $this->item( 'some-other-finding' ) );
		$this->assertContains( 'scoped-thing', $this->item_ids() );
		$this->assertNotContains( 'some-other-finding', $this->item_ids() );

		Dismissed::restore( 'some-other-finding' );
		$this->assertContains( 'some-other-finding', $this->item_ids() );

		delete_option( Dismissed::OPTION );
		remove_all_filters( 'albert/dashboard/attention' );
	}

	/**
	 * Plain permalinks are flagged, and cannot be dismissed; any structure clears it.
	 *
	 * @return void
	 */
	public function test_plain_permalinks_are_flagged(): void {
		$original = get_option( 'permalink_structure' );

		update_option( 'permalink_structure', '' );
		$items = array_column( ( new Attention() )->items( 1 ), null, 'id' );

		$this->assertArrayHasKey( 'permalinks-plain', $items );
		$this->assertFalse( Placement::is_dismissible( $items['permalinks-plain'] ) );
		$this->assertSame( Placement::STATUS, Placement::of( $items['permalinks-plain'] ), 'Shown in the status card, nowhere else.' );

		update_option( 'permalink_structure', '/index.php/%postname%/' );
		$this->assertNotContains( 'permalinks-plain', $this->item_ids() );

		update_option( 'permalink_structure', $original );
	}

	/**
	 * Dismissing the new-abilities notice hides the notice only: the abilities
	 * stay on the review list, and another arrival brings the notice back.
	 *
	 * @return void
	 */
	public function test_dismissing_abilities_to_review_keeps_them_on_the_list(): void {
		update_option( AbilityReview::OPTION, [ 'albert/view-site-health' => 1000 ] );

		$items = array_column( ( new Attention() )->items( 1 ), null, 'id' );
		$item  = $items['abilities-to-review'] ?? null;

		$this->assertIsArray( $item );
		$this->assertTrue( Placement::is_dismissible( $item ) );
		$this->assertStringContainsString( 'review=new', $item['action']['url'] );
		$this->assertSame( 1000, $item['date'], 'Dated from the oldest arrival.' );

		Dismissed::dismiss( $item );

		$this->assertNotContains( 'abilities-to-review', $this->item_ids() );
		$this->assertTrue( AbilityReview::is_pending( 'albert/view-site-health' ), 'Still on the review list.' );

		update_option(
			AbilityReview::OPTION,
			[
				'albert/view-site-health' => 1000,
				'albert/get-skill'        => 2000,
			]
		);
		$this->assertContains( 'abilities-to-review', $this->item_ids(), 'Another arrival brings it back.' );

		delete_option( Dismissed::OPTION );
		delete_option( AbilityReview::OPTION );
		delete_option( AbilityReview::LATEST_OPTION );
	}

	/**
	 * Reviewing the newest arrival keeps a dismissed notice dismissed while
	 * older ones still wait: nothing new arrived.
	 *
	 * @return void
	 */
	public function test_reviewing_the_newest_keeps_the_notice_dismissed(): void {
		update_option(
			AbilityReview::OPTION,
			[
				'albert/view-site-health' => 1000,
				'albert/get-skill'        => 2000,
			]
		);

		$items = array_column( ( new Attention() )->items( 1 ), null, 'id' );
		Dismissed::dismiss( $items['abilities-to-review'] );

		AbilityReview::mark_reviewed( [ 'albert/get-skill' ] );

		$this->assertTrue( AbilityReview::is_pending( 'albert/view-site-health' ) );
		$this->assertNotContains( 'abilities-to-review', $this->item_ids() );

		delete_option( Dismissed::OPTION );
		delete_option( AbilityReview::OPTION );
		delete_option( AbilityReview::LATEST_OPTION );
	}

	/**
	 * A refused endpoint override is a dismissible warning that names the
	 * value and the reason, under the id it has had since 1.4.0. It comes back
	 * after dismissing when the filter returns another unusable address.
	 *
	 * @return void
	 */
	public function test_refused_endpoint_override_is_a_dismissible_warning(): void {
		$this->setExpectedIncorrectUsage( 'albert/mcp/external_url' );
		$address  = 'http://10.0.0.5';
		$override = static function () use ( &$address ): string {
			return $address;
		};
		add_filter( 'albert/mcp/external_url', $override );

		$items = array_column( ( new Attention() )->items( 1 ), null, 'id' );

		$this->assertArrayHasKey( 'endpoint-override-invalid', $items );
		$item = $items['endpoint-override-invalid'];
		$this->assertSame( 'warning', $item['tone'] );
		$this->assertTrue( Placement::is_dismissible( $item ) );
		$this->assertStringContainsString( 'page=albert-connections', $item['action']['url'] );
		$this->assertStringContainsString( 'http://10.0.0.5', $item['detail'] );
		$this->assertStringContainsString( 'private or local network address', $item['detail'] );

		Dismissed::dismiss( $item );
		$this->assertNotContains( 'endpoint-override-invalid', $this->item_ids() );

		$address = 'http://192.168.0.5';
		$this->assertContains( 'endpoint-override-invalid', $this->item_ids(), 'Another unusable address brings it back.' );

		remove_filter( 'albert/mcp/external_url', $override );
		delete_option( Dismissed::OPTION );
	}

	/**
	 * Add-ons can contribute, and the filter runs before dismissals are applied,
	 * so their warnings can be dismissed too.
	 *
	 * @return void
	 */
	public function test_addons_can_contribute_items(): void {
		$this->add_item( 'addon-thing' );

		$this->assertContains( 'addon-thing', $this->item_ids() );

		Dismissed::dismiss( $this->item( 'addon-thing' ) );
		$this->assertNotContains( 'addon-thing', $this->item_ids() );

		delete_option( Dismissed::OPTION );
		remove_all_filters( 'albert/dashboard/attention' );
	}

	/**
	 * Every item is dated: an add-on item without a date gets the time Albert first saw it, kept while it stays.
	 *
	 * @return void
	 */
	public function test_every_item_is_dated_when_first_seen(): void {
		$this->add_item( 'addon-thing' );

		$first = $this->dated( 'addon-thing' );
		$this->assertGreaterThan( 0, $first );

		update_option( FirstSeen::OPTION, [ 'addon-thing' => $first - HOUR_IN_SECONDS ], false );
		$this->assertSame( $first - HOUR_IN_SECONDS, $this->dated( 'addon-thing' ), 'Kept across loads.' );

		remove_all_filters( 'albert/dashboard/attention' );
		( new Attention() )->items();
		$this->assertArrayNotHasKey( 'addon-thing', FirstSeen::all(), 'Forgotten once gone.' );
		delete_option( FirstSeen::OPTION );
	}

	/**
	 * The date Attention gives one item.
	 *
	 * @param string $id Item id.
	 *
	 * @return int
	 */
	private function dated( string $id ): int {
		foreach ( ( new Attention() )->items() as $item ) {
			if ( $item['id'] === $id ) {
				return (int) $item['date'];
			}
		}

		return 0;
	}

	/**
	 * A dismissal has no time limit: only a change of state brings the item back.
	 *
	 * @return void
	 */
	public function test_a_dismissal_does_not_lapse(): void {
		$this->add_item( 'lasting-thing' );

		Dismissed::dismiss( $this->item( 'lasting-thing' ) );

		$this->assertSame( [ 'lasting-thing' ], array_keys( Dismissed::all() ), 'Only a fingerprint is stored, no time.' );
		$this->assertNotContains( 'lasting-thing', $this->item_ids() );

		delete_option( Dismissed::OPTION );
		remove_all_filters( 'albert/dashboard/attention' );
	}

	/**
	 * Problems first; an item with info, another or no tone is listed as a warning, as 1.6.0 listed it.
	 *
	 * @return void
	 */
	public function test_other_tones_are_listed_as_warnings(): void {
		add_filter(
			'albert/dashboard/attention',
			static function ( array $items ): array {
				$items[] = [
					'id'    => 'a-warning',
					'tone'  => 'warning',
					'title' => 'Something to decide',
				];
				$items[] = [
					'id'    => 'mystery-tone',
					'tone'  => 'bananas',
					'title' => 'Tone nobody declared',
				];
				$items[] = [
					'id'    => 'plain-info',
					'tone'  => 'info',
					'title' => 'Ordinary information',
				];
				$items[] = [
					'id'    => 'no-tone',
					'title' => 'An item from before tones were required',
				];
				$items[] = [
					'id'    => 'a-problem',
					'tone'  => 'danger',
					'title' => 'Something broken',
				];

				return $items;
			}
		);

		$ids = $this->item_ids();

		$this->assertSame( [ 'a-problem', 'a-warning', 'mystery-tone', 'plain-info', 'no-tone' ], array_values( array_intersect( $ids, [ 'a-problem', 'a-warning', 'mystery-tone', 'plain-info', 'no-tone' ] ) ), 'Problems first, the rest in arrival order.' );

		remove_all_filters( 'albert/dashboard/attention' );
	}

	/**
	 * The 1.6.0 dismissal API still works, deprecated, through the site-wide store.
	 *
	 * @return void
	 */
	public function test_the_deprecated_dismissal_api_still_works(): void {
		$this->setExpectedDeprecated( Attention::class . '::is_dismissible' );
		$this->setExpectedDeprecated( Attention::class . '::dismiss' );

		$this->add_item( 'old-api-thing' );

		$this->assertSame( NotificationCenter::DISMISS_ACTION, Attention::DISMISS_ACTION );
		$this->assertSame( 'albert_dismissed_attention', Attention::DISMISSED_META );
		$this->assertTrue( Attention::is_dismissible( $this->item( 'old-api-thing' ) ) );

		Attention::dismiss( 'old-api-thing', 1 );
		$this->assertNotContains( 'old-api-thing', $this->item_ids() );
		$this->assertArrayHasKey( 'old-api-thing', Dismissed::all() );

		delete_option( Dismissed::OPTION );
		remove_all_filters( 'albert/dashboard/attention' );
	}

	/**
	 * A dismissal carried over from 1.6.0 hides its item until the state
	 * changes; one that has lapsed since does not.
	 *
	 * @return void
	 */
	public function test_a_dismissal_from_before_the_upgrade_still_holds(): void {
		update_option(
			Dismissed::LEGACY_OPTION,
			[
				'legacy-thing' => time() - DAY_IN_SECONDS,
				'lapsed-thing' => time() - 91 * DAY_IN_SECONDS,
			]
		);
		$this->add_item( 'legacy-thing' );
		$this->add_item( 'lapsed-thing' );

		$ids = $this->item_ids();

		$this->assertNotContains( 'legacy-thing', $ids );
		$this->assertContains( 'lapsed-thing', $ids );
		$this->assertSame( Dismissed::fingerprint( $this->item( 'legacy-thing' ) ), Dismissed::all()['legacy-thing'] ?? null );
		$this->assertFalse( get_option( Dismissed::LEGACY_OPTION ), 'Nothing left to adopt.' );

		delete_option( Dismissed::OPTION );
		remove_all_filters( 'albert/dashboard/attention' );
	}

	/**
	 * Register one add-on warning that may be dismissed.
	 *
	 * @param string $id Item id.
	 *
	 * @return void
	 */
	private function add_item( string $id ): void {
		add_filter(
			'albert/dashboard/attention',
			fn( array $items ): array => array_merge( $items, [ $this->item( $id ) ] )
		);
	}

	/**
	 * An add-on warning that may be dismissed.
	 *
	 * @param string $id Item id.
	 *
	 * @return array<string, mixed>
	 */
	private function item( string $id ): array {
		return [
			'id'          => $id,
			'tone'        => 'warning',
			'title'       => 'Something to decide',
			'dismissible' => true,
		];
	}

	/**
	 * The ids currently on the card for user 1.
	 *
	 * @return array<int, string>
	 */
	private function item_ids(): array {
		return array_column( ( new Attention() )->items( 1 ), 'id' );
	}
}
