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
 * Which ability replaces a deprecated one, since when, and where.
 *
 * Nothing is deprecated where `$covers` does not hold. Without `$wordpress`
 * it applies where the replacement is registered and the condition holds,
 * switched on or not, so the owner can switch to it; with it (such as "7.2")
 * it is also announced before that WordPress version, and on that version
 * wherever the replacement is registered, blocked or not. Either way the
 * assistant is pointed to the replacement only once it is on ({@see self::steers()}). Removal is never scheduled here:
 * the changelog announces it a minor release ahead.
 *
 * @since 1.7.0
 */
final class Deprecation {

	/**
	 * The replacement is ready: point the assistant and the owner to it.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const USE = 'use';

	/**
	 * Only the owner's switch keeps the assistant from the replacement.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const SWITCH_ON = 'switch_on';

	/**
	 * The replacement comes with a WordPress update.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const UPCOMING = 'upcoming';

	/**
	 * Announced, with nothing to point to.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const NONE = 'none';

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
	 * Whether the replacement, once switched on, can take this ability's place here.
	 *
	 * @since 1.7.0
	 * @var Closure|null
	 */
	private readonly ?Closure $ready;

	/**
	 * Declare a deprecation.
	 *
	 * @param string        $replacement The ability to use instead.
	 * @param string        $since       The Albert version that deprecated it.
	 * @param callable|null $condition   Whether to steer to the replacement here, apart from it being registered and switched on.
	 * @param string|null   $wordpress   The WordPress version that brings the replacement, such as "7.2"; set it to announce the deprecation before then.
	 * @param bool          $extended    Whether the replacement does the job only as Albert's MCP connection extends it.
	 * @param callable|null $covers      Whether the replacement does the job here; where not, nothing is deprecated.
	 * @param bool          $per_user    Whether `$covers` depends on the current user, so a judgement for the whole site leaves it out.
	 * @param callable|null $ready       Whether the replacement, switched on, can take this ability's place yet; while not, the owner is asked to switch, as when it is off.
	 *
	 * @since 1.7.0
	 */
	public function __construct(
		public readonly string $replacement,
		public readonly string $since,
		?callable $condition = null,
		public readonly ?string $wordpress = null,
		public readonly bool $extended = false,
		?callable $covers = null,
		public readonly bool $per_user = false,
		?callable $ready = null
	) {
		$this->condition = $condition !== null ? Closure::fromCallable( $condition ) : null;
		$this->covers    = $covers !== null ? Closure::fromCallable( $covers ) : null;
		$this->ready     = $ready !== null ? Closure::fromCallable( $ready ) : null;
	}

	/**
	 * Whether the ability is announced as deprecated on this site.
	 *
	 * @param bool $site Judge for the whole site: a `$covers` check that depends on the current user is skipped.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function applies( bool $site = false ): bool {
		if ( ! $this->covers( $site ) ) {
			return false;
		}
		if ( $this->wordpress === null ) {
			return in_array( $this->state( $site ), [ self::USE, self::SWITCH_ON ], true );
		}

		// From that version on, a replacement the site does not have is no reason to phase anything out.
		return $this->registered() || ! is_wp_version_compatible( $this->wordpress );
	}

	/**
	 * Where this site stands: one of {@see self::USE}, {@see self::SWITCH_ON}, {@see self::UPCOMING} or {@see self::NONE}.
	 *
	 * @param bool $site Judge for the whole site: a `$covers` check that depends on the current user is skipped.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public function state( bool $site = false ): string {
		if ( ! $this->holds( $site ) ) {
			return self::NONE;
		}
		if ( $this->registered() ) {
			return AbilitiesState::is_enabled( $this->replacement ) && $this->ready() ? self::USE : self::SWITCH_ON;
		}

		return $this->wordpress !== null && function_exists( 'wp_has_ability' ) && ! is_wp_version_compatible( $this->wordpress ) ? self::UPCOMING : self::NONE;
	}

	/**
	 * Whether the replacement can take this ability's place yet, apart from being switched on.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function ready(): bool {
		return $this->ready === null || (bool) ( $this->ready )();
	}

	/**
	 * Whether to point the assistant to the replacement here.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function steers(): bool {
		return $this->state() === self::USE;
	}

	/**
	 * What the assistant should use instead, as an English sentence; empty where it cannot use anything yet.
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

	/**
	 * Whether the replacement does this ability's job here.
	 *
	 * @param bool $site Judge for the whole site.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private function covers( bool $site = false ): bool {
		return $this->covers === null || ( $site && $this->per_user ) || (bool) ( $this->covers )();
	}

	/**
	 * Whether the replacement covers the job and the condition holds.
	 *
	 * @param bool $site Judge for the whole site.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private function holds( bool $site = false ): bool {
		return $this->covers( $site ) && ( $this->condition === null || (bool) ( $this->condition )() );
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
}
