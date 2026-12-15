<?php
/**
 * Unit tests for Deprecation and the Deprecations registry.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Core;

require_once dirname( __DIR__ ) . '/stubs/wordpress.php';
require_once dirname( __DIR__ ) . '/stubs/WP_Ability.php';

use Albert\Core\Deprecation;
use Albert\Core\Deprecations;
use PHPUnit\Framework\TestCase;

/**
 * A deprecation applies only where its replacement is registered and its condition holds.
 *
 * @covers \Albert\Core\Deprecation
 * @covers \Albert\Core\Deprecations::declare
 * @covers \Albert\Core\Deprecations::declared
 * @covers \Albert\Core\Deprecations::get
 */
class DeprecationTest extends TestCase {

	/**
	 * Start without abilities or filter overrides.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['albert_test_hooks']          = [];
		$GLOBALS['albert_test_abilities']      = [];
		$GLOBALS['albert_test_filter_returns'] = [];
	}

	/**
	 * Without the replacement nothing is deprecated, whatever the condition says.
	 *
	 * @return void
	 */
	public function test_needs_the_replacement(): void {
		$deprecation = new Deprecation( 'core/users-query', '1.7.0', '2.0.0', static fn(): bool => true );
		$this->assertFalse( $deprecation->applies() );

		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];
		$this->assertTrue( $deprecation->applies() );
	}

	/**
	 * A version is named only once a removal is scheduled.
	 *
	 * @return void
	 */
	public function test_removal_is_optional(): void {
		$this->assertSame( 'in a future release', ( new Deprecation( 'core/users-query', '1.7.0' ) )->removal_phrase() );
		$this->assertSame( 'in Albert 2.1.0', ( new Deprecation( 'core/users-query', '1.7.0', '2.1.0' ) )->removal_phrase() );
	}

	/**
	 * Announced everywhere with `available_from`; steered only where the replacement is ready.
	 *
	 * @return void
	 */
	public function test_available_from_announces_everywhere(): void {
		$deprecation = new Deprecation( 'core/users-query', '1.7.0', null, static fn(): bool => true, 'WordPress 7.2' );

		$this->assertTrue( $deprecation->applies() );
		$this->assertTrue( $deprecation->awaits_replacement() );
		$this->assertSame( '', $deprecation->advice(), 'The assistant gets no advice it cannot follow yet.' );

		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];
		$this->assertSame( 'Use core/users-query instead.', $deprecation->advice() );

		$held_back = new Deprecation( 'core/users-query', '1.7.0', null, static fn(): bool => false, 'WordPress 7.2' );
		$this->assertTrue( $held_back->applies() );
		$this->assertSame( '', $held_back->advice() );

		$GLOBALS['albert_test_abilities'] = [];
		$this->assertFalse( $held_back->awaits_replacement(), 'A blocker WordPress does not lift keeps the owner from being promised it.' );
	}

	/**
	 * A condition that does not hold keeps the ability as it was.
	 *
	 * @return void
	 */
	public function test_condition_decides(): void {
		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];

		$this->assertFalse( ( new Deprecation( 'core/users-query', '1.7.0', '2.0.0', static fn(): bool => false ) )->applies() );
		$this->assertTrue( ( new Deprecation( 'core/users-query', '1.7.0', '2.0.0' ) )->applies() );
	}

	/**
	 * Declared ones are found; the filter can add others' and drops anything that is not a Deprecation.
	 *
	 * @return void
	 */
	public function test_registry_takes_declared_and_filtered(): void {
		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];
		Deprecations::declare( 'albert/test-old', new Deprecation( 'core/users-query', '1.7.0', '2.0.0' ) );

		$this->assertSame( '2.0.0', Deprecations::get( 'albert/test-old' )?->removal );
		$this->assertNull( Deprecations::get( 'albert/never-declared' ) );

		$GLOBALS['albert_test_filter_returns']['albert/abilities/deprecated'] = [
			'acme/old' => new Deprecation( 'core/users-query', '3.0.0', '4.0.0' ),
			'acme/bad' => [ 'replacement' => 'core/users-query' ],
		];
		$this->assertSame( [ 'acme/old' ], array_keys( Deprecations::declared() ) );
	}
}
