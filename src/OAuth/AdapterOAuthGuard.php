<?php
/**
 * Guard against the MCP Adapter's OAuth server
 *
 * @package Albert
 * @subpackage OAuth
 * @since      1.7.0
 */

namespace Albert\OAuth;

defined( 'ABSPATH' ) || exit;

use Albert\Core\Plugin;

/**
 * Keeps the MCP Adapter plugin's OAuth server off and Albert's routes out of it.
 *
 * WordPress/mcp-adapter#437 (unmerged; hook names may change) adds that server.
 * Its discovery documents would answer for Albert's issuer, so assistants could
 * no longer sign in to Albert. Registered from the main plugin file because the
 * adapter asks on `plugins_loaded`, and load order must not decide. See #174.
 *
 * @since 1.7.0
 */
class AdapterOAuthGuard {

	/**
	 * Whether the guard switched the adapter's server off on this request.
	 *
	 * @since 1.7.0
	 * @var bool
	 */
	private static bool $switched_off = false;

	/**
	 * Add the filters.
	 *
	 * The switch runs early, so a site that turns the adapter's server on with
	 * its own `oauth_server_enabled` filter still can.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function register(): void {
		add_filter( 'oauth_server_enabled', [ self::class, 'keep_disabled' ], 1 );
		add_filter( 'oauth_server_enabled', [ self::class, 'note_outcome' ], PHP_INT_MAX );
		add_filter( 'oauth_server_protected_resources', [ self::class, 'drop_albert_routes' ], PHP_INT_MAX );
		add_filter( 'site_status_tests', [ self::class, 'add_site_health_test' ] );
	}

	/**
	 * Switch the adapter's OAuth server off unless the site asks for it.
	 *
	 * Site-wide: other MCP servers on the site lose it too. Narrower guards
	 * cannot stop its discovery documents answering for Albert's issuer.
	 *
	 * @param mixed $enabled Whether the adapter's server runs.
	 *
	 * @return mixed False unless the site opted out of the guard.
	 * @since 1.7.0
	 */
	public static function keep_disabled( mixed $enabled ): mixed {
		/**
		 * Filters whether Albert switches off the MCP Adapter plugin's OAuth server.
		 *
		 * Return false to let it run next to Albert's. Assistants then can no
		 * longer sign in to Albert: the adapter answers every
		 * `/.well-known/oauth-authorization-server` request, Albert's included.
		 * Tokens Albert already issued keep working, as the adapter only reads
		 * its own (`wpoa_at_`).
		 *
		 * @since 1.7.0
		 *
		 * @param bool $disable Whether to switch it off. Default true.
		 */
		if ( ! apply_filters( 'albert/oauth/disable_adapter_oauth_server', true ) ) {
			return $enabled;
		}

		self::$switched_off = (bool) $enabled;

		return false;
	}

	/**
	 * Forget the switch when a later filter turned the server back on.
	 *
	 * @param mixed $enabled The final answer.
	 *
	 * @return mixed Unchanged.
	 * @since 1.7.0
	 */
	public static function note_outcome( mixed $enabled ): mixed {
		if ( $enabled ) {
			self::$switched_off = false;
		}

		return $enabled;
	}

	/**
	 * Tell the owner in Site Health, only when the adapter asked and the guard said no.
	 *
	 * @param mixed $tests Registered Site Health tests.
	 *
	 * @return mixed Tests with Albert's note added.
	 * @since 1.7.0
	 */
	public static function add_site_health_test( mixed $tests ): mixed {
		if ( ! self::$switched_off || ! is_array( $tests ) ) {
			return $tests;
		}

		$tests['direct']['albert_adapter_oauth_server'] = [
			'label' => __( 'MCP Adapter sign-in', 'albert-ai-butler' ),
			'test'  => [ self::class, 'site_health_result' ],
		];

		return $tests;
	}

	/**
	 * The Site Health note.
	 *
	 * Good, not recommended: the switch is what keeps sign-in working, and the
	 * owner has nothing to do.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public static function site_health_result(): array {
		return [
			'label'       => __( 'Albert has switched off the MCP Adapter plugin&#8217;s sign-in', 'albert-ai-butler' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Albert', 'albert-ai-butler' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html__( 'The MCP Adapter plugin has its own OAuth sign-in, which would take over Albert&#8217;s and stop assistants connecting to Albert. Albert switches it off for the whole site, so other MCP servers on this site cannot use it to sign in either. Assistants connected to Albert are not affected.', 'albert-ai-butler' ) . '</p>'
				. '<p>' . sprintf(
					/* translators: %s: filter name */
					esc_html__( 'A developer can let it run with the %s filter, but assistants then can no longer sign in to Albert.', 'albert-ai-butler' ),
					'<code>albert/oauth/disable_adapter_oauth_server</code>'
				) . '</p>',
			'test'        => 'albert_adapter_oauth_server',
		];
	}

	/**
	 * Keep Albert's routes out of the adapter's protected resources.
	 *
	 * Albert answers its own 401s and checks its own tokens.
	 *
	 * @param mixed $routes REST routes the adapter protects.
	 *
	 * @return mixed The routes without Albert's.
	 * @since 1.7.0
	 */
	public static function drop_albert_routes( mixed $routes ): mixed {
		if ( ! is_array( $routes ) ) {
			return $routes;
		}

		$prefix = '/' . Plugin::rest_namespace() . '/';

		return array_values(
			array_filter(
				$routes,
				static fn( $route ): bool => ! is_string( $route ) || ! str_starts_with( '/' . ltrim( $route, '/' ), $prefix )
			)
		);
	}
}
