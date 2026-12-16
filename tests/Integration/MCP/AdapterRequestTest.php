<?php
/**
 * What an assistant gets from execute-ability, through the adapter's own request handling.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\Database\Tables;
use Albert\Logging\ExecutionObserver;
use Albert\OAuth\AllowedUsers;
use Albert\OAuth\Server\ConnectionContext;
use Albert\OAuth\Server\ResourceServerFactory;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * The same answers on every supported MCP Adapter: 0.7.2 began to check an
 * ability's input before the call reaches Albert's filters.
 *
 * @covers \Albert\MCP\InputErrors
 * @covers \Albert\MCP\CoreExtensions\Extensions
 * @covers \Albert\MCP\DisabledAbilities
 * @covers \Albert\MCP\ToolCallObserver
 */
class AdapterRequestTest extends TestCase {

	use CoreAbilityCalls, McpRequests {
		McpRequests::call insteadof CoreAbilityCalls;
	}

	/**
	 * The connected administrator.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * A connection for an administrator, with every ability switched on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		update_option( 'albert_abilities_saved', true );
		update_option( 'albert_disabled_abilities', [] );

		ResourceServerFactory::reset();
		ConnectionContext::reset();
		ExecutionObserver::reset();

		$this->user_id = self::create_full_administrator();
		wp_update_user(
			[
				'ID'           => $this->user_id,
				'display_name' => 'Zebedee',
			]
		);
		AllowedUsers::add( $this->user_id );
		$this->token = $this->issue_token( $this->user_id );

		$this->ensure_route();
	}

	/**
	 * Remove WordPress's queries and forget the connection.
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
	 * Albert's search on WordPress's user query finds the user.
	 *
	 * @return void
	 */
	public function test_users_query_takes_alberts_search(): void {
		$this->require_core_queries();
		update_option( 'albert_privacy_mode', 'off' );

		$result = $this->execute( 'core/users-query', [ 'where' => [ 'search' => 'Zebedee' ] ] );

		$this->assertTrue( $result['success'] ?? false, $result['text'] );
		$this->assertSame( [ $this->user_id ], array_column( $result['data']['items'], 'id' ) );
	}

	/**
	 * Albert's search and blocks on WordPress's content query work together.
	 *
	 * @return void
	 */
	public function test_content_query_takes_alberts_search_and_blocks(): void {
		$this->require_core_queries();
		$found = self::factory()->post->create(
			[
				'post_title'   => 'Grand opening',
				'post_content' => '<!-- wp:paragraph --><p>Come by</p><!-- /wp:paragraph -->',
			]
		);
		self::factory()->post->create( [ 'post_title' => 'Something else' ] );

		$result = $this->execute(
			'core/content-query',
			[
				'where'   => [
					'type'   => 'post',
					'search' => 'opening',
				],
				'include' => [ 'blocks' ],
			]
		);

		$this->assertTrue( $result['success'] ?? false, $result['text'] );
		$this->assertSame( [ $found ], array_column( $result['data']['items'], 'id' ) );
		$this->assertSame( 'core/paragraph', $result['data']['items'][0]['blocks'][0]['name'] ?? null );
	}

	/**
	 * A field neither WordPress nor Albert knows is still refused.
	 *
	 * @return void
	 */
	public function test_an_unknown_field_beside_alberts_is_refused(): void {
		$this->require_core_queries();

		$result = $this->execute(
			'core/users-query',
			[
				'where' => [
					'search' => 'Zebedee',
					'bogus'  => 1,
				],
			]
		);

		$this->assertFalse( $result['success'] ?? false );
		$this->assertStringContainsString( 'bogus', $result['text'] );
	}

	/**
	 * Wrong input names what the ability accepts, and gets no log row.
	 *
	 * @return void
	 */
	public function test_wrong_input_names_the_accepted_parameters(): void {
		$missing = $this->execute( 'albert/view-post', [ 'post' => 1 ] );
		$this->assertStringContainsString( 'Missing required parameter: `id`', $missing['text'] );
		$this->assertStringContainsString( 'Unrecognised parameters: `post`', $missing['text'] );
		$this->assertStringContainsString( 'Accepted parameters', $missing['text'] );

		$value = $this->execute( 'albert/view-post', [ 'id' => 'abc' ] );
		$this->assertStringContainsString( 'Invalid parameters', $value['text'] );
		$this->assertStringContainsString( 'Accepted parameters', $value['text'] );

		$this->assertSame( [], $this->logged( 'albert/view-post' ) );
	}

	/**
	 * A switched-off ability says so, whatever input came with it, and is logged as blocked.
	 *
	 * @return void
	 */
	public function test_a_switched_off_ability_says_so_on_wrong_input(): void {
		update_option( 'albert_disabled_abilities', [ 'albert/view-post' ] );

		foreach ( [ [ 'id' => 1 ], [ 'id' => 'abc' ] ] as $input ) {
			$this->assertStringContainsString( 'switched off', $this->execute( 'albert/view-post', $input )['text'] );
		}

		$this->assertSame( [ 'warning', 'warning' ], $this->logged( 'albert/view-post' ) );
	}

	/**
	 * Wrong input never gets a caller past the ability's permission check, and the denial is logged once.
	 *
	 * @return void
	 */
	public function test_wrong_input_does_not_skip_the_permission_check(): void {
		add_filter(
			'wp_ability_permission_result',
			static fn( $permission, string $ability ) => $ability === 'albert/view-post' ? new WP_Error( 'albert_test_refused', 'Not for you.' ) : $permission,
			10,
			2
		);

		$ran = did_action( 'wp_ability_invoked' );

		foreach ( [ [ 'id' => 1 ], [ 'id' => 'abc' ] ] as $input ) {
			$result = $this->execute( 'albert/view-post', $input );
			$this->assertTrue( $result['is_error'], $result['text'] );
			$this->assertStringContainsString( 'Not for you.', $result['text'] );
		}

		$this->assertSame( $ran, did_action( 'wp_ability_invoked' ), 'Neither the ability nor the meta-tool ran.' );
		$this->assertSame( [ 'warning', 'warning' ], $this->logged( 'albert/view-post' ) );
	}

	/**
	 * A destructive call is held for approval, and the post stays.
	 *
	 * @return void
	 */
	public function test_a_destructive_call_is_held(): void {
		update_option( 'albert_safe_mode', true );
		$post = self::factory()->post->create();

		$result = $this->execute(
			'albert/delete-post',
			[
				'id'    => $post,
				'force' => true,
			]
		);

		$this->assertStringContainsString( 'queued for approval', $result['text'] );
		$this->assertNotNull( get_post( $post ) );
	}

	/**
	 * Run an ability through execute-ability.
	 *
	 * @param string               $ability    The ability.
	 * @param array<string, mixed> $parameters Its input.
	 *
	 * @return array{is_error: bool, text: string, success?: bool, data?: array<string, mixed>}
	 */
	private function execute( string $ability, array $parameters ): array {
		$response = $this->call(
			'tools/call',
			[
				'name'      => 'mcp-adapter-execute-ability',
				'arguments' => [
					'ability_name' => $ability,
					'parameters'   => $parameters,
				],
			]
		);

		$result = $response['data']['result'] ?? null;
		$this->assertIsArray( $result, $response['json'] );
		$text = (string) ( $result['content'][0]['text'] ?? '' );

		// A connection may not write options, so leave it before the next arrangement.
		ConnectionContext::reset();

		return [
			'is_error' => (bool) ( $result['isError'] ?? false ),
			'text'     => $text,
		] + (array) json_decode( $text, true );
	}

	/**
	 * The statuses of an ability's log rows.
	 *
	 * @param string $ability The ability.
	 *
	 * @return array<int, string>
	 */
	private function logged( string $ability ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the test's own rows.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT status FROM %i WHERE ability_name = %s', Tables::ability_log(), $ability ) );
	}

	/**
	 * Register WordPress's own queries, which came with 7.2.
	 *
	 * @return void
	 */
	private function require_core_queries(): void {
		if ( ! class_exists( 'WP_Abilities_Users' ) || ! class_exists( 'WP_Abilities_Content' ) ) {
			// Only an older WordPress may skip: a silent skip would hide the failure this test is for.
			$this->assertTrue( version_compare( get_bloginfo( 'version' ), '7.2-alpha', '<' ), 'WordPress 7.2 and later have both queries.' );
			$this->markTestSkipped( 'Needs WordPress 7.2\'s core abilities.' );
		}

		$this->register_core();
	}
}
