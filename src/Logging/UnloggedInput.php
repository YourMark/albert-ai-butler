<?php
/**
 * Input that never reaches an activity log
 *
 * @package Albert
 * @subpackage Logging
 * @since      1.7.0
 */

namespace Albert\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * Masks input keys that may hold personal data before observers see the input.
 *
 * A user search term is often a name or an email address. The ability needs
 * it; a log row kept for weeks does not. Applied wherever Albert hands input to
 * observers: `albert/abilities/invoked`, `albert/abilities/after_execute` and
 * `albert/logging/ability_failed`. Albert Premium 1.0.0 logs from core's
 * `wp_after_execute_ability`, which this cannot reach.
 *
 * @since 1.7.0
 */
final class UnloggedInput {

	/**
	 * Input paths masked per ability; a dot reaches into an object, as `where.search`.
	 *
	 * Core's user query is listed for the search Albert's MCP layer adds, and
	 * for one core may ship itself.
	 *
	 * @since 1.7.0
	 * @var array<string, list<string>>
	 */
	public const KEYS = [
		'albert/find-users'         => [ 'search' ],
		'albert/find-comments'      => [ 'search' ],
		'albert/woo-find-customers' => [ 'search' ],
		'core/users-query'          => [ 'where.search' ],
	];

	/**
	 * What a masked value becomes, as for sensitive output.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const MASK = '[redacted]';

	/**
	 * The adapter's meta-tool that carries another ability's input in `parameters`.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const EXECUTE_TOOL = 'mcp-adapter/execute-ability';

	/**
	 * The input with the ability's unlogged keys masked.
	 *
	 * @param string $ability_name The ability.
	 * @param mixed  $input        Its input.
	 *
	 * @return mixed
	 * @since 1.7.0
	 */
	public static function mask( string $ability_name, mixed $input ): mixed {
		// Observers of the meta-tool see the inner ability's input too.
		if ( $ability_name === self::EXECUTE_TOOL && is_array( $input ) && is_string( $input['ability_name'] ?? null ) && is_array( $input['parameters'] ?? null ) ) {
			$input['parameters'] = self::mask( $input['ability_name'], $input['parameters'] );

			return $input;
		}

		if ( ! is_array( $input ) || ! isset( self::KEYS[ $ability_name ] ) ) {
			return $input;
		}

		foreach ( self::KEYS[ $ability_name ] as $path ) {
			$input = self::mask_path( $input, explode( '.', $path ) );
		}

		return $input;
	}

	/**
	 * Mask the value at a path, if it is there and not empty.
	 *
	 * @param array<mixed> $input The input, or an object in it.
	 * @param list<string> $keys  The path's keys.
	 *
	 * @return array<mixed>
	 * @since 1.7.0
	 */
	private static function mask_path( array $input, array $keys ): array {
		$key = array_shift( $keys );
		if ( $key === null || ! isset( $input[ $key ] ) ) {
			return $input;
		}

		if ( $keys !== [] ) {
			if ( is_array( $input[ $key ] ) ) {
				$input[ $key ] = self::mask_path( $input[ $key ], $keys );
			}

			return $input;
		}

		if ( $input[ $key ] !== '' ) {
			$input[ $key ] = self::MASK;
		}

		return $input;
	}
}
