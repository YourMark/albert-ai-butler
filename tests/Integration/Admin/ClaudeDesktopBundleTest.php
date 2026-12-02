<?php
/**
 * Integration tests for the Claude Desktop install file.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\Connections\ClaudeDesktopBundle;
use Albert\Tests\TestCase;

/**
 * ClaudeDesktopBundle tests.
 *
 * @covers \Albert\Admin\Connections\ClaudeDesktopBundle
 */
class ClaudeDesktopBundleTest extends TestCase {

	/**
	 * The manifest starts the bundled bridge with this site's address and no secret.
	 *
	 * @return void
	 */
	public function test_manifest_points_the_bridge_at_this_site(): void {
		$manifest = ClaudeDesktopBundle::manifest();
		$env      = $manifest['server']['mcp_config']['env'];

		$this->assertSame( '0.3', $manifest['manifest_version'] );
		$this->assertSame( 'server/bridge.mjs', $manifest['server']['entry_point'] );
		$this->assertSame( rest_url( 'albert/v1/mcp' ), $env['ALBERT_MCP_URL'] );
		$this->assertSame( '1', $env['NODE_USE_SYSTEM_CA'] );
		$this->assertSame( 'Albert-ClaudeDesktop/' . ALBERT_VERSION, $env['ALBERT_USER_AGENT'] );
		$this->assertSame( ClaudeDesktopBundle::done_url(), $env['ALBERT_AUTH_SUCCESS_URL'] );

		foreach ( array_keys( $env ) as $key ) {
			$this->assertDoesNotMatchRegularExpression( '/token|secret|password|key/i', $key );
		}
	}

	/**
	 * The zip holds the manifest and every bridge module under `server/`,
	 * byte for byte, and nothing else.
	 *
	 * @return void
	 */
	public function test_build_writes_a_zip_with_manifest_and_bridge(): void {
		if ( ! ClaudeDesktopBundle::is_available() ) {
			$this->markTestSkipped( 'Needs ZipArchive.' );
		}

		$file = wp_tempnam( 'albert-test.mcpb' );
		$this->assertTrue( ClaudeDesktopBundle::build( $file ) );

		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $file ) );
		$this->assertSame( ClaudeDesktopBundle::manifest(), json_decode( (string) $zip->getFromName( 'manifest.json' ), true ) );

		$expected = [ 'manifest.json' ];
		foreach ( ClaudeDesktopBundle::BRIDGE_FILES as $module ) {
			$expected[] = 'server/' . $module;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a plugin file in a test.
			$this->assertSame( file_get_contents( ALBERT_PLUGIN_DIR . 'assets/claude-desktop/' . $module ), $zip->getFromName( 'server/' . $module ) );
		}

		$names = [];
		$count = $zip->count();
		for ( $i = 0; $i < $count; $i++ ) {
			$names[] = $zip->getNameIndex( $i );
		}
		$zip->close();

		sort( $expected );
		sort( $names );
		$this->assertSame( $expected, $names );

		wp_delete_file( $file );
	}

	/**
	 * The file is named after the site's host.
	 *
	 * @return void
	 */
	public function test_filename_uses_the_host(): void {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		$this->assertSame( 'albert-' . sanitize_title( str_replace( '.', '-', $host ) ) . '.mcpb', ClaudeDesktopBundle::filename() );
	}

	/**
	 * A public site's file never carries a certificate path from the server.
	 *
	 * @return void
	 */
	public function test_a_public_site_gets_no_certificate_path(): void {
		\Albert\Admin\Connections\SiteLocation::save( \Albert\Admin\Connections\SiteLocation::PUBLIC );

		$env = ClaudeDesktopBundle::manifest()['server']['mcp_config']['env'];

		delete_option( \Albert\Admin\Connections\SiteLocation::OPTION );
		$this->assertArrayNotHasKey( 'NODE_EXTRA_CA_CERTS', $env );
	}

	/**
	 * Every module the entry point imports ships in the zip, so a new module
	 * cannot be left out of BRIDGE_FILES.
	 *
	 * @return void
	 */
	public function test_every_imported_module_is_bundled(): void {
		foreach ( ClaudeDesktopBundle::BRIDGE_FILES as $module ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a plugin file in a test.
			preg_match_all( "/from '\\.\\/([^']+)'/", (string) file_get_contents( ALBERT_PLUGIN_DIR . 'assets/claude-desktop/' . $module ), $imports );

			foreach ( $imports[1] as $import ) {
				$this->assertContains( $import, ClaudeDesktopBundle::BRIDGE_FILES, "$module imports $import" );
			}
		}
	}

	/**
	 * The page after sign-in works on plain permalinks too.
	 *
	 * @return void
	 */
	public function test_done_url_is_set_on_plain_permalinks(): void {
		$this->set_permalink_structure( '' );
		$plain = ClaudeDesktopBundle::done_url();
		$this->set_permalink_structure( '/%postname%/' );

		$this->assertStringContainsString( 'connect/done', $plain );
		$this->assertStringEndsWith( '/connect/done', ClaudeDesktopBundle::done_url() );
	}
}
