<?php
/**
 * Search for core's user query
 *
 * @package Albert
 * @subpackage MCP\CoreExtensions
 * @since      1.7.0
 */

namespace Albert\MCP\CoreExtensions;

defined( 'ABSPATH' ) || exit;

use Albert\Privacy\UserSearch;
use Closure;
use WP_Error;
use WP_User_Query;

/**
 * Adds `where.search` to `core/users-query`: by name or username, and by email as privacy mode allows.
 *
 * The search is set on the one WP_User_Query core runs, so core's own filters,
 * visibility rules, paging and field checks all still apply. A caller who may
 * not list users searches only what REST lets them: display name and slug.
 * On a network, only a network administrator may match email addresses:
 * core shows a site administrator nobody else's address there either.
 *
 * @since 1.7.0
 */
final class UsersQuerySearch extends BaseCoreAbilityExtension {

	/**
	 * The note for the assistant from the last search planned, if any.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private string $notice = '';

	/**
	 * The query that took the last search, if any.
	 *
	 * @since 1.7.0
	 * @var WP_User_Query|null
	 */
	private ?WP_User_Query $searched = null;

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function ability(): string {
		return 'core/users-query';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function input_properties(): array {
		return [
			'where' => [
				'search' => [
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
					'description' => 'Match users whose display name, username or slug contains this text. An email address matches as the site\'s privacy mode allows: in full only (Balanced) or not at all (Strict); `search_notice` then says so.',
				],
			],
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function output_properties(): array {
		return [
			'search_notice' => [
				'type'        => 'string',
				'description' => 'Why the search did not look at email addresses, when the privacy mode kept it from them.',
			],
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param list<string> $properties The extra input properties offered.
	 *
	 * @since 1.7.0
	 */
	public function description( array $properties ): string {
		return 'Through this connection it also takes where.search, to find users by name or username.';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function check( array $extra, array $input ): ?WP_Error {
		// A term that sanitises to nothing would silently list everyone.
		if ( self::term( $extra ) !== '' ) {
			return null;
		}

		return new WP_Error(
			'users_invalid_filter',
			'The search must contain text.',
			[
				'status' => 400,
				'params' => [ 'where[search]' => 'empty' ],
			]
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * Nothing found stands: core may answer without a query. Another total than
	 * the searched query's means that query was not core's. Equal totals by chance
	 * pass, and show no more than the caller may list without a search.
	 *
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @since 1.7.0
	 */
	public function verify( array $result ): ?WP_Error {
		$total = (int) ( $result['pagination']['total'] ?? 0 );
		if ( ( $result['items'] ?? [] ) === [] && $total === 0 ) {
			return null;
		}
		if ( $this->searched !== null && (int) $this->searched->get_total() === $total ) {
			return null;
		}

		return new WP_Error(
			'users_filter_not_applied',
			'Another plugin on this site changed the query, so where.search could not be applied. Nothing is returned, because the list would be unfiltered.',
			[ 'status' => 500 ]
		);
	}

	/**
	 * The search term as it reaches the query, without the `*` WP_User_Query reads as a wildcard.
	 *
	 * @param array<string, mixed> $extra The extra input.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function term( array $extra ): string {
		return trim( sanitize_text_field( (string) ( $extra['search'] ?? '' ) ), "* \t\n\r\0\x0B" );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function start( array $extra, array $input ): Closure {
		$this->notice = '';
		$term         = self::term( $extra );
		if ( $term === '' ) {
			return static function (): void {};
		}

		$may_match_email = current_user_can( 'list_users' ) && ( ! is_multisite() || current_user_can( 'manage_network_users' ) );
		$plan            = UserSearch::plan( $term, $may_match_email ? null : UserSearch::PUBLIC_COLUMNS, $this->ability() );
		$this->notice    = $plan['notice'];

		$this->searched = null;
		$page           = max( 1, (int) ( $input['pagination']['page'] ?? 1 ) );

		// Core runs one user query, a counted page of a set size. Another, as in a capability callback, is not it; get_users() never counts.
		$search = function ( WP_User_Query $query ) use ( $plan, $page, &$search ): void {
			if ( (int) $query->get( 'number' ) < 1 || (int) $query->get( 'paged' ) !== $page || ! $query->get( 'count_total' ) ) {
				return;
			}
			$this->searched = $query;
			remove_action( 'pre_get_users', $search, PHP_INT_MAX );
			UserSearch::apply( $query, $plan );
		};
		add_action( 'pre_get_users', $search, PHP_INT_MAX );

		// Core may return without querying; then no user query after its call may get the search.
		// Core skips `wp_after_execute_ability` on an error, so the result filter stops it too.
		$ability   = $this->ability();
		$on_result = static function ( mixed $result, string $ability_name = '' ) use ( $ability, &$search, &$on_result ): mixed {
			if ( $ability_name === $ability ) {
				remove_action( 'pre_get_users', $search, PHP_INT_MAX );
				remove_filter( 'wp_ability_execute_result', $on_result, PHP_INT_MIN );
			}

			return $result;
		};
		$stop      = static function ( string $ability_name = '' ) use ( $ability, &$search, &$stop, $on_result ): void {
			if ( $ability_name !== '' && $ability_name !== $ability ) {
				return;
			}
			remove_action( 'pre_get_users', $search, PHP_INT_MAX );
			remove_action( 'wp_after_execute_ability', $stop, PHP_INT_MIN );
			remove_filter( 'wp_ability_execute_result', $on_result, PHP_INT_MIN );
		};
		add_action( 'wp_after_execute_ability', $stop, PHP_INT_MIN );
		add_filter( 'wp_ability_execute_result', $on_result, PHP_INT_MIN, 2 );

		return $stop;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra  The extra input.
	 * @param array<string, mixed> $input  Core's own input.
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @since 1.7.0
	 */
	public function apply( array $extra, array $input, array $result ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Interface signature.
		if ( $this->notice !== '' ) {
			$result['search_notice'] = $this->notice;
		}

		return $result;
	}
}
