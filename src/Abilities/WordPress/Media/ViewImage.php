<?php
/**
 * View Image Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Media
 * @since      1.7.0
 */

namespace Albert\Abilities\WordPress\Media;

defined( 'ABSPATH' ) || exit;

use Albert\Abstracts\BaseAbility;
use Albert\Core\Annotations;
use Albert\Media\StrippingImagickEditor;
use WP_Error;

/**
 * Returns an image itself, so an assistant can see what it shows.
 *
 * Offered as its own MCP tool, see {@see \Albert\MCP\DirectTools}.
 *
 * @since 1.7.0
 */
class ViewImage extends BaseAbility {
	/**
	 * Longest side of the image sent, in pixels: enough to describe it, cheap in tokens.
	 *
	 * @since 1.7.0
	 */
	private const MAX_SIDE = 1024;

	/**
	 * The formats assistants read: Claude and ChatGPT take no AVIF or HEIC.
	 *
	 * @since 1.7.0
	 */
	private const ACCEPTED = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ];

	/**
	 * A made size smaller than this is too small to describe well, so the original is converted instead.
	 *
	 * @since 1.7.0
	 */
	private const MIN_READY_SIDE = 600;

	/**
	 * Above this many bytes a PNG or WebP is sent as JPEG instead: a photo kept as PNG is large.
	 *
	 * @since 1.7.0
	 */
	private const MAX_BYTES = 1048576;

	/**
	 * Largest image, in pixels, that is opened to scale down.
	 *
	 * GD holds about 4 bytes a pixel, so 40 megapixels is some 160 MB: inside
	 * the 256 MB WordPress allows for image work, with room for the copy.
	 *
	 * @since 1.7.0
	 */
	private const MAX_PIXELS = 40000000;

	/**
	 * Constructor.
	 *
	 * @since 1.7.0
	 */
	public function __construct() {
		$this->id    = 'albert/view-image';
		$this->label = __( 'View Image', 'albert-ai-butler' );
		/* translators: albert-view-image and execute-ability are tool names: keep them as they are. */
		$this->description = __( 'See an image from the media library: returns the picture itself, at most 1024 pixels on its longest side, so you can describe what it shows. Call it as its own tool, albert-view-image, not through execute-ability. The picture goes to the assistant\'s provider as it is, people in it included: privacy mode cannot mask what is in it. Camera data such as a location is removed.', 'albert-ai-butler' );
		$this->category    = 'content';
		$this->group       = 'media';

		$this->input_schema = [
			'type'                 => 'object',
			'properties'           => [
				'id' => [
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'The media ID of the image.',
				],
			],
			'required'             => [ 'id' ],
			'additionalProperties' => false,
		];

		// The bytes are for the assistant only, never for activity logs.
		$this->sensitive_output_keys = [ 'results' ];

		$this->meta = [
			'mcp'         => [
				'public' => true,
			],
			'annotations' => Annotations::read(
				'If the result holds no picture you can see, say so and ask what the image shows; never describe it from its file name.'
			),
		];

		parent::__construct();
	}

	/**
	 * Return the image at most MAX_SIDE pixels on its longest side, re-encoded without metadata.
	 *
	 * A size WordPress already made is the source when it is large enough;
	 * otherwise the original is converted.
	 *
	 * @param array<string, mixed> $args Input parameters.
	 *
	 * @return array<string, mixed>|WP_Error `type`, `results` (the image bytes) and `mimeType`.
	 * @since 1.7.0
	 */
	public function execute( array $args ): array|WP_Error {
		$media_id = absint( $args['id'] ?? 0 );
		$media    = get_post( $media_id );

		if ( ! $media || $media->post_type !== 'attachment' || ! current_user_can( 'read_post', $media_id ) ) {
			return new WP_Error(
				'albert_media_not_found',
				/* translators: %d: Media ID */
				sprintf( __( 'Media with ID %d not found.', 'albert-ai-butler' ), $media_id )
			);
		}

		$file = get_attached_file( $media_id );
		if ( ! wp_attachment_is_image( $media_id ) || ! is_string( $file ) || ! is_readable( $file ) ) {
			return new WP_Error( 'albert_not_an_image', __( 'This media file is not an image this site can open, such as a photo or a PNG. Ask the person what it shows.', 'albert-ai-butler' ) );
		}

		$detected = wp_get_image_mime( $file );
		$original = [
			'path' => $file,
			'mime' => is_string( $detected ) ? $detected : $media->post_mime_type,
		];
		$ready    = $this->ready_size( $media_id, $file );
		$sources  = $ready !== null && $ready['side'] >= self::MIN_READY_SIDE ? [ $ready, $original ] : [ $original, $ready ];
		$error    = null;

		foreach ( array_filter( $sources ) as $source ) {
			$sent = $this->encode( $source['path'], $source['mime'] );
			if ( ! is_wp_error( $sent ) ) {
				return $sent;
			}
			// The original's error says what is wrong with the image itself.
			$error = $source === $original || $error === null ? $sent : $error;
		}

		return $error;
	}

	/**
	 * The largest size WordPress made that fits MAX_SIDE and shows the whole picture, in a format assistants accept.
	 *
	 * None when the original fits MAX_SIDE itself: a made size could only be
	 * smaller. A cropped size, such as a theme's card, is passed over. The
	 * metadata is not trusted for the path or the format: only a file in the
	 * original's folder counts, and its bytes decide its type.
	 *
	 * @param int    $media_id The attachment.
	 * @param string $file     Path of the original.
	 *
	 * @return array{path: string, mime: string, side: int}|null
	 * @since 1.7.0
	 */
	private function ready_size( int $media_id, string $file ): ?array {
		$metadata = wp_get_attachment_metadata( $media_id );
		$sizes    = is_array( $metadata ) && is_array( $metadata['sizes'] ?? null ) ? $metadata['sizes'] : [];
		$width    = is_array( $metadata ) ? (int) ( $metadata['width'] ?? 0 ) : 0;
		$height   = is_array( $metadata ) ? (int) ( $metadata['height'] ?? 0 ) : 0;
		$best     = null;

		// Without the original's dimensions a crop cannot be told from a whole picture.
		if ( $width < 1 || $height < 1 || max( $width, $height ) <= self::MAX_SIDE ) {
			return null;
		}

		foreach ( $sizes as $size ) {
			$size_width  = (int) ( $size['width'] ?? 0 );
			$size_height = (int) ( $size['height'] ?? 0 );
			$side        = max( $size_width, $size_height );
			$name        = wp_basename( (string) ( $size['file'] ?? '' ) );
			$path        = path_join( dirname( $file ), $name );

			if ( $name === '' || $size_width < 1 || $size_height < 1 || $side > self::MAX_SIDE || ( $best !== null && $side <= $best['side'] ) ) {
				continue;
			}

			if ( ! wp_image_matches_ratio( $width, $height, $size_width, $size_height ) || ! is_file( $path ) ) {
				continue;
			}

			$mime = wp_get_image_mime( $path );
			if ( ! in_array( $mime, self::ACCEPTED, true ) ) {
				continue;
			}

			$best = [
				'path' => $path,
				'mime' => (string) $mime,
				'side' => $side,
			];
		}

		return $best;
	}

	/**
	 * Re-encode an image in an accepted format, upright, scaled to fit MAX_SIDE, without metadata.
	 *
	 * Only GD and {@see StrippingImagickEditor} are offered: GD writes no
	 * metadata, and Imagick keeps EXIF, IPTC and XMP unless stripped. The
	 * site's output-format filter is held off: it may turn the copy into AVIF,
	 * which assistants cannot read.
	 *
	 * @param string $file The image.
	 * @param string $mime Its MIME type.
	 *
	 * @return array<string, mixed>|WP_Error
	 * @since 1.7.0
	 */
	private function encode( string $file, string $mime ): array|WP_Error {
		// Read from the header, before an editor decodes every pixel into memory.
		$dimensions = wp_getimagesize( $file );
		if ( is_array( $dimensions ) && (int) $dimensions[0] * (int) $dimensions[1] > self::MAX_PIXELS ) {
			return new WP_Error( 'albert_image_too_large', __( 'This image is too large to prepare here. Ask the person what it shows.', 'albert-ai-butler' ) );
		}

		$stripping = static function ( $editors ): array {
			$offered = [];
			foreach ( (array) $editors as $editor ) {
				if ( $editor === 'WP_Image_Editor_Imagick' ) {
					$offered[] = StrippingImagickEditor::class;
				} elseif ( is_string( $editor ) && is_a( $editor, 'WP_Image_Editor_GD', true ) ) {
					$offered[] = $editor;
				}
			}

			return $offered;
		};

		add_filter( 'wp_image_editors', $stripping, PHP_INT_MAX );
		try {
			$editor = wp_get_image_editor( $file );
		} finally {
			remove_filter( 'wp_image_editors', $stripping, PHP_INT_MAX );
		}

		if ( is_wp_error( $editor ) ) {
			return $this->not_prepared( $mime );
		}

		// Stripping removes the orientation tag, so turn the pixels first.
		$editor->maybe_exif_rotate();

		$size = $editor->get_size();
		if ( $size['width'] > self::MAX_SIDE || $size['height'] > self::MAX_SIDE ) {
			$resized = $editor->resize( self::MAX_SIDE, self::MAX_SIDE );
			if ( is_wp_error( $resized ) ) {
				return new WP_Error( 'albert_image_not_prepared', __( 'The image could not be scaled down for you. Ask the person what it shows.', 'albert-ai-butler' ) );
			}
		}

		if ( $editor instanceof StrippingImagickEditor && ! $editor->strip_metadata() ) {
			return new WP_Error( 'albert_image_not_prepared', __( 'The image could not be prepared for you. Ask the person what it shows.', 'albert-ai-butler' ) );
		}

		$target = in_array( $mime, self::ACCEPTED, true ) && $editor->supports_mime_type( $mime ) ? $mime : 'image/jpeg';
		$saved  = $this->save( $editor, $target );

		// A photo kept as PNG, or a WebP this site cannot write, goes as JPEG.
		if ( $target !== 'image/jpeg' && ( is_wp_error( $saved ) || (int) filesize( $saved['path'] ) > self::MAX_BYTES ) ) {
			if ( ! is_wp_error( $saved ) ) {
				wp_delete_file( $saved['path'] );
			}
			$saved = $this->save( $editor, 'image/jpeg' );
		}

		if ( is_wp_error( $saved ) ) {
			return $this->not_prepared( $mime );
		}

		try {
			return $this->result( $saved['path'], $saved['mime-type'] );
		} finally {
			wp_delete_file( $saved['path'] );
		}
	}

	/**
	 * Save the editor's image to a temporary file, with the site's output-format filter held off.
	 *
	 * @param \WP_Image_Editor $editor The image.
	 * @param string           $mime   The format to write.
	 *
	 * @return array{path: string, mime-type: string}|WP_Error
	 * @since 1.7.0
	 */
	private function save( \WP_Image_Editor $editor, string $mime ): array|WP_Error {
		$keep = static fn(): array => [];

		add_filter( 'image_editor_output_format', $keep, PHP_INT_MAX );
		try {
			$saved = $editor->save( get_temp_dir() . 'albert-view-image-' . wp_generate_password( 12, false ), $mime );
		} finally {
			remove_filter( 'image_editor_output_format', $keep, PHP_INT_MAX );
		}

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$written = wp_get_image_mime( $saved['path'] );
		if ( ! in_array( $written, self::ACCEPTED, true ) ) {
			wp_delete_file( $saved['path'] );

			return new WP_Error( 'albert_image_format', 'Not written in an accepted format.' );
		}

		return [
			'path'      => $saved['path'],
			'mime-type' => (string) $written,
		];
	}

	/**
	 * The result the MCP adapter turns into an image block.
	 *
	 * @param string $path Image file to send.
	 * @param string $mime Its MIME type.
	 *
	 * @return array<string, mixed>|WP_Error
	 * @since 1.7.0
	 */
	private function result( string $path, string $mime ): array|WP_Error {
		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! is_string( $bytes ) || $bytes === '' ) {
			return new WP_Error( 'albert_image_not_prepared', __( 'The image could not be read. Ask the person what it shows.', 'albert-ai-butler' ) );
		}

		return [
			'type'     => 'image',
			'results'  => $bytes,
			'mimeType' => $mime,
		];
	}

	/**
	 * The error for an image the site could not open or write.
	 *
	 * Only a format assistants cannot read is named. A JPEG, PNG, GIF or WebP
	 * that fails is corrupt, or the site lacks a working editor or temp folder.
	 *
	 * @param string $mime The image's MIME type.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private function not_prepared( string $mime ): WP_Error {
		if ( in_array( $mime, self::ACCEPTED, true ) ) {
			return new WP_Error( 'albert_image_not_prepared', __( 'The image could not be opened or prepared for you. Ask the person what it shows.', 'albert-ai-butler' ) );
		}

		$format = strtoupper( (string) preg_replace( '#^image/#', '', $mime ) );

		return new WP_Error(
			'albert_image_format',
			sprintf(
				/* translators: %s: image format, such as AVIF or HEIC. */
				__( 'This image is only available as %s, which assistants cannot read, and this site cannot convert it. Ask the person what it shows.', 'albert-ai-butler' ),
				$format
			)
		);
	}

	/**
	 * Check permission.
	 *
	 * @return bool|WP_Error
	 * @since 1.7.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->require_capability( 'upload_files' );
	}
}
