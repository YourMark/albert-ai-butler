<?php
/**
 * What a revert did.
 *
 * @package Albert
 * @subpackage Undo\Revert
 * @since      1.7.0
 */

namespace Albert\Undo\Revert;

defined( 'ABSPATH' ) || exit;

/**
 * The outcome of {@see Reverter::execute()}: every part with its final
 * outcome. Never "back" for a part that did not read back as it was.
 *
 * @api
 * @since 1.7.0
 */
final class RevertResult {

	/**
	 * Note code: no revision of the post before the revert could be saved,
	 * because revisions are off for it.
	 *
	 * @var string
	 */
	public const NO_RECOVERY_REVISION = 'no_recovery_revision';

	/**
	 * Build a result.
	 *
	 * @param array<int, string>                               $things           Thing keys.
	 * @param array<int, array<string, mixed>>                 $parts            Final part outcomes.
	 * @param bool                                             $verified         Every `back` part was re-read and matched.
	 * @param int|null                                         $revert_change_id The change that records the revert, when it has its own.
	 * @param array<int, string>                               $differences      Fields that did not read back as expected, at most 20.
	 * @param array<int, array{code: string, message: string}> $errors What went wrong.
	 * @param array<int, array{code: string, message: string}> $notes  What the owner should know about a revert that worked.
	 */
	public function __construct(
		public readonly array $things,
		public readonly array $parts,
		public readonly bool $verified,
		public readonly ?int $revert_change_id,
		public readonly array $differences = [],
		public readonly array $errors = [],
		public readonly array $notes = [],
	) {}

	/**
	 * The outcome, as {@see RevertPlan::outcome()} reads it.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public function outcome(): string {
		return ( new RevertPlan(
			$this->things,
			[],
			[],
			[],
			$this->parts,
			[
				'revert' => true,
				'reason' => null,
			],
			new PlanOptions()
		) )->outcome();
	}

	/**
	 * The result as the REST body and the ability's output.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function to_array(): array {
		return [
			'outcome'          => $this->outcome(),
			'thing'            => $this->things[0] ?? null,
			'things'           => $this->things,
			'parts'            => array_map( [ RevertPlan::class, 'public_part' ], $this->parts ),
			'verified'         => $this->verified,
			'differences'      => $this->differences,
			'revert_change_id' => $this->revert_change_id,
			'errors'           => $this->errors,
			'notes'            => $this->notes,
		];
	}
}
