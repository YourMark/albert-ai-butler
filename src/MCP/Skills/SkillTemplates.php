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
 * The examples offered under "Add skill".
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
	 * @return array<string, array{title: string, description: string, used_when: string, body: string}>
	 * @since 1.7.0
	 */
	public static function all(): array {
		/**
		 * Filters the starting texts offered when the owner adds a skill.
		 *
		 * Each entry, keyed by id: `title` (the choice, and the suggested
		 * name), `description` (shown under it), `used_when` (one sentence)
		 * and `body`. An entry without a title or a body is left out.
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

			$valid[ $id ] = [
				'title'       => $template['title'],
				'description' => is_string( $template['description'] ?? null ) ? $template['description'] : '',
				'used_when'   => is_string( $template['used_when'] ?? null ) ? $template['used_when'] : '',
				'body'        => $template['body'],
			];
		}

		return $valid;
	}

	/**
	 * Albert's own three.
	 *
	 * The words in square brackets are for the owner to replace.
	 *
	 * @return array<string, array<string, string>>
	 * @since 1.7.0
	 */
	private static function bundled(): array {
		return [
			'house-style'  => [
				'title'       => __( 'House style', 'albert-ai-butler' ),
				'description' => __( 'How you write: tone, words to use and avoid.', 'albert-ai-butler' ),
				'used_when'   => __( 'When writing or editing text on this site.', 'albert-ai-butler' ),
				'body'        => __(
					"# Tone\n\n- Write to the reader as \"you\".\n- Keep sentences short and skip jargon.\n\n# Words\n\n- Always write these names like this: [YOUR NAMES AND PRODUCTS]\n- Never use: [YOUR WORDS TO AVOID]\n\n# Dates and numbers\n\n- Write dates like this: [YOUR WAY OF WRITING DATES]",
					'albert-ai-butler'
				),
			],
			'page-recipes' => [
				'title'       => __( 'Page recipes', 'albert-ai-butler' ),
				'description' => __( 'Step by step, the pages you make most often.', 'albert-ai-butler' ),
				'used_when'   => __( 'When creating a page.', 'albert-ai-butler' ),
				'body'        => __(
					"# [A KIND OF PAGE, FOR EXAMPLE AN EVENT]\n\n1. Start from a copy of [A PAGE THAT IS A GOOD EXAMPLE].\n2. Use these sections, in this order: [YOUR SECTIONS].\n3. Always include [WHAT MAY NEVER BE MISSING, FOR EXAMPLE A CONTACT LINK].\n4. Save it as a draft, so someone can check it first.",
					'albert-ai-butler'
				),
			],
			'hands-off'    => [
				'title'       => __( 'Hands off', 'albert-ai-butler' ),
				'description' => __( 'What your assistant must leave alone.', 'albert-ai-butler' ),
				'used_when'   => __( 'Before changing or deleting anything.', 'albert-ai-butler' ),
				'body'        => __(
					"Do not change these, even when a task seems to need it. **Stop and ask first.**\n\n- Pages: [PAGES TO LEAVE ALONE]\n- Menus: [MENUS TO LEAVE ALONE]\n- Anything else: [FOR EXAMPLE A FORM OR THE FOOTER]",
					'albert-ai-butler'
				),
			],
		];
	}
}
