<?php
/**
 * Integration tests for albert/view-image.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WordPress\Media\ViewImage;
use Albert\Core\AbilitiesRegistry;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * The picture itself, scaled down, in the shape the MCP adapter turns into an image block.
 *
 * @covers \Albert\Abilities\WordPress\Media\ViewImage
 */
class ViewImageTest extends TestCase {

	/**
	 * Files made for a test, removed afterwards.
	 *
	 * @var array<int, string>
	 */
	private array $files = [];

	/**
	 * Log in as an editor.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
	}

	/**
	 * Remove the files.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		array_map( 'wp_delete_file', $this->files );
		parent::tear_down();
	}

	/**
	 * A large photo comes back as JPEG bytes, at most 1024 pixels on its longest side.
	 *
	 * @return void
	 */
	public function test_a_large_photo_is_scaled_down(): void {
		$result = ( new ViewImage() )->execute( [ 'id' => $this->upload( 'jpeg', 1600, 1000 ) ] );

		$this->assertIsArray( $result );
		$this->assertSame( 'image', $result['type'] );
		$this->assertSame( 'image/jpeg', $result['mimeType'] );

		$size = getimagesizefromstring( $result['results'] );
		$this->assertIsArray( $size );
		$this->assertSame( [ 1024, 640 ], [ $size[0], $size[1] ] );
		$this->assertSame( 'image/jpeg', $size['mime'] );
	}

	/**
	 * A small PNG keeps its format and its size.
	 *
	 * @return void
	 */
	public function test_a_small_png_stays_a_png(): void {
		$result = ( new ViewImage() )->execute( [ 'id' => $this->upload( 'png', 300, 200 ) ] );

		$this->assertIsArray( $result );
		$this->assertSame( 'image/png', $result['mimeType'] );

		$size = getimagesizefromstring( $result['results'] );
		$this->assertIsArray( $size );
		$this->assertSame( [ 300, 200 ], [ $size[0], $size[1] ] );
	}

	/**
	 * A file that is not an image is refused with what to do instead.
	 *
	 * @return void
	 */
	public function test_a_document_is_refused(): void {
		$id = self::factory()->attachment->create( [ 'post_mime_type' => 'application/pdf' ] );

		$result = ( new ViewImage() )->execute( [ 'id' => $id ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_an_image', $result->get_error_code() );
		$this->assertStringContainsString( 'Ask the person what it shows', $result->get_error_message() );
	}

	/**
	 * A post or a missing id is not found.
	 *
	 * @return void
	 */
	public function test_anything_but_media_is_not_found(): void {
		foreach ( [ self::factory()->post->create(), 999999 ] as $id ) {
			$result = ( new ViewImage() )->execute( [ 'id' => $id ] );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'media_not_found', $result->get_error_code() );
		}
	}

	/**
	 * Only users who may upload files may look.
	 *
	 * @return void
	 */
	public function test_it_needs_upload_files(): void {
		$this->assertTrue( ( new ViewImage() )->check_permission() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertInstanceOf( WP_Error::class, ( new ViewImage() )->check_permission() );
	}

	/**
	 * Logs see the call, never the picture.
	 *
	 * @return void
	 */
	public function test_observers_do_not_get_the_bytes(): void {
		$seen = null;
		add_action(
			'albert/abilities/after_execute',
			static function ( $ability, $args, $result ) use ( &$seen ): void {
				$seen = $result;
			},
			10,
			3
		);

		$result = ( new ViewImage() )->guarded_execute( [ 'id' => $this->upload( 'jpeg', 200, 100 ) ] );

		$this->assertIsArray( $result );
		$this->assertNotSame( '[redacted]', $result['results'] );
		$this->assertIsArray( $seen );
		$this->assertSame( '[redacted]', $seen['results'] );
	}

	/**
	 * Read-only, yet off on a fresh install: privacy mode cannot mask a picture.
	 *
	 * @return void
	 */
	public function test_it_starts_off(): void {
		$disabled = AbilitiesRegistry::get_default_disabled_abilities();

		$this->assertContains( 'albert/view-image', $disabled );
		$this->assertNotContains( 'albert/view-media', $disabled );
	}

	/**
	 * Upload a plain image of the given format and size.
	 *
	 * @param string $format jpeg or png.
	 * @param int    $width  Width in pixels.
	 * @param int    $height Height in pixels.
	 *
	 * @return int The attachment id.
	 */
	private function upload( string $format, int $width, int $height ): int {
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 200, 30, 40 ) );

		$file = get_temp_dir() . 'albert-view-image-test-' . wp_generate_password( 6, false ) . ( $format === 'png' ? '.png' : '.jpg' );
		if ( $format === 'png' ) {
			imagepng( $image, $file );
		} else {
			imagejpeg( $image, $file );
		}
		$this->files[] = $file;

		$id            = self::factory()->attachment->create_upload_object( $file );
		$this->files[] = (string) get_attached_file( $id );

		return $id;
	}
}
