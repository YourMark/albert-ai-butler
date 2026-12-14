<?php
/**
 * Integration tests for where a media file is used.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Media;

use Albert\Abilities\WordPress\Media\UpdateImageAlt;
use Albert\Media\MediaUsage;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * Each placement, with its own alt text, link, caption and surrounding text.
 *
 * @covers \Albert\Media\MediaUsage
 * @covers \Albert\Abilities\WordPress\Media\ViewMedia
 */
class MediaUsageTest extends TestCase {

	/**
	 * The media file.
	 *
	 * @var int
	 */
	private int $image;

	/**
	 * Create the file and log in as an editor.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->image = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		update_post_meta( $this->image, '_wp_attachment_image_alt', 'Library default' );
	}

	/**
	 * A block placement: path, alt there, link, caption, nearby text and heading.
	 *
	 * @return void
	 */
	public function test_a_block_placement_and_its_context(): void {
		$id   = $this->image;
		$post = self::factory()->post->create(
			[
				'post_title'   => 'Spring range',
				'post_content' => '<!-- wp:heading --><h2 class="wp-block-heading">New drums</h2><!-- /wp:heading -->'
					. '<!-- wp:paragraph --><p>Our birch kit arrived today.</p><!-- /wp:paragraph -->'
					. '<!-- wp:image {"id":' . $id . ',"linkDestination":"custom"} --><figure class="wp-block-image"><a href="https://example.test/shop"><img src="x.jpg" alt="Birch kit in blue" class="wp-image-' . $id . '"/></a><figcaption class="wp-element-caption">The 2026 kit</figcaption></figure><!-- /wp:image -->'
					. '<!-- wp:paragraph --><p>Order before Friday.</p><!-- /wp:paragraph -->',
			]
		);

		$placement = MediaUsage::of( $id )['placements'][0];

		$this->assertSame( $post, $placement['post_id'] );
		$this->assertSame( 'block', $placement['kind'] );
		$this->assertSame( 'core/image', $placement['block'] );
		$this->assertSame( [ 2 ], $placement['path'] );
		$this->assertSame( 'Birch kit in blue', $placement['alt'] );
		$this->assertSame( 'https://example.test/shop', $placement['link'] );
		$this->assertSame( 'The 2026 kit', $placement['caption'] );
		$this->assertSame( 'New drums', $placement['heading'] );
		$this->assertSame( 'Our birch kit arrived today.', $placement['before'] );
		$this->assertSame( 'Order before Friday.', $placement['after'] );
		$this->assertFalse( $placement['decorative'] );
	}

	/**
	 * Inside a gallery, in classic content and as a featured image; a decorative image says so.
	 *
	 * @return void
	 */
	public function test_every_kind_of_placement(): void {
		$id = $this->image;
		self::factory()->post->create( [ 'post_content' => '<!-- wp:gallery --><figure class="wp-block-gallery"><!-- wp:image {"id":' . $id . ',"isDecorative":true} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image --></figure><!-- /wp:gallery -->' ] );
		self::factory()->post->create( [ 'post_content' => '<p>Old post <img class="alignnone wp-image-99999" src="a.jpg" alt="Other"> and <img class="size-full wp-image-' . $id . '" src="x.jpg" alt="Classic alt"></p>' ] );
		$featured = self::factory()->post->create();
		// Direct: set_post_thumbnail() needs a real image file.
		update_post_meta( $featured, '_thumbnail_id', $id );

		$kinds = [];
		foreach ( MediaUsage::of( $id )['placements'] as $placement ) {
			$kinds[ $placement['kind'] ] = $placement;
		}

		$this->assertSame( [ 0, 0 ], $kinds['block']['path'] );
		$this->assertTrue( $kinds['block']['decorative'] );
		$this->assertSame( 'Classic alt', $kinds['classic']['alt'] );
		$this->assertSame( $featured, $kinds['featured_image']['post_id'] );
	}

	/**
	 * A fixed cover background and a video show the file without an <img>: listed, with no alt text to set.
	 *
	 * @return void
	 */
	public function test_a_place_without_an_img_is_still_listed(): void {
		$id    = $this->image;
		$video = self::factory()->attachment->create( [ 'post_mime_type' => 'video/mp4' ] );
		$post  = self::factory()->post->create(
			[
				'post_content' => '<!-- wp:cover {"url":"x.jpg","id":' . $id . ',"alt":"Stage","hasParallax":true,"dimRatio":50} --><div class="wp-block-cover has-parallax"><div role="img" aria-label="Stage" class="wp-block-cover__image-background wp-image-' . $id . ' has-parallax" style="background-position:50% 50%;background-image:url(x.jpg)"></div><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph --><p>Live tonight</p><!-- /wp:paragraph --></div></div><!-- /wp:cover -->'
					. '<!-- wp:media-text {"mediaId":' . $video . ',"mediaType":"video"} --><div class="wp-block-media-text"><figure class="wp-block-media-text__media"><video controls src="v.mp4"></video></figure><div class="wp-block-media-text__content"><!-- wp:paragraph --><p>Watch the set</p><!-- /wp:paragraph --></div></div><!-- /wp:media-text -->',
			]
		);

		$cover = MediaUsage::of( $id )['placements'];
		$this->assertCount( 1, $cover );
		$this->assertSame( [ 0 ], $cover[0]['path'] );
		$this->assertSame( '', $cover[0]['alt'] );
		$this->assertSame( 'Live tonight', $cover[0]['after'] );
		$this->assertArrayNotHasKey( 'occurrence', $cover[0] );
		$this->assertArrayHasKey( 'note', $cover[0] );

		$clip = MediaUsage::of( $video )['placements'];
		$this->assertSame( [ 'core/media-text' ], array_column( $clip, 'block' ) );
		$this->assertArrayHasKey( 'note', $clip[0] );

		$refused = ( new UpdateImageAlt() )->execute(
			[
				'post_id' => $post,
				'images'  => [
					[
						'media_id' => $id,
						'path'     => [ 0 ],
						'alt'      => 'Stage',
					],
				],
			]
		);
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertStringContainsString( 'without an <img>', $refused->get_error_message() );
	}

	/**
	 * A place albert/update-image-alt would refuse has a note and no occurrence, so no assistant makes the call.
	 *
	 * @return void
	 */
	public function test_a_place_that_cannot_be_changed_says_so(): void {
		$id   = $this->image;
		$card = self::factory()->post->create( [ 'post_content' => '<!-- wp:acme/card {"alt":"Old"} --><div><img class="wp-image-' . $id . '" src="x.jpg" alt="Old"/></div><!-- /wp:acme/card -->' ] );

		$place = MediaUsage::of( $id )['placements'][0];
		$this->assertSame( $card, $place['post_id'] );
		$this->assertSame( 'Old', $place['alt'] );
		$this->assertArrayNotHasKey( 'occurrence', $place );
		$this->assertStringContainsString( 'acme/card', $place['note'] );

		wp_delete_post( $card, true );
		// Templates are read with the theme options capability.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'single',
				'post_content' => '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="x.jpg" alt="Old" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->',
			]
		);

		$place = MediaUsage::of( $id )['placements'][0];
		$this->assertSame( 'wp_template', $place['post_type'] );
		$this->assertArrayNotHasKey( 'occurrence', $place );
		$this->assertArrayHasKey( 'note', $place );
	}

	/**
	 * A valueless attribute, as in `<img alt>` or `<a href>`, is empty rather than "1".
	 *
	 * @return void
	 */
	public function test_a_valueless_attribute_is_empty(): void {
		self::factory()->post->create( [ 'post_content' => '<p>Before <a href><img class="wp-image-' . $this->image . '" src="x.jpg" alt></a></p>' ] );

		$place = MediaUsage::of( $this->image )['placements'][0];
		$this->assertSame( '', $place['alt'] );
		$this->assertSame( '', $place['link'] );
	}

	/**
	 * A longer id that starts with this one is not a match, and content the user cannot read is left out.
	 *
	 * @return void
	 */
	public function test_no_false_or_hidden_matches(): void {
		$id    = $this->image;
		$other = (int) ( $id . '7' );
		self::factory()->post->create( [ 'post_content' => '<!-- wp:image {"id":' . $other . '} --><figure class="wp-block-image"><img src="y.jpg" alt="" class="wp-image-' . $other . '"/></figure><!-- /wp:image -->' ] );
		self::factory()->post->create(
			[
				'post_status'  => 'private',
				'post_author'  => self::factory()->user->create( [ 'role' => 'administrator' ] ),
				'post_content' => '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->',
			]
		);

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$this->assertSame( [], MediaUsage::of( $id )['placements'] );
	}

	/**
	 * A password-protected post is left out for a user who cannot edit it, as view-post would.
	 *
	 * @return void
	 */
	public function test_a_password_protected_post_needs_edit_rights(): void {
		$id   = $this->image;
		$post = self::factory()->post->create(
			[
				'post_password' => 'secret',
				'post_author'   => self::factory()->user->create( [ 'role' => 'editor' ] ),
				'post_content'  => '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->',
			]
		);
		update_post_meta( $post, '_thumbnail_id', $id );

		$this->assertCount( 2, MediaUsage::of( $id )['placements'], 'An editor may edit it.' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$this->assertSame( [], MediaUsage::of( $id )['placements'] );
	}

	/**
	 * Content of a post type that is no longer registered is skipped without a notice.
	 *
	 * @return void
	 */
	public function test_an_unregistered_post_type_is_skipped(): void {
		register_post_type( 'albert_gone' );
		$post = self::factory()->post->create( [ 'post_type' => 'albert_gone' ] );
		update_post_meta( $post, '_thumbnail_id', $this->image );
		unregister_post_type( 'albert_gone' );

		$this->assertSame( [], MediaUsage::of( $this->image )['placements'] );
	}

	/**
	 * The content search covers only post types with an editor.
	 *
	 * @return void
	 */
	public function test_post_types_without_an_editor_are_not_searched(): void {
		register_post_type(
			'albert_rows',
			[
				'public'   => true,
				'supports' => [ 'title' ],
			]
		);
		self::factory()->post->create(
			[
				'post_type'    => 'albert_rows',
				'post_content' => '<!-- wp:image {"id":' . $this->image . '} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $this->image . '"/></figure><!-- /wp:image -->',
			]
		);

		$this->assertSame( [], MediaUsage::of( $this->image )['placements'] );

		unregister_post_type( 'albert_rows' );
	}

	/**
	 * Posts using a longer id that starts with this one do not crowd out a real placement.
	 *
	 * @return void
	 */
	public function test_longer_ids_do_not_fill_the_search(): void {
		$id    = $this->image;
		$other = (int) ( $id . '7' );
		$real  = self::factory()->post->create(
			[
				'post_date'    => '2020-01-01 00:00:00',
				'post_content' => '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->',
			]
		);
		self::factory()->post->create_many( 100, [ 'post_content' => '<!-- wp:image {"id":' . $other . ',"sizeSlug":"large"} --><figure class="wp-block-image"><img src="y.jpg" alt="" class="wp-image-' . $other . ' size-large"/></figure><!-- /wp:image -->' ] );

		$this->assertSame( [ $real ], array_column( MediaUsage::of( $id )['placements'], 'post_id' ) );
	}

	/**
	 * An image in a gallery takes its context from beside the gallery.
	 *
	 * @return void
	 */
	public function test_context_comes_from_the_parent_when_siblings_have_none(): void {
		$id = $this->image;
		self::factory()->post->create(
			[
				'post_content' => '<!-- wp:paragraph --><p>The new showroom.</p><!-- /wp:paragraph -->'
					. '<!-- wp:gallery --><figure class="wp-block-gallery"><!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image --></figure><!-- /wp:gallery -->'
					. '<!-- wp:paragraph --><p>Open on Saturdays.</p><!-- /wp:paragraph -->',
			]
		);

		$placement = MediaUsage::of( $id )['placements'][0];

		$this->assertSame( 'The new showroom.', $placement['before'] );
		$this->assertSame( 'Open on Saturdays.', $placement['after'] );
	}

	/**
	 * A heading inside a container is still the nearest heading for an image after it.
	 *
	 * @return void
	 */
	public function test_a_heading_in_a_container_counts_after_it(): void {
		$id = $this->image;
		self::factory()->post->create(
			[
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:heading --><h2 class="wp-block-heading">New drums</h2><!-- /wp:heading --></div><!-- /wp:group -->'
					. '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="x.jpg" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->',
			]
		);

		$this->assertSame( 'New drums', MediaUsage::of( $id )['placements'][0]['heading'] );
	}

	/**
	 * In classic content the caption is the one around this image, not the first in the post.
	 *
	 * @dataProvider classicCaptions
	 *
	 * @param string $content Classic content with this image (`%d`) after another captioned one.
	 *
	 * @return void
	 */
	public function test_a_classic_caption_belongs_to_its_own_image( string $content ): void {
		self::factory()->post->create( [ 'post_content' => sprintf( $content, $this->image ) ] );

		$this->assertSame( 'Ours', MediaUsage::of( $this->image )['placements'][0]['caption'] );
	}

	/**
	 * Figures, caption shortcodes, and the shortcode's older attribute form.
	 *
	 * @return array<string, array{string}>
	 */
	public static function classicCaptions(): array {
		return [
			'figure'            => [ '<figure><img class="wp-image-99999" src="a.jpg" alt=""><figcaption>Other</figcaption></figure><p>Text</p><figure><img class="wp-image-%d" src="x.jpg" alt=""><figcaption>Ours</figcaption></figure>' ],
			'shortcode'         => [ '[caption id="attachment_99999"]<img class="wp-image-99999" src="a.jpg" alt=""> Other[/caption] [caption id="attachment_%1$d"]<a href="/x"><img class="size-full wp-image-%1$d" src="x.jpg" alt=""></a> Ours[/caption]' ],
			'shortcode caption' => [ '[caption caption="Other"]<img class="wp-image-99999" src="a.jpg" alt="">[/caption] [caption caption="Ours"]<img class="wp-image-%d" src="x.jpg" alt="">[/caption]' ],
		];
	}

	/**
	 * View-media reports the placements next to the file when asked.
	 *
	 * @return void
	 */
	public function test_view_media_includes_the_placements(): void {
		$id = $this->image;
		self::factory()->post->create( [ 'post_content' => '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="x.jpg" alt="Here" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->' ] );

		$result = wp_get_ability( 'albert/view-media' )->execute(
			[
				'id'            => $id,
				'include_usage' => true,
			]
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'Library default', $result['media']['alt_text'] );
		$this->assertSame( 'Here', $result['used_in'][0]['alt'] );
		$this->assertFalse( $result['used_in_more'] );
	}

	/**
	 * A 1.6.0 call, with only the id, returns the file as before, without searching for placements.
	 *
	 * @return void
	 */
	public function test_a_call_with_only_the_id_does_not_search(): void {
		$queries = 0;
		$count   = static function ( string $query ) use ( &$queries ): string {
			if ( str_contains( $query, 'LIKE' ) && str_contains( $query, 'post_content' ) ) {
				++$queries;
			}
			return $query;
		};
		add_filter( 'query', $count );

		$result = wp_get_ability( 'albert/view-media' )->execute( [ 'id' => $this->image ] );

		remove_filter( 'query', $count );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'used_in', $result );
		$this->assertSame( 0, $queries, 'No content scan unless asked.' );
	}

	/**
	 * With include_usage false, view-media returns the file without searching for placements.
	 *
	 * @return void
	 */
	public function test_view_media_can_skip_the_placements(): void {
		$result = wp_get_ability( 'albert/view-media' )->execute(
			[
				'id'            => $this->image,
				'include_usage' => false,
			]
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayNotHasKey( 'used_in', $result );
		$this->assertSame( $this->image, $result['media']['id'] );
	}
}
