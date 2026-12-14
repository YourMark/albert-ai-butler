<?php
/**
 * Unit tests for Deprecation and the Deprecations registry.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Core;

require_once dirname( __DIR__ ) . '/stubs/wordpress.php';
require_once dirname( __DIR__ ) . '/stubs/WP_Ability.php';

use Albert\Core\AbilitiesState;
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
		// Saved toggles with nothing switched off.
		$GLOBALS['albert_test_options'] = [ AbilitiesState::SAVED_OPTION => true ];
		unset( $GLOBALS['albert_test_wp_version'] );
	}

	/**
	 * Without a WordPress version, it needs its replacement registered.
	 *
	 * @return void
	 */
	public function test_needs_the_replacement(): void {
		$deprecation = new Deprecation( 'core/users-query', '1.7.0', static fn(): bool => true );
		$this->assertFalse( $deprecation->applies() );
		$this->assertSame( Deprecation::NONE, $deprecation->state() );

		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];
		$this->assertTrue( $deprecation->applies() );
		$this->assertSame( Deprecation::USE, $deprecation->state() );
	}

	/**
	 * Before that WordPress version it is announced as coming; the assistant gets nothing to act on.
	 *
	 * @return void
	 */
	public function test_before_the_version_the_replacement_is_upcoming(): void {
		$GLOBALS['albert_test_wp_version'] = '7.1';
		$deprecation                       = new Deprecation( 'core/users-query', '1.7.0', static fn(): bool => true, '7.2' );

		$this->assertTrue( $deprecation->applies() );
		$this->assertSame( Deprecation::UPCOMING, $deprecation->state() );
		$this->assertSame( '', $deprecation->advice(), 'The assistant gets no advice it cannot follow yet.' );

		$held_back = new Deprecation( 'core/users-query', '1.7.0', static fn(): bool => false, '7.2' );
		$this->assertTrue( $held_back->applies() );
		$this->assertSame( Deprecation::NONE, $held_back->state(), 'A blocker WordPress does not lift keeps the owner from being promised it.' );
	}

	/**
	 * From that WordPress version on, a replacement the site does not have deprecates nothing.
	 *
	 * @return void
	 */
	public function test_on_the_version_without_the_replacement_nothing_is_deprecated(): void {
		$GLOBALS['albert_test_wp_version'] = '7.2';
		$deprecation                       = new Deprecation( 'core/users-query', '1.7.0', null, '7.2' );
		$this->assertFalse( $deprecation->applies() );

		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];
		$this->assertTrue( $deprecation->applies() );
		$this->assertSame( 'Use core/users-query instead.', $deprecation->advice() );

		$blocked = new Deprecation( 'core/users-query', '1.7.0', static fn(): bool => false, '7.2' );
		$this->assertTrue( $blocked->applies(), 'Registered but blocked: still announced to the owner.' );
		$this->assertSame( Deprecation::NONE, $blocked->state() );
	}

	/**
	 * Declared ones are found; the filter can add others' and drops anything that is not a Deprecation.
	 *
	 * @return void
	 */
	public function test_registry_takes_declared_and_filtered(): void {
		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];
		Deprecations::declare( 'albert/test-old', new Deprecation( 'core/users-query', '1.7.0' ) );

		$this->assertSame( '1.7.0', Deprecations::get( 'albert/test-old' )?->since );
		$this->assertNull( Deprecations::get( 'albert/never-declared' ) );

		$GLOBALS['albert_test_filter_returns']['albert/abilities/deprecated'] = [
			'acme/old' => new Deprecation( 'core/users-query', '3.0.0' ),
			'acme/bad' => [ 'replacement' => 'core/users-query' ],
		];
		$this->assertSame( [ 'acme/old' ], array_keys( Deprecations::declared() ) );
	}

	/**
	 * Where the replacement does not do the job, nothing is deprecated; a judgement for the site leaves a per-user check out.
	 *
	 * @return void
	 */
	public function test_covers_decides_whether_it_is_deprecated_at_all(): void {
		$GLOBALS['albert_test_wp_version'] = '7.1';
		$covered                           = true;
		$covers                            = static function () use ( &$covered ): bool {
			return $covered;
		};
		$deprecation                       = new Deprecation( 'core/users-query', '1.7.0', null, '7.2', false, $covers, true );

		$this->assertTrue( $deprecation->applies() );
		$this->assertSame( Deprecation::UPCOMING, $deprecation->state() );

		$covered = false;
		$this->assertFalse( $deprecation->applies() );
		$this->assertSame( Deprecation::NONE, $deprecation->state() );
		$this->assertTrue( $deprecation->applies( true ), 'For the whole site the per-user check is left out.' );
		$this->assertSame( Deprecation::UPCOMING, $deprecation->state( true ) );
	}

	/**
	 * A replacement switched off for assistants is not steered to; the owner is asked to switch it on.
	 *
	 * @return void
	 */
	public function test_a_switched_off_replacement_awaits_the_switch(): void {
		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];
		$deprecation                      = new Deprecation( 'core/users-query', '1.7.0', null, '7.2' );
		$this->assertTrue( $deprecation->steers() );

		$GLOBALS['albert_test_options'][ AbilitiesState::OPTION ] = [ 'core/users-query' ];
		$this->assertFalse( $deprecation->steers() );
		$this->assertSame( Deprecation::SWITCH_ON, $deprecation->state() );
		$this->assertTrue( $deprecation->applies() );
		$this->assertSame( '', $deprecation->advice() );
	}

	/**
	 * Without a WordPress version, a switched-off replacement still announces it, so the owner can switch; the assistant is not pointed there.
	 *
	 * @return void
	 */
	public function test_without_a_version_a_switched_off_replacement_still_applies(): void {
		$GLOBALS['albert_test_abilities']                         = [ new \WP_Ability( 'acme/new-thing' ) ];
		$GLOBALS['albert_test_options'][ AbilitiesState::OPTION ] = [ 'acme/new-thing' ];
		$deprecation = new Deprecation( 'acme/new-thing', '2.0.0' );

		$this->assertSame( Deprecation::SWITCH_ON, $deprecation->state() );
		$this->assertTrue( $deprecation->applies() );
		$this->assertTrue( $deprecation->applies( true ) );
		$this->assertFalse( $deprecation->steers() );
		$this->assertSame( '', $deprecation->advice() );

		$held_back = new Deprecation( 'acme/new-thing', '2.0.0', static fn(): bool => false );
		$this->assertFalse( $held_back->applies(), 'A condition that does not hold still keeps it from applying.' );
	}

	/**
	 * A replacement switched on but not ready yet waits for the switch, as one switched off does.
	 *
	 * @return void
	 */
	public function test_a_replacement_not_ready_awaits_the_switch(): void {
		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/users-query' ) ];
		$ready                            = false;
		$deprecation                      = new Deprecation(
			'core/users-query',
			'1.7.0',
			null,
			'7.2',
			false,
			null,
			false,
			static function () use ( &$ready ): bool {
				return $ready;
			}
		);

		$this->assertSame( Deprecation::SWITCH_ON, $deprecation->state() );
		$this->assertFalse( $deprecation->steers() );
		$this->assertTrue( $deprecation->applies() );

		$ready = true;
		$this->assertSame( Deprecation::USE, $deprecation->state() );
		$this->assertTrue( $deprecation->steers() );
	}

	/**
	 * A replacement that needs Albert's extensions says so in the advice.
	 *
	 * @return void
	 */
	public function test_an_extended_replacement_names_the_connection(): void {
		$GLOBALS['albert_test_abilities'] = [ new \WP_Ability( 'core/content-query' ) ];

		$this->assertSame(
			'Use core/content-query instead, as Albert\'s MCP connection offers it.',
			( new Deprecation( 'core/content-query', '1.7.0', null, '7.2', true ) )->advice()
		);
	}
}
