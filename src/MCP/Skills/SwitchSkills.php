<?php
/**
 * Skills that follow a Switch
 *
 * @package Albert
 * @subpackage MCP\Skills
 * @since      1.7.0
 */

namespace Albert\MCP\Skills;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;

/**
 * Offers to link skills to the replacement when Switch turns the abilities they are linked to off.
 *
 * A skill linked only to switched-off abilities stops reaching the assistant,
 * and one also linked elsewhere no longer comes with the read call. The
 * owner's own skills are relinked when the box stays ticked; the old links
 * stay, so Undo needs nothing. Skills this cannot relink get a note.
 *
 * @since 1.7.0
 */
class SwitchSkills implements Hookable {

	/**
	 * Prefix of the dialog item ids, followed by the skill slug.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const ITEM_PREFIX = 'albert/skill:';

	/**
	 * Items the last switch could not link.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	private array $failed = [];

	/**
	 * Register the hooks.
	 *
	 * Early, so the skills come before the items add-ons add.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'albert/abilities/switch_items', [ $this, 'switch_items' ], 5, 3 );
		add_action( 'albert/abilities/switched', [ $this, 'switched' ], 10, 3 );
		add_filter( 'albert/abilities/switch_failures', [ $this, 'failures' ] );
	}

	/**
	 * Add the skills the last switch could not link.
	 *
	 * @param mixed $failed Item ids so far.
	 *
	 * @return array<int, mixed>
	 * @since 1.7.0
	 */
	public function failures( mixed $failed ): array {
		return array_merge( is_array( $failed ) ? array_values( $failed ) : [], $this->failed );
	}

	/**
	 * Add an item per skill linked to an ability in the group but not to the replacement.
	 *
	 * @param mixed        $items    Items so far.
	 * @param list<string> $from_ids The abilities to switch off.
	 * @param string       $to_id    The replacement.
	 *
	 * @return array<int, mixed>
	 * @since 1.7.0
	 */
	public function switch_items( mixed $items, array $from_ids, string $to_id ): array {
		$items = is_array( $items ) ? array_values( $items ) : [];
		$to    = self::label( $to_id );

		foreach ( self::affected( $from_ids, $to_id ) as $slug => $skill ) {
			$from = wp_sprintf( '%l', array_map( [ self::class, 'label' ], array_values( array_intersect( $skill->abilities(), $from_ids ) ) ) );

			if ( self::relinkable( $skill ) ) {
				$items[] = [
					'id'      => self::ITEM_PREFIX . $slug,
					'label'   => sprintf(
						/* translators: 1: skill title, 2: ability being switched on */
						__( 'Link the skill %1$s to %2$s', 'albert-ai-butler' ),
						$skill->title(),
						$to
					),
					'ability' => '',
					'detail'  => sprintf(
						/* translators: %s: abilities being switched off */
						__( 'Now linked to %s; those links stay.', 'albert-ai-butler' ),
						$from
					),
					'copy'    => true,
					'checked' => true,
					'manual'  => [],
				];
				continue;
			}

			$items[] = [
				'id'      => self::ITEM_PREFIX . $slug,
				'label'   => sprintf(
					/* translators: 1: skill title, 2: abilities being switched off, 3: ability being switched on */
					__( 'The skill %1$s is linked to %2$s and cannot be linked to %3$s here, so the assistant no longer gets it with them.', 'albert-ai-butler' ),
					$skill->title(),
					$from,
					$to
				),
				'ability' => '',
				'detail'  => '',
				'copy'    => false,
				'checked' => false,
				'manual'  => [],
			];
		}

		return $items;
	}

	/**
	 * Link each ticked skill to the replacement.
	 *
	 * @param list<string>        $from_ids The abilities switched off.
	 * @param string              $to_id    The replacement.
	 * @param array<string, bool> $choices  The dialog's checkboxes, by item id.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function switched( array $from_ids, string $to_id, array $choices ): void {
		$this->failed = [];

		foreach ( self::affected( $from_ids, $to_id ) as $slug => $skill ) {
			if ( empty( $choices[ self::ITEM_PREFIX . $slug ] ) ) {
				continue;
			}
			if ( ! self::relinkable( $skill ) || ! OwnerSkills::link( $slug, $to_id, true ) ) {
				$this->failed[] = self::ITEM_PREFIX . $slug;
			}
		}
	}

	/**
	 * Skills linked to an ability in the group and not yet to the replacement.
	 *
	 * @param list<string> $from_ids The abilities to switch off.
	 * @param string       $to_id    The replacement.
	 *
	 * @return array<string, Skill>
	 * @since 1.7.0
	 */
	private static function affected( array $from_ids, string $to_id ): array {
		return array_filter(
			SkillRegistry::all(),
			static fn( Skill $skill ): bool => ! in_array( $to_id, $skill->abilities(), true ) && array_intersect( $skill->abilities(), $from_ids ) !== []
		);
	}

	/**
	 * Whether Switch can link the skill: one of the owner's own, which they may change.
	 *
	 * @param Skill $skill The skill.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function relinkable( Skill $skill ): bool {
		return isset( OwnerSkills::definitions()[ $skill->slug() ] ) && OwnerSkills::editable( $skill ) === true;
	}

	/**
	 * An ability's label, or its id.
	 *
	 * @param string $id The ability.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function label( string $id ): string {
		$ability = function_exists( 'wp_get_ability' ) && wp_has_ability( $id ) ? wp_get_ability( $id ) : null;

		return $ability !== null ? $ability->get_label() : $id;
	}
}
