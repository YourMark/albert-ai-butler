<?php
/**
 * Skill loader — exposes Albert skills as MCP prompts.
 *
 * @package Albert
 * @subpackage MCP\Skills
 * @since      1.2.0
 */

namespace Albert\MCP\Skills;

defined( 'ABSPATH' ) || exit;

use Albert\Context\SiteContext;
use WP\MCP\Domain\Prompts\McpPrompt;

/**
 * Turns skills into {@see McpPrompt}s.
 *
 * The prompts list and the skills index in `discover-abilities` name the same
 * skills: both read {@see SkillRegistry::available()}. The body is returned
 * verbatim as a single user message.
 *
 * @since 1.2.0
 * @since 1.7.0 Built from the registry instead of `albert/skills/files`.
 */
class SkillLoader {

	/**
	 * Constructor.
	 *
	 * Kept with its 1.6.0 signature for code that builds a loader; the parser is no longer used.
	 *
	 * @param SkillFileParser|null $parser Ignored since 1.7.0.
	 *
	 * @since 1.2.0
	 * @since 1.7.0 The parser is ignored.
	 */
	public function __construct( ?SkillFileParser $parser = null ) {
		unset( $parser );
	}

	/**
	 * The prompts available to the current user and connection now.
	 *
	 * A skill whose prompt cannot be built is skipped, so one bad skill never
	 * breaks the prompts channel.
	 *
	 * @return list<McpPrompt>
	 * @since 1.2.0
	 */
	public function prompts(): array {
		return self::build_all( SkillRegistry::available() );
	}

	/**
	 * One prompt per registered skill, for the server to register.
	 *
	 * The server is built on `rest_api_init`, before the request is
	 * authenticated, so who may see a skill is decided later: by
	 * {@see self::visible()} on `prompts/list` and by each prompt's permission
	 * check on `prompts/get`.
	 *
	 * @return list<McpPrompt>
	 * @since 1.7.0
	 */
	public function server_prompts(): array {
		return self::build_all( SkillRegistry::all() );
	}

	/**
	 * Keep the prompt records whose skill is available to the current user and connection. None for someone who may not read skills.
	 *
	 * @param array<int, mixed> $prompts Prompt records about to be listed.
	 *
	 * @return array<int, mixed>
	 * @since 1.7.0
	 */
	public static function visible( array $prompts ): array {
		$available = SiteContext::for_editors() ? SkillRegistry::available() : [];

		return array_values(
			array_filter(
				$prompts,
				static fn( $prompt ): bool => ! is_object( $prompt ) || ! method_exists( $prompt, 'getName' ) || isset( $available[ $prompt->getName() ] )
			)
		);
	}

	/**
	 * Build the prompts for a set of skills.
	 *
	 * @param array<string, Skill> $skills The skills.
	 *
	 * @return list<McpPrompt>
	 * @since 1.7.0
	 */
	private static function build_all( array $skills ): array {
		$prompts = [];

		foreach ( $skills as $skill ) {
			$prompt = self::build_prompt( $skill );
			if ( $prompt instanceof McpPrompt ) {
				$prompts[] = $prompt;
			}
		}

		return $prompts;
	}

	/**
	 * Build one prompt.
	 *
	 * Availability and the body are read when the prompt is fetched, not when it is built.
	 *
	 * @param Skill $skill The skill.
	 *
	 * @return McpPrompt|null
	 * @since 1.2.0
	 * @since 1.7.0 Takes a skill instead of a file path.
	 */
	private static function build_prompt( Skill $skill ): ?McpPrompt {
		if ( $skill->body() === '' ) {
			return null;
		}

		$slug   = $skill->slug();
		$config = [
			'name'        => $slug,
			'description' => $skill->summary(),
			'handler'     => static function () use ( $slug ): array {
				$current = SkillRegistry::available()[ $slug ] ?? null;
				if ( ! $current instanceof Skill ) {
					return [ 'messages' => [] ];
				}

				AbilitySkills::served( $slug, 'prompt' );

				return [
					'messages' => [
						[
							'role'    => 'user',
							'content' => [
								'type' => 'text',
								'text' => $current->body(),
							],
						],
					],
				];
			},
			// The transport's OAuth gate authenticates; this only asks whether the skill is offered to this user now.
			'permission'  => static fn(): bool => SiteContext::for_editors() && isset( SkillRegistry::available()[ $slug ] ),
		];

		if ( $skill->arguments() !== [] ) {
			$config['arguments'] = $skill->arguments();
		}

		$prompt = McpPrompt::fromArray( $config );

		return $prompt instanceof McpPrompt ? $prompt : null;
	}
}
