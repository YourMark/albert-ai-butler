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
	 * Option holding `item id => fingerprint`. Named for the build that called it ignoring.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const OPTION = 'albert_ignored_attention';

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

		foreach ( $raw as $id => $fingerprint ) {
			if ( is_string( $id ) && is_string( $fingerprint ) ) {
				$all[ $id ] = $fingerprint;
			}
		}

		return $all;
	}
}
