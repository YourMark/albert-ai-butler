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

		foreach ( [ 'edit_posts', 'list_users', 'manage_options', 'manage_woocommerce' ] as $capability ) {
			if ( user_can( $user, $capability ) ) {
				return false;
			}
		}

		return true;
	}
}
