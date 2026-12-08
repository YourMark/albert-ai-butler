<?php
/**
 * Integration tests for what the Changes app reads from the page.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\ChangesPage;
use Albert\Tests\TestCase;

/**
 * The page settings.
 *
 * @covers \Albert\Admin\ChangesPage
 */
class ChangesPageTest extends TestCase {

	/**
	 * The preview frame shows site content, so it takes the site's language,
	 * not the language of the admin reading it.
	 *
	 * @return void
	 */
	public function test_the_site_language_is_apart_from_the_users(): void {
		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		update_user_meta( $user, 'locale', 'en_GB' );
		wp_set_current_user( $user );
		$site = static fn(): string => 'nl_NL';
		add_filter( 'locale', $site );

		try {
			$settings = ChangesPage::settings();
		} finally {
			remove_filter( 'locale', $site );
		}

		$this->assertSame( 'en-GB', $settings['locale'] );
		$this->assertSame( 'nl-NL', $settings['siteLanguage'] );
	}
}
