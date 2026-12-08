<?php
/**
 * Integration tests for Albert's `note` input.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Core;

use Albert\Abstracts\BaseAbility;
use Albert\Core\NoteInput;
use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\OAuth\Server\ConnectionContext;
use Albert\SafeMode\Repository as SafeModeRepository;
use Albert\Tests\TestCase;
use Albert\Undo\Journal;
use Albert\Undo\Window;

/**
 * Note input tests.
 *
 * @covers \Albert\Core\NoteInput
 */
class NoteInputTest extends TestCase {

	/**
	 * A stand-in ability whose own input is called `note`, like an order note.
	 *
	 * @var string
	 */
	private const OWN_NOTE = 'acme/add-order-note';

	/**
	 * Run as an administrator with every ability on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available.' );
		}

		Installer::install();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		delete_option( 'albert_disabled_abilities' );
		update_option( 'albert_abilities_saved', true );
	}

	/**
	 * Forget the connection and the stand-in.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Window::close();
		ConnectionContext::reset();

		if ( wp_has_ability( self::OWN_NOTE ) ) {
			wp_unregister_ability( self::OWN_NOTE );
		}

		parent::tear_down();
	}

	/**
	 * With the change history off, write abilities keep their 1.6.0 input: no `note`.
	 *
	 * @return void
	 */
	public function test_no_note_input_without_the_change_history(): void {
		// Built first, so the rest of the suite keeps the registered schemas with a note.
		wp_get_abilities();
		add_filter( 'albert/changes/enabled', '__return_false' );

		$ability = new class() extends BaseAbility {
			/**
			 * A write stand-in.
			 */
			public function __construct() {
				$this->id          = 'acme/no-history-write';
				$this->label       = 'Write';
				$this->description = 'Write.';
				$this->category    = 'site';
				$this->meta        = [ 'annotations' => [ 'readonly' => false ] ];
				parent::__construct();
			}

			/**
			 * Run.
			 *
			 * @param array<string, mixed> $args Input.
			 *
			 * @return array<string, mixed>
			 */
			public function execute( array $args ): array {
				return $args;
			}
		};

		$prepare = new \ReflectionMethod( BaseAbility::class, 'prepare_input_schema' );
		$prepare->setAccessible( true );
		$schema = $prepare->invoke(
			$ability,
			[
				'type'       => 'object',
				'properties' => [ 'id' => [ 'type' => 'integer' ] ],
			]
		);

		$this->assertArrayNotHasKey( NoteInput::NAME, $schema['properties'] );
		$this->assertFalse( NoteInput::is_albert_note( 'acme/no-history-write' ) );
	}

	/**
	 * A note alone is not a change: `{id, note}` writes nothing and says so.
	 *
	 * @return void
	 */
	public function test_a_note_alone_does_not_update_a_post(): void {
		$post_id = self::factory()->post->create( [ 'post_excerpt' => 'Kept' ] );
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->age( $post_id );
		$this->age( $page_id );

		$writes = $this->count_writes();
		$result = wp_get_ability( 'albert/update-post' )->execute(
			[
				'id'   => $post_id,
				'note' => 'Tidy up',
			]
		);
		$page   = wp_get_ability( 'albert/update-page' )->execute(
			[
				'id'   => $page_id,
				'note' => 'Tidy up',
			]
		);
		$count  = $writes();

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertFalse( $result['changed'] );
		$this->assertSame( NoteInput::NOTHING_CHANGED, $result['message'] );
		$this->assertSame( $post_id, $result['id'] );
		$this->assertNotEmpty( $result['permalink'] );
		$this->assertIsArray( $page, is_wp_error( $page ) ? $page->get_error_message() : '' );
		$this->assertFalse( $page['changed'] );

		$this->assertSame( 0, $count, 'Nothing is written.' );
		foreach ( [ $post_id, $page_id ] as $id ) {
			clean_post_cache( $id );
			$this->assertSame( '2020-01-01 00:00:00', get_post( $id )->post_modified_gmt );
			$this->assertSame( [], wp_get_post_revisions( $id ) );
		}
	}

	/**
	 * A real change with a note passes, even an empty excerpt.
	 *
	 * @return void
	 */
	public function test_a_change_with_a_note_passes(): void {
		$post_id = self::factory()->post->create( [ 'post_excerpt' => 'Old' ] );

		$result = wp_get_ability( 'albert/update-post' )->execute(
			[
				'id'      => $post_id,
				'excerpt' => '',
				'note'    => 'Clear the excerpt',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'changed', $result );
		$this->assertSame( '', get_post( $post_id )->post_excerpt );
	}

	/**
	 * Update-media takes `{id, note}` as a no-op too: no write, and it says so.
	 *
	 * @return void
	 */
	public function test_a_note_alone_does_not_update_media(): void {
		$attachment = self::factory()->attachment->create_object( 'acme.jpg', 0, [ 'post_mime_type' => 'image/jpeg' ] );
		$this->age( $attachment );

		$writes = $this->count_writes();
		$result = wp_get_ability( 'albert/update-media' )->execute(
			[
				'id'   => $attachment,
				'note' => 'Nothing',
			]
		);

		$this->assertSame( 0, $writes() );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertFalse( $result['updated'] );
		$this->assertSame( NoteInput::NOTHING_CHANGED, $result['message'] );
		$this->assertSame( $attachment, $result['media']['id'] );
		clean_post_cache( $attachment );
		$this->assertSame( '2020-01-01 00:00:00', get_post( $attachment )->post_modified_gmt );
	}

	/**
	 * Date a post back, so a write shows in its modified date.
	 *
	 * @param int $post_id The post.
	 *
	 * @return void
	 */
	private function age( int $post_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test setup.
		$wpdb->update(
			$wpdb->posts,
			[
				'post_modified'     => '2020-01-01 00:00:00',
				'post_modified_gmt' => '2020-01-01 00:00:00',
			],
			[ 'ID' => $post_id ]
		);
		clean_post_cache( $post_id );
	}

	/**
	 * Start counting writes to posts and their meta; Albert's own log is not the call's write.
	 *
	 * @return callable(): int Stops counting and returns the count.
	 */
	private function count_writes(): callable {
		global $wpdb;

		$writes  = 0;
		$pattern = '/^\s*(UPDATE|INSERT|DELETE|REPLACE)\b.*`?(' . preg_quote( $wpdb->posts, '/' ) . '|' . preg_quote( $wpdb->postmeta, '/' ) . ')`?\s/is';
		$count   = static function ( $query ) use ( &$writes, $pattern ) {
			if ( preg_match( $pattern, (string) $query ) === 1 ) {
				++$writes;
			}
			return $query;
		};
		add_filter( 'query', $count );

		return static function () use ( $count, &$writes ): int {
			remove_filter( 'query', $count );
			return $writes;
		};
	}

	/**
	 * Two held calls that differ only in the note are one decision; the
	 * stored input keeps the first note.
	 *
	 * @return void
	 */
	public function test_held_calls_differing_only_in_the_note_share_a_row(): void {
		$queue  = new SafeModeRepository();
		$first  = $queue->stage(
			'albert/update-post',
			[
				'id'    => 5,
				'title' => 'New',
				'note'  => 'First reason',
			],
			1,
			'client-acme',
			'Acme',
			HOUR_IN_SECONDS
		);
		$second = $queue->stage(
			'albert/update-post',
			[
				'id'    => 5,
				'title' => 'New',
				'note'  => 'Other reason',
			],
			1,
			'client-acme',
			'Acme',
			HOUR_IN_SECONDS
		);

		$this->assertSame( $first->id, $second->id );
		$this->assertSame( 'First reason', $queue->find( $first->action_id )->input['note'] );
	}

	/**
	 * An ability's own `note` is its input: it is kept, never read as the
	 * assistant's reason, and it still tells held calls apart.
	 *
	 * @return void
	 */
	public function test_an_abilitys_own_note_is_never_the_journal_note(): void {
		$this->register_own_note_ability();

		$this->assertFalse( NoteInput::is_albert_note( self::OWN_NOTE ) );
		$this->assertTrue( NoteInput::is_albert_note( 'albert/update-post' ) );
		$this->assertSame( [ 'note' => 'Shipped today' ], NoteInput::without( self::OWN_NOTE, [ 'note' => 'Shipped today' ] ) );

		ConnectionContext::set( 'client-acme' );
		( new Journal() )->open( [ 'note' => 'Shipped today' ], self::OWN_NOTE );
		update_option( 'acme_order_flag', 'noted' );
		$entry_id = Window::close();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Assertion read.
		$note = $wpdb->get_var( $wpdb->prepare( 'SELECT note FROM %i WHERE id = %d', Tables::changes(), (int) $entry_id ) );
		$this->assertNull( $note, 'A customer-facing order note is not the assistant\'s reason.' );

		$queue = new SafeModeRepository();
		$one   = $queue->stage( self::OWN_NOTE, [ 'note' => 'A' ], 1, 'client-acme', 'Acme', HOUR_IN_SECONDS );
		$two   = $queue->stage( self::OWN_NOTE, [ 'note' => 'B' ], 1, 'client-acme', 'Acme', HOUR_IN_SECONDS );
		$this->assertNotSame( $one->id, $two->id );
	}

	/**
	 * The menu item abilities split their input into closed `oneOf` branches;
	 * each branch takes the note, so a 1.6.0 call plus a note still passes.
	 *
	 * @return void
	 */
	public function test_menu_item_abilities_take_a_note(): void {
		$calls = [
			'albert/add-menu-item'    => [
				'menu_id'   => 1,
				'menu_type' => 'classic',
				'title'     => 'Home',
				'url'       => 'https://example.org',
			],
			'albert/update-menu-item' => [
				'menu_item_id' => 1,
				'title'        => 'A',
			],
			'albert/move-menu-item'   => [
				'menu_item_id' => 1,
				'position'     => 2,
			],
			'albert/remove-menu-item' => [ 'menu_item_id' => 1 ],
		];

		foreach ( $calls as $id => $input ) {
			$schema = wp_get_ability( $id )->get_input_schema();

			$this->assertTrue( rest_validate_value_from_schema( $input, $schema, 'input' ), "{$id} without a note" );
			$this->assertTrue( rest_validate_value_from_schema( $input + [ 'note' => 'Tidy up' ], $schema, 'input' ), "{$id} with a note" );
			$this->assertWPError( rest_validate_value_from_schema( $input + [ 'colour' => 'red' ], $schema, 'input' ), "{$id} still refuses an unknown key" );
		}
	}

	/**
	 * Every ability that offers Albert's note accepts it on a valid call:
	 * a sample input built from the schema passes with and without a note.
	 *
	 * @return void
	 */
	public function test_every_ability_with_a_note_accepts_it(): void {
		$tried = [];

		foreach ( wp_get_abilities() as $ability ) {
			$id = $ability->get_name();
			if ( ! NoteInput::is_albert_note( $id ) ) {
				continue;
			}

			$schema = $ability->get_input_schema();
			$this->assertSame( [], self::closed_branches_without_note( $schema ), "{$id}: a closed branch refuses the note" );

			$input = self::sample( $schema );
			if ( ! is_array( $input ) || rest_validate_value_from_schema( $input, $schema, 'input' ) !== true ) {
				continue;
			}

			$valid = rest_validate_value_from_schema( $input + [ NoteInput::NAME => 'Tidy up' ], $schema, 'input' );
			$this->assertTrue( $valid, $id . ': ' . ( is_wp_error( $valid ) ? $valid->get_error_message() : '' ) );
			$tried[] = $id;
		}

		$this->assertContains( 'albert/update-post', $tried );
		$this->assertContains( 'albert/remove-menu-item', $tried );
		$this->assertGreaterThan( 20, count( $tried ), 'The sample builder should reach most write abilities.' );
	}

	/**
	 * Paths of closed `oneOf` / `anyOf` / `allOf` branches, at any depth of
	 * combinators, that do not list the note.
	 *
	 * @param array<string, mixed> $schema A schema.
	 * @param string               $path   Where it sits.
	 *
	 * @return array<int, string>
	 */
	private static function closed_branches_without_note( array $schema, string $path = '' ): array {
		$found = [];
		foreach ( [ 'oneOf', 'anyOf', 'allOf' ] as $keyword ) {
			foreach ( (array) ( $schema[ $keyword ] ?? [] ) as $i => $branch ) {
				if ( ! is_array( $branch ) ) {
					continue;
				}
				$at = "{$path}/{$keyword}/{$i}";
				if ( ( $branch['additionalProperties'] ?? null ) === false && ! isset( $branch['properties'][ NoteInput::NAME ] ) ) {
					$found[] = $at;
				}
				$found = [ ...$found, ...self::closed_branches_without_note( $branch, $at ) ];
			}
		}

		return $found;
	}

	/**
	 * An object schema's properties and required keys, with the first branch
	 * of each `oneOf` / `anyOf` and every `allOf` branch folded in.
	 *
	 * @param array<string, mixed> $schema An object schema.
	 *
	 * @return array{0: array<string, mixed>, 1: array<int, string>}
	 */
	private static function object_shape( array $schema ): array {
		$properties = (array) ( $schema['properties'] ?? [] );
		$required   = (array) ( $schema['required'] ?? [] );

		foreach ( [ 'oneOf', 'anyOf', 'allOf' ] as $keyword ) {
			$branches = (array) ( $schema[ $keyword ] ?? [] );
			foreach ( $keyword === 'allOf' ? $branches : array_slice( $branches, 0, 1 ) as $branch ) {
				[ $more, $needed ] = self::object_shape( (array) $branch );
				$properties        = array_merge( $properties, $more );
				$required          = [ ...$required, ...$needed ];
			}
		}

		return [ $properties, array_values( array_unique( $required ) ) ];
	}

	/**
	 * The smallest value a schema plausibly accepts: required keys only, the
	 * first branch of each combinator, the first enum value.
	 *
	 * @param array<string, mixed> $schema A schema.
	 *
	 * @return mixed
	 */
	private static function sample( array $schema ) {
		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) ) {
			return reset( $schema['enum'] );
		}

		$type = $schema['type'] ?? 'object';
		$type = is_array( $type ) ? reset( $type ) : $type;

		switch ( $type ) {
			case 'object':
				[ $properties, $required ] = self::object_shape( $schema );
				$value                     = [];
				foreach ( $required as $key ) {
					$value[ $key ] = self::sample( (array) ( $properties[ $key ] ?? [] ) );
				}
				foreach ( $properties as $key => $property ) {
					if ( count( $value ) >= (int) ( $schema['minProperties'] ?? 0 ) ) {
						break;
					}
					if ( $key !== NoteInput::NAME && ! array_key_exists( $key, $value ) ) {
						$value[ $key ] = self::sample( (array) $property );
					}
				}
				return $value;
			case 'array':
				return array_fill( 0, (int) ( $schema['minItems'] ?? 0 ), self::sample( (array) ( $schema['items'] ?? [] ) ) );
			case 'integer':
			case 'number':
				return max( 1, (int) ( $schema['minimum'] ?? 1 ) );
			case 'boolean':
				return true;
			default:
				$formats = [
					'uri'       => 'https://example.org',
					'email'     => 'a@example.org',
					'date-time' => '2020-01-01T00:00:00',
				];
				return $formats[ $schema['format'] ?? '' ] ?? str_repeat( 'a', max( 1, (int) ( $schema['minLength'] ?? 1 ) ) );
		}
	}

	/**
	 * Register the stand-in, a BaseAbility declaring `note` itself.
	 *
	 * @return void
	 */
	private function register_own_note_ability(): void {
		global $wp_current_filter;

		$ability = new class( self::OWN_NOTE, wp_get_ability( 'albert/update-post' )->get_category() ) extends BaseAbility {

			/**
			 * Build.
			 *
			 * @param string $id       Ability id.
			 * @param string $category A registered category.
			 */
			public function __construct( string $id, string $category ) {
				$this->id           = $id;
				$this->label        = 'Add order note';
				$this->description  = 'Adds a note a customer reads.';
				$this->category     = $category;
				$this->meta         = [ 'annotations' => [ 'readonly' => false ] ];
				$this->input_schema = [
					'type'       => 'object',
					'properties' => [ 'note' => [ 'type' => 'string' ] ],
				];

				parent::__construct();
			}

			/**
			 * Nothing to do.
			 *
			 * @param array<string, mixed> $args Input.
			 *
			 * @return array<string, mixed>
			 */
			public function execute( array $args ): array {
				return $args;
			}

			/**
			 * Always allowed.
			 *
			 * @return bool
			 */
			public function check_permission(): bool {
				return true;
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP core's own abilities tests use this pattern.
		$wp_current_filter[] = 'wp_abilities_api_init';
		try {
			$ability->register_ability();
		} finally {
			array_pop( $wp_current_filter );
		}
	}
}
