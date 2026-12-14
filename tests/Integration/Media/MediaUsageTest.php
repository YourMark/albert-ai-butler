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
		$this->assertStringContainsString( 'post title', $kinds['featured_image']['note'], 'A linked Post Featured Image block shows the title.' );
		$this->assertArrayNotHasKey( 'shared', $kinds['block'] );
	}

	/**
	 * A synced pattern instance with an override is a place of its own; one without is the pattern's place, listed once.
	 *
	 * @return void
	 */
	public function test_a_pattern_override_is_its_own_place(): void {
		$id      = $this->image;
		$other   = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		$pattern = $this->pattern( $id, 'Team photo', '{"__default":{"source":"core/pattern-overrides"}}' );
		$swapped = $this->pattern( $other, 'Team photo', '{"__default":{"source":"core/pattern-overrides"}}' );

		$alt_only   = self::factory()->post->create(
			[
				'post_content' => '<!-- wp:paragraph --><p>Meet the team.</p><!-- /wp:paragraph -->'
					. '<!-- wp:block {"ref":' . $pattern . ',"content":{"Team photo":{"alt":"The team at the stand"}}} /-->'
					. '<!-- wp:paragraph --><p>We are hiring.</p><!-- /wp:paragraph -->',
			]
		);
		$unchanged  = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $pattern . ',"content":{"Team photo":{"caption":"Only the caption"}}} /-->' ] );
		$image_only = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $swapped . ',"content":{"Team photo":{"id":' . $id . ',"url":"x.jpg"}}} /-->' ] );

		$places = array_column( MediaUsage::of( $id )['placements'], null, 'post_id' );

		$this->assertEqualsCanonicalizing( [ $pattern, $alt_only, $image_only ], array_keys( $places ) );
		$this->assertArrayNotHasKey( $unchanged, $places, 'Shown with the pattern\'s alt text: listed once, in the pattern.' );

		$this->assertTrue( $places[ $pattern ]['shared'] );
		$this->assertSame( 'Pattern alt', $places[ $pattern ]['alt'] );

		$place = $places[ $alt_only ];
		$this->assertSame( 'core/block', $place['block'] );
		$this->assertSame( [ 1 ], $place['path'] );
		$this->assertSame( 'Team photo', $place['override'] );
		$this->assertSame( 1, $place['occurrence'] );
		$this->assertSame( 'The team at the stand', $place['alt'] );
		$this->assertSame( 'Meet the team.', $place['before'] );
		$this->assertSame( 'We are hiring.', $place['after'] );
		$this->assertArrayNotHasKey( 'shared', $place );

		$this->assertSame( 'Pattern alt', $places[ $image_only ]['alt'], 'Without an alt override the pattern\'s shows.' );
		$this->assertSame( 'Team photo', $places[ $image_only ]['override'] );

		$this->assertSame( [], array_column( MediaUsage::of( $other )['placements'], 'override' ), 'Where another file takes its place, the pattern image is not shown.' );
	}

	/**
	 * A pattern image that takes no alt override (per-attribute bindings without alt) is listed with a note.
	 *
	 * @return void
	 */
	public function test_a_pattern_without_an_alt_override_says_so(): void {
		$id      = $this->image;
		$other   = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		$pattern = $this->pattern( $other, 'Logo', '{"id":{"source":"core/pattern-overrides"},"url":{"source":"core/pattern-overrides"}}' );
		$post    = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $pattern . ',"content":{"Logo":{"id":' . $id . ',"url":"x.jpg"}}} /-->' ] );

		$place = array_column( MediaUsage::of( $id )['placements'], null, 'post_id' )[ $post ];

		$this->assertSame( 'Logo', $place['override'] );
		$this->assertSame( 'Pattern alt', $place['alt'] );
		$this->assertArrayNotHasKey( 'occurrence', $place );
		$this->assertStringContainsString( 'pattern', $place['note'] );
	}

	/**
	 * A [gallery] shortcode shows the media library alt text: listed with a note, by ids, include or the post's attachments.
	 *
	 * @return void
	 */
	public function test_a_gallery_shortcode_shows_the_library_alt(): void {
		$id      = $this->image;
		$by_ids  = self::factory()->post->create( [ 'post_content' => '<p>Our shop.</p>[gallery ids="99999,' . $id . '"]<p>Come by.</p>' ] );
		$block   = self::factory()->post->create( [ 'post_content' => '<!-- wp:shortcode -->[gallery include="' . $id . '" columns="2"]<!-- /wp:shortcode -->' ] );
		$parent  = self::factory()->post->create( [ 'post_content' => '<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode -->' ] );
		$exclude = self::factory()->post->create( [ 'post_content' => '[gallery id="' . $parent . '" exclude="' . $id . '"]' ] );
		$escaped = self::factory()->post->create( [ 'post_content' => '<p>Type [[gallery ids="' . $id . '"]] to show one.</p>' ] );
		$longer  = self::factory()->post->create( [ 'post_content' => '[gallery ids="' . $id . '7"]' ] );
		$other   = self::factory()->post->create( [ 'post_content' => '[gallery id="' . $parent . '" link="none"]' ] );
		$file    = self::factory()->post->create( [ 'post_content' => '[gallery ids="' . $id . '" link="file"]' ] );
		wp_update_post(
			[
				'ID'           => $id,
				'post_parent'  => $parent,
				'post_excerpt' => 'Our shop at night',
			]
		);

		$places = array_column( MediaUsage::of( $id )['placements'], null, 'post_id' );

		foreach ( [ $exclude, $escaped, $longer ] as $none ) {
			$this->assertArrayNotHasKey( $none, $places );
		}
		foreach ( [ $by_ids, $block, $parent, $other, $file ] as $shown ) {
			$this->assertSame( 'gallery_shortcode', $places[ $shown ]['kind'] );
			$this->assertSame( 'Library default', $places[ $shown ]['alt'] );
			$this->assertFalse( $places[ $shown ]['decorative'] );
			$this->assertSame( 'Our shop at night', $places[ $shown ]['caption'], 'A gallery shows the file\'s own caption.' );
			$this->assertArrayNotHasKey( 'occurrence', $places[ $shown ] );
			$this->assertStringContainsString( 'albert/update-media', $places[ $shown ]['note'] );
		}
		$this->assertSame( 'Our shop.', $places[ $by_ids ]['before'] );
		$this->assertSame( 'Come by.', $places[ $by_ids ]['after'] );
		$this->assertSame( 'core/shortcode', $places[ $block ]['block'] );
		$this->assertSame( get_attachment_link( $id ), $places[ $by_ids ]['link'], 'By default each image links to its attachment page.' );
		$this->assertSame( '', $places[ $other ]['link'] );
		$this->assertSame( wp_get_attachment_url( $id ), $places[ $file ]['link'] );
	}

	/**
	 * A [gallery] shows images only, and one without an id in a pattern shows the page's attachments, which are not known.
	 *
	 * @return void
	 */
	public function test_a_gallery_shortcode_that_cannot_show_the_file(): void {
		$video   = self::factory()->attachment->create( [ 'post_mime_type' => 'video/mp4' ] );
		$pattern = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode -->',
			]
		);
		self::factory()->post->create( [ 'post_content' => '[gallery ids="' . $video . '"]' ] );
		wp_update_post(
			[
				'ID'          => $this->image,
				'post_parent' => $pattern,
			]
		);

		$this->assertSame( [], MediaUsage::of( $video )['placements'] );
		$this->assertSame( [], MediaUsage::of( $this->image )['placements'] );
	}

	/**
	 * An add-on can add places; Albert keeps those with a note in readable posts, without anything that addresses a change.
	 *
	 * @return void
	 */
	public function test_an_add_on_can_add_places(): void {
		$this->setExpectedIncorrectUsage( 'albert/media/usage' );

		$id      = $this->image;
		$product = self::factory()->post->create( [ 'post_title' => 'Birch kit' ] );
		$hidden  = self::factory()->post->create(
			[
				'post_status' => 'private',
				'post_author' => self::factory()->user->create( [ 'role' => 'administrator' ] ),
			]
		);
		self::factory()->post->create( [ 'post_content' => '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="x.jpg" alt="Here" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$seen = null;
		$add  = static function ( array $placements, int $attachment_id ) use ( &$seen, $product, $hidden ): array {
			$seen = $attachment_id;
			// Albert's own place, changed by the add-on, counts as added.
			$placements[] = [ 'occurrence' => 2 ] + $placements[0];
			$placements[] = [
				'post_id'    => $product,
				'title'      => 'Not the title',
				'kind'       => 'product_gallery',
				'occurrence' => 3,
				'override'   => 'x',
				'alt'        => 'Library default',
				'note'       => 'A product gallery shows the media library alt text: set it with albert/update-media.',
			];
			$placements[] = [
				'post_id' => $product,
				'kind'    => 'product_gallery',
			];
			$placements[] = [
				'post_id' => $hidden,
				'kind'    => 'product_gallery',
				'note'    => 'Not readable.',
			];
			$placements[] = [
				'post_id' => 999999,
				'kind'    => 'product_gallery',
				'note'    => 'Gone.',
			];
			$placements[] = 'not a place';

			return $placements;
		};
		add_filter( 'albert/media/usage', $add, 10, 2 );
		$places = MediaUsage::of( $id )['placements'];
		remove_filter( 'albert/media/usage', $add, 10 );

		$this->assertSame( $id, $seen );
		$this->assertCount( 2, $places, 'A changed place without a note is dropped like an added one.' );
		$this->assertSame( 1, $places[0]['occurrence'], 'Albert\'s own place keeps its occurrence.' );

		$added = $places[1];
		$this->assertSame( $product, $added['post_id'] );
		$this->assertSame( 'Birch kit', $added['title'], 'Taken from the post.' );
		$this->assertSame( 'post', $added['post_type'] );
		$this->assertSame( 'product_gallery', $added['kind'] );
		$this->assertArrayNotHasKey( 'occurrence', $added );
		$this->assertArrayNotHasKey( 'override', $added );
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

	/**
	 * An add-on's place in a synced pattern is marked shared from the post; on other content Albert drops `shared`.
	 *
	 * @return void
	 */
	public function test_an_add_on_place_in_a_pattern_is_shared(): void {
		$pattern = self::factory()->post->create(
			[
				'post_type'   => 'wp_block',
				'post_status' => 'publish',
			]
		);
		$post    = self::factory()->post->create();
		$add     = static fn( array $placements ): array => [
			...$placements,
			[
				'post_id' => $pattern,
				'kind'    => 'acme_slider',
				'note'    => 'Set in the slider settings.',
			],
			[
				'post_id' => $post,
				'kind'    => 'acme_slider',
				'shared'  => true,
				'note'    => 'Set in the slider settings.',
			],
		];
		add_filter( 'albert/media/usage', $add );
		$places  = array_column( MediaUsage::of( $this->image )['placements'], null, 'post_id' );
		remove_filter( 'albert/media/usage', $add );

		$this->assertTrue( $places[ $pattern ]['shared'] );
		$this->assertArrayNotHasKey( 'shared', $places[ $post ] );
	}

	/**
	 * A filter that returns something other than a list leaves Albert's places as they are, and says so.
	 *
	 * @return void
	 */
	public function test_a_filter_that_returns_no_array_is_ignored(): void {
		$this->setExpectedIncorrectUsage( 'albert/media/usage' );
		$post = self::factory()->post->create( [ 'post_content' => '<!-- wp:image {"id":' . $this->image . '} --><figure class="wp-block-image"><img src="x.jpg" alt="Here" class="wp-image-' . $this->image . '"/></figure><!-- /wp:image -->' ] );

		add_filter( 'albert/media/usage', '__return_null' );
		$places = MediaUsage::of( $this->image )['placements'];
		remove_filter( 'albert/media/usage', '__return_null' );

		$this->assertSame( [ $post ], array_column( $places, 'post_id' ) );
	}

	/**
	 * When the content search stops at its limit, `more` says there may be places it did not reach.
	 *
	 * @return void
	 */
	public function test_a_search_cut_off_says_there_is_more(): void {
		// Matches the search, but parsing finds no image in it.
		self::factory()->post->create_many( 101, [ 'post_content' => '<!-- wp:acme/counter {"id":' . $this->image . ',"start":1} /-->' ] );

		$usage = MediaUsage::of( $this->image );

		$this->assertSame( [], $usage['placements'] );
		$this->assertTrue( $usage['more'] );
	}

	/**
	 * A failed gallery search keeps the block places and says there may be more; a failed search finds nothing and says so too.
	 *
	 * @return void
	 */
	public function test_a_failed_search_says_there_is_more(): void {
		global $wpdb;

		$block = self::factory()->post->create( [ 'post_content' => '<!-- wp:image {"id":' . $this->image . '} --><figure class="wp-block-image"><img src="x.jpg" alt="Here" class="wp-image-' . $this->image . '"/></figure><!-- /wp:image -->' ] );
		self::factory()->post->create( [ 'post_content' => '[gallery ids="' . $this->image . '"]' ] );
		set_post_thumbnail( self::factory()->post->create(), $this->image );

		$gallery  = static fn( string $query ): string => str_contains( $query, '[gallery' ) ? str_replace( 'ORDER BY post_modified', 'ORDER BY no_such_column', $query ) : $query;
		$any      = static fn( string $query ): string => str_contains( $query, 'post_content LIKE' ) || str_contains( $query, '_thumbnail_id' ) ? $query . ' no_such_clause' : $query;
		$suppress = $wpdb->suppress_errors( true );

		add_filter( 'query', $gallery );
		$partial = MediaUsage::of( $this->image );
		remove_filter( 'query', $gallery );

		add_filter( 'query', $any );
		$none = MediaUsage::of( $this->image );
		remove_filter( 'query', $any );

		$wpdb->suppress_errors( $suppress );

		$this->assertSame( [ 'block' ], array_column( array_filter( $partial['placements'], static fn( array $place ): bool => $place['post_id'] === $block ), 'kind' ) );
		$this->assertNotContains( 'gallery_shortcode', array_column( $partial['placements'], 'kind' ) );
		$this->assertTrue( $partial['more'] );
		$this->assertSame( [], $none['placements'] );
		$this->assertTrue( $none['more'] );
	}

	/**
	 * Each override shape lists the alt text the front end shows for the file, as do_blocks() renders it.
	 *
	 * @dataProvider overrideShapes
	 *
	 * @param string $pattern  The pattern's blocks; `%1$d` is the file, `%2$d` another one.
	 * @param string $instance The instance's attributes after "ref"; `%1$d` is the file.
	 * @param string $alt      The alt text the front end shows.
	 * @param bool   $listed   Whether the instance is a place of its own.
	 *
	 * @return void
	 */
	public function test_the_listed_alt_is_what_the_front_end_shows( string $pattern, string $instance, string $alt, bool $listed ): void {
		$other   = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		$ref     = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => sprintf( $pattern, $this->image, $other ),
			]
		);
		$content = '<!-- wp:block {"ref":' . $ref . ',' . sprintf( $instance, $this->image ) . '} /-->';
		$post    = self::factory()->post->create( [ 'post_content' => $content ] );

		$this->assertSame( [ $alt ], array_values( array_unique( $this->rendered_alts( do_blocks( $content ) ) ) ), 'The front end.' );

		$places = array_column( MediaUsage::of( $this->image )['placements'], null, 'post_id' );
		if ( ! $listed ) {
			$this->assertArrayNotHasKey( $post, $places );
			$this->assertSame( $alt, $places[ $ref ]['alt'], 'Shown as the pattern has it, so listed in the pattern.' );
			return;
		}
		$this->assertSame( $alt, $places[ $post ]['alt'] );
		$this->assertSame( 'Hero', $places[ $post ]['override'] );
	}

	/**
	 * Current and older override shapes, blocks that share a name, an empty and a null alt.
	 *
	 * @return array<string, array{string, string, string, bool}>
	 */
	public static function overrideShapes(): array {
		$image = static fn( string $id, string $alt ): string => '<!-- wp:image {"id":' . $id . ',"metadata":{"name":"Hero","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><figure class="wp-block-image"><img src="p.jpg" alt="' . $alt . '" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		$one   = $image( '%1$d', 'Pattern alt' );

		return [
			'current'            => [ $one, '"content":{"Hero":{"alt":"Here"}}', 'Here', true ],
			'values'             => [ $one, '"content":{"Hero":{"values":{"alt":"Here"}}}', 'Pattern alt', true ],
			'overrides'          => [ $one, '"overrides":{"Hero":{"alt":"Here"}}', 'Pattern alt', true ],
			'overrides + values' => [ $one, '"overrides":{"Hero":{"values":{"alt":"Here"}}}', 'Pattern alt', true ],
			'empty alt'          => [ $one, '"content":{"Hero":{"alt":""}}', '', true ],
			'null alt'           => [ $image( '%2$d', 'Pattern alt' ), '"content":{"Hero":{"alt":null,"id":%1$d,"url":"x.jpg"}}', 'Pattern alt', true ],
			'same name'          => [ '<!-- wp:group {"metadata":{"name":"Hero"}} --><div class="wp-block-group">' . $image( '%2$d', 'First' ) . $one . '</div><!-- /wp:group -->', '"content":{"Hero":{"alt":"Here"}}', 'Here', true ],
			'caption only'       => [ $one, '"content":{"Hero":{"caption":"Kept"}}', 'Pattern alt', false ],
		];
	}

	/**
	 * Images that share a name in a pattern take one override: each file is listed, saying how many images the alt goes to.
	 *
	 * @return void
	 */
	public function test_images_that_share_a_name_share_the_override(): void {
		$other   = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		$image   = static fn( int $id ): string => '<!-- wp:image {"id":' . $id . ',"metadata":{"name":"Hero","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><figure class="wp-block-image"><img src="p.jpg" alt="Pattern alt" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->';
		$pattern = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph {"metadata":{"name":"Hero","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><p>Text</p><!-- /wp:paragraph -->' . $image( $this->image ) . $image( $other ),
			]
		);
		$post    = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $pattern . ',"content":{"Hero":{"alt":"Both"}}} /-->' ] );

		foreach ( [ $this->image, $other ] as $file ) {
			$place = array_column( MediaUsage::of( $file )['placements'], null, 'post_id' )[ $post ];
			$this->assertSame( 'Both', $place['alt'] );
			$this->assertSame( 2, $place['alt_applies_to'], 'The paragraph of that name takes no alt.' );
			$this->assertSame( 1, $place['occurrence'] );
		}
	}

	/**
	 * A pattern WordPress does not render, unpublished or with a password, shows no override.
	 *
	 * @return void
	 */
	public function test_an_unrendered_pattern_shows_no_override(): void {
		foreach ( [ [ 'post_status' => 'draft' ], [ 'post_password' => 'secret' ] ] as $args ) {
			$pattern = self::factory()->post->create(
				$args + [
					'post_type'    => 'wp_block',
					'post_status'  => 'publish',
					'post_content' => '<!-- wp:image {"id":' . $this->image . ',"metadata":{"name":"Hero","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><figure class="wp-block-image"><img src="p.jpg" alt="Pattern alt" class="wp-image-' . $this->image . '"/></figure><!-- /wp:image -->',
				]
			);
			self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $pattern . ',"content":{"Hero":{"alt":"Here"}}} /-->' ] );
		}

		$this->assertSame( [], array_column( MediaUsage::of( $this->image )['placements'], 'override' ) );
	}

	/**
	 * An instance inside another pattern is shared; an override on the outer instance does not reach it.
	 *
	 * @return void
	 */
	public function test_an_instance_inside_a_pattern(): void {
		$inner = $this->pattern( $this->image, 'Hero', '{"__default":{"source":"core/pattern-overrides"}}' );
		$outer = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:block {"ref":' . $inner . ',"content":{"Hero":{"alt":"Inside"}}} /-->',
			]
		);
		$post  = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $outer . ',"content":{"Hero":{"alt":"Outside"}}} /-->' ] );

		$places = array_column( MediaUsage::of( $this->image )['placements'], null, 'post_id' );

		$this->assertSame( 'Inside', $places[ $outer ]['alt'] );
		$this->assertTrue( $places[ $outer ]['shared'] );
		$this->assertSame( 'Hero', $places[ $outer ]['override'] );
		$this->assertArrayNotHasKey( $post, $places );
		$this->assertSame( [ 'Inside' ], $this->rendered_alts( do_blocks( get_post( $post )->post_content ) ) );
	}

	/**
	 * A pattern that binds only the alt takes an alt override; an id override it does not bind changes nothing.
	 *
	 * @return void
	 */
	public function test_a_per_attribute_alt_binding(): void {
		$pattern = $this->pattern( $this->image, 'Logo', '{"alt":{"source":"core/pattern-overrides"}}' );
		$content = '<!-- wp:block {"ref":' . $pattern . ',"content":{"Logo":{"alt":"Our logo","id":99999}}} /-->';
		$post    = self::factory()->post->create( [ 'post_content' => $content ] );

		$place = array_column( MediaUsage::of( $this->image )['placements'], null, 'post_id' )[ $post ];

		$this->assertSame( 'Our logo', $place['alt'] );
		$this->assertSame( 1, $place['occurrence'] );
		$this->assertSame( [ 'Our logo' ], $this->rendered_alts( do_blocks( $content ) ) );
	}

	/**
	 * An instance in content the user cannot read is left out.
	 *
	 * @return void
	 */
	public function test_an_instance_the_user_cannot_read(): void {
		$pattern = $this->pattern( $this->image, 'Hero', '{"__default":{"source":"core/pattern-overrides"}}' );
		self::factory()->post->create(
			[
				'post_status'  => 'private',
				'post_author'  => self::factory()->user->create( [ 'role' => 'administrator' ] ),
				'post_content' => '<!-- wp:block {"ref":' . $pattern . ',"content":{"Hero":{"alt":"Here"}}} /-->',
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$this->assertSame( [ $pattern ], array_column( MediaUsage::of( $this->image )['placements'], 'post_id' ) );
	}

	/**
	 * The alt text of each image of one file in rendered HTML.
	 *
	 * @param string $html Rendered HTML.
	 *
	 * @return list<string>
	 */
	private function rendered_alts( string $html ): array {
		$alts      = [];
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( 'img' ) ) {
			if ( $processor->has_class( 'wp-image-' . $this->image ) ) {
				$alts[] = (string) $processor->get_attribute( 'alt' );
			}
		}

		return $alts;
	}

	/**
	 * A published synced pattern with one Image block named for overrides.
	 *
	 * @param int    $image    The file it shows.
	 * @param string $name     The block's `metadata.name`.
	 * @param string $bindings The block's `metadata.bindings`, as JSON.
	 *
	 * @return int The wp_block post.
	 */
	private function pattern( int $image, string $name, string $bindings ): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:image {"id":' . $image . ',"metadata":{"name":"' . $name . '","bindings":' . $bindings . '}} --><figure class="wp-block-image"><img src="p.jpg" alt="Pattern alt" class="wp-image-' . $image . '"/></figure><!-- /wp:image -->',
			]
		);
	}
}
