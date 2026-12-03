<?php
/**
 * Find New Abilities Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Abilities
 * @since      1.7.0
 */

namespace Albert\Abilities\WordPress\Abilities;

use Albert\Abstracts\BaseAbility;
use Albert\Core\AbilitiesRegistry;
use Albert\Core\AbilitiesState;
use Albert\Core\AbilityReview;
use Albert\Core\AnnotationPresenter;
use Albert\Core\Annotations;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the abilities added since the owner saved their toggles that nobody has
 * reviewed yet, the same list the Abilities screen's "New" filter shows.
 *
 * Read-only by design: switching one on widens what an assistant may do, so it
 * stays the owner's choice on the screen.
 *
 * @since 1.7.0
 */
class FindNewAbilities extends BaseAbility {

	/**
	 * Constructor.
	 *
	 * @since 1.7.0
	 */
	public function __construct() {
		$this->id          = 'albert/find-new-abilities';
		$this->label       = __( 'Find New Abilities', 'albert-ai-butler' );
		$this->description = __( 'List the abilities added to this site since the owner last reviewed them; they stay switched off for assistants until the owner switches them on. Use it when the person asks what is new or why an ability is unavailable.', 'albert-ai-butler' );
		$this->category    = 'site';
		$this->group       = 'abilities';

		$this->input_schema  = $this->get_input_schema();
		$this->output_schema = $this->get_output_schema();

		$this->meta = [
			'mcp'         => [
				'public' => true,
			],
			'annotations' => Annotations::read(
				'You cannot switch these abilities on or mark them as reviewed. Tell the person what each one does and give them review_url, where they choose.'
			),
		];

		parent::__construct();
	}

	/**
	 * Get the input schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.7.0
	 */
	private function get_input_schema(): array {
		return [
			'type'                 => 'object',
			'properties'           => [],
			'additionalProperties' => false,
			'default'              => [],
		];
	}

	/**
	 * Get the output schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.7.0
	 */
	private function get_output_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'abilities'  => [
					'type'        => 'array',
					'description' => 'Newest first.',
					'items'       => [
						'type'       => 'object',
						'properties' => [
							'id'          => [ 'type' => 'string' ],
							'label'       => [ 'type' => 'string' ],
							'description' => [ 'type' => 'string' ],
							'operation'   => [
								'type'        => 'string',
								'enum'        => [ 'read', 'write', 'destructive', 'undeclared' ],
								'description' => 'What the ability does to the site, as the Abilities screen labels it.',
							],
							'source'      => [
								'type'        => 'string',
								'description' => 'The plugin or part of WordPress that provides it.',
							],
							'first_seen'  => [
								'type'        => 'string',
								'description' => 'When Albert first saw it, ISO 8601 in UTC.',
							],
							'enabled'     => [
								'type'        => 'boolean',
								'description' => 'Whether assistants may use it now. Usually false; true when the site\'s configuration switches it on regardless.',
							],
						],
					],
				],
				'total'      => [ 'type' => 'integer' ],
				'review_url' => [
					'type'        => 'string',
					'description' => 'The Abilities screen, filtered to these abilities.',
				],
			],
			'required'   => [ 'abilities', 'total', 'review_url' ],
		];
	}

	/**
	 * Only people who may switch abilities on can see which are waiting.
	 *
	 * @return bool|WP_Error True if permitted, WP_Error with details otherwise.
	 * @since 1.7.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->require_capability( 'manage_options' );
	}

	/**
	 * Execute the ability.
	 *
	 * @param array<string, mixed> $args Input parameters (none).
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function execute( array $args ): array|WP_Error {
		$registry = AbilitiesRegistry::get_all_raw();
		$pending  = AbilityReview::registered();

		arsort( $pending );

		$abilities = [];
		foreach ( $pending as $id => $first_seen ) {
			$ability     = $registry[ $id ];
			$meta        = (array) $ability->get_meta();
			$annotations = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : [];
			$chips       = AnnotationPresenter::chips_for( $annotations, $id );

			$abilities[] = [
				'id'          => $id,
				'label'       => $ability->get_label(),
				'description' => $ability->get_description(),
				'operation'   => $chips[0]['key'] ?? 'undeclared',
				'source'      => AbilitiesRegistry::get_ability_source( $id )['label'],
				'first_seen'  => gmdate( 'c', $first_seen ),
				'enabled'     => AbilitiesState::is_enabled( $id ),
			];
		}

		return [
			'abilities'  => $abilities,
			'total'      => count( $abilities ),
			'review_url' => AbilityReview::url(),
		];
	}
}
