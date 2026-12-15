<?php
/**
 * View User Ability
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
use Albert\Core\UserDetails;
use WP_Error;

/**
 * View User Ability class
 *
 * Allows AI assistants to view a single WordPress user by ID.
 *
 * @since 1.0.0
 */
class ViewUser extends BaseAbility {
	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id          = 'albert/view-user';
		$this->label       = __( 'View User', 'albert-ai-butler' );
		$this->description = __( 'Retrieve a single WordPress user by ID.', 'albert-ai-butler' );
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
	 * Phased out for WordPress's user query, which returns every field this does.
	 *
	 * Points there only where {@see CoreAbilityOverlap::would_prefer_core()} allows,
	 * only for a caller core's query shows every field of every user, and not
	 * while Albert Premium rules on it are missing from core's.
	 *
	 * @return Deprecation
	 * @since 1.7.0
	 */
	public function deprecation(): Deprecation {
		return new Deprecation(
			replacement: 'core/users-query',
			since: '1.7.0',
			condition: static fn(): bool => CoreAbilityOverlap::would_prefer_core( 'albert/view-user' ),
			announce_blocked: true,
			covers: static fn(): bool => CoreAbilityOverlap::phase_out_covers( 'albert/view-user' ),
			per_user: true,
			ready: static fn(): bool => ! CoreAbilityOverlap::premium_rules_stay_behind( 'albert/view-user' )
		);
	}

	/**
	 * Get the input schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.0.0
	 */
	private function get_input_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id' => [
					'type'        => 'integer',
					'description' => 'The user ID to retrieve.',
					'minimum'     => 1,
				],
			],
			'required'   => [ 'id' ],
		];
	}

	/**
	 * Get the output schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.0.0
	 */
	private function get_output_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'user'   => [
					'type'        => 'object',
					'description' => 'The requested user object.',
				],
				'notice' => [
					'type'        => 'string',
					'description' => 'Present when details are left out because the account may not edit this user.',
				],
			],
		];
	}

	/**
	 * Check if the current user has permission to execute this ability.
	 *
	 * @return bool|WP_Error True if permitted, WP_Error with details otherwise.
	 * @since 1.0.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->require_capability( 'list_users' );
	}

	/**
	 * Execute the ability.
	 *
	 * @param array<string, mixed> $args Ability arguments.
	 * @return array<string, mixed>|WP_Error Result array or error.
	 * @since 1.0.0
	 */
	public function execute( array $args ): array|WP_Error {
		$user_id = absint( $args['id'] );
		$user    = get_user_by( 'id', $user_id );

		// On multisite, users of other sites in the network are not this site's to show.
		if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) ) {
			return new WP_Error(
				'user_not_found',
				sprintf(
					/* translators: %d: User ID */
					__( 'User with ID %d not found.', 'albert-ai-butler' ),
					$user_id
				)
			);
		}

		if ( ! UserDetails::visible( $user ) ) {
			return [
				'user'   => [
					'id'           => $user->ID,
					'username'     => $user->user_nicename,
					'email'        => '',
					'display_name' => $user->display_name,
					'first_name'   => '',
					'last_name'    => '',
					'roles'        => [],
					'registered'   => '',
					'url'          => $user->user_url,
					'description'  => $user->description,
				],
				'notice' => 'Only the public details of this user are shown, because this account may not edit them. The username is their public slug, not their login.',
			];
		}

		return [
			'user' => [
				'id'           => $user->ID,
				'username'     => $user->user_login,
				'email'        => $user->user_email,
				'display_name' => $user->display_name,
				'first_name'   => $user->first_name,
				'last_name'    => $user->last_name,
				'roles'        => $user->roles,
				'registered'   => $user->user_registered,
				'url'          => $user->user_url,
				'description'  => $user->description,
			],
		];
	}
}
