<?php
/**
 * Integration tests for the Changes REST routes.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Database\Installer;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;
use WP_REST_Request;

/**
 * Changes REST tests.
 *
 * @covers \Albert\Admin\Rest\ChangesController
 * @covers \Albert\Undo\History
 */
class ChangesControllerTest extends TestCase {

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Fresh tables, signed in as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();
		ConnectionContext::reset();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Close anything left open.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Window::close();
		Window::announce();
		parent::tear_down();
	}

	/**
	 * The list has one row per changed thing; its history has the change and
	 * the person's edit between.
	 *
	 * @return void
	 */
	public function test_list_and_history(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record( $post_id, 'Pricing' );

		$list = $this->get( '/albert/v1/changes' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( "post:{$post_id}", $list->get_data()['things'][0]['key'] );
		$this->assertSame( 'Pricing', $list->get_data()['things'][0]['label'] );
		$this->assertSame( [ 'Acme' ], $list->get_data()['things'][0]['changes']['last_clients'] );
		$this->assertSame( 0, $list->get_data()['retention']['days'] );
		$this->assertSame( 1, $list->get_data()['retention']['per_item'] );

		$history = $this->get( '/albert/v1/changes/history', [ 'thing' => "post:{$post_id}" ] )->get_data();
		$this->assertSame( "c:{$change}", $history['dots'][0]['id'] );
		$this->assertSame( 'revertable', $history['dots'][0]['revert']['state'] );
		$this->assertSame( 'Acme', $history['dots'][0]['actor']['connection']['client_name'] );
	}

	/**
	 * A person's edit between two assistant changes shows as a gap.
	 *
	 * @return void
	 */
	public function test_a_persons_edit_between_changes_is_a_gap(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'One' ] );
		$this->record( $post_id, 'Two' );
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Anna',
			]
		);
		$this->record( $post_id, 'Three' );

		$kinds = array_column( $this->get( '/albert/v1/changes/history', [ 'thing' => "post:{$post_id}" ] )->get_data()['dots'], 'kind' );

		$this->assertContains( 'gap', $kinds );
		$this->assertSame( 2, count( array_keys( $kinds, 'assistant', true ) ) );
	}

	/**
	 * Preview, then revert with the token; the history then says reverted.
	 *
	 * @return void
	 */
	public function test_preview_then_revert(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record( $post_id, 'Pricing' );

		$preview = $this->post( "/albert/v1/changes/{$change}/revert/preview", [ 'thing' => "post:{$post_id}" ] );
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( 'back', $preview->get_data()['outcome'] );
		$this->assertArrayNotHasKey( '_entity', $preview->get_data()['parts'][0] );

		$revert = $this->post(
			"/albert/v1/changes/{$change}/revert",
			[
				'thing' => "post:{$post_id}",
				'token' => $preview->get_data()['token'],
			]
		);
		$this->assertSame( 200, $revert->get_status() );
		$this->assertTrue( $revert->get_data()['verified'] );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );

		$dots = $this->get( '/albert/v1/changes/history', [ 'thing' => "post:{$post_id}" ] )->get_data()['dots'];
		$by   = array_column( $dots, null, 'id' );
		$this->assertSame( 'reverted', $by[ "c:{$change}" ]['revert']['state'] );
	}

	/**
	 * A stale preview answers 409 with the fresh plan.
	 *
	 * @return void
	 */
	public function test_a_stale_preview_is_refused(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record( $post_id, 'Pricing' );
		$token   = $this->post( "/albert/v1/changes/{$change}/revert/preview", [ 'thing' => "post:{$post_id}" ] )->get_data()['token'];

		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Anna',
			]
		);

		$revert = $this->post(
			"/albert/v1/changes/{$change}/revert",
			[
				'thing' => "post:{$post_id}",
				'token' => $token,
			]
		);

		$this->assertSame( 409, $revert->get_status() );
		$this->assertSame( 'Anna', get_post( $post_id )->post_title );
	}

	/**
	 * Someone without the view capability gets nothing.
	 *
	 * @return void
	 */
	public function test_reading_needs_the_view_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assertSame( 403, $this->get( '/albert/v1/changes' )->get_status() );
	}

	/**
	 * Record an assistant retitling a post.
	 *
	 * @param int    $post_id The post.
	 * @param string $title   The new title.
	 *
	 * @return int The change.
	 */
	private function record( int $post_id, string $title ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', $this->admin, 'client-acme', 'Acme' ) );
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => $title,
			]
		);

		return (int) Window::close();
	}

	/**
	 * A GET request.
	 *
	 * @param string               $route  The route.
	 * @param array<string, mixed> $params Query parameters.
	 *
	 * @return \WP_REST_Response
	 */
	private function get( string $route, array $params = [] ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * A POST request.
	 *
	 * @param string               $route The route.
	 * @param array<string, mixed> $body  Body parameters.
	 *
	 * @return \WP_REST_Response
	 */
	private function post( string $route, array $body ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $body );

		return rest_do_request( $request );
	}
}
