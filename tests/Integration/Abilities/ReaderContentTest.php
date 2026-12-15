<?php
/**
 * Integration tests for what someone without edit rights gets of a post's content.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WordPress\Pages\FindPages;
use Albert\Abilities\WordPress\Pages\ViewPage;
use Albert\Abilities\WordPress\Posts\FindPosts;
use Albert\Abilities\WordPress\Posts\ViewPost;
use Albert\MCP\CoreExtensions\ContentQueryFields;
use Albert\Media\MediaUsage;
use Albert\Tests\TestCase;

/**
 * Anyone can be allowed to connect, a customer too: they get what the site shows them.
 *
 * @covers \Albert\Abilities\WordPress\ProtectedContent::for_reader
 * @since 1.7.0
 */
class ReaderContentTest extends TestCase {

	private const STORED = '<!-- wp:paragraph --><p>For everyone</p><!-- /wp:paragraph -->[albert_members]Members only[/albert_members]';

	/**
	 * A shortcode that hides its content, as a membership plugin does.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		add_shortcode( 'albert_members', static fn(): string => 'Please join.' );
	}

	/**
	 * Remove the shortcode.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_shortcode( 'albert_members' );

		parent::tear_down();
	}

	/**
	 * A reader gets the rendered content from every ability, in every format; an author the stored markup.
	 *
	 * @return void
	 */
	public function test_a_reader_gets_what_the_site_shows(): void {
		$owner = self::factory()->user->create( [ 'role' => 'editor' ] );
		$ids   = [];
		foreach ( [ 'post', 'page' ] as $type ) {
			$ids[ $type ] = self::factory()->post->create(
				[
					'post_type'    => $type,
					'post_author'  => $owner,
					'post_content' => self::STORED,
				]
			);
		}
		$format = [ 'content', 'blocks', 'plaintext', 'html', 'markdown' ];
		$all    = static fn(): array => [
			( new ViewPost() )->execute(
				[
					'id'     => $ids['post'],
					'format' => $format,
				]
			),
			( new ViewPage() )->execute(
				[
					'id'     => $ids['page'],
					'format' => $format,
				]
			),
			( new FindPosts() )->execute( [ 'format' => $format ] ),
			( new FindPages() )->execute( [ 'format' => $format ] ),
		];

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		foreach ( $all() as $index => $result ) {
			$json = (string) wp_json_encode( $result );
			$this->assertStringContainsString( 'For everyone', $json, "Result {$index}" );
			$this->assertStringContainsString( 'Please join.', $json, "Result {$index}" );
			foreach ( [ 'Members only', 'albert_members', 'wp:paragraph' ] as $hidden ) {
				$this->assertStringNotContainsString( $hidden, $json, "Result {$index}" );
			}
		}

		// An author cannot edit that page, but works on the site and could read it in 1.6.0.
		foreach ( [ $owner, self::factory()->user->create( [ 'role' => 'author' ] ) ] as $staff ) {
			wp_set_current_user( $staff );
			foreach ( $all() as $index => $result ) {
				$json = (string) wp_json_encode( $result );
				$this->assertStringContainsString( 'Members only', $json, "Result {$index}" );
				$this->assertStringContainsString( 'wp:paragraph', $json, "Result {$index}" );
			}
		}
	}

	/**
	 * Where an image is used quotes stored text, so someone who may only upload files does not get it.
	 *
	 * @return void
	 */
	public function test_media_usage_quotes_nothing_to_someone_who_only_uploads(): void {
		$image = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		self::factory()->post->create(
			[
				'post_author'  => self::factory()->user->create( [ 'role' => 'editor' ] ),
				'post_content' => "<!-- wp:paragraph --><p>Text beside it</p><!-- /wp:paragraph -->\n<!-- wp:image {\"id\":{$image}} -->\n<figure class=\"wp-block-image\"><img src=\"x.jpg\" alt=\"A\" class=\"wp-image-{$image}\"/></figure>\n<!-- /wp:image -->",
			]
		);

		$customer = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		get_userdata( $customer )->add_cap( 'upload_files' );
		wp_set_current_user( $customer );
		$this->assertStringNotContainsString( 'Text beside it', (string) wp_json_encode( MediaUsage::of( $image ) ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertStringContainsString( 'Text beside it', (string) wp_json_encode( MediaUsage::of( $image ) ) );
	}

	/**
	 * Rendering leaves the global post as it was.
	 *
	 * @return void
	 */
	public function test_rendering_puts_the_global_post_back(): void {
		$current = get_post( self::factory()->post->create() );
		$other   = self::factory()->post->create( [ 'post_content' => self::STORED ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		foreach ( [ null, $current ] as $before ) {
			$GLOBALS['post'] = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture.
			( new ViewPost() )->execute( [ 'id' => $other ] );
			$this->assertSame( $before, $GLOBALS['post'] );
		}
	}

	/**
	 * What Albert adds to WordPress's content query follows the same rule.
	 *
	 * @return void
	 */
	public function test_the_content_query_fields_follow_the_same_rule(): void {
		$post   = get_post( self::factory()->post->create( [ 'post_content' => self::STORED ] ) );
		$method = new \ReflectionMethod( ContentQueryFields::class, 'content' );
		$build  = static fn(): string => (string) wp_json_encode( $method->invoke( null, $post, [ 'content', 'blocks' ], [] ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertStringNotContainsString( 'Members only', $build() );
		$this->assertStringContainsString( 'Please join.', $build() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertStringContainsString( 'Members only', $build() );
	}
}
