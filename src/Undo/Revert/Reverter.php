<?php
/**
 * Plans and executes reverts.
 *
 * @package Albert
 * @subpackage Undo\Revert
 * @since      1.7.0
 */

namespace Albert\Undo\Revert;

defined( 'ABSPATH' ) || exit;

use Albert\OAuth\Repositories\ClientRepository;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Undo\Entity;
use Albert\Undo\Handlers\Registry;
use Albert\Undo\Handlers\Reverts;
use Albert\Undo\Masking;
use Albert\Undo\Recorder;
use Albert\Undo\Snapshot;
use Albert\Undo\Storage\Repository;
use Albert\Undo\Thing;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;
use WP_Error;

/**
 * Takes an assistant's changes out again, part by part.
 *
 * A part comes back only when its live value is still exactly what the
 * change left; anything else stays, with the reason. Changes are planned
 * newest first against a virtual state, so an older change is checked
 * against what the newer ones in the same batch put back.
 *
 * Execute holds a lock on the things, claims the items with a conditional
 * update, plans again and refuses when the plan differs from the one the
 * caller saw, writes inside a transaction where the database allows it (and
 * otherwise puts back the steps already done when one fails), reads every
 * part back, and is itself recorded as a change.
 *
 * @api
 * @since 1.7.0
 */
final class Reverter {

	/**
	 * Most rounds of adding later changes to a batch.
	 *
	 * @var int
	 */
	private const MAX_LATER_ROUNDS = 10;

	/**
	 * How long a preview's token stays good, in seconds.
	 *
	 * @var int
	 */
	public const TOKEN_TTL = 600;

	/**
	 * Most differing fields a result names.
	 *
	 * @var int
	 */
	public const MAX_DIFFERENCES = 20;

	/**
	 * Write order: rows that must exist first, a trash last.
	 *
	 * @var array<string, int>
	 */
	private const ORDER = [
		Writer::POST_RECREATE  => 0,
		Writer::POST_FIELDS    => 1,
		Writer::TERM_FIELDS    => 1,
		Writer::COMMENT_FIELDS => 1,
		Writer::USER_FIELDS    => 1,
		Writer::OPTION         => 2,
		Writer::META_VALUES    => 2,
		Writer::TERMS          => 2,
		Writer::CUSTOM         => 2,
		Writer::POST_TRASH     => 3,
		Writer::COMMENT_TRASH  => 3,
		Writer::TERM_DELETE    => 3,
	];

	/**
	 * A draft's `post_date_gmt` while its date floats with every save.
	 *
	 * @var string
	 */
	private const FLOATING_DATE = '0000-00-00 00:00:00';

	/**
	 * Thing types an assistant may revert from chat: content only.
	 *
	 * @var array<int, string>
	 */
	private const ASSISTANT_THINGS = [ Thing::POST, Thing::TERM ];

	/**
	 * Post types and comment types WooCommerce keeps more records of than their
	 * rows: lookup tables, stock, order status transitions. Writing the rows
	 * back alone would leave them half reverted, so only a handler that claims
	 * them puts them back.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const HANDLER_ONLY = [
		Thing::POST    => [ 'product', 'product_variation', 'shop_order', 'shop_order_placehold', 'shop_order_refund', 'shop_coupon' ],
		Thing::COMMENT => [ 'order_note' ],
	];

	/**
	 * Journal storage.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Handlers, for custom entities.
	 *
	 * @var Registry
	 */
	private Registry $handlers;

	/**
	 * State reader.
	 *
	 * @var Snapshot
	 */
	private Snapshot $snapshot;

	/**
	 * Each entity's field hashes as read when planning, before the virtual
	 * state moved them: what execute expects to find right before it writes.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $observed = [];

	/**
	 * Change sources looked up while planning, by change id.
	 *
	 * @var array<int, string>
	 */
	private array $sources = [];

	/**
	 * Whether a revert of this request holds a transaction open.
	 *
	 * @var bool
	 */
	private static bool $in_transaction = false;

	/**
	 * Build a reverter.
	 *
	 * @param Repository|null $repository Storage; the current blog's by default.
	 */
	public function __construct( ?Repository $repository = null ) {
		$this->repository = $repository ?? new Repository();

		try {
			$this->handlers = Registry::load();
		} catch ( \Throwable $e ) {
			$this->handlers = new Registry();
		}

		$this->snapshot = new Snapshot( $this->handlers );
	}

	/**
	 * Plan reverting some changes on one thing.
	 *
	 * @param string           $thing_key  The thing (`post:47`).
	 * @param array<int, int>  $change_ids The changes; order does not matter.
	 * @param PlanOptions|null $options    How to plan.
	 *
	 * @return RevertPlan|WP_Error `albert_changes_not_found` or `albert_changes_wrong_thing`.
	 * @since 1.7.0
	 */
	public function plan( string $thing_key, array $change_ids, ?PlanOptions $options = null ) {
		$thing = Thing::from_key( $thing_key );
		if ( $thing === null ) {
			return self::error( 'albert_changes_not_found', __( 'There is no such thing in the change history.', 'albert-ai-butler' ), 404 );
		}

		foreach ( $change_ids as $change_id ) {
			if ( ! isset( $this->repository->change_things( (int) $change_id )[ $thing->hash() ] ) ) {
				return self::error( 'albert_changes_wrong_thing', __( 'That change did not touch this.', 'albert-ai-butler' ), 400 );
			}
		}

		return $this->plan_things( [ $thing ], $change_ids, $options ?? new PlanOptions() );
	}

	/**
	 * Plan reverting some changes on every thing they touched, newest first.
	 *
	 * @param array<int, int>  $change_ids The changes.
	 * @param PlanOptions|null $options    How to plan.
	 *
	 * @return RevertPlan|WP_Error
	 * @since 1.7.0
	 */
	public function plan_changes( array $change_ids, ?PlanOptions $options = null ) {
		$things = [];
		foreach ( $change_ids as $change_id ) {
			foreach ( $this->repository->change_things( (int) $change_id ) as $hash => $key ) {
				$thing = Thing::from_key( $key );
				if ( $thing !== null ) {
					$things[ $hash ] = $thing;
				}
			}
		}

		if ( $things === [] ) {
			return self::error( 'albert_changes_not_found', __( 'There is no such change.', 'albert-ai-butler' ), 404 );
		}

		return $this->plan_things( array_values( $things ), $change_ids, $options ?? new PlanOptions() );
	}

	/**
	 * A plan from a preview's token, checked against a fresh plan.
	 *
	 * @param string $token The token the preview carried.
	 *
	 * @return RevertPlan|WP_Error `albert_changes_plan_changed` (with the fresh plan) when the answer moved.
	 * @since 1.7.0
	 */
	public function plan_from_token( string $token ) {
		$data = self::unsign( $token );
		if ( $data === null ) {
			return self::error( 'albert_changes_bad_token', __( 'This preview has expired. Look again before reverting.', 'albert-ai-butler' ), 400 );
		}

		$options = new PlanOptions( (bool) $data['l'], true, (int) $data['u'], (bool) $data['a'] );
		$things  = array_values( array_filter( array_map( [ Thing::class, 'from_key' ], (array) $data['t'] ) ) );
		$fresh   = $this->plan_things( $things, array_map( 'intval', (array) $data['c'] ), $options );

		if ( is_wp_error( $fresh ) ) {
			return $fresh;
		}

		if ( ! hash_equals( (string) $data['d'], $fresh->digest() ) ) {
			return self::plan_changed( $fresh );
		}

		return $fresh;
	}

	/**
	 * Revert what a plan says comes back.
	 *
	 * @param RevertPlan $plan     A plan from {@see self::plan()}, {@see self::plan_changes()} or a token.
	 * @param int        $actor_id Who reverts.
	 *
	 * @return RevertResult|WP_Error `albert_changes_busy` (423), `albert_changes_plan_changed` (409), or 403.
	 * @since 1.7.0
	 */
	public function execute( RevertPlan $plan, int $actor_id ) {
		if ( ! $plan->can['revert'] ) {
			return self::error( 'albert_changes_forbidden', (string) Reason::message( Reason::NO_PERMISSION ), 403 );
		}

		$locks = self::lock_things( $plan->things );
		if ( $locks === null ) {
			return self::busy();
		}

		$claim = wp_generate_password( 32, false );

		try {
			$things  = array_values( array_filter( array_map( [ Thing::class, 'from_key' ], $plan->things ) ) );
			$options = new PlanOptions( $plan->options->include_later, true, $actor_id, $plan->options->assistant );
			$fresh   = $this->plan_things( $things, $plan->change_ids, $options );

			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			if ( ! hash_equals( $plan->digest(), $fresh->digest() ) ) {
				return self::plan_changed( $fresh );
			}
			// The plan given may have been made for someone else; the fresh one is the actor's.
			if ( ! $fresh->can['revert'] ) {
				return self::error( 'albert_changes_forbidden', (string) Reason::message( Reason::NO_PERMISSION ), 403 );
			}

			$items   = array_values( array_unique( array_map( 'intval', array_column( $fresh->parts, '_item' ) ) ) );
			$claimed = false;
			self::quietly(
				function () use ( $items, $claim, &$claimed ): void {
					$claimed = $this->repository->claim_items( $items, $claim );
				}
			);
			if ( ! $claimed ) {
				return self::busy();
			}

			$result = $this->write( $fresh, $actor_id );
		} finally {
			self::quietly( fn() => $this->repository->release_items( $claim ) );
			foreach ( $locks as $lock ) {
				self::unlock( $lock );
			}
		}

		try {
			/**
			 * Fires after every revert, a partial one included.
			 *
			 * @since 1.7.0
			 *
			 * @param RevertResult $result   What happened.
			 * @param int          $actor_id Who reverted.
			 */
			do_action( 'albert/changes/reverted', $result, $actor_id );
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		return $result;
	}

	/**
	 * Plan, adding later changes on the same parts when asked.
	 *
	 * @param array<int, Thing> $things     The things.
	 * @param array<int, int>   $change_ids The batch.
	 * @param PlanOptions       $options    How to plan.
	 *
	 * @return RevertPlan|WP_Error
	 */
	private function plan_things( array $things, array $change_ids, PlanOptions $options ) {
		$ids = array_values( array_unique( array_map( 'intval', $change_ids ) ) );

		for ( $round = 0; $round < self::MAX_LATER_ROUNDS; $round++ ) {
			$planned = $this->compute( $things, $ids, $options );
			if ( is_wp_error( $planned ) ) {
				return $planned;
			}

			if ( ! $options->include_later || $planned['later'] === [] ) {
				break;
			}

			$ids = array_values( array_unique( [ ...$ids, ...array_column( $planned['later'], 'id' ) ] ) );
		}

		$plan = new RevertPlan(
			array_map( static fn( Thing $thing ): string => $thing->key(), $things ),
			$planned['ids'],
			$planned['changes'],
			$planned['later'],
			$planned['parts'],
			$this->can( $things, $planned['parts'], $options ),
			$options
		);

		return $plan->with_token( self::sign( $plan ) );
	}

	/**
	 * One planning pass over a batch.
	 *
	 * @param array<int, Thing> $things  The things.
	 * @param array<int, int>   $ids     The batch.
	 * @param PlanOptions       $options How to plan.
	 *
	 * @return array{ids: array<int, int>, changes: array<int, array<string, mixed>>, later: array<int, array<string, mixed>>, parts: array<int, array<string, mixed>>}|WP_Error
	 */
	private function compute( array $things, array $ids, PlanOptions $options ) {
		if ( $ids === [] || $things === [] ) {
			return self::error( 'albert_changes_not_found', __( 'There is no such change.', 'albert-ai-butler' ), 404 );
		}

		rsort( $ids );

		$entries = [];
		foreach ( $ids as $id ) {
			$entry = $this->repository->entry( $id );
			if ( $entry === null ) {
				return self::error( 'albert_changes_not_found', __( 'There is no such change.', 'albert-ai-butler' ), 404 );
			}
			$entries[ $id ] = $entry;
		}

		$parts = [];
		$later = [];

		foreach ( $things as $thing ) {
			$items   = $this->repository->thing_items( $thing->hash(), $ids );
			$newer   = array_diff( $this->repository->thing_changes( $thing->hash(), min( $ids ) ), $ids );
			$after   = $newer === [] ? [] : $this->repository->thing_items( $thing->hash(), $newer );
			$virtual = [];

			$handler_only = self::handler_only( $thing, $items );

			foreach ( $ids as $id ) {
				$of_change = array_values( array_filter( $items, static fn( $item ) => (int) $item['change_id'] === $id ) );
				$planned   = [];

				foreach ( $of_change as $item ) {
					$unhandled = $handler_only ? $this->unhandled( $item, $thing ) : null;
					foreach ( $unhandled !== null ? [ $unhandled ] : $this->plan_item( $item, $entries[ $id ], $thing, $virtual, $after, $options ) as $part ) {
						if ( ( $part['_later'] ?? null ) !== null ) {
							$later[ (int) $part['_later'] ] = true;
						}
						$planned[] = $part;
					}
				}

				$parts = [ ...$parts, ...self::trashed_with_post( $planned ) ];
			}
		}

		foreach ( $ids as $id ) {
			$parts = [ ...$parts, ...self::unrecorded( $entries[ $id ], $things[0] ) ];
		}

		$later_ids = array_diff( array_keys( $later ), $ids );
		rsort( $later_ids );

		return [
			'ids'     => $ids,
			'changes' => array_map( fn( $id ) => $this->change_summary( $entries[ $id ] ), $ids ),
			'later'   => array_map( fn( $id ) => $this->change_summary( (array) $this->repository->entry( (int) $id ) ), $later_ids ),
			'parts'   => $parts,
		];
	}

	/**
	 * Whether a thing is one only a handler puts back: see {@see self::HANDLER_ONLY}.
	 *
	 * @param Thing                            $thing The thing.
	 * @param array<int, array<string, mixed>> $items Its items, for the type of one that is gone.
	 *
	 * @return bool
	 */
	private static function handler_only( Thing $thing, array $items ): bool {
		$types = self::HANDLER_ONLY[ $thing->type ] ?? [];
		if ( $types === [] ) {
			return false;
		}

		$column = $thing->type === Thing::POST ? 'post_type' : 'comment_type';
		$found  = [ $thing->type === Thing::POST ? get_post_type( (int) $thing->id ) : get_comment( (int) $thing->id )?->comment_type ];
		foreach ( $items as $item ) {
			$found[] = $item['before'][ $column ] ?? $item['partial'][ $column ] ?? null;
		}

		return array_intersect( $types, $found ) !== [];
	}

	/**
	 * The part of an item only a handler can put back, unless a handler claims it.
	 *
	 * @param array<string, mixed> $item  The item.
	 * @param Thing                $thing Its thing.
	 *
	 * @return array<string, mixed>|null Null when a handler claims it.
	 */
	private function unhandled( array $item, Thing $thing ): ?array {
		$entity = Entity::from_key( (string) $item['entity_type'], (string) $item['entity_key'], (int) $item['blog_id'] );
		if ( $entity === null || $this->handlers->claimant( $entity ) !== null ) {
			return null;
		}

		return array_merge(
			$this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Reason::NO_HANDLER ),
			[ 'detail' => __( 'WooCommerce keeps more records of this than Albert can write back, such as stock, lookup tables and order status. It needs a plugin that reverts WooCommerce data.', 'albert-ai-butler' ) ]
		);
	}

	/**
	 * The parts of one recorded item.
	 *
	 * @param array<string, mixed>             $item    The item row, before decoded.
	 * @param array<string, mixed>             $entry   Its change.
	 * @param Thing                            $thing   Its thing.
	 * @param array<string, mixed>             $virtual Live state by entity, as planned so far.
	 * @param array<int, array<string, mixed>> $after   Items of later changes on the thing, not in the batch.
	 * @param PlanOptions                      $options How to plan.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function plan_item( array $item, array $entry, Thing $thing, array &$virtual, array $after, PlanOptions $options ): array {
		$entity = Entity::from_key( (string) $item['entity_type'], (string) $item['entity_key'], (int) $item['blog_id'] );
		if ( $entity === null ) {
			return [];
		}

		$id = $entity->id();
		if ( ! array_key_exists( $id, $virtual ) ) {
			try {
				$virtual[ $id ]        = $this->snapshot->read( $entity );
				$this->observed[ $id ] = Recorder::field_hashes( Snapshot::comparable( $entity, $virtual[ $id ] ) );
			} catch ( \Throwable $e ) {
				return [ $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Recorder::REASON_RECORD_FAILED ) ];
			}
		}

		$live        = $virtual[ $id ];
		$live_hashes = Recorder::field_hashes( Snapshot::comparable( $entity, $live ) );
		$after_hash  = (array) json_decode( (string) $item['after_hashes'], true );
		$before      = is_array( $item['before'] ) ? $item['before'] : null;
		$operation   = (string) $item['operation'];

		if ( $entry['status'] === Recorder::STATUS_INTERRUPTED ) {
			return [ $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Recorder::REASON_INTERRUPTED ) ];
		}

		if ( $options->assistant && ! in_array( $thing->type, self::ASSISTANT_THINGS, true ) ) {
			return [ $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Reason::SCREEN_ONLY ) ];
		}

		if ( $operation === 'create' ) {
			return [ $this->plan_create( $item, $thing, $entity, $virtual, $live, $live_hashes, $after_hash, $after ) ];
		}

		// The revision holding the old content is gone: the other fields can still come back.
		$content_gone = $before === null && $operation === 'update' && is_array( $item['partial'] ?? null );
		if ( $content_gone ) {
			$before = $item['partial'];
		}

		if ( $before === null ) {
			return [ $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, self::lost_reason( $item, $entry ) ) ];
		}

		$before_hashes = Recorder::field_hashes( Snapshot::comparable( $entity, $before ) );

		if ( $operation === 'delete' ) {
			return [ $this->plan_delete( $item, $thing, $entity, $virtual, $live, $live_hashes, $before, $before_hashes, in_array( 'post_password', self::secrets( $entry ), true ) ) ];
		}

		if ( ! in_array( $entity->type, [ Entity::POST, Entity::COMMENT, Entity::USER ], true ) ) {
			$part = $this->compare( $item, $thing, $entity, null, $live_hashes, $before_hashes, $after_hash, $after );
			if ( $part['outcome'] === RevertPlan::BACK ) {
				$part['_op']     = self::whole_op( $entity );
				$part['_values'] = $before;
				$virtual[ $id ]  = $before;
			}
			return [ $this->preview( $part, $entity, null, $before, $live, $options ) ];
		}

		$parts = [];
		$op    = [
			Entity::POST    => Writer::POST_FIELDS,
			Entity::COMMENT => Writer::COMMENT_FIELDS,
			Entity::USER    => Writer::USER_FIELDS,
		][ $entity->type ];

		foreach ( $after_hash as $field => $hash ) {
			$field = (string) $field;
			if ( ( $before_hashes[ $field ] ?? null ) === $hash ) {
				continue;
			}

			if ( $field === 'post_content' && $content_gone ) {
				$parts[] = $this->part( $item, $thing, $entity, $field, RevertPlan::CANNOT, Reason::REVISION_GONE );
				continue;
			}

			if ( $field === 'post_content' && $entity->type === Entity::POST ) {
				$parts = [ ...$parts, ...$this->plan_content( $item, $thing, $entity, $virtual, $before, $live, $live_hashes, $before_hashes, $after_hash, $after ) ];
				continue;
			}

			$part = $this->compare( $item, $thing, $entity, $field, $live_hashes, $before_hashes, $after_hash, $after );
			if ( $part['outcome'] === RevertPlan::BACK ) {
				$part['_op']              = $op;
				$part['_values']          = [ $field => $before[ $field ] ?? null ];
				$virtual[ $id ][ $field ] = $before[ $field ] ?? null;
			}
			$parts[] = $this->preview( $part, $entity, $field, $before, $live, $options );
		}

		return $parts;
	}

	/**
	 * Plan undoing a create: a post or comment to the trash, meta, terms and
	 * options removed, a term deleted only while unused, an account never.
	 *
	 * @param array<string, mixed>             $item        The item.
	 * @param Thing                            $thing       Its thing.
	 * @param Entity                           $entity      The entity.
	 * @param array<string, mixed>             $virtual     Planned live state.
	 * @param array<string, mixed>|null        $live        Its live state.
	 * @param array<string, string>            $live_hashes Live field hashes.
	 * @param array<string, string>            $after_hash  What the change left.
	 * @param array<int, array<string, mixed>> $after       Later items.
	 *
	 * @return array<string, mixed>
	 */
	private function plan_create( array $item, Thing $thing, Entity $entity, array &$virtual, ?array $live, array $live_hashes, array $after_hash, array $after ): array {
		if ( $live === null ) {
			return $this->part( $item, $thing, $entity, null, RevertPlan::STAYS, Reason::ALREADY_BACK );
		}

		if ( $live_hashes !== $after_hash ) {
			$later = $this->later_on( $entity, null, $after_hash, $after );
			return array_merge( $this->part( $item, $thing, $entity, null, RevertPlan::STAYS, $later !== null ? Reason::LATER_CHANGE : Reason::CHANGED_SINCE ), [ '_later' => $later ] );
		}

		$id = $entity->id();

		switch ( $entity->type ) {
			case Entity::POST:
				if ( ! EMPTY_TRASH_DAYS || ( ( $live['post_type'] ?? '' ) === 'attachment' && ! ( defined( 'MEDIA_TRASH' ) && MEDIA_TRASH ) ) ) {
					return $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Reason::NO_TRASH );
				}
				$op                            = Writer::POST_TRASH;
				$virtual[ $id ]['post_status'] = 'trash';
				break;

			case Entity::META:
			case Entity::RELATIONSHIPS:
			case Entity::OPTION:
				$op             = self::whole_op( $entity );
				$virtual[ $id ] = null;
				break;

			case Entity::TERM:
				$term = get_term( (int) $entity->parts[0] );
				if ( $term instanceof \WP_Term && ( $term->count > 0 || get_term_children( $term->term_id, $term->taxonomy ) !== [] ) ) {
					return array_merge( $this->part( $item, $thing, $entity, null, RevertPlan::STAYS, Reason::CHANGED_SINCE ), [ 'detail' => __( 'It is in use now, so it stays.', 'albert-ai-butler' ) ] );
				}
				$op             = Writer::TERM_DELETE;
				$virtual[ $id ] = null;
				break;

			case Entity::COMMENT:
				if ( ! EMPTY_TRASH_DAYS ) {
					return $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Reason::NO_TRASH );
				}
				$op = Writer::COMMENT_TRASH;
				break;

			case Entity::USER:
				return array_merge( $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Reason::NO_PERMISSION ), [ 'detail' => __( 'Revert never removes an account. Remove it in Users if it should go.', 'albert-ai-butler' ) ] );

			default:
				return $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Reason::NO_HANDLER );
		}

		return array_merge(
			$this->part( $item, $thing, $entity, null, RevertPlan::BACK, null ),
			[
				'_op'     => $op,
				'_values' => null,
				'_expect' => md5( (string) wp_json_encode( $live_hashes ) ),
			]
		);
	}

	/**
	 * Plan bringing back what a change deleted, under the same id.
	 *
	 * @param array<string, mixed>      $item          The item.
	 * @param Thing                     $thing         Its thing.
	 * @param Entity                    $entity        The entity.
	 * @param array<string, mixed>      $virtual       Planned live state.
	 * @param array<string, mixed>|null $live          Its live state.
	 * @param array<string, string>     $live_hashes   Live field hashes.
	 * @param array<string, mixed>      $before        Its state before.
	 * @param array<string, string>     $before_hashes Before field hashes.
	 * @param bool                      $password_lost Whether the change dropped a post password Albert did not keep.
	 *
	 * @return array<string, mixed>
	 */
	private function plan_delete( array $item, Thing $thing, Entity $entity, array &$virtual, ?array $live, array $live_hashes, array $before, array $before_hashes, bool $password_lost ): array {
		if ( $live !== null ) {
			return $this->part( $item, $thing, $entity, null, RevertPlan::STAYS, $live_hashes === $before_hashes ? Reason::ALREADY_BACK : Reason::CHANGED_SINCE );
		}

		// The row would come back without its file.
		if ( $entity->type === Entity::POST && ( $before['post_type'] ?? '' ) === 'attachment' ) {
			return array_merge( $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Recorder::REASON_FILES ), [ 'detail' => __( 'The file was deleted with it. Upload it again in Media.', 'albert-ai-butler' ) ] );
		}

		// Passwords are never kept: a protected post must not come back public.
		$detail = null;
		if ( $entity->type === Entity::POST && $password_lost && in_array( $before['post_status'] ?? '', [ 'publish', 'future' ], true ) ) {
			$before['post_status'] = 'draft';
			$detail                = __( 'Its password is never kept, so it comes back as a draft. Set a password before you publish it again.', 'albert-ai-butler' );
		}

		$op = match ( $entity->type ) {
			Entity::POST                                         => Writer::POST_RECREATE,
			Entity::META, Entity::RELATIONSHIPS, Entity::OPTION => self::whole_op( $entity ),
			Entity::CUSTOM                                       => Writer::CUSTOM,
			default                                              => null,
		};

		if ( $op === null ) {
			return $this->part( $item, $thing, $entity, null, RevertPlan::CANNOT, Recorder::REASON_REMOVED );
		}

		$virtual[ $entity->id() ] = $before;

		return array_merge(
			$this->part( $item, $thing, $entity, null, RevertPlan::BACK, null ),
			[
				'detail'  => $detail,
				'_op'     => $op,
				'_values' => $before,
				'_expect' => 'absent',
			]
		);
	}

	/**
	 * Plan post content: whole when nothing moved since, else block by block.
	 *
	 * @param array<string, mixed>             $item          The item.
	 * @param Thing                            $thing         Its thing.
	 * @param Entity                           $entity        The post.
	 * @param array<string, mixed>             $virtual       Planned live state.
	 * @param array<string, mixed>             $before        The post before.
	 * @param array<string, mixed>|null        $live          The post now.
	 * @param array<string, string>            $live_hashes   Live field hashes.
	 * @param array<string, string>            $before_hashes Before field hashes.
	 * @param array<string, string>            $after_hash    What the change left.
	 * @param array<int, array<string, mixed>> $after         Later items.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function plan_content( array $item, Thing $thing, Entity $entity, array &$virtual, array $before, ?array $live, array $live_hashes, array $before_hashes, array $after_hash, array $after ): array {
		$field = 'post_content';
		$id    = $entity->id();

		$whole = $this->compare( $item, $thing, $entity, $field, $live_hashes, $before_hashes, $after_hash, $after );
		$tree  = is_string( $item['after_blocks'] ) ? json_decode( $item['after_blocks'], true ) : null;

		if ( $whole['outcome'] === RevertPlan::BACK ) {
			$virtual[ $id ][ $field ] = $before[ $field ];
			return [
				array_merge(
					$whole,
					[
						'_op'     => Writer::POST_FIELDS,
						'_values' => [ $field => $before[ $field ] ],
					]
				),
			];
		}

		// A later change of the content may have left this change's blocks alone: per block decides.
		if ( ! in_array( $whole['reason'], [ Reason::CHANGED_SINCE, Reason::LATER_CHANGE ], true ) || ! is_array( $tree ) || ! is_string( $live[ $field ] ?? null ) ) {
			return [ $whole ];
		}

		$planned = BlockPlanner::plan( (string) $before[ $field ], $tree, $live[ $field ] );
		$parts   = [];

		// No block-level difference to work with, or too rearranged to tell: the whole-content answer stands.
		if ( $planned['parts'] === [] || ( $whole['reason'] === Reason::LATER_CHANGE && in_array( Reason::BLOCKS_UNMATCHED, array_column( $planned['parts'], 'reason' ), true ) ) ) {
			return [ $whole ];
		}

		$by_later = in_array( Reason::CHANGED_SINCE, array_column( $planned['parts'], 'reason' ), true )
			? $this->later_blocks( $entity, (string) $before[ $field ], $tree, $after )
			: [];

		foreach ( $planned['parts'] as $block ) {
			$part  = array_merge( $this->part( $item, $thing, $entity, $field, $block['outcome'], $block['reason'] ), $block );
			$later = $block['reason'] === Reason::CHANGED_SINCE ? ( $by_later[ (string) $block['key'] ] ?? null ) : null;
			if ( $later !== null ) {
				$part['reason'] = Reason::LATER_CHANGE;
				$part['_later'] = $later;
			}
			if ( $part['outcome'] === RevertPlan::BACK && $planned['content'] !== null ) {
				$part['_op']     = Writer::POST_FIELDS;
				$part['_values'] = [ $field => $planned['content'] ];
				$part['_expect'] = $live_hashes[ $field ] ?? '';
			}
			$parts[] = $part;
		}

		if ( $planned['content'] !== null ) {
			$virtual[ $id ][ $field ] = $planned['content'];
		}

		return $parts;
	}

	/**
	 * Compare one field (or a whole entity) live against before and after.
	 *
	 * @param array<string, mixed>             $item          The item.
	 * @param Thing                            $thing         Its thing.
	 * @param Entity                           $entity        The entity.
	 * @param string|null                      $field         The field, or null for the whole entity.
	 * @param array<string, string>            $live_hashes   Live field hashes.
	 * @param array<string, string>            $before_hashes Before field hashes.
	 * @param array<string, string>            $after_hash    After field hashes.
	 * @param array<int, array<string, mixed>> $after         Later items.
	 *
	 * @return array<string, mixed>
	 */
	private function compare( array $item, Thing $thing, Entity $entity, ?string $field, array $live_hashes, array $before_hashes, array $after_hash, array $after ): array {
		$live   = $field === null ? $live_hashes : ( $live_hashes[ $field ] ?? null );
		$then   = $field === null ? $after_hash : ( $after_hash[ $field ] ?? null );
		$was    = $field === null ? $before_hashes : ( $before_hashes[ $field ] ?? null );
		$expect = md5( (string) wp_json_encode( $live ) );

		if ( $live === $then ) {
			return array_merge( $this->part( $item, $thing, $entity, $field, RevertPlan::BACK, null ), [ '_expect' => $expect ] );
		}

		if ( $live === $was ) {
			return array_merge( $this->part( $item, $thing, $entity, $field, RevertPlan::STAYS, Reason::ALREADY_BACK ), [ '_expect' => $expect ] );
		}

		$later = $this->later_on( $entity, $field, $after_hash, $after );

		return array_merge(
			$this->part( $item, $thing, $entity, $field, RevertPlan::STAYS, $later !== null ? Reason::LATER_CHANGE : Reason::CHANGED_SINCE ),
			[
				'_expect' => $expect,
				'_later'  => $later,
			]
		);
	}

	/**
	 * The later assistant change that started from what this change left and
	 * changed it, if any. A before-image holds the whole entity, so starting
	 * from it alone is true of every field the later change never touched.
	 *
	 * @param Entity                           $entity     The entity.
	 * @param string|null                      $field      The field, or null for the whole entity.
	 * @param array<string, string>            $after_hash What this change left.
	 * @param array<int, array<string, mixed>> $after      Later items on the thing.
	 *
	 * @return int|null The later change's id.
	 */
	private function later_on( Entity $entity, ?string $field, array $after_hash, array $after ): ?int {
		foreach ( $after as $later ) {
			if ( $later['entity_type'] !== $entity->type || $later['entity_key'] !== $entity->key() || $this->is_revert( (int) $later['change_id'] ) ) {
				continue;
			}

			$hashes = Recorder::field_hashes( Snapshot::comparable( $entity, is_array( $later['before'] ) ? $later['before'] : null ) );
			$then   = $field === null ? $hashes : ( $hashes[ $field ] ?? null );
			$was    = $field === null ? $after_hash : ( $after_hash[ $field ] ?? null );
			$left   = is_string( $later['after_hashes'] ?? null ) ? json_decode( $later['after_hashes'], true ) : null;
			$now    = ! is_array( $left ) ? null : ( $field === null ? $left : ( $left[ $field ] ?? null ) );

			// Unknown after-hashes (erased) count as changed, as before.
			if ( $then === $was && ( ! is_array( $left ) || $now !== $then ) ) {
				return (int) $later['change_id'];
			}
		}

		return null;
	}

	/**
	 * Which later assistant change changed each block this change left.
	 *
	 * {@see self::later_on()} needs the whole content as this change left it,
	 * so a person's edit to another block in between would make an assistant's
	 * later edit of this block read as someone else's. Per block instead: the
	 * newest later change that started with the block as this change left it,
	 * and left it otherwise, changed it. Each later change is planned once.
	 *
	 * @param Entity                           $entity The post.
	 * @param string                           $before The content before this change.
	 * @param array<int, mixed>                $tree   The block tree this change left.
	 * @param array<int, array<string, mixed>> $after  Later items on the thing.
	 *
	 * @return array<string, int> Block part key => the later change's id.
	 */
	private function later_blocks( Entity $entity, string $before, array $tree, array $after ): array {
		$found = [];

		foreach ( array_reverse( $after ) as $later ) {
			$started = is_array( $later['before'] ?? null ) ? ( $later['before']['post_content'] ?? null ) : null;
			$left    = is_string( $later['after_blocks'] ?? null ) ? json_decode( $later['after_blocks'], true ) : null;
			if ( $later['entity_type'] !== $entity->type || $later['entity_key'] !== $entity->key() || ! is_string( $started ) || ! is_array( $left ) || $this->is_revert( (int) $later['change_id'] ) ) {
				continue;
			}

			$at_start = BlockPlanner::intact( $before, $tree, BlockPlanner::hashes( $started ) );
			$at_end   = BlockPlanner::intact( $before, $tree, array_map( static fn( $node ): string => (string) $node[1], $left ) );
			foreach ( $at_start as $key => $intact ) {
				if ( $intact && ! ( $at_end[ $key ] ?? false ) && ! isset( $found[ $key ] ) ) {
					$found[ $key ] = (int) $later['change_id'];
				}
			}
		}

		return $found;
	}

	/**
	 * Whether a change is a revert: it takes changes back, it does not build on them.
	 *
	 * @param int $change_id The change.
	 *
	 * @return bool
	 */
	private function is_revert( int $change_id ): bool {
		if ( ! array_key_exists( $change_id, $this->sources ) ) {
			$this->sources[ $change_id ] = (string) ( $this->repository->entry( $change_id )['source'] ?? '' );
		}

		return $this->sources[ $change_id ] === WindowContext::SOURCE_REVERT;
	}

	/**
	 * Children created with a post that goes to the trash go with it: no write of their own.
	 *
	 * @param array<int, array<string, mixed>> $parts One change's parts on one thing.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function trashed_with_post( array $parts ): array {
		if ( ! in_array( Writer::POST_TRASH, array_column( $parts, '_op' ), true ) ) {
			return $parts;
		}

		foreach ( $parts as $i => $part ) {
			if ( ( $part['_op'] ?? null ) !== Writer::POST_TRASH && ( $part['_operation'] ?? '' ) === 'create' && $part['outcome'] === RevertPlan::BACK ) {
				$parts[ $i ]['_op']      = null;
				$parts[ $i ]['_covered'] = true;
				$parts[ $i ]['detail']   = __( 'Goes to the trash with it.', 'albert-ai-butler' );
			}
		}

		return $parts;
	}

	/**
	 * The names a change lists as secrets it did not keep.
	 *
	 * @param array<string, mixed> $entry The change.
	 *
	 * @return array<int, string>
	 */
	private static function secrets( array $entry ): array {
		$effects = is_string( $entry['effects'] ?? null ) ? json_decode( $entry['effects'], true ) : null;

		return array_map( 'strval', (array) ( $effects['secrets'] ?? [] ) );
	}

	/**
	 * Lines a change could not record, as parts that cannot come back.
	 *
	 * @param array<string, mixed> $entry The change.
	 * @param Thing                $thing The thing the plan is for.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function unrecorded( array $entry, Thing $thing ): array {
		$coverage = is_string( $entry['coverage'] ?? null ) ? json_decode( $entry['coverage'], true ) : null;
		$parts    = [];

		foreach ( (array) ( $coverage['not_recorded'] ?? [] ) as $line ) {
			$parts[] = [
				'thing'     => $thing->key(),
				'key'       => 'unrecorded:' . (string) ( $line['what'] ?? '' ),
				'kind'      => 'unrecorded',
				'label'     => (string) ( $line['what'] ?? '' ) === Recorder::WHOLE_CALL ? __( 'Everything this change did', 'albert-ai-butler' ) : (string) ( $line['what'] ?? '' ),
				'change_id' => (int) $entry['id'],
				'outcome'   => RevertPlan::CANNOT,
				'reason'    => (string) ( $line['reason'] ?? Recorder::REASON_OTHER_TABLE ),
				'detail'    => null,
				'block'     => null,
				'was'       => null,
				'now'       => null,
			];
		}

		return $parts;
	}

	/**
	 * A part's common shape.
	 *
	 * @param array<string, mixed> $item    The item.
	 * @param Thing                $thing   Its thing.
	 * @param Entity               $entity  The entity.
	 * @param string|null          $field   The field, or null.
	 * @param string               $outcome back, stays or cannot.
	 * @param string|null          $reason  Why, unless back.
	 *
	 * @return array<string, mixed>
	 */
	private function part( array $item, Thing $thing, Entity $entity, ?string $field, string $outcome, ?string $reason ): array {
		return [
			'thing'      => $thing->key(),
			'key'        => self::part_key( $entity, $field ),
			'kind'       => self::kind( $entity ),
			'label'      => Labels::part( $entity, $field, (string) $item['operation'] ),
			'change_id'  => (int) $item['change_id'],
			'outcome'    => $outcome,
			'reason'     => $reason,
			'detail'     => null,
			'block'      => null,
			'was'        => null,
			'now'        => null,
			'_item'      => (int) $item['id'],
			'_entity'    => $entity,
			'_operation' => (string) $item['operation'],
			'_op'        => null,
			'_live'      => $this->observed[ $entity->id() ] ?? [],
		];
	}

	/**
	 * Add short was/now previews to a field part.
	 *
	 * @param array<string, mixed>      $part    The part.
	 * @param Entity                    $entity  The entity.
	 * @param string|null               $field   The field.
	 * @param array<string, mixed>|null $before  Before state.
	 * @param array<string, mixed>|null $live    Live state.
	 * @param PlanOptions               $options How to plan.
	 *
	 * @return array<string, mixed>
	 */
	private function preview( array $part, Entity $entity, ?string $field, ?array $before, ?array $live, PlanOptions $options ): array {
		if ( ! $options->with_preview ) {
			return $part;
		}

		$was = Snapshot::comparable( $entity, $before );
		$now = Snapshot::comparable( $entity, $live );

		$part['was'] = $was === null ? null : Masking::text( $entity, $field, \Albert\Undo\Preview::text( $field === null ? self::whole_value( $was ) : ( $was[ $field ] ?? null ) ), $options->assistant );
		$part['now'] = $now === null ? null : Masking::text( $entity, $field, \Albert\Undo\Preview::text( $field === null ? self::whole_value( $now ) : ( $now[ $field ] ?? null ) ), $options->assistant );

		return $part;
	}

	/**
	 * The readable value of a whole-entity state.
	 *
	 * @param array<string, mixed> $state The comparable state.
	 *
	 * @return mixed
	 */
	private static function whole_value( array $state ) {
		return $state['values'] ?? $state['option_value'] ?? $state['name'] ?? $state;
	}

	/**
	 * A part's key: `post:post_title`, `meta:_thumbnail_id`, `terms:category`.
	 *
	 * @param Entity      $entity The entity.
	 * @param string|null $field  The field.
	 *
	 * @return string
	 */
	private static function part_key( Entity $entity, ?string $field ): string {
		return match ( $entity->type ) {
			Entity::META          => 'meta:' . ( $entity->parts[2] ?? '' ),
			Entity::RELATIONSHIPS => 'terms:' . ( $entity->parts[1] ?? '' ),
			Entity::CUSTOM        => 'custom:' . $entity->key(),
			default               => $entity->type . ':' . ( $field ?? $entity->key() ),
		};
	}

	/**
	 * A part's kind.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return string
	 */
	private static function kind( Entity $entity ): string {
		return match ( $entity->type ) {
			Entity::META          => 'meta',
			Entity::RELATIONSHIPS => 'terms',
			Entity::CUSTOM        => 'custom',
			default               => 'field',
		};
	}

	/**
	 * The write that puts a whole entity back.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return string
	 */
	private static function whole_op( Entity $entity ): string {
		return match ( $entity->type ) {
			Entity::META          => Writer::META_VALUES,
			Entity::RELATIONSHIPS => Writer::TERMS,
			Entity::OPTION        => Writer::OPTION,
			Entity::TERM          => Writer::TERM_FIELDS,
			default               => Writer::CUSTOM,
		};
	}

	/**
	 * Why an item has no before state.
	 *
	 * @param array<string, mixed> $item  The item.
	 * @param array<string, mixed> $entry Its change.
	 *
	 * @return string
	 */
	private static function lost_reason( array $item, array $entry ): string {
		return match ( $item['pruned'] ) {
			'age', Repository::SUPERSEDED => Reason::EXPIRED,
			Repository::REVISION_GONE    => Reason::REVISION_GONE,
			Repository::ERASED           => Reason::ERASED,
			default                      => is_string( $entry['reason'] ) && $entry['reason'] !== '' ? $entry['reason'] : Recorder::REASON_RECORD_FAILED,
		};
	}

	/**
	 * Whether the actor may revert each thing, as they could change it directly.
	 *
	 * @param array<int, Thing>                $things  The things.
	 * @param array<int, array<string, mixed>> $parts   The parts.
	 * @param PlanOptions                      $options How to plan.
	 *
	 * @return array{revert: bool, reason: string|null}
	 */
	private function can( array $things, array $parts, PlanOptions $options ): array {
		$user_id = $options->actor_id > 0 ? $options->actor_id : get_current_user_id();

		foreach ( $things as $thing ) {
			if ( ! $this->may_revert( $thing, $parts, $user_id ) ) {
				return [
					'revert' => false,
					'reason' => Reason::NO_PERMISSION,
				];
			}
		}

		return [
			'revert' => $user_id > 0,
			'reason' => $user_id > 0 ? null : Reason::NO_PERMISSION,
		];
	}

	/**
	 * Whether a user may revert one thing.
	 *
	 * @param Thing                            $thing   The thing.
	 * @param array<int, array<string, mixed>> $parts   The parts.
	 * @param int                              $user_id The user.
	 *
	 * @return bool
	 */
	private function may_revert( Thing $thing, array $parts, int $user_id ): bool {
		$id = (int) $thing->id;

		$allowed = match ( $thing->type ) {
			Thing::POST    => get_post( $id ) === null ? self::may_recreate( $thing, $parts, $user_id ) : user_can( $user_id, 'edit_post', $id ),
			Thing::TERM    => get_term( $id ) instanceof \WP_Term ? user_can( $user_id, 'edit_term', $id ) : user_can( $user_id, 'manage_categories' ),
			Thing::USER    => user_can( $user_id, 'edit_user', $id ) && ( ! self::touches_roles( $thing, $parts ) || user_can( $user_id, 'promote_users' ) ),
			Thing::COMMENT => user_can( $user_id, 'edit_comment', $id ),
			Thing::OPTION  => user_can( $user_id, 'manage_options' ),
			default        => $this->handler_allows( $thing, $user_id ),
		};

		if ( ! $allowed ) {
			return false;
		}

		/**
		 * Filters an extra capability needed to revert a thing, on top of the
		 * per-thing check. Empty for none.
		 *
		 * @since 1.7.0
		 *
		 * @param string $capability The capability.
		 * @param Thing  $thing      The thing.
		 * @param int    $user_id    The user.
		 */
		$extra = apply_filters( 'albert/changes/revert_capability', '', $thing, $user_id );

		return ! is_string( $extra ) || $extra === '' || user_can( $user_id, $extra );
	}

	/**
	 * Whether a user may bring back a deleted post: create posts of its type,
	 * and publish them when it comes back published.
	 *
	 * @param Thing                            $thing   The post.
	 * @param array<int, array<string, mixed>> $parts   The parts.
	 * @param int                              $user_id The user.
	 *
	 * @return bool
	 */
	private static function may_recreate( Thing $thing, array $parts, int $user_id ): bool {
		foreach ( $parts as $part ) {
			if ( $part['thing'] !== $thing->key() || ( $part['_op'] ?? null ) !== Writer::POST_RECREATE ) {
				continue;
			}

			$type = get_post_type_object( (string) ( $part['_values']['post_type'] ?? '' ) );
			if ( $type === null ) {
				return false;
			}

			$caps = [ (string) $type->cap->create_posts ];
			if ( in_array( (string) ( $part['_values']['post_status'] ?? '' ), [ 'publish', 'future', 'private' ], true ) ) {
				$caps[] = (string) $type->cap->publish_posts;
			}

			foreach ( $caps as $cap ) {
				if ( ! user_can( $user_id, $cap ) ) {
					return false;
				}
			}

			return true;
		}

		return user_can( $user_id, 'edit_posts' );
	}

	/**
	 * Whether a plan writes a user's roles.
	 *
	 * @param Thing                            $thing The thing.
	 * @param array<int, array<string, mixed>> $parts The parts.
	 *
	 * @return bool
	 */
	private static function touches_roles( Thing $thing, array $parts ): bool {
		foreach ( $parts as $part ) {
			if ( $part['thing'] === $thing->key() && str_ends_with( (string) $part['key'], 'capabilities' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a custom thing's handler lets a user revert it.
	 *
	 * @param Thing $thing   The thing.
	 * @param int   $user_id The user.
	 *
	 * @return bool
	 */
	private function handler_allows( Thing $thing, int $user_id ): bool {
		[ $handler_id, $key ] = array_pad( explode( ':', $thing->id, 2 ), 2, '' );
		$handler              = $this->handlers->get( $handler_id );

		try {
			return $handler instanceof Reverts && $handler->can_revert( $key, $user_id );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Write a plan's `back` parts, put back what was done when a step fails,
	 * and read everything back.
	 *
	 * @param RevertPlan $plan     A fresh plan.
	 * @param int        $actor_id Who reverts.
	 *
	 * @return RevertResult
	 */
	private function write( RevertPlan $plan, int $actor_id ): RevertResult {
		$groups = self::groups( $plan->parts );
		$writer = new Writer( $this->handlers );

		$own_window = Window::recorder() === null;
		if ( $own_window ) {
			Window::open( new WindowContext( WindowContext::SOURCE_REVERT, $plan->options->assistant ? 'albert/revert-change' : 'albert/changes', $actor_id, (string) ( ConnectionContext::client_id() ?? '' ), ConnectionContext::client_name() ) );
		}

		$failure  = null;
		$done     = [];
		$moved    = [];
		$written  = [];
		$floating = [];
		$notes    = [];
		$atomic   = self::begin();

		try {
			foreach ( $groups as $group ) {
				$entity = $group['entity'];
				// Locked inside a transaction: a plain read would see the
				// transaction's snapshot and miss another request's save.
				$pre = $this->snapshot->read( $entity, $atomic );

				// Compare and set: a person who saved since the plan keeps their
				// edit. An earlier write of this revert is what is expected now.
				if ( Recorder::field_hashes( Snapshot::comparable( $entity, $pre ) ) !== ( $written[ $entity->id() ] ?? $group['expect'] ) ) {
					$moved[ self::group_key( $entity, $group['op'] ) ] = true;
					continue;
				}

				$note = [];
				if ( $group['op'] === Writer::POST_FIELDS && array_intersect_key( (array) $group['values'], array_flip( [ 'post_title', 'post_content', 'post_excerpt' ] ) ) !== [] ) {
					// A recovery point: the state just before the revert, as a revision.
					$note = self::recovery_point( (int) $entity->parts[0] );
				}

				$result = $writer->write( $entity, $group['op'], $group['values'], $group['expect'] );
				if ( is_wp_error( $result ) ) {
					$failure = $result;
					break;
				}
				$notes += $note;

				if ( $entity->type === Entity::POST && ( $pre['post_date_gmt'] ?? null ) === self::FLOATING_DATE ) {
					$floating[ $entity->id() ] = true;
				}

				$done[]                   = [ $entity, $group['op'], $pre, $group['values'] ];
				$written[ $entity->id() ] = Recorder::field_hashes( Snapshot::comparable( $entity, $this->snapshot->read( $entity, $atomic ) ) );
			}
		} catch ( \Throwable $e ) {
			$failure = new WP_Error( 'albert_changes_write_failed', $e->getMessage() );
		}

		if ( $failure === null && $atomic && ! self::end( 'COMMIT' ) ) {
			$failure = new WP_Error( 'albert_changes_commit_failed', __( 'The database did not save the revert.', 'albert-ai-butler' ) );
		}

		$stayed = $failure !== null ? self::roll_back( $atomic, $writer, $done ) : [];
		$parts  = self::moved( $plan->parts, $moved );

		if ( $failure === null ) {
			Window::recorder()?->reverting( self::reverts( $parts ) );
		} elseif ( $stayed !== [] ) {
			Window::recorder()?->reverting( self::reverts( self::only( $parts, $stayed ) ) );
		}

		$change_id = $own_window ? Window::close() : null;

		if ( $failure !== null ) {
			return self::failed( $plan, $parts, $stayed, $failure, $change_id );
		}

		$groups = array_values( array_filter( $groups, static fn( array $group ): bool => ! isset( $moved[ self::group_key( $group['entity'], $group['op'] ) ] ) ) );

		[ $parts, $differences ] = $this->verify( $parts, $groups, $floating );

		return new RevertResult( $plan->things, $parts, $differences === [], $change_id, array_slice( $differences, 0, self::MAX_DIFFERENCES ), [], array_values( $notes ) );
	}

	/**
	 * Save the post as it is now as a revision, so the revert itself can be
	 * undone from the revisions screen.
	 *
	 * When revisions are off for the post there is none, and the owner should
	 * know: undoing the revert then needs Albert's own record of it. The
	 * caller keeps the note only once the write happened.
	 *
	 * @param int $post_id The post.
	 *
	 * @return array<string, array{code: string, message: string}> A note keyed by its code, or none.
	 */
	private static function recovery_point( int $post_id ): array {
		$post = get_post( $post_id );
		if ( $post === null ) {
			return [];
		}

		if ( wp_revisions_enabled( $post ) ) {
			// Null when the latest revision already holds this state: that one is the recovery point.
			wp_save_post_revision( $post_id );
			return [];
		}

		return [
			RevertResult::NO_RECOVERY_REVISION => [
				'code'    => RevertResult::NO_RECOVERY_REVISION,
				'message' => __( 'Revisions are off for this post, so there is no recovery revision.', 'albert-ai-butler' ),
			],
		];
	}

	/**
	 * Parts whose write found its entity changed between planning and writing stay.
	 *
	 * @param array<int, array<string, mixed>> $parts The parts.
	 * @param array<string, true>              $moved Group keys of the writes skipped.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function moved( array $parts, array $moved ): array {
		if ( $moved === [] ) {
			return $parts;
		}

		$entities = array_fill_keys( array_map( static fn( string $key ): string => substr( $key, 0, (int) strrpos( $key, '|' ) ), array_keys( $moved ) ), true );

		foreach ( $parts as $i => $part ) {
			if ( $part['outcome'] !== RevertPlan::BACK || ! ( $part['_entity'] instanceof Entity ) ) {
				continue;
			}

			// A part without a write of its own goes with its entity.
			$skipped = is_string( $part['_op'] ?? null ) ? isset( $moved[ self::group_key( $part['_entity'], $part['_op'] ) ] ) : isset( $entities[ $part['_entity']->id() ] );
			if ( $skipped ) {
				$parts[ $i ]['outcome'] = RevertPlan::STAYS;
				$parts[ $i ]['reason']  = Reason::CHANGED_SINCE;
				$parts[ $i ]['detail']  = __( 'Changed while reverting, so it stays as it is now.', 'albert-ai-butler' );
			}
		}

		return $parts;
	}

	/**
	 * The `back` parts of some entities.
	 *
	 * @param array<int, array<string, mixed>> $parts      The parts.
	 * @param array<int, string>               $entity_ids The entities.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function only( array $parts, array $entity_ids ): array {
		return array_values( array_filter( $parts, static fn( array $part ): bool => $part['_entity'] instanceof Entity && in_array( $part['_entity']->id(), $entity_ids, true ) ) );
	}

	/**
	 * The result of a revert whose writes failed: nothing claims to be back,
	 * except a step that could not be undone, which stays written and is said so.
	 *
	 * @param RevertPlan                       $plan      The plan.
	 * @param array<int, array<string, mixed>> $parts     Its parts.
	 * @param array<int, string>               $stayed    Entities whose step stayed written.
	 * @param WP_Error                         $failure   What failed.
	 * @param int|null                         $change_id The revert's change.
	 *
	 * @return RevertResult
	 */
	private static function failed( RevertPlan $plan, array $parts, array $stayed, WP_Error $failure, ?int $change_id ): RevertResult {
		$errors = [
			[
				'code'    => (string) $failure->get_error_code(),
				'message' => $failure->get_error_message(),
			],
		];
		$kept   = [];

		foreach ( $parts as $i => $part ) {
			if ( $part['outcome'] !== RevertPlan::BACK ) {
				continue;
			}

			if ( $part['_entity'] instanceof Entity && in_array( $part['_entity']->id(), $stayed, true ) ) {
				$parts[ $i ]['detail'] = __( 'Written, and could not be undone when a later step failed. Check it.', 'albert-ai-butler' );
				$kept[]                = (string) $part['key'];
				continue;
			}

			$parts[ $i ]['outcome'] = RevertPlan::CANNOT;
			$parts[ $i ]['reason']  = Reason::WRITE_FAILED;
		}

		if ( $kept !== [] ) {
			$errors[] = [
				'code'    => 'albert_changes_put_back_failed',
				/* translators: %s: comma-separated part keys. */
				'message' => sprintf( __( 'These stayed written and could not be undone: %s.', 'albert-ai-butler' ), implode( ', ', $kept ) ),
			];
		}

		return new RevertResult( $plan->things, $parts, false, $change_id, $kept, $errors );
	}

	/**
	 * Read every written entity back; a part that did not come back is
	 * `cannot`, `verify_failed`, with the fields named.
	 *
	 * @param array<int, array<string, mixed>> $parts    The plan's parts.
	 * @param array<int, array<string, mixed>> $groups   The writes.
	 * @param array<string, true>              $floating Posts whose date floated when written: a draft's date is
	 *                                                   refilled with the current second on every save, the
	 *                                                   revert's own trash step included, so it is not checked.
	 *
	 * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>}
	 */
	private function verify( array $parts, array $groups, array $floating = [] ): array {
		$differences = [];
		$failed      = [];

		foreach ( $groups as $group ) {
			$entity = $group['entity'];
			$wrong  = self::differences( $entity, $group['op'], $group['values'], $this->snapshot->read( $entity ) );
			if ( isset( $floating[ $entity->id() ] ) ) {
				$wrong = array_values( array_diff( $wrong, [ 'post_date', 'post_date_gmt' ] ) );
			}

			foreach ( $wrong as $field ) {
				$differences[] = self::part_key( $entity, $field );
			}
			if ( $wrong !== [] ) {
				$failed[ $entity->id() ] = $wrong;
			}
		}

		foreach ( $parts as $i => $part ) {
			if ( $part['outcome'] !== RevertPlan::BACK || ! ( $part['_entity'] instanceof Entity ) ) {
				continue;
			}

			// A part planned back with nothing written for it must never pass for back.
			if ( ! is_string( $part['_op'] ?? null ) && empty( $part['_covered'] ) ) {
				$failed[ $part['_entity']->id() ] = [ (string) $part['key'] ];
				$differences[]                    = (string) $part['key'];
			}

			if ( ! isset( $failed[ $part['_entity']->id() ] ) ) {
				continue;
			}

			$parts[ $i ]['outcome'] = RevertPlan::CANNOT;
			$parts[ $i ]['reason']  = Reason::VERIFY_FAILED;
			/* translators: %s: comma-separated field names. */
			$parts[ $i ]['detail'] = sprintf( __( 'Written, but these did not read back as they were: %s.', 'albert-ai-butler' ), implode( ', ', array_slice( $failed[ $part['_entity']->id() ], 0, self::MAX_DIFFERENCES ) ) );
		}

		return [ $parts, array_values( array_unique( $differences ) ) ];
	}

	/**
	 * Fields of an entity that do not read back as written.
	 *
	 * @param Entity                    $entity The entity.
	 * @param string                    $op     The write.
	 * @param array<string, mixed>|null $values What was written.
	 * @param array<string, mixed>|null $now    The entity now.
	 *
	 * @return array<int, string>
	 */
	private static function differences( Entity $entity, string $op, ?array $values, ?array $now ): array {
		switch ( $op ) {
			case Writer::POST_TRASH:
				return ( $now['post_status'] ?? null ) === 'trash' ? [] : [ 'post_status' ];

			case Writer::COMMENT_TRASH:
				return ( $now['comment_approved'] ?? null ) === 'trash' ? [] : [ 'comment_approved' ];

			case Writer::TERM_DELETE:
				return $now === null ? [] : [ 'term_id' ];

			case Writer::TERMS:
				$want = array_map( 'intval', array_column( (array) ( $values['terms'] ?? [] ), 'term_taxonomy_id' ) );
				$have = array_map( 'intval', array_column( (array) ( $now['terms'] ?? [] ), 'term_taxonomy_id' ) );
				sort( $want );
				sort( $have );
				return $want === $have ? [] : [ 'terms' ];
		}

		if ( $values === null ) {
			return $now === null ? [] : [ 'exists' ];
		}

		$want  = Recorder::field_hashes( Snapshot::comparable( $entity, $values ) );
		$have  = Recorder::field_hashes( Snapshot::comparable( $entity, $now ) );
		$wrong = [];

		// Only what was written is checked: a write of one field leaves the others as they are.
		foreach ( $want as $field => $hash ) {
			if ( in_array( $field, [ 'ID', 'post_modified', 'post_modified_gmt', 'meta_id' ], true ) ) {
				continue;
			}
			if ( $op === Writer::OPTION && $field === 'autoload' ) {
				continue;
			}
			if ( ( $have[ $field ] ?? null ) !== $hash ) {
				$wrong[] = (string) $field;
			}
		}

		return $wrong;
	}

	/**
	 * The writes of a plan, one per entity and write, in a safe order.
	 *
	 * @param array<int, array<string, mixed>> $parts The plan's parts.
	 *
	 * @return array<int, array{entity: Entity, op: string, values: array<string, mixed>|null, expect: array<string, string>}>
	 */
	private static function groups( array $parts ): array {
		$groups = [];

		foreach ( $parts as $part ) {
			if ( $part['outcome'] !== RevertPlan::BACK || ! is_string( $part['_op'] ?? null ) || ! ( $part['_entity'] instanceof Entity ) ) {
				continue;
			}

			$key = self::group_key( $part['_entity'], $part['_op'] );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [
					'entity' => $part['_entity'],
					'op'     => $part['_op'],
					'values' => $part['_values'],
					'expect' => (array) ( $part['_live'] ?? [] ),
				];
				continue;
			}

			// Planned newest first, so an older change's value is the one that stays.
			$groups[ $key ]['values'] = is_array( $part['_values'] ) && is_array( $groups[ $key ]['values'] ) && in_array( $part['_op'], [ Writer::POST_FIELDS, Writer::COMMENT_FIELDS, Writer::USER_FIELDS ], true )
				? array_merge( $groups[ $key ]['values'], $part['_values'] )
				: $part['_values'];
		}

		$groups = array_values( $groups );
		usort( $groups, static fn( $a, $b ) => self::ORDER[ $a['op'] ] <=> self::ORDER[ $b['op'] ] );

		return $groups;
	}

	/**
	 * One write's key: an entity and what is written to it.
	 *
	 * @param Entity $entity The entity.
	 * @param string $op     One of the Writer constants.
	 *
	 * @return string
	 */
	private static function group_key( Entity $entity, string $op ): string {
		return $entity->id() . '|' . $op;
	}

	/**
	 * What a plan takes back, per change: `[ { change_id, parts } ]`.
	 *
	 * @param array<int, array<string, mixed>> $parts The parts.
	 *
	 * @return array<int, array{change_id: int, parts: array<int, string>}>
	 */
	private static function reverts( array $parts ): array {
		$by = [];
		foreach ( $parts as $part ) {
			if ( $part['outcome'] === RevertPlan::BACK ) {
				$by[ (int) $part['change_id'] ][] = $part['thing'] . '|' . $part['key'];
			}
		}

		$reverts = [];
		foreach ( $by as $change_id => $keys ) {
			$reverts[] = [
				'change_id' => $change_id,
				'parts'     => array_values( array_unique( $keys ) ),
			];
		}

		return $reverts;
	}

	/**
	 * A change as plans list it.
	 *
	 * @param array<string, mixed> $entry The change.
	 *
	 * @return array<string, mixed>
	 */
	private function change_summary( array $entry ): array {
		return [
			'id'      => (int) ( $entry['id'] ?? 0 ),
			'at'      => isset( $entry['created_at'] ) ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $entry['created_at'] . ' UTC' ) ) : null,
			'ability' => (string) ( $entry['ability_name'] ?? '' ),
			'note'    => $entry['note'] ?? null,
			'actor'   => self::actor( $entry ),
		];
	}

	/**
	 * Who made a change, as the screen shows it: an assistant through a
	 * connection, or a person who reverted outside any connection.
	 *
	 * @param array<string, mixed> $entry The change.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public static function actor( array $entry ): array {
		$user     = get_userdata( (int) ( $entry['user_id'] ?? 0 ) );
		$approver = (int) ( $entry['approved_by'] ?? 0 ) > 0 ? get_userdata( (int) $entry['approved_by'] ) : false;

		if ( ( $entry['source'] ?? '' ) === WindowContext::SOURCE_REVERT && (string) ( $entry['client_id'] ?? '' ) === '' ) {
			return [
				'type'   => 'person',
				'id'     => $user ? (int) $user->ID : 0,
				'name'   => $user ? (string) $user->display_name : '',
				'source' => WindowContext::SOURCE_REVERT,
			];
		}

		return [
			'type'          => 'assistant',
			'connection'    => [
				'client_id'   => (string) ( $entry['client_id'] ?? '' ),
				'client_name' => (string) ( $entry['client_name'] ?? '' ),
			] + self::connection_label( (string) ( $entry['client_id'] ?? '' ) ),
			'authorised_by' => $user ? [
				'id'   => (int) $user->ID,
				'name' => (string) $user->display_name,
			] : null,
			'approved_by'   => $approver ? [
				'id'   => (int) $approver->ID,
				'name' => (string) $approver->display_name,
			] : null,
		];
	}

	/**
	 * The owner's label on a connection and who wrote it, looked up once per
	 * request. The app-reported name alone may say "Claude" for every desktop.
	 *
	 * @param string $client_id The OAuth client.
	 *
	 * @return array{label: string|null, label_set_by: int|null}
	 */
	private static function connection_label( string $client_id ): array {
		static $labels = [];

		if ( ! isset( $labels[ $client_id ] ) ) {
			$client               = $client_id === '' ? null : ( new ClientRepository() )->getClientEntity( $client_id );
			$labels[ $client_id ] = [
				'label'        => $client !== null && (string) $client->getLabel() !== '' ? (string) $client->getLabel() : null,
				'label_set_by' => $client?->getLabelSetBy(),
			];
		}

		return $labels[ $client_id ];
	}

	/**
	 * Start a transaction when it looks safe: InnoDB tables, autocommit on,
	 * and no transaction of Albert's own already open.
	 *
	 * MySQL cannot tell a connection whether another plugin opened a
	 * transaction with START TRANSACTION, which leaves autocommit on; such a
	 * transaction would be committed by this one. That is why a site can turn
	 * transactions off with the filter, and why without one a failed revert
	 * puts its steps back by writing them.
	 *
	 * @return bool Whether one was started.
	 */
	private static function begin(): bool {
		$available = ! self::$in_transaction && self::transactions_available();

		/**
		 * Filters whether a revert writes inside a database transaction.
		 *
		 * @since 1.7.0
		 *
		 * @param bool $atomic Whether Albert found the database able to: InnoDB tables, autocommit on,
		 *                     and no revert transaction already open.
		 */
		if ( ! apply_filters( 'albert/changes/revert_transaction', $available ) ) {
			return false;
		}

		self::$in_transaction = self::query( 'START TRANSACTION' );

		return self::$in_transaction;
	}

	/**
	 * End the open transaction.
	 *
	 * @param string $statement COMMIT or ROLLBACK.
	 *
	 * @return bool Whether the database took it.
	 */
	private static function end( string $statement ): bool {
		self::$in_transaction = false;

		return self::query( $statement );
	}

	/**
	 * Whether the tables a revert writes are transactional and autocommit is on.
	 *
	 * @return bool
	 */
	private static function transactions_available(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session state.
		if ( (string) $wpdb->get_var( 'SELECT @@autocommit' ) !== '1' ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema read.
		$engines = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s, %s)', $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $wpdb->options, $wpdb->terms ) );

		return is_array( $engines ) && $engines !== [] && array_map( 'strtolower', $engines ) === [ 'innodb' ];
	}

	/**
	 * Undo the steps of a failed revert: roll the transaction back, or write
	 * each done step's previous state back, last first.
	 *
	 * A failed ROLLBACK is not followed by writing steps back: what the
	 * database kept is unknown, and writing over it could make it worse.
	 *
	 * @param bool                          $atomic Whether a transaction is open.
	 * @param Writer                        $writer The writer.
	 * @param array<int, array<int, mixed>> $done   `[ entity, op, pre, values ]` per step.
	 *
	 * @return array<int, string> Ids of the entities whose step stayed written.
	 */
	private static function roll_back( bool $atomic, Writer $writer, array $done ): array {
		if ( $atomic ) {
			$rolled = self::end( 'ROLLBACK' );
			foreach ( $done as [ $entity ] ) {
				self::clean( $entity );
			}
			return $rolled ? [] : array_map( static fn( array $step ): string => $step[0]->id(), $done );
		}

		$stayed = [];
		foreach ( array_reverse( $done ) as [ $entity, $op, $pre, $values ] ) {
			try {
				$back = $writer->put_back( $entity, $op, $pre, $values );
			} catch ( \Throwable $e ) {
				$back = new WP_Error( 'albert_changes_put_back_failed', $e->getMessage() );
			}

			if ( is_wp_error( $back ) ) {
				$stayed[] = $entity->id();
			}
		}

		return $stayed;
	}

	/**
	 * Clear an entity's caches after a rollback put its rows back.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return void
	 */
	private static function clean( Entity $entity ): void {
		$id = (int) $entity->parts[0];

		match ( $entity->type ) {
			Entity::POST, Entity::RELATIONSHIPS => clean_post_cache( $id ),
			Entity::META                        => wp_cache_delete( (int) $entity->parts[1], $entity->parts[0] . '_meta' ),
			Entity::TERM                        => clean_term_cache( $id ),
			Entity::OPTION                      => wp_cache_delete( $entity->parts[0], 'options' ),
			Entity::COMMENT                     => clean_comment_cache( $id ),
			Entity::USER                        => clean_user_cache( $id ),
			default                             => null,
		};
	}

	/**
	 * Run a statement.
	 *
	 * @param string $sql The statement.
	 *
	 * @return bool
	 */
	private static function query( string $sql ): bool {
		$done = false;
		self::quietly(
			static function () use ( $sql, &$done ): void {
				global $wpdb;
				$done = $wpdb->query( $sql ) !== false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed transaction statements.
			}
		);

		return $done;
	}

	/**
	 * Run the revert's own bookkeeping unseen by an open window's journal, so
	 * a revert from chat is not recorded as writing the journal's tables.
	 *
	 * @param callable $work The work.
	 *
	 * @return void
	 */
	private static function quietly( callable $work ): void {
		$recorder = Window::recorder();
		if ( $recorder !== null ) {
			$recorder->quietly( $work );
		} else {
			$work();
		}
	}

	/**
	 * The lock that keeps two reverts of one thing apart.
	 *
	 * MySQL named locks are server-wide, so the name carries the database and
	 * the blog's table prefix: another site on the same server never waits on
	 * this one. 46 characters, within GET_LOCK's 64.
	 *
	 * @param string $thing_key The thing.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function lock_name( string $thing_key ): string {
		global $wpdb;

		return 'albert_revert_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . ':' . $wpdb->prefix . ':' . $thing_key );
	}

	/**
	 * Lock every thing of a plan, in sorted order so two overlapping reverts
	 * cannot each hold half. None is kept when one is taken.
	 *
	 * @param array<int, string> $things Thing keys.
	 *
	 * @return array<int, string>|null The locks held, or null when one was busy.
	 */
	private static function lock_things( array $things ): ?array {
		$names = array_values( array_unique( array_map( [ self::class, 'lock_name' ], $things ) ) );
		sort( $names );

		$held = [];
		foreach ( $names as $name ) {
			if ( ! self::lock( $name ) ) {
				foreach ( $held as $lock ) {
					self::unlock( $lock );
				}
				return null;
			}
			$held[] = $name;
		}

		return $held;
	}

	/**
	 * Take a named database lock, without waiting.
	 *
	 * @param string $name The lock.
	 *
	 * @return bool
	 */
	private static function lock( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) === '1';
	}

	/**
	 * Release a named database lock.
	 *
	 * @param string $name The lock.
	 *
	 * @return void
	 */
	private static function unlock( string $name ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	/**
	 * A signed token for a plan: what it covers, for whom, until when.
	 *
	 * @param RevertPlan $plan The plan.
	 *
	 * @return string
	 */
	private static function sign( RevertPlan $plan ): string {
		$payload = base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Transport encoding of a signed token.
			(string) wp_json_encode(
				[
					't' => $plan->things,
					'c' => $plan->change_ids,
					'l' => $plan->options->include_later,
					'a' => $plan->options->assistant,
					'u' => $plan->options->actor_id > 0 ? $plan->options->actor_id : get_current_user_id(),
					'e' => time() + self::TOKEN_TTL,
					'd' => $plan->digest(),
				]
			)
		);

		return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/**
	 * A token's data, when its signature holds and it has not expired.
	 *
	 * @param string $token The token.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function unsign( string $token ): ?array {
		$parts = explode( '.', $token, 2 );
		if ( count( $parts ) !== 2 || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
			return null;
		}

		$data = json_decode( (string) base64_decode( $parts[0], true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Transport encoding of a signed token.
		if ( ! is_array( $data ) || (int) ( $data['e'] ?? 0 ) < time() || (int) ( $data['u'] ?? 0 ) !== get_current_user_id() ) {
			return null;
		}

		return $data;
	}

	/**
	 * The error for a plan that moved, carrying the fresh plan.
	 *
	 * @param RevertPlan $fresh The fresh plan.
	 *
	 * @return WP_Error
	 */
	private static function plan_changed( RevertPlan $fresh ): WP_Error {
		return new WP_Error(
			'albert_changes_plan_changed',
			__( 'Something changed since you looked. Here is what reverting would do now.', 'albert-ai-butler' ),
			[
				'status' => 409,
				'plan'   => $fresh->to_array(),
			]
		);
	}

	/**
	 * The error for a revert already running.
	 *
	 * @return WP_Error
	 */
	private static function busy(): WP_Error {
		return self::error( 'albert_changes_busy', __( 'Another revert of this is running. Try again in a moment.', 'albert-ai-butler' ), 423 );
	}

	/**
	 * An error with an HTTP status.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 *
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, [ 'status' => $status ] );
	}
}
