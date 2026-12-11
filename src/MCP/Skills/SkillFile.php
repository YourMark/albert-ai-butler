<?php
/**
 * One skill as a single Agent Skills `.md` file, in and out
 *
 * @package Albert
 * @subpackage MCP\Skills
 * @since      1.7.0
 */

namespace Albert\MCP\Skills;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Reads an uploaded skill file and writes a skill as one.
 *
 * Only `name`, `description`, the body, `metadata.title` and
 * `metadata.abilities` are used.
 * `allowed-tools` is read and ignored: a file never grants an assistant
 * anything, what it may do is set on the Abilities screen. `requires` is
 * ignored too, because the owner's own skills have no preconditions.
 *
 * @since 1.7.0
 */
final class SkillFile {

	/**
	 * Read an uploaded file.
	 *
	 * @param string $contents The file's text.
	 *
	 * @return array{name: string, title: string, summary: string, body: string, abilities: list<string>, ignored: list<string>}|WP_Error
	 * @since 1.7.0
	 */
	public static function read( string $contents ): array|WP_Error {
		if ( strlen( $contents ) > OwnerSkills::MAX_BYTES ) {
			return new WP_Error(
				'albert_skill_too_large',
				sprintf(
					/* translators: 1: size of the file, 2: the limit, both in KB. */
					__( 'This file is %1$s KB; a skill can be at most %2$s KB.', 'albert-ai-butler' ),
					number_format_i18n( strlen( $contents ) / 1024, 1 ),
					number_format_i18n( OwnerSkills::MAX_BYTES / 1024 )
				),
				[ 'status' => 400 ]
			);
		}

		$parsed = ( new SkillFileParser() )->parse( $contents );
		$name   = (string) $parsed['name'];

		if ( $name === '' ) {
			return new WP_Error( 'albert_skill_no_name', __( 'This file has no name. A skill file starts with a block between two --- lines that holds at least a name and a description.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}
		$refused = OwnerSkills::name_error( $name );
		if ( $refused !== null ) {
			return $refused;
		}
		if ( trim( (string) $parsed['description'] ) === '' ) {
			return new WP_Error( 'albert_skill_no_summary', __( 'This file has no description. Add a description under the name: one sentence on when to use this skill.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}
		if ( trim( $parsed['body'] ) === '' ) {
			return new WP_Error( 'albert_skill_empty', __( 'This file has no guide text after its name and description.', 'albert-ai-butler' ), [ 'status' => 400 ] );
		}

		$ignored = [];
		if ( preg_match( '/\A---[^\S\n]*\n(.*?)\n---/s', str_replace( "\r\n", "\n", $contents ), $match ) === 1 && preg_match( '/^allowed-tools\s*:/mi', $match[1] ) === 1 ) {
			$ignored[] = 'allowed-tools';
		}
		if ( $parsed['requires'] !== [] ) {
			$ignored[] = 'requires';
		}

		return [
			'name'      => $name,
			'title'     => $parsed['title'] !== '' ? $parsed['title'] : ucfirst( str_replace( '-', ' ', $name ) ),
			'summary'   => (string) $parsed['description'],
			'body'      => trim( $parsed['body'] ),
			'abilities' => $parsed['abilities'],
			'ignored'   => $ignored,
		];
	}

	/**
	 * Write a skill as it reaches the assistant, in the same format.
	 *
	 * @param Skill $skill The skill.
	 *
	 * @return string The file's text.
	 * @since 1.7.0
	 */
	public static function write( Skill $skill ): string {
		$lines = [
			'---',
			'name: ' . self::scalar( $skill->slug() ),
			'description: ' . self::scalar( (string) preg_replace( '/\s+/', ' ', trim( $skill->summary() ) ) ),
		];

		$lines[] = 'metadata:';
		$lines[] = '  title: ' . self::scalar( $skill->title() );
		if ( $skill->abilities() !== [] ) {
			$lines[] = '  abilities: ' . self::scalar( implode( ' ', $skill->abilities() ) );
		}

		$lines[] = '---';

		return implode( "\n", $lines ) . "\n\n" . $skill->body() . "\n";
	}

	/**
	 * A YAML string any parser reads back: single-quoted, or double-quoted when that needs no escape.
	 *
	 * @param string $value The value.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function scalar( string $value ): string {
		if ( ! str_contains( $value, "'" ) ) {
			return "'" . $value . "'";
		}
		if ( ! str_contains( $value, '"' ) && ! str_contains( $value, '\\' ) ) {
			return '"' . $value . '"';
		}

		return "'" . str_replace( "'", "''", $value ) . "'";
	}
}
