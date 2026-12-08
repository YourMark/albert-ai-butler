<?php
/**
 * Changes REST Controller
 *
 * @package Albert
 * @subpackage Admin\Rest
 * @since      1.7.0
 */

namespace Albert\Admin\Rest;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\Core\Plugin;
use Albert\Undo\ChangeQuery;
use Albert\Undo\History;
use Albert\Undo\Revert\PlanOptions;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `albert/v1/changes`: the changed things, a thing's history, and reverting
 * a change after previewing it.
 *
 * Reading needs `albert/changes/view_capability` (default `albert_connect`,
 * as Approvals). Reverting also needs the right to change the thing itself,
 * checked per thing by the {@see Reverter}. A revert is always previewed
 * first: execute takes the preview's token and refuses with a fresh plan
 * when anything moved since. The preview's `render` mode (rendered before
 * and after HTML) is not built yet; a preview carries short was/now text.
 *
 * @since 1.7.0
 */
class ChangesController implements Hookable {

	/**
	 * Capability that reaches the screen and its history.
	 *
	 * @var string
	 */
	public const DEFAULT_VIEW_CAPABILITY = 'albert_connect';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_routes(): void {
		$namespace = Plugin::rest_namespace();

		$list_args = [
			'page'     => [
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			],
			'per_page' => [
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => ChangeQuery::MAX_PER_PAGE,
				'default' => 20,
			],
		];

		/**
		 * Filters the arguments `GET /changes` accepts, so an add-on's own
		 * filters are validated by WordPress and appear in the route schema.
		 *
		 * @since 1.7.0
		 *
		 * @param array<string, array<string, mixed>> $args Route arguments.
		 */
		$filtered = apply_filters( 'albert/changes/rest_args', $list_args );

		register_rest_route(
			$namespace,
			'/changes',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'list_things' ],
				'permission_callback' => [ $this, 'can_view' ],
				'args'                => is_array( $filtered ) ? $filtered + $list_args : $list_args,
			]
		);

		register_rest_route(
			$namespace,
			'/changes/history',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'history' ],
				'permission_callback' => [ $this, 'can_view' ],
				'args'                => [
					'thing'     => [
						'type'     => 'string',
						'required' => true,
					],
					'before_id' => [
						'type'    => 'integer',
						'minimum' => 1,
					],
					'limit'     => [
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 50,
					],
				],
			]
		);

		$revert_args = [
			'id'            => [
				'type'     => 'integer',
				'required' => true,
			],
			'thing'         => [
				'type'     => 'string',
				'required' => true,
			],
			'include_later' => [
				'type'    => 'boolean',
				'default' => false,
			],
		];

		register_rest_route(
			$namespace,
			'/changes/(?P<id>[0-9]+)/revert/preview',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'preview' ],
				'permission_callback' => [ $this, 'can_view' ],
				'args'                => $revert_args,
			]
		);

		register_rest_route(
			$namespace,
			'/changes/(?P<id>[0-9]+)/revert',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'revert' ],
				'permission_callback' => [ $this, 'can_view' ],
				'args'                => $revert_args + [
					'token' => [
						'type'     => 'string',
						'required' => true,
					],
				],
			]
		);
	}

	/**
	 * Whether the current user may reach the changes.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function can_view(): bool {
		return current_user_can( self::view_capability() );
	}

	/**
	 * The capability that reaches the changes.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function view_capability(): string {
		/**
		 * Filters the capability that reaches the Changes screen and history.
		 *
		 * @since 1.7.0
		 *
		 * @param string $capability The capability.
		 */
		$capability = apply_filters( 'albert/changes/view_capability', self::DEFAULT_VIEW_CAPABILITY );

		return is_string( $capability ) && $capability !== '' ? $capability : self::DEFAULT_VIEW_CAPABILITY;
	}

	/**
	 * GET /changes: changed things, most recently changed first.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response
	 * @since 1.7.0
	 */
	public function list_things( WP_REST_Request $request ): WP_REST_Response {
		$query = ( new ChangeQuery() )->page( (int) $request['page'], (int) $request['per_page'] );

		/**
		 * Filters the query behind `GET /changes`. Return the query, narrowed.
		 *
		 * @since 1.7.0
		 *
		 * @param ChangeQuery                         $query   The query.
		 * @param array<string, mixed>                $params  The validated arguments.
		 * @param WP_REST_Request<array<string, mixed>> $request The request.
		 */
		$filtered = apply_filters( 'albert/changes/query', $query, $request->get_params(), $request );
		if ( $filtered instanceof ChangeQuery ) {
			$query = $filtered;
		}

		$list = ( new History() )->things( $query );

		return rest_ensure_response(
			$list + [
				'retention'    => History::retention(),
				'capabilities' => self::capabilities(),
			]
		);
	}

	/**
	 * GET /changes/history: one thing's history, newest first.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 * @since 1.7.0
	 */
	public function history( WP_REST_Request $request ) {
		$history = ( new History() )->for_thing(
			(string) $request['thing'],
			[
				'before_id' => $request['before_id'],
				'limit'     => (int) $request['limit'],
			]
		);

		if ( $history === null ) {
			return new WP_Error( 'albert_changes_not_found', __( 'Nothing was recorded for this.', 'albert-ai-butler' ), [ 'status' => 404 ] );
		}

		return rest_ensure_response( $history + [ 'capabilities' => self::capabilities() ] );
	}

	/**
	 * POST /changes/{id}/revert/preview: what reverting would do.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 * @since 1.7.0
	 */
	public function preview( WP_REST_Request $request ) {
		$plan = ( new Reverter() )->plan( (string) $request['thing'], [ (int) $request['id'] ], new PlanOptions( (bool) $request['include_later'] ) );

		return $plan instanceof RevertPlan ? rest_ensure_response( $plan->to_array() ) : $plan;
	}

	/**
	 * POST /changes/{id}/revert: revert what the preview showed.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 * @since 1.7.0
	 */
	public function revert( WP_REST_Request $request ) {
		$reverter = new Reverter();
		$plan     = $reverter->plan_from_token( (string) $request['token'] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		if ( ! in_array( (int) $request['id'], $plan->change_ids, true ) || $plan->things !== [ (string) $request['thing'] ] ) {
			return new WP_Error( 'albert_changes_bad_token', __( 'This preview was for another change.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		$result = $reverter->execute( $plan, get_current_user_id() );

		return is_wp_error( $result ) ? $result : rest_ensure_response( $result->to_array() );
	}

	/**
	 * What the screen may offer.
	 *
	 * @return array<string, bool>
	 */
	private static function capabilities(): array {
		$capabilities = [
			'revert'          => true,
			'revert_to_point' => false,
		];

		/**
		 * Filters what the Changes screen offers. Premium turns on `revert_to_point`.
		 *
		 * @since 1.7.0
		 *
		 * @param array<string, bool> $capabilities What is offered.
		 */
		$filtered = apply_filters( 'albert/changes/rest_capabilities', $capabilities );

		return is_array( $filtered ) ? array_map( 'boolval', $filtered + $capabilities ) : $capabilities;
	}
}
