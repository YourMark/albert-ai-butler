<?php
/**
 * An empty page past the last for core's user query
 *
 * @package Albert
 * @subpackage MCP\CoreExtensions
 * @since      1.7.0
 */

namespace Albert\MCP\CoreExtensions;

defined( 'ABSPATH' ) || exit;

use Closure;
use WP_Error;
use WP_User_Query;

/**
 * Adds `pagination.empty_past_end` to `core/users-query`.
 *
 * Core reports a page past the last as an error; Albert's Find Users, like
 * the REST users endpoint, returns an empty page with the totals. Asked for,
 * the extension keeps the one WP_User_Query core runs and, when core refuses
 * the page for that reason, puts the empty page and core's totals in place of
 * the error as core's execution returns it: core validates it, and the log
 * records the call as the success the assistant sees.
 *
 * @since 1.7.0
 */
final class UsersQueryPaging implements CoreAbilityExtension {

	/**
	 * The user query core ran on the call in progress.
	 *
	 * @since 1.7.0
	 * @var WP_User_Query|null
	 */
	private ?WP_User_Query $query = null;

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
			'pagination' => [
				'empty_past_end' => [
					'type'        => 'boolean',
					'description' => 'Return an empty page with the totals, instead of an error, when `page` is past the last page.',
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
		return [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function item_properties(): array {
		return [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param list<string> $properties The extra input properties offered.
	 *
	 * @since 1.7.0
	 */
	public function description( array $properties ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		return 'With pagination.empty_past_end, a page past the last is an empty page rather than an error.';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function check( array $extra, array $input ): ?WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		return null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Keeps the query only; it runs as core set it up.
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function start( array $extra, array $input ): Closure { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Interface signature.
		$this->query = null;
		if ( empty( $extra['empty_past_end'] ) ) {
			return static function (): void {};
		}

		// Core runs one user query; the first one after this is it.
		$keep = function ( WP_User_Query $query ) use ( &$keep ): void {
			remove_action( 'pre_get_users', $keep, PHP_INT_MAX );
			$this->query = $query;
		};
		add_action( 'pre_get_users', $keep, PHP_INT_MAX );

		return static function () use ( &$keep ): void {
			remove_action( 'pre_get_users', $keep, PHP_INT_MAX );
		};
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra  The extra input.
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @since 1.7.0
	 */
	public function apply( array $extra, array $result ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Interface signature.
		$this->query = null;

		return $result;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed>             $extra The extra input.
	 * @param array<int, array<string, mixed>> $items Core's items.
	 *
	 * @since 1.7.0
	 */
	public function apply_items( array $extra, array $items ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		return [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * Only for the error core gives a page past the last, with the totals of
	 * the query core ran, counted the way core counts them.
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param WP_Error             $error Core's error.
	 *
	 * @since 1.7.0
	 */
	public function recover( array $extra, WP_Error $error ): ?array {
		$query       = $this->query;
		$this->query = null;
		if ( empty( $extra['empty_past_end'] ) || $query === null || $error->get_error_code() !== 'users_invalid_page_number' ) {
			return null;
		}

		$total    = (int) $query->get_total();
		$per_page = max( 1, (int) $query->get( 'number' ) );
		$pages    = (int) ceil( $total / $per_page );
		if ( $total < 1 || max( 1, (int) $query->get( 'paged' ) ) <= $pages ) {
			return null;
		}

		return [
			'items'      => [],
			'pagination' => [
				'total'       => $total,
				'total_pages' => $pages,
			],
		];
	}
}
