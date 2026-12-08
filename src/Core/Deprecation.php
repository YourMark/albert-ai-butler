<?php
/**
 * One ability's deprecation
 *
 * @package Albert
 * @subpackage Core
 * @since      1.7.0
 */

namespace Albert\Core;

defined( 'ABSPATH' ) || exit;

use Closure;

/**
 * Which ability replaces a deprecated one, since when, until when, and where.
 *
 * @since 1.7.0
 */
final class Deprecation {

	/**
	 * Whether the deprecation applies on this site, beyond the replacement being registered.
	 *
	 * @since 1.7.0
	 * @var Closure|null
	 */
	private readonly ?Closure $condition;

	/**
	 * Declare a deprecation.
	 *
	 * @param string        $replacement The ability to use instead.
	 * @param string        $since       The Albert version that deprecated it.
	 * @param string        $removal     The release that removes it, never a patch release.
	 * @param callable|null $condition   Whether it applies on this site, beyond the replacement being registered.
	 *
	 * @since 1.7.0
	 */
	public function __construct(
		public readonly string $replacement,
		public readonly string $since,
		public readonly string $removal,
		?callable $condition = null
	) {
		$this->condition = $condition !== null ? Closure::fromCallable( $condition ) : null;
	}

	/**
	 * Whether it applies here: the replacement is registered and the condition holds.
	 *
	 * Where it does not, the ability is not deprecated on this site.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function applies(): bool {
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $this->replacement ) ) {
			return false;
		}

		return $this->condition === null || (bool) ( $this->condition )();
	}
}
