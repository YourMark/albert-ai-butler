<?php
/**
 * Stubs for the find-plugins tests.
 *
 * Drive them with `$GLOBALS['albert_test_plugins']` (file => header data),
 * `$GLOBALS['albert_test_active_plugins']` and
 * `$GLOBALS['albert_test_network_plugins']` (lists of plugin files).
 *
 * @package Albert\Tests
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound

if ( ! defined( 'ALBERT_PLUGIN_BASENAME' ) ) {
	define( 'ALBERT_PLUGIN_BASENAME', 'albert-ai-butler/albert-ai-butler.php' );
}

if ( ! function_exists( 'get_plugins' ) ) {
	/**
	 * Stub get_plugins().
	 *
	 * @return array<string, array<string, mixed>>
	 */
	function get_plugins(): array {
		return $GLOBALS['albert_test_plugins'] ?? [];
	}
}

if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
	/**
	 * Stub is_plugin_active_for_network().
	 *
	 * @param string $plugin Plugin file.
	 * @return bool
	 */
	function is_plugin_active_for_network( $plugin ): bool {
		return in_array( $plugin, $GLOBALS['albert_test_network_plugins'] ?? [], true );
	}
}

if ( ! function_exists( 'is_plugin_active' ) ) {
	/**
	 * Stub is_plugin_active(): active on the site or on the network, as core answers.
	 *
	 * @param string $plugin Plugin file.
	 * @return bool
	 */
	function is_plugin_active( $plugin ): bool {
		return in_array( $plugin, $GLOBALS['albert_test_active_plugins'] ?? [], true )
			|| is_plugin_active_for_network( $plugin );
	}
}

if ( ! function_exists( 'get_site_transient' ) ) {
	/**
	 * Stub get_site_transient(): no update check has run.
	 *
	 * @param string $transient Transient name.
	 * @return mixed
	 */
	function get_site_transient( $transient ) {
		return false;
	}
}
