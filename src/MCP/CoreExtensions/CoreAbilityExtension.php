<?php
/**
 * An extension to one of WordPress's core abilities
 *
 * @package Albert
 * @subpackage MCP\CoreExtensions
 * @since      1.7.0
 */

namespace Albert\MCP\CoreExtensions;

defined( 'ABSPATH' ) || exit;

use Closure;
use WP_Error;

/**
 * Optional input and output a core ability gets on MCP calls Albert extends.
 *
 * Core runs with core's own input; the extension only shapes the query core
 * makes while its callback runs, and adds optional output afterwards, to the
 * result or to each of its items. A property core (or another plugin) already
 * declares is left to them. Several extensions may extend one ability.
 * {@see BaseCoreAbilityExtension} does nothing by default.
 *
 * @internal Albert's own; not an API for other plugins.
 *
 * @since 1.7.0
 */
interface CoreAbilityExtension {

	/**
	 * The core ability extended.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public function ability(): string;

	/**
	 * Extra input properties, keyed by the input object they go in: `''` for the top level, or `where`.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 * @since 1.7.0
	 */
	public function input_properties(): array;

	/**
	 * Extra top-level output properties.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	public function output_properties(): array;

	/**
	 * Extra properties of each item in core's `items` list.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	public function item_properties(): array;

	/**
	 * The line added to the description, naming only the properties offered.
	 *
	 * @param list<string> $properties The extra input properties offered.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public function description( array $properties ): string;

	/**
	 * Refuse extra input that cannot be honoured, before anything runs.
	 *
	 * @param array<string, mixed> $extra The extra input, valid against its schema.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @return WP_Error|null
	 * @since 1.7.0
	 */
	public function check( array $extra, array $input ): ?WP_Error;

	/**
	 * Start shaping core's query; runs after core's permission check passed.
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @return Closure Stops it again; safe to call more than once.
	 * @since 1.7.0
	 */
	public function start( array $extra, array $input ): Closure;

	/**
	 * Refuse a result core made without the extra input, such as when another plugin changed its query.
	 *
	 * Without this an unfiltered list would pass for a match.
	 *
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @return WP_Error|null Null when the result stands.
	 * @since 1.7.0
	 */
	public function verify( array $result ): ?WP_Error;

	/**
	 * Add the extra output to core's result.
	 *
	 * @param array<string, mixed> $extra  The extra input.
	 * @param array<string, mixed> $input  Core's own input.
	 * @param array<string, mixed> $result Core's result, already masked by privacy mode.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function apply( array $extra, array $input, array $result ): array;

	/**
	 * The extra output for core's items, by their index in `items`.
	 *
	 * @param array<string, mixed>             $extra The extra input.
	 * @param array<string, mixed>             $input Core's own input.
	 * @param array<int, array<string, mixed>> $items Core's items, already masked by privacy mode.
	 *
	 * @return array<int, array<string, mixed>>
	 * @since 1.7.0
	 */
	public function apply_items( array $extra, array $input, array $items ): array;
}
