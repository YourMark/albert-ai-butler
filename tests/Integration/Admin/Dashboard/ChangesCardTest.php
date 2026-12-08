<?php
/**
 * Integration tests for the Dashboard's assistant changes card and the
 * attention item for changes that were not recorded.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin\Dashboard;

use Albert\Admin\Dashboard\Attention;
use Albert\Admin\Dashboard\ChangesCard;
use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\Storage\Repository;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;

/**
 * Changes card and attention item tests.
 *
 * @covers \Albert\Admin\Dashboard\ChangesCard
 * @covers \Albert\Admin\Dashboard\Attention
 * @covers \Albert\Database\Tables::journal_exists
 */
class ChangesCardTest extends TestCase {

	/**
	 * Fresh tables, as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();
		ConnectionContext::reset();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Close anything left open.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Window::close();
		Window::announce();
		parent::tear_down();
	}

	/**
	 * The card lists the changed thing, linked to its row on the Changes screen.
	 *
	 * @return void
	 */
	public function test_the_card_lists_changed_things(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', get_current_user_id(), 'client-acme', 'Claude' ) );
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Plans and pricing',
			]
		);
		Window::close();

		$html = $this->render();

		$this->assertStringContainsString( 'Plans and pricing', $html );
		$this->assertStringContainsString( 'thing=post%3A' . $post_id, $html );
		$this->assertStringContainsString( '1 change by Claude', $html );
		$this->assertStringNotContainsString( 'Can be reverted', $html );
		$this->assertStringContainsString( '1 change this week', $html );
	}

	/**
	 * With nothing changed the card says so.
	 *
	 * @return void
	 */
	public function test_the_card_says_when_nothing_changed(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'No assistant changes to revert.', $html );
		$this->assertStringNotContainsString( 'this week', $html, 'The empty state says it once.' );
	}

	/**
	 * A change that was not recorded is a dismissible attention item linking to Changes.
	 *
	 * @return void
	 */
	public function test_a_change_not_recorded_needs_attention(): void {
		$this->assertNotContains( 'changes-not-recorded', $this->attention_prefixes() );

		( new Repository() )->not_recorded( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', get_current_user_id(), 'client-acme', 'Claude' ) );

		$items = array_values( array_filter( ( new Attention() )->items(), static fn( $item ) => str_starts_with( (string) $item['id'], 'changes-not-recorded' ) ) );
		$this->assertCount( 1, $items );
		$this->assertTrue( $items[0]['dismissible'] );
		$this->assertStringContainsString( 'page=albert-changes', $items[0]['action']['url'] );
	}

	/**
	 * Before the 1.7.0 schema exists, neither the card nor the attention item reads the journal.
	 *
	 * @return void
	 */
	public function test_nothing_reads_a_journal_that_does_not_exist_yet(): void {
		global $wpdb;

		update_option( Installer::VERSION_OPTION, '1.6.0' );
		$prefix            = $wpdb->base_prefix;
		$wpdb->base_prefix = $prefix . 'missing_';

		$queries = [];
		$collect = static function ( string $query ) use ( &$queries ): string {
			if ( str_contains( $query, 'albert_change' ) && ! str_starts_with( $query, 'SHOW TABLES' ) ) {
				$queries[] = $query;
			}

			return $query;
		};
		add_filter( 'query', $collect );

		try {
			$this->assertFalse( Tables::journal_exists() );
			$this->assertSame( '', $this->render() );
			$this->assertNotContains( 'changes-not-recorded', $this->attention_prefixes() );
		} finally {
			remove_filter( 'query', $collect );
			$wpdb->base_prefix = $prefix;
		}

		$this->assertSame( [], $queries );
		$this->assertTrue( Tables::journal_exists() );
	}

	/**
	 * The card's markup.
	 *
	 * @return string
	 */
	private function render(): string {
		ob_start();
		( new ChangesCard() )->render();

		return (string) ob_get_clean();
	}

	/**
	 * Attention item ids, without the instance part.
	 *
	 * @return array<int, string>
	 */
	private function attention_prefixes(): array {
		return array_map( static fn( $item ) => preg_replace( '/-\d+$/', '', (string) $item['id'] ), ( new Attention() )->items() );
	}
}
