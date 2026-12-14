<?php
/**
 * Skills screen payload.
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.4.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

use Albert\Context\SkillIndex;
use Albert\Core\AbilitiesRegistry;
use Albert\Core\AbilitiesState;
use Albert\MCP\Skills\OwnerSkills;
use Albert\MCP\Skills\Skill;
use Albert\MCP\Skills\SkillRegistry;
use Albert\MCP\Skills\SkillSwitch;
use Albert\MCP\Skills\SkillTemplates;

/**
 * Normalises the skill registry into rows the Albert → Skills screen renders.
 *
 * One invariant is test-asserted: every skill this class marks `available` is a
 * skill {@see \Albert\Context\SkillIndex::entries()} also lists, and every skill
 * it marks unavailable is one that index omits. What the site owner sees here is
 * exactly what the connected assistant can read, because both read the same
 * {@see SkillRegistry::all()} call and the same {@see Skill::status()} logic.
 *
 * @since 1.4.0
 */
class SkillsPayload {

	/**
	 * Build the screen payload: every registered skill, regardless of whether
	 * its preconditions currently hold.
	 *
	 * Unavailable skills are included, not filtered out: a skill a site owner
	 * knows exists should never silently disappear from the list
	 * (`test_unavailable_skills_are_listed_with_a_false_flag`).
	 *
	 * @return array{skills: list<array<string, mixed>>, reachable: bool, templates: array<string, array<string, string>>, abilities: list<array{id: string, label: string, category: string}>, maxBytes: int} The screen payload.
	 * @since 1.4.0
	 * @since 1.7.0 Adds what the editor needs: templates, abilities to link, the size limit.
	 */
	public static function build(): array {
		$rows = [];

		// Read the owner's posts once for the whole list, not per row.
		$own   = self::own_slugs();
		$edits = OwnerSkills::edits();
		foreach ( SkillRegistry::all() as $skill ) {
			$rows[] = self::row( $skill, $own, $edits );
		}

		return [
			'skills'    => $rows,
			// Switching off `albert/get-skill` drops the skills index ({@see \Albert\Context\Payload::skills()})
			// and fetching by name; prompts, ability info and native skills still deliver.
			'reachable' => AbilitiesState::is_enabled( SkillIndex::FETCH_ABILITY ),
			'templates' => SkillTemplates::all(),
			'abilities' => self::abilities(),
			'maxBytes'  => OwnerSkills::MAX_BYTES,
		];
	}

	/**
	 * One skill's row, or null when no such skill is registered.
	 *
	 * @param string $slug The skill.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.7.0
	 */
	public static function row_for( string $slug ): ?array {
		$skill = SkillRegistry::get( $slug );

		return $skill === null ? null : self::row( $skill );
	}

	/**
	 * The skills linked to one ability, for the Abilities screen's panel.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return list<array{slug: string, title: string, source: string, enabled: bool, own: bool}>
	 * @since 1.7.0
	 */
	public static function for_ability( string $ability_id ): array {
		return self::by_ability()[ $ability_id ] ?? [];
	}

	/**
	 * Every ability's linked skills, keyed by ability id.
	 *
	 * @return array<string, list<array{slug: string, title: string, source: string, enabled: bool, own: bool}>>
	 * @since 1.7.0
	 */
	public static function by_ability(): array {
		$own   = self::own_slugs();
		$index = [];

		foreach ( SkillRegistry::all() as $skill ) {
			foreach ( $skill->abilities() as $ability_id ) {
				$index[ $ability_id ][] = [
					'slug'    => $skill->slug(),
					'title'   => $skill->title(),
					'source'  => $skill->source(),
					'enabled' => SkillSwitch::is_on( $skill->slug() ),
					'own'     => in_array( $skill->slug(), $own, true ),
				];
			}
		}

		return $index;
	}

	/**
	 * The slugs of the owner's own skills.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	public static function own_slugs(): array {
		return array_values( array_map( 'strval', array_keys( OwnerSkills::definitions() ) ) );
	}

	/**
	 * The owner's own skills, for the Abilities screen to link.
	 *
	 * @return list<array{slug: string, title: string}>
	 * @since 1.7.0
	 */
	public static function own_skills(): array {
		$list = [];
		foreach ( self::own_slugs() as $slug ) {
			$skill = SkillRegistry::get( $slug );
			if ( $skill !== null ) {
				$list[] = [
					'slug'  => $slug,
					'title' => $skill->title(),
				];
			}
		}

		return $list;
	}

	/**
	 * Normalise one skill into a row.
	 *
	 * `body` is what the assistant reads. `edited` says who changed Albert's
	 * or an add-on's skill on this site, and when; `ownText` that they changed
	 * its text and not only its name or links; `updated` that its maker
	 * changed the text since the owner wrote their own, `changed` how, and
	 * `version` the number of the maker's current text.
	 *
	 * @param Skill                                    $skill The skill.
	 * @param list<string>|null                        $own   The owner's skill slugs; read when null.
	 * @param array<string, array<string, mixed>>|null $edits {@see OwnerSkills::edits()}; read when null.
	 *
	 * @return array<string, mixed> The row.
	 * @since 1.4.0
	 * @since 1.7.0 Adds the name and sentence for people, the owner's edit, links, the update notice and whether it may be edited.
	 */
	private static function row( Skill $skill, ?array $own = null, ?array $edits = null ): array {
		$slug     = $skill->slug();
		$status   = $skill->status();
		$is_own   = in_array( $slug, $own ?? self::own_slugs(), true );
		$original = $is_own ? null : SkillRegistry::original( $slug );
		$edit     = $is_own ? null : ( ( $edits ?? OwnerSkills::edits() )[ $slug ] ?? null );
		$own_text = $edit !== null && $original instanceof Skill && $edit['own_text'];

		return [
			'slug'      => $slug,
			'title'     => $skill->title(),
			'usedWhen'  => $skill->used_when(),
			'summary'   => $skill->summary(),
			'source'    => $skill->source(),
			'own'       => $is_own,
			'enabled'   => SkillSwitch::is_on( $slug ),
			'available' => $status['available'],
			'status'    => $status['label'],
			'body'      => $skill->body(),
			'edited'    => $edit !== null ? OwnerSkills::last_edit( $slug ) : null,
			'ownText'   => $own_text,
			'updated'   => $own_text && $edit['original'] !== OwnerSkills::digest( $original->body() ),
			'changed'   => $original instanceof Skill ? $original->changed() : '',
			'version'   => $original instanceof Skill ? $original->version() : '',
			'editable'  => OwnerSkills::editable( $skill ),
			'conflict'  => $is_own ? SkillRegistry::shadowed_by( $slug ) : null,
			'abilities' => array_map(
				static function ( string $id ): array {
					// Not on this site, such as a WooCommerce ability without WooCommerce: not "switched off".
					$registered = function_exists( 'wp_has_ability' ) && wp_has_ability( $id );

					return [
						'id'         => $id,
						'label'      => AbilitiesRegistry::label_for( $id ),
						'registered' => $registered,
						'enabled'    => $registered && AbilitiesState::is_enabled( $id ),
					];
				},
				$skill->abilities()
			),
		];
	}

	/**
	 * Every ability a skill can be linked to, by category and name.
	 *
	 * @return list<array{id: string, label: string, category: string}>
	 * @since 1.7.0
	 */
	private static function abilities(): array {
		$protected  = AbilitiesRegistry::get_protected_abilities();
		$categories = function_exists( 'wp_get_ability_categories' ) ? wp_get_ability_categories() : [];
		$list       = [];

		foreach ( AbilitiesRegistry::get_all_raw() as $ability ) {
			$id = $ability->get_name();
			if ( in_array( $id, $protected, true ) ) {
				continue;
			}

			$list[] = [
				'id'       => $id,
				'label'    => $ability->get_label(),
				'category' => AbilitiesPayload::category_label( $ability->get_category(), $categories ),
			];
		}

		usort( $list, static fn( array $a, array $b ): int => [ strtolower( $a['category'] ), strtolower( $a['label'] ) ] <=> [ strtolower( $b['category'] ), strtolower( $b['label'] ) ] );

		return $list;
	}
}
