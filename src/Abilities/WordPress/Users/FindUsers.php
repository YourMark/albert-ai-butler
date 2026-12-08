<?php
/**
 * Find Users Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Users
 * @since      1.0.0
 */

namespace Albert\Abilities\WordPress\Users;

defined( 'ABSPATH' ) || exit;

use Albert\Abstracts\BaseAbility;
use Albert\Core\Annotations;
use Albert\Core\CoreAbilityOverlap;
use Albert\Core\Deprecation;
use Albert\Privacy\UserSearch;
use WP_Error;
use WP_REST_Request;

/**
 * Find Users Ability class
 *
 * Allows AI assistants to find and search WordPress users via the abilities API.
 *
 * @since 1.0.0
 */
class FindUsers extends BaseAbility {
	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id          = 'albert/find-users';
		$this->label       = __( 'Find Users', 'albert-ai-butler' );
		$this->description = __( 'Find and search WordPress users with optional filtering and pagination.', 'albert-ai-butler' );
		$this->category    = 'user';
		$this->group       = 'users';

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
	 * Phased out for core's query as Albert's MCP connection extends it.
	 *
	 * @return Deprecation
	 * @since 1.7.0
	 */
	public function deprecation(): Deprecation {
		return CoreAbilityOverlap::phase_out( $this->id );
	}

	/**
	 * Name the tool for one user's details once core's abilities are known.
	 *
	 * The constructor runs before `wp_abilities_api_init`, so `core/users-query`
	 * is not registered yet there. This runs inside it, after core's own
	 * registration on the same hook (hooked earlier, from default-filters.php).
	 *
	 * @param array<string, mixed> $schema Input schema declared by the ability.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	protected function prepare_input_schema( array $schema ): array {
		$replacement = CoreAbilityOverlap::replacement( 'albert/view-user' );
		if ( $replacement !== null && isset( $schema['properties']['id'] ) ) {
			$schema['properties']['id']['description'] = self::id_description( $replacement );
		}

		return parent::prepare_input_schema( $schema );
	}

	/**
	 * The `id` parameter's description.
	 *
	 * @param string $details_ability The ability that returns all of one user's details.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function id_description( string $details_ability ): string {
		return 'Return only the user with this ID, as a one-item list. For all of one user\'s details use ' . $details_ability . '.';
	}

	/**
	 * Get the input schema for this ability.
	 *
	 * @return array<string, mixed> Input schema.
	 * @since 1.0.0
	 */
	protected function get_input_schema(): array {
		// Get all available WordPress roles dynamically.
		$wp_roles   = wp_roles();
		$role_names = array_keys( $wp_roles->roles );

		return [
			'type'       => 'object',
			'properties' => [
				'id'       => [
					'type'        => 'integer',
					'description' => self::id_description( 'albert/view-user' ),
					'minimum'     => 1,
				],
				'page'     => [
					'type'        => 'integer',
					'description' => 'Page number for pagination',
					'default'     => 1,
					'minimum'     => 1,
				],
				'per_page' => [
					'type'        => 'integer',
					'description' => 'Number of users per page',
					'default'     => 10,
					'minimum'     => 1,
					'maximum'     => 100,
				],
				'search'   => [
					'type'        => 'string',
					'description' => 'Search users by name or email. Under the site\'s privacy mode an email address may only match whole (Balanced) or not at all (Strict); the result\'s notice then says so.',
					'default'     => '',
				],
				'role'     => [
					'type'        => 'string',
					'description' => 'Filter users by role',
					'enum'        => $role_names,
				],
			],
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
				'users'       => [
					'type'  => 'array',
					'items' => [
						'type'       => 'object',
						'properties' => [
							'id'          => [ 'type' => 'integer' ],
							'username'    => [ 'type' => 'string' ],
							'name'        => [ 'type' => 'string' ],
							'email'       => [ 'type' => 'string' ],
							'roles'       => [
								'type'  => 'array',
								'items' => [ 'type' => 'string' ],
							],
							'url'         => [ 'type' => 'string' ],
							'description' => [ 'type' => 'string' ],
						],
					],
				],
				'total'       => [ 'type' => 'integer' ],
				'total_pages' => [ 'type' => 'integer' ],
				'notice'      => [
					'type'        => 'string',
					'description' => 'Why the search did not look at email addresses, when the privacy mode kept it from them.',
				],
			],
			'required'   => [ 'users', 'total' ],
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
		return $this->check_rest_permission( '/wp/v2/users', 'GET', 'list_users' );
	}

	/**
	 * Execute the ability - list users using WordPress REST API.
	 *
	 * @param array<string, mixed> $args {
	 *     Input parameters.
	 *
	 *     @type int    $id       Only this user.
	 *     @type int    $page     Page number for pagination.
	 *     @type int    $per_page Number of users per page.
	 *     @type string $search   Search query.
	 *     @type string $role     Filter by role.
	 * }
	 * @return array<string, mixed>|WP_Error Users list on success, WP_Error on failure.
	 * @since 1.0.0
	 */
	public function execute( array $args ): array|WP_Error {
		$request = new WP_REST_Request( 'GET', '/wp/v2/users' );

		// The collection with `include`, not /users/{id}: that route returns one object, not a list.
		if ( isset( $args['id'] ) ) {
			$request->set_param( 'include', [ (int) $args['id'] ] );
		}

		// Email, roles and the login are only in the edit context, which core allows with list_users.
		if ( current_user_can( 'list_users' ) ) {
			$request->set_param( 'context', 'edit' );
		}

		// Set pagination parameters.
		$request->set_param( 'page', absint( $args['page'] ?? 1 ) );
		$request->set_param( 'per_page', absint( $args['per_page'] ?? 10 ) );

		// Set search parameter if provided.
		$plan = null;
		if ( ! empty( $args['search'] ) ) {
			$search = sanitize_text_field( $args['search'] );
			$request->set_param( 'search', $search );
			// REST limits a caller without list_users to these columns itself.
			$plan = UserSearch::plan( $search, current_user_can( 'list_users' ) ? null : UserSearch::PUBLIC_COLUMNS, $this->id );
		}

		// Set role filter if provided.
		if ( ! empty( $args['role'] ) ) {
			$request->set_param( 'roles', sanitize_key( $args['role'] ) );
		}

		// The privacy mode's columns replace those REST chose, for this request's query only.
		$restrict = null;
		if ( $plan !== null && $plan['restricted'] ) {
			// REST runs one user query; the first one after this is it.
			$restrict = static function ( \WP_User_Query $query ) use ( $plan, &$restrict ): void {
				remove_action( 'pre_get_users', $restrict, PHP_INT_MAX );
				UserSearch::apply( $query, $plan );
			};
			add_action( 'pre_get_users', $restrict, PHP_INT_MAX );
		}

		try {
			$response = rest_do_request( $request );
		} finally {
			if ( $restrict !== null ) {
				remove_action( 'pre_get_users', $restrict, PHP_INT_MAX );
			}
		}
		$server = rest_get_server();
		$data   = $server->response_to_data( $response, false );

		// Check for errors.
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( $response->is_error() ) {
			return new WP_Error(
				$data['code'] ?? 'rest_error',
				$data['message'] ?? __( 'An error occurred while retrieving users.', 'albert-ai-butler' ),
				[ 'status' => $response->get_status() ]
			);
		}

		// Format users data.
		$users = [];
		foreach ( $data as $user_data ) {
			$users[] = [
				'id'          => $user_data['id'],
				'username'    => $user_data['username'] ?? $user_data['slug'] ?? '',
				'name'        => $user_data['name'] ?? '',
				'email'       => $user_data['email'] ?? '',
				'roles'       => $user_data['roles'] ?? [],
				'url'         => $user_data['url'] ?? '',
				'description' => $user_data['description'] ?? '',
			];
		}

		// Get pagination headers.
		$headers     = $response->get_headers();
		$total       = isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : count( $users );
		$total_pages = isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : 1;

		$output = [
			'users'       => $users,
			'total'       => $total,
			'total_pages' => $total_pages,
		];

		if ( $plan !== null && $plan['notice'] !== '' ) {
			$output['notice'] = $plan['notice'];
		}

		return $output;
	}
}
