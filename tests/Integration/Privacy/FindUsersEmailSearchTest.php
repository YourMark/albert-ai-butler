<?php
/**
 * Integration tests for Find Users' search under privacy mode.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Privacy;

use Albert\Core\UserDetails;
use Albert\Logging\UnloggedInput;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Privacy\UserSearch;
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
		$admin      = self::factory()->user->create( [ 'role' => 'administrator' ] );
		// On a network only a network administrator may edit, and so be shown, every user's details.
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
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
	 * Where a username is an email address, a domain matches it only under Off.
	 *
	 * @dataProvider addressLoginCases
	 *
	 * @param string $mode  Privacy mode.
	 * @param string $term  The search term.
	 * @param bool   $found Whether the user is found.
	 *
	 * @return void
	 */
	public function test_a_domain_does_not_match_an_address_username( string $mode, string $term, bool $found ): void {
		$anna = self::factory()->user->create(
			[
				'user_login'   => 'anna@gmail.com',
				'user_email'   => 'anna@gmail.com',
				'display_name' => 'Anna Smit',
			]
		);
		ConnectionContext::reset();
		update_option( 'albert_privacy_mode', $mode );
		ConnectionContext::set( 'client-1' );

		$result = wp_get_ability( 'albert/find-users' )->execute( [ 'search' => $term ] );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $found, in_array( $anna, array_column( $result['users'], 'id' ), true ) );
	}

	/**
	 * Mode, term, found.
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public static function addressLoginCases(): array {
		return [
			'strict, domain'          => [ 'strict', 'gmail.com', false ],
			'strict, nicename domain' => [ 'strict', 'gmail-com', false ],
			'strict, display name'    => [ 'strict', 'Anna', true ],
			'balanced, domain'        => [ 'balanced', 'gmail.com', false ],
			'balanced, nicename'      => [ 'balanced', 'gmail-com', false ],
			'balanced, host'          => [ 'balanced', 'gmail', false ],
			'balanced, display name'  => [ 'balanced', 'Smit', true ],
			'balanced, whole address' => [ 'balanced', 'anna@gmail.com', true ],
			'off, domain'             => [ 'off', 'gmail.com', true ],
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

	/**
	 * A refused call to core's user query logs no search term inside `where`.
	 *
	 * @return void
	 */
	public function test_a_refused_core_user_query_logs_no_search_term(): void {
		add_filter(
			'albert/abilities/disabled_list',
			static fn( array $disabled ): array => array_merge( $disabled, [ 'core/users-query' ] )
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
				'ability_name' => 'core/users-query',
				'parameters'   => [ 'where' => [ 'search' => 'secret@person.test' ] ],
			],
			'mcp-adapter-execute-ability',
			null,
			$server
		);

		$this->assertWPError( $refused );
		$this->assertStringContainsString( UnloggedInput::MASK, $seen );
		$this->assertStringNotContainsString( 'secret@person.test', $seen );
	}

	/**
	 * Under Strict a term with an `@` finds nobody, not even through an address kept in a username, and the total says nothing.
	 *
	 * @return void
	 */
	public function test_strict_finds_nobody_by_an_address(): void {
		ConnectionContext::reset();
		update_option( 'albert_privacy_mode', 'strict' );
		ConnectionContext::set( 'client-1' );
		self::factory()->user->create(
			[
				'user_login' => 'anna@gmail.com',
				'user_email' => 'anna@gmail.com',
			]
		);

		$result = wp_get_ability( 'albert/find-users' )->execute( [ 'search' => '@gmail.com' ] );

		$this->assertSame( [], $result['users'] );
		$this->assertSame( 0, $result['total'] );
		$this->assertArrayHasKey( 'notice', $result );
	}

	/**
	 * A restricted term with an `@` is never matched partially: Balanced, also for a caller limited to public columns.
	 *
	 * @return void
	 */
	public function test_a_restricted_address_term_is_never_partial(): void {
		ConnectionContext::reset();
		update_option( 'albert_privacy_mode', 'balanced' );
		ConnectionContext::set( 'client-1' );

		foreach ( [ null, UserDetails::SEARCH_COLUMNS ] as $limited ) {
			$plan = UserSearch::plan( '@gmail.com', $limited, 'albert/find-users' );
			$this->assertStringNotContainsString( '*', $plan['search'] );
		}

		ConnectionContext::reset();
		update_option( 'albert_privacy_mode', 'strict' );
		ConnectionContext::set( 'client-1' );
		$plan = UserSearch::plan( 'anna@', UserDetails::SEARCH_COLUMNS, 'albert/find-users' );
		$this->assertTrue( $plan['none'] );
		$this->assertNotSame( '', $plan['notice'] );
	}
}
