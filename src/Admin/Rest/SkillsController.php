<?php
/**
 * Skills REST Controller
 *
 * REST API for the Albert → Skills admin screen.
 *
 * @package Albert
 * @subpackage Admin\Rest
 * @since      1.4.0
 */

namespace Albert\Admin\Rest;

use Albert\Admin\SkillsPayload;
use Albert\Contracts\Interfaces\Hookable;
use Albert\Core\AbilitiesRegistry;
use Albert\Core\Plugin;
use Albert\MCP\Skills\OwnerSkills;
use Albert\MCP\Skills\Skill;
use Albert\MCP\Skills\SkillFile;
use Albert\MCP\Skills\SkillRegistry;
use Albert\MCP\Skills\SkillSwitch;
use Albert\OAuth\Server\ConnectionContext;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the Skills screen: the list, the switch, and the owner's text.
 *
 * Every route needs `manage_options` and, through REST cookie auth, a nonce.
 * Writes are also refused over an assistant's connection, here and again at
 * the storage layer ({@see \Albert\SafeMode\SkillGuard}). The switch is never
 * subject to `albert/skills/editable`; every other write is.
 *
 * @since 1.4.0
 */
class SkillsController implements Hookable {

	use RequiresManageOptions;

	/**
	 * The slug part of a route.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const SLUG = '/skills/(?P<slug>[^/]+)';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 * @since 1.4.0
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register the REST routes under the plugin namespace.
	 *
	 * @return void
	 * @since 1.4.0
	 */
	public function register_routes(): void {
		$namespace = Plugin::rest_namespace();
		$read      = [ $this, 'check_permission' ];
		$write     = [ $this, 'check_write_permission' ];
		$text      = [
			'type'     => 'string',
			'required' => true,
		];

		register_rest_route(
			$namespace,
			'/skills',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ $this, 'get_skills' ],
					'permission_callback' => $read,
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'create_skill' ],
					'permission_callback' => $write,
					'args'                => [
						'name'      => [ 'type' => 'string' ],
						'summary'   => [ 'type' => 'string' ],
						'body'      => [ 'type' => 'string' ],
						'abilities' => [
							'type'  => 'array',
							'items' => [ 'type' => 'string' ],
						],
						'file'      => [ 'type' => 'string' ],
						'dry_run'   => [
							'type'    => 'boolean',
							'default' => false,
						],
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			self::SLUG,
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_skill' ],
				'permission_callback' => $write,
				'args'                => [
					'enabled' => [
						'type'     => 'boolean',
						'required' => true,
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			self::SLUG . '/owner',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'update_owner_skill' ],
					'permission_callback' => $write,
					'args'                => [
						'summary'   => [ 'type' => 'string' ],
						'body'      => $text,
						'abilities' => [
							'type'  => 'array',
							'items' => [ 'type' => 'string' ],
						],
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'delete_owner_skill' ],
					'permission_callback' => $write,
				],
			]
		);

		foreach ( [ 'additions', 'replacement' ] as $part ) {
			register_rest_route(
				$namespace,
				self::SLUG . '/' . $part,
				[
					[
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => [ $this, 'save_' . $part ],
						'permission_callback' => $write,
						'args'                => [ 'body' => $text ],
					],
					[
						'methods'             => WP_REST_Server::DELETABLE,
						'callback'            => [ $this, 'clear_' . $part ],
						'permission_callback' => $write,
					],
				]
			);
		}

		register_rest_route(
			$namespace,
			self::SLUG . '/replacement/(?P<choice>keep|to-additions)',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'resolve_update' ],
				'permission_callback' => $write,
			]
		);

		register_rest_route(
			$namespace,
			self::SLUG . '/abilities',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'link_ability' ],
				'permission_callback' => $write,
				'args'                => [
					'ability' => $text,
					'linked'  => [
						'type'     => 'boolean',
						'required' => true,
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			self::SLUG . '/history',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_history' ],
				'permission_callback' => $read,
			]
		);

		register_rest_route(
			$namespace,
			self::SLUG . '/download',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'download' ],
				'permission_callback' => $read,
			]
		);
	}

	/**
	 * Permission check for every write: an administrator, and not over an assistant's connection.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function check_write_permission(): bool {
		return $this->check_permission() && ConnectionContext::client_id() === null;
	}

	/**
	 * GET /skills: every registered skill for the screen.
	 *
	 * @return WP_REST_Response
	 * @since 1.4.0
	 */
	public function get_skills(): WP_REST_Response {
		return rest_ensure_response( SkillsPayload::build() );
	}

	/**
	 * Switch one skill on or off. Always allowed, whatever `albert/skills/editable` says.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row, or not found.
	 * @since 1.7.0
	 */
	public function update_skill( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug = (string) $request->get_param( 'slug' );

		if ( SkillRegistry::get( $slug ) === null ) {
			return self::not_found();
		}

		// Refused, so the screen puts the switch back instead of announcing a change.
		if ( SkillSwitch::is_pinned() ) {
			return new WP_Error(
				'albert_skill_switch_pinned',
				__( 'Which skills are on is set in code on this site, so it cannot be changed here.', 'albert-ai-butler' ),
				[ 'status' => 409 ]
			);
		}

		SkillSwitch::set( $slug, (bool) $request->get_param( 'enabled' ) );

		return self::row( $slug );
	}

	/**
	 * POST /skills: add an owner skill from the form, or from an uploaded `.md` file.
	 *
	 * With `dry_run`, an upload is only read and what Albert read is returned.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The new skill's row, or what was read.
	 * @since 1.7.0
	 */
	public function create_skill( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$file    = $request->get_param( 'file' );
		$ignored = [];

		if ( is_string( $file ) ) {
			$read = SkillFile::read( $file );
			if ( is_wp_error( $read ) ) {
				return $read;
			}
			$fields  = $read;
			$ignored = $read['ignored'];
		} else {
			$fields = [
				'name'      => (string) $request->get_param( 'name' ),
				'summary'   => (string) $request->get_param( 'summary' ),
				'body'      => (string) $request->get_param( 'body' ),
				'abilities' => (array) $request->get_param( 'abilities' ),
			];
		}

		$name    = $fields['name'];
		$refused = OwnerSkills::name_error( $name );
		if ( $refused !== null ) {
			return $refused;
		}
		if ( SkillRegistry::get( $name ) !== null || OwnerSkills::find( 'owner', $name ) !== null ) {
			return new WP_Error(
				'albert_skill_taken',
				sprintf(
					/* translators: %s: the skill name. */
					__( 'A skill named %s already exists on this site. Choose another name.', 'albert-ai-butler' ),
					$name
				),
				[ 'status' => 409 ]
			);
		}

		$checked = self::check_text( $fields['body'] );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		// Before the dry run returns, so the preview refuses what the save would.
		$summary = sanitize_textarea_field( $fields['summary'] );
		$refused = OwnerSkills::summary_error( $summary );
		if ( $refused !== null ) {
			return $refused;
		}

		if ( $request->get_param( 'dry_run' ) === true ) {
			return rest_ensure_response(
				[
					'name'      => $name,
					'summary'   => $summary,
					'bytes'     => strlen( $fields['body'] ),
					'abilities' => self::ability_ids( $fields['abilities'] ),
					'ignored'   => $ignored,
				]
			);
		}

		$id = OwnerSkills::save(
			'owner',
			$name,
			[
				'title'     => $name,
				'summary'   => $summary,
				'body'      => $fields['body'],
				'abilities' => self::ability_ids( $fields['abilities'] ),
			]
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$response = self::row( $name );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * POST /skills/{slug}/owner: save an owner skill's summary, text and links.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function update_owner_skill( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, true );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		$body    = (string) $request->get_param( 'body' );
		$checked = self::check_text( $body );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		$summary = sanitize_textarea_field( (string) $request->get_param( 'summary' ) );
		$refused = OwnerSkills::summary_error( $summary );
		if ( $refused !== null ) {
			return $refused;
		}

		$abilities = $request->get_param( 'abilities' );
		$id        = OwnerSkills::save(
			'owner',
			$slug,
			[
				'title'     => $slug,
				'summary'   => $summary,
				'body'      => $body,
				'abilities' => is_array( $abilities ) ? self::ability_ids( $abilities ) : $skill->abilities(),
			]
		);

		return is_wp_error( $id ) ? $id : self::row( $slug );
	}

	/**
	 * DELETE /skills/{slug}/owner: delete an owner skill for good.
	 *
	 * Returns `{ deleted, slug, row }`; `row` is null unless a registered skill has the same name.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 * @since 1.7.0
	 */
	public function delete_owner_skill( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, true );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		OwnerSkills::delete( 'owner', $slug );

		// `row`: the registered skill the owner's had shadowed, which now answers to the name.
		return rest_ensure_response(
			[
				'deleted' => true,
				'slug'    => $slug,
				'row'     => SkillsPayload::row_for( $slug ),
			]
		);
	}

	/**
	 * POST /skills/{slug}/additions: the owner's own lines under a registered skill.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function save_additions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, false );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		$body = (string) $request->get_param( 'body' );
		if ( trim( $body ) === '' ) {
			OwnerSkills::clear( 'additions', $slug );
			return self::row( $slug );
		}

		$id = OwnerSkills::save( 'additions', $slug, [ 'body' => $body ] );

		return is_wp_error( $id ) ? $id : self::row( $slug );
	}

	/**
	 * DELETE /skills/{slug}/additions: remove the owner's lines. Their history stays.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function clear_additions( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, false );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		OwnerSkills::clear( 'additions', $slug );

		return self::row( $slug );
	}

	/**
	 * POST /skills/{slug}/replacement: replace a registered skill's text with the owner's.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function save_replacement( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, false );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		$body    = (string) $request->get_param( 'body' );
		$checked = self::check_text( $body );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		// A first replacement starts from today's original; a later save keeps
		// the fingerprint, so an update in between still shows its notice.
		$existing = OwnerSkills::overlays()[ $slug ]['original'] ?? null;
		$original = is_string( $existing ) && $existing !== '' ? $existing : self::original_digest( $slug );

		$id = OwnerSkills::replace( $slug, $body, $original );

		return is_wp_error( $id ) ? $id : self::row( $slug );
	}

	/**
	 * DELETE /skills/{slug}/replacement: back to the original text. The owner's text stays in History.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function clear_replacement( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, false );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		OwnerSkills::clear( 'customised', $slug );

		return self::row( $slug );
	}

	/**
	 * POST /skills/{slug}/replacement/{keep|to-additions}: answer the update notice.
	 *
	 * `keep` keeps the owner's text and hides the notice until the next
	 * update; `to-additions` uses the new original and keeps the owner's text
	 * as additions under it.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function resolve_update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, false );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		if ( $request->get_param( 'choice' ) === 'keep' ) {
			if ( ! OwnerSkills::keep_replacement( $slug, self::original_digest( $slug ) ) ) {
				return new WP_Error( 'albert_skill_not_customised', __( 'This skill uses its original text.', 'albert-ai-butler' ), [ 'status' => 404 ] );
			}
			return self::row( $slug );
		}

		$id = OwnerSkills::replacement_to_additions( $slug );

		return is_wp_error( $id ) ? $id : self::row( $slug );
	}

	/**
	 * POST /skills/{slug}/abilities: link or unlink one of the owner's skills and an ability.
	 *
	 * The Abilities screen's panel uses this; a bundled or add-on skill's
	 * links are its maker's and cannot be changed.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row and the ability's linked skills.
	 * @since 1.7.0
	 */
	public function link_ability( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, true );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		$ability = (string) $request->get_param( 'ability' );
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $ability ) ) {
			return new WP_Error( 'albert_ability_not_found', __( 'Ability not found.', 'albert-ai-butler' ), [ 'status' => 404 ] );
		}
		if ( in_array( $ability, AbilitiesRegistry::get_protected_abilities(), true ) ) {
			return new WP_Error( 'albert_ability_not_linkable', __( 'A skill cannot be linked to this ability.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		OwnerSkills::link( $slug, $ability, (bool) $request->get_param( 'linked' ) );

		return rest_ensure_response(
			[
				'skill'         => SkillsPayload::row_for( $slug ),
				'abilitySkills' => SkillsPayload::for_ability( $ability ),
			]
		);
	}

	/**
	 * GET /skills/{slug}/history: the owner's saved versions of this skill's text.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 * @since 1.7.0
	 */
	public function get_history( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug = (string) $request->get_param( 'slug' );
		if ( SkillRegistry::get( $slug ) === null ) {
			return self::not_found();
		}

		foreach ( [ 'owner', 'customised', 'additions' ] as $kind ) {
			if ( OwnerSkills::find( $kind, $slug ) !== null ) {
				return rest_ensure_response(
					[
						'kind'     => $kind,
						'versions' => OwnerSkills::history( $kind, $slug ),
					]
				);
			}
		}

		return rest_ensure_response(
			[
				'kind'     => '',
				'versions' => [],
			]
		);
	}

	/**
	 * GET /skills/{slug}/download: the skill as one Agent Skills `.md` file.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error `filename` and `content`.
	 * @since 1.7.0
	 */
	public function download( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$skill = SkillRegistry::get( (string) $request->get_param( 'slug' ) );
		if ( $skill === null ) {
			return self::not_found();
		}

		return rest_ensure_response(
			[
				'filename' => $skill->slug() . '.md',
				'content'  => SkillFile::write( $skill ),
			]
		);
	}

	/**
	 * The skill a write is about, when it exists, is of the right kind and may be edited.
	 *
	 * @param string $slug The skill.
	 * @param bool   $own  True for the owner's own skill, false for a registered one.
	 *
	 * @return Skill|WP_Error
	 * @since 1.7.0
	 */
	private static function editable_skill( string $slug, bool $own ): Skill|WP_Error {
		$skill = SkillRegistry::get( $slug );
		$owned = OwnerSkills::find( 'owner', $slug ) !== null;

		if ( $skill === null || ( $own && ! $owned ) ) {
			return self::not_found();
		}
		if ( ! $own && $owned ) {
			return new WP_Error( 'albert_skill_is_own', __( 'This is your own skill: edit its text directly.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		$editable = OwnerSkills::editable( $skill );
		if ( $editable !== true ) {
			return new WP_Error( 'albert_skill_not_editable', $editable, [ 'status' => 403 ] );
		}

		return $skill;
	}

	/**
	 * Refuse empty or oversize guide text.
	 *
	 * @param string $body The text.
	 *
	 * @return true|WP_Error
	 * @since 1.7.0
	 */
	private static function check_text( string $body ): bool|WP_Error {
		if ( trim( $body ) === '' ) {
			return new WP_Error( 'albert_skill_empty', __( 'Write the guide text first.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}
		if ( strlen( $body ) > OwnerSkills::MAX_BYTES ) {
			return OwnerSkills::too_large( strlen( $body ) );
		}

		return true;
	}

	/**
	 * The registered ability ids among the ones given, without the MCP transport's own.
	 *
	 * @param array<mixed> $ids Ability ids.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	private static function ability_ids( array $ids ): array {
		$protected = AbilitiesRegistry::get_protected_abilities();

		return array_values(
			array_filter(
				array_map( static fn( $id ): string => is_string( $id ) ? $id : '', $ids ),
				static fn( string $id ): bool => $id !== '' && ! in_array( $id, $protected, true ) && function_exists( 'wp_has_ability' ) && wp_has_ability( $id )
			)
		);
	}

	/**
	 * The fingerprint of a registered skill's current original.
	 *
	 * @param string $slug The skill.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function original_digest( string $slug ): string {
		$original = SkillRegistry::original( $slug );

		return $original instanceof Skill ? OwnerSkills::digest( $original->body() ) : '';
	}

	/**
	 * One skill's row as a response.
	 *
	 * @param string $slug The skill.
	 *
	 * @return WP_REST_Response
	 * @since 1.7.0
	 */
	private static function row( string $slug ): WP_REST_Response {
		return rest_ensure_response( SkillsPayload::row_for( $slug ) ?? [] );
	}

	/**
	 * The "no such skill" error.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'albert_skill_not_found', __( 'There is no skill with that name.', 'albert-ai-butler' ), [ 'status' => 404 ] );
	}
}
