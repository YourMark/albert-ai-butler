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
 * Where `$covers` does not hold, it is not deprecated at all. It steers only
 * to a replacement switched on for assistants.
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
	 * Whether the replacement does this ability's job here at all.
	 *
	 * @since 1.7.0
	 * @var Closure|null
	 */
	private readonly ?Closure $covers;

	/**
	 * Declare a deprecation.
	 *
	 * @param string        $replacement    The ability to use instead.
	 * @param string        $since          The Albert version that deprecated it.
	 * @param string|null   $removal        The release that removes it, never a patch release; null while none is scheduled.
	 * @param callable|null $condition      Whether to steer to the replacement here, apart from it being registered.
	 * @param string|null   $available_from What brings the replacement where it is missing, such as "WordPress 7.2"; set it to announce the deprecation everywhere.
	 * @param bool          $extended       Whether the replacement does the job only as Albert's MCP connection extends it.
	 * @param callable|null $covers         Whether the replacement does the job here, such as for this user; where not, nothing is deprecated.
	 *
	 * @since 1.7.0
	 */
	public function __construct(
		public readonly string $replacement,
		public readonly string $since,
		public readonly ?string $removal = null,
		?callable $condition = null,
		public readonly ?string $available_from = null,
		public readonly bool $extended = false,
		?callable $covers = null
	) {
		$this->condition = $condition !== null ? Closure::fromCallable( $condition ) : null;
		$this->covers    = $covers !== null ? Closure::fromCallable( $covers ) : null;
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
		return $this->covers() && ( $this->available_from !== null || $this->steers() );
	}

	/**
	 * Whether to point callers to the replacement here: it is registered, switched on, and the conditions hold.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function steers(): bool {
		return $this->registered() && self::switched_on( $this->replacement ) && $this->holds();
	}

	/**
	 * Whether the replacement is still to come here, and nothing else stands in the way of it.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function awaits_replacement(): bool {
		return $this->available_from !== null && function_exists( 'wp_has_ability' ) && ! $this->registered() && $this->holds();
	}

	/**
	 * Whether only the owner's switch keeps the assistant from the replacement.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function awaits_switch(): bool {
		return $this->registered() && ! self::switched_on( $this->replacement ) && $this->holds();
	}

	/**
	 * Whether the replacement does this ability's job here.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private function covers(): bool {
		return $this->covers === null || (bool) ( $this->covers )();
	}

	/**
	 * Whether the replacement covers the job and the condition holds.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private function holds(): bool {
		return $this->covers() && ( $this->condition === null || (bool) ( $this->condition )() );
	}

	/**
	 * Whether the replacement is registered.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private function registered(): bool {
		return function_exists( 'wp_has_ability' ) && wp_has_ability( $this->replacement );
	}

	/**
	 * Whether assistants connected through Albert may use an ability.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function switched_on( string $ability_id ): bool {
		return AbilitiesState::is_enabled( $ability_id );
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
		if ( ! $this->steers() ) {
			return '';
		}

		return $this->extended
			? sprintf( 'Use %s instead, as Albert\'s MCP connection offers it.', $this->replacement )
			: sprintf( 'Use %s instead.', $this->replacement );
	}
}
