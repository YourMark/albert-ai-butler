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
	 * Constructor.
	 *
	 * @since 1.7.0
	 */
	public function __construct() {
		$this->id          = 'albert/view-image';
		$this->label       = __( 'View Image', 'albert-ai-butler' );
		$this->description = __( 'See an image from the media library: returns the picture itself, at most 1024 pixels on its longest side, so you can describe what it shows. Assistants call it as its own tool, albert-view-image. The picture goes to the assistant\'s provider, and privacy mode cannot mask what is in it.', 'albert-ai-butler' );
		$this->category    = 'content';
		$this->group       = 'media';

		$this->input_schema = [
			'type'       => 'object',
			'properties' => [
				'id' => [
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'The media ID of the image.',
				],
			],
			'required'   => [ 'id' ],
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
	 * Return the image at most MAX_SIDE pixels on its longest side.
	 *
	 * A size WordPress already made is sent as it is; only when none fits is the
	 * original converted.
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

		$ready = $this->ready_size( $media_id, $file );
		if ( $ready !== null && $ready['side'] >= self::MIN_READY_SIDE ) {
			return $this->result( $ready['path'], $ready['mime'] );
		}

		$converted = $this->convert( $file, $media->post_mime_type );
		if ( is_wp_error( $converted ) && $ready !== null ) {
			return $this->result( $ready['path'], $ready['mime'] );
		}

		return $converted;
	}

	/**
	 * The largest size WordPress made that fits MAX_SIDE, in a format assistants accept.
	 *
	 * The original is never sent as it is: it can carry camera data such as a
	 * location, which the made sizes leave out.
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
		$best     = null;

		foreach ( $sizes as $size ) {
			$side = max( (int) ( $size['width'] ?? 0 ), (int) ( $size['height'] ?? 0 ) );
			$mime = (string) ( $size['mime-type'] ?? '' );
			$path = path_join( dirname( $file ), (string) ( $size['file'] ?? '' ) );

			if ( $side > self::MAX_SIDE || ! in_array( $mime, self::ACCEPTED, true ) || ( $best !== null && $side <= $best['side'] ) || ! is_readable( $path ) ) {
				continue;
			}

			$best = [
				'path' => $path,
				'mime' => $mime,
				'side' => $side,
			];
		}

		return $best;
	}

	/**
	 * Convert the original to an accepted format, scaled to fit MAX_SIDE.
	 *
	 * The site's output-format filter is held off for this one save: it may turn
	 * the copy into AVIF, which assistants cannot read.
	 *
	 * @param string $file The original.
	 * @param string $mime The original's MIME type.
	 *
	 * @return array<string, mixed>|WP_Error
	 * @since 1.7.0
	 */
	private function convert( string $file, string $mime ): array|WP_Error {
		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return $this->unreadable_format( $mime );
		}

		$size = $editor->get_size();
		if ( $size['width'] > self::MAX_SIDE || $size['height'] > self::MAX_SIDE ) {
			$resized = $editor->resize( self::MAX_SIDE, self::MAX_SIDE );
			if ( is_wp_error( $resized ) ) {
				return new WP_Error( 'albert_image_not_prepared', __( 'The image could not be scaled down for you. Ask the person what it shows.', 'albert-ai-butler' ) );
			}
		}

		$target = in_array( $mime, self::ACCEPTED, true ) ? $mime : 'image/jpeg';
		$keep   = static fn(): array => [];

		add_filter( 'image_editor_output_format', $keep, PHP_INT_MAX );
		try {
			$saved = $editor->save( get_temp_dir() . 'albert-view-image-' . wp_generate_password( 12, false ), $target );
		} finally {
			remove_filter( 'image_editor_output_format', $keep, PHP_INT_MAX );
		}

		if ( is_wp_error( $saved ) || ! in_array( $saved['mime-type'] ?? '', self::ACCEPTED, true ) ) {
			if ( ! is_wp_error( $saved ) ) {
				wp_delete_file( $saved['path'] );
			}

			return $this->unreadable_format( $mime );
		}

		try {
			return $this->result( $saved['path'], $saved['mime-type'] );
		} finally {
			wp_delete_file( $saved['path'] );
		}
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
	 * The refusal for an image only stored in a format assistants cannot read.
	 *
	 * @param string $mime The original's MIME type.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private function unreadable_format( string $mime ): WP_Error {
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
