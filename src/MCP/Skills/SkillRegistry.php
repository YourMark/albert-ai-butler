<?php
/**
 * Skill registry: every task guide this site can offer, and when.
 *
 * @package Albert
 * @subpackage MCP\Skills
 * @since      1.4.0
 */

namespace Albert\MCP\Skills;

defined( 'ABSPATH' ) || exit;

use Albert\OAuth\Server\ConnectionContext;

/**
 * The one place that knows which skills exist.
 *
 * Three surfaces read from here and they must agree: the skills index in the
 * discovery response, the `albert/get-skill` ability that returns a body, and the
 * MCP prompt registration that predates both. A skill listed in the index but
 * unknown to `get-skill` is worse than an unlisted one, the assistant asks for
 * it and is told it does not exist.
 *
 * Registration is data, not code: an add-on hands over an array and the registry
 * builds the {@see Skill}. That is what lets the WooCommerce skill ship from
 * `albert-woocommerce` without that plugin knowing anything about how the index
 * is rendered or how the body is fetched.
 *
 * Bundled skills are Agent Skills folders, `skills/<name>/SKILL.md`, taking
 * their slug and summary from `name` and `description` and Albert's own data
 * (preconditions, linked abilities) from `metadata`. A file is the natural
 * home for a body; the registry is what makes it conditional.
 *
 * @since 1.4.0
 */
class SkillRegistry {

	/**
	 * Per-request memo of the built registry.
	 *
	 * @since 1.4.0
	 * @var array<string, Skill>|null
	 */
	private static ?array $skills = null;

	/**
	 * Per-request memo of each skill as registered, before the owner's edits.
	 *
	 * @since 1.7.0
	 * @var array<string, Skill>
	 */
	private static array $originals = [];

	/**
	 * Per-request memo of owner skills whose slug code also registers, with that code's source.
	 *
	 * @since 1.7.0
	 * @var array<string, string>
	 */
	private static array $shadowed = [];

	/**
	 * Per-request memo of the slugs that are Albert's own skill, as bundled.
	 *
	 * @since 1.7.0
	 * @var array<string, true>
	 */
	private static array $albert = [];

	/**
	 * Every registered skill, keyed by slug, regardless of preconditions.
	 *
	 * @return array<string, Skill>
	 * @since 1.4.0
	 */
	public static function all(): array {
		if ( self::$skills !== null ) {
			return self::$skills;
		}

		$bundled = self::bundled();
		$files   = self::filtered_files( array_keys( $bundled ) );

		/**
		 * Filters the registered skills.
		 *
		 * Each entry is an array with a `slug`, a one-sentence `summary`, and
		 * either a `file` (absolute path to a Markdown body) or a literal
		 * `body`. Optionally `requires`, a list of named preconditions from
		 * {@see Skill::KNOWN_CONDITIONS} or `albert/skills/conditions`,
		 * `when`, a callable for anything that vocabulary cannot express,
		 * `abilities`, the ability ids the skill belongs to, `priority`, its
		 * order among skills linked to one ability, and `source`, who made it
		 * (e.g. an add-on's own name); omitted, it falls back to a generic
		 * "Add-on" label.
		 *
		 * For people, on the Skills screen: `title`, the name in plain words;
		 * `used_when`, one sentence such as "When it changes a menu.";
		 * `changed`, what the latest version of the text changed, shown to an
		 * owner who edited it; `version`, its number, raised with every change.
		 *
		 * Preconditions are declared, not evaluated here: this filter runs long
		 * before discovery, and a condition answered at registration time would
		 * be answered too early.
		 *
		 * Entries are keyed by slug, so an add-on can replace a bundled skill by
		 * registering the same slug.
		 *
		 * @since 1.4.0
		 * @since 1.7.0 Added the `abilities`, `priority`, `title`, `used_when`, `changed` and `version` keys.
		 *
		 * @param array<string, array<string, mixed>> $definitions Skill definitions, keyed by slug.
		 */
		$definitions = apply_filters( 'albert/skills/registry', $bundled );
		$definitions = is_array( $definitions ) ? $definitions : [];

		// A bundled skill whose file `albert/skills/files` took out is withheld, unless the registry filter replaced it.
		foreach ( $bundled as $slug => $definition ) {
			if ( ! self::lists_bundled( $files, $slug ) && ( $definitions[ $slug ] ?? null ) === $definition ) {
				unset( $definitions[ $slug ] );
			}
		}

		$definitions += self::from_legacy_files( $files, $definitions );

		// The owner's own skill wins a slug collision: it is what this site asked for.
		$owner          = OwnerSkills::definitions();
		self::$shadowed = [];
		foreach ( array_intersect_key( $definitions, $owner ) as $slug => $definition ) {
			$source                           = is_array( $definition ) && is_string( $definition['source'] ?? null ) ? $definition['source'] : '';
			self::$shadowed[ (string) $slug ] = $source !== '' ? $source : __( 'Add-on', 'albert-ai-butler' );
		}
		$definitions = $owner + $definitions;
		$edits       = OwnerSkills::edits();

		// Known by the definition, not the source label: an add-on may call itself "Albert".
		self::$albert = [];
		foreach ( $bundled as $slug => $definition ) {
			if ( ( $definitions[ $slug ] ?? null ) === $definition ) {
				self::$albert[ $slug ] = true;
			}
		}

		$skills          = [];
		self::$originals = [];

		foreach ( $definitions as $slug => $definition ) {
			if ( ! is_array( $definition ) ) {
				continue;
			}

			// The array key is authoritative, so a definition whose inner
			// slug disagrees with its key cannot register itself twice.
			$definition['slug'] = (string) $slug;

			$skill = Skill::from_array( $definition );
			if ( $skill instanceof Skill ) {
				self::$originals[ $skill->slug() ] = $skill;
			}

			if ( $skill instanceof Skill && ! isset( $owner[ $skill->slug() ] ) && isset( $edits[ $skill->slug() ] ) ) {
				$skill = self::with_edit( $definition, $edits[ $skill->slug() ] );
			}

			if ( $skill instanceof Skill ) {
				$skills[ $skill->slug() ] = $skill;
			}
		}

		self::$skills = $skills;

		return $skills;
	}

	/**
	 * The skills whose preconditions hold on this site right now.
	 *
	 * Switched on, and left in by `albert/skills/available` for the current
	 * user and connection.
	 *
	 * @return array<string, Skill>
	 * @since 1.4.0
	 */
	public static function available(): array {
		$off        = SkillSwitch::off();
		$user_id    = get_current_user_id();
		$client_id  = ConnectionContext::client_id();
		$connection = $client_id === null ? null : [
			'client_id'   => $client_id,
			'client_name' => (string) ConnectionContext::client_name(),
		];

		return array_filter(
			self::all(),
			static function ( Skill $skill ) use ( $off, $user_id, $connection ): bool {
				if ( in_array( $skill->slug(), $off, true ) || ! $skill->is_available() ) {
					return false;
				}

				/**
				 * Filters whether a skill is offered to this user and connection.
				 *
				 * Runs after Albert's own checks and can only narrow them: a skill
				 * Albert does not offer is never asked about.
				 *
				 * @since 1.7.0
				 *
				 * @param bool       $available  True.
				 * @param Skill      $skill      The skill.
				 * @param int        $user_id    The current user.
				 * @param array|null $connection `client_id` and `client_name`, or null outside a connection.
				 */
				return apply_filters( 'albert/skills/available', true, $skill, $user_id, $connection ) === true;
			}
		);
	}

	/**
	 * Look up one skill by slug.
	 *
	 * Returns registered-but-unavailable skills too, for the admin screens and
	 * checks. Anything served to an assistant reads {@see self::available()}.
	 *
	 * @param string $slug The skill slug.
	 *
	 * @return Skill|null The skill, or null when no such slug is registered.
	 * @since 1.4.0
	 */
	public static function get( string $slug ): ?Skill {
		return self::all()[ $slug ] ?? null;
	}

	/**
	 * One skill as its maker registered it, without the owner's edits.
	 *
	 * What the update notice compares against, and what "Restore" goes back to.
	 *
	 * @param string $slug The skill slug.
	 *
	 * @return Skill|null
	 * @since 1.7.0
	 */
	public static function original( string $slug ): ?Skill {
		self::all();

		return self::$originals[ $slug ] ?? null;
	}

	/**
	 * Whether the skill registered under a slug is Albert's own, as bundled.
	 *
	 * @param string $slug The skill slug.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function is_albert( string $slug ): bool {
		self::all();

		return isset( self::$albert[ $slug ] );
	}

	/**
	 * Who else registers the slug of an owner skill, or null when nobody does.
	 *
	 * The owner's skill wins; the screen says so instead of hiding the other.
	 *
	 * @param string $slug The owner skill's slug.
	 *
	 * @return string|null The other skill's source.
	 * @since 1.7.0
	 */
	public static function shadowed_by( string $slug ): ?string {
		self::all();

		return self::$shadowed[ $slug ] ?? null;
	}

	/**
	 * Read the plugin's own skill folders into definitions.
	 *
	 * The body is passed as text, not as a `file` for {@see Skill::body()} to
	 * read and parse a second time.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.4.0
	 * @since 1.7.0 Reads `skills/<name>/SKILL.md`.
	 */
	private static function bundled(): array {
		if ( ! defined( 'ALBERT_PLUGIN_DIR' ) ) {
			return [];
		}

		$files = glob( ALBERT_PLUGIN_DIR . 'skills/*/SKILL.md' );

		$definitions = [];
		foreach ( is_array( $files ) ? $files : [] as $file ) {
			$definition = self::read_file( $file, __( 'Albert', 'albert-ai-butler' ) );
			if ( $definition !== null ) {
				$definitions[ $definition['slug'] ] = $definition;
			}
		}

		return $definitions;
	}

	/**
	 * The skill files `albert/skills/files` leaves, starting from Albert's own as 1.6.0 did.
	 *
	 * Bundled skills are passed under their 1.6.0 paths, `skills/<name>.md`, so
	 * a filter that removes or replaces one of those still finds it.
	 *
	 * @param list<string> $bundled_slugs The bundled skills' slugs.
	 *
	 * @return list<string> The filtered paths.
	 * @since 1.7.0
	 */
	private static function filtered_files( array $bundled_slugs ): array {
		$default = array_map( [ self::class, 'legacy_path' ], $bundled_slugs );

		if ( ! has_filter( 'albert/skills/files' ) ) {
			return $default;
		}

		_deprecated_hook( 'albert/skills/files', '1.7.0', 'albert/skills/registry', esc_html__( 'Register the skill with a slug and a file instead.', 'albert-ai-butler' ) );

		/**
		 * Filters the skill files: Albert's own, and extra ones served as skills.
		 *
		 * Removing one of Albert's files withholds that skill. An extra file is
		 * offered as written; its `requires` and linked abilities only apply
		 * when it is registered through `albert/skills/registry` instead.
		 *
		 * @since 1.2.0
		 * @deprecated 1.7.0 Register skills through `albert/skills/registry`, with a `file`.
		 *
		 * @param list<string> $files Absolute paths to skill Markdown files. Albert's own as `skills/<name>.md`.
		 */
		$files = apply_filters( 'albert/skills/files', $default );

		return is_array( $files )
			? array_values( array_filter( $files, static fn( $file ): bool => is_string( $file ) && $file !== '' ) )
			: $default;
	}

	/**
	 * Where a bundled skill's file was in 1.6.0.
	 *
	 * @param string $slug The skill slug.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function legacy_path( string $slug ): string {
		return ( defined( 'ALBERT_PLUGIN_DIR' ) ? ALBERT_PLUGIN_DIR : '' ) . 'skills/' . $slug . '.md';
	}

	/**
	 * Whether the filtered files still include a bundled skill, by its 1.6.0 or current path.
	 *
	 * @param list<string> $files The filtered paths.
	 * @param string       $slug  The bundled skill's slug.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function lists_bundled( array $files, string $slug ): bool {
		$current = defined( 'ALBERT_PLUGIN_DIR' ) ? realpath( ALBERT_PLUGIN_DIR . 'skills/' . $slug . '/SKILL.md' ) : false;

		foreach ( $files as $file ) {
			if ( $file === self::legacy_path( $slug ) || ( $current !== false && realpath( $file ) === $current ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extra skill files from `albert/skills/files`, read into the registry.
	 *
	 * In the index as well as the prompts. Offered as in 1.6.0, where only
	 * the file decided: preconditions and links are left out.
	 *
	 * @param list<string>         $files      The filtered paths.
	 * @param array<string, mixed> $registered Definitions already registered, keyed by slug.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	private static function from_legacy_files( array $files, array $registered ): array {
		$bundled     = defined( 'ALBERT_PLUGIN_DIR' ) ? realpath( ALBERT_PLUGIN_DIR . 'skills' ) . DIRECTORY_SEPARATOR : "\0";
		$definitions = [];
		foreach ( $files as $file ) {
			$path = realpath( $file );
			if ( $path === false || str_starts_with( $path, $bundled ) ) {
				continue;
			}

			$definition = self::read_file( $path, '' );
			if ( $definition !== null && ! isset( $registered[ $definition['slug'] ] ) ) {
				$definition['requires']             = [];
				$definition['abilities']            = [];
				$definitions[ $definition['slug'] ] = $definition;
			}
		}

		return $definitions;
	}

	/**
	 * Read one skill file into a definition.
	 *
	 * @param string $file   Absolute path.
	 * @param string $source Who ships it, or empty for the generic label.
	 *
	 * @return array<string, mixed>|null Null when the file is unreadable, too large, or has no name or body.
	 * @since 1.7.0
	 */
	private static function read_file( string $file, string $source ): ?array {
		// Checked before reading: the body is handed to Skill as text, so
		// Skill::body()'s own size check never runs for these.
		$size = is_readable( $file ) ? filesize( $file ) : false;
		if ( $size === false || $size > Skill::MAX_BODY_BYTES ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local skill file, not a remote resource.
		$contents = file_get_contents( $file );
		if ( $contents === false ) {
			return null;
		}

		$parsed = ( new SkillFileParser() )->parse( $contents );
		if ( empty( $parsed['name'] ) ) {
			return null;
		}

		// Say why it never appeared; Skill::from_array() would drop it silently.
		if ( trim( (string) $parsed['body'] ) === '' ) {
			error_log( sprintf( 'Albert: skipping skill "%s", empty body in %s', $parsed['name'], $file ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Concise admin-facing warning for a misconfigured skill file.
			return null;
		}

		return [
			'slug'      => (string) $parsed['name'],
			'summary'   => (string) ( $parsed['description'] ?? '' ),
			'body'      => (string) $parsed['body'],
			'requires'  => $parsed['requires'],
			'abilities' => $parsed['abilities'],
			'priority'  => $parsed['priority'],
			'arguments' => $parsed['arguments'],
			'title'     => $parsed['title'],
			'used_when' => $parsed['used_when'],
			'changed'   => $parsed['changed'],
			'version'   => $parsed['version'],
			'source'    => $source,
		];
	}

	/**
	 * A registered skill as the owner edited it.
	 *
	 * Only what the owner changed is replaced: the rest, including text they
	 * left alone, follows its maker's updates. A changed `used_when` is also
	 * what assistants read as the summary.
	 *
	 * @param array<string, mixed> $definition The skill's definition.
	 * @param array<string, mixed> $edit       {@see OwnerSkills::edits()}.
	 *
	 * @return Skill|null
	 * @since 1.7.0
	 */
	private static function with_edit( array $definition, array $edit ): ?Skill {
		if ( $edit['own_text'] ) {
			unset( $definition['file'] );
			$definition['body'] = $edit['body'];
		}
		if ( $edit['title'] !== '' ) {
			$definition['title'] = $edit['title'];
		}
		if ( $edit['used_when'] !== '' ) {
			$definition['used_when'] = $edit['used_when'];
			$definition['summary']   = $edit['used_when'];
		}
		if ( $edit['abilities'] !== null ) {
			$definition['abilities'] = $edit['abilities'];
		}

		return Skill::from_array( $definition );
	}

	/**
	 * Drop the per-request memo.
	 *
	 * Intended for tests; production builds the registry once per request.
	 *
	 * @return void
	 * @since 1.4.0
	 */
	public static function reset_cache(): void {
		self::$skills    = null;
		self::$originals = [];
		self::$shadowed  = [];
		self::$albert    = [];
		Skill::reset_cache();
		OwnerSkills::reset_cache();
	}
}
