<?php
/**
 * Integration tests for Find Users' search under privacy mode.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Privacy;

use Albert\Logging\UnloggedInput;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;

/**
 * Find Users matches email addresses as privacy mode allows, and its search term is never logged.
 *
 * @covers \Albert\Abilities\WordPress\Users\FindUsers::execute
 * @covers \Albert\Privacy\UserSearch
 * @covers \Albert\Logging\UnloggedInput
 */
class FindUsersEmailSearchTest extends TestCase {

	/**
	 * The user searched for.
	 *
	 * @var int
	 */
	private int $jane;

	/**
	 * Create the user and connect as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->jane = self::factory()->user->create(
			[
				'user_login'   => 'jane_login',
				'user_email'   => 'jane@albert.test',
				'display_name' => 'Jane Doe',
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		ConnectionContext::set( 'client-1' );
	}

	/**
	 * Close the connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * Under each privacy mode an email address matches as agreed.
	 *
	 * @dataProvider cases
	 *
	 * @param string    $mode    Privacy mode.
	 * @param string    $term    The search term.
	 * @param bool      $found   Whether Jane is found.
	 * @param bool      $notice  Whether the result explains why not.
	 * @param bool|null $allowed What `albert/privacy/allow_email_search` returns, or null to leave it.
	 *
	 * @return void
	 */
	public function test_email_search_follows_privacy_mode( string $mode, string $term, bool $found, bool $notice, ?bool $allowed = null ): void {
		// The connection takes the mode in force when it opens.
		ConnectionContext::reset();
		update_option( 'albert_privacy_mode', $mode );
		ConnectionContext::set( 'client-1' );
		if ( $allowed !== null ) {
			add_filter( 'albert/privacy/allow_email_search', $allowed ? '__return_true' : '__return_false' );
		}

		$result = wp_get_ability( 'albert/find-users' )->execute( [ 'search' => $term ] );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $found, in_array( $this->jane, array_column( $result['users'], 'id' ), true ) );
		$this->assertSame( $notice, isset( $result['notice'] ) );
	}

	/**
	 * Mode, term, found, notice, filter.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool, 3: bool, 4?: bool}>
	 */
	public static function cases(): array {
		return [
			'strict, whole address'        => [ 'strict', 'jane@albert.test', false, true ],
			'strict, name'                 => [ 'strict', 'Jane', true, false ],
			'strict, username'             => [ 'strict', 'jane_login', true, false ],
			'strict, 1.6.0 by filter'      => [ 'strict', '@albert.test', true, false, true ],
			'balanced, whole address'      => [ 'balanced', 'JANE@albert.test', true, false ],
			'balanced, domain'             => [ 'balanced', '@albert.test', false, true ],
			'balanced, part without @'     => [ 'balanced', 'albert.test', false, false ],
			'balanced, 1.6.0 by filter'    => [ 'balanced', 'albert.test', true, false, true ],
			'off, part of an address'      => [ 'off', '@albert.test', true, false ],
			'off, email search closed off' => [ 'off', '@albert.test', false, false, false ],
		];
	}

	/**
	 * Without a connection Find Users searches as in 1.6.0, whatever the mode.
	 *
	 * @return void
	 */
	public function test_other_callers_search_as_before(): void {
		update_option( 'albert_privacy_mode', 'strict' );
		ConnectionContext::reset();

		$result = wp_get_ability( 'albert/find-users' )->execute( [ 'search' => '@albert.test' ] );

		$this->assertContains( $this->jane, array_column( $result['users'], 'id' ) );
		$this->assertArrayNotHasKey( 'notice', $result );
	}

	/**
	 * The search term reaches no observer: not the invocation relay, not after_execute.
	 *
	 * @return void
	 */
	public function test_the_search_term_is_never_logged(): void {
		$seen = [];
		$spy  = static function ( ...$args ) use ( &$seen ): void {
			$seen[] = wp_json_encode( $args );
		};
		add_action( 'albert/abilities/invoked', $spy, 10, 2 );
		add_action( 'albert/abilities/after_execute', $spy, 10, 2 );

		wp_get_ability( 'albert/find-users' )->execute( [ 'search' => 'jane@albert.test' ] );

		$this->assertCount( 2, $seen );
		foreach ( $seen as $payload ) {
			$this->assertStringNotContainsString( 'jane@albert.test', $payload );
			$this->assertStringContainsString( UnloggedInput::MASK, $payload );
		}
	}

	/**
	 * A call refused because Find Users is switched off logs no search term either.
	 *
	 * @return void
	 */
	public function test_a_refused_call_logs_no_search_term(): void {
		// The environment policy may switch read abilities on; the filter has the last word.
		add_filter(
			'albert/abilities/disabled_list',
			static fn( array $disabled ): array => array_merge( $disabled, [ 'albert/find-users' ] )
		);
		$seen = '';
		add_action(
			'albert/abilities/after_execute',
			static function ( $ability, $args ) use ( &$seen ): void {
				$seen .= wp_json_encode( $args );
			},
			10,
			2
		);
		$server = $this->createMock( \WP\MCP\Core\McpServer::class );
		$server->method( 'get_server_id' )->willReturn( \Albert\MCP\Server::SERVER_ID );

		$refused = ( new \Albert\MCP\DisabledAbilities() )->refuse(
			[
				'ability_name' => 'albert/find-users',
				'parameters'   => [ 'search' => 'jane@albert.test' ],
			],
			'mcp-adapter-execute-ability',
			null,
			$server
		);

		$this->assertWPError( $refused );
		$this->assertStringContainsString( UnloggedInput::MASK, $seen );
		$this->assertStringNotContainsString( 'jane@albert.test', $seen );
	}
}
