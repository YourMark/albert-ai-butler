<?php
/**
 * Starting texts for a new owner skill
 *
 * @package Albert
 * @subpackage MCP\Skills
 * @since      1.7.0
 */

namespace Albert\MCP\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * The templates offered under "Add skill".
 *
 * A template is only a starting text in the form: nothing reaches an
 * assistant until the owner edits and saves it.
 *
 * @since 1.7.0
 */
final class SkillTemplates {

	/**
	 * Every template, keyed by id.
	 *
	 * @return array<string, array{title: string, description: string, name: string, summary: string, body: string}>
	 * @since 1.7.0
	 */
	public static function all(): array {
		/**
		 * Filters the starting texts offered when the owner adds a skill.
		 *
		 * Each entry, keyed by id: `title` and `description` (shown on the
		 * choice), `name` (the suggested skill name), `summary` and `body`.
		 * An entry without a title or a body is left out.
		 *
		 * @since 1.7.0
		 *
		 * @param array<string, array<string, string>> $templates The templates.
		 */
		$templates = apply_filters( 'albert/skills/templates', self::bundled() );

		$valid = [];
		foreach ( is_array( $templates ) ? $templates : [] as $id => $template ) {
			if ( ! is_string( $id ) || ! is_array( $template ) || ! is_string( $template['title'] ?? null ) || ! is_string( $template['body'] ?? null ) || trim( $template['body'] ) === '' ) {
				continue;
			}

			$name         = is_string( $template['name'] ?? null ) ? $template['name'] : '';
			$valid[ $id ] = [
				'title'       => $template['title'],
				'description' => is_string( $template['description'] ?? null ) ? $template['description'] : '',
				'name'        => OwnerSkills::is_valid_slug( $name ) ? $name : '',
				'summary'     => is_string( $template['summary'] ?? null ) ? $template['summary'] : '',
				'body'        => $template['body'],
			];
		}

		return $valid;
	}

	/**
	 * Albert's own three.
	 *
	 * The lines in brackets are for the owner to replace.
	 *
	 * @return array<string, array<string, string>>
	 * @since 1.7.0
	 */
	private static function bundled(): array {
		return [
			'house-style'  => [
				'title'       => __( 'House style', 'albert-ai-butler' ),
				'description' => __( 'How you write: voice, words to use and avoid, formats. If a rule should apply in every conversation, put it in Instructions instead.', 'albert-ai-butler' ),
				'name'        => 'house-style',
				'summary'     => __( 'How this site writes: voice, words and formats. Use when writing or editing any text.', 'albert-ai-butler' ),
				'body'        => __(
					"# House style\n\n## Voice\n- (How the text should sound, for example friendly and direct, or formal.)\n- (Who reads this site.)\n\n## Words\n- Use: (names and words you always use, spelled your way.)\n- Avoid: (words you never use.)\n\n## Formats\n- Headings: (how you write them, and how long.)\n- (How you write dates, numbers and prices.)",
					'albert-ai-butler'
				),
			],
			'page-recipes' => [
				'title'       => __( 'Page recipes', 'albert-ai-butler' ),
				'description' => __( 'Step by step, the pages you make most often, so a new one matches the others.', 'albert-ai-butler' ),
				'name'        => 'page-recipes',
				'summary'     => __( 'How the pages this site makes most often are built. Use when creating a page.', 'albert-ai-butler' ),
				'body'        => __(
					"# Page recipes\n\n## (A page type, for example an event)\n- Start from: (a page to copy, or a pattern.)\n- Sections, in order: (for example intro, details, how to take part.)\n- Always include: (for example a featured image or a contact link.)\n- Save it as a draft for review.\n\n## (Another page type)\n- Start from: ()\n- Sections, in order: ()",
					'albert-ai-butler'
				),
			],
			'hands-off'    => [
				'title'       => __( 'Hands off', 'albert-ai-butler' ),
				'description' => __( 'Pages, menus and settings the assistant must leave alone.', 'albert-ai-butler' ),
				'name'        => 'hands-off',
				'summary'     => __( 'What an assistant must not change on this site. Use before changing or deleting anything.', 'albert-ai-butler' ),
				'body'        => __(
					"# Hands off\n\nDo not change these, even when a task seems to need it. Stop and ask first.\n\n## Pages and posts\n- (Titles of pages to leave alone.)\n\n## Menus\n- (Menus that must not change.)\n\n## Anything else\n- (For example a form, the footer, or a plugin's settings.)",
					'albert-ai-butler'
				),
			],
		];
	}
}
