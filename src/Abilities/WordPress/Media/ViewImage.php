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
	 * Formats assistants accept as they are; anything else is sent as JPEG.
	 *
	 * @since 1.7.0
	 */
	private const SENT_AS_IS = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ];

	/**
	 * Constructor.
	 *
	 * @since 1.7.0
	 */
	public function __construct() {
		$this->id          = 'albert/view-image';
		$this->label       = __( 'View Image', 'albert-ai-butler' );
		$this->description = __( 'See an image from the media library: returns the picture itself, at most 1024 pixels on its longest side, so you can describe what it shows. The picture goes to the assistant\'s provider, and privacy mode cannot mask what is in it.', 'albert-ai-butler' );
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
	 * Return the image, scaled down when it is larger than MAX_SIDE.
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
				'media_not_found',
				/* translators: %d: Media ID */
				sprintf( __( 'Media with ID %d not found.', 'albert-ai-butler' ), $media_id )
			);
		}

		$file = get_attached_file( $media_id );
		if ( ! wp_attachment_is_image( $media_id ) || ! is_string( $file ) || ! is_readable( $file ) ) {
			return new WP_Error( 'not_an_image', __( 'This media file is not an image this site can open, such as a photo or a PNG. Ask the person what it shows.', 'albert-ai-butler' ) );
		}

		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return new WP_Error( 'not_an_image', __( 'This site cannot open this image format. Ask the person what it shows.', 'albert-ai-butler' ) );
		}

		$size = $editor->get_size();
		if ( $size['width'] > self::MAX_SIDE || $size['height'] > self::MAX_SIDE ) {
			$editor->resize( self::MAX_SIDE, self::MAX_SIDE );
		}

		$mime  = in_array( $media->post_mime_type, self::SENT_AS_IS, true ) ? $media->post_mime_type : 'image/jpeg';
		$saved = $editor->save( get_temp_dir() . 'albert-view-image-' . wp_generate_password( 12, false ), $mime );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$bytes = file_get_contents( $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		wp_delete_file( $saved['path'] );

		if ( ! is_string( $bytes ) || $bytes === '' ) {
			return new WP_Error( 'image_not_read', __( 'The image could not be prepared. Ask the person what it shows.', 'albert-ai-butler' ) );
		}

		return [
			'type'     => 'image',
			'results'  => $bytes,
			'mimeType' => $saved['mime-type'] ?? $mime,
		];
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
