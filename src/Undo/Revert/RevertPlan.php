<?php
/**
 * What a revert would do, part by part.
 *
 * @package Albert
 * @subpackage Undo\Revert
 * @since      1.7.0
 */

namespace Albert\Undo\Revert;

defined( 'ABSPATH' ) || exit;

/**
 * A read-only, deterministic answer to "what happens if I revert these
 * changes": every part with `back`, `stays` or `cannot` and why. Execute
 * plans again and refuses when the answer differs (`plan_changed`).
 *
 * @api
 * @since 1.7.0
 */
final class RevertPlan {

	public const BACK    = 'back';
	public const STAYS   = 'stays';
	public const CANNOT  = 'cannot';
	public const PARTIAL = 'partial';

	/**
	 * Build a plan.
	 *
	 * @param array<int, string>                       $things     Thing keys, in the order planned.
	 * @param array<int, int>                          $change_ids The batch, newest first.
	 * @param array<int, array<string, mixed>>         $changes    `{ id, at, label, actor }` per change in the batch.
	 * @param array<int, array<string, mixed>>         $later      Later changes on the same parts, not in the batch.
	 * @param array<int, array<string, mixed>>         $parts      Part outcomes, with internal `_` keys for execute.
	 * @param array{revert: bool, reason: string|null} $can Whether the actor may revert it.
	 * @param PlanOptions                              $options    How it was planned.
	 * @param string                                   $token      Signed, for the execute that follows a preview.
	 */
	public function __construct(
		public readonly array $things,
		public readonly array $change_ids,
		public readonly array $changes,
		public readonly array $later,
		public readonly array $parts,
		public readonly array $can,
		public readonly PlanOptions $options,
		public readonly string $token = '',
	) {}

	/**
	 * The plan's outcome: `back` when every part comes back, `partial` when
	 * some do, `stays` when none can move but each is explained, `cannot`
	 * when something cannot be reverted and nothing comes back.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public function outcome(): string {
		$outcomes = array_column( $this->parts, 'outcome' );

		if ( $outcomes === [] ) {
			return self::STAYS;
		}
		if ( ! in_array( self::BACK, $outcomes, true ) ) {
			return in_array( self::CANNOT, $outcomes, true ) ? self::CANNOT : self::STAYS;
		}

		return count( array_unique( $outcomes ) ) === 1 ? self::BACK : self::PARTIAL;
	}

	/**
	 * A fingerprint of what the plan would do, compared by execute.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public function digest(): string {
		$parts = array_map(
			static fn( array $part ): array => [ $part['thing'], $part['key'], $part['change_id'], $part['outcome'], $part['reason'], $part['_expect'] ?? null ],
			$this->parts
		);

		return hash( 'sha256', (string) wp_json_encode( [ $this->things, $this->change_ids, $parts ] ) );
	}

	/**
	 * A copy carrying a token.
	 *
	 * @param string $token The token.
	 *
	 * @return RevertPlan
	 * @since 1.7.0
	 */
	public function with_token( string $token ): RevertPlan {
		return new self( $this->things, $this->change_ids, $this->changes, $this->later, $this->parts, $this->can, $this->options, $token );
	}

	/**
	 * The plan as the REST body and the ability's output.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function to_array(): array {
		return [
			'token'   => $this->token,
			'thing'   => $this->things[0] ?? null,
			'things'  => $this->things,
			'changes' => $this->changes,
			'later'   => $this->later,
			'outcome' => $this->outcome(),
			'parts'   => array_map( [ self::class, 'public_part' ], $this->parts ),
			'can'     => $this->can,
		];
	}

	/**
	 * A part without its internal keys, with the reason in words.
	 *
	 * @param array<string, mixed> $part The part.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public static function public_part( array $part ): array {
		$public = array_filter( $part, static fn( $key ) => ! str_starts_with( (string) $key, '_' ), ARRAY_FILTER_USE_KEY );

		$public['message'] = $part['detail'] ?? Reason::message( $part['reason'] ?? null );

		return $public;
	}
}
