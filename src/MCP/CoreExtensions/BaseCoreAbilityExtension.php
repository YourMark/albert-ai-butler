<?php
/**
 * The defaults of an extension to a core ability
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
 * An extension that adds nothing until a subclass says what.
 *
 * @internal Albert's own; not an API for other plugins.
 *
 * @since 1.7.0
 */
abstract class BaseCoreAbilityExtension implements CoreAbilityExtension {

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function output_properties(): array {
		return [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function item_properties(): array {
		return [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function check( array $extra, array $input ): ?WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		return null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function start( array $extra, array $input ): Closure { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		return static function (): void {};
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @since 1.7.0
	 */
	public function verify( array $result ): ?WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		return null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra  The extra input.
	 * @param array<string, mixed> $input  Core's own input.
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @since 1.7.0
	 */
	public function apply( array $extra, array $input, array $result ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Interface signature.
		return $result;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed>             $extra The extra input.
	 * @param array<string, mixed>             $input Core's own input.
	 * @param array<int, array<string, mixed>> $items Core's items.
	 *
	 * @since 1.7.0
	 */
	public function apply_items( array $extra, array $input, array $items ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		return [];
	}
}
