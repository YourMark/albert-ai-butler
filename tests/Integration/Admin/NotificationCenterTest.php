<?php
/**
 * Integration tests for the bell, the notification panel and the dismiss and undo endpoints.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\Dashboard\Attention;
use Albert\Admin\Dashboard\Dismissed;
use Albert\Admin\Dashboard;
use Albert\Admin\NotificationCenter;
use Albert\Logging\Repository as LoggingRepository;
use Albert\Tests\TestCase;
use DOMDocument;
use DOMElement;
use DOMXPath;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;
use WPDieException;

/**
 * Notification center tests.
 *
 * @covers \Albert\Admin\NotificationCenter
 */
class NotificationCenterTest extends TestCase {

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Items the filter adds, by test.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $items = [];

	/**
	 * Feed the attention filter and act as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		update_option( 'permalink_structure', '/%postname%/' );

		$this->items = [
			[
				'id'                 => 'limit',
				'tone'               => 'danger',
				'title'              => 'New assistants can\'t connect',
				'blocks_connections' => true,
			],
			[
				'id'    => 'endpoint',
				'tone'  => 'danger',
				'title' => 'A problem that is not about connecting',
			],
			[
				'id'          => 'skills',
				'tone'        => 'warning',
				'title'       => 'Skills are unreachable',
				'detail'      => 'Get skill is switched off.',
				'dismissible' => true,
			],
			[
				'id'    => 'stuck',
				'tone'  => 'warning',
				'title' => 'A warning that cannot be dismissed',
			],
		];

		add_filter( 'albert/dashboard/attention', [ $this, 'add_items' ] );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'ajax_die_handler' ] );
		NotificationCenter::flush();
	}

	/**
	 * Undo set_up().
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'albert/dashboard/attention', [ $this, 'add_items' ] );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', [ $this, 'ajax_die_handler' ] );
		delete_option( Dismissed::OPTION );
		NotificationCenter::flush();
		$_POST    = [];
		$_REQUEST = [];

		parent::tear_down();
	}

	/**
	 * Filter callback: these items only, so the site's own checks cannot shift the counts.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function add_items(): array {
		return $this->items;
	}

	/**
	 * Turn wp_die() in ajax into an exception.
	 *
	 * @return callable
	 */
	public function ajax_die_handler(): callable {
		return static function ( $message ): void {
			throw new WPAjaxDieContinueException( is_string( $message ) ? $message : '' );
		};
	}

	/**
	 * At least one problem: the problem badge, counting problems and warnings, as the panel does.
	 *
	 * @return void
	 */
	public function test_bell_with_a_problem(): void {
		$xpath = $this->render();
		$bell  = $this->bell( $xpath );

		$this->assertSame( 'Notifications, 2 problems, 2 warnings', $bell->getAttribute( 'aria-label' ) );
		$this->assertSame( 'albert-notifications', $bell->getAttribute( 'aria-controls' ) );
		$this->assertSame( 'false', $bell->getAttribute( 'aria-expanded' ) );

		$badge = $this->badge( $xpath );
		$this->assertSame( '4', $this->content( $badge ) );
		$this->assertStringContainsString( 'albert-bell__badge--problem', $badge->getAttribute( 'class' ) );
		$this->assertFalse( $badge->hasAttribute( 'hidden' ) );
		$this->assertSame( 4, $xpath->query( '//ul[contains(@class, "albert-notifications__list")]/li' )->length );
		$this->assertSame( '4', $this->content( $this->only( $xpath, '//*[contains(@class, "albert-notifications__header")]//*[contains(@class, "albert-attention__count-number")]' ) ), 'The panel header says the same number.' );
	}

	/**
	 * Warnings only: the warning badge.
	 *
	 * @return void
	 */
	public function test_bell_with_warnings_only(): void {
		$this->items = array_values( array_filter( $this->items, static fn( array $item ): bool => $item['tone'] === 'warning' ) );

		$xpath = $this->render();
		$badge = $this->badge( $xpath );

		$this->assertSame( 'Notifications, 2 warnings', $this->bell( $xpath )->getAttribute( 'aria-label' ) );
		$this->assertSame( '2', $this->content( $badge ) );
		$this->assertStringContainsString( 'albert-bell__badge--warning', $badge->getAttribute( 'class' ) );
	}

	/**
	 * Nothing: no badge, no pill, one sentence.
	 *
	 * @return void
	 */
	public function test_bell_with_nothing(): void {
		$this->items = [];

		$xpath = $this->render();

		$this->assertSame( 'Notifications', $this->bell( $xpath )->getAttribute( 'aria-label' ) );
		$this->assertTrue( $this->badge( $xpath )->hasAttribute( 'hidden' ) );
		$this->assertTrue( $this->only( $xpath, '//*[contains(@class, "albert-notifications__header")]/span[contains(@class, "albert-attention__count")]' )->hasAttribute( 'hidden' ) );
		$this->assertSame( 0, $xpath->query( '//li' )->length );
		$none = $this->only( $xpath, '//p[contains(@class, "albert-notifications__none")]' );
		$this->assertFalse( $none->hasAttribute( 'hidden' ) );
		$this->assertSame( 'Nothing needs your attention.', $this->content( $none ) );
	}

	/**
	 * The panel follows the bell, is not a landmark, has one list with problems
	 * first, closes with a word, and has a cross only on dismissible warnings.
	 *
	 * @return void
	 */
	public function test_the_panel(): void {
		$xpath = $this->render();
		$panel = $this->only( $xpath, '//div[@id="albert-notifications"]' );

		$this->assertTrue( $panel->hasAttribute( 'hidden' ) );
		$this->assertSame( 0, $xpath->query( '//aside | //section' )->length, 'A disclosure, not a landmark.' );
		$this->assertSame( 1, $xpath->query( '//button[contains(@class, "albert-bell")]/following-sibling::*[1][@id="albert-notifications"]' )->length, 'The panel sits directly after the bell.' );

		$this->assertSame( [ 'limit', 'endpoint', 'skills', 'stuck' ], $this->ids( $xpath, '//ul/li' ) );
		$this->assertSame( 0, $xpath->query( '//h3' )->length, 'No groups.' );

		$this->assertSame( [ 'skills' ], $this->attribute_values( $xpath, '//button[@data-albert-dismiss]', 'data-albert-dismiss' ), 'Only the warning that allows it.' );
		$this->assertSame( [ 'Dismiss: Skills are unreachable' ], $this->attribute_values( $xpath, '//button[@data-albert-dismiss]', 'aria-label' ) );
		$this->assertSame( 'Close', $this->content( $this->only( $xpath, '//button[contains(@class, "albert-notifications__close")]' ) ) );
		$this->assertSame( 0, $xpath->query( '//*[contains(@class, "albert-notifications__header")]//svg' )->length, 'No cross in the panel header.' );
	}

	/**
	 * Someone who cannot see the Dashboard gets no bell.
	 *
	 * @return void
	 */
	public function test_no_bell_without_the_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		ob_start();
		( new NotificationCenter() )->render();

		$this->assertSame( '', trim( (string) ob_get_clean() ) );
	}

	/**
	 * Dismiss needs the capability and a nonce, and only reaches warnings that allow it.
	 *
	 * @return void
	 */
	public function test_dismiss_is_guarded(): void {
		$center = new NotificationCenter();
		$nonce  = wp_create_nonce( NotificationCenter::DISMISS_ACTION );

		$this->assertFalse( $this->call( [ $center, 'handle_dismiss' ], [ 'id' => 'skills' ] )['success'] ?? false, 'No nonce.' );

		foreach ( [ 'endpoint', 'limit', 'stuck' ] as $id ) {
			$result = $this->call(
				[ $center, 'handle_dismiss' ],
				[
					'id'    => $id,
					'nonce' => $nonce,
				]
			);
			$this->assertFalse( $result['success'], "$id cannot be dismissed." );
			$this->assertSame( 'not_dismissible', $result['data']['code'] );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertFalse(
			$this->call(
				[ $center, 'handle_dismiss' ],
				[
					'id'    => 'skills',
					'nonce' => wp_create_nonce( NotificationCenter::DISMISS_ACTION ),
				]
			)['success'],
			'Editors may not.'
		);
		$this->assertSame( [], Dismissed::all() );
	}

	/**
	 * Dismissing holds for every administrator, not only the one who clicked.
	 *
	 * @return void
	 */
	public function test_dismissal_is_stored_for_the_site(): void {
		$result = $this->dismiss( 'skills' );

		$this->assertTrue( $result['success'] );
		$this->assertArrayHasKey( 'skills', Dismissed::all() );
		$this->assertNotContains( 'skills', array_column( ( new Attention() )->items( $this->admin ), 'id' ) );

		$other = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $other );
		$this->assertNotContains( 'skills', array_column( ( new Attention() )->items( $other ), 'id' ), 'Dismissed for another administrator too.' );
	}

	/**
	 * The 1.6.0 handler still dismisses, deprecated, through the new endpoint.
	 *
	 * @return void
	 */
	public function test_the_deprecated_dashboard_handler_dismisses(): void {
		$this->setExpectedDeprecated( Dashboard::class . '::handle_dismiss_attention' );

		$result = $this->call(
			[ new Dashboard( new LoggingRepository() ), 'handle_dismiss_attention' ],
			[
				'id'    => 'skills',
				'nonce' => wp_create_nonce( 'albert_dismiss_attention' ),
			]
		);

		$this->assertTrue( $result['success'] );
		$this->assertArrayHasKey( 'skills', Dismissed::all() );
	}

	/**
	 * A dismissed warning comes back when its state changes, and only then.
	 *
	 * @return void
	 */
	public function test_dismissed_warning_returns_when_its_fingerprint_changes(): void {
		$this->dismiss( 'skills' );
		$this->assertNotContains( 'skills', array_column( ( new Attention() )->items(), 'id' ) );

		$this->items[2]['title'] = '6 skills are unreachable';
		$this->assertContains( 'skills', array_column( ( new Attention() )->items(), 'id' ), 'The default fingerprint is title and detail.' );

		$this->items[2]['fingerprint'] = 'state-1';
		$this->dismiss( 'skills' );
		$this->items[2]['title'] = 'Reworded';
		$this->assertNotContains( 'skills', array_column( ( new Attention() )->items(), 'id' ), 'An own fingerprint wins over the wording.' );

		$this->items[2]['fingerprint'] = 'state-2';
		$this->assertContains( 'skills', array_column( ( new Attention() )->items(), 'id' ) );
	}

	/**
	 * An id that is no longer current answers gone, which the script treats as done.
	 *
	 * @return void
	 */
	public function test_a_stale_id_is_gone(): void {
		$result = $this->dismiss( 'skills-unreachable:old' );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'gone', $result['data']['code'] );
	}

	/**
	 * Undo needs a nonce and brings the warning back.
	 *
	 * @return void
	 */
	public function test_undo_brings_the_warning_back(): void {
		$this->dismiss( 'skills' );

		$this->assertFalse( $this->call( [ new NotificationCenter(), 'handle_undo' ], [ 'id' => 'skills' ] )['success'] ?? false, 'No nonce.' );

		$result = $this->call(
			[ new NotificationCenter(), 'handle_undo' ],
			[
				'nonce' => wp_create_nonce( NotificationCenter::UNDO_ACTION ),
				'id'    => 'skills',
			]
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( [], Dismissed::all() );
		$this->assertContains( 'skills', array_column( ( new Attention() )->items(), 'id' ) );
	}

	/**
	 * The refresh endpoint answers the panel's items as they are now.
	 *
	 * @return void
	 */
	public function test_refresh_returns_the_current_items(): void {
		$result = $this->refresh();
		$this->assertTrue( $result['success'] );
		$this->assertSame( [ 'limit', 'endpoint', 'skills', 'stuck' ], $this->ids_in( $result['data']['html'] ) );

		array_splice( $this->items, 2, 1 );
		$this->assertSame( [ 'limit', 'endpoint', 'stuck' ], $this->ids_in( $this->refresh()['data']['html'] ), 'Recomputed, not cached.' );
	}

	/**
	 * Only for people who may see the notifications, with a valid nonce.
	 *
	 * @return void
	 */
	public function test_refresh_checks_capability_and_nonce(): void {
		$this->assertFalse( $this->refresh( 'wrong' )['success'] ?? false, 'A bad nonce is refused.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$result = $this->refresh();
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'forbidden', $result['data']['code'] );
	}

	/**
	 * A set fingerprint: dismissed, it stays away while the set shrinks and returns when anything enters it.
	 *
	 * @return void
	 */
	public function test_a_set_dismissal_returns_when_something_enters(): void {
		$this->items = [
			[
				'id'          => 'set',
				'tone'        => 'warning',
				'title'       => 'Some abilities are deprecated',
				'dismissible' => true,
				'fingerprint' => [ 'b', 'a' ],
			],
		];
		$this->assertTrue( $this->dismiss( 'set' )['success'] );
		$this->assertSame( [ 'a', 'b' ], Dismissed::all()['set'] );
		$this->assertSame( [], $this->ids_in( $this->refresh()['data']['html'] ) );

		$this->items[0]['fingerprint'] = [ 'a' ];
		$this->assertSame( [], $this->ids_in( $this->refresh()['data']['html'] ), 'One leaving keeps it dismissed.' );

		$this->items[0]['fingerprint'] = [ 'a', 'b' ];
		$this->assertSame( [ 'set' ], $this->ids_in( $this->refresh()['data']['html'] ), 'The one that left came back.' );
	}

	/**
	 * A set dismissal whose item is gone is dropped, so the item returns in full when it comes back.
	 *
	 * @return void
	 */
	public function test_a_set_dismissal_ends_when_its_item_goes(): void {
		$this->items = [
			[
				'id'          => 'set',
				'tone'        => 'warning',
				'title'       => 'Some abilities are deprecated',
				'dismissible' => true,
				'fingerprint' => [ 'a' ],
			],
		];
		$this->dismiss( 'set' );

		$saved       = $this->items;
		$this->items = [];
		$this->refresh();
		$this->assertArrayNotHasKey( 'set', Dismissed::all() );

		$this->items = $saved;
		$this->assertSame( [ 'set' ], $this->ids_in( $this->refresh()['data']['html'] ) );
	}

	/**
	 * Ask the refresh endpoint for the panel's items.
	 *
	 * @param string|null $nonce Nonce, or null for a valid one.
	 *
	 * @return array<string, mixed>
	 */
	private function refresh( ?string $nonce = null ): array {
		return $this->call(
			[ new NotificationCenter(), 'handle_refresh' ],
			[ 'nonce' => $nonce ?? wp_create_nonce( NotificationCenter::REFRESH_ACTION ) ]
		);
	}

	/**
	 * Item ids in rendered panel markup, in order.
	 *
	 * @param string $html Markup.
	 *
	 * @return array<int, string>
	 */
	private function ids_in( string $html ): array {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8"?><ul>' . $html . '</ul>', LIBXML_NOERROR | LIBXML_NOWARNING );

		return $this->ids( new DOMXPath( $document ), '//li[@data-albert-item]' );
	}

	/**
	 * Dismiss one warning through the endpoint.
	 *
	 * @param string $id Item id.
	 *
	 * @return array<string, mixed>
	 */
	private function dismiss( string $id ): array {
		return $this->call(
			[ new NotificationCenter(), 'handle_dismiss' ],
			[
				'id'    => $id,
				'nonce' => wp_create_nonce( NotificationCenter::DISMISS_ACTION ),
			]
		);
	}

	/**
	 * The bell.
	 *
	 * @param DOMXPath $xpath Document.
	 *
	 * @return DOMElement
	 */
	private function bell( DOMXPath $xpath ): DOMElement {
		return $this->only( $xpath, '//button[contains(@class, "albert-bell")]' );
	}

	/**
	 * The bell's badge.
	 *
	 * @param DOMXPath $xpath Document.
	 *
	 * @return DOMElement
	 */
	private function badge( DOMXPath $xpath ): DOMElement {
		return $this->only( $xpath, '//span[contains(@class, "albert-bell__badge")]' );
	}

	/**
	 * An element's trimmed text.
	 *
	 * @param DOMElement $element Element.
	 *
	 * @return string
	 */
	private function content( DOMElement $element ): string {
		return trim( $element->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
	}

	/**
	 * An attribute's values on the elements a query matches.
	 *
	 * @param DOMXPath $xpath     Document.
	 * @param string   $query     XPath.
	 * @param string   $attribute Attribute name.
	 *
	 * @return array<int, string>
	 */
	private function attribute_values( DOMXPath $xpath, string $query, string $attribute ): array {
		$values = [];

		foreach ( $xpath->query( $query ) as $node ) {
			$values[] = $node instanceof DOMElement ? $node->getAttribute( $attribute ) : '';
		}

		return $values;
	}

	/**
	 * Run an ajax handler and return its JSON.
	 *
	 * @param callable             $handler Handler.
	 * @param array<string, mixed> $post    Request fields.
	 *
	 * @return array<string, mixed>
	 */
	private function call( callable $handler, array $post ): array {
		$_POST    = $post;
		$_REQUEST = $post;

		ob_start();
		try {
			$handler();
		} catch ( WPAjaxDieContinueException | WPAjaxDieStopException | WPDieException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// wp_send_json_*() and a failed nonce end here.
		}
		$output = (string) ob_get_clean();

		NotificationCenter::flush();
		$decoded = json_decode( $output, true );

		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Render the bell and panel and parse them.
	 *
	 * @return DOMXPath
	 */
	private function render(): DOMXPath {
		ob_start();
		( new NotificationCenter() )->render();

		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8"?>' . (string) ob_get_clean(), LIBXML_NOERROR | LIBXML_NOWARNING );

		return new DOMXPath( $document );
	}

	/**
	 * Item ids a query matches, in order.
	 *
	 * @param DOMXPath $xpath Document.
	 * @param string   $query XPath.
	 *
	 * @return array<int, string>
	 */
	private function ids( DOMXPath $xpath, string $query ): array {
		$ids = [];

		foreach ( $xpath->query( $query ) as $node ) {
			$ids[] = $node instanceof DOMElement ? $node->getAttribute( 'data-albert-item' ) : '';
		}

		return $ids;
	}

	/**
	 * The single element a query matches.
	 *
	 * @param DOMXPath $xpath Document.
	 * @param string   $query XPath.
	 *
	 * @return DOMElement
	 */
	private function only( DOMXPath $xpath, string $query ): DOMElement {
		$nodes = $xpath->query( $query );

		$this->assertSame( 1, $nodes->length, "Expected one match for $query." );
		$this->assertInstanceOf( DOMElement::class, $nodes->item( 0 ) );

		return $nodes->item( 0 );
	}
}
