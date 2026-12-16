<?php
/**
 * OAuth Metadata Discovery Endpoint
 *
 * @package Albert
 * @subpackage OAuth\Endpoints
 * @since      1.0.0
 */

namespace Albert\OAuth\Endpoints;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\Core\Plugin;
use Albert\OAuth\ServerMetadata;
use WP;

/**
 * OAuthDiscovery class
 *
 * Provides OAuth 2.0 Authorization Server Metadata (RFC 8414).
 * This allows clients like Claude Desktop to auto-discover OAuth endpoints.
 *
 * @since 1.0.0
 */
class OAuthDiscovery implements Hookable {

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function register_hooks(): void {
		add_action( 'init', [ $this, 'add_rewrite_rules' ] );
		add_action( 'init', [ $this, 'maybe_flush_rewrite_rules' ], 20 );
		add_action( 'parse_request', [ $this, 'maybe_intercept_well_known' ] );
		add_action( 'template_redirect', [ $this, 'handle_discovery_request' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );

		// Prevent WordPress canonical redirect for our endpoints.
		add_filter( 'redirect_canonical', [ $this, 'prevent_canonical_redirect' ], 10, 2 );
	}

	/**
	 * Prevent WordPress canonical redirect for .well-known endpoints.
	 *
	 * Checks the requested URL, not the query var, so it works before any rewrite
	 * rule matched. Covers discovery URLs that are not Albert's too: WordPress could
	 * otherwise guess a post for them, and a client needs the 404 to try the next
	 * URL on its list.
	 *
	 * @param string $redirect_url  The redirect URL.
	 * @param string $requested_url The requested URL.
	 *
	 * @return string|false The redirect URL or false to prevent redirect.
	 * @since 1.0.0
	 */
	public function prevent_canonical_redirect( string $redirect_url, string $requested_url ): string|false {
		if ( $this->split_well_known( $requested_url )['type'] !== ''
			|| str_starts_with( $this->site_path( $requested_url ), '.well-known/openid-configuration/' ) ) {
			return false;
		}

		return $redirect_url;
	}

	/**
	 * Answer, redirect or refuse an OAuth discovery request at parse_request.
	 *
	 * Runs before the rewrite rules matter, so a stale stored rule or a trailing
	 * slash added upstream cannot change the outcome. This site's own paths get
	 * its document, another Albert path on the domain is redirected to that
	 * address, and anything else is left to WordPress's 404. A sibling install
	 * with another REST prefix or namespace is not recognised and gets the 404;
	 * its clients fall back to its own openid-configuration.
	 *
	 * @param WP $wp Current WordPress environment instance.
	 *
	 * @return void
	 * @since 1.1.1
	 */
	public function maybe_intercept_well_known( WP $wp ): void {
		// Read the raw request path. It is only matched against fixed patterns; the
		// part reused in a redirect is re-encoded per segment in other_address_location().
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';

		if ( $this->split_well_known( $request_uri )['type'] === '' ) {
			return;
		}

		$discovery = $this->classify_well_known( $request_uri );

		if ( $discovery !== '' ) {
			// Replaces, not adds: WordPress already set `error` or guessed a
			// `pagename`, and either would send a 404 status with the document.
			$wp->query_vars = [ 'albert_oauth_discovery' => $discovery ];
			return;
		}

		if ( isset( $wp->query_vars['albert_oauth_discovery'] ) ) {
			// A stale stored rule matched and would serve this site's document.
			// Without its var the request would fall through to the front page.
			$wp->query_vars = [ 'error' => '404' ];
		}

		$location = $this->other_address_location( $request_uri, $this->base_url() );

		if ( $location !== '' ) {
			$this->redirect( $location );
		}
	}

	/**
	 * Send the redirect to another address and end the request.
	 *
	 * A filter that empties the location makes wp_redirect() return false; the
	 * request then continues to WordPress's 404 instead of an empty 200.
	 *
	 * @param string $location Absolute URL on this site's origin.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	protected function redirect( string $location ): void {
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Always this site's own origin, which the external URL filter may set to a host wp_safe_redirect() rejects.
		if ( wp_redirect( $location, 302, 'Albert' ) ) {
			header( 'Access-Control-Allow-Origin: *' );
			exit;
		}
	}

	/**
	 * The origin redirects are built on: the external URL when one is set.
	 *
	 * @return string The base URL.
	 * @since 1.7.0
	 */
	protected function base_url(): string {
		return ServerMetadata::base_url();
	}

	/**
	 * Where the document for another Albert address on this domain is served.
	 *
	 * Every address on a domain shares one root `.well-known`: installs in a
	 * subdirectory, multisite subsites and the language versions some translation
	 * plugins put under `/nl/`. This site cannot tell which of them a path belongs
	 * to, so it sends the client to the REST route at that path, where whoever
	 * answers names its own issuer. Only a root `.well-known` is redirected: one
	 * under this site's own path belongs to this site alone.
	 *
	 * @param string $url      The requested URL.
	 * @param string $base_url The origin to redirect to; its path is ignored.
	 *
	 * @return string The URL to redirect to, or an empty string for no redirect.
	 * @since 1.7.0
	 */
	private function other_address_location( string $url, string $base_url ): string {
		if ( ! str_starts_with( $this->url_path( $url ), '.well-known/' ) ) {
			return '';
		}

		[ 'type' => $type, 'path' => $path ] = $this->split_well_known( $url );

		$namespace = rest_get_url_prefix() . '/' . Plugin::rest_namespace();

		if ( $type === '' || preg_match( '#^(.+/' . preg_quote( $namespace, '#' ) . ')/(?:oauth|mcp)$#', $path, $matches ) !== 1 ) {
			return '';
		}

		$segments = explode( '/', ltrim( $matches[1], '/' ) );

		if ( array_intersect( $segments, [ '.', '..' ] ) !== [] ) {
			return '';
		}

		$base = wp_parse_url( $base_url );

		if ( ! isset( $base['scheme'], $base['host'] ) ) {
			return '';
		}

		return $base['scheme'] . '://' . $base['host'] . ( isset( $base['port'] ) ? ':' . $base['port'] : '' )
			. '/' . implode( '/', array_map( 'rawurlencode', $segments ) )
			. ( $type === 'protected-resource' ? '/oauth/resource' : '/oauth/metadata' );
	}

	/**
	 * Classify a URL as one of this site's discovery endpoints, or not one.
	 *
	 * Recognises the empty-path root form (`oauth-authorization-server`) and the
	 * RFC 8414 §3.1 / RFC 9728 §3.1 path-insertion form, where the issuer or
	 * resource path follows the well-known type. The inserted path must be this
	 * site's own: answering for another install on the domain sends its clients to
	 * the wrong sign-in. See other_address_location().
	 *
	 * @param string $url The URL to inspect.
	 *
	 * @return string `authorization-server`, `protected-resource`, or `''`.
	 * @since 1.4.2
	 */
	private function classify_well_known( string $url ): string {
		[ 'type' => $type, 'path' => $path ] = $this->split_well_known( $url );

		if ( $type === '' || ( $path !== '' && ! in_array( $path, $this->own_paths(), true ) ) ) {
			return '';
		}

		return $type;
	}

	/**
	 * The paths a client may insert to ask for this site's documents.
	 *
	 * Either path is accepted for either document: some clients look up the
	 * authorization server by the MCP endpoint's path. Each also counts without
	 * the site's base path, for `/blog/.well-known/<type>/wp-json/...`.
	 *
	 * @return string[] Decoded paths without surrounding slashes.
	 * @since 1.7.0
	 */
	private function own_paths(): array {
		$base  = $this->url_path( ServerMetadata::base_url() );
		$paths = [];

		foreach ( [ ServerMetadata::issuer_url(), ServerMetadata::protected_resource()['resource'] ] as $url ) {
			$path    = $this->url_path( $url );
			$paths[] = $path;
			$paths[] = $this->strip_base( $path, $base );
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Split a discovery URL into its document type and the path inserted after it.
	 *
	 * @param string $url The URL to inspect.
	 *
	 * @return array{type: ''|'authorization-server'|'protected-resource', path: string} An empty type
	 *                    when the URL is not an OAuth discovery URL.
	 * @since 1.7.0
	 */
	private function split_well_known( string $url ): array {
		$path = $this->site_path( $url );

		if ( preg_match( '#^\.well-known/oauth-(authorization-server|protected-resource)(?:/(.*))?$#', $path, $matches ) !== 1 ) {
			return [
				'type' => '',
				'path' => '',
			];
		}

		return [
			'type' => $matches[1],
			'path' => $matches[2] ?? '',
		];
	}

	/**
	 * The decoded path of a URL relative to this site's home, without surrounding slashes.
	 *
	 * @param string $url The URL.
	 *
	 * @return string The path.
	 * @since 1.7.0
	 */
	private function site_path( string $url ): string {
		return $this->strip_base( $this->url_path( $url ), $this->url_path( home_url() ) );
	}

	/**
	 * The decoded path of a URL, without surrounding slashes.
	 *
	 * Decoded because a browser encodes a non-ASCII directory name and
	 * `home_url()` may not.
	 *
	 * @param string $url The URL.
	 *
	 * @return string The path.
	 * @since 1.7.0
	 */
	private function url_path( string $url ): string {
		return trim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
	}

	/**
	 * Remove a leading base path.
	 *
	 * @param string $path Path without surrounding slashes.
	 * @param string $base Base path without surrounding slashes, or an empty string.
	 *
	 * @return string The path relative to the base, or unchanged when it is not under it.
	 * @since 1.7.0
	 */
	private function strip_base( string $path, string $base ): string {
		return $base !== '' && str_starts_with( $path, $base . '/' ) ? substr( $path, strlen( $base ) + 1 ) : $path;
	}

	/**
	 * Flush rewrite rules if our rules are not registered.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function maybe_flush_rewrite_rules(): void {
		$rules_version = get_option( 'albert_rewrite_version', '' );

		// Flush rules if version doesn't match (new install or update).
		if ( ALBERT_VERSION !== $rules_version ) {
			flush_rewrite_rules();
			update_option( 'albert_rewrite_version', ALBERT_VERSION );
		}
	}

	/**
	 * Add rewrite rules for .well-known endpoints.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function add_rewrite_rules(): void {
		// OAuth Authorization Server Metadata (RFC 8414).
		add_rewrite_rule(
			'^\.well-known/oauth-authorization-server/?$',
			'index.php?albert_oauth_discovery=authorization-server',
			'top'
		);

		// OAuth Protected Resource Metadata (RFC 9728 / MCP spec).
		add_rewrite_rule(
			'^\.well-known/oauth-protected-resource/?$',
			'index.php?albert_oauth_discovery=protected-resource',
			'top'
		);

		// No rule for the path-insertion form: maybe_intercept_well_known() answers
		// it, because a stored rule would keep an old path when the site's URL or the
		// `albert/mcp/external_url` filter changes.
	}

	/**
	 * Add custom query vars.
	 *
	 * @param array<int, string> $vars Existing query vars.
	 *
	 * @return array<int, string> Modified query vars.
	 * @since 1.0.0
	 */
	public function add_query_vars( array $vars ): array {
		$vars[] = 'albert_oauth_discovery';
		return $vars;
	}

	/**
	 * Handle discovery request.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function handle_discovery_request(): void {
		$discovery = get_query_var( 'albert_oauth_discovery' );

		if ( ! $discovery ) {
			return;
		}

		// Send JSON response headers.
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: public, max-age=3600' );
		header( 'Access-Control-Allow-Origin: *' );

		if ( $discovery === 'protected-resource' ) {
			$metadata = $this->get_protected_resource_metadata();
		} else {
			$metadata = $this->get_authorization_server_metadata();
		}

		echo wp_json_encode( $metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}


	/**
	 * Get OAuth Protected Resource Metadata (RFC 9728).
	 *
	 * This tells MCP clients where to find the authorization server.
	 *
	 * @return array<string, mixed> The metadata array.
	 * @since 1.0.0
	 */
	public function get_protected_resource_metadata(): array {
		return ServerMetadata::protected_resource();
	}

	/**
	 * Get OAuth Authorization Server Metadata (RFC 8414).
	 *
	 * @return array<string, mixed> The metadata array.
	 * @since 1.0.0
	 */
	public function get_authorization_server_metadata(): array {
		return ServerMetadata::authorization_server();
	}

	/**
	 * Flush rewrite rules on activation.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public static function activate(): void {
		$instance = new self();
		$instance->add_rewrite_rules();
		flush_rewrite_rules();
	}

	/**
	 * Flush rewrite rules on deactivation.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public static function deactivate(): void {
		delete_option( 'albert_rewrite_version' );
		flush_rewrite_rules();
	}
}
