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
use Albert\Admin\SkillUpdates;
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
 * subject to `albert/skills/editable`; every other write to an existing skill is.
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
						'title'     => [ 'type' => 'string' ],
						'used_when' => [ 'type' => 'string' ],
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
				[
					// Not a `/skills/bulk` path: a skill can have that slug.
					'methods'             => 'PUT, PATCH',
					'callback'            => [ $this, 'update_skills' ],
					'permission_callback' => $write,
					'args'                => [
						'slugs'   => [
							'type'     => 'array',
							'items'    => [ 'type' => 'string' ],
							'required' => true,
						],
						'enabled' => [
							'type'     => 'boolean',
							'required' => true,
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
			self::SLUG . '/content',
			[
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ $this, 'save_content' ],
					'permission_callback' => $write,
					'args'                => [
						'title'     => $text,
						'used_when' => $text,
						'body'      => $text,
						'abilities' => [
							'type'     => 'array',
							'items'    => [ 'type' => 'string' ],
							'required' => true,
						],
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ $this, 'restore_original' ],
					'permission_callback' => $write,
				],
			]
		);

		register_rest_route(
			$namespace,
			self::SLUG . '/keep',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'keep_edit' ],
				'permission_callback' => $write,
			]
		);

		register_rest_route(
			$namespace,
			self::SLUG . '/owner',
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'delete_owner_skill' ],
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
			self::SLUG . '/compare',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'compare' ],
				'permission_callback' => $read,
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

		if ( SkillSwitch::is_pinned() ) {
			return self::pinned();
		}

		SkillSwitch::set( $slug, (bool) $request->get_param( 'enabled' ) );

		return self::row( $slug );
	}

	/**
	 * PATCH /skills: switch several skills on or off. Unknown slugs are ignored.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The changed skills' rows as `skills`.
	 * @since 1.7.0
	 */
	public function update_skills( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( SkillSwitch::is_pinned() ) {
			return self::pinned();
		}

		$slugs = array_values(
			array_filter(
				array_unique( (array) $request->get_param( 'slugs' ) ),
				static fn( string $slug ): bool => SkillRegistry::get( $slug ) !== null
			)
		);
		foreach ( $slugs as $slug ) {
			SkillSwitch::set( $slug, (bool) $request->get_param( 'enabled' ) );
		}

		return rest_ensure_response( [ 'skills' => array_map( [ SkillsPayload::class, 'row_for' ], $slugs ) ] );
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
		$slug    = '';
		$ignored = [];

		if ( is_string( $file ) ) {
			$read = SkillFile::read( $file );
			if ( is_wp_error( $read ) ) {
				return $read;
			}
			$slug    = $read['name'];
			$fields  = $read;
			$ignored = $read['ignored'];

			$existing = SkillRegistry::get( $slug );
			if ( $existing !== null || OwnerSkills::is_taken( $slug ) ) {
				return new WP_Error(
					'albert_skill_taken',
					sprintf(
						/* translators: %s: the skill's name. */
						__( 'This site already has this skill: %s. Edit that one instead, or change the name in the file.', 'albert-ai-butler' ),
						$existing !== null ? $existing->title() : $slug
					),
					[ 'status' => 409 ]
				);
			}
		} else {
			$fields = [
				'title'     => (string) $request->get_param( 'title' ),
				'summary'   => (string) $request->get_param( 'used_when' ),
				'body'      => (string) $request->get_param( 'body' ),
				'abilities' => (array) $request->get_param( 'abilities' ),
			];
		}

		$title   = sanitize_text_field( $fields['title'] );
		$summary = sanitize_textarea_field( $fields['summary'] );
		$refused = self::refusal( $title, $summary, $fields['body'] );
		if ( $refused !== null ) {
			return $refused;
		}

		$abilities = self::ability_ids( $fields['abilities'] );
		if ( $request->get_param( 'dry_run' ) === true ) {
			return rest_ensure_response(
				[
					'title'     => $title,
					'usedWhen'  => $summary,
					'bytes'     => strlen( $fields['body'] ),
					'abilities' => array_map( [ AbilitiesRegistry::class, 'label_for' ], $abilities ),
					'ignored'   => $ignored,
				]
			);
		}

		$slug = $slug !== '' ? $slug : OwnerSkills::slug_for( $title );
		$id   = OwnerSkills::save(
			'owner',
			$slug,
			[
				'title'     => $title,
				'summary'   => $summary,
				'body'      => $fields['body'],
				'abilities' => $abilities,
			]
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$response = self::row( $slug );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * POST /skills/{slug}/content: save a skill's name, sentence, text and links.
	 *
	 * The same for every skill. For Albert's or an add-on's, only what differs
	 * from the original is stored as the owner's, and a save that matches the
	 * original in everything goes back to it.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function save_content( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		$title   = sanitize_text_field( (string) $request->get_param( 'title' ) );
		$summary = sanitize_textarea_field( (string) $request->get_param( 'used_when' ) );
		$body    = (string) $request->get_param( 'body' );
		$refused = self::refusal( $title, $summary, $body, $slug );
		if ( $refused !== null ) {
			return $refused;
		}

		$abilities = self::ability_ids( (array) $request->get_param( 'abilities' ), $skill->abilities() );
		$data      = [
			'title'     => $title,
			'summary'   => $summary,
			'body'      => $body,
			'abilities' => $abilities,
		];

		if ( OwnerSkills::find( 'owner', $slug ) !== null ) {
			$id = OwnerSkills::save( 'owner', $slug, $data );

			return is_wp_error( $id ) ? $id : self::row( $slug );
		}

		$original = SkillRegistry::original( $slug );
		if ( ! $original instanceof Skill ) {
			return self::not_found();
		}

		$same_text      = OwnerSkills::digest( $body ) === OwnerSkills::digest( $original->body() );
		$same_abilities = array_diff( $abilities, $original->abilities() ) === [] && array_diff( $original->abilities(), $abilities ) === [];

		$data['title']     = $title === $original->title() ? '' : $title;
		$data['summary']   = $summary === sanitize_textarea_field( $original->used_when() ) ? '' : $summary;
		$data['abilities'] = $same_abilities ? OwnerSkills::SAME_ABILITIES : $abilities;

		if ( $same_text && $same_abilities && $data['title'] === '' && $data['summary'] === '' ) {
			OwnerSkills::restore( $slug );

			return self::row( $slug );
		}

		// The owner's text keeps the fingerprint it started from, so an update they have not answered still shows.
		$edit             = OwnerSkills::edits()[ $slug ] ?? null;
		$data['original'] = ! $same_text && $edit !== null && $edit['own_text'] ? $edit['original'] : OwnerSkills::digest( $original->body() );

		$id = OwnerSkills::save( 'customised', $slug, $data );

		return is_wp_error( $id ) ? $id : self::row( $slug );
	}

	/**
	 * DELETE /skills/{slug}/content: back to the maker's version. The owner's stays in History.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function restore_original( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, false );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		OwnerSkills::restore( $slug );

		return self::row( $slug );
	}

	/**
	 * POST /skills/{slug}/keep: keep the owner's text, and hide the notice until the next update.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error The skill's row.
	 * @since 1.7.0
	 */
	public function keep_edit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug  = (string) $request->get_param( 'slug' );
		$skill = self::editable_skill( $slug, false );
		if ( is_wp_error( $skill ) ) {
			return $skill;
		}

		$original = SkillRegistry::original( $slug );
		if ( ! $original instanceof Skill || ! OwnerSkills::keep( $slug, OwnerSkills::digest( $original->body() ) ) ) {
			return self::not_edited();
		}
		SkillUpdates::accept( $slug );

		return self::row( $slug );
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

		OwnerSkills::delete( $slug );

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
	 * POST /skills/{slug}/abilities: link or unlink one of the owner's skills and an ability.
	 *
	 * The Abilities screen's panel uses this. The links of Albert's and
	 * add-ons' skills change only in the skill's own form.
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
	 * GET /skills/{slug}/history: the owner's saved versions of this skill.
	 *
	 * What a version left as the original's is filled in from it.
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

		$own      = OwnerSkills::find( 'owner', $slug ) !== null;
		$original = SkillRegistry::original( $slug );

		return rest_ensure_response(
			[
				'versions' => array_map(
					static fn( array $version ): array => [
						'id'        => $version['id'],
						'date'      => $version['date'],
						'author'    => $version['author'],
						'current'   => $version['current'],
						'title'     => $version['title'] === '' && $original !== null ? $original->title() : $version['title'],
						'usedWhen'  => $version['summary'] === '' && $original !== null ? $original->used_when() : $version['summary'],
						'body'      => $version['body'],
						'abilities' => $version['abilities'] ?? ( $original !== null ? $original->abilities() : [] ),
					],
					OwnerSkills::history( $own ? 'owner' : 'customised', $slug )
				),
			]
		);
	}

	/**
	 * GET /skills/{slug}/compare: the owner's text beside its maker's, as WordPress compares revisions.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request The request.
	 *
	 * @return WP_REST_Response|WP_Error `diff`: an HTML table, empty when the texts are the same.
	 * @since 1.7.0
	 */
	public function compare( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$slug     = (string) $request->get_param( 'slug' );
		$skill    = SkillRegistry::get( $slug );
		$original = SkillRegistry::original( $slug );
		if ( $skill === null || ! $original instanceof Skill || ! ( OwnerSkills::edits()[ $slug ]['own_text'] ?? false ) ) {
			return self::not_edited();
		}

		return rest_ensure_response(
			[
				'diff' => wp_text_diff(
					self::unwrap( $skill->body() ),
					self::unwrap( $original->body() ),
					[
						'title_left'             => esc_html__( 'Your text', 'albert-ai-butler' ),
						/* translators: %s: who made the skill, e.g. "Albert". */
						'title_right'            => esc_html( sprintf( __( '%s’s version', 'albert-ai-butler' ), $original->source() ) ),
						// Unchanged lines would run on from one change to the next: core marks no gap.
						'leading_context_lines'  => 0,
						'trailing_context_lines' => 0,
					]
				),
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
	 * @param string    $slug The skill.
	 * @param bool|null $own  True for the owner's own skill, false for a registered one, null for either.
	 *
	 * @return Skill|WP_Error
	 * @since 1.7.0
	 */
	private static function editable_skill( string $slug, ?bool $own = null ): Skill|WP_Error {
		$skill = SkillRegistry::get( $slug );
		$owned = OwnerSkills::find( 'owner', $slug ) !== null;

		if ( $skill === null || ( $own === true && ! $owned ) ) {
			return self::not_found();
		}
		if ( $own === false && $owned ) {
			return new WP_Error( 'albert_skill_is_own', __( 'This is your own skill: there is no other version to go back to.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		$editable = OwnerSkills::editable( $skill );
		if ( $editable !== true ) {
			return new WP_Error( 'albert_skill_not_editable', $editable, [ 'status' => 403 ] );
		}

		return $skill;
	}

	/**
	 * Why a skill cannot be saved with these fields, or null when it can.
	 *
	 * @param string $title   The name.
	 * @param string $summary When to use it.
	 * @param string $body    The text.
	 * @param string $except  The skill being saved, when it exists.
	 *
	 * @return WP_Error|null
	 * @since 1.7.0
	 */
	private static function refusal( string $title, string $summary, string $body, string $except = '' ): ?WP_Error {
		$refused = OwnerSkills::title_error( $title, $except ) ?? OwnerSkills::summary_error( $summary );
		if ( $refused !== null ) {
			return $refused;
		}
		if ( trim( $body ) === '' ) {
			return new WP_Error( 'albert_skill_empty', __( 'Write what your assistant should do.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		return strlen( $body ) > OwnerSkills::MAX_BYTES ? OwnerSkills::too_large( strlen( $body ) ) : null;
	}

	/**
	 * The registered ability ids among the ones given, without the MCP transport's own.
	 *
	 * @param array<mixed> $ids    Ability ids.
	 * @param list<string> $linked Ids the skill already has: kept while their plugin is away.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	private static function ability_ids( array $ids, array $linked = [] ): array {
		$protected = AbilitiesRegistry::get_protected_abilities();

		return array_values(
			array_filter(
				array_map( static fn( $id ): string => is_string( $id ) ? $id : '', $ids ),
				static fn( string $id ): bool => $id !== '' && ! in_array( $id, $protected, true ) && ( in_array( $id, $linked, true ) || ( function_exists( 'wp_has_ability' ) && wp_has_ability( $id ) ) )
			)
		);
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
	 * The error when the switches are set in code.
	 *
	 * Refused, so the screen puts the switch back instead of announcing a change.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private static function pinned(): WP_Error {
		return new WP_Error(
			'albert_skill_switch_pinned',
			__( 'Which skills are on is set in code on this site, so it cannot be changed here.', 'albert-ai-butler' ),
			[ 'status' => 409 ]
		);
	}

	/**
	 * Put each Markdown paragraph and list item on one line.
	 *
	 * The diff goes line by line. In a text wrapped at a fixed width one added
	 * word moves the rest of its paragraph along, and all of it shows as changed.
	 *
	 * @param string $markdown The text.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function unwrap( string $markdown ): string {
		$lines  = [];
		$fenced = false;
		$open   = false; // Whether the next line may continue the last one.

		foreach ( explode( "\n", str_replace( [ "\r\n", "\r" ], "\n", $markdown ) ) as $line ) {
			$fence = preg_match( '/^\s*(?:```|~~~)/', $line ) === 1;
			$item  = preg_match( '/^\s*(?:[-*+]|\d+[.)])\s/', $line ) === 1;
			// A heading, quote, table row, rule or code fence stands on its own.
			$block = $fence || preg_match( '/^\s*(?:#{1,6}\s|>|\||[-=*_]{3,}\s*$)/', $line ) === 1;

			if ( $open && ! $item && ! $block && trim( $line ) !== '' ) {
				$lines[ count( $lines ) - 1 ] .= ' ' . trim( $line );
				continue;
			}

			$lines[] = $line;
			$fenced  = $fence ? ! $fenced : $fenced;
			$code    = $fenced || ( ! $item && preg_match( '/^(?: {4}|\t)/', $line ) === 1 );
			$open    = ! $block && ! $code && trim( $line ) !== '';
		}

		return implode( "\n", $lines );
	}

	/**
	 * The error for a skill whose text the owner did not change.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private static function not_edited(): WP_Error {
		return new WP_Error( 'albert_skill_not_customised', __( 'You have not edited this skill.', 'albert-ai-butler' ), [ 'status' => 404 ] );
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
