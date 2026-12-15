<?php
/**
 * Unit tests for UnloggedInput.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Logging;

use Albert\Logging\UnloggedInput;
use PHPUnit\Framework\TestCase;

/**
 * A user search term never reaches an observer; everything else does.
 *
 * @covers \Albert\Logging\UnloggedInput
 */
class UnloggedInputTest extends TestCase {

	/**
	 * Find Users' search term is masked, its other input kept.
	 *
	 * @return void
	 */
	public function test_masks_the_find_users_search_term(): void {
		$this->assertSame(
			[
				'search'   => UnloggedInput::MASK,
				'per_page' => 5,
			],
			UnloggedInput::mask(
				'albert/find-users',
				[
					'search'   => 'jane@example.com',
					'per_page' => 5,
				]
			)
		);
	}

	/**
	 * Other abilities, an empty term and non-array input pass unchanged.
	 *
	 * @return void
	 */
	public function test_leaves_everything_else_alone(): void {
		$this->assertSame( [ 'search' => 'hello' ], UnloggedInput::mask( 'albert/find-posts', [ 'search' => 'hello' ] ) );
		$this->assertSame( [ 'search' => '' ], UnloggedInput::mask( 'albert/find-users', [ 'search' => '' ] ) );
		$this->assertNull( UnloggedInput::mask( 'albert/find-users', null ) );
	}

	/**
	 * Core's user query has its search term masked inside `where`, the rest kept.
	 *
	 * @return void
	 */
	public function test_masks_a_nested_search_term(): void {
		$this->assertSame(
			[
				'where'  => [
					'search' => UnloggedInput::MASK,
					'roles'  => [ 'editor' ],
				],
				'fields' => [ 'id' ],
			],
			UnloggedInput::mask(
				'core/users-query',
				[
					'where'  => [
						'search' => 'jane@example.com',
						'roles'  => [ 'editor' ],
					],
					'fields' => [ 'id' ],
				]
			)
		);
		$this->assertSame( [ 'where' => 'x' ], UnloggedInput::mask( 'core/users-query', [ 'where' => 'x' ] ) );
	}

	/**
	 * The execute meta-tool's parameters are masked as the ability it runs.
	 *
	 * @return void
	 */
	public function test_masks_the_parameters_of_the_execute_meta_tool(): void {
		$this->assertSame(
			[
				'ability_name' => 'core/users-query',
				'parameters'   => [ 'where' => [ 'search' => UnloggedInput::MASK ] ],
			],
			UnloggedInput::mask(
				'mcp-adapter/execute-ability',
				[
					'ability_name' => 'core/users-query',
					'parameters'   => [ 'where' => [ 'search' => 'jane@example.com' ] ],
				]
			)
		);
		$this->assertSame(
			[
				'ability_name' => 'albert/find-posts',
				'parameters'   => [ 'search' => 'cinnamon' ],
			],
			UnloggedInput::mask(
				'mcp-adapter/execute-ability',
				[
					'ability_name' => 'albert/find-posts',
					'parameters'   => [ 'search' => 'cinnamon' ],
				]
			)
		);
	}
}
