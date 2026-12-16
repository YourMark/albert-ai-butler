<?php
/**
 * Wrong input to execute-ability, answered by Albert on every MCP Adapter version
 *
 * @package Albert
 * @subpackage MCP
 * @since      1.7.0
 */

namespace Albert\MCP;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Throwable;
use WP_Ability;

/**
 * Keeps an input error from ending an execute-ability call in its permission check.
 *
 * Since 0.7.2 the MCP Adapter validates the inner ability's input there, before
 * `mcp_adapter_pre_tool_call`. Albert's filters on that hook and on the result
 * then never run: {@see CoreExtensions\Extensions} cannot take its extra input
 * out, {@see DisabledAbilities} cannot say an ability is switched off, and
 * {@see ToolCallObserver} cannot name the accepted parameters.
 *
 * An input error is therefore answered as older adapters do: with the inner
 * ability's own permission check on the input as sent. Nothing runs on input
 * that is still wrong: `WP_Ability::execute()` validates it, and checks
 * permission, again.
 *
 * @since 1.7.0
 */
class InputErrors implements Hookable {

	/**
	 * The meta-tool that runs another ability.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const EXECUTE_TOOL = 'mcp-adapter/execute-ability';

	/**
	 * The codes core gives input it refuses.
	 *
	 * @since 1.7.0
	 * @var array<int, string>
	 */
	private const CODES = [ 'ability_invalid_input', 'ability_missing_input_schema' ];

	/**
	 * Register the hook.
	 *
	 * First, so every other filter, the loggers included, sees the permission
	 * result an older adapter would give.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'wp_ability_permission_result', [ $this, 'check_permission_instead' ], PHP_INT_MIN, 3 );
	}

	/**
	 * Replace an input error from execute-ability's permission check with the inner ability's permission.
	 *
	 * @param mixed  $permission   The permission result.
	 * @param string $ability_name The ability checked.
	 * @param mixed  $input        Its input.
	 *
	 * @return mixed The inner ability's permission result, or the result unchanged.
	 * @since 1.7.0
	 */
	public function check_permission_instead( mixed $permission, string $ability_name, mixed $input = null ): mixed {
		if ( $ability_name !== self::EXECUTE_TOOL || ! is_wp_error( $permission ) || ! in_array( $permission->get_error_code(), self::CODES, true ) ) {
			return $permission;
		}

		$inner = is_array( $input ) && is_string( $input['ability_name'] ?? null ) ? $input['ability_name'] : '';
		if ( $inner === '' || $inner === self::EXECUTE_TOOL || ! wp_has_ability( $inner ) ) {
			return $permission;
		}

		$ability = wp_get_ability( $inner );
		if ( ! $ability instanceof WP_Ability ) {
			return $permission;
		}

		try {
			return $ability->check_permissions( $input['parameters'] ?? [] );
		} catch ( Throwable ) {
			// A callback may not survive input of the wrong type; the input error stands.
			return $permission;
		}
	}
}
