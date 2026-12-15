<?php
/**
 * Keeps the safe HTML in a term description.
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Taxonomies
 * @since      1.7.0
 */

namespace Albert\Abilities\WordPress\Taxonomies;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Saves a term without WordPress stripping the safe HTML from its description.
 *
 * Core runs `wp_filter_kses` on every saved term description, for every user,
 * and keeps only inline tags: no paragraph, heading, list or image. It also
 * runs on the stored description when a save only changes the name, so that
 * would lose HTML somebody put there another way.
 *
 * @since 1.7.0
 */
trait SavesTermDescription {

	/**
	 * A description from an assistant with only the HTML post content allows.
	 *
	 * For everyone, whatever their role: not even a user with `unfiltered_html`
	 * saves a script this way, and neither does a site that took core's own
	 * filter on term descriptions away. Open tags are closed, so none can swallow
	 * the rest of the page it is shown on.
	 *
	 * @param mixed $description The description as sent.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function clean_description( mixed $description ): string {
		if ( ! is_string( $description ) ) {
			return '';
		}

		// Cleaned first, because the balancer misreads what kses would repair, such as unquoted attributes.
		$clean = wp_kses_post( wp_check_invalid_utf8( $description ) );

		// The balancer also counts tags inside comments. A comment without tags, such as a block's, stays.
		$clean = (string) preg_replace_callback(
			'/<!--.*?-->/s',
			static fn( array $comment ): string => str_contains( substr( $comment[0], 4 ), '<' ) ? '' : $comment[0],
			$clean
		);

		// And cleaned last, so nothing the balancer makes is saved unchecked.
		return wp_kses_post( force_balance_tags( $clean ) );
	}

	/**
	 * Save a term, letting exactly one value past core's filter.
	 *
	 * The filter is never off: any other description saved meanwhile, such as
	 * another plugin's on `created_term`, is still filtered by core's rules. So is
	 * this one when another filter changed it first: no match means core's rules.
	 *
	 * @param WP_REST_Request $request The create or update request.
	 * @param string          $allowed A cleaned description, or the term's stored one when it does not change.
	 *
	 * @return WP_REST_Response
	 * @since 1.7.0
	 */
	private function save_term( WP_REST_Request $request, string $allowed ): WP_REST_Response {
		$priority = has_filter( 'pre_term_description', 'wp_filter_kses' );

		if ( $priority === false ) {
			return rest_do_request( $request );
		}

		// Core passes the description slashed.
		$slashed = wp_slash( $allowed );
		$filter  = static fn( $description ) => $description === $slashed ? $description : wp_filter_kses( $description );

		add_filter( 'pre_term_description', $filter, (int) $priority );
		remove_filter( 'pre_term_description', 'wp_filter_kses', (int) $priority );

		try {
			return rest_do_request( $request );
		} finally {
			add_filter( 'pre_term_description', 'wp_filter_kses', (int) $priority );
			remove_filter( 'pre_term_description', $filter, (int) $priority );
		}
	}
}
