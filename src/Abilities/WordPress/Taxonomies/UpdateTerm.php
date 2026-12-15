<?php
/**
 * Update Term Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Taxonomies
 * @since      1.0.0
 */

namespace Albert\Abilities\WordPress\Taxonomies;

defined( 'ABSPATH' ) || exit;

use Albert\Abstracts\BaseAbility;
use Albert\Core\Annotations;
use WP_Error;
use WP_REST_Request;

/**
 * Update Term Ability class
 *
 * Allows AI assistants to update taxonomy terms via the abilities API.
 *
 * @since 1.0.0
 */
class UpdateTerm extends BaseAbility {
	/**
	 * The inputs that change the term.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	private const CHANGE_FIELDS = [ 'name', 'slug', 'description', 'parent' ];

	use ResolvesTaxonomyRoute;
	use SavesTermDescription;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id          = 'albert/update-term';
		$this->label       = __( 'Update Term', 'albert-ai-butler' );
		$this->description = __( 'Update an existing term in a taxonomy (category, tag, etc).', 'albert-ai-butler' );
		$this->category    = 'taxonomy';
		$this->group       = 'terms';

		$this->input_schema  = $this->get_input_schema();
		$this->output_schema = $this->get_output_schema();

		$this->meta = [
			'mcp'         => [
				'public' => true,
			],
			'annotations' => Annotations::update(),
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
		return [
			'type'        => 'object',
			'description' => self::nothing_to_change_message(),
			'properties'  => [
				'taxonomy'    => [
					'type'        => 'string',
					'description' => 'Taxonomy slug (e.g., "category", "post_tag")',
					'default'     => 'category',
				],
				'id'          => [
					'type'        => 'integer',
					'description' => 'The term ID to update (required)',
					'minimum'     => 1,
				],
				'name'        => [
					'type'        => 'string',
					'description' => 'The term name',
				],
				'slug'        => [
					'type'        => 'string',
					'description' => 'The term slug',
				],
				'description' => [
					'type'        => 'string',
					'description' => 'The term description. HTML is allowed, with the tags post content allows; scripts are removed.',
				],
				'parent'      => [
					'type'        => 'integer',
					'description' => 'The parent term ID (for hierarchical taxonomies)',
				],
			],
			'required'    => [ 'id' ],
		];
	}

	/**
	 * What to send for a change. `taxonomy` only selects the term, so it is not one.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function nothing_to_change_message(): string {
		$fields = self::CHANGE_FIELDS;

		return 'Send the id and at least one of ' . implode( ', ', array_slice( $fields, 0, -1 ) ) . ' or ' . end( $fields ) . '. A call without one changes nothing and returns changed: false.';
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
				'id'          => [ 'type' => 'integer' ],
				'name'        => [ 'type' => 'string' ],
				'slug'        => [ 'type' => 'string' ],
				'description' => [ 'type' => 'string' ],
				'parent'      => [ 'type' => 'integer' ],
				'count'       => [ 'type' => 'integer' ],
				'changed'     => [
					'type'        => 'boolean',
					'description' => 'Only present, as false, when the call sent nothing to change.',
				],
				'message'     => [ 'type' => 'string' ],
			],
			'required'   => [ 'id', 'name', 'slug' ],
		];
	}

	/**
	 * Check if current user has permission to execute this ability.
	 *
	 * @return bool|WP_Error True if permitted, WP_Error with details otherwise.
	 * @since 1.0.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->require_capability( 'manage_categories' );
	}

	/**
	 * Execute the ability - update term using WordPress REST API.
	 *
	 * @param array<string, mixed> $args {
	 *     Input parameters.
	 *
	 *     @type string $taxonomy    Taxonomy slug.
	 *     @type int    $id          Term ID.
	 *     @type string $name        Term name.
	 *     @type string $slug        Term slug.
	 *     @type string $description Term description.
	 *     @type int    $parent      Parent term ID.
	 * }
	 * @return array<string, mixed>|WP_Error Term data on success, WP_Error on failure.
	 * @since 1.0.0
	 */
	public function execute( array $args ): array|WP_Error {
		$taxonomy = $args['taxonomy'] ?? 'category';
		$term_id  = absint( $args['id'] );

		// Determine the REST route WordPress serves this taxonomy's terms on.
		$route = $this->get_taxonomy_route( $taxonomy );
		if ( is_wp_error( $route ) ) {
			return $route;
		}

		// Create REST request.
		$request = new WP_REST_Request( 'POST', $route . '/' . $term_id );

		// Set parameters (only include provided fields).
		if ( isset( $args['name'] ) ) {
			$request->set_param( 'name', sanitize_text_field( $args['name'] ) );
		}

		if ( isset( $args['slug'] ) ) {
			$request->set_param( 'slug', sanitize_title( $args['slug'] ) );
		}

		if ( isset( $args['description'] ) ) {
			$description = self::clean_description( $args['description'] );
			$request->set_param( 'description', $description );
		} else {
			$stored      = get_term( $term_id, $taxonomy );
			$description = $stored instanceof \WP_Term ? $stored->description : '';
		}

		if ( isset( $args['parent'] ) ) {
			$request->set_param( 'parent', absint( $args['parent'] ) );
		}

		// Execute the request.
		$response = $this->save_term( $request, $description );
		$server   = rest_get_server();
		$data     = $server->response_to_data( $response, false );

		// Check for errors.
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( $response->is_error() ) {
			return new WP_Error(
				$data['code'] ?? 'rest_error',
				$data['message'] ?? __( 'An error occurred while updating the term.', 'albert-ai-butler' ),
				[ 'status' => $response->get_status() ]
			);
		}

		// Return formatted data.
		$result = [
			'id'          => $data['id'] ?? 0,
			'name'        => $data['name'] ?? '',
			'slug'        => $data['slug'] ?? '',
			'description' => $data['description'] ?? '',
			'parent'      => $data['parent'] ?? 0,
			'count'       => $data['count'] ?? 0,
		];

		// Accepted as in 1.6.0, but not reported as an update.
		if ( array_intersect( self::CHANGE_FIELDS, array_keys( $args ) ) === [] ) {
			$result['changed'] = false;
			$result['message'] = 'Nothing changed. ' . self::nothing_to_change_message();
		}

		return $result;
	}
}
