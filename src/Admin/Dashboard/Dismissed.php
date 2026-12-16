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
 * A fingerprint is a string, or a set: a list of strings, such as the ids of
 * the abilities a warning covers. A set returns only when something enters it
 * that the dismissal did not cover; one leaving narrows the dismissal, so it
 * returns when it comes back. See {@see self::narrow()}.
 *
 * @since 1.7.0
 */
final class Dismissed {

	/**
	 * Option holding `item id => fingerprint or set`.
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
		$set = self::fingerprint_set( $item );

		if ( $set !== null ) {
			return implode( ',', $set );
		}

		$own = $item['fingerprint'] ?? null;

		if ( is_scalar( $own ) && (string) $own !== '' ) {
			return (string) $own;
		}

		$title  = is_scalar( $item['title'] ?? null ) ? (string) $item['title'] : '';
		$detail = is_scalar( $item['detail'] ?? null ) ? (string) $item['detail'] : '';

		return md5( $title . "\n" . $detail );
	}

	/**
	 * The item's fingerprint set, sorted and unique, or null when its fingerprint is not a set.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return array<int, string>|null
	 */
	public static function fingerprint_set( array $item ): ?array {
		$own = $item['fingerprint'] ?? null;

		return is_array( $own ) ? self::normalize_set( $own ) : null;
	}

	/**
	 * Whether the item was dismissed in the state it is in now.
	 *
	 * A set counts as dismissed while everything in it was in the dismissed set.
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return bool
	 */
	public static function is_dismissed( array $item ): bool {
		$id = (string) ( $item['id'] ?? '' );

		if ( $id === '' ) {
			return false;
		}

		$stored = self::all()[ $id ] ?? null;
		$set    = self::fingerprint_set( $item );

		if ( $set !== null ) {
			return is_array( $stored ) && array_diff( $set, $stored ) === [];
		}

		return $stored === self::fingerprint( $item );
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
		$all[ $id ] = self::fingerprint_set( $item ) ?? self::fingerprint( $item );

		update_option( self::OPTION, $all, false );
	}

	/**
	 * Narrow each dismissed set to what is still in it, so what left and comes back returns the warning.
	 *
	 * A set dismissal whose item is not current at all is dropped. Only for
	 * set fingerprints, so use them for conditions that hold for the whole
	 * site, not for one user. String fingerprints are left as they are.
	 *
	 * @since 1.7.0
	 *
	 * @param array<int, array<string, mixed>> $items Every current item, dismissed or not.
	 *
	 * @return void
	 */
	public static function narrow( array $items ): void {
		$all     = self::all();
		$current = [];

		foreach ( $items as $item ) {
			$set = self::fingerprint_set( $item );

			if ( $set !== null ) {
				$current[ (string) ( $item['id'] ?? '' ) ] = $set;
			}
		}

		$narrowed = $all;

		foreach ( $all as $id => $stored ) {
			if ( ! is_array( $stored ) ) {
				continue;
			}

			if ( ! isset( $current[ $id ] ) ) {
				unset( $narrowed[ $id ] );
				continue;
			}

			$narrowed[ $id ] = array_values( array_intersect( $stored, $current[ $id ] ) );
		}

		if ( $narrowed !== $all ) {
			update_option( self::OPTION, $narrowed, false );
		}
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
	 * Every dismissed item, as `id => fingerprint` or `id => set`.
	 *
	 * @since 1.7.0
	 *
	 * @return array<string, string|array<int, string>>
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
			} elseif ( is_array( $fingerprint ) ) {
				$all[ (string) $id ] = self::normalize_set( $fingerprint );
			}
		}

		return $all;
	}

	/**
	 * The strings in a set, sorted and unique.
	 *
	 * @param array<mixed> $set Raw set.
	 *
	 * @return array<int, string>
	 * @since 1.7.0
	 */
	private static function normalize_set( array $set ): array {
		$set = array_unique( array_map( 'strval', array_filter( $set, 'is_scalar' ) ) );
		sort( $set );

		return $set;
	}
}
