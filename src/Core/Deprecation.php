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
 * By default a deprecation applies only where the replacement is registered
 * and the condition holds. With `$available_from` (such as "WordPress 7.2") it
 * is announced everywhere, and only steers to the replacement where that holds.
 *
 * @since 1.7.0
 */
final class Deprecation {

	/**
	 * Whether to steer to the replacement here, beyond it being registered.
	 *
	 * @since 1.7.0
	 * @var Closure|null
	 */
	private readonly ?Closure $condition;

	/**
	 * Declare a deprecation.
	 *
	 * @param string        $replacement    The ability to use instead.
	 * @param string        $since          The Albert version that deprecated it.
	 * @param string|null   $removal        The release that removes it, never a patch release; null while none is scheduled.
	 * @param callable|null $condition      Whether to steer to the replacement here, apart from it being registered.
	 * @param string|null   $available_from What brings the replacement where it is missing, such as "WordPress 7.2"; set it to announce the deprecation everywhere.
	 *
	 * @since 1.7.0
	 */
	public function __construct(
		public readonly string $replacement,
		public readonly string $since,
		public readonly ?string $removal = null,
		?callable $condition = null,
		public readonly ?string $available_from = null
	) {
		$this->condition = $condition !== null ? Closure::fromCallable( $condition ) : null;
	}

	/**
	 * When it goes, for an English sentence: "in Albert 2.1.0" or "in a future release".
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public function removal_phrase(): string {
		return $this->removal !== null ? 'in Albert ' . $this->removal : 'in a future release';
	}

	/**
	 * Whether the ability is announced as deprecated on this site.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function applies(): bool {
		return $this->available_from !== null || $this->steers();
	}

	/**
	 * Whether to point callers to the replacement here: it is registered and the condition holds.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function steers(): bool {
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $this->replacement ) ) {
			return false;
		}

		return $this->condition === null || (bool) ( $this->condition )();
	}

	/**
	 * Whether the replacement is still to come here, and nothing else stands in the way of it.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function awaits_replacement(): bool {
		if ( $this->available_from === null || ! function_exists( 'wp_has_ability' ) || wp_has_ability( $this->replacement ) ) {
			return false;
		}

		return $this->condition === null || (bool) ( $this->condition )();
	}

	/**
	 * What the assistant should use instead, as an English sentence; empty where nothing can be used yet.
	 *
	 * Only where it steers: a replacement still to come is the owner's news,
	 * and one that is registered but not steered to (an older Albert Premium, or
	 * a site that opted out) would bypass rules that do not apply to it.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public function advice(): string {
		return $this->steers() ? sprintf( 'Use %s instead.', $this->replacement ) : '';
	}
}
