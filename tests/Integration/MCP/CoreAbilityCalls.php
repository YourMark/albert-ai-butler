<?php
/**
 * Calls to core's abilities the way the MCP adapter makes them.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use WP\MCP\Abilities\DiscoverAbilitiesAbility;
use WP\MCP\Abilities\ExecuteAbilityAbility;
use WP\MCP\Abilities\GetAbilityInfoAbility;
use WP\MCP\Core\McpServer;

/**
 * Registers WordPress 7.2's user and content queries and calls them through the adapter's hooks.
 *
 * Each call goes the way the adapter sends it: `mcp_adapter_pre_tool_call`,
 * the meta-tool's callback, then `mcp_adapter_tool_call_result`.
 */
trait CoreAbilityCalls {

	/**
	 * Abilities registered here, to remove afterwards.
	 *
	 * @var list<string>
	 */
	private array $registered = [];

	/**
	 * What each core class registered here: one class may register more than one ability.
	 *
	 * @var array<string, list<string>>
	 */
	private array $by_class = [];

	/**
	 * Execute-ability arguments.
	 *
	 * @param string               $ability    The ability.
	 * @param array<string, mixed> $parameters Its input.
	 *
	 * @return array<string, mixed>
	 */
	private function execute_args( string $ability, array $parameters ): array {
		return [
			'ability_name' => $ability,
			'parameters'   => $parameters,
		];
	}

	/**
	 * Call an ability through execute-ability as the adapter does.
	 *
	 * @param string               $ability    The ability.
	 * @param array<string, mixed> $parameters Its input.
	 * @param string               $server_id  The server's id.
	 *
	 * @return mixed The meta-tool result, or the WP_Error the pre-call filter returned.
	 */
	private function call( string $ability, array $parameters, string $server_id ): mixed {
		$server = $this->server( $server_id );
		$args   = apply_filters( 'mcp_adapter_pre_tool_call', $this->execute_args( $ability, $parameters ), 'mcp-adapter-execute-ability', null, $server );
		if ( is_wp_error( $args ) ) {
			return $args;
		}

		return apply_filters( 'mcp_adapter_tool_call_result', ExecuteAbilityAbility::execute( $args ), $args, 'mcp-adapter-execute-ability', null, $server );
	}

	/**
	 * Get-ability-info as the adapter returns it.
	 *
	 * @param string $ability   The ability.
	 * @param string $server_id The server's id.
	 *
	 * @return array<string, mixed>
	 */
	private function info( string $ability, string $server_id ): array {
		$args = [ 'ability_name' => $ability ];

		return apply_filters( 'mcp_adapter_tool_call_result', GetAbilityInfoAbility::execute( $args ), $args, 'mcp-adapter-get-ability-info', null, $this->server( $server_id ) );
	}

	/**
	 * Discover-abilities as the adapter returns it.
	 *
	 * @param string $server_id The server's id.
	 *
	 * @return array<string, mixed>
	 */
	private function discover( string $server_id ): array {
		return apply_filters( 'mcp_adapter_tool_call_result', DiscoverAbilitiesAbility::execute( [] ), [], 'mcp-adapter-discover-abilities', null, $this->server( $server_id ) );
	}

	/**
	 * A server with the given id.
	 *
	 * @param string $id Server id.
	 *
	 * @return McpServer
	 */
	private function server( string $id ): McpServer {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( $id );

		return $server;
	}

	/**
	 * Whether a closure, as the extensions add, is hooked on an action.
	 *
	 * @param string $hook The action.
	 *
	 * @return bool
	 */
	private function has_closure( string $hook ): bool {
		global $wp_filter;

		foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $callback['function'] instanceof \Closure ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Register core's two queries, which the test suite unhooks.
	 *
	 * @return void
	 */
	private function register_core(): void {
		$this->during(
			'wp_abilities_api_categories_init',
			static function (): void {
				foreach ( [ 'user', 'content' ] as $slug ) {
					if ( ! wp_has_ability_category( $slug ) ) {
						wp_register_ability_category(
							$slug,
							[
								'label'       => ucfirst( $slug ),
								'description' => 'Test category.',
							]
						);
					}
				}
			}
		);

		$this->reregister( 'core/users-query', 'WP_Abilities_Users' );
		$this->reregister( 'core/content-query', 'WP_Abilities_Content' );
	}

	/**
	 * Register one of core's classes afresh.
	 *
	 * @param string $id         The ability it registers.
	 * @param string $core_class The core class.
	 *
	 * @return void
	 */
	private function reregister( string $id, string $core_class ): void {
		// From 7.3 a class registers siblings too (core/content-create, core/user-create); a second register() would collide with them.
		$family = substr( $id, 0, (int) strrpos( $id, '-' ) + 1 );
		foreach ( array_keys( wp_get_abilities() ) as $name ) {
			if ( $name === $id || str_starts_with( $name, $family ) || in_array( $name, $this->by_class[ $core_class ] ?? [], true ) ) {
				wp_unregister_ability( $name );
			}
		}

		$this->during(
			'wp_abilities_api_init',
			function () use ( $id, $core_class ): void {
				$before = array_keys( wp_get_abilities() );
				( new $core_class() )->register();
				$added                         = array_values( array_diff( array_keys( wp_get_abilities() ), $before ) );
				$this->by_class[ $core_class ] = array_values( array_unique( array_merge( $this->by_class[ $core_class ] ?? [], $added ) ) );
				$this->registered              = array_values( array_unique( array_merge( $this->registered, $added, [ $id ] ) ) );
			}
		);
	}

	/**
	 * Run a callback while the given one-shot action reports as in progress.
	 *
	 * @param string   $action   Action name.
	 * @param callable $callback What to run.
	 *
	 * @return void
	 */
	private function during( string $action, callable $callback ): void {
		global $wp_current_filter;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP core's own abilities tests use this pattern.
		$wp_current_filter[] = $action;

		try {
			$callback();
		} finally {
			array_pop( $wp_current_filter );
		}
	}
}
