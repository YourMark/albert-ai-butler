<?php
/**
 * Skills the site's owner wrote
 *
 * @package Albert
 * @subpackage MCP\Skills
 * @since      1.7.0
 */

namespace Albert\MCP\Skills;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use WP_Error;
use WP_Post;

/**
 * Stores only what the owner wrote, as a private post type with revisions.
 *
 * Bundled and add-on skills stay files and are never imported. A post is one of:
 * - an owner skill (`post_name` is its slug), or
 * - the owner's edit of a registered skill (meta names the target and the
 *   sha256 of the original text it started from, which is how an update by
 *   Albert is noticed). Name and sentence are empty while they are still the
 *   original's, so those keep following it. An edit with no text is one the
 *   owner undid: it stays for its history.
 *
 * Not public and not in REST: the Skills screen has its own routes, and only
 * people who can `manage_options` write. Writes over a connection are refused
 * ({@see \Albert\SafeMode\SkillGuard}): an assistant that edits its own
 * guidance could keep an injected instruction across conversations.
 *
 * @since 1.7.0
 */
class OwnerSkills implements Hookable {

	/**
	 * The post type.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const POST_TYPE = 'albert_skill';

	/**
	 * Meta key: `owner` or `customised`.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const META_KIND = '_albert_skill_kind';

	/**
	 * Meta key: the owner skill's slug, or the registered skill an edit belongs to.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const META_TARGET = '_albert_skill_target';

	/**
	 * Meta key: sha256 of the original body an edit started from.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const META_ORIGINAL = '_albert_skill_original';

	/**
	 * Meta key: abilities a skill is linked to, space-separated, or {@see self::SAME_ABILITIES}.
	 *
	 * Revisioned, so History brings the links back with the text.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const META_ABILITIES = '_albert_skill_abilities';

	/**
	 * Stored for an edit that leaves the original's abilities alone.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const SAME_ABILITIES = '=';

	/**
	 * Longest name, in characters.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	public const MAX_TITLE = 80;

	/**
	 * Largest text an owner may save, in bytes.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	public const MAX_BYTES = 32768;

	/**
	 * Longest summary, in characters: the Agent Skills limit for `description`.
	 *
	 * A longer one would leave the skill out of native skills lists.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	public const MAX_SUMMARY = 1024;

	/**
	 * The kinds of post.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	public const KINDS = [ 'owner', 'customised' ];

	/**
	 * Per-request memo of every `albert_skill` post, read with one query.
	 *
	 * @since 1.7.0
	 * @var list<WP_Post>|null
	 */
	private static ?array $posts = null;

	/**
	 * Register the post type.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_action( 'init', [ self::class, 'register_post_type' ] );
		add_action( 'clean_post_cache', [ self::class, 'forget_post' ], 10, 2 );
	}

	/**
	 * Drop the memo when one of these posts is written or deleted, however it happened.
	 *
	 * @param int   $post_id The post.
	 * @param mixed $post    The post object.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function forget_post( $post_id, $post = null ): void {
		unset( $post_id );
		if ( $post instanceof WP_Post && $post->post_type === self::POST_TYPE ) {
			self::reset_cache();
		}
	}

	/**
	 * Drop the per-request memo.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function reset_cache(): void {
		self::$posts = null;
	}

	/**
	 * Register `albert_skill`: private, out of REST and menus, revisions on, every capability `manage_options`.
	 *
	 * `map_meta_cap` off, so each listed capability is checked as is.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function register_post_type(): void {
		if ( ! post_type_exists( self::POST_TYPE ) ) {
			register_post_type(
				self::POST_TYPE,
				[
					'label'               => __( 'Skills', 'albert-ai-butler' ),
					'public'              => false,
					'publicly_queryable'  => false,
					'exclude_from_search' => true,
					'show_ui'             => false,
					'show_in_menu'        => false,
					'show_in_nav_menus'   => false,
					'show_in_rest'        => false,
					'has_archive'         => false,
					'rewrite'             => false,
					'query_var'           => false,
					'can_export'          => true,
					'supports'            => [ 'title', 'editor', 'excerpt', 'revisions', 'custom-fields' ],
					'map_meta_cap'        => false,
					'capabilities'        => array_fill_keys(
						[ 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'publish_posts', 'read_private_posts', 'read', 'create_posts' ],
						'manage_options'
					),
				]
			);
		}

		register_post_meta(
			self::POST_TYPE,
			self::META_ABILITIES,
			[
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => false,
				'revisions_enabled' => true,
			]
		);
	}

	/**
	 * The owner's own skills, as registry definitions keyed by slug.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	public static function definitions(): array {
		$definitions = [];

		foreach ( self::posts( 'owner' ) as $post ) {
			$slug = (string) get_post_meta( $post->ID, self::META_TARGET, true );
			if ( $slug === '' || trim( $post->post_content ) === '' ) {
				continue;
			}

			$definitions[ $slug ] = [
				'slug'      => $slug,
				'title'     => $post->post_title !== $slug ? $post->post_title : '',
				'summary'   => $post->post_excerpt,
				'body'      => $post->post_content,
				'abilities' => (string) get_post_meta( $post->ID, self::META_ABILITIES, true ),
				'source'    => __( 'This site', 'albert-ai-butler' ),
			];
		}

		return $definitions;
	}

	/**
	 * The owner's edits of registered skills, keyed by slug.
	 *
	 * `title` and `used_when` are empty, and `abilities` null, where the owner
	 * left the original's. `own_text` says whether the text is the owner's:
	 * one they left alone follows its maker's updates.
	 *
	 * @return array<string, array{title: string, used_when: string, body: string, abilities: list<string>|null, original: string, own_text: bool}>
	 * @since 1.7.0
	 */
	public static function edits(): array {
		$edits = [];

		foreach ( self::posts( 'customised' ) as $post ) {
			$target = (string) get_post_meta( $post->ID, self::META_TARGET, true );
			if ( $target === '' || trim( $post->post_content ) === '' ) {
				continue;
			}

			$abilities        = (string) get_post_meta( $post->ID, self::META_ABILITIES, true );
			$original         = (string) get_post_meta( $post->ID, self::META_ORIGINAL, true );
			$edits[ $target ] = [
				'title'     => $post->post_title,
				'used_when' => $post->post_excerpt,
				'body'      => $post->post_content,
				'abilities' => $abilities === self::SAME_ABILITIES ? null : SkillFileParser::words( $abilities ),
				'original'  => $original,
				'own_text'  => self::digest( $post->post_content ) !== $original,
			];
		}

		return $edits;
	}

	/**
	 * Save an owner skill, or the owner's edit of a registered one.
	 *
	 * Takes the whole record, not a partial update: omitted fields are cleared.
	 * The text is checked against the size limit here, so every caller gets
	 * the same refusal. Fires `albert/skills/changed`.
	 *
	 * @param string               $kind One of {@see self::KINDS}.
	 * @param string               $slug The owner skill's slug, or the target's.
	 * @param array<string, mixed> $data `title`, `summary`, `body`, `abilities`; for an edit also `original` (sha256).
	 *
	 * @return int|WP_Error The post id.
	 * @since 1.7.0
	 */
	public static function save( string $kind, string $slug, array $data ): int|WP_Error {
		$existing = self::find( $kind, $slug );
		$is_new   = $existing === null || trim( $existing->post_content ) === '';
		$id       = self::write( $kind, $slug, $data, $existing );

		if ( ! is_wp_error( $id ) ) {
			$first = $kind === 'owner' ? 'created' : 'customised';
			self::changed( $slug, $is_new ? $first : 'saved' );
		}

		return $id;
	}

	/**
	 * Record that the owner saw the original's update and keeps their text ("Keep mine").
	 *
	 * @param string $slug     The registered skill.
	 * @param string $original sha256 of the current original.
	 *
	 * @return bool Whether there was an edit to mark.
	 * @since 1.7.0
	 */
	public static function keep( string $slug, string $original ): bool {
		$post = self::find( 'customised', $slug );
		if ( $post === null || trim( $post->post_content ) === '' ) {
			return false;
		}

		update_post_meta( $post->ID, self::META_ORIGINAL, $original );
		SkillRegistry::reset_cache();

		return true;
	}

	/**
	 * Link an owner skill to an ability, or unlink it.
	 *
	 * @param string $slug    The owner skill.
	 * @param string $ability The ability id.
	 * @param bool   $linked  Whether it is linked.
	 *
	 * @return bool Whether the link was saved.
	 * @since 1.7.0
	 */
	public static function link( string $slug, string $ability, bool $linked ): bool {
		$post = self::find( 'owner', $slug );
		if ( $post === null ) {
			return false;
		}

		$abilities = array_diff( SkillFileParser::words( get_post_meta( $post->ID, self::META_ABILITIES, true ) ), [ $ability ] );
		if ( $linked ) {
			$abilities[] = $ability;
		}

		$wanted = implode( ' ', $abilities );
		update_post_meta( $post->ID, self::META_ABILITIES, $wanted );
		wp_save_post_revision( $post->ID );
		SkillRegistry::reset_cache();

		// Refused over a connection ({@see \Albert\SafeMode\SkillGuard}): then nothing changed to report.
		if ( (string) get_post_meta( $post->ID, self::META_ABILITIES, true ) !== $wanted ) {
			return false;
		}
		self::changed( $slug, 'saved' );

		return true;
	}

	/**
	 * The saved versions of one skill, newest first.
	 *
	 * Core's revisions screen cannot serve this type: it links to and restores
	 * through the post editor, which refuses a type without `show_ui`. So the
	 * Skills fly-in lists them itself.
	 *
	 * An empty `title` or `summary`, and null `abilities`, mean the original's.
	 * An empty `body` is the moment the owner went back to the original.
	 *
	 * @param string $kind  One of {@see self::KINDS}.
	 * @param string $slug  The owner skill's slug, or the target's.
	 * @param int    $limit At most this many.
	 *
	 * @return list<array{id: int, date: string, author: string, current: bool, title: string, summary: string, body: string, abilities: list<string>|null}>
	 * @since 1.7.0
	 */
	public static function history( string $kind, string $slug, int $limit = 10 ): array {
		$post = self::find( $kind, $slug );
		if ( $post === null ) {
			return [];
		}

		$versions = [];
		foreach ( array_slice( wp_get_post_revisions( $post->ID, [ 'order' => 'DESC' ] ), 0, $limit ) as $revision ) {
			if ( ! $revision instanceof WP_Post ) {
				continue;
			}
			$author     = get_userdata( (int) $revision->post_author );
			$abilities  = (string) get_metadata( 'post', $revision->ID, self::META_ABILITIES, true );
			$versions[] = [
				'id'        => (int) $revision->ID,
				'date'      => self::date( $revision ),
				'author'    => $author instanceof \WP_User ? $author->display_name : '',
				'current'   => $versions === [],
				'title'     => $revision->post_title,
				'summary'   => $revision->post_excerpt,
				'body'      => $revision->post_content,
				'abilities' => $abilities === self::SAME_ABILITIES ? null : SkillFileParser::words( $abilities ),
			];
		}

		return $versions;
	}

	/**
	 * Who last edited a registered skill, and when.
	 *
	 * @param string $slug The registered skill.
	 *
	 * @return array{date: string, by: string, you: bool}|null Null when the owner has no edit of it.
	 * @since 1.7.0
	 */
	public static function last_edit( string $slug ): ?array {
		$post = self::find( 'customised', $slug );
		if ( $post === null || trim( $post->post_content ) === '' ) {
			return null;
		}

		$editor_id = (int) get_post_meta( $post->ID, '_edit_last', true );
		$editor    = get_userdata( $editor_id );

		return [
			'date' => self::date( $post ),
			'by'   => $editor instanceof \WP_User ? $editor->display_name : '',
			'you'  => $editor_id > 0 && $editor_id === get_current_user_id(),
		];
	}

	/**
	 * When a post was last changed, with its offset, so the browser shows the right day.
	 *
	 * @param WP_Post $post The post.
	 *
	 * @return string RFC 3339, or an empty string.
	 * @since 1.7.0
	 */
	private static function date( WP_Post $post ): string {
		$date = get_post_datetime( $post, 'modified', 'gmt' );

		return $date === false ? '' : $date->format( DATE_RFC3339 );
	}

	/**
	 * Go back to a registered skill's original, keeping the post and its revisions.
	 *
	 * History still holds everything the owner wrote.
	 *
	 * @param string $slug The registered skill.
	 *
	 * @return bool Whether there was an edit to undo.
	 * @since 1.7.0
	 */
	public static function restore( string $slug ): bool {
		$post = self::find( 'customised', $slug );
		if ( $post === null || trim( $post->post_content ) === '' ) {
			return false;
		}

		// Titled: WordPress refuses a post with nothing in it at all.
		$id = self::write( 'customised', $slug, [ 'title' => $slug ], $post );
		if ( is_wp_error( $id ) ) {
			return false;
		}
		self::changed( $slug, 'reset' );

		return true;
	}

	/**
	 * Delete an owner skill, or an edit with its history, for good.
	 *
	 * Fires `albert/skills/changed`: `deleted` for an owner skill, `reset`
	 * when a registered skill goes back to its original.
	 *
	 * @param string $kind One of {@see self::KINDS}.
	 * @param string $slug The owner skill's slug, or the target's.
	 *
	 * @return bool Whether something was deleted.
	 * @since 1.7.0
	 */
	public static function delete( string $kind, string $slug ): bool {
		$post = self::find( $kind, $slug );
		if ( $post === null ) {
			return false;
		}

		$deleted = (bool) wp_delete_post( $post->ID, true );
		SkillRegistry::reset_cache();

		if ( $deleted ) {
			// Only when nothing else answers to the name now: a skill the owner's had shadowed keeps its switch.
			if ( $kind === 'owner' && SkillRegistry::get( $slug ) === null ) {
				SkillSwitch::forget( $slug );
			}
			self::changed( $slug, $kind === 'owner' ? 'deleted' : 'reset' );
		}

		return $deleted;
	}

	/**
	 * Whether the current user may change a skill's text, and if not, why.
	 *
	 * Never asked by the switch: switching a skill off is always possible.
	 *
	 * @param Skill $skill The skill.
	 *
	 * @return true|string True, or the reason shown to the owner.
	 * @since 1.7.0
	 */
	public static function editable( Skill $skill ): bool|string {
		$user_id = get_current_user_id();

		/**
		 * Filters whether a skill may be changed on the Skills screen.
		 *
		 * Return a string to refuse; it is shown as the reason. Covers the
		 * owner's own skills, edits of Albert's and add-ons', and links.
		 * Never consulted by the on/off switch.
		 *
		 * @since 1.7.0
		 *
		 * @param true|string $editable True, or a reason it is not editable.
		 * @param Skill       $skill    The skill.
		 * @param int         $user_id  The current user.
		 */
		$editable = apply_filters( 'albert/skills/editable', true, $skill, $user_id );

		return is_string( $editable ) && $editable !== '' ? $editable : true;
	}

	/**
	 * The fingerprint of an original's text, for the update notice.
	 *
	 * @param string $body The original body.
	 *
	 * @return string sha256.
	 * @since 1.7.0
	 */
	public static function digest( string $body ): string {
		return hash( 'sha256', trim( $body ) );
	}

	/**
	 * Write one post: validate, size-check, insert or update, set its meta.
	 *
	 * @param string               $kind     One of {@see self::KINDS}.
	 * @param string               $slug     The owner skill's slug, or the target's.
	 * @param array<string, mixed> $data     As {@see self::save()}.
	 * @param WP_Post|null         $existing The post to update, or null to create one.
	 *
	 * @return int|WP_Error The post id.
	 * @since 1.7.0
	 */
	private static function write( string $kind, string $slug, array $data, ?WP_Post $existing ): int|WP_Error {
		$body = is_string( $data['body'] ?? null ) ? $data['body'] : '';

		if ( ! in_array( $kind, self::KINDS, true ) || ! self::is_valid_slug( $slug ) ) {
			return new WP_Error( 'albert_skill_invalid', __( 'That is not a valid skill name.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		if ( strlen( $body ) > self::MAX_BYTES ) {
			return self::too_large( strlen( $body ) );
		}

		$summary = is_string( $data['summary'] ?? null ) ? $data['summary'] : '';
		if ( mb_strlen( $summary ) > self::MAX_SUMMARY ) {
			return self::summary_too_long( $summary );
		}

		$postarr = [
			'ID'           => $existing->ID ?? 0,
			'post_type'    => self::POST_TYPE,
			'post_status'  => 'private',
			'post_name'    => $kind === 'owner' ? $slug : $kind . '-' . $slug,
			'post_title'   => is_string( $data['title'] ?? null ) ? $data['title'] : $slug,
			'post_excerpt' => $summary,
			'post_content' => $body,
			// With the post, not after it, so its revision holds the links too.
			// The slug lives in meta: WordPress may suffix `post_name` to keep it unique.
			'meta_input'   => [
				self::META_KIND      => $kind,
				self::META_TARGET    => $slug,
				self::META_ABILITIES => ( $data['abilities'] ?? null ) === self::SAME_ABILITIES ? self::SAME_ABILITIES : implode( ' ', SkillFileParser::words( $data['abilities'] ?? [] ) ),
				self::META_ORIGINAL  => is_string( $data['original'] ?? null ) ? $data['original'] : '',
				'_edit_last'         => get_current_user_id(),
			],
		];

		// The text is only ever served as plain text, never rendered as HTML, so kses
		// would only damage it: `<placeholder>` in a guide is an instruction, not a tag.
		$kses = has_filter( 'content_save_pre', 'wp_filter_post_kses' ) !== false;
		if ( $kses ) {
			kses_remove_filters();
		}
		try {
			$id = wp_insert_post( wp_slash( $postarr ), true );

			// Core keeps a revision only from the first update on, which would leave the first version out of History.
			if ( ! is_wp_error( $id ) && $existing === null ) {
				wp_save_post_revision( $id );
			}
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		SkillRegistry::reset_cache();

		return (int) $id;
	}

	/**
	 * Why a name cannot be a skill's, or null when it can.
	 *
	 * @param string $title  The name as typed.
	 * @param string $except The skill being renamed, if any.
	 *
	 * @return WP_Error|null
	 * @since 1.7.0
	 */
	public static function title_error( string $title, string $except = '' ): ?WP_Error {
		if ( trim( $title ) === '' ) {
			return new WP_Error( 'albert_skill_no_title', __( 'Give the skill a name.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}
		if ( mb_strlen( $title ) > self::MAX_TITLE ) {
			return new WP_Error(
				'albert_skill_title_too_long',
				sprintf(
					/* translators: %d: the largest number of characters. */
					__( 'This name is too long. Keep it to %d characters.', 'albert-ai-butler' ),
					self::MAX_TITLE
				),
				[ 'status' => 400 ]
			);
		}

		foreach ( SkillRegistry::all() as $slug => $skill ) {
			if ( $slug !== $except && mb_strtolower( $skill->title() ) === mb_strtolower( trim( $title ) ) ) {
				return new WP_Error(
					'albert_skill_taken',
					sprintf(
						/* translators: %s: the skill's name. */
						__( 'There is already a skill called %s. Choose another name.', 'albert-ai-butler' ),
						$skill->title()
					),
					[ 'status' => 409 ]
				);
			}
		}

		return null;
	}

	/**
	 * A free slug for a new skill, made from its name.
	 *
	 * People never see it; assistants ask for the skill by it. A name without
	 * Latin letters gets a numbered one.
	 *
	 * @param string $title The name.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function slug_for( string $title ): string {
		$base = (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( $title ) ) );
		$base = trim( substr( trim( $base, '-' ), 0, 58 ), '-' );
		$base = $base !== '' ? $base : 'skill';
		$slug = $base;

		$number = 1;
		while ( self::is_taken( $slug ) ) {
			$slug = $base . '-' . ( ++$number );
		}

		return $slug;
	}

	/**
	 * Whether a skill already answers to a slug.
	 *
	 * @param string $slug The slug.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function is_taken( string $slug ): bool {
		return SkillRegistry::get( $slug ) !== null || self::find( 'owner', $slug ) !== null;
	}

	/**
	 * Why a skill file's `name` cannot be an owner skill's, or null when it can.
	 *
	 * Only the format's rule: the slug lives in meta, so a `post_name`
	 * WordPress suffixes changes nothing.
	 *
	 * @param string $slug The name.
	 *
	 * @return WP_Error|null
	 * @since 1.7.0
	 */
	public static function name_error( string $slug ): ?WP_Error {
		if ( ! self::is_valid_slug( $slug ) ) {
			return new WP_Error(
				'albert_skill_invalid',
				sprintf(
					/* translators: %s: the name. */
					__( 'The name "%s" is not valid. Use small letters, numbers and single hyphens, at most 64 characters.', 'albert-ai-butler' ),
					$slug
				),
				[ 'status' => 400 ]
			);
		}

		return null;
	}

	/**
	 * Why a summary cannot be an owner skill's, or null when it can.
	 *
	 * Required: without one the index line is empty and native skills leave
	 * the skill out, with nothing to tell the owner.
	 *
	 * @param string $summary The summary.
	 *
	 * @return WP_Error|null
	 * @since 1.7.0
	 */
	public static function summary_error( string $summary ): ?WP_Error {
		if ( trim( $summary ) === '' ) {
			return new WP_Error(
				'albert_skill_no_summary',
				__( 'Say in one sentence when your assistant should use this skill.', 'albert-ai-butler' ),
				[ 'status' => 400 ]
			);
		}

		return mb_strlen( $summary ) > self::MAX_SUMMARY ? self::summary_too_long( $summary ) : null;
	}

	/**
	 * The refusal for a summary over {@see self::MAX_SUMMARY}.
	 *
	 * @param string $summary The summary.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	private static function summary_too_long( string $summary ): WP_Error {
		return new WP_Error(
			'albert_skill_summary_too_long',
			sprintf(
				/* translators: 1: number of characters, 2: the limit. */
				__( 'This sentence has %1$d characters. Keep it to %2$d.', 'albert-ai-butler' ),
				mb_strlen( $summary ),
				self::MAX_SUMMARY
			),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Whether a slug is valid in the Agent Skills format: lowercase letters, digits, single hyphens, at most 64.
	 *
	 * @param string $slug The slug.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function is_valid_slug( string $slug ): bool {
		return preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug ) === 1 && strlen( $slug ) <= 64;
	}

	/**
	 * The refusal for text over the limit, naming its size and the limit.
	 *
	 * @param int $bytes The text's size.
	 *
	 * @return WP_Error
	 * @since 1.7.0
	 */
	public static function too_large( int $bytes ): WP_Error {
		return new WP_Error(
			'albert_skill_too_large',
			sprintf(
				/* translators: 1: size of the text, 2: the limit, both in KB. */
				__( 'This text is %1$s KB; a skill can be at most %2$s KB.', 'albert-ai-butler' ),
				number_format_i18n( $bytes / 1024, 1 ),
				number_format_i18n( self::MAX_BYTES / 1024 )
			),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Tell listeners what changed.
	 *
	 * @param string $slug The skill.
	 * @param string $what `created`, `saved`, `customised`, `reset` or `deleted`.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	private static function changed( string $slug, string $what ): void {
		/**
		 * Fires after the owner changed a skill on this site.
		 *
		 * @since 1.7.0
		 *
		 * @param string $slug    The skill.
		 * @param string $what    `created`, `saved`, `customised`, `reset`, `switched_on`, `switched_off` or `deleted`.
		 * @param int    $user_id Who changed it.
		 */
		do_action( 'albert/skills/changed', $slug, $what, get_current_user_id() );
	}

	/**
	 * The post of one kind for one slug.
	 *
	 * @param string $kind One of {@see self::KINDS}.
	 * @param string $slug The owner skill's slug, or the target's.
	 *
	 * @return WP_Post|null
	 * @since 1.7.0
	 */
	public static function find( string $kind, string $slug ): ?WP_Post {
		foreach ( self::posts( $kind ) as $post ) {
			if ( (string) get_post_meta( $post->ID, self::META_TARGET, true ) === $slug ) {
				return $post;
			}
		}

		return null;
	}

	/**
	 * Every post of one kind.
	 *
	 * Uncapped: a skill dropped past a page limit would vanish from every
	 * index without a word, and an owner writes a handful, not thousands.
	 * All kinds come from one query, memoised per request; the kind is read
	 * from the primed meta cache, so it is current after a write.
	 *
	 * @param string $kind One of {@see self::KINDS}.
	 *
	 * @return list<WP_Post>
	 * @since 1.7.0
	 */
	private static function posts( string $kind ): array {
		if ( ! post_type_exists( self::POST_TYPE ) ) {
			return [];
		}

		if ( self::$posts === null ) {
			$posts       = get_posts(
				[
					'post_type'        => self::POST_TYPE,
					'post_status'      => 'private',
					'posts_per_page'   => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- See the docblock.
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => true,
					'no_found_rows'    => true,
				]
			);
			self::$posts = array_values( array_filter( $posts, static fn( $post ): bool => $post instanceof WP_Post ) );
		}

		return array_values( array_filter( self::$posts, static fn( WP_Post $post ): bool => get_post_meta( $post->ID, self::META_KIND, true ) === $kind ) );
	}
}
