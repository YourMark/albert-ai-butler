<?php
/**
 * Integration tests for albert/view-image.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WordPress\Media\ViewImage;
use Albert\Core\AbilitiesRegistry;
use Albert\Core\Plugin;
use Albert\Tests\TestCase;
use WP_Error;

require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';

/**
 * An image editor whose resize always fails.
 */
class FailingResizeEditor extends \WP_Image_Editor_GD {

	/**
	 * Fail.
	 *
	 * @param int|null   $max_w Unused.
	 * @param int|null   $max_h Unused.
	 * @param bool|array $crop  Unused.
	 *
	 * @return WP_Error
	 */
	public function resize( $max_w, $max_h, $crop = false ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature of the parent.
		return new WP_Error( 'resize_failed', 'No.' );
	}
}

/**
 * The picture itself, at most 1024 pixels, in a format assistants read, in the
 * shape the MCP adapter turns into an image block.
 *
 * @covers \Albert\Abilities\WordPress\Media\ViewImage
 */
class ViewImageTest extends TestCase {

	/**
	 * Attachments made for a test, removed with their files afterwards.
	 *
	 * @var array<int, int>
	 */
	private array $attachments = [];

	/**
	 * Loose files made for a test.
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
	 * Remove the attachments and files.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->attachments as $id ) {
			wp_delete_attachment( $id, true );
		}
		array_map( 'wp_delete_file', $this->files );
		parent::tear_down();
	}

	/**
	 * A large photo is sent from the size WordPress already made, not from the original.
	 *
	 * @return void
	 */
	public function test_a_made_size_is_the_source(): void {
		$id    = $this->upload( 'jpeg', 1600, 1000 );
		$large = image_get_intermediate_size( $id, 'large' );
		$this->assertIsArray( $large );
		$this->write_jpeg( path_join( dirname( (string) get_attached_file( $id ) ), $large['file'] ), 1024, 640, [ 20, 40, 200 ] );

		$result = $this->view( $id );

		$this->assertSame( 'image', $result['type'] );
		$this->assertSame( 'image/jpeg', $result['mimeType'] );
		$this->assertSame( [ 1024, 640 ], $this->size( $result ) );
		$this->assertTrue( $this->is_blue( $result ), 'The made size, not the red original.' );
	}

	/**
	 * Camera data such as a location never leaves the site, from the original or from a made size.
	 *
	 * @dataProvider editors
	 *
	 * @param string $editor    The image editor WordPress would choose.
	 * @param string $extension The PHP extension it needs.
	 *
	 * @return void
	 */
	public function test_metadata_is_removed_from_what_is_sent( string $editor, string $extension ): void {
		if ( ! extension_loaded( $extension ) ) {
			$this->markTestSkipped( $extension . ' is not available.' );
		}

		$id   = $this->upload( 'jpeg', 1600, 1000 );
		$file = (string) get_attached_file( $id );
		$this->write_jpeg( $file, 1600, 1000, [ 200, 30, 40 ], true );
		$large = image_get_intermediate_size( $id, 'large' );
		$this->assertIsArray( $large );
		$this->write_jpeg( path_join( dirname( $file ), $large['file'] ), 1024, 640, [ 200, 30, 40 ], true );
		add_filter( 'wp_image_editors', static fn(): array => [ $editor ] );

		$from_size = $this->view( $id )['results'];
		$this->forget_sizes( $id );
		$from_original = $this->view( $id )['results'];

		foreach ( [ $from_size, $from_original ] as $bytes ) {
			$this->assertStringNotContainsString( "Exif\0\0", $bytes );
			$this->assertStringNotContainsString( 'secret-location', $bytes );
		}
	}

	/**
	 * The image editors that write what is sent.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function editors(): array {
		return [
			'GD'      => [ 'WP_Image_Editor_GD', 'gd' ],
			'Imagick' => [ 'WP_Image_Editor_Imagick', 'imagick' ],
		];
	}

	/**
	 * A cropped size shows part of the picture, so a smaller whole one is sent instead.
	 *
	 * @return void
	 */
	public function test_a_cropped_size_is_passed_over(): void {
		add_image_size( 'albert-test-card', 900, 500, true );
		$no_large = static fn( array $sizes ): array => array_diff_key( $sizes, [ 'large' => true ] );
		add_filter( 'intermediate_image_sizes_advanced', $no_large );

		try {
			$id = $this->upload( 'jpeg', 1600, 1600 );
		} finally {
			remove_image_size( 'albert-test-card' );
			remove_filter( 'intermediate_image_sizes_advanced', $no_large );
		}
		$this->assertIsArray( image_get_intermediate_size( $id, 'albert-test-card' ), 'The cropped size was made.' );

		$this->assertSame( [ 768, 768 ], $this->size( $this->view( $id ) ) );
	}

	/**
	 * An original that fits is sent whole, never a size made from it.
	 *
	 * @return void
	 */
	public function test_an_original_that_fits_is_sent_whole(): void {
		add_image_size( 'albert-test-card', 800, 600, true );

		try {
			$id = $this->upload( 'jpeg', 1000, 1000 );
		} finally {
			remove_image_size( 'albert-test-card' );
		}
		$this->assertIsArray( image_get_intermediate_size( $id, 'albert-test-card' ), 'The cropped size was made.' );

		$this->assertSame( [ 1000, 1000 ], $this->size( $this->view( $id ) ) );
	}

	/**
	 * A JPEG that cannot be opened is not blamed on its format.
	 *
	 * @return void
	 */
	public function test_a_corrupt_jpeg_is_not_called_a_format_problem(): void {
		$file          = get_temp_dir() . 'albert-view-image-test-' . wp_generate_password( 6, false ) . '.jpg';
		$this->files[] = $file;
		file_put_contents( $file, "\xFF\xD8\xFF\xE0" . str_repeat( 'broken', 64 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$id = self::factory()->attachment->create_object(
			[
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
			]
		);
		update_attached_file( $id, $file );

		$result = ( new ViewImage() )->execute( [ 'id' => $id ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'albert_image_not_prepared', $result->get_error_code() );
		$this->assertStringNotContainsString( 'only available as', $result->get_error_message() );
		$this->assertStringContainsString( 'Ask the person what it shows', $result->get_error_message() );
	}

	/**
	 * An author may not see an image attached to someone else's private or draft post.
	 *
	 * @return void
	 */
	public function test_an_image_on_a_post_the_user_may_not_read_is_not_found(): void {
		$owner  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$author = self::factory()->user->create( [ 'role' => 'author' ] );

		foreach ( [ 'private', 'draft' ] as $status ) {
			wp_set_current_user( $owner );
			$parent = self::factory()->post->create(
				[
					'post_author' => $owner,
					'post_status' => $status,
				]
			);
			$id     = $this->upload( 'jpeg', 200, 100 );
			wp_update_post(
				[
					'ID'          => $id,
					'post_parent' => $parent,
				]
			);
			wp_set_current_user( $author );
			$this->assertTrue( ( new ViewImage() )->check_permission(), 'An author may upload files.' );

			$result = ( new ViewImage() )->execute( [ 'id' => $id ] );

			$this->assertInstanceOf( WP_Error::class, $result, $status );
			$this->assertSame( 'albert_media_not_found', $result->get_error_code(), $status );
		}
	}

	/**
	 * A made size is looked for only beside the original, and only an image there counts.
	 *
	 * @return void
	 */
	public function test_the_metadata_cannot_point_elsewhere(): void {
		$id     = $this->upload( 'jpeg', 1600, 1000 );
		$folder = dirname( (string) get_attached_file( $id ) );
		$decoy  = 'albert-view-image-decoy-' . wp_generate_password( 6, false ) . '.jpg';
		$this->write_jpeg( dirname( $folder, 2 ) . '/' . $decoy, 1024, 640, [ 20, 40, 200 ] );
		$text          = path_join( $folder, 'albert-view-image-text-' . wp_generate_password( 6, false ) . '.jpg' );
		$this->files[] = $text;
		file_put_contents( $text, 'not an image' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$metadata          = wp_get_attachment_metadata( $id );
		$metadata['sizes'] = [];
		foreach ( [ '../../' . $decoy, dirname( $folder, 2 ) . '/' . $decoy, '../../wp-config.php', '/etc/passwd', wp_basename( $text ) ] as $index => $path ) {
			$metadata['sizes'][ 'size-' . $index ] = [
				'file'      => $path,
				'width'     => 1024,
				'height'    => 640,
				'mime-type' => 'image/jpeg',
			];
		}
		wp_update_attachment_metadata( $id, $metadata );

		$result = $this->view( $id );

		$this->assertSame( [ 1024, 640 ], $this->size( $result ) );
		$this->assertFalse( $this->is_blue( $result ), 'Converted from the original, not the decoy.' );
	}

	/**
	 * Without made sizes the original is converted and scaled down.
	 *
	 * @return void
	 */
	public function test_the_original_is_scaled_down_when_no_size_fits(): void {
		$id = $this->upload( 'jpeg', 1600, 1000 );
		$this->forget_sizes( $id );

		$result = $this->view( $id );

		$this->assertSame( 'image/jpeg', $result['mimeType'] );
		$this->assertSame( [ 1024, 640 ], $this->size( $result ) );
	}

	/**
	 * A small PNG has no size worth sending, so it is converted and stays a PNG.
	 *
	 * @return void
	 */
	public function test_a_small_png_stays_a_png(): void {
		$result = $this->view( $this->upload( 'png', 300, 200 ) );

		$this->assertSame( 'image/png', $result['mimeType'] );
		$this->assertSame( [ 300, 200 ], $this->size( $result ) );
	}

	/**
	 * A site that turns saved images into AVIF does not turn this copy into one.
	 *
	 * @return void
	 */
	public function test_the_site_output_format_is_held_off(): void {
		$id = $this->upload( 'jpeg', 1600, 1000 );
		$this->forget_sizes( $id );

		$to_avif = static fn(): array => [ 'image/jpeg' => 'image/avif' ];
		add_filter( 'image_editor_output_format', $to_avif );

		$result = $this->view( $id );

		$this->assertSame( 'image/jpeg', $result['mimeType'] );
		$this->assertSame( 'image/jpeg', getimagesizefromstring( $result['results'] )['mime'] );
		$this->assertSame( 10, has_filter( 'image_editor_output_format', $to_avif ), 'The site\'s own filter stays.' );
	}

	/**
	 * A made size whose bytes are not in a format assistants read is passed over, whatever the metadata says.
	 *
	 * @return void
	 */
	public function test_a_made_size_in_another_format_is_passed_over(): void {
		$id     = $this->upload( 'jpeg', 1600, 1000 );
		$folder = dirname( (string) get_attached_file( $id ) );
		foreach ( wp_get_attachment_metadata( $id )['sizes'] as $size ) {
			file_put_contents( path_join( $folder, $size['file'] ), 'stored as AVIF' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$result = $this->view( $id );

		$this->assertSame( 'image/jpeg', $result['mimeType'] );
		$this->assertSame( [ 1024, 640 ], $this->size( $result ) );
	}

	/**
	 * An image kept only as AVIF, on a site that cannot convert it, is refused by name.
	 *
	 * @return void
	 */
	public function test_an_avif_the_site_cannot_convert_is_refused(): void {
		$file          = get_temp_dir() . 'albert-view-image-test-' . wp_generate_password( 6, false ) . '.avif';
		$this->files[] = $file;
		file_put_contents( $file, 'not decoded in this test' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$id = self::factory()->attachment->create_object(
			[
				'file'           => $file,
				'post_mime_type' => 'image/avif',
			]
		);
		update_attached_file( $id, $file );
		add_filter( 'wp_image_editors', '__return_empty_array' );

		$result = ( new ViewImage() )->execute( [ 'id' => $id ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'albert_image_format', $result->get_error_code() );
		$this->assertStringContainsString( 'only available as AVIF', $result->get_error_message() );
		$this->assertStringContainsString( 'Ask the person what it shows', $result->get_error_message() );
	}

	/**
	 * When scaling down fails, nothing full size is sent.
	 *
	 * @return void
	 */
	public function test_a_failed_resize_sends_nothing(): void {
		$id = $this->upload( 'jpeg', 1600, 1000 );
		$this->forget_sizes( $id );
		add_filter( 'wp_image_editors', static fn(): array => [ FailingResizeEditor::class ] );

		$result = ( new ViewImage() )->execute( [ 'id' => $id ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'albert_image_not_prepared', $result->get_error_code() );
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
		$this->assertSame( 'albert_not_an_image', $result->get_error_code() );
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
			$this->assertSame( 'albert_media_not_found', $result->get_error_code() );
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
	 * The description points assistants to the tool that can carry an image.
	 *
	 * @return void
	 */
	public function test_the_description_names_its_own_tool(): void {
		$this->assertStringContainsString( 'albert-view-image, not through execute-ability', ( new ViewImage() )->get_description() );
	}

	/**
	 * Read-only, yet off on a fresh install: privacy mode cannot mask a picture.
	 *
	 * @return void
	 */
	public function test_it_starts_off_on_a_fresh_install(): void {
		$disabled = AbilitiesRegistry::get_default_disabled_abilities();

		$this->assertContains( 'albert/view-image', $disabled );
		$this->assertNotContains( 'albert/view-media', $disabled );
	}

	/**
	 * A site that saved its toggles before this ability existed gets it switched off.
	 *
	 * @return void
	 */
	public function test_it_starts_off_on_an_existing_site(): void {
		$registered = array_map( static fn( $ability ): string => $ability->get_name(), array_values( wp_get_abilities() ) );

		update_option( 'albert_abilities_saved', true );
		update_option( 'albert_disabled_abilities', [] );
		update_option( 'albert_known_abilities', array_values( array_diff( $registered, [ 'albert/view-image' ] ) ) );

		Plugin::get_instance()->get_abilities_manager()->reconcile_new_abilities();

		$this->assertContains( 'albert/view-image', get_option( 'albert_disabled_abilities' ) );
	}

	/**
	 * Run the ability and expect an image.
	 *
	 * @param int $id The attachment.
	 *
	 * @return array<string, mixed>
	 */
	private function view( int $id ): array {
		$result = ( new ViewImage() )->execute( [ 'id' => $id ] );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * Width and height of the image in a result.
	 *
	 * @param array<string, mixed> $result The ability's result.
	 *
	 * @return array<int, int>
	 */
	private function size( array $result ): array {
		$size = getimagesizefromstring( $result['results'] );
		$this->assertIsArray( $size );

		return [ $size[0], $size[1] ];
	}

	/**
	 * Whether the middle of the image in a result is blue rather than red.
	 *
	 * @param array<string, mixed> $result The ability's result.
	 *
	 * @return bool
	 */
	private function is_blue( array $result ): bool {
		$image = imagecreatefromstring( $result['results'] );
		$this->assertNotFalse( $image );
		$rgb = imagecolorat( $image, (int) ( imagesx( $image ) / 2 ), (int) ( imagesy( $image ) / 2 ) );

		return ( $rgb & 0xFF ) > ( ( $rgb >> 16 ) & 0xFF );
	}

	/**
	 * Write a plain JPEG, optionally with an EXIF and an XMP block such as a camera adds.
	 *
	 * @param string         $file     Where.
	 * @param int            $width    Width in pixels.
	 * @param int            $height   Height in pixels.
	 * @param array<int,int> $rgb      Its colour.
	 * @param bool           $metadata Add EXIF and XMP.
	 *
	 * @return void
	 */
	private function write_jpeg( string $file, int $width, int $height, array $rgb, bool $metadata = false ): void {
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, (int) imagecolorallocate( $image, $rgb[0], $rgb[1], $rgb[2] ) );
		ob_start();
		imagejpeg( $image );
		$jpeg = (string) ob_get_clean();

		if ( $metadata ) {
			$segment = static fn( string $data ): string => "\xFF\xE1" . pack( 'n', strlen( $data ) + 2 ) . $data;
			$exif    = "Exif\0\0MM\0\x2A\0\0\0\x08\0\0\0\0\0\0";
			$xmp     = "http://ns.adobe.com/xap/1.0/\0" . '<x:xmpmeta xmlns:x="adobe:ns:meta/">secret-location 52.37 4.89</x:xmpmeta>';
			$jpeg    = substr( $jpeg, 0, 2 ) . $segment( $exif ) . $segment( $xmp ) . substr( $jpeg, 2 );
		}

		file_put_contents( $file, $jpeg ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->files[] = $file;
	}

	/**
	 * Drop the made sizes from an attachment's metadata.
	 *
	 * @param int $id The attachment.
	 *
	 * @return void
	 */
	private function forget_sizes( int $id ): void {
		$metadata          = wp_get_attachment_metadata( $id );
		$metadata['sizes'] = [];
		wp_update_attachment_metadata( $id, $metadata );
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

		$id                  = self::factory()->attachment->create_upload_object( $file );
		$this->attachments[] = $id;

		return $id;
	}
}
