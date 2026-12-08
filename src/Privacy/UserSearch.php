<?php
/**
 * How a user search may use email addresses under privacy mode
 *
 * @package Albert
 * @subpackage Privacy
 * @since      1.7.0
 */

namespace Albert\Privacy;

defined( 'ABSPATH' ) || exit;

use Albert\OAuth\Server\ConnectionContext;
use WP_User_Query;

/**
 * Decides which columns an assistant's user search reads, by privacy mode.
 *
 * - Off: as WordPress's own search, partial email included.
 * - Balanced: an email address matches only whole (exact, case-insensitive),
 *   so a fragment such as "@gmail.com" cannot list a domain's users.
 * - Strict: never the email column; names and usernames only, and a term
 *   with an `@` finds nobody.
 *
 * A restricted term with an `@` is never matched partially, in any column.
 *
 * Applies on calls over an Albert connection, where privacy mode masks the
 * result too. Every other caller searches as WordPress does.
 *
 * @since 1.7.0
 */
final class UserSearch {

	/**
	 * The columns a search may read when email and website are off limits.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	public const NAME_COLUMNS = [ 'user_login', 'user_nicename', 'display_name' ];

	/**
	 * The columns WordPress's REST users search allows a caller without `list_users`.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	public const PUBLIC_COLUMNS = [ 'ID', 'user_nicename', 'display_name' ];

	/**
	 * The privacy mode a search follows: the site's on a connected call, else off.
	 *
	 * @return PrivacyMode
	 * @since 1.7.0
	 */
	private static function mode(): PrivacyMode {
		return ConnectionContext::client_id() !== null ? PrivacyMode::resolve() : PrivacyMode::Off;
	}

	/**
	 * Plan a search: the `search` and `search_columns` query vars, and a note for the assistant.
	 *
	 * @param string            $term    The search term as the caller gave it.
	 * @param list<string>|null $limited Columns the caller may search, or null for all.
	 * @param string            $ability The ability searching, passed to the filter.
	 *
	 * @return array{search: string, search_columns: list<string>, notice: string, restricted: bool, none: bool}
	 * @since 1.7.0
	 */
	public static function plan( string $term, ?array $limited, string $ability ): array {
		// WP_User_Query reads a leading or trailing `*` as a wildcard, which would turn an exact match partial.
		$term = trim( $term, "* \t\n\r\0\x0B" );
		$mode = self::mode();

		/**
		 * Filters whether a user search may match email addresses partially, as in Albert 1.6.0.
		 *
		 * Return true to search email addresses as WordPress does, whatever the
		 * privacy mode. By default only with privacy mode off; on Balanced an
		 * email address then only matches whole, on Strict not at all.
		 *
		 * @since 1.7.0
		 *
		 * @param bool   $allowed Whether email search is unrestricted.
		 * @param string $mode    The privacy mode: `strict`, `balanced` or `off`.
		 * @param string $ability The ability searching, e.g. `albert/find-users`.
		 */
		$allowed = (bool) apply_filters( 'albert/privacy/allow_email_search', $mode === PrivacyMode::Off, $mode->value, $ability );

		if ( $allowed ) {
			return [
				'search'         => '*' . $term . '*',
				'search_columns' => $limited ?? [],
				'notice'         => '',
				'restricted'     => false,
				'none'           => false,
			];
		}

		$has_at  = str_contains( $term, '@' );
		$columns = $limited ?? self::default_columns( $term );

		if ( $mode === PrivacyMode::Balanced && $has_at && $limited === null ) {
			return [
				// No wildcards: WP_User_Query then compares the whole address.
				'search'         => $term,
				'search_columns' => [ 'user_email' ],
				'notice'         => is_email( $term ) ? '' : 'Email addresses only match when complete under this site\'s privacy mode.',
				'restricted'     => true,
				'none'           => false,
			];
		}

		// An address, or part of one, kept in a name column must not answer for the email column.
		if ( $mode === PrivacyMode::Strict && $has_at ) {
			return [
				'search'         => $term,
				'search_columns' => self::NAME_COLUMNS,
				'notice'         => 'Email search is off under this site\'s strict privacy mode, so nobody was searched for by an address.',
				'restricted'     => true,
				'none'           => true,
			];
		}

		$blocked = $mode === PrivacyMode::Strict ? [ 'user_email', 'user_url' ] : [ 'user_email' ];
		$columns = array_values( array_diff( $columns, $blocked ) );
		if ( $columns === [] ) {
			$columns = self::NAME_COLUMNS;
		}

		return [
			// With an `@`, whole values only, so a fragment such as "@gmail.com" lists no one.
			'search'         => $has_at ? $term : '*' . $term . '*',
			'search_columns' => $columns,
			'notice'         => '',
			'restricted'     => true,
			'none'           => false,
		];
	}

	/**
	 * Apply a plan to a user query.
	 *
	 * @param WP_User_Query                                                                                     $query The query, from `pre_get_users`.
	 * @param array{search: string, search_columns: list<string>, notice: string, restricted: bool, none: bool} $plan  From {@see self::plan()}.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function apply( WP_User_Query $query, array $plan ): void {
		$query->set( 'search', $plan['search'] );
		$query->set( 'search_columns', $plan['search_columns'] );
		if ( $plan['none'] ) {
			// No user has ID 0.
			$query->set( 'include', [ 0 ] );
		}
	}

	/**
	 * The columns WP_User_Query picks for a term when none are given.
	 *
	 * @param string $term The search term, without wildcards.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	private static function default_columns( string $term ): array {
		if ( str_contains( $term, '@' ) ) {
			return [ 'user_email' ];
		}
		if ( is_numeric( $term ) ) {
			return [ 'user_login', 'ID' ];
		}
		if ( preg_match( '|^https?://|', $term ) ) {
			return [ 'user_url' ];
		}

		return [ 'user_login', 'user_url', 'user_email', 'user_nicename', 'display_name' ];
	}
}
