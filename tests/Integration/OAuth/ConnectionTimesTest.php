<?php
/**
 * Times on the screens, on a database that does not run in UTC.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\OAuth;

use Albert\Admin\Connections;
use Albert\Logging\Repository as LoggingRepository;
use Albert\OAuth\Entities\AccessTokenEntity;
use Albert\OAuth\Entities\ClientEntity;
use Albert\OAuth\Entities\ScopeEntity;
use Albert\OAuth\Repositories\AccessTokenRepository;
use Albert\OAuth\Repositories\ClientRepository;
use Albert\Tests\TestCase;
use DateTimeImmutable;

/**
 * The database stamps some rows in its own time zone and Albert writes others in UTC.
 *
 * @covers \Albert\OAuth\Repositories\ClientRepository
 * @covers \Albert\Logging\Repository
 * @covers \Albert\Admin\Connections
 */
class ConnectionTimesTest extends TestCase {

	/**
	 * The database session's time zone before the test.
	 *
	 * @var string
	 */
	private string $time_zone;

	/**
	 * Remember the time zone.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->time_zone = (string) $wpdb->get_var( 'SELECT @@session.time_zone' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test setup.
	}

	/**
	 * Put the time zone back.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->set_time_zone( $this->time_zone );
		parent::tear_down();
	}

	/**
	 * Time zones east and west of UTC.
	 *
	 * @return array<string, array{string}>
	 */
	public function time_zones(): array {
		return [
			'UTC'  => [ '+00:00' ],
			'east' => [ '+05:00' ],
			'west' => [ '-05:00' ],
		];
	}

	/**
	 * A connection made now was made now.
	 *
	 * @dataProvider time_zones
	 *
	 * @param string $time_zone The database's time zone.
	 *
	 * @return void
	 */
	public function test_a_new_connection_is_new( string $time_zone ): void {
		$this->set_time_zone( $time_zone );
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->connect( $user_id );

		$repository = new ClientRepository();
		$this->assertEqualsWithDelta( time(), $repository->getLiveConnections()[0]['created_ts'], 5 );
		$this->assertEqualsWithDelta( time(), $repository->getClientsByUser()[0]->getCreatedAt()->getTimestamp(), 5 );

		$render = new \ReflectionMethod( Connections::class, 'render_user_sessions_view' );
		$render->setAccessible( true );
		ob_start();
		$render->invoke( new Connections(), $user_id );
		$this->assertMatchesRegularExpression( '/\b[1-5] seconds? ago/', (string) ob_get_clean() );
	}

	/**
	 * An ability that ran now was last used now.
	 *
	 * @dataProvider time_zones
	 *
	 * @param string $time_zone The database's time zone.
	 *
	 * @return void
	 */
	public function test_an_ability_run_now_was_used_now( string $time_zone ): void {
		$this->set_time_zone( $time_zone );
		$repository = new LoggingRepository();
		$repository->insert( 'albert/view-post', 1 );

		$this->assertEqualsWithDelta( time(), (int) $repository->latest_for_ability( 'albert/view-post' )->created_ts, 5 );
	}

	/**
	 * Set the database session's time zone.
	 *
	 * @param string $time_zone Such as `+05:00`.
	 *
	 * @return void
	 */
	private function set_time_zone( string $time_zone ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $time_zone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test setup.
	}

	/**
	 * Connect an assistant as a user.
	 *
	 * @param int $user_id The user.
	 *
	 * @return void
	 */
	private function connect( int $user_id ): void {
		$created = ( new ClientRepository() )->createClient( 'Assistant', 'https://example.test/cb', true );
		$client  = new ClientEntity();
		$client->setIdentifier( (string) $created['client_id'] );

		$token = new AccessTokenEntity();
		$token->setIdentifier( 'tok_' . $created['client_id'] );
		$token->setClient( $client );
		$token->setUserIdentifier( (string) $user_id );
		$token->setExpiryDateTime( new DateTimeImmutable( '+1 hour' ) );
		$token->addScope( new ScopeEntity( 'default' ) );

		( new AccessTokenRepository() )->persistNewAccessToken( $token );
	}
}
