<?php
/**
 * Integration tests for Albert's extensions to WordPress 7.2's user and content queries.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\Core\AbilitiesState;
use Albert\MCP\CoreExtensions\ExtendedCallScope;
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP\MCP\Abilities\DiscoverAbilitiesAbility;
use WP\MCP\Abilities\ExecuteAbilityAbility;
use WP\MCP\Abilities\GetAbilityInfoAbility;
use WP\MCP\Core\McpServer;
use WP_Error;

/**
 * Core's queries gain search, ordering and term filters on Albert's MCP calls, and nowhere else.
 *
 * Runs core's real abilities, so it needs WordPress 7.2. Each call goes the
 * way the adapter sends it: `mcp_adapter_pre_tool_call`, the meta-tool's
 * callback, then `mcp_adapter_tool_call_result`.
 *
 * @covers \Albert\MCP\CoreExtensions\Extensions
 * @covers \Albert\MCP\CoreExtensions\UsersQuerySearch
 * @covers \Albert\MCP\CoreExtensions\ContentQueryFilters
 * @covers \Albert\Privacy\UserSearch
 */
class CoreExtensionsTest extends TestCase {

	/**
	 * Abilities registered here, to remove afterwards.
	 *
	 * @var list<string>
	 */
	private array $registered = [];

	/**
	 * What each core class registered here: trunk's classes register more than one ability.
	 *
	 * @var array<string, list<string>>
	 */
	private array $by_class = [];

	/**
	 * The user searched for.
	 *
	 * @var int
	 */
	private int $jane;

	/**
	 * Register core's real queries and create a user to find.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WP_Abilities_Users' ) || ! class_exists( 'WP_Abilities_Content' ) ) {
			$this->markTestSkipped( 'Needs WordPress 7.2\'s core abilities.' );
		}

		$this->jane = self::factory()->user->create(
			[
				'user_login'   => 'jane_login',
				'user_email'   => 'Jane@Albert.test',
				'display_name' => 'Jane Doe',
				'role'         => 'author',
			]
		);
		self::factory()->user->create(
			[
				'user_login'   => 'piet',
				'user_email'   => 'piet@albert.test',
				'display_name' => 'Piet Jansen',
				'role'         => 'author',
			]
		);

		$this->register_core();
		AbilitiesState::set_enabled( 'core/content-query', true );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( 'albert_privacy_mode', 'off' );
	}

	/**
	 * Remove core's queries and close any connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->registered as $id ) {
			wp_unregister_ability( $id );
		}
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * REST and a direct `execute()` meet core exactly as it ships.
	 *
	 * @return void
	 */
	public function test_the_registry_keeps_core_as_it_ships(): void {
		$where = wp_get_ability( 'core/users-query' )->get_input_schema()['properties']['where']['properties'];
		$this->assertArrayNotHasKey( 'search', $where );
		$this->assertArrayNotHasKey( 'search_notice', wp_get_ability( 'core/users-query' )->get_output_schema()['properties'] );
		$this->assertArrayNotHasKey( 'orderby', wp_get_ability( 'core/content-query' )->get_input_schema()['properties'] );

		$direct = wp_get_ability( 'core/users-query' )->execute( [ 'where' => [ 'search' => 'Jane' ] ] );
		$this->assertInstanceOf( WP_Error::class, $direct, 'Core refuses the property it does not have.' );

		$request = new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/core/users-query' );
		$rest    = rest_do_request( $request );
		if ( $rest->get_status() === 200 ) {
			$this->assertArrayNotHasKey( 'search', $rest->get_data()['input_schema']['properties']['where']['properties'] );
		}
	}

	/**
	 * Albert's server and the adapter's default server describe the extra properties; another server does not.
	 *
	 * @return void
	 */
	public function test_get_ability_info_describes_the_extensions_where_albert_serves(): void {
		foreach ( [ Server::SERVER_ID, ExtendedCallScope::DEFAULT_SERVER_ID ] as $server ) {
			$info = $this->info( 'core/users-query', $server );
			$this->assertArrayHasKey( 'search', $info['input_schema']['properties']['where']['properties'], $server );
			$this->assertArrayHasKey( 'search_notice', $info['output_schema']['properties'], $server );
			$this->assertStringContainsString( 'where.search', $info['description'], $server );
		}

		$content = $this->info( 'core/content-query', Server::SERVER_ID );
		$this->assertArrayHasKey( 'terms', $content['input_schema']['properties']['where']['properties'] );
		$this->assertArrayHasKey( 'orderby', $content['input_schema']['properties'] );

		$other = $this->info( 'core/users-query', 'woocommerce-mcp' );
		$this->assertArrayNotHasKey( 'search', $other['input_schema']['properties']['where']['properties'] );
		$this->assertSame( wp_get_ability( 'core/users-query' )->get_description(), $other['description'] );
	}

	/**
	 * Discovery names the extra input in the description, on extended calls only.
	 *
	 * @return void
	 */
	public function test_discovery_names_the_extensions(): void {
		$find = static function ( array $result ): string {
			foreach ( $result['abilities'] as $entry ) {
				if ( $entry['name'] === 'core/users-query' ) {
					return $entry['description'];
				}
			}
			return '';
		};

		$this->assertStringContainsString( 'where.search', $find( $this->discover( Server::SERVER_ID ) ) );
		$this->assertStringNotContainsString( 'where.search', $find( $this->discover( 'woocommerce-mcp' ) ) );
	}

	/**
	 * Discovery lists the content query to a user who may run it, though core's check needs `where.type`.
	 *
	 * @return void
	 */
	public function test_discovery_lists_the_content_query_to_who_may_run_it(): void {
		$names = static fn( array $result ): array => array_column( $result['abilities'], 'name' );

		$this->assertContains( 'core/content-query', $names( $this->discover( Server::SERVER_ID ) ) );

		wp_set_current_user( 0 );
		$this->assertNotContains( 'core/content-query', $names( $this->discover( Server::SERVER_ID ) ) );
	}

	/**
	 * A search by name finds the user through Albert's server and the default server, never through another.
	 *
	 * @return void
	 */
	public function test_searches_users_by_name(): void {
		foreach ( [ Server::SERVER_ID, ExtendedCallScope::DEFAULT_SERVER_ID ] as $server ) {
			$result = $this->call( 'core/users-query', $this->users_input( 'Jane' ), $server );
			$this->assertTrue( $result['success'], $server );
			$this->assertSame( [ $this->jane ], array_column( $result['data']['items'], 'id' ), $server );
			$this->assertSame( 1, $result['data']['pagination']['total'], $server );
		}

		$other = $this->call( 'core/users-query', $this->users_input( 'Jane' ), 'woocommerce-mcp' );
		$this->assertFalse( $other['success'], 'Another server gets core as it ships.' );
	}

	/**
	 * Without extra input the result is core's, byte for byte, and no query hook is left behind.
	 *
	 * @return void
	 */
	public function test_without_extra_input_the_result_is_cores(): void {
		$input  = [ 'fields' => [ 'id', 'name', 'email' ] ];
		$direct = wp_get_ability( 'core/users-query' )->execute( $input );
		$mcp    = $this->call( 'core/users-query', $input, Server::SERVER_ID );

		$this->assertSame( wp_json_encode( $direct ), wp_json_encode( $mcp['data'] ) );

		$this->call( 'core/users-query', $this->users_input( 'Jane' ), Server::SERVER_ID );
		$this->assertSame( wp_json_encode( $direct ), wp_json_encode( wp_get_ability( 'core/users-query' )->execute( $input ) ), 'The search did not leak into the next call.' );
	}

	/**
	 * A property core or another plugin already declares wins: Albert's backs off.
	 *
	 * @return void
	 */
	public function test_backs_off_when_the_registry_has_the_property(): void {
		$claimed = static function ( array $args, string $name ): array {
			if ( $name === 'core/users-query' ) {
				$args['input_schema']['properties']['where']['properties']['search'] = [
					'type'        => 'string',
					'description' => 'Their search.',
				];
				$args['output_schema']['properties']['search_notice']                = [ 'type' => 'string' ];
			}
			return $args;
		};
		add_filter( 'wp_register_ability_args', $claimed, 10, 2 );
		$this->reregister( 'core/users-query', 'WP_Abilities_Users' );

		$info = $this->info( 'core/users-query', Server::SERVER_ID );
		$this->assertSame( 'Their search.', $info['input_schema']['properties']['where']['properties']['search']['description'] );
		$this->assertStringNotContainsString( 'where.search', $info['description'] );

		$args = apply_filters( 'mcp_adapter_pre_tool_call', $this->execute_args( 'core/users-query', $this->users_input( 'Jane' ) ), 'mcp-adapter-execute-ability', null, $this->server( Server::SERVER_ID ) );
		$this->assertSame( 'Jane', $args['parameters']['where']['search'], 'Left in for whoever declared it.' );
	}

	/**
	 * Another plugin's result filter still runs, and what it changed survives.
	 *
	 * @return void
	 */
	public function test_another_plugins_result_filter_survives(): void {
		$shout = static function ( $result, string $name ) {
			if ( $name === 'core/users-query' && is_array( $result ) ) {
				foreach ( $result['items'] as $i => $item ) {
					$result['items'][ $i ]['name'] = strtoupper( $item['name'] );
				}
			}
			return $result;
		};
		add_filter( 'wp_ability_execute_result', $shout, 10, 2 );

		$result = $this->call( 'core/users-query', $this->users_input( 'Jane' ), Server::SERVER_ID );

		$this->assertSame( 'JANE DOE', $result['data']['items'][0]['name'] );
	}

	/**
	 * Under each privacy mode an email address matches as agreed, and the filter brings back 1.6.0's search.
	 *
	 * @dataProvider emailCases
	 *
	 * @param string $mode    Privacy mode.
	 * @param string $term    The search term.
	 * @param bool   $found   Whether Jane is found.
	 * @param bool   $notice  Whether the result explains why not.
	 * @param bool   $allowed What `albert/privacy/allow_email_search` returns, or null to leave it.
	 *
	 * @return void
	 */
	public function test_email_search_follows_privacy_mode( string $mode, string $term, bool $found, bool $notice, ?bool $allowed = null ): void {
		update_option( 'albert_privacy_mode', $mode );
		ConnectionContext::set( 'client-1' );
		if ( $allowed !== null ) {
			add_filter( 'albert/privacy/allow_email_search', $allowed ? '__return_true' : '__return_false' );
		}

		$result = $this->call( 'core/users-query', $this->users_input( $term ), Server::SERVER_ID );

		$this->assertTrue( $result['success'], (string) ( $result['error'] ?? '' ) );
		$this->assertSame( $found, in_array( $this->jane, array_column( $result['data']['items'], 'id' ), true ) );
		$this->assertSame( $notice, isset( $result['data']['search_notice'] ) );
	}

	/**
	 * Mode, term, found, notice, filter.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool, 3: bool, 4?: bool}>
	 */
	public static function emailCases(): array {
		return [
			'strict, whole address'       => [ 'strict', 'jane@albert.test', false, true ],
			'strict, name'                => [ 'strict', 'Jane', true, false ],
			'strict, allowed by filter'   => [ 'strict', 'albert.test', true, false, true ],
			'balanced, whole address'     => [ 'balanced', 'jane@albert.test', true, false ],
			'balanced, domain'            => [ 'balanced', '@albert.test', false, true ],
			'balanced, wildcard'          => [ 'balanced', '*@albert.test', false, true ],
			'balanced, part without @'    => [ 'balanced', 'albert.test', false, false ],
			'balanced, allowed by filter' => [ 'balanced', 'albert.test', true, false, true ],
			'off, part of an address'     => [ 'off', '@albert.test', true, false ],
			'off, closed by filter'       => [ 'off', '@albert.test', false, false, false ],
		];
	}

	/**
	 * Under Strict a term with an `@` finds nobody through core's query either, and says why.
	 *
	 * @return void
	 */
	public function test_strict_finds_nobody_by_an_address(): void {
		update_option( 'albert_privacy_mode', 'strict' );
		self::factory()->user->create(
			[
				'user_login' => 'anna@gmail.com',
				'user_email' => 'anna@gmail.com',
			]
		);
		ConnectionContext::set( 'client-1' );

		$result = $this->call( 'core/users-query', $this->users_input( '@gmail.com' ), Server::SERVER_ID );

		$this->assertSame( [], $result['data']['items'] );
		$this->assertSame( 0, $result['data']['pagination']['total'] );
		$this->assertArrayHasKey( 'search_notice', $result['data'] );
	}

	/**
	 * Where a username is an email address, a domain or its nicename form does not list it.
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
		if ( $found && is_multisite() ) {
			$this->markTestSkipped( 'A site administrator on a network searches the public columns only, which hold no address.' );
		}
		$anna = self::factory()->user->create(
			[
				'user_login'   => 'anna@gmail.com',
				'user_email'   => 'anna@gmail.com',
				'display_name' => 'Anna Smit',
			]
		);
		update_option( 'albert_privacy_mode', $mode );
		ConnectionContext::set( 'client-1' );

		$result = $this->call( 'core/users-query', $this->users_input( $term ), Server::SERVER_ID );

		$this->assertTrue( $result['success'], (string) ( $result['error'] ?? '' ) );
		$this->assertSame( $found, in_array( $anna, array_column( $result['data']['items'], 'id' ), true ) );
	}

	/**
	 * Mode, term, found.
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public static function addressLoginCases(): array {
		return [
			'strict, domain'         => [ 'strict', 'gmail.com', false ],
			'strict, nicename'       => [ 'strict', 'gmail-com', false ],
			'balanced, domain'       => [ 'balanced', 'gmail.com', false ],
			'balanced, nicename'     => [ 'balanced', 'gmail-com', false ],
			'balanced, display name' => [ 'balanced', 'Anna', true ],
			'off, domain'            => [ 'off', 'gmail.com', true ],
		];
	}

	/**
	 * A caller who may not list users searches what REST lets them: names and slugs, not email.
	 *
	 * @return void
	 */
	public function test_a_caller_without_list_users_searches_public_columns_only(): void {
		self::factory()->post->create( [ 'post_author' => $this->jane ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$by_name  = $this->call( 'core/users-query', $this->users_input( 'Jane Doe' ), Server::SERVER_ID );
		$by_email = $this->call( 'core/users-query', $this->users_input( 'Jane@Albert.test' ), Server::SERVER_ID );

		$this->assertSame( [ $this->jane ], array_column( $by_name['data']['items'], 'id' ) );
		$this->assertSame( [], $by_email['data']['items'] );
	}

	/**
	 * A refused call never shapes a query: core's and Premium's permission come first.
	 *
	 * @return void
	 */
	public function test_a_refused_call_changes_nothing(): void {
		wp_set_current_user( 0 );

		$result = $this->call( 'core/users-query', $this->users_input( 'Jane' ), Server::SERVER_ID );

		$this->assertFalse( $result['success'] );
		$this->assertFalse( has_action( 'pre_get_users' ) && $this->has_closure( 'pre_get_users' ) );
	}

	/**
	 * Privacy mode masks the people found; the notice holds no personal data.
	 *
	 * @return void
	 */
	public function test_found_users_are_masked_under_privacy_mode(): void {
		update_option( 'albert_privacy_mode', 'strict' );
		ConnectionContext::set( 'client-1' );

		$result = $this->call( 'core/users-query', $this->users_input( 'Jane' ), Server::SERVER_ID );

		$this->assertSame( $this->jane, $result['data']['items'][0]['id'] );
		$this->assertStringNotContainsString( 'Jane', $result['data']['items'][0]['name'] );
	}

	/**
	 * Content: full-text search, a term filter and ordering, on core's listing.
	 *
	 * @return void
	 */
	public function test_content_search_terms_and_order(): void {
		$news  = self::factory()->category->create( [ 'name' => 'News' ] );
		$apple = self::factory()->post->create(
			[
				'post_title'   => 'Apple pie',
				'post_content' => 'A recipe with cinnamon.',
			]
		);
		$bread = self::factory()->post->create(
			[
				'post_title'    => 'Banana bread',
				'post_content'  => 'Also cinnamon.',
				'post_category' => [ $news ],
			]
		);
		self::factory()->post->create( [ 'post_title' => 'Carrots' ] );

		$search = $this->call(
			'core/content-query',
			[
				'where'   => [
					'type'   => 'post',
					'search' => 'cinnamon',
				],
				'orderby' => 'title',
				'order'   => 'asc',
			],
			Server::SERVER_ID
		);
		$this->assertSame( [ $apple, $bread ], array_column( $search['data']['items'], 'id' ) );

		$terms = $this->call(
			'core/content-query',
			[
				'where' => [
					'type'  => 'post',
					'terms' => [ 'category' => [ $news ] ],
				],
			],
			Server::SERVER_ID
		);
		$this->assertSame( [ $bread ], array_column( $terms['data']['items'], 'id' ) );
		$this->assertSame( 1, $terms['data']['pagination']['total'] );
	}

	/**
	 * Another author's password-protected post is not found by what it says.
	 *
	 * @return void
	 */
	public function test_content_search_keeps_others_protected_posts_out(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		self::factory()->post->create(
			[
				'post_content'  => 'secretword',
				'post_password' => 'pw',
			]
		);
		wp_set_current_user( $author );

		$result = $this->call(
			'core/content-query',
			[
				'where' => [
					'type'   => 'post',
					'search' => 'secretword',
				],
			],
			Server::SERVER_ID
		);

		$this->assertSame( [], $result['data']['items'] );
		$this->assertSame( 0, $result['data']['pagination']['total'] );
	}

	/**
	 * A plugin that suppresses the query's filters does not lift the password guard.
	 *
	 * @return void
	 */
	public function test_content_search_keeps_its_guards_when_filters_are_suppressed(): void {
		$suppress = static function ( \WP_Query $query ): void {
			$query->set( 'suppress_filters', true );
		};
		add_action( 'pre_get_posts', $suppress, 1 );

		try {
			$this->test_content_search_keeps_others_protected_posts_out();
		} finally {
			remove_action( 'pre_get_posts', $suppress, 1 );
		}
	}

	/**
	 * A taxonomy the post type lacks, and relevance without a search, are refused before anything runs.
	 *
	 * @return void
	 */
	public function test_content_refuses_filters_it_cannot_honour(): void {
		$taxonomy = $this->call(
			'core/content-query',
			[
				'where' => [
					'type'  => 'page',
					'terms' => [ 'category' => [ 1 ] ],
				],
			],
			Server::SERVER_ID
		);
		$this->assertInstanceOf( WP_Error::class, $taxonomy );

		$relevance = $this->call(
			'core/content-query',
			[
				'where'   => [ 'type' => 'post' ],
				'orderby' => 'relevance',
			],
			Server::SERVER_ID
		);
		$this->assertInstanceOf( WP_Error::class, $relevance );

		$invalid = $this->call(
			'core/content-query',
			[
				'where'   => [ 'type' => 'post' ],
				'orderby' => 'random',
			],
			Server::SERVER_ID
		);
		$this->assertInstanceOf( WP_Error::class, $invalid, 'Extra input is validated against its schema.' );
	}

	/**
	 * Core's content query switched off for connections stays refused, and leaves no hook behind.
	 *
	 * @return void
	 */
	public function test_switched_off_content_query_stays_off(): void {
		AbilitiesState::set_enabled( 'core/content-query', false );
		ConnectionContext::set( 'client-1' );

		$result = $this->call(
			'core/content-query',
			[
				'where' => [
					'type'   => 'post',
					'search' => 'x',
				],
			],
			Server::SERVER_ID
		);

		$this->assertTrue( is_wp_error( $result ) || $result['success'] === false );
		$this->assertFalse( $this->has_closure( 'pre_get_posts' ) );
	}

	/**
	 * Search cannot probe the text of drafts the caller cannot read; an editor still finds them.
	 *
	 * @return void
	 */
	public function test_content_search_cannot_probe_others_drafts(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		self::factory()->post->create(
			[
				'post_author'  => $author,
				'post_status'  => 'draft',
				'post_content' => 'unreleasedword',
			]
		);
		$input = [
			'where' => [
				'type'   => 'post',
				'status' => [ 'draft' ],
				'search' => 'unreleasedword',
			],
		];

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$contributor = $this->call( 'core/content-query', $input, Server::SERVER_ID );
		$this->assertSame( 0, $contributor['data']['pagination']['total'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$editor = $this->call( 'core/content-query', $input, Server::SERVER_ID );
		$this->assertSame( 1, $editor['data']['pagination']['total'] );
	}

	/**
	 * A caller's own private post matches their search.
	 *
	 * @return void
	 */
	public function test_content_search_finds_the_callers_own_private_post(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		self::factory()->post->create(
			[
				'post_author'  => $contributor,
				'post_status'  => 'private',
				'post_content' => 'ownprivateword',
			]
		);
		wp_set_current_user( $contributor );

		$result = $this->call( 'core/content-query', $this->content_search( 'ownprivateword', 'private' ), Server::SERVER_ID );

		$this->assertSame( 1, $result['data']['pagination']['total'] );
	}

	/**
	 * Someone who may read private posts but not edit others' finds another author's private post, not their draft.
	 *
	 * @return void
	 */
	public function test_content_search_follows_read_private_posts(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		foreach ( [ 'private', 'draft' ] as $status ) {
			self::factory()->post->create(
				[
					'post_author'  => $author,
					'post_status'  => $status,
					'post_content' => 'sharedword',
				]
			);
		}
		add_role(
			'albert_reader',
			'Reader',
			[
				'read'               => true,
				'edit_posts'         => true,
				'read_private_posts' => true,
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'albert_reader' ] ) );

		$private = $this->call( 'core/content-query', $this->content_search( 'sharedword', 'private' ), Server::SERVER_ID );
		$draft   = $this->call( 'core/content-query', $this->content_search( 'sharedword', 'draft' ), Server::SERVER_ID );

		remove_role( 'albert_reader' );
		$this->assertSame( 1, $private['data']['pagination']['total'] );
		$this->assertSame( 0, $draft['data']['pagination']['total'] );
	}

	/**
	 * Content-query input for a search in one status.
	 *
	 * @param string $term   The search term.
	 * @param string $status The status.
	 *
	 * @return array<string, mixed>
	 */
	private function content_search( string $term, string $status ): array {
		return [
			'where' => [
				'type'   => 'post',
				'status' => [ $status ],
				'search' => $term,
			],
		];
	}

	/**
	 * A search that sanitises to nothing is refused instead of listing everything.
	 *
	 * @return void
	 */
	public function test_an_empty_search_is_refused(): void {
		foreach ( [ '<b></b>', '*', ' * ' ] as $term ) {
			$this->assertInstanceOf( WP_Error::class, $this->call( 'core/users-query', $this->users_input( $term ), Server::SERVER_ID ), $term );
		}

		$content = $this->call(
			'core/content-query',
			[
				'where' => [
					'type'   => 'post',
					'search' => '<b></b>',
				],
			],
			Server::SERVER_ID
		);
		$this->assertInstanceOf( WP_Error::class, $content );
	}

	/**
	 * Another post query running while core's ability runs keeps its own arguments.
	 *
	 * @return void
	 */
	public function test_an_unrelated_post_query_is_left_alone(): void {
		self::factory()->post->create( [ 'post_title' => 'Cinnamon' ] );
		$seen  = null;
		$other = static function ( string $name ) use ( &$seen ): void {
			if ( $name === 'core/content-query' ) {
				$query = new \WP_Query(
					[
						'post_type'           => 'post',
						'ignore_sticky_posts' => true,
						'posts_per_page'      => 5,
					]
				);
				$seen  = $query->get( 's' );
			}
		};
		add_action( 'wp_before_execute_ability', $other, 20 );

		$result = $this->call(
			'core/content-query',
			[
				'where' => [
					'type'   => 'post',
					'search' => 'cinnamon',
				],
			],
			Server::SERVER_ID
		);

		$this->assertSame( 1, $result['data']['pagination']['total'] );
		$this->assertSame( '', $seen );
	}

	/**
	 * When core returns without querying, the search ends with core's call, not on a user query after it.
	 *
	 * @return void
	 */
	public function test_a_search_ends_with_cores_call_when_core_does_not_query(): void {
		// Listed in core's schema, gone by the time core resolves it: core returns an empty page unqueried.
		register_post_type( 'albert_gone', [ 'public' => true ] );
		$this->reregister( 'core/users-query', 'WP_Abilities_Users' );
		unregister_post_type( 'albert_gone' );

		$everyone = count( get_users( [ 'fields' => 'ID' ] ) );
		$seen     = null;
		$after    = static function ( string $name ) use ( &$seen ): void {
			if ( $name === 'core/users-query' ) {
				$seen = count( get_users( [ 'fields' => 'ID' ] ) );
			}
		};
		add_action( 'wp_after_execute_ability', $after );

		$input                                 = $this->users_input( 'Jane' );
		$input['where']['has_published_posts'] = [ 'albert_gone' ];
		$result                                = $this->call( 'core/users-query', $input, Server::SERVER_ID );

		$this->assertTrue( $result['success'] );
		$this->assertSame( [], $result['data']['items'] );
		$this->assertSame( $everyone, $seen, 'Another plugin\'s user query keeps its own arguments.' );
	}

	/**
	 * A call that fails before core queries leaves no search behind for the loggers.
	 *
	 * Core skips `wp_after_execute_ability` on an error.
	 *
	 * @return void
	 */
	public function test_a_search_ends_when_cores_call_fails(): void {
		$fail = static function ( array $args, string $name ): array {
			if ( $name === 'core/users-query' ) {
				$args['execute_callback'] = static fn() => new WP_Error( 'users_failed', 'Failed before the query.' );
			}
			return $args;
		};
		add_filter( 'wp_register_ability_args', $fail, 99, 2 );
		$this->reregister( 'core/users-query', 'WP_Abilities_Users' );
		remove_filter( 'wp_register_ability_args', $fail, 99 );

		$left    = null;
		$observe = function ( mixed $result ) use ( &$left ): mixed {
			$left = $this->has_closure( 'pre_get_users' );
			return $result;
		};
		add_filter( 'wp_ability_execute_result', $observe, PHP_INT_MAX );
		$result = $this->call( 'core/users-query', $this->users_input( 'Jane' ), Server::SERVER_ID );
		remove_filter( 'wp_ability_execute_result', $observe, PHP_INT_MAX );

		$this->assertFalse( $result['success'] );
		$this->assertFalse( $left, 'Gone before anything that observes the failure runs.' );
	}

	/**
	 * Users-query input for a search.
	 *
	 * @param string $term The search term.
	 *
	 * @return array<string, mixed>
	 */
	private function users_input( string $term ): array {
		return [
			'where'  => [ 'search' => $term ],
			'fields' => [ 'id', 'name' ],
		];
	}

	/**
	 * Execute-ability arguments.
	 *
	 * @param string               $ability    The ability.
	 * @param array<string, mixed> $parameters Its input.
	 *
	 * @return array<string, mixed>
	 */
	private function execute_args( string $ability, array $parameters ): array {
		return [
			'ability_name' => $ability,
			'parameters'   => $parameters,
		];
	}

	/**
	 * Call an ability through execute-ability as the adapter does.
	 *
	 * @param string               $ability    The ability.
	 * @param array<string, mixed> $parameters Its input.
	 * @param string               $server_id  The server's id.
	 *
	 * @return mixed The meta-tool result, or the WP_Error the pre-call filter returned.
	 */
	private function call( string $ability, array $parameters, string $server_id ): mixed {
		$server = $this->server( $server_id );
		$args   = apply_filters( 'mcp_adapter_pre_tool_call', $this->execute_args( $ability, $parameters ), 'mcp-adapter-execute-ability', null, $server );
		if ( is_wp_error( $args ) ) {
			return $args;
		}

		return apply_filters( 'mcp_adapter_tool_call_result', ExecuteAbilityAbility::execute( $args ), $args, 'mcp-adapter-execute-ability', null, $server );
	}

	/**
	 * Get-ability-info as the adapter returns it.
	 *
	 * @param string $ability   The ability.
	 * @param string $server_id The server's id.
	 *
	 * @return array<string, mixed>
	 */
	private function info( string $ability, string $server_id ): array {
		$args = [ 'ability_name' => $ability ];

		return apply_filters( 'mcp_adapter_tool_call_result', GetAbilityInfoAbility::execute( $args ), $args, 'mcp-adapter-get-ability-info', null, $this->server( $server_id ) );
	}

	/**
	 * Discover-abilities as the adapter returns it.
	 *
	 * @param string $server_id The server's id.
	 *
	 * @return array<string, mixed>
	 */
	private function discover( string $server_id ): array {
		return apply_filters( 'mcp_adapter_tool_call_result', DiscoverAbilitiesAbility::execute( [] ), [], 'mcp-adapter-discover-abilities', null, $this->server( $server_id ) );
	}

	/**
	 * A server with the given id.
	 *
	 * @param string $id Server id.
	 *
	 * @return McpServer
	 */
	private function server( string $id ): McpServer {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( $id );

		return $server;
	}

	/**
	 * Whether a closure, as the extensions add, is hooked on an action.
	 *
	 * @param string $hook The action.
	 *
	 * @return bool
	 */
	private function has_closure( string $hook ): bool {
		global $wp_filter;

		foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : [] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( $callback['function'] instanceof \Closure ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Register core's two queries, which the test suite unhooks.
	 *
	 * @return void
	 */
	private function register_core(): void {
		$this->during(
			'wp_abilities_api_categories_init',
			static function (): void {
				foreach ( [ 'user', 'content' ] as $slug ) {
					if ( ! wp_has_ability_category( $slug ) ) {
						wp_register_ability_category(
							$slug,
							[
								'label'       => ucfirst( $slug ),
								'description' => 'Test category.',
							]
						);
					}
				}
			}
		);

		$this->reregister( 'core/users-query', 'WP_Abilities_Users' );
		$this->reregister( 'core/content-query', 'WP_Abilities_Content' );
	}

	/**
	 * Register one of core's classes afresh, removing every ability it registered before.
	 *
	 * @param string $id         The ability it registers.
	 * @param string $core_class The core class.
	 *
	 * @return void
	 */
	private function reregister( string $id, string $core_class ): void {
		foreach ( array_unique( array_merge( $this->by_class[ $core_class ] ?? [], [ $id ] ) ) as $previous ) {
			if ( wp_has_ability( $previous ) ) {
				wp_unregister_ability( $previous );
			}
		}

		$this->during(
			'wp_abilities_api_init',
			function () use ( $id, $core_class ): void {
				$before = array_keys( wp_get_abilities() );
				( new $core_class() )->register();
				$added                         = array_values( array_diff( array_keys( wp_get_abilities() ), $before ) );
				$this->by_class[ $core_class ] = array_values( array_unique( array_merge( $this->by_class[ $core_class ] ?? [], $added ) ) );
				$this->registered              = array_values( array_unique( array_merge( $this->registered, $added, [ $id ] ) ) );
			}
		);
	}

	/**
	 * Run a callback while the given one-shot action reports as in progress.
	 *
	 * @param string   $action   Action name.
	 * @param callable $callback What to run.
	 *
	 * @return void
	 */
	private function during( string $action, callable $callback ): void {
		global $wp_current_filter;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP core's own abilities tests use this pattern.
		$wp_current_filter[] = $action;

		try {
			$callback();
		} finally {
			array_pop( $wp_current_filter );
		}
	}
}
