<?php
/**
 * Writes reverted values back through WordPress's own APIs.
 *
 * @package Albert
 * @subpackage Undo\Revert
 * @since      1.7.0
 */

namespace Albert\Undo\Revert;

defined( 'ABSPATH' ) || exit;

use Albert\Undo\Entity;
use Albert\Undo\Handlers\Registry;
use Albert\Undo\Handlers\Reverts;
use WP_Error;

/**
 * One write per entity, and its inverse for putting a step back when a later
 * step of the same revert fails.
 *
 * Core APIs, not raw rows: caches, counts and hooks stay right, and a revert
 * is recorded like any other change. Every value written is one the site
 * accepted before.
 *
 * @since 1.7.0
 */
final class Writer {

	public const POST_FIELDS    = 'post_fields';
	public const POST_TRASH     = 'post_trash';
	public const POST_RECREATE  = 'post_recreate';
	public const META_VALUES    = 'meta_values';
	public const TERMS          = 'terms';
	public const OPTION         = 'option';
	public const TERM_FIELDS    = 'term_fields';
	public const TERM_DELETE    = 'term_delete';
	public const COMMENT_FIELDS = 'comment_fields';
	public const COMMENT_TRASH  = 'comment_trash';
	public const USER_FIELDS    = 'user_fields';
	public const CUSTOM         = 'custom';

	/**
	 * Post fields WordPress derives or protects, never written back.
	 *
	 * @var array<int, string>
	 */
	private const POST_DERIVED = [ 'ID', 'post_modified', 'post_modified_gmt', 'comment_count', 'filter' ];

	/**
	 * Build a writer.
	 *
	 * @param Registry $handlers Handlers, for custom entities.
	 */
	public function __construct( private Registry $handlers ) {}

	/**
	 * Write one entity.
	 *
	 * @param Entity                    $entity The entity.
	 * @param string                    $op     One of the class constants.
	 * @param array<string, mixed>|null $values What to write; null removes it.
	 * @param array<string, string>     $expect The live field hashes the plan saw, for a handler.
	 *
	 * @return bool|WP_Error True when written.
	 * @since 1.7.0
	 */
	public function write( Entity $entity, string $op, ?array $values, array $expect = [] ) {
		$id = (int) $entity->parts[0];

		switch ( $op ) {
			case self::POST_FIELDS:
				return $this->post_fields( $id, (array) $values );

			case self::POST_TRASH:
				return wp_trash_post( $id ) ? true : self::failed();

			case self::POST_RECREATE:
				$row = (array) $values;
				unset( $row['ID'] );
				$row['import_id'] = $id;
				$new              = wp_insert_post( wp_slash( $row ), true );
				if ( is_wp_error( $new ) ) {
					return $new;
				}
				return (int) $new === $id ? true : self::failed();

			case self::META_VALUES:
				return self::meta( $entity, $values );

			case self::TERMS:
				$ids = [];
				foreach ( (array) ( $values['terms'] ?? [] ) as $row ) {
					$term = get_term_by( 'term_taxonomy_id', (int) $row['term_taxonomy_id'], $entity->parts[1] );
					if ( $term instanceof \WP_Term ) {
						$ids[] = (int) $term->term_id;
					}
				}
				$set = wp_set_object_terms( $id, $ids, $entity->parts[1] );
				return is_wp_error( $set ) ? $set : true;

			case self::OPTION:
				if ( $values === null ) {
					return delete_option( $entity->parts[0] ) || get_option( $entity->parts[0], null ) === null ? true : self::failed();
				}
				update_option( $entity->parts[0], maybe_unserialize( (string) $values['option_value'] ) );
				return true;

			case self::TERM_FIELDS:
				$taxonomy = (string) ( $values['taxonomies'][0]['taxonomy'] ?? '' );
				$updated  = wp_update_term(
					$id,
					$taxonomy,
					wp_slash(
						[
							'name'        => (string) ( $values['name'] ?? '' ),
							'slug'        => (string) ( $values['slug'] ?? '' ),
							'description' => (string) ( $values['taxonomies'][0]['description'] ?? '' ),
							'parent'      => max( 0, (int) ( $values['taxonomies'][0]['parent'] ?? 0 ) ),
						]
					)
				);
				return is_wp_error( $updated ) ? $updated : true;

			case self::TERM_DELETE:
				$term = get_term( $id );
				if ( ! $term instanceof \WP_Term || $term->taxonomy === '' ) {
					return true;
				}
				$deleted = wp_delete_term( $id, $term->taxonomy );
				return is_wp_error( $deleted ) ? $deleted : ( $deleted ? true : self::failed() );

			case self::COMMENT_FIELDS:
				$fields = array_diff_key( (array) $values, [ 'comment_ID' => 1 ] );
				$done   = wp_update_comment( wp_slash( [ 'comment_ID' => $id ] + $fields ), true );
				return is_wp_error( $done ) ? $done : true;

			case self::COMMENT_TRASH:
				return wp_trash_comment( $id ) ? true : self::failed();

			case self::USER_FIELDS:
				$fields = array_diff_key( (array) $values, array_flip( [ 'ID', 'user_login', 'user_pass', 'user_activation_key' ] ) );
				$done   = wp_update_user( wp_slash( [ 'ID' => $id ] + $fields ) );
				return is_wp_error( $done ) ? $done : true;

			case self::CUSTOM:
				$handler = $this->handlers->get( $entity->parts[0] );
				if ( ! $handler instanceof Reverts ) {
					return new WP_Error( 'albert_changes_no_handler', Reason::message( Reason::NO_HANDLER ) );
				}
				$done = $handler->restore( $entity->parts[1] ?? '', (array) $values, $expect );
				return $done === true ? true : ( is_wp_error( $done ) ? $done : self::failed() );
		}

		return new WP_Error( 'albert_changes_unknown_write', 'Unknown revert write.' );
	}

	/**
	 * Undo a write that succeeded, with the state read just before it.
	 *
	 * @param Entity                    $entity The entity.
	 * @param string                    $op     The write that was done.
	 * @param array<string, mixed>|null $pre    The entity as it was before that write.
	 * @param array<string, mixed>|null $values What that write wrote.
	 *
	 * @return bool|WP_Error True when written.
	 * @since 1.7.0
	 */
	public function put_back( Entity $entity, string $op, ?array $pre, ?array $values ) {
		$id = (int) $entity->parts[0];

		return match ( $op ) {
			self::POST_FIELDS    => $this->post_fields( $id, array_intersect_key( (array) $pre, (array) $values ) ),
			self::POST_TRASH     => wp_untrash_post( $id ) ? $this->post_fields( $id, [ 'post_status' => (string) ( $pre['post_status'] ?? 'draft' ) ] ) : self::failed(),
			self::POST_RECREATE  => wp_delete_post( $id, true ) ? true : self::failed(),
			self::COMMENT_TRASH  => wp_untrash_comment( $id ) ? true : self::failed(),
			self::TERM_DELETE    => self::failed(),
			self::COMMENT_FIELDS, self::USER_FIELDS => $this->write( $entity, $op, array_intersect_key( (array) $pre, (array) $values ) ),
			default              => $this->write( $entity, $op, $pre ),
		};
	}

	/**
	 * Write post fields, as the post's own user would through the editor.
	 *
	 * @param int                  $id     The post.
	 * @param array<string, mixed> $fields Column => value.
	 *
	 * @return bool|WP_Error True when written.
	 */
	private function post_fields( int $id, array $fields ): bool|WP_Error {
		$fields = array_diff_key( $fields, array_flip( self::POST_DERIVED ) );
		if ( $fields === [] ) {
			return true;
		}

		$data = [ 'ID' => $id ] + $fields;
		if ( isset( $fields['post_date'] ) || isset( $fields['post_date_gmt'] ) ) {
			$data['edit_date'] = true;
		}

		$done = wp_update_post( wp_slash( $data ), true );

		return is_wp_error( $done ) ? $done : true;
	}

	/**
	 * Put every value of one meta key back, in order; null removes the key.
	 *
	 * @param Entity                    $entity The meta entity.
	 * @param array<string, mixed>|null $values `{ values: [ { meta_value } ] }` as the snapshot reads it.
	 *
	 * @return bool|WP_Error True when written.
	 */
	private static function meta( Entity $entity, ?array $values ): bool|WP_Error {
		[ $type, $object_id, $key ] = [ $entity->parts[0], (int) $entity->parts[1], $entity->parts[2] ?? '' ];

		$rows    = array_values( (array) ( $values['values'] ?? [] ) );
		$current = get_metadata_raw( $type, $object_id, $key, false );

		// One value over at most one: update in place, so a refused write deletes nothing.
		if ( count( $rows ) === 1 && is_array( $current ) && count( $current ) <= 1 ) {
			$value = is_array( $rows[0] ) ? (string) ( $rows[0]['meta_value'] ?? '' ) : (string) $rows[0];
			if ( $current === [] ) {
				return add_metadata( $type, $object_id, $key, wp_slash( maybe_unserialize( $value ) ) ) ? true : self::failed();
			}
			if ( update_metadata( $type, $object_id, $key, wp_slash( maybe_unserialize( $value ) ) ) ) {
				return true;
			}
			// False also means "already that value".
			return maybe_serialize( get_metadata_raw( $type, $object_id, $key, true ) ) === $value ? true : self::failed();
		}

		delete_metadata( $type, $object_id, $key );

		foreach ( $rows as $row ) {
			$value = is_array( $row ) ? ( $row['meta_value'] ?? '' ) : $row;
			if ( ! add_metadata( $type, $object_id, $key, wp_slash( maybe_unserialize( (string) $value ) ) ) ) {
				return self::failed();
			}
		}

		return true;
	}

	/**
	 * A refused write.
	 *
	 * @return WP_Error
	 */
	private static function failed(): WP_Error {
		return new WP_Error( 'albert_changes_write_failed', Reason::message( Reason::WRITE_FAILED ) );
	}
}
