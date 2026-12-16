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
use Albert\Core\UserDetails;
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
					'description' => 'Return only the user with this ID, as a one-item list. For all of one user\'s details use albert/view-user.',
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
							'username'    => [
								'type'        => 'string',
								'description' => 'Empty, as are the email and roles, for people you may not edit.',
							],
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
					'description' => 'Why the search did not look at everything, such as email addresses.',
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
		$all_visible = UserDetails::all_visible();
		$request     = new WP_REST_Request( 'GET', '/wp/v2/users' );

		// The collection with `include`, not /users/{id}: that route returns one object, not a list.
		if ( isset( $args['id'] ) ) {
			$request->set_param( 'include', [ (int) $args['id'] ] );
		}

		// Set pagination parameters.
		$request->set_param( 'page', absint( $args['page'] ?? 1 ) );
		$request->set_param( 'per_page', absint( $args['per_page'] ?? 10 ) );

		// Set search parameter if provided.
		$plan = null;
		if ( ! empty( $args['search'] ) ) {
			$search = sanitize_text_field( $args['search'] );
			$request->set_param( 'search', $search );
			$plan = UserSearch::plan( $search, $all_visible ? null : UserDetails::SEARCH_COLUMNS, $this->id );
		}

		// Set role filter if provided.
		if ( ! empty( $args['role'] ) ) {
			// The list would be the answer, although the role of each is withheld.
			if ( ! $all_visible && in_array( sanitize_key( $args['role'] ), UserDetails::staff_roles(), true ) ) {
				return new WP_Error(
					'role_permission_denied',
					__( 'Your account may not see who has this role, because it may not edit every user.', 'albert-ai-butler' ),
					[ 'status' => 403 ]
				);
			}

			$request->set_param( 'roles', sanitize_key( $args['role'] ) );
		}

		// The plan's columns replace those REST chose, for this request's searches only.
		$restrict = null;
		if ( $plan !== null && ( $plan['restricted'] || ! $all_visible ) ) {
			// Both REST's listing and the count it runs for an empty page, or the total would tell.
			$restrict = static function ( \WP_User_Query $query ) use ( $plan ): void {
				if ( (string) $query->get( 'search' ) !== '' ) {
					UserSearch::apply( $query, $plan );
				}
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

		$details = self::editable_details( array_map( 'intval', array_column( (array) $data, 'id' ) ) );

		// Format users data.
		$users = [];
		foreach ( $data as $user_data ) {
			$detail = $details[ $user_data['id'] ] ?? [];
			$user   = get_userdata( (int) $user_data['id'] );

			$users[] = [
				'id'          => $user_data['id'],
				'username'    => $detail['username'] ?? '',
				'name'        => $detail['name'] ?? ( $user ? UserDetails::public_name( $user ) : '' ),
				'email'       => $detail['email'] ?? '',
				'roles'       => $detail['roles'] ?? [],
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

	/**
	 * The login, email and roles of the listed users this caller may edit.
	 *
	 * A second request: these are only in REST's edit context, which leaves out
	 * everyone the caller may not edit, such as administrators for a shop manager.
	 *
	 * @param list<int> $user_ids The listed users.
	 *
	 * @return array<int, array<string, mixed>> REST's user data by ID.
	 * @since 1.7.0
	 */
	private static function editable_details( array $user_ids ): array {
		if ( $user_ids === [] || ! current_user_can( 'list_users' ) ) {
			return [];
		}

		$request = new WP_REST_Request( 'GET', '/wp/v2/users' );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'include', $user_ids );
		$request->set_param( 'per_page', count( $user_ids ) );

		$response = rest_do_request( $request );

		return $response->is_error() ? [] : array_column( (array) rest_get_server()->response_to_data( $response, false ), null, 'id' );
	}
}
