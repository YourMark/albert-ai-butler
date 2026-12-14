<?php
/**
 * Ability Review
 *
 * @package Albert
 * @subpackage Core
 * @since      1.7.0
 */

namespace Albert\Core;

defined( 'ABSPATH' ) || exit;

use Albert\Admin\AbilitiesPage;

/**
 * The abilities that arrived after the site saved its toggles and that the owner
 * has not reviewed yet.
 *
 * {@see AbilitiesManager::reconcile_new_abilities()} switches such an ability
 * off and adds it here. It leaves the list only when it is reviewed: switched on
 * or off, or marked as reviewed to keep it off. Dismissing a notice about the
 * list hides the notice, never the list. Kept apart from `albert_known_abilities`,
 * which only says an ability was seen, never whether anyone looked at it.
 *
 * @since 1.7.0
 */
class AbilityReview {

	/**
	 * Option holding the abilities awaiting review: ability ID => Unix time first seen.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const OPTION = 'albert_abilities_to_review';

	/**
	 * Option holding the Unix time of the latest arrival on the list.
	 *
	 * Kept apart from the list so it does not fall back when the newest entry
	 * is reviewed, which would bring back a dismissed notice.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const LATEST_OPTION = 'albert_abilities_review_latest';

	/**
	 * Query arg that filters the Abilities screen on review state.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const FILTER_ARG = 'review';

	/**
	 * The {@see self::FILTER_ARG} value for "awaiting review".
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const FILTER_VALUE = 'new';

	/**
	 * Every ability awaiting review, including any whose plugin is inactive now.
	 *
	 * @return array<string, int> Ability ID => Unix time first seen.
	 * @since 1.7.0
	 */
	public static function pending(): array {
		$stored = get_option( self::OPTION, [] );

		if ( ! is_array( $stored ) ) {
			return [];
		}

		$pending = [];
		foreach ( $stored as $id => $seen ) {
			if ( is_string( $id ) && $id !== '' ) {
				$pending[ $id ] = (int) $seen;
			}
		}

		return $pending;
	}

	/**
	 * The abilities awaiting review that are registered on this request.
	 *
	 * An ability whose plugin was deactivated keeps its place in the option, so
	 * it is still flagged when the plugin comes back.
	 *
	 * @return array<string, int> Ability ID => Unix time first seen.
	 * @since 1.7.0
	 */
	public static function registered(): array {
		$pending = self::pending();

		if ( $pending === [] ) {
			return [];
		}

		return array_intersect_key( $pending, AbilitiesRegistry::get_all_raw() );
	}

	/**
	 * The Abilities screen's "new abilities" notice, as an item to dismiss.
	 *
	 * The fingerprint is the latest arrival, so a dismissed notice comes back
	 * for a new arrival but not while the owner works through the list.
	 *
	 * @return array{id: string, fingerprint: string}
	 * @since 1.7.0
	 */
	public static function screen_notice(): array {
		$pending = self::registered();

		return [
			'id'          => 'abilities-to-review-screen',
			'fingerprint' => $pending === [] ? '' : (string) self::latest_arrival( $pending ),
		];
	}

	/**
	 * When the newest ability on the list arrived, for a dismissal fingerprint.
	 *
	 * Read from {@see self::LATEST_OPTION}, so reviewing the newest entry does not
	 * move it. A list written before that option existed falls back to its own times.
	 *
	 * @param array<string, int> $pending Ability ID => Unix time first seen; not empty.
	 *
	 * @return int Unix time.
	 * @since 1.7.0
	 */
	public static function latest_arrival( array $pending ): int {
		$latest = (int) get_option( self::LATEST_OPTION, 0 );

		return $latest > 0 ? $latest : (int) max( $pending );
	}

	/**
	 * Whether an ability awaits review.
	 *
	 * @param string $ability_id Ability ID.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function is_pending( string $ability_id ): bool {
		return isset( self::pending()[ $ability_id ] );
	}

	/**
	 * Flag abilities for review, keeping the first-seen time of any already flagged.
	 *
	 * @param array<int, string> $ability_ids Ability IDs.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function add( array $ability_ids ): void {
		$pending = self::pending();
		$now     = time();
		$changed = false;

		foreach ( $ability_ids as $id ) {
			$id = (string) $id;
			if ( $id !== '' && ! isset( $pending[ $id ] ) ) {
				$pending[ $id ] = $now;
				$changed        = true;
			}
		}

		if ( $changed ) {
			update_option( self::OPTION, $pending, false );
			update_option( self::LATEST_OPTION, $now, false );
		}
	}

	/**
	 * Put reviewed abilities back on the list with their original first-seen
	 * time, to undo a review. Only registered abilities that are still switched
	 * off, so a listed ability is always off, and never a time in the future.
	 *
	 * @param array<string, int> $entries Ability ID => Unix time first seen.
	 *
	 * @return int How many went back on the list.
	 * @since 1.7.0
	 */
	public static function restore( array $entries ): int {
		$pending  = self::pending();
		$known    = AbilitiesRegistry::get_all_raw();
		$disabled = array_flip( AbilitiesState::disabled() );
		$now      = time();
		$restored = 0;

		foreach ( $entries as $id => $seen ) {
			$id   = (string) $id;
			$seen = (int) $seen;
			if ( isset( $known[ $id ], $disabled[ $id ] ) && ! isset( $pending[ $id ] ) && $seen > 0 && $seen <= $now ) {
				$pending[ $id ] = $seen;
				++$restored;
			}
		}

		if ( $restored > 0 ) {
			update_option( self::OPTION, $pending, false );
		}

		return $restored;
	}

	/**
	 * Take abilities off the review list. Writes only when one was on it.
	 *
	 * @param array<int, string> $ability_ids Ability IDs.
	 *
	 * @return int How many were awaiting review.
	 * @since 1.7.0
	 */
	public static function mark_reviewed( array $ability_ids ): int {
		$pending   = self::pending();
		$remaining = array_diff_key( $pending, array_flip( array_map( 'strval', $ability_ids ) ) );
		$reviewed  = count( $pending ) - count( $remaining );

		if ( $reviewed > 0 ) {
			update_option( self::OPTION, $remaining, false );
		}

		return $reviewed;
	}

	/**
	 * The Abilities screen, filtered to the abilities awaiting review.
	 *
	 * Built from admin_url() rather than menu_page_url(), so it also works where
	 * the admin menu is not registered, such as an ability call.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function url(): string {
		return add_query_arg(
			self::FILTER_ARG,
			self::FILTER_VALUE,
			admin_url( 'admin.php?page=' . AbilitiesPage::PAGE_SLUG )
		);
	}
}
