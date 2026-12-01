<?php
/**
 * Find Changes Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Changes
 * @since      1.7.0
 */

namespace Albert\Abilities\WordPress\Changes;

defined( 'ABSPATH' ) || exit;

use Albert\Abstracts\BaseAbility;
use Albert\Core\Annotations;
use Albert\Undo\Revert\PlanOptions;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use WP_Error;

/**
 * Lists the changes this connection made, its current chat first, with what
 * reverting each would do.
 *
 * @since 1.7.0
 */
class FindChanges extends BaseAbility {

	/**
	 * Constructor.
	 *
	 * @since 1.7.0
	 */
	public function __construct() {
		$this->id          = 'albert/find-changes';
		$this->label       = __( 'Find Changes', 'albert-ai-butler' );
		$this->description = __( 'List the changes you made through this connection, newest first and this chat first, with what reverting each would put back and what would stay. Call this before promising to undo anything.', 'albert-ai-butler' );
		$this->category    = 'content';
		$this->group       = 'changes';

		$this->input_schema = [
			'type'       => 'object',
			'properties' => [
				'limit' => [
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => 50,
					'default'     => 10,
					'description' => 'Most changes to list.',
				],
			],
		];

		$this->output_schema = [
			'type'       => 'object',
			'properties' => [
				'changes' => [
					'type'  => 'array',
					'items' => [ 'type' => 'object' ],
				],
			],
			'required'   => [ 'changes' ],
		];

		$this->meta = [
			'mcp'         => [ 'public' => true ],
			'annotations' => Annotations::read( 'Only changes made through this connection are listed. A change listed as partial puts some parts back and leaves others as a person changed them; say which. Revert with albert/revert-change.' ),
		];

		parent::__construct();
	}

	/**
	 * Anyone who may edit posts may list their own changes.
	 *
	 * @return bool|WP_Error
	 * @since 1.7.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->require_capability( 'edit_posts' );
	}

	/**
	 * List the changes.
	 *
	 * @param array<string, mixed> $args Input.
	 *
	 * @return array<string, mixed>|WP_Error
	 * @since 1.7.0
	 */
	public function execute( array $args ): array|WP_Error {
		$rows = ChangeLane::own_changes( (int) ( $args['limit'] ?? 10 ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$reverter = new Reverter();
		$changes  = [];

		foreach ( $rows as $row ) {
			$plan      = $reverter->plan_changes( [ (int) $row['id'] ], new PlanOptions( false, true, get_current_user_id(), true ) );
			$parts     = $plan instanceof RevertPlan ? $plan->to_array()['parts'] : [];
			$changes[] = [
				'change_id' => (int) $row['id'],
				'at'        => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $row['created_at'] . ' UTC' ) ),
				'ability'   => (string) $row['ability_name'],
				'note'      => $row['note'],
				'session'   => (string) ( $row['session_id'] ?? '' ),
				'things'    => $plan instanceof RevertPlan ? $plan->things : [],
				'revert'    => $plan instanceof RevertPlan ? $plan->outcome() : RevertPlan::CANNOT,
				'parts'     => array_map(
					static fn( array $part ): array => [
						'thing'   => $part['thing'],
						'label'   => $part['label'],
						'outcome' => $part['outcome'],
						'reason'  => $part['reason'],
						'message' => $part['message'],
					],
					$parts
				),
			];
		}

		return [ 'changes' => $changes ];
	}
}
