<?php
/**
 * Integration tests for the Dashboard's attention card and item markup.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin\Dashboard;

use Albert\Admin\Dashboard;
use Albert\Admin\Dashboard\AttentionCard;
use Albert\Admin\Dashboard\AttentionItem;
use Albert\Admin\Dashboard\NotificationSet;
use Albert\Admin\Dashboard\StatusCard;
use Albert\Admin\NotificationCenter;
use Albert\Logging\Repository as LoggingRepository;
use Albert\Tests\TestCase;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Attention card, item and status card rendering tests.
 *
 * @covers \Albert\Admin\Dashboard\AttentionCard
 * @covers \Albert\Admin\Dashboard\AttentionItem
 * @covers \Albert\Admin\Dashboard\StatusCard
 * @covers \Albert\Admin\Dashboard\NotificationSet
 */
class AttentionCardTest extends TestCase {

	/**
	 * An add-on item with only an id, a tone and a title renders the bare
	 * structure: no explanation, no date, no action, no cross.
	 *
	 * @return void
	 */
	public function test_an_item_without_optional_parts_renders(): void {
		$xpath = $this->render_card(
			[
				[
					'id'    => 'bare',
					'tone'  => 'warning',
					'title' => 'Something an add-on noticed',
				],
			]
		);

		$item = $this->only( $xpath, '//li[contains(@class, "albert-attention__item")]' );

		$this->assertStringContainsString( 'albert-attention__item--attention', $item->getAttribute( 'class' ) );
		$this->assertSame( 'Warning: Something an add-on noticed', $this->text( $xpath, './/*[@class="albert-attention__heading"]', $item ) );

		foreach ( [ './/time', './/details', './/a', './/button', './/*[@class="albert-attention__detail"]', './/*[@class="albert-attention__actions"]' ] as $absent ) {
			$this->assertSame( 0, $xpath->query( $absent, $item )->length, "$absent should be absent." );
		}
	}

	/**
	 * Every optional part renders when present: title row with the cross, the
	 * explanation, then one button and the date.
	 *
	 * @return void
	 */
	public function test_a_full_item_renders_every_part(): void {
		$now   = time();
		$xpath = $this->render_card(
			[
				[
					'id'          => 'full',
					'tone'        => 'warning',
					'tone_label'  => 'To review',
					'title'       => '5 new abilities',
					'detail'      => 'Added by an update.',
					'action'      => [
						'label'      => 'Review them',
						'url'        => 'https://example.org/review',
						'attributes' => [
							'data-thing' => 'yes',
							'onclick'    => 'alert(1)',
						],
					],
					'dismissible' => true,
					'date'        => $now - DAY_IN_SECONDS,
				],
			],
			$now
		);

		$item = $this->only( $xpath, '//li' );

		$this->assertSame( [ 'albert-attention__icon', 'albert-attention__body', 'albert-attention__dismiss' ], $this->classes( $xpath, './*', $item ), 'The cross is last, after the action.' );
		$this->assertSame( [ 'albert-attention__top', 'albert-attention__detail', 'albert-attention__actions' ], $this->classes( $xpath, './div/*', $item ) );
		$this->assertStringContainsString( 'albert-attention__item--dismissible', $item->getAttribute( 'class' ) );

		$time = $this->only( $xpath, './/time[@class="albert-attention__date"]', $item );
		$this->assertSame( '1 day ago', $this->content( $time ) );
		$this->assertSame( wp_date( DATE_W3C, $now - DAY_IN_SECONDS ), $time->getAttribute( 'datetime' ) );
		$this->assertNotSame( '', $time->getAttribute( 'title' ) );
		$this->assertStringNotContainsString( 'To review', $item->textContent, 'No small labels above titles.' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.

		$this->assertSame( 0, $xpath->query( './/details', $item )->length, 'No disclosure: the explanation is always visible.' );
		$this->assertSame( 'Added by an update.', $this->text( $xpath, './/*[@class="albert-attention__detail"]', $item ) );
		$this->assertSame( 0, $xpath->query( './/*[@class="albert-attention__actions"]/time/following-sibling::*', $item )->length, 'The date ends the row.' );

		$link = $this->only( $xpath, './/*[@class="albert-attention__actions"]/a', $item );
		$this->assertSame( 'albert-button-tertiary albert-attention__button', $link->getAttribute( 'class' ), 'A tertiary button: an action repeated per item.' );
		$this->assertSame( 'https://example.org/review', $link->getAttribute( 'href' ) );
		$this->assertSame( 'yes', $link->getAttribute( 'data-thing' ) );
		$this->assertFalse( $link->hasAttribute( 'onclick' ), 'Only data-* attributes pass.' );
		$this->assertSame( 0, $xpath->query( './/svg', $link )->length, 'No arrow.' );

		$cross = $this->only( $xpath, './button', $item );
		$this->assertSame( 'button', $cross->getAttribute( 'type' ) );
		$this->assertSame( 'full', $cross->getAttribute( 'data-albert-dismiss' ) );
		$this->assertSame( 'Dismiss: 5 new abilities', $cross->getAttribute( 'aria-label' ) );
		$this->assertSame( 'Dismiss', $cross->getAttribute( 'title' ) );

		foreach ( $xpath->query( '//svg' ) as $svg ) {
			$this->assertInstanceOf( DOMElement::class, $svg );
			$this->assertSame( 'true', $svg->getAttribute( 'aria-hidden' ), 'Icons are decorative.' );
		}
	}

	/**
	 * Add-on text is escaped, and an unsafe URL is dropped.
	 *
	 * @return void
	 */
	public function test_item_content_is_escaped(): void {
		$html = $this->html_card(
			[
				[
					'id'     => 'x"><script>',
					'tone'   => 'warning',
					'title'  => '<script>alert(1)</script>',
					'detail' => '<img src=x onerror=alert(1)>',
					'action' => [
						'label' => '<b>Go</b>',
						'url'   => 'javascript:alert(1)',
					],
				],
			]
		);

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
	}

	/**
	 * A problem has no cross unless it declares itself dismissible, as an add-on could in 1.6.0.
	 *
	 * @return void
	 */
	public function test_a_problem_has_a_cross_only_when_it_asks(): void {
		$xpath = $this->render_card(
			[
				[
					'id'    => 'urgent',
					'tone'  => 'danger',
					'title' => 'The endpoint address set in code was rejected',
				],
				[
					'id'          => 'addon-urgent',
					'tone'        => 'danger',
					'title'       => 'An add-on problem the owner may dismiss',
					'dismissible' => true,
				],
			]
		);

		$items = $xpath->query( '//li' );
		$this->assertSame( 2, $items->length );

		foreach ( $items as $item ) {
			$this->assertStringContainsString( 'albert-attention__item--urgent', $item->getAttribute( 'class' ) );
			$this->assertSame( 'Problem:', $this->text( $xpath, './/*[@class="screen-reader-text"]', $item ) );
		}

		$this->assertSame( 0, $xpath->query( './/button', $items->item( 0 ) )->length );
		$this->assertSame( 1, $xpath->query( './/button[@data-albert-dismiss="addon-urgent"]', $items->item( 1 ) )->length );
	}

	/**
	 * The card lists connection problems too, first, and counts them.
	 *
	 * @return void
	 */
	public function test_the_card_lists_connection_problems_first(): void {
		$xpath = $this->render_card( $this->mixed_items() );

		$this->assertSame( [ 'limit', 'two', 'one', 'news' ], $this->ids( $xpath, '//ul[@class="albert-attention__list"]/li' ), 'Connection problems, other problems, then warnings; info shows as a warning.' );
		$this->assertSame( '4', $this->text( $xpath, '//*[contains(@class, "albert-attention__count-number")]' ) );
		$this->assertSame( '4 items', $this->text( $xpath, '//*[contains(@class, "albert-attention__count-text")]' ) );

		$limit = $this->only( $xpath, '//li[@data-albert-item="limit"]' );
		$this->assertStringContainsString( 'albert-attention__item--urgent', $limit->getAttribute( 'class' ), 'The same item component as any problem.' );
		$this->assertSame( 'Change permalinks', $this->text( $xpath, './/a[@class="albert-button-tertiary albert-attention__button"]', $limit ) );
		$this->assertSame( 'Albert needs a permalink structure.', $this->text( $xpath, './/*[@class="albert-attention__detail"]', $limit ) );
	}

	/**
	 * The card and the panel list the same items in the same order.
	 *
	 * @return void
	 */
	public function test_the_card_and_the_panel_list_the_same_items(): void {
		$set = NotificationSet::from_items( $this->mixed_items() );
		( new \ReflectionProperty( NotificationCenter::class, 'current' ) )->setValue( null, $set );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		ob_start();
		( new NotificationCenter() )->render();
		$panel = $this->parse( (string) ob_get_clean() );
		NotificationCenter::flush();

		$card = $this->render_card( $this->mixed_items() );

		$this->assertSame(
			$this->ids( $card, '//ul[@class="albert-attention__list"]/li' ),
			$this->ids( $panel, '//ul[@class="albert-notifications__list"]/li' )
		);
		$this->assertSame(
			$this->text( $card, '//*[contains(@class, "albert-attention__count-number")]' ),
			$this->text( $panel, '//*[contains(@class, "albert-attention__count-number")]' )
		);
	}

	/**
	 * With items, the card is labelled by its heading, carries the empty state
	 * hidden, and ends after its last item.
	 *
	 * @return void
	 */
	public function test_the_card_with_items(): void {
		$xpath = $this->render_card(
			[
				[
					'id'    => 'one',
					'tone'  => 'warning',
					'title' => 'One',
				],
			]
		);

		$card    = $this->only( $xpath, '//section' );
		$heading = $this->only( $xpath, '//h2[@id="' . $card->getAttribute( 'aria-labelledby' ) . '"]' );

		$this->assertSame( 'Needs your attention', $this->content( $heading ) );
		$this->assertSame( '-1', $heading->getAttribute( 'tabindex' ) );
		$this->assertSame( '1 item', $this->text( $xpath, '//*[contains(@class, "albert-attention__count-text")]' ) );
		$this->assertTrue( $this->only( $xpath, '//*[@class="albert-attention__empty"]' )->hasAttribute( 'hidden' ) );

		$this->assertSame( 0, $xpath->query( '//footer | //*[@data-albert-notifications-toggle] | //*[@data-albert-updates-note]' )->length, 'No footer.' );
	}

	/**
	 * With nothing to show, the card says so, with no footer either.
	 *
	 * @return void
	 */
	public function test_the_empty_card(): void {
		$xpath = $this->render_card( [] );

		$card    = $this->only( $xpath, '//section' );
		$heading = $this->only( $xpath, '//h2[@id="' . $card->getAttribute( 'aria-labelledby' ) . '"]' );

		$this->assertStringContainsString( 'albert-attention--empty', $card->getAttribute( 'class' ) );
		$this->assertSame( 'Nothing needs your attention', $this->content( $heading ) );
		$this->assertSame( '-1', $heading->getAttribute( 'tabindex' ) );
		$this->assertSame( 0, $xpath->query( '//ul' )->length );
		$this->assertSame( 0, $xpath->query( '//*[contains(@class, "albert-attention__count")]' )->length );
		$this->assertSame( 0, $xpath->query( '//footer' )->length );
	}

	/**
	 * One connection error: the danger icon and its title as the heading, nothing else.
	 *
	 * @return void
	 */
	public function test_the_status_card_with_one_problem(): void {
		$xpath = $this->render_status(
			[
				[
					'id'     => 'limit',
					'tone'   => 'danger',
					'title'  => 'New assistants can\'t connect: the connection limit is reached',
					'detail' => 'This site allows 25 connected apps.',
					'action' => [
						'label' => 'Open Connections screen',
						'url'   => 'https://example.org/connections',
					],
				],
			]
		);

		$section = $this->only( $xpath, '//section' );
		$heading = $this->only( $xpath, '//h2' );

		$this->assertSame( 'Problem: New assistants can\'t connect: the connection limit is reached', $this->content( $heading ) );
		$this->assertSame( 'Problem:', $this->text( $xpath, '//h2/*[@class="screen-reader-text"]' ) );
		$this->assertSame( $heading->getAttribute( 'id' ), $section->getAttribute( 'aria-labelledby' ) );
		$this->assertSame( 'true', $this->only( $xpath, '//*[@class="albert-setupdone__icon"]/svg' )->getAttribute( 'aria-hidden' ) );
		$this->assertStringNotContainsString( 'This site allows', $section->textContent, 'No explanation: the card below has it.' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
		$this->assertSame( 0, $xpath->query( '//a | //button | //*[@role] | //*[@aria-live]' )->length, 'No controls, and nothing announced on load.' );
	}

	/**
	 * Several connection errors share one heading and nothing else.
	 *
	 * @return void
	 */
	public function test_the_status_card_with_several_problems(): void {
		$xpath = $this->render_status(
			[
				[
					'id'     => 'permalinks',
					'title'  => 'Permalinks are Plain',
					'action' => [
						'label' => 'Change permalinks',
						'url'   => 'https://example.org/permalinks',
					],
				],
				[
					'id'    => 'limit',
					'title' => 'The limit is reached',
				],
			]
		);

		$this->assertSame( 'Assistants can\'t connect', $this->text( $xpath, '//h2' ) );
		$this->assertSame( 0, $xpath->query( '//ul | //p | //a | //button' )->length );
	}

	/**
	 * Without connection errors the status card stays "connected and ready".
	 *
	 * @return void
	 */
	public function test_the_status_card_when_assistants_can_connect(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		( new \ReflectionProperty( NotificationCenter::class, 'current' ) )->setValue( null, NotificationSet::from_items( [] ) );

		$method = new \ReflectionMethod( Dashboard::class, 'render_ready_status' );
		ob_start();
		$method->invoke(
			new Dashboard( new LoggingRepository() ),
			1,
			[
				'enabled' => 3,
				'total'   => 5,
			]
		);
		$xpath = $this->parse( (string) ob_get_clean() );
		NotificationCenter::flush();

		$this->assertSame( 'Albert is connected and ready', $this->text( $xpath, '//*[@class="albert-setupdone__title"]' ) );
		$this->assertSame( 'Setup complete. 1 assistant connected, 3 of 5 abilities enabled.', $this->text( $xpath, '//*[@class="albert-setupdone__detail"]' ) );
		$this->assertStringContainsString( 'dashicons-yes-alt', $this->only( $xpath, '//*[contains(@class, "albert-setupdone__icon")]' )->getAttribute( 'class' ) );
		$this->assertSame( 0, $xpath->query( '//*[contains(@class, "albert-setupdone--problem")]' )->length );
	}

	/**
	 * A connection problem, two other problems and a warning, as an add-on might send them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function mixed_items(): array {
		return [
			[
				'id'    => 'one',
				'tone'  => 'warning',
				'title' => 'One',
			],
			[
				'id'                 => 'limit',
				'tone'               => 'danger',
				'title'              => 'Assistants can\'t connect while permalinks are Plain',
				'detail'             => 'Albert needs a permalink structure.',
				'action'             => [
					'label' => 'Change permalinks',
					'url'   => 'https://example.org/permalinks',
				],
				'blocks_connections' => true,
			],
			[
				'id'    => 'two',
				'tone'  => 'danger',
				'title' => 'Two',
			],
			[
				'id'    => 'news',
				'tone'  => 'info',
				'title' => 'Information, shown as a warning',
			],
		];
	}

	/**
	 * The status card for these problems.
	 *
	 * @param array<int, array<string, mixed>> $problems Connection problems.
	 *
	 * @return DOMXPath
	 */
	private function render_status( array $problems ): DOMXPath {
		ob_start();
		( new StatusCard() )->render( $problems );

		return $this->parse( (string) ob_get_clean() );
	}

	/**
	 * The item ids a query matches, in order.
	 *
	 * @param DOMXPath $xpath Document.
	 * @param string   $query XPath to the list items.
	 *
	 * @return array<int, string>
	 */
	private function ids( DOMXPath $xpath, string $query ): array {
		$ids = [];

		foreach ( $xpath->query( $query ) as $li ) {
			$ids[] = $li instanceof DOMElement ? $li->getAttribute( 'data-albert-item' ) : '';
		}

		return $ids;
	}

	/**
	 * Render the card for these items.
	 *
	 * @param array<int, array<string, mixed>> $items Items.
	 * @param int|null                         $now   Reference time.
	 *
	 * @return DOMXPath
	 */
	private function render_card( array $items, ?int $now = null ): DOMXPath {
		return $this->parse( $this->html_card( $items, $now ) );
	}

	/**
	 * The card's HTML for these items.
	 *
	 * @param array<int, array<string, mixed>> $items Items.
	 * @param int|null                         $now   Reference time.
	 *
	 * @return string
	 */
	private function html_card( array $items, ?int $now = null ): string {
		ob_start();
		( new AttentionCard( $now ) )->render( NotificationSet::from_items( $items ) );

		return (string) ob_get_clean();
	}

	/**
	 * Parse HTML.
	 *
	 * @param string $html Markup.
	 *
	 * @return DOMXPath
	 */
	private function parse( string $html ): DOMXPath {
		$document = new DOMDocument();
		// HTML5 elements (section, footer, time, details, svg) are unknown to libxml's HTML 4 parser.
		$document->loadHTML( '<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new DOMXPath( $document );
	}

	/**
	 * The single element a query matches.
	 *
	 * @param DOMXPath        $xpath   Document.
	 * @param string          $query   XPath.
	 * @param DOMElement|null $context Context node.
	 *
	 * @return DOMElement
	 */
	private function only( DOMXPath $xpath, string $query, ?DOMElement $context = null ): DOMElement {
		$nodes = $xpath->query( $query, $context );

		$this->assertSame( 1, $nodes->length, "Expected one match for $query." );
		$this->assertInstanceOf( DOMElement::class, $nodes->item( 0 ) );

		return $nodes->item( 0 );
	}

	/**
	 * Trimmed text of the single element a query matches.
	 *
	 * @param DOMXPath        $xpath   Document.
	 * @param string          $query   XPath.
	 * @param DOMElement|null $context Context node.
	 *
	 * @return string
	 */
	private function text( DOMXPath $xpath, string $query, ?DOMElement $context = null ): string {
		return $this->content( $this->only( $xpath, $query, $context ) );
	}

	/**
	 * Trimmed text of an element.
	 *
	 * @param DOMElement $element Element.
	 *
	 * @return string
	 */
	private function content( DOMElement $element ): string {
		return trim( $element->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
	}

	/**
	 * The classes of the elements a query matches, in order.
	 *
	 * @param DOMXPath   $xpath   Document.
	 * @param string     $query   XPath.
	 * @param DOMElement $context Element the query starts from.
	 *
	 * @return array<int, string>
	 */
	private function classes( DOMXPath $xpath, string $query, DOMElement $context ): array {
		$classes = [];

		foreach ( $xpath->query( $query, $context ) as $node ) {
			$classes[] = $node instanceof DOMElement ? $node->getAttribute( 'class' ) : '';
		}

		return $classes;
	}
}
