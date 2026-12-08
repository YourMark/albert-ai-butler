<?php
/**
 * Integration tests for what add-ons use of the revert engine.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Undo;

use Albert\Database\Installer;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\ChangeQuery;
use Albert\Undo\Entity;
use Albert\Undo\Handlers\Handler;
use Albert\Undo\Handlers\Reverts;
use Albert\Undo\History;
use Albert\Undo\Recorder;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Storage\Repository;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;
use WP_Error;

/**
 * Seam tests.
 *
 * @covers \Albert\Undo\ChangeQuery
 * @covers \Albert\Undo\History
 * @covers \Albert\Undo\Revert\Reverter
 */
class RevertSeamsTest extends TestCase {

	/**
	 * The administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Fresh tables.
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
	 * A query narrows by connection, ability and session.
	 *
	 * @return void
	 */
	public function test_a_query_narrows_by_client_ability_and_session(): void {
		$a = $this->record( static fn() => update_option( 'acme_a', '1' ), 'client-a', 'acme/one', 'chat-1' );
		$this->record( static fn() => update_option( 'acme_b', '1' ), 'client-b', 'acme/one', 'chat-2' );
		$c = $this->record( static fn() => update_option( 'acme_c', '1' ), 'client-a', 'acme/two', 'chat-3' );

		$repository = new Repository();
		$ids        = static fn( ChangeQuery $query ): array => array_map( 'intval', array_column( $repository->find( $query )['rows'], 'id' ) );

		$this->assertSame( [ $c, $a ], $ids( ( new ChangeQuery() )->where_client( 'client-a' ) ) );
		$this->assertSame( [ $c ], $ids( ( new ChangeQuery() )->where_ability( 'acme/two' ) ) );
		$this->assertSame( [ $a ], $ids( ( new ChangeQuery() )->where_session( 'chat-1' ) ) );
		$this->assertSame( [ $a ], $ids( ( new ChangeQuery() )->where_things( [ 'option:acme_a' ] ) ) );
	}

	/**
	 * One plan can cover every thing a change touched.
	 *
	 * @return void
	 */
	public function test_a_plan_covers_every_thing_a_change_touched(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		update_option( 'acme_banner', 'old' );

		$change = $this->record(
			static function () use ( $post_id ): void {
				wp_update_post(
					[
						'ID'         => $post_id,
						'post_title' => 'Pricing',
					]
				);
				update_option( 'acme_banner', 'new' );
			}
		);

		$reverter = new Reverter();
		$plan     = $reverter->plan_changes( [ $change ] );

		$this->assertInstanceOf( RevertPlan::class, $plan );
		$this->assertEqualsCanonicalizing( [ "post:{$post_id}", 'option:acme_banner' ], $plan->things );

		$result = $reverter->execute( $plan, $this->admin );
		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );
		$this->assertSame( 'old', get_option( 'acme_banner' ) );
	}

	/**
	 * Reverting post content first saves a revision of the state it replaces.
	 *
	 * @return void
	 */
	public function test_a_content_revert_leaves_a_recovery_revision(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => 'Before' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'           => $post_id,
					'post_content' => 'By Claude',
				]
			)
		);

		$reverter = new Reverter();
		$result   = $reverter->execute( $reverter->plan( "post:{$post_id}", [ $change ] ), $this->admin );
		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( $result->to_array() ) );

		$contents = array_map( static fn( $revision ) => $revision->post_content, wp_get_post_revisions( $post_id ) );
		$this->assertContains( 'By Claude', $contents, 'The state before the revert can be restored.' );
		$this->assertSame( 'Before', get_post( $post_id )->post_content );
	}

	/**
	 * A handler that can revert its own entities is asked to, with the state to put back.
	 *
	 * @return void
	 */
	public function test_a_handler_restores_its_own_entity(): void {
		$store   = new \ArrayObject( [ 'stock' => '5' ] );
		$handler = $this->handler( $store );
		$filter  = static fn( $handlers ) => array_merge( (array) $handlers, [ $handler ] );
		add_filter( 'albert/undo/handlers', $filter );

		try {
			$change = $this->record(
				static function () use ( $store ): void {
					Window::recorder()?->capture( Entity::custom( 'acme-stock', 'item-1' ) );
					$store['stock'] = '3';
				}
			);

			$reverter = new Reverter();
			$plan     = $reverter->plan( 'custom:acme-stock:item-1', [ $change ] );
			$result   = $reverter->execute( $plan, $this->admin );
		} finally {
			remove_filter( 'albert/undo/handlers', $filter );
		}

		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( $result->to_array() ) );
		$this->assertSame( '5', $store['stock'] );
	}

	/**
	 * Add-ons may add to a dot, never rewrite Albert's keys.
	 *
	 * @return void
	 */
	public function test_the_dot_filter_only_adds(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$filter = static fn( $dot ) => array_merge(
			$dot,
			[
				'kind'  => 'rewritten',
				'extra' => 'premium',
				'links' => [
					[
						'id'    => 'log',
						'label' => 'Log',
						'href'  => '#',
					],
				],
			]
		);
		add_filter( 'albert/changes/dot', $filter );
		try {
			$dot = ( new History() )->for_thing( "post:{$post_id}" )['dots'][0];
		} finally {
			remove_filter( 'albert/changes/dot', $filter );
		}

		$this->assertSame( 'assistant', $dot['kind'] );
		$this->assertSame( 'premium', $dot['extra'] );
		$this->assertSame( 'log', $dot['links'][0]['id'] );
	}

	/**
	 * Record a call.
	 *
	 * @param callable $work       What it does.
	 * @param string   $client_id  The connection.
	 * @param string   $ability    The ability.
	 * @param string   $session_id The session.
	 *
	 * @return int The change.
	 */
	private function record( callable $work, string $client_id = 'client-acme', string $ability = 'acme/work', string $session_id = 'chat' ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, $ability, $this->admin, $client_id, 'Acme', null, $session_id ) );
		$work();

		return (int) Window::close();
	}

	/**
	 * A handler keeping one value in memory, that can revert it.
	 *
	 * @param \ArrayObject<string, string> $store The value.
	 *
	 * @return Handler
	 */
	private function handler( \ArrayObject $store ): Handler {
		return new class( $store ) implements Handler, Reverts {

			/**
			 * Build.
			 *
			 * @param \ArrayObject<string, string> $store The value.
			 */
			public function __construct( private \ArrayObject $store ) {}

			/**
			 * {@inheritDoc}
			 */
			public function id(): string {
				return 'acme-stock';
			}

			/**
			 * {@inheritDoc}
			 */
			public function tables(): array {
				return [];
			}

			/**
			 * {@inheritDoc}
			 */
			public function derived_tables(): array {
				return [];
			}

			/**
			 * {@inheritDoc}
			 */
			public function claims( Entity $entity ): bool {
				return false;
			}

			/**
			 * {@inheritDoc}
			 */
			public function open( Recorder $recorder ): void {}

			/**
			 * {@inheritDoc}
			 */
			public function close(): void {}

			/**
			 * {@inheritDoc}
			 */
			public function read( string $key ): ?array {
				return [ 'stock' => $this->store['stock'] ];
			}

			/**
			 * {@inheritDoc}
			 */
			public function can_revert( string $key, int $user_id ): bool {
				return user_can( $user_id, 'manage_options' );
			}

			/**
			 * {@inheritDoc}
			 */
			public function restore( string $key, array $before, array $expected_after_hashes ): bool|WP_Error {
				$this->store['stock'] = (string) $before['stock'];
				return true;
			}
		};
	}
}
