<?php
/**
 * Integration tests for albert/update-image-alt.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WordPress\Media\UpdateImageAlt;
use Albert\Blocks\BlockSerializer;
use Albert\Core\AbilitiesState;
use Albert\MCP\Skills\AbilitySkills;
use Albert\Media\MediaUsage;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * One file, several places, each with its own alt text; the other images and the text stay.
 *
 * @covers \Albert\Abilities\WordPress\Media\UpdateImageAlt
 * @covers \Albert\Media\ImageMarkup
 */
class UpdateImageAltTest extends TestCase {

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
		$editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		if ( is_multisite() ) {
			// An editor there has no unfiltered_html, and WordPress rewrites the markup these tests compare.
			grant_super_admin( $editor );
		}
		wp_set_current_user( $editor );
		$this->image = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
	}

	/**
	 * The same image as decoration, information, a link and a cover in one page; each gets what it needs.
	 *
	 * @return void
	 */
	public function test_each_place_gets_its_own_alt(): void {
		$id      = $this->image;
		$content = $this->image_block( 'old' )
			. "\n\n<!-- wp:paragraph -->\n<p>Kept &amp; untouched — <em>exactly</em>.</p>\n<!-- /wp:paragraph -->\n\n"
			. $this->image_block( 'old' ) . "\n\n" . $this->image_block( 'old', 'https://example.test/shop' ) . "\n\n"
			. "<!-- wp:cover {\"url\":\"x.jpg\",\"id\":{$id},\"alt\":\"old\",\"dimRatio\":50} -->\n<div class=\"wp-block-cover\"><img class=\"wp-block-cover__image-background wp-image-{$id}\" alt=\"old\" src=\"x.jpg\" data-object-fit=\"cover\"/><span aria-hidden=\"true\" class=\"wp-block-cover__background has-background-dim\"></span><div class=\"wp-block-cover__inner-container\"><!-- wp:paragraph -->\n<p>Over the image</p>\n<!-- /wp:paragraph --></div></div>\n<!-- /wp:cover -->";
		$post    = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => $content,
			]
		);

		$result = $this->update(
			$post,
			[
				[
					'path'       => [ 0 ],
					'decorative' => true,
				],
				[
					'path' => [ 2 ],
					'alt'  => 'A "birch" kit <b> & cymbals',
				],
				[
					'path' => [ 3 ],
					'alt'  => 'To the shop',
				],
				[
					'path' => [ 4 ],
					'alt'  => 'The band on stage',
				],
			]
		);

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertTrue( $result['updated'] );
		$this->assertSame( 'old', $result['images'][0]['previous_alt'] );
		$this->assertArrayNotHasKey( 'notice', $result );

		$placements = array_column( MediaUsage::of( $id )['placements'], null, 'alt' );
		$this->assertTrue( $placements['']['decorative'] );
		$this->assertSame( [ 2 ], $placements['A "birch" kit <b> & cymbals']['path'] );
		$this->assertSame( 'https://example.test/shop', $placements['To the shop']['link'] );
		$this->assertSame( 'Over the image', $placements['The band on stage']['after'] );

		$stored = get_post( $post )->post_content;
		$this->assertStringContainsString( '"isDecorative":true', $stored );
		$this->assertStringContainsString( 'role="none"', $stored );
		$this->assertStringContainsString( '"alt":"The band on stage"', $stored, 'Cover keeps its alt in the comment too.' );
		$this->assertStringContainsString( '<p>Kept &amp; untouched — <em>exactly</em>.</p>', $stored );

		// And back: the flag and the role go with it.
		$this->update(
			$post,
			[
				[
					'path' => [ 0 ],
					'alt'  => 'Now it matters',
				],
			]
		);
		$stored = get_post( $post )->post_content;
		$this->assertStringNotContainsString( 'isDecorative', $stored );
		$this->assertStringNotContainsString( 'role="none"', $stored );
	}

	/**
	 * Classic content that shows the file twice: two places with their own text around them, changed apart.
	 *
	 * @return void
	 */
	public function test_the_same_image_twice_in_classic_content(): void {
		$id   = $this->image;
		$img  = '<img class="size-full wp-image-' . $id . '" src="x.jpg" alt="Same">';
		$post = self::factory()->post->create( [ 'post_content' => "<h2>Our kit</h2>\n<p>The birch kit.</p>\n{$img}\n<h2>Visit us</h2>\n<p>Find the shop <a href=\"https://example.test/map\">{$img}</a></p>\n<p>Bye.</p>" ] );

		$places = MediaUsage::of( $id )['placements'];
		$this->assertSame( [ 1, 2 ], array_column( $places, 'occurrence' ) );
		$this->assertSame( [ 'Our kit', 'Visit us' ], array_column( $places, 'heading' ) );
		$this->assertStringEndsWith( 'The birch kit.', $places[0]['before'] );
		$this->assertSame( 'Bye.', $places[1]['after'] );
		$this->assertSame( 'https://example.test/map', $places[1]['link'] );

		$this->update(
			$post,
			[
				[
					'path'       => [ 0 ],
					'occurrence' => 2,
					'alt'        => 'Map to the shop',
				],
				[
					'path'       => [ 0 ],
					'decorative' => true,
				],
			]
		);

		$places = MediaUsage::of( $id )['placements'];
		$this->assertSame( [ '', 'Map to the shop' ], array_column( $places, 'alt' ) );
		$this->assertSame( [ true, false ], array_column( $places, 'decorative' ) );
	}

	/**
	 * An image deep in a plugin's container: the container's own markup between its children stays.
	 *
	 * @return void
	 */
	public function test_an_image_deep_in_a_plugin_container_leaves_the_container_alone(): void {
		$content = '<!-- wp:acme/tabs --><div class="tabs"><h3>Tab one</h3>'
			. '<!-- wp:group --><div class="wp-block-group">' . $this->image_block( 'old' ) . '</div><!-- /wp:group -->'
			. '<hr class="sep"/><h3>Tab two</h3>'
			. "<!-- wp:paragraph -->\n<p>Second tab</p>\n<!-- /wp:paragraph -->"
			. '</div><!-- /wp:acme/tabs -->';
		$post    = self::factory()->post->create( [ 'post_content' => $content ] );

		$result = $this->update(
			$post,
			[
				[
					'path' => [ 0, 0, 0 ],
					'alt'  => 'New',
				],
			]
		);

		$this->assertTrue( $result['updated'] );
		$this->assertSame( str_replace( 'alt="old"', 'alt="New"', $content ), get_post( $post )->post_content );
	}

	/**
	 * An image in a column changes alone, and sending the alt text it already has saves nothing.
	 *
	 * @return void
	 */
	public function test_an_image_in_columns(): void {
		$column  = static fn( string $inner ): string => "<!-- wp:column -->\n<div class=\"wp-block-column\">{$inner}</div>\n<!-- /wp:column -->";
		$content = "<!-- wp:columns -->\n<div class=\"wp-block-columns\">"
			. $column( $this->image_block( 'old' ) ) . "\n\n"
			. $column( "<!-- wp:paragraph -->\n<p>Next to it</p>\n<!-- /wp:paragraph -->" )
			. "</div>\n<!-- /wp:columns -->";
		$post    = self::factory()->post->create( [ 'post_content' => $content ] );
		$image   = [
			[
				'path' => [ 0, 0, 0 ],
				'alt'  => 'New',
			],
		];

		$this->assertTrue( $this->update( $post, $image )['updated'] );
		$changed = str_replace( 'alt="old"', 'alt="New"', $content );
		$this->assertSame( $changed, get_post( $post )->post_content );

		$revisions = count( wp_get_post_revisions( $post ) );
		$again     = $this->update( $post, $image );
		$this->assertFalse( $again['updated'] );
		$this->assertSame( $changed, get_post( $post )->post_content );
		$this->assertCount( $revisions, wp_get_post_revisions( $post ), 'Nothing was saved.' );
	}

	/**
	 * Sending what a place already has saves nothing, even where a rewrite would change the markup.
	 *
	 * @return void
	 */
	public function test_sending_what_a_place_has_saves_nothing(): void {
		$id    = $this->image;
		$cases = [
			// Rewriting the comment would move "alt" to the end.
			'cover'      => [
				"<!-- wp:cover {\"url\":\"x.jpg\",\"id\":{$id},\"alt\":\"old\",\"dimRatio\":50} -->\n<div class=\"wp-block-cover\"><img class=\"wp-block-cover__image-background wp-image-{$id}\" alt=\"old\" src=\"x.jpg\" data-object-fit=\"cover\"/><span aria-hidden=\"true\" class=\"wp-block-cover__background has-background-dim\"></span><div class=\"wp-block-cover__inner-container\"><!-- wp:paragraph -->\n<p>Over the image</p>\n<!-- /wp:paragraph --></div></div>\n<!-- /wp:cover -->",
				[ 'alt' => 'old' ],
			],
			// Rewriting the comment would move "isDecorative" to the end.
			'decorative' => [
				"<!-- wp:image {\"id\":{$id},\"isDecorative\":true,\"sizeSlug\":\"large\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"x.jpg\" alt=\"\" class=\"wp-image-{$id}\" role=\"none\"/></figure>\n<!-- /wp:image -->",
				[ 'decorative' => true ],
			],
			// Rewriting the attribute would store &apos;.
			'apostrophe' => [
				$this->image_block( "The band's van" ),
				[ 'alt' => "The band's van" ],
			],
		];

		foreach ( $cases as $label => [ $content, $image ] ) {
			$post      = self::factory()->post->create( [ 'post_content' => $content ] );
			$stored    = get_post( $post )->post_content;
			$revisions = count( wp_get_post_revisions( $post ) );

			$result = $this->update( $post, [ [ 'path' => [ 0 ] ] + $image ] );

			$this->assertNotInstanceOf( WP_Error::class, $result, $label );
			$this->assertFalse( $result['updated'], $label );
			$this->assertSame( $stored, get_post( $post )->post_content, $label );
			$this->assertCount( $revisions, wp_get_post_revisions( $post ), $label );
		}
	}

	/**
	 * An Image block found by its class alone gets no role: its isDecorative flag, which the role follows, is not kept.
	 *
	 * @return void
	 */
	public function test_an_image_block_without_its_id(): void {
		$id   = $this->image;
		$img  = static fn( string $attributes, string $alt ): string => "<!-- wp:image {$attributes}-->\n<figure class=\"wp-block-image\"><img src=\"x.jpg\" {$alt} class=\"wp-image-{$id}\"/></figure>\n<!-- /wp:image -->";
		$post = self::factory()->post->create( [ 'post_content' => $img( '', 'alt="old"' ) . "\n\n" . $img( '{"isDecorative":true} ', 'alt="" role="none"' ) ] );

		$this->update(
			$post,
			[
				[
					'path'       => [ 0 ],
					'decorative' => true,
				],
				[
					'path' => [ 1 ],
					'alt'  => 'New',
				],
			]
		);

		$stored = get_post( $post )->post_content;
		$this->assertStringStartsWith( $img( '', 'alt=""' ), $stored, 'Decorative by its empty alt alone, as in Cover and Media & Text.' );
		$this->assertStringContainsString( 'alt="New"', $stored );
		$this->assertStringNotContainsString( 'role=', $stored );
		$this->assertStringNotContainsString( 'isDecorative', $stored, 'The flag goes with the role.' );
	}

	/**
	 * What would leave a visitor worse off is refused, and nothing of the call is saved.
	 *
	 * @return void
	 */
	public function test_refusals_save_nothing(): void {
		$content = $this->image_block( 'One' ) . $this->image_block( 'Two', 'https://example.test/' );
		$post    = self::factory()->post->create( [ 'post_content' => $content ] );
		$good    = [
			'path' => [ 0 ],
			'alt'  => 'New',
		];

		$cases = [
			'invalid_decorative' => [
				'path'       => [ 1 ],
				'decorative' => true,
			],
			'invalid_path'       => [
				'path' => [ 7 ],
				'alt'  => 'x',
			],
			'invalid_alt'        => [
				'path'       => [ 0 ],
				'alt'        => 'x',
				'decorative' => true,
			],
		];
		foreach ( $cases as $code => $bad ) {
			$result = $this->update( $post, [ $good, $bad ] );
			$this->assertInstanceOf( WP_Error::class, $result, $code );
			$this->assertSame( $code, $result->get_error_code() );
			$this->assertStringContainsString( 'images[1]', $result->get_error_message() );
		}
		$this->assertSame( 'invalid_alt', $this->update( $post, [ [ 'path' => [ 0 ] ] ] )->get_error_code() );

		$other = ( new UpdateImageAlt() )->execute(
			[
				'post_id' => $post,
				'images'  => [ $good + [ 'media_id' => $this->image + 1000 ] ],
			]
		);
		$this->assertSame( 'invalid_path', $other->get_error_code(), 'Another image is shown there.' );
		$this->assertSame( $content, get_post( $post )->post_content );
	}

	/**
	 * A link that has text of its own may hold a decorative image.
	 *
	 * @return void
	 */
	public function test_a_named_link_may_hold_a_decorative_image(): void {
		$post = self::factory()->post->create( [ 'post_content' => '<p><a href="/shop"><img class="wp-image-' . $this->image . '" src="x.jpg" alt="Bag"> To the shop</a></p>' ] );

		$result = $this->update(
			$post,
			[
				[
					'path'       => [ 0 ],
					'decorative' => true,
				],
			]
		);

		$this->assertTrue( $result['images'][0]['decorative'] );
	}

	/**
	 * A plugin block's image is refused: its own copy of the alt text would no longer match.
	 *
	 * @return void
	 */
	public function test_a_plugin_block_is_refused(): void {
		$post = self::factory()->post->create( [ 'post_content' => '<!-- wp:acme/card {"alt":"Old"} --><div><img class="wp-image-' . $this->image . '" src="x.jpg" alt="Old"/></div><!-- /wp:acme/card -->' ] );

		$result = $this->update(
			$post,
			[
				[
					'path' => [ 0 ],
					'alt'  => 'New',
				],
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'acme/card', $result->get_error_message() );
	}

	/**
	 * A synced pattern's image gets alt text of its own in one instance; the pattern and the text around stay.
	 *
	 * @return void
	 */
	public function test_an_override_in_a_synced_pattern(): void {
		$pattern = $this->pattern();
		$stored  = get_post( $pattern )->post_content;
		$post    = self::factory()->post->create(
			[
				'post_content' => "<!-- wp:paragraph -->\n<p>Meet the team.</p>\n<!-- /wp:paragraph -->\n\n"
					. '<!-- wp:block {"ref":' . $pattern . ',"content":{"Team photo":{"alt":"Old here","caption":"Kept"}}} /-->',
			]
		);
		$image   = [
			'path'     => [ 1 ],
			'override' => 'Team photo',
			'alt'      => 'The team at the stand',
		];

		$result = $this->update( $post, [ $image ] );

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertTrue( $result['updated'] );
		$this->assertSame( 'Old here', $result['images'][0]['previous_alt'] );
		$this->assertSame(
			[
				'alt'     => 'The team at the stand',
				'caption' => 'Kept',
			],
			$this->overrides( $post )['Team photo']
		);
		$this->assertStringStartsWith( "<!-- wp:paragraph -->\n<p>Meet the team.</p>\n<!-- /wp:paragraph -->", get_post( $post )->post_content );
		$this->assertSame( $stored, get_post( $pattern )->post_content, 'The pattern itself is not changed.' );

		$this->assertFalse( $this->update( $post, [ $image ] )['updated'], 'Sending what it has saves nothing.' );

		// An empty alt overrides too: WordPress falls back to the pattern only for a missing one.
		$this->update(
			$post,
			[
				[
					'path'       => [ 1 ],
					'override'   => 'Team photo',
					'decorative' => true,
				],
			]
		);
		$this->assertSame( '', $this->overrides( $post )['Team photo']['alt'] );
		$place = array_column( MediaUsage::of( $this->image )['placements'], null, 'post_id' )[ $post ];
		$this->assertSame( '', $place['alt'] );
		$this->assertTrue( $place['decorative'] );
	}

	/**
	 * An older override, which the front end does not show, is saved for that name alone in the shape WordPress renders.
	 *
	 * Other names keep showing nothing, and stay out of `overrides`, which the
	 * editor would copy over `content`. Dormant values that had to go are named
	 * in the notice.
	 *
	 * @return void
	 */
	public function test_an_older_override_is_migrated(): void {
		$pattern = $this->pattern();
		$cases   = [
			'values'                => [ '"content":{"Team photo":{"values":{"alt":"Old","id":99999}},"Logo":{"values":{"alt":"Dormant"}}}', [ 'values' => [ 'alt' => 'Dormant' ] ], 'Pattern alt', '"Team photo" at path [0]: id.' ],
			'overrides'             => [ '"overrides":{"Team photo":{"alt":"Old"},"Logo":{"alt":"Dormant"}}', [ 'values' => [ 'alt' => 'Dormant' ] ], 'Pattern alt', null ],
			'content and overrides' => [ '"content":{"Team photo":{"alt":"Live"},"Logo":{"alt":"Live logo"}},"overrides":{"Team photo":{"alt":"Old","caption":"Old"},"Logo":{"alt":"Dormant"}}', [ 'alt' => 'Live logo' ], 'Live', '"Team photo" at path [0]: caption; "Logo" at path [0]: alt.' ],
		];

		foreach ( $cases as $label => [ $attributes, $logo, $previous, $dropped ] ) {
			$post   = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $pattern . ',' . $attributes . '} /-->' ] );
			$result = $this->update(
				$post,
				[
					[
						'path'     => [ 0 ],
						'override' => 'Team photo',
						'alt'      => 'New',
					],
				]
			);

			$this->assertSame( $previous, $result['images'][0]['previous_alt'], $label . ': what the front end showed.' );
			$attrs = parse_blocks( get_post( $post )->post_content )[0]['attrs'];
			$this->assertSame(
				[
					'Team photo' => [ 'alt' => 'New' ],
					'Logo'       => $logo,
				],
				$attrs['content'],
				$label
			);
			$this->assertArrayNotHasKey( 'overrides', $attrs, $label );
			$this->assertStringContainsString( 'alt="New"', do_blocks( get_post( $post )->post_content ), $label );
			if ( $dropped === null ) {
				$this->assertArrayNotHasKey( 'notice', $result, $label . ': only the replaced alt went.' );
			} else {
				$this->assertStringEndsWith( $dropped, $result['notice'], $label );
			}
		}
	}

	/**
	 * Images that share a name take one override: the result says how many, a decorative alt is refused when one of them is all there is in a link, and so are two texts for it in one call.
	 *
	 * @return void
	 */
	public function test_an_override_for_images_that_share_a_name(): void {
		$image   = fn( string $html ): string => '<!-- wp:image {"id":' . $this->image . ',"metadata":{"name":"Team photo","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><figure class="wp-block-image">' . $html . '</figure><!-- /wp:image -->';
		$img     = '<img src="p.jpg" alt="Pattern alt" class="wp-image-' . $this->image . '"/>';
		$pattern = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => $image( $img ) . $image( '<a href="https://example.test/team">' . $img . '</a>' ),
			]
		);
		$post    = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $pattern . ',"content":{"Team photo":{"alt":"Old"}}} /-->' ] );
		$stored  = get_post( $post )->post_content;

		$refused = $this->update(
			$post,
			[
				[
					'path'       => [ 0 ],
					'override'   => 'Team photo',
					'decorative' => true,
				],
			]
		);
		$this->assertSame( 'invalid_decorative', $refused->get_error_code() );
		$this->assertStringContainsString( 'https://example.test/team', $refused->get_error_message() );
		$this->assertSame( $stored, get_post( $post )->post_content );

		$result = $this->update(
			$post,
			[
				[
					'path'     => [ 0 ],
					'override' => 'Team photo',
					'alt'      => 'Our team page',
				],
			]
		);
		$this->assertSame( 2, $result['images'][0]['alt_applies_to'] );
		$this->assertSame( 2, substr_count( do_blocks( get_post( $post )->post_content ), 'alt="Our team page"' ) );

		$stored = get_post( $post )->post_content;
		$twice  = [
			'path'     => [ 0 ],
			'override' => 'Team photo',
			'alt'      => 'Our team page',
		];
		$this->assertFalse( $this->update( $post, [ $twice, $twice ] )['updated'], 'The same text twice is fine.' );

		$refused = $this->update( $post, [ $twice, [ 'alt' => 'The team at work' ] + $twice ] );
		$this->assertSame( 'invalid_alt', $refused->get_error_code() );
		$this->assertSame( 1, $refused->get_error_data()['image_index'] );
		$this->assertStringContainsString( 'every image with that name', $refused->get_error_message() );
		$this->assertSame( $stored, get_post( $post )->post_content );
	}

	/**
	 * A pattern image that takes no alt override is refused, and nothing is saved.
	 *
	 * @return void
	 */
	public function test_an_override_without_an_alt_binding_is_refused(): void {
		$other   = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		$pattern = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:image {"id":' . $other . ',"metadata":{"name":"Logo","bindings":{"id":{"source":"core/pattern-overrides"},"url":{"source":"core/pattern-overrides"}}}} --><figure class="wp-block-image"><img src="p.jpg" alt="Pattern alt" class="wp-image-' . $other . '"/></figure><!-- /wp:image -->',
			]
		);
		$post    = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $pattern . ',"content":{"Logo":{"id":' . $this->image . ',"url":"x.jpg"}}} /-->' ] );
		$stored  = get_post( $post )->post_content;

		$result = $this->update(
			$post,
			[
				[
					'path'     => [ 0 ],
					'override' => 'Logo',
					'alt'      => 'Our logo',
				],
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'no alt text of its own', $result->get_error_message() );
		$this->assertSame( $stored, get_post( $post )->post_content );
	}

	/**
	 * An instance that shows the pattern's image as it is, or the wrong address for one, is refused with a reason.
	 *
	 * @return void
	 */
	public function test_an_override_that_does_not_fit_is_refused(): void {
		$pattern = $this->pattern();
		$post    = self::factory()->post->create(
			[
				'post_content' => '<!-- wp:block {"ref":' . $pattern . '} /-->'
					. '<!-- wp:block {"ref":' . $pattern . ',"content":{"Team photo":{"alt":"Here"}}} /-->'
					. $this->image_block( 'Plain' ),
			]
		);
		$stored  = get_post( $post )->post_content;

		$cases = [
			'not overridden'    => [
				'path'     => [ 0 ],
				'override' => 'Team photo',
			],
			'no override'       => [ 'path' => [ 1 ] ],
			'another name'      => [
				'path'     => [ 1 ],
				'override' => 'Logo',
			],
			'not a pattern'     => [
				'path'     => [ 2 ],
				'override' => 'Team photo',
			],
			'second occurrence' => [
				'path'       => [ 1 ],
				'override'   => 'Team photo',
				'occurrence' => 2,
			],
		];
		foreach ( $cases as $label => $image ) {
			$result = $this->update( $post, [ $image + [ 'alt' => 'New' ] ] );
			$this->assertInstanceOf( WP_Error::class, $result, $label );
			$this->assertSame( 'invalid_path', $result->get_error_code(), $label );
		}
		$this->assertStringContainsString( '"override"', $this->update( $post, [ $cases['no override'] + [ 'alt' => 'New' ] ] )->get_error_message() );
		$this->assertSame( $stored, get_post( $post )->post_content );
	}

	/**
	 * A pattern image marked decorative stays hidden whatever an instance says, so alt text there is refused.
	 *
	 * @return void
	 */
	public function test_an_override_of_a_hidden_pattern_image_is_refused(): void {
		$pattern = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:image {"id":' . $this->image . ',"isDecorative":true,"metadata":{"name":"Team photo","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><figure class="wp-block-image"><img src="p.jpg" alt="" class="wp-image-' . $this->image . '" role="none"/></figure><!-- /wp:image -->',
			]
		);
		$post    = self::factory()->post->create( [ 'post_content' => '<!-- wp:block {"ref":' . $pattern . ',"content":{"Team photo":{"alt":"x"}}} /-->' ] );

		$result = $this->update(
			$post,
			[
				[
					'path'     => [ 0 ],
					'override' => 'Team photo',
					'alt'      => 'The team',
				],
			]
		);

		$this->assertSame( 'invalid_alt', $result->get_error_code() );
		$this->assertStringContainsString( (string) $pattern, $result->get_error_message() );
	}

	/**
	 * Someone else's post looks the same as no post.
	 *
	 * @return void
	 */
	public function test_a_post_the_user_may_not_edit(): void {
		$post = self::factory()->post->create(
			[
				'post_author'  => self::factory()->user->create( [ 'role' => 'editor' ] ),
				'post_content' => $this->image_block( 'One' ),
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );

		$image = [
			[
				'path' => [ 0 ],
				'alt'  => 'Mine',
			],
		];
		$this->assertSame( 'post_not_found', $this->update( $post, $image )->get_error_code() );
		$this->assertSame( 'post_not_found', $this->update( 999999, $image )->get_error_code() );
	}

	/**
	 * Without `unfiltered_html`, the alt text lands, and only HTML that was really removed is reported.
	 *
	 * WordPress rewrites the tags either way, for example with their attributes sorted.
	 *
	 * @return void
	 */
	public function test_only_removed_html_is_reported_without_unfiltered_html(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$image  = [
			[
				'path' => [ 0 ],
				'alt'  => 'New & "quoted"',
			],
		];
		$plain  = $this->image_block( 'Old', 'https://example.test/?a=1&amp;b=2' );
		$posts  = [];
		foreach ( [ $plain, $plain . "\n\n<!-- wp:html -->\n<iframe src=\"https://example.test\"></iframe>\n<!-- /wp:html -->" ] as $content ) {
			$posts[] = self::factory()->post->create(
				[
					'post_author'  => $author,
					'post_content' => $content,
				]
			);
		}
		$this->assertStringContainsString( '<iframe', get_post( $posts[1] )->post_content );

		wp_set_current_user( $author );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );

		$kept = $this->update( $posts[0], $image );
		$this->assertTrue( $kept['updated'] );
		$this->assertArrayNotHasKey( 'notice', $kept );
		$this->assertStringContainsString( 'alt="New &amp; &quot;quoted&quot;"', get_post( $posts[0] )->post_content );

		$removed = $this->update( $posts[1], $image );
		$this->assertStringContainsString( 'WordPress changed the content while saving it', $removed['notice'] );
		$this->assertStringNotContainsString( '<iframe', get_post( $posts[1] )->post_content );
	}

	/**
	 * The block abilities refuse a decorative flag on an image whose alt text is still read out.
	 *
	 * @return void
	 */
	public function test_a_decorative_flag_needs_an_empty_alt(): void {
		$spec = static fn( string $img ): array => [
			[
				'name'       => 'core/image',
				'attributes' => [ 'isDecorative' => true ],
				'html'       => '<figure class="wp-block-image">' . $img . '</figure>',
			],
		];

		$refused = ( new BlockSerializer() )->serialize_with_issues( $spec( '<img src="x.jpg" alt="Old"/>' ) );
		$this->assertStringContainsString( 'albert/update-image-alt', $refused['issues'][0]['message'] );

		$this->assertSame( [], ( new BlockSerializer() )->serialize_with_issues( $spec( '<img src="x.jpg" alt="" role="none"/>' ) )['issues'] );
		$this->assertSame( [], ( new BlockSerializer() )->serialize_with_issues( $spec( '<img src="x.jpg" alt role="none"/>' ) )['issues'], 'A valueless alt is empty.' );
	}

	/**
	 * The guide comes in full with the ability, so no assistant has to fetch it first.
	 *
	 * @return void
	 */
	public function test_the_guide_comes_along_in_full(): void {
		// Writing is off by default, and a skill about abilities that are all off is not offered.
		update_option( AbilitiesState::SAVED_OPTION, true );

		$text = AbilitySkills::render( 'albert/update-image-alt' );

		$this->assertStringContainsString( '## Skill: media-alt-text', $text );
		$this->assertStringContainsString( 'say where it leads', $text );
	}

	/**
	 * Run the ability for the test file.
	 *
	 * @param int                              $post   The post.
	 * @param array<int, array<string, mixed>> $images Places, without the media id.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function update( int $post, array $images ): array|WP_Error {
		return ( new UpdateImageAlt() )->execute(
			[
				'post_id' => $post,
				'images'  => array_map( fn( array $image ): array => $image + [ 'media_id' => $this->image ], $images ),
			]
		);
	}

	/**
	 * A published synced pattern whose Image block, named "Team photo", takes overrides.
	 *
	 * @return int The wp_block post.
	 */
	private function pattern(): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:image {"id":' . $this->image . ',"metadata":{"name":"Team photo","bindings":{"__default":{"source":"core/pattern-overrides"}}}} -->'
					. "\n<figure class=\"wp-block-image\"><img src=\"p.jpg\" alt=\"Pattern alt\" class=\"wp-image-{$this->image}\"/></figure>\n<!-- /wp:image -->",
			]
		);
	}

	/**
	 * The overrides of the first synced pattern instance in a post, as stored.
	 *
	 * @param int $post The post.
	 *
	 * @return array<string, mixed>
	 */
	private function overrides( int $post ): array {
		foreach ( parse_blocks( get_post( $post )->post_content ) as $block ) {
			if ( $block['blockName'] === 'core/block' ) {
				return $block['attrs']['content'];
			}
		}

		return [];
	}

	/**
	 * An image block as the editor stores it.
	 *
	 * @param string $alt  Its alt text.
	 * @param string $link Address it links to, if any.
	 *
	 * @return string
	 */
	private function image_block( string $alt, string $link = '' ): string {
		$img = '<img src="x.jpg" alt="' . $alt . '" class="wp-image-' . $this->image . '"/>';
		$img = $link === '' ? $img : '<a href="' . $link . '">' . $img . '</a>';

		return '<!-- wp:image {"id":' . $this->image . "} -->\n<figure class=\"wp-block-image\">{$img}</figure>\n<!-- /wp:image -->";
	}
}
