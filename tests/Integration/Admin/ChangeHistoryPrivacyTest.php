<?php
/**
 * Integration tests for the change history's privacy policy text.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\ChangeHistoryPrivacy;
use Albert\Tests\TestCase;
use WP_Privacy_Policy_Content;

/**
 * The suggested text reaches the Policy Guide and says what is kept.
 *
 * @covers \Albert\Admin\ChangeHistoryPrivacy
 */
class ChangeHistoryPrivacyTest extends TestCase {

	/**
	 * The text is added under Albert's name.
	 *
	 * @return void
	 */
	public function test_the_policy_guide_gets_the_change_history_text(): void {
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' );

		global $wp_actions;
		$ran = $wp_actions['admin_init'] ?? null;
		// Core only accepts the text once `admin_init` ran; running every hook on it here would send headers.
		$wp_actions['admin_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		try {
			( new ChangeHistoryPrivacy() )->add_policy_content();
		} finally {
			if ( $ran === null ) {
				unset( $wp_actions['admin_init'] );
			} else {
				$wp_actions['admin_init'] = $ran; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring.
			}
			set_current_screen( 'front' );
		}

		$property = new \ReflectionProperty( WP_Privacy_Policy_Content::class, 'policy_content' );
		$property->setAccessible( true );
		$added = array_filter( (array) $property->getValue(), static fn( $policy ) => ( $policy['plugin_name'] ?? '' ) === 'Albert' );

		$this->assertCount( 1, $added );
		$text = (string) reset( $added )['policy_text'];
		$this->assertStringContainsString( 'values before the change', $text );
		$this->assertStringContainsString( 'personal data', $text );
		$this->assertStringContainsString( 'last three conversations', $text );
		$this->assertStringContainsString( 'uninstalled', $text );
		$this->assertStringContainsString( 'eraser', $text );
	}

	/**
	 * A site that switched the history off gets no text about it.
	 *
	 * @return void
	 */
	public function test_no_text_when_the_history_is_off(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		$property = new \ReflectionProperty( WP_Privacy_Policy_Content::class, 'policy_content' );
		$property->setAccessible( true );
		$before = (array) $property->getValue();

		add_filter( 'albert/changes/enabled', '__return_false' );
		try {
			( new ChangeHistoryPrivacy() )->add_policy_content();
		} finally {
			remove_filter( 'albert/changes/enabled', '__return_false' );
		}

		$this->assertSame( $before, (array) $property->getValue() );
	}
}
