<?php
/**
 * Tells the owner when Albert changed one of its skills
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\MCP\Skills\OwnerSkills;
use Albert\MCP\Skills\Skill;
use Albert\MCP\Skills\SkillRegistry;

/**
 * One attention item per skill of Albert's with a newer version than this site last accepted.
 *
 * A skill changes what every assistant does, so an update says so. A skill the
 * owner did not edit has followed along already; for one whose text they
 * edited, they choose. Goes through `albert/dashboard/attention`, so it shows
 * wherever attention items do.
 *
 * @since 1.7.0
 */
class SkillUpdates implements Hookable {

	/**
	 * Option holding the accepted versions: `albert`, the plugin version they were last completed for, and `skills`, slug => version.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const OPTION = 'albert_skill_versions';

	/**
	 * Register the hooks.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', [ $this, 'record' ] );
		add_filter( 'albert/dashboard/attention', [ $this, 'add_attention_items' ] );
		add_action( 'albert/skills/changed', [ $this, 'accept_on_reset' ], 10, 2 );
	}

	/**
	 * Going back to Albert's version is choosing the current one.
	 *
	 * @param string $slug   The skill.
	 * @param string $change What happened to it.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function accept_on_reset( string $slug, string $change ): void {
		if ( $change === 'reset' ) {
			self::accept( $slug );
		}
	}

	/**
	 * Record the version of each skill this site has not seen before.
	 *
	 * Once per plugin version. A skill that is new here is no update, and
	 * without a starting point the next one could not be noticed.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function record(): void {
		$stored = self::stored();
		if ( $stored['albert'] === ALBERT_VERSION ) {
			return;
		}

		foreach ( self::versions() as $slug => $version ) {
			$stored['skills'][ $slug ] ??= $version;
		}
		$stored['albert'] = ALBERT_VERSION;

		update_option( self::OPTION, $stored );
	}

	/**
	 * Add an item for each updated skill.
	 *
	 * A skill that is switched off or not offered now reaches nobody, so its update waits.
	 *
	 * @param mixed $items Attention items so far.
	 *
	 * @return mixed
	 * @since 1.7.0
	 */
	public function add_attention_items( $items ) {
		if ( ! is_array( $items ) ) {
			return $items;
		}

		$accepted  = self::stored()['skills'];
		$available = SkillRegistry::available();
		$edits     = OwnerSkills::edits();

		foreach ( self::versions() as $slug => $version ) {
			// Not registered when {@see self::record()} ran: start counting here.
			if ( ! isset( $accepted[ $slug ] ) ) {
				self::accept( $slug );
				continue;
			}

			$skill = $available[ $slug ] ?? null;
			if ( ! $skill instanceof Skill || ! version_compare( $version, $accepted[ $slug ], '>' ) ) {
				continue;
			}

			$own_text = $edits[ $slug ]['own_text'] ?? false;
			// Their text already starts from this version: nothing to choose.
			if ( $own_text && $edits[ $slug ]['original'] === OwnerSkills::digest( (string) SkillRegistry::original( $slug )?->body() ) ) {
				continue;
			}

			$items[] = [
				// With the version, so dismissing one update never hides the next.
				'id'          => "skill-updated:{$slug}:{$version}",
				'fingerprint' => $version,
				'tone'        => 'info',
				'tone_label'  => __( 'Updated', 'albert-ai-butler' ),
				'title'       => sprintf(
					$own_text
						/* translators: 1: the skill's name, 2: a version number. */
						? __( 'Version %2$s of the %1$s skill is available', 'albert-ai-butler' )
						/* translators: 1: the skill's name, 2: a version number. */
						: __( 'Albert updated the %1$s skill to version %2$s', 'albert-ai-butler' ),
					$skill->title(),
					$version
				),
				'detail'      => trim(
					$skill->changed() . ' ' . ( $own_text
						? __( 'This skill was edited on your site. Your assistant keeps using that text until you choose.', 'albert-ai-butler' )
						: __( 'Your assistant already uses it.', 'albert-ai-butler' ) )
				),
				'action'      => [
					'label' => $own_text ? __( 'Choose version', 'albert-ai-butler' ) : __( 'View skill', 'albert-ai-butler' ),
					'url'   => add_query_arg( 'skill', rawurlencode( $slug ), admin_url( 'admin.php?page=albert-skills' ) ),
				],
				'dismissible' => true,
			];
		}

		return $items;
	}

	/**
	 * Note that the owner dealt with the current version of a skill.
	 *
	 * @param string $slug The skill.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function accept( string $slug ): void {
		$version = self::versions()[ $slug ] ?? null;
		$stored  = self::stored();
		if ( $version === null || ( $stored['skills'][ $slug ] ?? null ) === $version ) {
			return;
		}

		$stored['skills'][ $slug ] = $version;
		update_option( self::OPTION, $stored );
	}

	/**
	 * The current version of each of Albert's own skills.
	 *
	 * @return array<string, string> Keyed by slug.
	 * @since 1.7.0
	 */
	private static function versions(): array {
		$versions = [];
		foreach ( array_keys( SkillRegistry::all() ) as $slug ) {
			$original = SkillRegistry::is_albert( (string) $slug ) ? SkillRegistry::original( (string) $slug ) : null;
			if ( $original !== null && $original->version() !== '' ) {
				$versions[ (string) $slug ] = $original->version();
			}
		}

		return $versions;
	}

	/**
	 * The stored option, in its full shape.
	 *
	 * @return array{albert: string, skills: array<string, string>}
	 * @since 1.7.0
	 */
	private static function stored(): array {
		$raw    = get_option( self::OPTION, [] );
		$raw    = is_array( $raw ) ? $raw : [];
		$skills = [];
		foreach ( is_array( $raw['skills'] ?? null ) ? $raw['skills'] : [] as $slug => $version ) {
			if ( is_scalar( $version ) ) {
				$skills[ (string) $slug ] = (string) $version;
			}
		}

		return [
			'albert' => is_string( $raw['albert'] ?? null ) ? $raw['albert'] : '',
			'skills' => $skills,
		];
	}
}
