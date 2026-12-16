<?php
/**
 * The error codes core gives an ability result that fails validation.
 *
 * @package Albert
 * @subpackage Support
 * @since      1.7.0
 */

namespace Albert\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Core's output validation error codes, old and new.
 *
 * WordPress 7.3 split `ability_invalid_output` into a schema mismatch and a
 * rejection by the `wp_ability_validate_output` filter. Albert raises the code
 * core would raise on the running version, so a logged or returned error reads
 * the same as core's own.
 *
 * @since 1.7.0
 */
final class OutputErrorCode {

	/**
	 * Before WordPress 7.3: any failed output validation.
	 *
	 * @since 1.7.0
	 */
	public const LEGACY = 'ability_invalid_output';

	/**
	 * WordPress 7.3+: the result does not match the output schema.
	 *
	 * @since 1.7.0
	 */
	public const SCHEMA_MISMATCH = 'ability_output_schema_mismatch';

	/**
	 * WordPress 7.3+: a `wp_ability_validate_output` filter returned false.
	 *
	 * @since 1.7.0
	 */
	public const REJECTED = 'ability_output_rejected';

	/**
	 * Every code core has used for a failed output validation.
	 *
	 * @since 1.7.0
	 */
	public const ALL = [ self::LEGACY, self::SCHEMA_MISMATCH, self::REJECTED ];

	/**
	 * The code core gives a result that does not match its schema.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function schema_mismatch(): string {
		return self::split() ? self::SCHEMA_MISMATCH : self::LEGACY;
	}

	/**
	 * The code core gives a result a validation filter rejected.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function rejected(): string {
		return self::split() ? self::REJECTED : self::LEGACY;
	}

	/**
	 * Whether this WordPress uses the 7.3 codes.
	 *
	 * Read from the version: the rename left nothing to feature-detect.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function split(): bool {
		return version_compare( get_bloginfo( 'version' ), '7.3-alpha', '>=' );
	}
}
