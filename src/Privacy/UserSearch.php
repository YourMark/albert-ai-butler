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
 * Nor is a value holding an address: where usernames are email addresses, a
 * fragment such as "gmail.com" or "gmail-com" would otherwise match the login,
 * nicename or default display name of everyone at that domain.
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
	 * @return array{search: string, search_columns: list<string>, notice: string, restricted: bool, none: bool, public_names: bool}
	 * @since 1.7.0
	 */
	public static function plan( string $term, ?array $limited, string $ability ): array {
		// WP_User_Query reads a leading or trailing `*` as a wildcard, which would turn an exact match partial.
		$term = trim( $term, "* \t\n\r\0\x0B" );
		$mode = self::mode();

		$names_only = $limited === null ? '' : 'Only display names and IDs were searched, because this account may not edit every user. Someone whose display name is their login or an email address is only found by ID.';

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
				'notice'         => $names_only,
				'restricted'     => false,
				'none'           => false,
				'public_names'   => $limited !== null,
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
				'public_names'   => false,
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
				'public_names'   => $limited !== null,
			];
		}

		$blocked = $mode === PrivacyMode::Strict ? [ 'user_email', 'user_url' ] : [ 'user_email' ];
		$columns = array_values( array_diff( $columns, $blocked ) );
		if ( $columns === [] ) {
			$columns = self::NAME_COLUMNS;
		}

		return [
			// With an `@`, whole values only, so a fragment such as "@gmail.com" lists no one.
			// Without one, apply() keeps the fragment from matching a value that holds an address.
			'search'         => $has_at ? $term : '*' . $term . '*',
			'search_columns' => $columns,
			'notice'         => $names_only,
			'restricted'     => true,
			'none'           => false,
			'public_names'   => $limited !== null,
		];
	}

	/**
	 * Apply a plan to a user query.
	 *
	 * @param WP_User_Query                                                                                                         $query The query, from `pre_get_users`.
	 * @param array{search: string, search_columns: list<string>, notice: string, restricted: bool, none: bool, public_names: bool} $plan  From {@see self::plan()}.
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
		if ( $plan['public_names'] ) {
			self::skip_hidden_names( $query, trim( $plan['search'], '*' ) );
		}
		if ( $plan['restricted'] && str_starts_with( $plan['search'], '*' ) ) {
			self::guard_partial_matches( $query, trim( $plan['search'], '*' ), $plan['search_columns'] );
		}
	}

	/**
	 * Keep a name that is not shown from being confirmed by a search.
	 *
	 * The display names {@see \Albert\Core\UserDetails::public_name()} replaces:
	 * the login, or one holding an address. Finding the person by ID stays.
	 *
	 * @param WP_User_Query $query The query being prepared.
	 * @param string        $term  The search term, without wildcards.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	private static function skip_hidden_names( WP_User_Query $query, string $term ): void {
		$skip = static function ( WP_User_Query $prepared ) use ( $query, $term, &$skip ): void {
			global $wpdb;

			if ( $prepared !== $query ) {
				return;
			}
			remove_action( 'pre_user_query', $skip );
			$prepared->query_where .= $wpdb->prepare( " AND ({$wpdb->users}.ID = %s OR ({$wpdb->users}.display_name <> {$wpdb->users}.user_login AND {$wpdb->users}.display_name NOT LIKE %s))", $term, '%@%' );
		};
		add_action( 'pre_user_query', $skip );
	}

	/**
	 * Narrow one query's partial search so a value holding an address matches only whole.
	 *
	 * WordPress's search SQL is built after `pre_get_users`, so the condition is
	 * added on `pre_user_query`, for this query object only. It is ANDed with
	 * WordPress's own, so it can only take rows away.
	 *
	 * @param WP_User_Query $query   The query being prepared.
	 * @param string        $term    The search term, without wildcards.
	 * @param list<string>  $columns The columns searched.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	private static function guard_partial_matches( WP_User_Query $query, string $term, array $columns ): void {
		$guard = static function ( WP_User_Query $prepared ) use ( $query, $term, $columns, &$guard ): void {
			if ( $prepared !== $query ) {
				return;
			}
			remove_action( 'pre_user_query', $guard );
			$prepared->query_where .= self::guard_sql( $term, $columns );
		};
		add_action( 'pre_user_query', $guard );
	}

	/**
	 * The condition a row must also meet: a whole match in a searched column, or
	 * a partial match in one that holds no address.
	 *
	 * A nicename is the login with `@` and `.` turned into `-`, so it counts as
	 * an address when the login is one.
	 *
	 * @param string       $term    The search term, without wildcards.
	 * @param list<string> $columns The columns searched.
	 *
	 * @return string SQL starting with ` AND `, or empty when no column is searched.
	 * @since 1.7.0
	 */
	private static function guard_sql( string $term, array $columns ): string {
		global $wpdb;

		$like    = '%' . $wpdb->esc_like( $term ) . '%';
		$address = '%@%';
		// Where the address would sit for each column that may match partially.
		$holders = [
			'user_login'    => 'user_login',
			'user_nicename' => 'user_login',
			'display_name'  => 'display_name',
			'user_url'      => 'user_url',
		];

		$matches = [];
		foreach ( $columns as $column ) {
			if ( ! in_array( $column, [ 'ID', 'user_login', 'user_email', 'user_url', 'user_nicename', 'display_name' ], true ) ) {
				continue;
			}
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column names come from the list above.
			$matches[] = $wpdb->prepare( "{$column} = %s", $term );
			if ( isset( $holders[ $column ] ) ) {
				$matches[] = $wpdb->prepare( "({$column} LIKE %s AND {$holders[ $column ]} NOT LIKE %s)", $like, $address );
			}
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return $matches === [] ? '' : ' AND (' . implode( ' OR ', $matches ) . ')';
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
