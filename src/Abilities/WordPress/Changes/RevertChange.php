<?php
/**
 * Revert Change Ability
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
use WP_Error;

/**
 * Reverts one of this connection's own changes: the parts still as it left
 * them come back, anything a person changed since stays.
 *
 * Exempt from safe mode by default (`albert/safe_mode/exempt_abilities`): it
 * can only take out what this connection put in, so it never widens what an
 * assistant changed, and an owner waiting on an approval to undo a mistake
 * is the wrong way round. There is no way to force a part a person changed.
 *
 * @since 1.7.0
 */
class RevertChange extends BaseAbility {

	/**
	 * Constructor.
	 *
	 * @since 1.7.0
	 */
	public function __construct() {
		$this->id          = 'albert/revert-change';
		$this->label       = __( 'Revert Change', 'albert-ai-butler' );
		$this->description = __( 'Undo one of your own changes from this connection: what is still as you left it comes back, anything a person changed since stays. Find the change with albert/find-changes first; use dry_run to see the outcome without writing.', 'albert-ai-butler' );
		$this->category    = 'content';
		$this->group       = 'changes';

		$this->input_schema = [
			'type'       => 'object',
			'properties' => [
				'change_id' => [
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'The change, from albert/find-changes. Omit for your last change.',
				],
				'thing'     => [
					'type'        => 'string',
					'description' => 'Only this thing of the change (`post:47`), from albert/find-changes. Omit for all of it.',
				],
				'dry_run'   => [
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Say what would come back and what would stay, without writing.',
				],
			],
		];

		$this->output_schema = [
			'type'       => 'object',
			'properties' => [
				'outcome' => [ 'type' => 'string' ],
				'parts'   => [
					'type'  => 'array',
					'items' => [ 'type' => 'object' ],
				],
			],
			'required'   => [ 'outcome', 'parts' ],
		];

		$this->meta = [
			'mcp'         => [ 'public' => true ],
			'annotations' => Annotations::delete( 'Only content changed through this connection can be reverted here; settings, accounts and changes the owner approved are reverted by the owner in Albert > Changes. Never call a partial revert "undone": say what came back and what stayed.' ),
		];

		// The schema's `note` would be Albert's own reason field; a revert says what it reverts already.
		$this->accepts_note = false;

		parent::__construct();
	}

	/**
	 * Anyone who may edit posts; each thing is checked again as it is reverted.
	 *
	 * @return bool|WP_Error
	 * @since 1.7.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->require_capability( 'edit_posts' );
	}

	/**
	 * Plan, and unless it is a dry run, revert.
	 *
	 * @param array<string, mixed> $args Input.
	 *
	 * @return array<string, mixed>|WP_Error
	 * @since 1.7.0
	 */
	public function execute( array $args ): array|WP_Error {
		$change_id = (int) ( $args['change_id'] ?? 0 );
		if ( $change_id === 0 ) {
			$own = ChangeLane::own_changes( 1 );
			if ( is_wp_error( $own ) ) {
				return $own;
			}
			if ( $own === [] ) {
				return new WP_Error( 'albert_changes_not_found', __( 'You have made no changes through this connection that are still kept.', 'albert-ai-butler' ) );
			}
			$change_id = (int) $own[0]['id'];
		}

		$entry = ChangeLane::own_change( $change_id );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		$reverter = new Reverter();
		$options  = new PlanOptions( false, true, get_current_user_id(), true );
		$plan     = isset( $args['thing'] ) && is_string( $args['thing'] ) && $args['thing'] !== ''
			? $reverter->plan( $args['thing'], [ $change_id ], $options )
			: $reverter->plan_changes( [ $change_id ], $options );

		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		if ( ! empty( $args['dry_run'] ) ) {
			return [ 'dry_run' => true ] + ChangeLane::scoped( $plan->to_array() );
		}

		$result = $reverter->execute( $plan, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && is_array( $data['plan'] ?? null ) ) {
				$data['plan'] = ChangeLane::scoped( $data['plan'] );
				return new WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
			}
			return $result;
		}

		return [
			'change_id'   => $change_id,
			'screen_link' => ChangeLane::screen_link( $change_id ),
		] + $result->to_array();
	}
}
