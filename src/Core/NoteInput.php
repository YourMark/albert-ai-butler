<?php
/**
 * The optional `note` input Albert adds to write abilities.
 *
 * @package Albert
 * @subpackage Core
 * @since      1.7.0
 */

namespace Albert\Core;

defined( 'ABSPATH' ) || exit;


/**
 * One place that knows whether an ability's `note` is Albert's: a one-line
 * reason for the site owner, kept with the recorded change and never passed
 * to the ability.
 *
 * An ability may declare a `note` of its own (a WooCommerce order note is
 * text a customer reads). That one is the ability's input and is never read
 * as the assistant's reason, so every reader asks {@see self::is_albert_note()}
 * instead of looking for the key.
 *
 * @since 1.7.0
 */
final class NoteInput {

	/**
	 * The input's name.
	 *
	 * @var string
	 */
	public const NAME = 'note';

	/**
	 * What an update that only carried a note says.
	 *
	 * @var string
	 */
	public const NOTHING_CHANGED = 'Nothing changed: a note alone is not a change. Send at least one field to change.';

	/**
	 * Longest note, in characters.
	 *
	 * @var int
	 */
	public const MAX_LENGTH = 140;

	/**
	 * Abilities whose `note` is Albert's, by id.
	 *
	 * @var array<string, true>
	 */
	private static array $abilities = [];

	/**
	 * The schema of the input.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public static function schema(): array {
		return [
			'type'        => 'string',
			'maxLength'   => self::MAX_LENGTH,
			'description' => 'Optional one-line reason, shown to the site owner',
		];
	}

	/**
	 * Record that an ability was given Albert's `note`.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public static function mark( string $ability_id ): void {
		self::$abilities[ strtolower( $ability_id ) ] = true;
	}

	/**
	 * Whether an ability's `note` input is Albert's.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function is_albert_note( string $ability_id ): bool {
		return isset( self::$abilities[ strtolower( $ability_id ) ] );
	}

	/**
	 * The assistant's note in an input, when the ability's `note` is Albert's.
	 *
	 * @param string $ability_id The ability.
	 * @param mixed  $input      Its input.
	 *
	 * @return mixed The note as sent, or null.
	 * @since 1.7.0
	 */
	public static function of( string $ability_id, $input ) {
		return is_array( $input ) && self::is_albert_note( $ability_id ) ? ( $input[ self::NAME ] ?? null ) : null;
	}

	/**
	 * An input without Albert's note; an ability's own `note` is kept.
	 *
	 * @param string               $ability_id The ability.
	 * @param array<string, mixed> $input      Its input.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public static function without( string $ability_id, array $input ): array {
		if ( self::is_albert_note( $ability_id ) ) {
			unset( $input[ self::NAME ] );
		}

		return $input;
	}

	/**
	 * Whether a call names only its target, once Albert's note is taken out.
	 *
	 * Such a call ran as a no-op in 1.6.0, where `note` was an ignored key, so
	 * it still runs; the ability then says nothing changed.
	 *
	 * @param array<string, mixed> $args The ability's input, without Albert's note.
	 * @param string               $key  The input that names the target.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function only_target( array $args, string $key = 'id' ): bool {
		return array_diff( array_keys( $args ), [ $key ] ) === [];
	}
}
