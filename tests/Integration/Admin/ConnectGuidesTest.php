<?php
/**
 * Integration tests for the connect guides and site location.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\Connections\ClientSetupGuides;
use Albert\Admin\Connections\SiteLocation;
use Albert\Tests\TestCase;

/**
 * Connect guide and site location tests.
 *
 * @covers \Albert\Admin\Connections\ClientSetupGuides
 * @covers \Albert\Admin\Connections\SiteLocation
 */
class ConnectGuidesTest extends TestCase {

	private const HTTPS = 'https://example.com/wp-json/albert/v1/mcp';
	private const HTTP  = 'http://site.test/wp-json/albert/v1/mcp';

	/**
	 * No saved answer before each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		delete_option( SiteLocation::OPTION );
	}

	/**
	 * The ids of a guide list, in order.
	 *
	 * @param array<int, array<string, mixed>> $guides The guides.
	 *
	 * @return array<int, string>
	 */
	private function ids( array $guides ): array {
		return array_column( $guides, 'id' );
	}

	/**
	 * Add to Claude carries the site title and the endpoint, both encoded.
	 *
	 * @return void
	 */
	public function test_add_to_claude_link_encodes_the_site_title_and_endpoint(): void {
		update_option( 'blogname', 'Tom &amp; Jerry' );

		$guide = ClientSetupGuides::get( 'claude', self::HTTPS, SiteLocation::PUBLIC );
		$url   = $guide['steps'][0]['action']['value'];

		$this->assertStringStartsWith( 'https://claude.ai/customize/connectors?modal=add-custom-connector', $url );
		$this->assertStringContainsString( '&connectorName=Tom%20%26%20Jerry', $url );
		$this->assertStringContainsString( '&connectorUrl=' . rawurlencode( self::HTTPS ), $url );
	}

	/**
	 * ChatGPT's guide uses Add custom MCP server and no longer sends people
	 * to Developer mode, which ChatGPT removed.
	 *
	 * @return void
	 */
	public function test_chatgpt_adds_a_custom_mcp_server(): void {
		$guide = ClientSetupGuides::get( 'chatgpt', self::HTTPS, SiteLocation::PUBLIC );
		$text  = implode( ' ', array_merge( array_column( $guide['steps'], 'text' ), array_column( $guide['notes'], 'text' ) ) );

		$this->assertStringContainsString( 'Add custom MCP server', $guide['steps'][0]['text'] );
		$this->assertSame( self::HTTPS, $guide['steps'][1]['action']['value'] );
		$this->assertStringNotContainsString( 'Developer mode', $text );
	}

	/**
	 * Claude reaches connectors on port 443 only, so another port gets a note.
	 *
	 * @return void
	 */
	public function test_claude_warns_about_a_non_standard_port(): void {
		$ported   = ClientSetupGuides::get( 'claude', 'https://example.com:8443/wp-json/albert/v1/mcp', SiteLocation::PUBLIC );
		$standard = ClientSetupGuides::get( 'claude', self::HTTPS, SiteLocation::PUBLIC );

		$this->assertStringContainsString( 'standard https port', $ported['notes'][0]['text'] );
		$this->assertStringNotContainsString( 'standard https port', implode( ' ', array_column( $standard['notes'], 'text' ) ) );
	}

	/**
	 * On a local site, apps on this computer come first and the two that need
	 * a public site come last, still listed, with a reason.
	 *
	 * @return void
	 */
	public function test_a_local_site_lists_apps_that_need_a_public_site_last(): void {
		$guides = ClientSetupGuides::for_location( self::HTTP, SiteLocation::LOCAL );

		$this->assertSame( [ 'claude-desktop', 'chatgpt-desktop', 'claude-code', 'codex', 'cursor', 'vscode', 'other', 'claude', 'chatgpt' ], $this->ids( $guides ) );

		foreach ( array_slice( $guides, 7 ) as $guide ) {
			$this->assertTrue( $guide['needs_public'] );
			$this->assertNotSame( '', $guide['unavailable'] );
			$this->assertContains( $guide['instead']['id'], $this->ids( array_slice( $guides, 0, 7 ) ) );
		}

		$this->assertSame( 'Claude on the web and phone', $guides[7]['label'] );
		$this->assertSame( 'ChatGPT on the web and phone', $guides[8]['label'] );
	}

	/**
	 * The ChatGPT desktop app connects from this computer, so a local site
	 * gets its steps, with the address to paste.
	 *
	 * @return void
	 */
	public function test_the_chatgpt_desktop_app_connects_to_a_local_site(): void {
		$endpoint = 'https://site.test/wp-json/albert/v1/mcp';
		$guide    = ClientSetupGuides::get( 'chatgpt-desktop', $endpoint, SiteLocation::LOCAL );

		$this->assertFalse( $guide['needs_public'] );
		$this->assertStringContainsString( 'Streamable HTTP', $guide['steps'][1]['text'] );
		$this->assertSame( $endpoint, $guide['steps'][1]['action']['value'] );
		$this->assertNull( ClientSetupGuides::get( 'chatgpt-desktop', self::HTTPS, SiteLocation::PUBLIC ) );
	}

	/**
	 * On a public site nothing is marked as needing a public site.
	 *
	 * @return void
	 */
	public function test_a_public_site_needs_nothing_more(): void {
		$guides = ClientSetupGuides::for_location( self::HTTPS, SiteLocation::PUBLIC );

		$this->assertSame( [ 'claude', 'chatgpt', 'cursor', 'vscode', 'claude-code', 'codex', 'other' ], $this->ids( $guides ) );
		$this->assertSame( [], array_filter( array_column( $guides, 'needs_public' ) ) );
	}

	/**
	 * A plain http address other than localhost gets the https note, and
	 * Claude Desktop's download is withheld: OAuth will not send the token
	 * request there, so the file could never connect.
	 *
	 * @return void
	 */
	public function test_an_http_hostname_blocks_what_cannot_sign_in(): void {
		$claude  = ClientSetupGuides::get( 'claude', self::HTTP, SiteLocation::PUBLIC );
		$desktop = ClientSetupGuides::get( 'claude-desktop', self::HTTP, SiteLocation::LOCAL );
		$other   = ClientSetupGuides::get( 'other', self::HTTP, SiteLocation::LOCAL );
		$bridge  = end( $other['more'] );

		$this->assertSame( 'Claude needs this site on an https address.', $claude['notes'][0]['text'] );
		$this->assertNotSame( '', $desktop['blocked'] );
		$this->assertSame( 'bridge', $bridge['id'] );
		$this->assertStringContainsString( '"mcp-remote@0.15.1"', $bridge['snippet'] );
		$this->assertStringNotContainsString( '--allow-http', $bridge['snippet'] );
	}

	/**
	 * Plain http on localhost is fine for apps on this computer.
	 *
	 * @return void
	 */
	public function test_http_on_localhost_is_not_blocked(): void {
		$desktop = ClientSetupGuides::get( 'claude-desktop', 'http://localhost:8888/wp-json/albert/v1/mcp', SiteLocation::LOCAL );

		$this->assertSame( '', $desktop['blocked'] );
		$this->assertSame( 'download', $desktop['steps'][0]['action']['type'] );
	}

	/**
	 * Local hosts are recognised; public ones are not.
	 *
	 * @return void
	 */
	public function test_local_hosts(): void {
		foreach ( [ 'localhost', 'site.test', 'shop.local', 'x.ddev.site', '127.0.0.1', '192.168.1.20', '10.0.0.5', '::1', 'mysite' ] as $host ) {
			$this->assertTrue( SiteLocation::is_local_host( $host ), $host );
		}

		foreach ( [ 'example.com', 'albertwp.com', 'dev.albertwp.com', '93.184.216.34' ] as $host ) {
			$this->assertFalse( SiteLocation::is_local_host( $host ), $host );
		}
	}

	/**
	 * The saved answer beats the guess; anything else is refused.
	 *
	 * @return void
	 */
	public function test_the_saved_answer_beats_the_guess(): void {
		$this->assertSame( SiteLocation::detect(), SiteLocation::current() );
		$this->assertTrue( SiteLocation::is_guess() );

		SiteLocation::save( SiteLocation::LOCAL );
		$this->assertSame( SiteLocation::LOCAL, SiteLocation::current() );
		$this->assertFalse( SiteLocation::is_guess() );

		$this->assertFalse( SiteLocation::save( 'somewhere' ) );
	}

	/**
	 * A plain-permalink address is quoted for the shell; a plain one is not.
	 *
	 * @return void
	 */
	public function test_terminal_commands_quote_the_address_when_needed(): void {
		$plain  = ClientSetupGuides::get( 'claude-code', 'https://example.com/?rest_route=/albert/v1/mcp', SiteLocation::PUBLIC );
		$pretty = ClientSetupGuides::get( 'claude-code', self::HTTPS, SiteLocation::PUBLIC );

		$this->assertStringEndsWith( " 'https://example.com/?rest_route=/albert/v1/mcp'", $plain['steps'][0]['action']['value'] );
		$this->assertStringEndsWith( ' ' . self::HTTPS, $pretty['steps'][0]['action']['value'] );
	}
}
