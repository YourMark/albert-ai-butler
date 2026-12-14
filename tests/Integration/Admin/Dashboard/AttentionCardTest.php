<?php
/**
 * Integration tests for the Dashboard's attention card and item markup.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin\Dashboard;

use Albert\Admin\Dashboard\AttentionCard;
use Albert\Admin\Dashboard\AttentionItem;
use Albert\Admin\Dashboard\NotificationSet;
use Albert\Admin\Dashboard\StatusCard;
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
		$this->assertSame( 'since yesterday', $this->content( $time ) );
		$this->assertSame( wp_date( DATE_W3C, $now - DAY_IN_SECONDS ), $time->getAttribute( 'datetime' ) );
		$this->assertNotSame( '', $time->getAttribute( 'title' ) );
		$this->assertStringNotContainsString( 'To review', $item->textContent, 'No small labels above titles.' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.

		$this->assertSame( 0, $xpath->query( './/details', $item )->length, 'No disclosure: the explanation is always visible.' );
		$this->assertSame( 'Added by an update.', $this->text( $xpath, './/*[@class="albert-attention__detail"]', $item ) );
		$this->assertSame( 0, $xpath->query( './/*[@class="albert-attention__actions"]/time/following-sibling::*', $item )->length, 'The date ends the row.' );

		$link = $this->only( $xpath, './/*[@class="albert-attention__actions"]/a', $item );
		$this->assertSame( 'button button-small albert-attention__button', $link->getAttribute( 'class' ), 'WordPress\'s small secondary button.' );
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
	 * The card holds problems and warnings only, and no connection problems.
	 *
	 * @return void
	 */
	public function test_the_card_lists_attention_items_only(): void {
		$xpath = $this->render_card(
			[
				[
					'id'                 => 'limit',
					'tone'               => 'danger',
					'title'              => 'New assistants can\'t connect',
					'blocks_connections' => true,
				],
				[
					'id'    => 'one',
					'tone'  => 'warning',
					'title' => 'One',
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
			]
		);

		$ids = [];
		foreach ( $xpath->query( '//ul[@class="albert-attention__list"]/li' ) as $li ) {
			$ids[] = $li instanceof DOMElement ? $li->getAttribute( 'data-albert-item' ) : '';
		}

		$this->assertSame( [ 'two', 'one', 'news' ], $ids, 'Problems first; the connection problem is in the status card, and info shows as a warning.' );
		$this->assertSame( '3', $this->text( $xpath, '//*[contains(@class, "albert-attention__count-number")]' ) );
		$this->assertSame( '3 items', $this->text( $xpath, '//*[contains(@class, "albert-attention__count-text")]' ) );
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
	 * One connection error is the status card's heading, with detail and action.
	 *
	 * @return void
	 */
	public function test_the_status_card_with_one_problem(): void {
		ob_start();
		( new StatusCard() )->render(
			[
				[
					'id'     => 'limit',
					'tone'   => 'danger',
					'title'  => 'New assistants can\'t connect: the connection limit is reached',
					'detail' => 'This site allows 25 connected apps.',
					'action' => [
						'label' => 'Open Connections',
						'url'   => 'https://example.org/connections',
					],
				],
			]
		);
		$xpath = $this->parse( (string) ob_get_clean() );

		$this->assertSame( 'Problem: New assistants can\'t connect: the connection limit is reached', $this->text( $xpath, '//h2' ) );
		$this->assertSame( 'Problem:', $this->text( $xpath, '//h2/*[@class="screen-reader-text"]' ) );
		$this->assertSame( 'This site allows 25 connected apps.', $this->text( $xpath, '//*[@class="albert-setupdone__detail"]' ) );
		$this->assertSame( 'Open Connections', $this->text( $xpath, '//a[@class="button button-small albert-attention__button albert-setupdone__action"]' ) );
		$this->assertSame( 0, $xpath->query( '//a//svg' )->length, 'No arrow.' );
		$this->assertSame( 0, $xpath->query( '//button' )->length, 'No dismiss.' );
	}

	/**
	 * Several connection errors share one heading and a line each.
	 *
	 * @return void
	 */
	public function test_the_status_card_with_several_problems(): void {
		ob_start();
		( new StatusCard() )->render(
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
		$xpath = $this->parse( (string) ob_get_clean() );

		$this->assertSame( 'Assistants can\'t connect', $this->text( $xpath, '//h2' ) );
		$this->assertSame( 2, $xpath->query( '//ul[@class="albert-setupdone__problems"]/li' )->length );
		$this->assertSame( 1, $xpath->query( '//a' )->length, 'Only the problem with an action has a link.' );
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
