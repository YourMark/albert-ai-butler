<?php
/**
 * View Image over Albert's MCP route.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\Database\Tables;
use Albert\Logging\ExecutionObserver;
use Albert\MCP\DirectTools;
use Albert\OAuth\AllowedUsers;
use Albert\OAuth\Server\ConnectionContext;
use Albert\OAuth\Server\ResourceServerFactory;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * Real requests to `/albert/v1/mcp` with a connection's token, through the adapter:
 * the tool is listed, its result is an MCP image block, and execute-ability names it.
 *
 * @covers \Albert\MCP\DirectTools
 * @covers \Albert\Abilities\WordPress\Media\ViewImage
 */
class ViewImageMcpTest extends TestCase {

	use McpRequests;

	/**
	 * The image.
	 *
	 * @var int
	 */
	private int $image;

	/**
	 * Files made for the test.
	 *
	 * @var array<int, string>
	 */
	private array $files = [];

	/**
	 * A connection for an administrator, View Image switched on, and one image.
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
		DirectTools::take_reported();

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		AllowedUsers::add( $user_id );
		$this->token = $this->issue_token( $user_id );

		wp_set_current_user( $user_id );
		$file = get_temp_dir() . 'albert-view-image-mcp-' . wp_generate_password( 6, false ) . '.png';
		$png  = imagecreatetruecolor( 40, 30 );
		imagepng( $png, $file );
		$this->files[] = $file;
		$this->image   = self::factory()->attachment->create_upload_object( $file );
		wp_set_current_user( 0 );

		$this->ensure_route();
	}

	/**
	 * Remove the image and the connection state.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_delete_attachment( $this->image, true );
		array_map( 'wp_delete_file', $this->files );
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * The tool is in tools/list while switched on, and gone when switched off.
	 *
	 * @return void
	 */
	public function test_tools_list_has_the_tool_while_switched_on(): void {
		$names = fn(): array => array_column( $this->call( 'tools/list' )['data']['result']['tools'] ?? [], 'name' );

		$this->assertContains( 'albert-view-image', $names() );

		// A connection may not write options; switch it off as the admin.
		ConnectionContext::reset();
		update_option( 'albert_disabled_abilities', [ 'albert/view-image' ] );
		$this->assertNotContains( 'albert-view-image', $names() );
	}

	/**
	 * Calling the tool returns one image block holding the picture.
	 *
	 * @return void
	 */
	public function test_the_tool_returns_an_image_block(): void {
		$response = $this->call(
			'tools/call',
			[
				'name'      => 'albert-view-image',
				'arguments' => [ 'id' => $this->image ],
			]
		);

		$result = $response['data']['result'] ?? [];
		$this->assertFalse( $result['isError'] ?? true, $response['json'] );
		$this->assertCount( 1, $result['content'] );
		$this->assertSame( 'image', $result['content'][0]['type'] );
		$this->assertSame( 'image/png', $result['content'][0]['mimeType'] );

		$size = getimagesizefromstring( (string) base64_decode( $result['content'][0]['data'], true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads the image block.
		$this->assertIsArray( $size );
		$this->assertSame( [ 40, 30 ], [ $size[0], $size[1] ] );
	}

	/**
	 * Through execute-ability the call is refused with the tool to use.
	 *
	 * @return void
	 */
	public function test_execute_ability_names_the_tool(): void {
		$response = $this->call(
			'tools/call',
			[
				'name'      => 'mcp-adapter-execute-ability',
				'arguments' => [
					'ability_name' => 'albert/view-image',
					'parameters'   => [ 'id' => $this->image ],
				],
			]
		);

		$result = $response['data']['result'] ?? [];
		$this->assertTrue( $result['isError'] ?? false, $response['json'] );
		$this->assertStringContainsString( 'Call the albert-view-image tool itself', $result['content'][0]['text'] );
		$this->assertSame( [ 'warning' ], $this->logged_statuses(), 'Logged once, as blocked.' );
	}

	/**
	 * A call the adapter's own permission check denies is logged once, as blocked, as through execute-ability.
	 *
	 * @return void
	 */
	public function test_a_denied_call_is_logged_once_as_blocked(): void {
		add_filter(
			'wp_ability_permission_result',
			static fn( $permission, string $ability ) => $ability === 'albert/view-image' ? new WP_Error( 'albert_test_refused', 'Not here.' ) : $permission,
			10,
			2
		);
		$failed = 0;
		add_action(
			'albert/logging/ability_failed',
			static function () use ( &$failed ): void {
				++$failed;
			}
		);

		$response = $this->call(
			'tools/call',
			[
				'name'      => 'albert-view-image',
				'arguments' => [ 'id' => $this->image ],
			]
		);

		$this->assertTrue( $response['data']['result']['isError'] ?? false, $response['json'] );
		$this->assertSame(
			[
				[
					'status'        => 'warning',
					'error_code'    => 'albert_test_refused',
					'failure_stage' => 'permission',
				],
			],
			$this->logged_rows()
		);
		$this->assertSame( 0, $failed );
	}

	/**
	 * Input the assistant can correct gets no row, as through execute-ability.
	 *
	 * @return void
	 */
	public function test_an_input_rejection_is_not_logged(): void {
		foreach ( [ [ 'id' => 'abc' ], new \stdClass() ] as $arguments ) {
			$response = $this->call(
				'tools/call',
				[
					'name'      => 'albert-view-image',
					'arguments' => $arguments,
				]
			);

			$this->assertTrue( $response['data']['result']['isError'] ?? false, $response['json'] );
		}

		$this->assertSame( [], $this->logged_statuses() );
	}

	/**
	 * A switched-off tool is refused on tools/call, and the refusal is logged once, as a block.
	 *
	 * @return void
	 */
	public function test_a_switched_off_tool_is_refused_on_call(): void {
		update_option( 'albert_disabled_abilities', [ 'albert/view-image' ] );

		$response = $this->call(
			'tools/call',
			[
				'name'      => 'albert-view-image',
				'arguments' => [ 'id' => $this->image ],
			]
		);

		$result = $response['data']['result'] ?? [];
		$this->assertTrue( $result['isError'] ?? false, $response['json'] );
		$this->assertStringContainsString( 'switched off', $result['content'][0]['text'] );
		$this->assertSame( [ 'warning' ], $this->logged_statuses() );
	}

	/**
	 * A call that fails while running is logged once, not again by the MCP request's own error.
	 *
	 * @return void
	 */
	public function test_a_failed_call_is_logged_once(): void {
		wp_set_current_user( 1 );
		$document = self::factory()->attachment->create( [ 'post_mime_type' => 'application/pdf' ] );
		wp_set_current_user( 0 );

		$response = $this->call(
			'tools/call',
			[
				'name'      => 'albert-view-image',
				'arguments' => [ 'id' => $document ],
			]
		);

		$this->assertTrue( $response['data']['result']['isError'] ?? false, $response['json'] );
		$this->assertSame( [ 'error' ], $this->logged_statuses() );
	}

	/**
	 * The statuses of View Image's log rows.
	 *
	 * @return array<int, string>
	 */
	private function logged_statuses(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the test's own rows.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT status FROM %i WHERE ability_name = %s', Tables::ability_log(), 'albert/view-image' ) );
	}

	/**
	 * View Image's log rows: status, error code and failure stage.
	 *
	 * @return array<int, array<string, string|null>>
	 */
	private function logged_rows(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the test's own rows.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT status, error_code, failure_stage FROM %i WHERE ability_name = %s', Tables::ability_log(), 'albert/view-image' ), ARRAY_A );
	}
}
