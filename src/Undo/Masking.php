<?php
/**
 * Personal data in change previews, masked as the privacy mode says.
 *
 * @package Albert
 * @subpackage Undo
 * @since      1.7.0
 */

namespace Albert\Undo;

defined( 'ABSPATH' ) || exit;

use Albert\OAuth\Server\ConnectionContext;
use Albert\Privacy\Anonymizer;
use Albert\Privacy\PrivacyMode;

/**
 * The one place a recorded value is masked before it is shown: the history's
 * before and after, a plan's was and now, and the parts of a result. Uses
 * the Anonymizer's key list, the same one Albert's own abilities answer with,
 * keyed by the field, meta key or option name.
 *
 * Who sees what ({@see self::applies_to_viewer()}): privacy mode is about what
 * an assistant reads back. So the assistant lane (find-changes, revert-change,
 * any call over an Albert connection) is always masked as the mode says. On
 * the Changes screen an administrator (`manage_options`) sees the real values
 * whatever the mode; everyone else there is masked as the mode says. Privacy
 * mode Off shows values as stored to all.
 *
 * @since 1.7.0
 */
final class Masking {

	/**
	 * A value of an entity's field as the screen may show it.
	 *
	 * @param Entity      $entity The entity.
	 * @param string|null $field  The row field, or null for a whole entity (meta, option).
	 * @param string|null $text      The text, already shortened by {@see Preview::text()}.
	 * @param bool        $assistant Whether it is for an assistant (the chat lane).
	 *
	 * @return string|null Null when the value is never shown.
	 * @since 1.7.0
	 */
	public static function text( Entity $entity, ?string $field, ?string $text, bool $assistant = false ): ?string {
		if ( $text === null || $text === '' || ! self::applies_to_viewer( $assistant ) ) {
			return $text;
		}

		$key = match ( $entity->type ) {
			Entity::META   => (string) ( $entity->parts[2] ?? '' ),
			Entity::OPTION => (string) ( $entity->parts[0] ?? '' ),
			default        => (string) $field,
		};
		if ( $key === '' ) {
			return $text;
		}

		$person = $entity->type === Entity::USER || ( $entity->type === Entity::META && ( $entity->parts[0] ?? '' ) === 'user' );
		$masked = Anonymizer::anonymize( [ $key => $text ], [ 'mask_context_names' => $person ] );

		if ( ! array_key_exists( $key, $masked ) || ! is_scalar( $masked[ $key ] ) ) {
			return null;
		}

		$value = (string) $masked[ $key ];

		return $value === '' ? __( '(hidden for privacy)', 'albert-ai-butler' ) : $value;
	}

	/**
	 * Whether values are masked for whoever reads them now: always for an
	 * assistant (asked for, or any request over an Albert connection), never
	 * for an administrator on the screen, and as the privacy mode says for
	 * anyone else.
	 *
	 * @param bool $assistant Whether it is for an assistant (the chat lane).
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function applies_to_viewer( bool $assistant = false ): bool {
		if ( PrivacyMode::resolve() === PrivacyMode::Off ) {
			return false;
		}

		if ( $assistant || ConnectionContext::client_id() !== null ) {
			return true;
		}

		return ! current_user_can( 'manage_options' );
	}
}
