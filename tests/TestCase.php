<?php
/**
 * Base test case for Albert plugin tests.
 *
 * @package Albert
 */

namespace Albert\Tests;

/**
 * Base test case class.
 *
 * Extends WordPress unit test case with common functionality
 * for Albert plugin tests.
 *
 * @phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound
 */
abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Create someone who may do everything: on a network, only a network administrator may.
	 *
	 * @return int User ID.
	 */
	protected static function create_full_administrator(): int {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );

		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}

		return $user_id;
	}
}
