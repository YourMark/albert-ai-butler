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
use Albert\Undo\Recorder;
use Albert\Undo\Revert\PlanOptions;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Thing;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `albert/v1/changes`: the changed things, a thing's history, and reverting
 * a change after previewing it.
 *
 * Reading needs `albert/changes/view_capability` (default `albert_connect`,
 * as Approvals). Anyone without {@see self::SEE_ALL_CAPABILITY} sees and
 * reverts only the changes of connections they authorised. Reverting also
 * needs the right to change the thing itself, checked per thing by the
 * {@see Reverter}. A revert is always previewed first: execute takes the
 * preview's token and refuses with a fresh plan when anything moved since.
 *
 * A history read for one user still shows the people who edited a post
 * between their changes, by the revision's author: they can edit that post,
 * so they can open its revisions in WordPress anyway. Another user's
 * assistant changes are never shown to them, nor what those changes wrote.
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
	 * Capability that sees every connection's changes, not only one's own.
	 *
	 * @var string
	 */
	public const SEE_ALL_CAPABILITY = 'manage_options';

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

		$conversation_args = [
			'change' => [
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			],
		];

		register_rest_route(
			$namespace,
			'/changes/conversation',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'conversation' ],
				'permission_callback' => [ $this, 'can_view' ],
				'args'                => $conversation_args,
			]
		);

		register_rest_route(
			$namespace,
			'/changes/conversation/revert/preview',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'conversation_preview' ],
				'permission_callback' => [ $this, 'can_view' ],
				'args'                => $conversation_args,
			]
		);

		register_rest_route(
			$namespace,
			'/changes/conversation/revert',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'conversation_revert' ],
				'permission_callback' => [ $this, 'can_view' ],
				'args'                => $conversation_args + [
					'token' => [
						'type'     => 'string',
						'required' => true,
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/changes/(?P<id>[0-9]+)/revert/preview',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'preview' ],
				'permission_callback' => [ $this, 'can_view' ],
				'args'                => $revert_args + [
					'render' => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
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

		// After the filter, so an add-on's query never widens what a user sees.
		$scope = self::viewer_scope();
		if ( $scope > 0 ) {
			$query->where_user( $scope );
		}

		$history = ( new History() )->for_user( $scope );
		$list    = $history->things( $query );

		return rest_ensure_response(
			$list + [
				'not_recorded' => (int) $request['page'] === 1 ? $history->not_recorded( $scope ) : null,
				'retention'    => History::retention() + [ 'oldest_at' => $history->oldest_at() ],
				'capabilities' => self::capabilities(),
				'viewer'       => [ 'sees_all' => $scope === 0 ],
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
				'user_id'   => self::viewer_scope(),
				'live'      => true,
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
		if ( ! $plan instanceof RevertPlan ) {
			return $plan;
		}

		$denied = self::denied( $plan, [ (int) $request['id'] ] );
		if ( $denied instanceof WP_Error ) {
			return $denied;
		}

		$data = self::scoped( $plan );
		if ( $request['render'] && $data['can']['revert'] ) {
			$data['preview'] = self::rendered( $plan );
		}

		return rest_ensure_response( $data );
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
			return self::scoped_error( $plan );
		}

		if ( ! in_array( (int) $request['id'], $plan->change_ids, true ) || $plan->things !== [ (string) $request['thing'] ] ) {
			return new WP_Error( 'albert_changes_bad_token', __( 'This preview was for another change.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		return self::execute( $reverter, $plan, [ (int) $request['id'] ] );
	}

	/**
	 * GET /changes/conversation: the changes of one conversation, each with
	 * whether it comes back, and how many of them can.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 * @since 1.7.0
	 */
	public function conversation( WP_REST_Request $request ) {
		$conversation = ( new History() )->conversation( (int) $request['change'], self::viewer_scope() );
		if ( $conversation === null ) {
			return self::not_found();
		}

		$plan = ( new Reverter() )->plan_changes( $conversation['change_ids'], new PlanOptions( false, false ) );
		$by   = [];
		if ( $plan instanceof RevertPlan ) {
			foreach ( $plan->parts as $part ) {
				$by[ $part['change_id'] . '|' . $part['thing'] ][] = $part;
			}
		}

		$coverage = [
			'total'  => 0,
			'back'   => 0,
			'stays'  => 0,
			'cannot' => 0,
		];

		foreach ( $conversation['changes'] as $i => $line ) {
			$outcome = $line['thing'] === null
				? [
					'outcome' => RevertPlan::CANNOT,
					'reason'  => Recorder::REASON_RECORD_FAILED,
					'message' => Reason::message( Recorder::REASON_RECORD_FAILED ),
				]
				: self::line_outcome( $by[ $line['change_id'] . '|' . $line['thing']['key'] ] ?? [] );

			$conversation['changes'][ $i ] += $outcome;
			++$coverage['total'];
			++$coverage[ $outcome['outcome'] ];
		}

		return rest_ensure_response(
			$conversation + [
				'coverage'     => $coverage,
				'can'          => $plan instanceof RevertPlan ? self::scoped( $plan )['can'] : [
					'revert' => false,
					'reason' => null,
				],
				'capabilities' => self::capabilities(),
			]
		);
	}

	/**
	 * POST /changes/conversation/revert/preview: what reverting a whole
	 * conversation would do, newest first.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 * @since 1.7.0
	 */
	public function conversation_preview( WP_REST_Request $request ) {
		$conversation = ( new History() )->conversation( (int) $request['change'], self::viewer_scope() );
		if ( $conversation === null ) {
			return self::not_found();
		}

		$plan = ( new Reverter() )->plan_changes( $conversation['change_ids'], new PlanOptions() );
		if ( ! $plan instanceof RevertPlan ) {
			return $plan;
		}

		return rest_ensure_response( self::scoped( $plan ) );
	}

	/**
	 * POST /changes/conversation/revert: revert what the conversation's preview showed.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 * @since 1.7.0
	 */
	public function conversation_revert( WP_REST_Request $request ) {
		$conversation = ( new History() )->conversation( (int) $request['change'], self::viewer_scope() );
		if ( $conversation === null ) {
			return self::not_found();
		}

		$reverter = new Reverter();
		$plan     = $reverter->plan_from_token( (string) $request['token'] );
		if ( is_wp_error( $plan ) ) {
			return self::scoped_error( $plan );
		}

		$expected = $conversation['change_ids'];
		$planned  = $plan->change_ids;
		sort( $expected );
		sort( $planned );
		if ( $expected !== $planned ) {
			return new WP_Error( 'albert_changes_bad_token', __( 'This preview was for another conversation.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		return self::execute( $reverter, $plan, $expected );
	}

	/**
	 * Execute a plan, unless it reaches changes this user may not revert.
	 *
	 * @param Reverter        $reverter The reverter.
	 * @param RevertPlan      $plan     The plan.
	 * @param array<int, int> $ids      The changes asked for.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	private static function execute( Reverter $reverter, RevertPlan $plan, array $ids ) {
		$denied = self::denied( $plan, $ids );
		if ( $denied instanceof WP_Error ) {
			return $denied;
		}
		if ( ! self::scoped( $plan )['can']['revert'] ) {
			return new WP_Error( 'albert_changes_forbidden', (string) Reason::message( Reason::OTHERS_CHANGE ), [ 'status' => 403 ] );
		}

		$result = $reverter->execute( $plan, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			return self::scoped_error( $result );
		}

		// An undone create goes to the trash; the screen says it can still be brought back.
		$trashed = [];
		foreach ( $result->things as $key ) {
			$thing = Thing::from_key( $key );
			if ( $thing !== null && $thing->type === Thing::POST && get_post_status( (int) $thing->id ) === 'trash' ) {
				$trashed[] = $key;
			}
		}

		return rest_ensure_response( $result->to_array() + [ 'trashed' => $trashed ] );
	}

	/**
	 * The user whose own changes are all the current user may see, or 0 for everyone's.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public static function viewer_scope(): int {
		return current_user_can( self::SEE_ALL_CAPABILITY ) ? 0 : get_current_user_id();
	}

	/**
	 * Refuse a plan for changes that are another user's. The later changes
	 * it reaches are judged by {@see self::scoped()} instead, so the screen
	 * can say why it cannot run.
	 *
	 * @param RevertPlan      $plan The plan.
	 * @param array<int, int> $ids  The changes asked for.
	 *
	 * @return WP_Error|null
	 */
	private static function denied( RevertPlan $plan, array $ids ): ?WP_Error {
		$scope = self::viewer_scope();
		if ( $scope === 0 ) {
			return null;
		}

		foreach ( $plan->changes as $change ) {
			if ( in_array( (int) $change['id'], $ids, true ) && (int) ( $change['actor']['authorised_by']['id'] ?? $change['actor']['id'] ?? 0 ) !== $scope ) {
				return self::not_found();
			}
		}

		return null;
	}

	/**
	 * A plan as this user is shown it: one that also reaches another user's
	 * later change cannot be run by someone who sees only their own.
	 *
	 * @param RevertPlan $plan The plan.
	 *
	 * @return array<string, mixed>
	 */
	private static function scoped( RevertPlan $plan ): array {
		return self::scope( $plan->to_array() );
	}

	/**
	 * A plan that moved, as this user is shown it: the 409 carries the fresh
	 * plan, which never went through {@see self::scoped()}.
	 *
	 * @param WP_Error $error An error from planning or reverting.
	 *
	 * @return WP_Error
	 */
	private static function scoped_error( WP_Error $error ): WP_Error {
		$data = $error->get_error_data();
		if ( $error->get_error_code() !== 'albert_changes_plan_changed' || ! is_array( $data ) || ! is_array( $data['plan'] ?? null ) ) {
			return $error;
		}

		$data['plan'] = self::scope( $data['plan'] );

		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	/**
	 * Scope a plan's array form; see {@see self::scoped()}.
	 *
	 * @param array<string, mixed> $data {@see RevertPlan::to_array()}.
	 *
	 * @return array<string, mixed>
	 */
	private static function scope( array $data ): array {
		$scope = self::viewer_scope();

		$data['can']['message'] = Reason::message( $data['can']['reason'] ?? null );

		if ( $scope === 0 ) {
			return $data;
		}

		$others = [];
		foreach ( [ ...$data['changes'], ...$data['later'] ] as $change ) {
			if ( (int) ( $change['actor']['authorised_by']['id'] ?? $change['actor']['id'] ?? 0 ) !== $scope ) {
				$others[ (int) $change['id'] ] = true;
			}
		}

		if ( $others === [] ) {
			return $data;
		}

		$data['can'] = [
			'revert'  => false,
			'reason'  => Reason::OTHERS_CHANGE,
			'message' => Reason::message( Reason::OTHERS_CHANGE ),
		];

		// Another user's change: only that it exists and when, never who or what it wrote.
		foreach ( [ 'changes', 'later' ] as $list ) {
			$data[ $list ] = array_map(
				static fn( array $change ): array => isset( $others[ (int) $change['id'] ] ) ? [
					'id' => (int) $change['id'],
					'at' => $change['at'] ?? null,
				] : $change,
				$data[ $list ]
			);
		}
		$data['parts'] = array_map(
			static fn( array $part ): array => isset( $others[ (int) ( $part['change_id'] ?? 0 ) ] ) ? array_merge(
				$part,
				[
					'was' => null,
					'now' => null,
				]
			) : $part,
			$data['parts']
		);

		return $data;
	}

	/**
	 * The page as it is now and as it would be after reverting, for a post
	 * whose title or content the plan puts back. The HTML is for a sandboxed
	 * frame: `do_blocks()` through `wp_kses_post()`, no theme styles or scripts.
	 *
	 * @param RevertPlan $plan The plan.
	 *
	 * @return array<string, mixed>|null Null when the plan changes no post's title or content.
	 */
	private static function rendered( RevertPlan $plan ): ?array {
		foreach ( $plan->things as $key ) {
			$thing = Thing::from_key( $key );
			$post  = $thing !== null && $thing->type === Thing::POST ? get_post( (int) $thing->id ) : null;
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			$after = [
				'post_title'   => $post->post_title,
				'post_content' => $post->post_content,
			];
			$found = false;
			$parts = [];

			// Parts are planned against what earlier parts put back, so the last one per field holds the end state.
			foreach ( $plan->parts as $part ) {
				if ( $part['thing'] !== $key ) {
					continue;
				}
				foreach ( [ 'post_title', 'post_content' ] as $field ) {
					if ( is_array( $part['_values'] ?? null ) && array_key_exists( $field, $part['_values'] ) && is_string( $part['_values'][ $field ] ) ) {
						$after[ $field ] = $part['_values'][ $field ];
						$found           = true;
					}
				}
				if ( str_starts_with( (string) $part['key'], 'post:post_content' ) || $part['key'] === 'post:post_title' ) {
					$parts[] = RevertPlan::public_part( $part );
				}
			}

			if ( ! $found ) {
				continue;
			}

			return [
				'thing' => $key,
				'now'   => [
					'title' => $post->post_title,
					'html'  => self::render( $post, $post->post_content ),
				],
				'after' => [
					'title' => $after['post_title'],
					'html'  => self::render( $post, $after['post_content'] ),
				],
				'parts' => $parts,
			];
		}

		return null;
	}

	/**
	 * Post content as HTML, with the post as the global one so dynamic blocks
	 * render for it. A block that throws is left out rather than failing the
	 * whole preview.
	 *
	 * @param \WP_Post $subject The post.
	 * @param string   $content The content to render.
	 *
	 * @return string Passed through `wp_kses_post()`.
	 */
	private static function render( \WP_Post $subject, string $content ): string {
		global $post;

		$previous = $post;
		$post     = $subject; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Dynamic blocks read the global post; restored below.
		setup_postdata( $post );

		$html = '';
		try {
			foreach ( parse_blocks( $content ) as $block ) {
				try {
					$html .= render_block( $block );
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		} finally {
			$post = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring it.
			if ( $previous instanceof \WP_Post ) {
				setup_postdata( $previous );
			} else {
				wp_reset_postdata();
			}
		}

		return wp_kses_post( $html );
	}

	/**
	 * Whether one change on one thing comes back, from its planned parts.
	 *
	 * @param array<int, array<string, mixed>> $parts The parts.
	 *
	 * @return array{outcome: string, reason: string|null, message: string|null}
	 */
	private static function line_outcome( array $parts ): array {
		$outcomes = array_column( $parts, 'outcome' );
		$outcome  = match ( true ) {
			in_array( RevertPlan::BACK, $outcomes, true )   => RevertPlan::BACK,
			in_array( RevertPlan::CANNOT, $outcomes, true ) => RevertPlan::CANNOT,
			default                                         => RevertPlan::STAYS,
		};

		$reason = null;
		foreach ( $parts as $part ) {
			if ( $part['outcome'] === $outcome && $outcome !== RevertPlan::BACK ) {
				$reason = $part['reason'];
				break;
			}
		}

		return [
			'outcome' => $outcome,
			'reason'  => $reason,
			'message' => $parts === [] ? null : Reason::message( $reason ),
		];
	}

	/**
	 * The answer for a change this user may not see.
	 *
	 * @return WP_Error
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'albert_changes_not_found', __( 'There is no such change.', 'albert-ai-butler' ), [ 'status' => 404 ] );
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
