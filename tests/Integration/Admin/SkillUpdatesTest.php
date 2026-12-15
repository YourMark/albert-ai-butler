<?php
/**
 * Integration tests for the notice that Albert changed one of its skills.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\SkillUpdates;
use Albert\Core\AbilitiesState;
use Albert\MCP\Skills\OwnerSkills;
use Albert\MCP\Skills\SkillRegistry;
use Albert\MCP\Skills\SkillSwitch;
use Albert\Tests\TestCase;

/**
 * An update is played by lowering the version this site accepted.
 *
 * @covers \Albert\Admin\SkillUpdates
 */
class SkillUpdatesTest extends TestCase {

	/**
	 * Start from a site that has never recorded versions.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		OwnerSkills::register_post_type();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		// Writing is off by default, and a skill about abilities that are all off is not offered.
		update_option( AbilitiesState::SAVED_OPTION, true );
		delete_option( SkillUpdates::OPTION );
		delete_option( SkillSwitch::OPTION );
		SkillRegistry::reset_cache();
	}

	/**
	 * Drop the memo.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		SkillRegistry::reset_cache();
		parent::tear_down();
	}

	/**
	 * A plain update raises nothing: the skill already follows it.
	 *
	 * @return void
	 */
	public function test_an_unedited_update_raises_nothing(): void {
		$this->assertSame( [], $this->items(), 'Nothing recorded yet.' );

		( new SkillUpdates() )->record();
		$this->assertSame( [], $this->items(), 'The first versions are no update.' );

		$this->play_update( 'menus' );
		$this->assertSame( [], $this->items() );
	}

	/**
	 * Recording for a new plugin version keeps what was accepted, so the update still shows.
	 *
	 * @return void
	 */
	public function test_recording_again_hides_no_update(): void {
		( new SkillUpdates() )->record();
		$this->edit( 'menus' );
		$this->play_update( 'menus' );
		$stored = get_option( SkillUpdates::OPTION );
		unset( $stored['skills']['media-alt-text'] );
		update_option( SkillUpdates::OPTION, [ 'albert' => '0' ] + $stored );

		( new SkillUpdates() )->record();

		$this->assertCount( 1, $this->items(), 'Menus is still new; a skill not seen before is no update.' );
		$this->assertSame( $this->version( 'media-alt-text' ), get_option( SkillUpdates::OPTION )['skills']['media-alt-text'] );
	}

	/**
	 * An owner who edited the text is asked to choose, until they go back or keep theirs.
	 *
	 * @return void
	 */
	public function test_an_edited_skill_asks_to_choose(): void {
		( new SkillUpdates() )->record();
		$this->edit( 'menus' );
		$this->play_update( 'menus' );
		$items = $this->items();

		$this->assertCount( 1, $items );
		$this->assertSame( 'skill-updated:menus:' . $this->version( 'menus' ), $items[0]['id'] );
		$this->assertSame( 'warning', $items[0]['tone'] );
		$this->assertSame( 'Choose version', $items[0]['action']['label'] );
		$this->assertStringContainsString( 'skill=menus', $items[0]['action']['url'] );
		$this->assertTrue( $items[0]['dismissible'] );
		$this->assertStringContainsString( 'of the Menus skill is available', $this->items()[0]['title'] );
		$this->assertStringContainsString( 'that text until you choose', $this->items()[0]['detail'] );

		( new SkillUpdates() )->register_hooks();
		OwnerSkills::restore( 'menus' );
		SkillRegistry::reset_cache();

		$this->assertSame( [], $this->items() );
	}

	/**
	 * Text that already starts from the new version has nothing to choose.
	 *
	 * @return void
	 */
	public function test_an_edit_of_the_current_text_is_not_reported(): void {
		( new SkillUpdates() )->record();
		OwnerSkills::save(
			'customised',
			'menus',
			[
				'title'    => '',
				'body'     => 'Mine.',
				'original' => OwnerSkills::digest( SkillRegistry::original( 'menus' )->body() ),
			]
		);
		SkillRegistry::reset_cache();
		$this->play_update( 'menus' );

		$this->assertSame( [], $this->items() );
	}

	/**
	 * A skill that is switched off reaches nobody, so its update waits.
	 *
	 * @return void
	 */
	public function test_a_switched_off_skill_is_not_reported(): void {
		( new SkillUpdates() )->record();
		$this->edit( 'menus' );
		$this->play_update( 'menus' );
		$this->assertCount( 1, $this->items(), 'Reported while it is on.' );
		update_option( SkillSwitch::OPTION, [ 'menus' ] );
		$this->assertSame( [], $this->items() );

		delete_option( SkillSwitch::OPTION );
		update_option( AbilitiesState::OPTION, SkillRegistry::original( 'menus' )->abilities() );
		$this->assertSame( [], $this->items(), 'Nor one whose abilities are all off.' );
	}

	/**
	 * Edit a skill's text, starting from an older text of Albert's.
	 *
	 * @param string $slug The skill.
	 *
	 * @return void
	 */
	private function edit( string $slug ): void {
		OwnerSkills::save(
			'customised',
			$slug,
			[
				'title'     => '',
				'body'      => 'Mine.',
				'abilities' => OwnerSkills::SAME_ABILITIES,
				'original'  => OwnerSkills::digest( 'An older text of Albert.' ),
			]
		);
		SkillRegistry::reset_cache();
	}

	/**
	 * Make the version this site accepted older than the current one.
	 *
	 * @param string $slug The skill.
	 *
	 * @return void
	 */
	private function play_update( string $slug ): void {
		$stored                    = get_option( SkillUpdates::OPTION );
		$stored['skills'][ $slug ] = '0';
		update_option( SkillUpdates::OPTION, $stored );
	}

	/**
	 * The current version of a skill.
	 *
	 * @param string $slug The skill.
	 *
	 * @return string
	 */
	private function version( string $slug ): string {
		return SkillRegistry::original( $slug )->version();
	}

	/**
	 * The items added.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function items(): array {
		return ( new SkillUpdates() )->add_attention_items( [] );
	}
}
