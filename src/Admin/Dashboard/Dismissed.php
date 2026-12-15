<?php
/**
 * Warnings the site dismissed
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * Site-wide record of dismissed warnings, each with the fingerprint of the state it was dismissed in.
 *
 * For the whole site, not per user: dismissing a warning is a decision about
 * the site. No time limit either: a dismissed warning returns only when its
 * fingerprint changes, because then there is something new to decide.
 *
 * @since 1.7.0
 */
final class Dismissed {

	/**
	 * Option holding `item id => fingerprint`.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const OPTION = 'albert_dismissed_attention_site';

	/**
	 * Option holding pre-1.7.0 dismissals as `item id => dismissed at`, until each is adopted.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const LEGACY_OPTION = 'albert_dismissed_attention_legacy';

	/**
	 * How long a pre-1.7.0 dismissal held, in days.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	private const LEGACY_DAYS = 90;

	/**
	 * The item's state fingerprint.
	 *
	 * The item's own `fingerprint`, else a hash of title and detail. Built-in
	 * items pass their own, because a title is translated and would differ per
	 * administrator's language.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return string
	 */
	public static function fingerprint( array $item ): string {
		$own = $item['fingerprint'] ?? null;

		if ( is_scalar( $own ) && (string) $own !== '' ) {
			return (string) $own;
		}

		$title  = is_scalar( $item['title'] ?? null ) ? (string) $item['title'] : '';
		$detail = is_scalar( $item['detail'] ?? null ) ? (string) $item['detail'] : '';

		return md5( $title . "\n" . $detail );
	}

	/**
	 * Whether the item was dismissed in the state it is in now.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return bool
	 */
	public static function is_dismissed( array $item ): bool {
		$id = (string) ( $item['id'] ?? '' );

		return $id !== '' && ( self::all()[ $id ] ?? null ) === self::fingerprint( $item );
	}

	/**
	 * Dismiss an item in its current state.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return void
	 */
	public static function dismiss( array $item ): void {
		$id = (string) ( $item['id'] ?? '' );

		if ( $id === '' ) {
			return;
		}

		$all        = self::all();
		$all[ $id ] = self::fingerprint( $item );

		update_option( self::OPTION, $all, false );
	}

	/**
	 * Take a dismissal back, for Undo.
	 *
	 * @since 1.7.0
	 *
	 * @param string $id Item id.
	 *
	 * @return bool Whether there was one to take back.
	 */
	public static function restore( string $id ): bool {
		$all = self::all();

		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}

		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );

		return true;
	}

	/**
	 * Dismiss, in their current state, the items a pre-1.7.0 dismissal still covers.
	 *
	 * The upgrade could not fingerprint them, so each is adopted the first
	 * time it is current. A dismissal that lapsed since is dropped, as 1.6.0
	 * would have shown the item again by then.
	 *
	 * @since 1.7.0
	 *
	 * @param array<int, array<string, mixed>> $items Current dismissible items.
	 *
	 * @return void
	 */
	public static function adopt_legacy( array $items ): void {
		$legacy = get_option( self::LEGACY_OPTION, [] );

		if ( ! is_array( $legacy ) || $legacy === [] ) {
			return;
		}

		$cutoff    = time() - ( self::LEGACY_DAYS * DAY_IN_SECONDS );
		$remaining = array_filter( $legacy, static fn( $when ): bool => is_numeric( $when ) && (int) $when > $cutoff );

		foreach ( $items as $item ) {
			$id = (string) ( $item['id'] ?? '' );

			if ( isset( $remaining[ $id ] ) ) {
				self::dismiss( $item );
				unset( $remaining[ $id ] );
			}
		}

		if ( $remaining === [] ) {
			delete_option( self::LEGACY_OPTION );
		} elseif ( count( $remaining ) !== count( $legacy ) ) {
			update_option( self::LEGACY_OPTION, $remaining, false );
		}
	}

	/**
	 * Every dismissed item, as `id => fingerprint`.
	 *
	 * @since 1.7.0
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION, [] );

		if ( ! is_array( $raw ) ) {
			return [];
		}

		$all = [];

		// PHP stores a numeric id such as '123' as an int key; it is still an id.
		foreach ( $raw as $id => $fingerprint ) {
			if ( is_string( $fingerprint ) ) {
				$all[ (string) $id ] = $fingerprint;
			}
		}

		return $all;
	}
}
