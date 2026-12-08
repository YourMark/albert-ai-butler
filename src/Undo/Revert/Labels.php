<?php
/**
 * Albert's words for what a change did.
 *
 * @package Albert
 * @subpackage Undo\Revert
 * @since      1.7.0
 */

namespace Albert\Undo\Revert;

defined( 'ABSPATH' ) || exit;

use Albert\Undo\Entity;

/**
 * Plain labels written by Albert from the recorded data, never by the
 * assistant: "Changed the title", "Changed the featured image".
 *
 * @since 1.7.0
 */
final class Labels {

	/**
	 * A label for one changed field or entity.
	 *
	 * @param Entity      $entity    The entity.
	 * @param string|null $field     The field, for a row entity; null for a whole entity.
	 * @param string      $operation create, update or delete.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function part( Entity $entity, ?string $field, string $operation ): string {
		if ( $operation === 'create' ) {
			/* translators: %s: what was created, such as "page" or "custom field color". */
			return sprintf( __( 'Created the %s', 'albert-ai-butler' ), self::noun( $entity ) );
		}
		if ( $operation === 'delete' ) {
			/* translators: %s: what was deleted. */
			return sprintf( __( 'Deleted the %s', 'albert-ai-butler' ), self::noun( $entity ) );
		}

		if ( $field !== null && in_array( $entity->type, [ Entity::POST, Entity::COMMENT, Entity::USER ], true ) ) {
			/* translators: %s: the field, such as "title". */
			return sprintf( __( 'Changed the %s', 'albert-ai-butler' ), self::field( $field ) );
		}

		/* translators: %s: what changed, such as "featured image". */
		return sprintf( __( 'Changed the %s', 'albert-ai-butler' ), self::noun( $entity ) );
	}

	/**
	 * A row field in words.
	 *
	 * @param string $field The column.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function field( string $field ): string {
		$names = [
			'post_title'       => __( 'title', 'albert-ai-butler' ),
			'post_content'     => __( 'content', 'albert-ai-butler' ),
			'post_excerpt'     => __( 'excerpt', 'albert-ai-butler' ),
			'post_status'      => __( 'status', 'albert-ai-butler' ),
			'post_name'        => __( 'slug', 'albert-ai-butler' ),
			'post_date'        => __( 'date', 'albert-ai-butler' ),
			'post_date_gmt'    => __( 'date', 'albert-ai-butler' ),
			'post_author'      => __( 'author', 'albert-ai-butler' ),
			'post_parent'      => __( 'parent', 'albert-ai-butler' ),
			'menu_order'       => __( 'order', 'albert-ai-butler' ),
			'comment_status'   => __( 'comment setting', 'albert-ai-butler' ),
			'comment_content'  => __( 'comment text', 'albert-ai-butler' ),
			'comment_approved' => __( 'comment status', 'albert-ai-butler' ),
			'display_name'     => __( 'display name', 'albert-ai-butler' ),
			'user_email'       => __( 'email address', 'albert-ai-butler' ),
			'user_url'         => __( 'website', 'albert-ai-butler' ),
		];

		return $names[ $field ] ?? str_replace( '_', ' ', $field );
	}

	/**
	 * An entity as a noun.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function noun( Entity $entity ): string {
		$parts = $entity->parts;

		switch ( $entity->type ) {
			case Entity::POST:
				$type     = get_post_type_object( (string) get_post_type( (int) $parts[0] ) );
				$singular = $type !== null && isset( $type->labels->singular_name ) ? strtolower( (string) $type->labels->singular_name ) : __( 'post', 'albert-ai-butler' );
				return $singular;

			case Entity::META:
				if ( ( $parts[2] ?? '' ) === '_thumbnail_id' ) {
					return __( 'featured image', 'albert-ai-butler' );
				}
				/* translators: %s: meta key. */
				return sprintf( __( 'custom field %s', 'albert-ai-butler' ), $parts[2] ?? '' );

			case Entity::RELATIONSHIPS:
				$taxonomy = get_taxonomy( $parts[1] ?? '' );
				return $taxonomy !== false && isset( $taxonomy->labels->name ) ? strtolower( (string) $taxonomy->labels->name ) : (string) ( $parts[1] ?? '' );

			case Entity::OPTION:
				/* translators: %s: option name. */
				return sprintf( __( 'setting %s', 'albert-ai-butler' ), $parts[0] );

			case Entity::TERM:
				$term = get_term( (int) $parts[0] );
				return $term instanceof \WP_Term ? sprintf( '%s "%s"', strtolower( (string) ( get_taxonomy( $term->taxonomy )->labels->singular_name ?? $term->taxonomy ) ), $term->name ) : __( 'term', 'albert-ai-butler' );

			case Entity::COMMENT:
				return __( 'comment', 'albert-ai-butler' );

			case Entity::USER:
				return __( 'account', 'albert-ai-butler' );
		}

		return (string) ( $parts[1] ?? $parts[0] );
	}
}
