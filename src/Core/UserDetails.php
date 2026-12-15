<?php
/**
 * Whose personal details an ability may show.
 *
 * @package Albert
 * @subpackage Core
 * @since      1.7.0
 */

namespace Albert\Core;

defined( 'ABSPATH' ) || exit;

use WP_User;

/**
 * One rule for every ability that returns a user's login, email or address.
 *
 * `list_users` alone is not enough: a shop manager and a site administrator on
 * a network both have it, and may not edit the administrators above them.
 * WordPress's REST API and its own user query draw the same line.
 *
 * @since 1.7.0
 */
final class UserDetails {

	/**
	 * Any of these makes someone a person who works on the site, not only a buyer.
	 *
	 * Not `upload_files`: some shops let customers upload a photo.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	private const STAFF_CAPABILITIES = [
		'edit_posts',
		'edit_pages',
		'edit_products',
		'edit_shop_orders',
		'view_woocommerce_reports',
		'manage_woocommerce',
		'manage_categories',
		'moderate_comments',
		'edit_theme_options',
		'list_users',
		'edit_users',
		'manage_options',
	];

	/**
	 * The columns a search may read for a caller who may not edit everyone.
	 *
	 * Not the nicename: unless someone set it, it is the login.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	public const SEARCH_COLUMNS = [ 'ID', 'display_name' ];

	/**
	 * Whether the current user may see this user's details: their own, or of someone they may edit.
	 *
	 * @param WP_User $user The user to show.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function visible( WP_User $user ): bool {
		return current_user_can( 'edit_user', $user->ID );
	}

	/**
	 * Whether the current user may see the details of everyone on the site.
	 *
	 * WooCommerce gives a shop manager `edit_users` for customers alone, and keeps
	 * administrators from anyone else whatever their capabilities. So this also
	 * asks about a real administrator.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function all_visible(): bool {
		if ( ! current_user_can( 'list_users' ) ) {
			return false;
		}

		if ( is_multisite() ) {
			return current_user_can( 'manage_network_users' );
		}

		if ( ! current_user_can( 'edit_users' ) || ! current_user_can( 'promote_users' ) ) {
			return false;
		}

		$others = get_users(
			[
				'role'    => 'administrator',
				'exclude' => [ get_current_user_id() ],
				'number'  => 1,
				'fields'  => 'ID',
			]
		);

		return $others === [] || current_user_can( 'edit_user', (int) $others[0] );
	}

	/**
	 * The name to show for someone whose details are withheld.
	 *
	 * The display name is public, it stands under what someone writes. But
	 * WordPress fills it with the login when no name was given.
	 *
	 * @param WP_User $user The user.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function public_name( WP_User $user ): string {
		$name = $user->display_name;

		if ( $name === '' || str_contains( $name, '@' ) || strcasecmp( $name, $user->user_login ) === 0 ) {
			return sprintf( 'User #%d', $user->ID );
		}

		return $name;
	}

	/**
	 * Whether the current user may see this user's details as a customer of the shop.
	 *
	 * Wider than {@see self::visible()}, because a shop manager needs a buyer's
	 * address whatever their role. Not of someone who works on the site.
	 *
	 * @param WP_User $user The customer to show.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function visible_as_customer( WP_User $user ): bool {
		if ( self::visible( $user ) ) {
			return true;
		}

		foreach ( self::STAFF_CAPABILITIES as $capability ) {
			if ( user_can( $user, $capability ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The roles of people who work on the site, to leave out of a customer search.
	 *
	 * @return list<string> Role slugs, never `customer`.
	 * @since 1.7.0
	 */
	public static function staff_roles(): array {
		$roles = [];

		foreach ( wp_roles()->roles as $slug => $role ) {
			if ( $slug !== 'customer' && array_intersect( self::STAFF_CAPABILITIES, array_keys( array_filter( $role['capabilities'] ) ) ) !== [] ) {
				$roles[] = (string) $slug;
			}
		}

		return $roles;
	}
}
