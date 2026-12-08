<?php
/**
 * Update Page Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Pages
 * @since      1.0.0
 */

namespace Albert\Abilities\WordPress\Pages;

use Albert\Abilities\WordPress\PostFields;
use Albert\Abstracts\BaseAbility;
use Albert\Blocks\BlockSpecSchema;
use Albert\Blocks\WriteContentResolver;
use Albert\Core\Annotations;
use Albert\Core\NoteInput;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Update Page Ability class
 *
 * Allows AI assistants to update WordPress pages via the abilities API.
 *
 * @since 1.0.0
 */
class Update extends BaseAbility {
	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id          = 'albert/update-page';
		$this->label       = __( 'Update Page', 'albert-ai-butler' );
		$this->description = __( 'Update an existing page: only the fields you send change. Read it first with albert/view-page before replacing content or blocks; to change one block use albert/edit-page-block, and for a new page use albert/create-page.', 'albert-ai-butler' );
		$this->category    = 'content';
		$this->group       = 'pages';

		$this->input_schema  = $this->get_input_schema();
		$this->output_schema = $this->get_output_schema();

		$this->meta = [
			'mcp'         => [
				'public' => true,
			],
			'annotations' => Annotations::update(
				'Only the fields you send change. `content` and `blocks` replace the whole page body: before sending either, '
				. 'read the page with `albert/view-page` and `"format": ["blocks"]`, edit that tree, and send it back, '
				. 'writing without reading silently discards everything you did not include. Keep every existing '
				. 'image block\'s `id` and `url` exactly as they were unless you were asked to change the image. To '
				. 'change one block, use `albert/edit-page-block` instead: it is cheaper and leaves every other block '
				. 'byte-for-byte intact.'
			),
		];

		parent::__construct();
	}

	/**
	 * Get the input schema for this ability.
	 *
	 * @return array<string, mixed> Input schema.
	 * @since 1.0.0
	 */
	protected function get_input_schema(): array {
		// Get all available post statuses dynamically.
		$post_statuses = array_keys( get_post_statuses() );

		$properties = [
			'id'      => [
				'type'        => 'integer',
				'description' => 'The page ID to update',
				'minimum'     => 1,
			],
			'title'   => [
				'type'        => 'string',
				'description' => 'The page title',
			],
			'content' => [
				'type'        => 'string',
				'description' => 'The page content as a string. Accepts WordPress block markup (<!-- wp:... -->), stored as sent, or HTML (converted to blocks automatically). For multi-block, nested layouts prefer the structured "blocks" field instead. Ignored when "blocks" is provided. Replaces the entire page body when set.',
			],
			'blocks'  => [
				'type'        => 'array',
				'description' => 'Structured block specs (preferred over "content"). Replaces the entire page body. Each item is { "name": "core/paragraph", "attributes": { ... }, "innerBlocks": [ ... ] }; innerBlocks is the same shape recursively for layout blocks (e.g. core/columns > core/column). Put text in attributes (content/text/value) or in "plaintext". Example: [ { "name": "core/heading", "attributes": { "level": 2, "content": "Intro" } }, { "name": "core/paragraph", "attributes": { "content": "Hello world." } } ]',
				'items'       => BlockSpecSchema::spec(),
			],
			'status'  => [
				'type'        => 'string',
				'enum'        => $post_statuses,
				'description' => 'Page status',
			],
			'excerpt' => [
				'type'        => 'string',
				'description' => 'Optional page excerpt',
			],
		];

		$properties = array_merge( $properties, PostFields::input_schema( PostFields::PAGE ) );
		$fields     = array_diff( array_keys( $properties ), [ 'id' ] );

		return [
			'type'          => 'object',
			// Core's refusal does not name the fields, so the schema does.
			'description'   => 'Send the id and at least one of ' . implode( ', ', $fields ) . '.',
			'properties'    => $properties,
			'required'      => [ 'id' ],
			// Every other property is a change, so this refuses a call that sends nothing but `id`.
			'minProperties' => 2,
		];
	}

	/**
	 * Get the output schema for this ability.
	 *
	 * @return array<string, mixed> Output schema.
	 * @since 1.0.0
	 */
	protected function get_output_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id'           => [ 'type' => 'integer' ],
				'title'        => [ 'type' => 'string' ],
				'status'       => [ 'type' => 'string' ],
				'permalink'    => [ 'type' => 'string' ],
				'edit_url'     => [ 'type' => 'string' ],
				'slug'         => [
					'type'        => 'string',
					'description' => 'The slug that was saved, which may carry a number WordPress added to keep it unique.',
				],
				'date'         => [
					'type'        => 'string',
					'description' => 'The publish date in the site\'s timezone. With status "future" this is when it will be published.',
				],
				'changed'      => [
					'type'        => 'boolean',
					'description' => 'Only present, as false, when the call sent nothing to change.',
				],
				'message'      => [ 'type' => 'string' ],
				'block_issues' => [
					'type'        => 'array',
					'description' => 'Optional, non-fatal block validation warnings (the page was still saved). Each is an actionable message such as "content[0].attributes.level must be between 1 and 6 (got 9). Defaulting to 2.". Fatal block problems are not returned here: they come back as a WP_Error with code "block_validation_failed" and the page is not updated.',
					'items'       => [ 'type' => 'string' ],
				],
			],
			'required'   => [ 'id', 'title', 'status' ],
		];
	}

	/**
	 * Check if current user has permission to execute this ability.
	 *
	 * Delegates to the REST API endpoint's own permission callback.
	 *
	 * @return bool|WP_Error True if permitted, WP_Error with details otherwise.
	 * @since 1.0.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->check_rest_permission( '/wp/v2/pages/(?P<id>[\\d]+)', 'POST', 'edit_pages' );
	}

	/**
	 * Execute the ability - update a page using WordPress REST API.
	 *
	 * @param array<string, mixed> $args {
	 *     Input parameters.
	 *
	 *     @type int    $id      Page ID (required).
	 *     @type string $title   Page title.
	 *     @type string $content Page content.
	 *     @type string $status  Page status.
	 *     @type string $excerpt Page excerpt.
	 *
	 *     Plus the fields in PostFields::PAGE.
	 * }
	 * @return array<string, mixed>|WP_Error Page data on success, WP_Error on failure.
	 * @since 1.0.0
	 */
	public function execute( array $args ): array|WP_Error {
		$page_id = absint( $args['id'] );

		// Checked first so a bad id or a refused page is reported as such, not as
		// whatever input check happens to run before the REST write.
		$refused = $this->refuse_unless_editable( $page_id );
		if ( $refused ) {
			return $refused;
		}

		$request_data = PostFields::to_rest( $args, PostFields::PAGE, 'page', $page_id );
		if ( is_wp_error( $request_data ) ) {
			return $request_data;
		}

		$block_issues = [];

		if ( isset( $args['title'] ) ) {
			$request_data['title'] = sanitize_text_field( $args['title'] );
		}

		// Content is only touched when structured "blocks" or a "content" string
		// is provided; otherwise the existing page body is left untouched.
		$has_blocks_input  = ! empty( $args['blocks'] ) && is_array( $args['blocks'] );
		$has_content_input = $has_blocks_input || isset( $args['content'] );

		if ( $has_content_input ) {
			// Resolve the content to store (classic rejection, block
			// serialization, allowed-block enforcement with the Update exemption,
			// and any block issues).
			$resolved = ( new WriteContentResolver() )->resolve( $args, 'page', $page_id );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}

			$request_data['content'] = $resolved['content'];
			$block_issues            = $resolved['block_issues'];
		}

		if ( isset( $args['status'] ) ) {
			$request_data['status'] = sanitize_key( $args['status'] );
		}

		if ( isset( $args['excerpt'] ) ) {
			$request_data['excerpt'] = sanitize_textarea_field( $args['excerpt'] );
		}

		// Create REST request.
		// A note alone is not a change: the page is read, never written.
		$only_note = NoteInput::only_target( $args );
		$request   = new WP_REST_Request( $only_note ? 'GET' : 'POST', '/wp/v2/pages/' . $page_id );
		foreach ( $request_data as $key => $value ) {
			$request->set_param( $key, $value );
		}

		// Execute the request.
		$response = rest_do_request( $request );
		$server   = rest_get_server();
		$data     = $server->response_to_data( $response, false );

		// Check for errors.
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( $response->is_error() ) {
			if ( is_array( $data ) && ( $data['code'] ?? '' ) === 'rest_post_invalid_id' ) {
				return self::not_found( $page_id );
			}

			return self::rest_failure( $data, $response->get_status(), __( 'The page could not be updated.', 'albert-ai-butler' ), 'page_permission_denied' );
		}

		// Return formatted page data.
		$page_id = $data['id'];

		$result = [
			'id'        => $page_id,
			'title'     => $data['title']['rendered'] ?? '',
			'status'    => $data['status'],
			'permalink' => $data['link'] ?? '',
			'edit_url'  => admin_url( 'post.php?post=' . $page_id . '&action=edit' ),
			'slug'      => $data['slug'] ?? '',
			'date'      => $data['date'] ?? '',
		];

		if ( ! empty( $block_issues ) ) {
			$result['block_issues'] = $block_issues;
		}

		if ( $only_note ) {
			$result['changed'] = false;
			$result['message'] = NoteInput::NOTHING_CHANGED;
		}

		return $result;
	}

	/**
	 * Refuse an id that is not an editable page, before any side effect runs.
	 *
	 * @param int $page_id Page ID.
	 * @return WP_Error|null Null when the page exists and the user may edit it.
	 * @since 1.6.0
	 */
	private function refuse_unless_editable( int $page_id ): ?WP_Error {
		// get_post( 0 ) returns the global post.
		$page = $page_id > 0 ? get_post( $page_id ) : null;
		// Name the other type only to a user who may read it, so the hint leaks nothing.
		if ( $page && $page->post_type === 'post' && current_user_can( 'read_post', $page_id ) ) {
			return new WP_Error(
				'page_not_found',
				/* translators: %d: post ID */
				sprintf( __( 'ID %d is a post, not a page. Use albert/update-post.', 'albert-ai-butler' ), $page_id ),
				[ 'status' => 404 ]
			);
		}

		if ( ! $page || $page->post_type !== 'page' ) {
			return self::not_found( $page_id );
		}

		if ( ! current_user_can( 'edit_post', $page_id ) ) {
			return new WP_Error(
				'page_permission_denied',
				/* translators: %d: page ID */
				sprintf( __( 'This account may not edit page %d.', 'albert-ai-butler' ), $page_id ),
				[ 'status' => rest_authorization_required_code() ]
			);
		}

		return null;
	}

	/**
	 * The error for an id that is not a page.
	 *
	 * @param int $page_id Page ID.
	 * @return WP_Error
	 * @since 1.6.0
	 */
	private static function not_found( int $page_id ): WP_Error {
		return new WP_Error(
			'page_not_found',
			/* translators: %d: page ID */
			sprintf( __( 'No page with ID %d. Find it with albert/find-pages.', 'albert-ai-butler' ), $page_id ),
			[ 'status' => 404 ]
		);
	}
}
