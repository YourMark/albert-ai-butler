<?php
/**
 * Unit tests for ConnectedResultRedactor.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Privacy;

require_once dirname( __DIR__ ) . '/stubs/wordpress.php';
require_once dirname( __DIR__ ) . '/stubs/WP_Ability.php';
require_once dirname( __DIR__ ) . '/stubs/wordpress-site.php';

use Albert\OAuth\Server\ConnectionContext;
use Albert\Privacy\ConnectedResultRedactor;
use Albert\Support\OutputErrorCode;
use PHPUnit\Framework\TestCase;
use WP_Error;

/**
 * ConnectedResultRedactor unit tests.
 *
 * @covers \Albert\Privacy\ConnectedResultRedactor
 * @covers \Albert\Privacy\PiiPolicy::redact_value
 */
class ConnectedResultRedactorTest extends TestCase {

	/**
	 * Another plugin's ability.
	 */
	private const ABILITY = 'acme/get-members';

	/**
	 * The redactor under test.
	 *
	 * @var ConnectedResultRedactor
	 */
	private ConnectedResultRedactor $redactor;

	/**
	 * Open a connection on Balanced, as a signed-in user.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['albert_test_hooks']          = [];
		$GLOBALS['albert_test_options']        = [];
		$GLOBALS['albert_test_filter_returns'] = [];
		$GLOBALS['albert_test_caps']           = [ 'read' ];
		$GLOBALS['albert_test_abilities']      = [];
		unset( $GLOBALS['albert_test_filter_callbacks'] );
		ConnectionContext::set( 'client-1' );

		$this->redactor = new ConnectedResultRedactor();
	}

	/**
	 * Close the connection.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['albert_test_site'] );
		ConnectionContext::reset();
		parent::tearDown();
	}

	/**
	 * A member record as another plugin might return it.
	 *
	 * @return array<string, mixed>
	 */
	private function members(): array {
		return [
			'members' => [
				[
					'ID'         => 7,
					'user_email' => 'jane@example.com',
					'name'       => 'Jane Doe',
					'last_ip'    => '203.0.113.9',
					'plan'       => 'gold',
				],
			],
		];
	}

	/**
	 * An ability whose execute() runs the redactor's hooks around the callback, as core does.
	 *
	 * @param string   $name     The ability.
	 * @param callable $callback The execute callback, given the input.
	 *
	 * @return \WP_Ability
	 */
	private function ability( string $name, callable $callback ): \WP_Ability {
		$ability         = new \WP_Ability( $name );
		$ability->runner = function ( \WP_Ability $called, mixed $input ) use ( $callback ): mixed {
			$this->redactor->enter( $called->get_name() );
			$input = $this->redactor->take_reveal( $input, $called->get_name() );

			return $this->redactor->redact( $callback( $input ), $called->get_name() );
		};

		return $ability;
	}

	/**
	 * Run a call through the redactor as core would.
	 *
	 * @param string $ability The ability.
	 * @param mixed  $result  The callback's result.
	 * @param mixed  $input   The input.
	 *
	 * @return mixed
	 */
	private function call( string $ability, mixed $result, mixed $input = [] ): mixed {
		return $this->ability( $ability, static fn() => $result )->execute( $input );
	}

	/**
	 * Another plugin's ability is redacted on a connected call.
	 *
	 * @return void
	 */
	public function test_redacts_another_plugins_ability(): void {
		$member = $this->call( self::ABILITY, $this->members() )['members'][0];

		$this->assertSame( 'j***@e***.com', $member['user_email'] );
		$this->assertArrayNotHasKey( 'last_ip', $member );
		$this->assertSame( 'gold', $member['plan'] );
	}

	/**
	 * Another plugin's settings and records keep everything but clearly personal keys.
	 *
	 * @return void
	 */
	public function test_another_plugins_result_keeps_names_slugs_and_numbers(): void {
		$result = [
			'breakpoints' => [
				'mobile' => 768,
				'tel'    => 480,
			],
			'form'        => [
				'id'    => 3,
				'name'  => 'Contact us',
				'slug'  => 'contact-us',
				'email' => 'owner@example.com',
			],
			'shop'        => [
				'url'     => 'https://shop.example',
				'zip'     => '1234AB',
				'address' => 'Main street 1',
			],
			'smtp'        => [
				'username' => 'Postmaster',
				'password' => 'secret',
			],
			'blocked'     => [
				[
					'ip'     => '203.0.113.9',
					'reason' => 'spam',
				],
			],
			'session'     => [
				'session_tokens' => [ 'abc' ],
				'phone'          => '+31 6 12345678',
			],
		];

		$out = $this->call( self::ABILITY, $result );

		$this->assertSame( $result['breakpoints'], $out['breakpoints'] );
		$this->assertSame( 'Contact us', $out['form']['name'] );
		$this->assertSame( 'contact-us', $out['form']['slug'] );
		$this->assertSame( 'o***@e***.com', $out['form']['email'] );
		$this->assertSame( $result['shop'], $out['shop'] );
		$this->assertSame( 'Postmaster', $out['smtp']['username'] );
		$this->assertSame( [ 'reason' => 'spam' ], $out['blocked'][0] );
		$this->assertArrayNotHasKey( 'session_tokens', $out['session'] );
		$this->assertSame( '*********78', $out['session']['phone'] );
	}

	/**
	 * Albert's own abilities keep the full list, and a WordPress user is a User.
	 *
	 * @return void
	 */
	public function test_albert_abilities_keep_the_full_list(): void {
		$user     = $this->call(
			'albert/view-user',
			[
				'user' => [
					'id'         => 12,
					'email'      => 'jane@example.com',
					'username'   => 'jane',
					'first_name' => 'Jane',
					'url'        => 'https://jane.example',
				],
			]
		)['user'];
		$customer = $this->call(
			'albert/woo-view-customer',
			[
				'customer' => [
					'id'         => 42,
					'first_name' => 'Jane',
				],
			]
		)['customer'];

		$this->assertSame( 'User #12', $user['username'] );
		$this->assertSame( 'User #12', $user['first_name'] );
		$this->assertSame( '', $user['url'] );
		$this->assertSame( 'Customer #42', $customer['first_name'] );
	}

	/**
	 * A site adds a key for one ability through `albert/privacy/personal_keys`.
	 *
	 * @return void
	 */
	public function test_personal_keys_filter_adds_a_key_per_ability(): void {
		$GLOBALS['albert_test_filter_callbacks']['albert/privacy/personal_keys'] = static function ( array $keys, string $ability ): array {
			if ( $ability === self::ABILITY ) {
				$keys['redact'][] = 'notes';
			}

			return $keys;
		};
		$result = [ 'notes' => 'Allergic to nuts' ];

		$this->assertSame( [ 'notes' => '[redacted]' ], $this->call( self::ABILITY, $result ) );
		$this->assertSame( $result, $this->call( 'acme/other', $result ) );
	}

	/**
	 * A post as core's content query returns it, with its author nested.
	 *
	 * @param mixed $author The author record.
	 *
	 * @return array<string, mixed>
	 */
	private function content( mixed $author ): array {
		return [
			'items' => [
				[
					'id'     => 5,
					'name'   => 'Hello world',
					'slug'   => 'hello-world',
					'link'   => 'https://site.example/hello-world',
					'terms'  => [
						[
							'name' => 'News',
							'slug' => 'news',
							'link' => 'https://site.example/news',
						],
					],
					'author' => $author,
				],
			],
		];
	}

	/**
	 * A bare `{ id, name }` from core's user query is a person, so its name is masked.
	 *
	 * @return void
	 */
	public function test_users_query_masks_a_bare_id_and_name(): void {
		$result = [
			'items' => [
				[
					'id'   => 12,
					'name' => 'Jane Doe',
				],
			],
		];

		$this->assertSame(
			[
				'id'   => 12,
				'name' => 'User #12',
			],
			$this->call( 'core/users-query', $result )['items'][0]
		);
	}

	/**
	 * The person pass misses hash and token keys, so the generic pass still runs on all-people results.
	 *
	 * @return void
	 */
	public function test_person_results_also_get_the_generic_keys(): void {
		$user = [
			'id'            => 12,
			'user_login'    => 'jane',
			'password_hash' => '$P$abc',
			'session_token' => 'abc',
			'auth_token'    => 'def',
			'access_token'  => 'ghi',
			'refresh_token' => 'jkl',
		];

		foreach ( [ 'core/users-query', 'core/get-user-info' ] as $ability ) {
			$this->assertSame(
				[
					'id'         => 12,
					'user_login' => 'User #12',
				],
				$this->call( $ability, $user ),
				$ability
			);
		}
	}

	/**
	 * Core's content query masks the author nested in each item and leaves the post's own name, slug and link.
	 *
	 * @return void
	 */
	public function test_content_query_masks_only_the_nested_author(): void {
		$item = $this->call(
			'core/content-query',
			$this->content(
				[
					'id'   => 12,
					'name' => 'Jane Doe',
					'slug' => 'jane',
					'link' => 'https://site.example/author/jane',
				]
			)
		)['items'][0];

		$this->assertSame(
			[
				'id'   => 12,
				'name' => 'User #12',
				'slug' => 'User #12',
				'link' => '',
			],
			$item['author']
		);
		$this->assertSame( 'Hello world', $item['name'] );
		$this->assertSame( 'hello-world', $item['slug'] );
		$this->assertSame( 'https://site.example/hello-world', $item['link'] );
		$this->assertSame( $this->content( null )['items'][0]['terms'], $item['terms'] );
	}

	/**
	 * An author that is null, or has null fields, passes without error and reveals nothing.
	 *
	 * @return void
	 */
	public function test_content_query_takes_a_null_author(): void {
		$none  = $this->call( 'core/content-query', $this->content( null ) );
		$blank = $this->call(
			'core/content-query',
			$this->content(
				[
					'id'   => null,
					'name' => null,
					'slug' => null,
				]
			)
		)['items'][0]['author'];

		$this->assertSame( $this->content( null ), $none );
		$this->assertNull( $blank['id'] );
		$this->assertNotSame( 'Jane', $blank['name'] );
	}

	/**
	 * A content query result that is not an array gets only the generic pass.
	 *
	 * @return void
	 */
	public function test_content_query_takes_a_non_array_result(): void {
		$this->assertSame( 3, $this->call( 'core/content-query', 3 ) );
		$this->assertSame( 'j***@e***.com', $this->call( 'core/content-query', 'jane@example.com' ) );
	}

	/**
	 * On Balanced the reveal input returns the real people from core's queries.
	 *
	 * @return void
	 */
	public function test_core_queries_reveal_on_balanced(): void {
		$reveal = [ 'reveal_personal_data' => true ];
		$user   = [
			'id'   => 12,
			'name' => 'Jane Doe',
		];

		$this->assertSame( [ 'items' => [ $user ] ], $this->call( 'core/users-query', [ 'items' => [ $user ] ], $reveal ) );
		$this->assertSame( 'Jane Doe', $this->call( 'core/content-query', $this->content( $user ), $reveal )['items'][0]['author']['name'] );
	}

	/**
	 * `albert/privacy/personal_keys` says which pass it filters.
	 *
	 * @return void
	 */
	public function test_personal_keys_filter_is_told_the_pass(): void {
		$passes = [];
		$GLOBALS['albert_test_filter_callbacks']['albert/privacy/personal_keys'] = static function ( array $keys, string $ability, string $pass ) use ( &$passes ): array {
			$passes[] = $ability . ':' . $pass;

			return $keys;
		};

		$this->call( 'core/content-query', $this->content( [ 'id' => 12 ] ) );
		$this->call( self::ABILITY, [] );

		$this->assertSame( [ 'core/content-query:person', 'core/content-query:generic', self::ABILITY . ':generic' ], $passes );
	}

	/**
	 * A call without a connection is the site's own and stays untouched.
	 *
	 * @return void
	 */
	public function test_leaves_calls_without_a_connection(): void {
		ConnectionContext::reset();

		$this->assertSame( $this->members(), $this->call( self::ABILITY, $this->members() ) );
	}

	/**
	 * The meta-tool's result is left for its inner call to have redacted.
	 *
	 * @return void
	 */
	public function test_leaves_the_transport_ability(): void {
		$this->assertSame( $this->members(), $this->call( 'mcp-adapter/execute-ability', $this->members() ) );
	}

	/**
	 * An ability called from inside another gets the real data; the outer result is redacted.
	 *
	 * @return void
	 */
	public function test_redacts_only_the_outermost_call(): void {
		$inner = $this->ability( 'core/get-user-info', static fn() => [ 'email' => 'jane@example.com' ] );
		$seen  = null;
		$outer = $this->ability(
			self::ABILITY,
			static function () use ( $inner, &$seen ): array {
				$seen = $inner->execute( [] );

				return [ 'email' => $seen['email'] ];
			}
		)->execute( [] );

		$this->assertSame( 'jane@example.com', $seen['email'] );
		$this->assertSame( 'j***@e***.com', $outer['email'] );
	}

	/**
	 * A callback that throws leaves no open call behind to exempt later calls from redaction.
	 *
	 * @return void
	 */
	public function test_a_throwing_call_does_not_leave_later_calls_unredacted(): void {
		$broken = $this->ability(
			'acme/broken',
			static function (): never {
				throw new \RuntimeException( 'Callback failed.' );
			}
		);

		try {
			$broken->execute( [] );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$next = $this->call( self::ABILITY, $this->members() );

		$outer = $this->ability(
			self::ABILITY,
			function () use ( $broken ): array {
				try {
					$broken->execute( [] );
				} catch ( \RuntimeException $e ) {
					unset( $e );
				}

				return $this->members();
			}
		)->execute( [] );

		$this->assertSame( 'j***@e***.com', $next['members'][0]['user_email'] );
		$this->assertSame( 'j***@e***.com', $outer['members'][0]['user_email'] );
	}

	/**
	 * On Balanced, whoever may run the ability reveals by asking.
	 *
	 * @return void
	 */
	public function test_balanced_reveals_on_request(): void {
		$masked   = $this->call( self::ABILITY, $this->members() );
		$revealed = $this->call( self::ABILITY, $this->members(), [ 'reveal_personal_data' => true ] );

		$this->assertSame( 'j***@e***.com', $masked['members'][0]['user_email'] );
		$this->assertSame( 'jane@example.com', $revealed['members'][0]['user_email'] );
	}

	/**
	 * A site that raises the reveal capability stops a reveal by a user without it.
	 *
	 * @return void
	 */
	public function test_a_stricter_reveal_capability_stops_a_reveal(): void {
		$GLOBALS['albert_test_filter_returns']['albert/privacy/reveal_capability'] = 'manage_options';
		$input = [ 'reveal_personal_data' => true ];

		$GLOBALS['albert_test_caps'] = [ 'read', 'list_users' ];
		$denied                      = $this->call( self::ABILITY, $this->members(), $input );
		$GLOBALS['albert_test_caps'] = [ 'read', 'manage_options' ];
		$allowed                     = $this->call( self::ABILITY, $this->members(), $input );

		$this->assertSame( 'j***@e***.com', $denied['members'][0]['user_email'] );
		$this->assertSame( 'jane@example.com', $allowed['members'][0]['user_email'] );
	}

	/**
	 * A result with nothing personal in it comes back as it was, object or not.
	 *
	 * @return void
	 */
	public function test_returns_untouched_results_as_they_were(): void {
		$empty   = new \stdClass();
		$product = [
			'name'        => 'Blue mug',
			'description' => 'A mug.',
			'url'         => 'https://shop.example/mug',
			'content'     => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
		];

		$this->assertSame( $empty, $this->call( self::ABILITY, $empty ) );
		$this->assertSame( $product, $this->call( self::ABILITY, $product ) );
	}

	/**
	 * A result whose validation never ran does not judge the next call.
	 *
	 * @return void
	 */
	public function test_stale_result_is_dropped_on_the_next_call(): void {
		$this->call( 'acme/get-contact', [ 'email' => 'jane@example.com' ] );

		$verdict = new WP_Error( OutputErrorCode::LEGACY, 'Real fault.' );
		$this->call( 'acme/get-contact', [ 'plan' => 'gold' ] );

		$this->assertSame( $verdict, $this->redactor->validate_unredacted( $verdict, [ 'plan' => 'gold' ], 'acme/get-contact' ) );
	}

	/**
	 * Strict mode never reveals, whatever the caller holds.
	 *
	 * @return void
	 */
	public function test_strict_never_reveals(): void {
		$GLOBALS['albert_test_options']['albert_privacy_mode'] = 'strict';

		$result = $this->call( self::ABILITY, $this->members(), [ 'reveal_personal_data' => true ] );

		$this->assertSame( 'j***@e***.com', $result['members'][0]['user_email'] );
	}

	/**
	 * Off passes personal data through.
	 *
	 * @return void
	 */
	public function test_off_passes_through(): void {
		$GLOBALS['albert_test_options']['albert_privacy_mode'] = 'off';

		$this->assertSame( $this->members(), $this->call( self::ABILITY, $this->members() ) );
	}

	/**
	 * An object result is redacted as the JSON it becomes, a bare email string is masked.
	 *
	 * @return void
	 */
	public function test_redacts_objects_and_bare_emails(): void {
		$object = (object) [
			'email' => 'jane@example.com',
			'count' => 3,
		];

		$this->assertSame(
			[
				'email' => 'j***@e***.com',
				'count' => 3,
			],
			$this->call( self::ABILITY, $object )
		);
		$this->assertSame( 'j***@e***.com', $this->call( self::ABILITY, 'jane@example.com' ) );
	}

	/**
	 * Errors pass through untouched.
	 *
	 * @return void
	 */
	public function test_leaves_errors(): void {
		$error = new WP_Error( 'nope', 'jane@example.com was not found' );

		$this->assertSame( $error, $this->call( self::ABILITY, $error ) );
	}

	/**
	 * Output validation judges the unredacted result.
	 *
	 * @return void
	 */
	public function test_output_validation_judges_the_real_result(): void {
		$GLOBALS['albert_test_abilities'][] = new class() {
			/**
			 * Name.
			 *
			 * @return string
			 */
			public function get_name(): string {
				return 'acme/get-contact';
			}

			/**
			 * Output schema.
			 *
			 * @return array<string, mixed>
			 */
			public function get_output_schema(): array {
				return [ 'type' => 'object' ];
			}
		};
		$masked                             = new WP_Error( OutputErrorCode::LEGACY, 'Masked email is not an email.' );

		$redacted = $this->call( 'acme/get-contact', [ 'email' => 'jane@example.com' ] );
		$this->assertTrue( $this->redactor->validate_unredacted( $masked, $redacted, 'acme/get-contact' ) );

		// A real fault still fails: a string where the schema wants an object.
		$redacted = $this->call( 'acme/get-contact', 'jane@example.com' );
		$verdict  = $this->redactor->validate_unredacted( true, $redacted, 'acme/get-contact' );
		$this->assertInstanceOf( WP_Error::class, $verdict );
		$this->assertSame( OutputErrorCode::LEGACY, $verdict->get_error_code() );
	}

	/**
	 * From WordPress 7.3 a real fault carries core's schema mismatch code.
	 *
	 * @return void
	 */
	public function test_output_validation_uses_the_73_code(): void {
		$GLOBALS['albert_test_site']['wordpress'] = '7.3-alpha-65762-src';
		$GLOBALS['albert_test_abilities'][]       = new class() {
			/**
			 * Name.
			 *
			 * @return string
			 */
			public function get_name(): string {
				return 'acme/get-contact';
			}

			/**
			 * Output schema.
			 *
			 * @return array<string, mixed>
			 */
			public function get_output_schema(): array {
				return [ 'type' => 'object' ];
			}
		};

		$redacted = $this->call( 'acme/get-contact', 'jane@example.com' );
		$verdict  = $this->redactor->validate_unredacted( true, $redacted, 'acme/get-contact' );

		$this->assertInstanceOf( WP_Error::class, $verdict );
		$this->assertSame( OutputErrorCode::SCHEMA_MISMATCH, $verdict->get_error_code() );
	}

	/**
	 * Output validation of a result that was not redacted is left to core.
	 *
	 * @return void
	 */
	public function test_output_validation_untouched_without_redaction(): void {
		$verdict = new WP_Error( OutputErrorCode::LEGACY, 'Real fault.' );

		$this->call( self::ABILITY, [ 'plan' => 'gold' ] );

		$this->assertSame( $verdict, $this->redactor->validate_unredacted( $verdict, [ 'plan' => 'gold' ], self::ABILITY ) );
	}

	/**
	 * On Balanced, an object schema that forbids extra input gets the reveal input.
	 *
	 * @return void
	 */
	public function test_offers_reveal_on_a_closed_object_schema(): void {
		$args = $this->redactor->offer_reveal(
			[
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'id' => [ 'type' => 'integer' ] ],
					'additionalProperties' => false,
				],
			],
			self::ABILITY
		);

		$this->assertSame( 'boolean', $args['input_schema']['properties']['reveal_personal_data']['type'] );
		$this->assertArrayHasKey( 'id', $args['input_schema']['properties'] );
		$this->assertFalse( $args['input_schema']['additionalProperties'] );
	}

	/**
	 * The reveal input is taken out before the callback, which sees only its own input.
	 *
	 * @return void
	 */
	public function test_the_callback_never_receives_the_reveal_input(): void {
		$this->redactor->offer_reveal( [ 'input_schema' => [ 'type' => 'object' ] ], self::ABILITY );
		$seen = null;

		$result = $this->ability(
			self::ABILITY,
			static function ( $input ) use ( &$seen ): array {
				$seen = $input;

				return [ 'email' => 'jane@example.com' ];
			}
		)->execute(
			[
				'id'                   => 7,
				'reveal_personal_data' => true,
			]
		);

		$this->assertSame( [ 'id' => 7 ], $seen );
		$this->assertSame( 'jane@example.com', $result['email'] );
	}

	/**
	 * An ability that declares the input itself keeps receiving it.
	 *
	 * @return void
	 */
	public function test_an_ability_declaring_the_input_keeps_it(): void {
		$schema = [
			'type'       => 'object',
			'properties' => [ 'reveal_personal_data' => [ 'type' => 'boolean' ] ],
		];

		$args  = $this->redactor->offer_reveal( [ 'input_schema' => $schema ], self::ABILITY );
		$input = $this->redactor->take_reveal( [ 'reveal_personal_data' => true ], self::ABILITY );

		$this->assertSame( $schema, $args['input_schema'] );
		$this->assertSame( [ 'reveal_personal_data' => true ], $input );
	}

	/**
	 * An ability without input gets a schema, and its callbacks are still called without input.
	 *
	 * @return void
	 */
	public function test_an_ability_without_input_still_runs_without_input(): void {
		$args = $this->redactor->offer_reveal(
			[
				'execute_callback'    => static fn() => func_get_args(),
				'permission_callback' => static fn() => func_get_args() === [],
			],
			self::ABILITY
		);

		$this->assertSame( 'object', $args['input_schema']['type'] );
		$this->assertSame( [], $this->redactor->take_reveal( null, self::ABILITY ) );
		$this->assertSame( [], $this->redactor->take_reveal( [ 'reveal_personal_data' => true ], self::ABILITY ) );
		$this->assertSame( [], ( $args['execute_callback'] )( [] ) );
		$this->assertTrue( ( $args['permission_callback'] )( [] ) );
	}

	/**
	 * No reveal input where it cannot fit or would do nothing.
	 *
	 * @return void
	 */
	public function test_no_reveal_input_off_balanced_or_on_other_schemas(): void {
		$string = [ 'input_schema' => [ 'type' => 'string' ] ];
		$object = [ 'input_schema' => [ 'type' => 'object' ] ];

		$this->assertSame( $string, $this->redactor->offer_reveal( $string, self::ABILITY ) );
		$this->assertSame( $object, $this->redactor->offer_reveal( $object, 'mcp-adapter/execute-ability' ) );

		$GLOBALS['albert_test_options']['albert_privacy_mode'] = 'strict';
		$this->assertSame( $object, $this->redactor->offer_reveal( $object, self::ABILITY ) );
	}
}
