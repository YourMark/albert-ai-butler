<?php
/**
 * View Media Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Media
 * @since      1.0.0
 */

namespace Albert\Abilities\WordPress\Media;

defined( 'ABSPATH' ) || exit;

use Albert\Abstracts\BaseAbility;
use Albert\Core\Annotations;
use Albert\Media\MediaUsage;
use WP_Error;

/**
 * View Media Ability class
 *
 * Allows AI assistants to view a single media file by ID.
 *
 * @since 1.0.0
 */
class ViewMedia extends BaseAbility {
	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id          = 'albert/view-media';
		$this->label       = __( 'View Media', 'albert-ai-butler' );
		$this->description = __( 'Retrieve a single media file by ID, and where it is used: each post, page or pattern that shows it, with the block path, the alt text there, its link, caption and the text around it. Alt text is set per placement; the media library alt is only the default.', 'albert-ai-butler' );
		$this->category    = 'content';
		$this->group       = 'media';

		$this->input_schema  = $this->get_input_schema();
		$this->output_schema = $this->get_output_schema();

		$this->meta = [
			'mcp'         => [
				'public' => true,
			],
			'annotations' => Annotations::read(),
		];

		parent::__construct();
	}

	/**
	 * Get the input schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.0.0
	 */
	private function get_input_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id'            => [
					'type'        => 'integer',
					'description' => 'The media ID to retrieve.',
					'minimum'     => 1,
				],
				'include_usage' => [
					'type'        => 'boolean',
					'description' => 'Also list where the file is used (used_in), with the alt text and text around each placement. Set true when writing alt text or deciding whether a file can go. Finding the placements searches all content.',
					'default'     => false,
				],
			],
			'required'   => [ 'id' ],
		];
	}

	/**
	 * Get the output schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.0.0
	 */
	private function get_output_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'media'        => [
					'type'        => 'object',
					'description' => 'The requested media object.',
				],
				'used_in'      => [
					'type'        => 'array',
					'description' => 'Only with include_usage true. Each place the file appears, with its own alt. Searched: the content of posts, pages and other editor content, and featured images, plus places add-ons list; not excerpts, widgets or custom fields. kind: block, classic, featured_image, gallery_shortcode, or an add-on\'s. path, occurrence and override (a synced pattern\'s image with alt text of its own there) address it for albert/update-image-alt; path also for the block-edit abilities. shared: in a synced pattern, so the alt text shows wherever the pattern is used without an override. alt_applies_to: the override sets the alt text of that many images in the synced pattern. decorative: marked so; an empty alt without it may still be on purpose. before and after: the nearest text; for Media & Text and Cover, after is the text beside or over the image. heading: the nearest one above. A placement with a note cannot be changed with albert/update-image-alt.',
					'items'       => [ 'type' => 'object' ],
				],
				'used_in_more' => [
					'type'        => 'boolean',
					'description' => 'True when there are more placements than listed.',
				],
			],
		];
	}

	/**
	 * Check if the current user has permission to execute this ability.
	 *
	 * @return bool|WP_Error True if permitted, WP_Error with details otherwise.
	 * @since 1.0.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->require_capability( 'upload_files' );
	}

	/**
	 * Execute the ability.
	 *
	 * @param array<string, mixed> $args Ability arguments.
	 * @return array<string, mixed>|WP_Error Result array or error.
	 * @since 1.0.0
	 */
	public function execute( array $args ): array|WP_Error {
		$media_id = absint( $args['id'] );
		$media    = get_post( $media_id );

		// read_post follows an attached file to its parent's status. Refused
		// reads answer as not found, so they do not reveal the file exists.
		if ( ! $media || $media->post_type !== 'attachment' || ! current_user_can( 'read_post', $media_id ) ) {
			return new WP_Error(
				'media_not_found',
				sprintf(
					/* translators: %d: Media ID */
					__( 'Media with ID %d not found.', 'albert-ai-butler' ),
					$media_id
				)
			);
		}

		$metadata = wp_get_attachment_metadata( $media_id );
		$result   = [];

		if ( ( $args['include_usage'] ?? false ) === true ) {
			$usage  = MediaUsage::of( $media_id );
			$result = [
				'used_in'      => $usage['placements'],
				'used_in_more' => $usage['more'],
			];
		}

		return $result + [
			'media' => [
				'id'          => $media->ID,
				'title'       => $media->post_title,
				'description' => $media->post_content,
				'caption'     => $media->post_excerpt,
				'alt_text'    => get_post_meta( $media_id, '_wp_attachment_image_alt', true ),
				'mime_type'   => $media->post_mime_type,
				'url'         => wp_get_attachment_url( $media_id ),
				'date'        => $media->post_date,
				'modified'    => $media->post_modified,
				'author_id'   => (int) $media->post_author,
				'file'        => $metadata['file'] ?? null,
				'width'       => $metadata['width'] ?? null,
				'height'      => $metadata['height'] ?? null,
				'filesize'    => $metadata['filesize'] ?? null,
			],
		];
	}
}
