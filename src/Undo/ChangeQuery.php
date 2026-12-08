<?php
/**
 * A query over recorded changes.
 *
 * @package Albert
 * @subpackage Undo
 * @since      1.7.0
 */

namespace Albert\Undo;

defined( 'ABSPATH' ) || exit;

use Albert\Database\Tables;

/**
 * Typed filters over the change journal, so an add-on narrows a list without
 * ever writing SQL. Every setter returns the query.
 *
 * @api
 * @since 1.7.0
 */
final class ChangeQuery {

	/**
	 * Most rows per page.
	 *
	 * @var int
	 */
	public const MAX_PER_PAGE = 50;

	/**
	 * Equality filters on columns of `albert_changes`: column => value.
	 *
	 * @var array<string, int|string>
	 */
	private array $equals = [];

	/**
	 * Thing types to keep.
	 *
	 * @var array<int, string>
	 */
	private array $thing_types = [];

	/**
	 * Post types to keep, for post things.
	 *
	 * @var array<int, string>
	 */
	private array $post_types = [];

	/**
	 * Thing keys to keep.
	 *
	 * @var array<int, string>
	 */
	private array $things = [];

	/**
	 * UTC bounds, inclusive.
	 *
	 * @var array{0: string|null, 1: string|null}
	 */
	private array $between = [ null, null ];

	/**
	 * Page, from 1.
	 *
	 * @var int
	 */
	private int $page = 1;

	/**
	 * Rows per page.
	 *
	 * @var int
	 */
	private int $per_page = 20;

	/**
	 * Changes made through one connection.
	 *
	 * @param string $client_id The connection's OAuth client.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function where_client( string $client_id ): self {
		$this->equals['client_id'] = $client_id;
		return $this;
	}

	/**
	 * Changes made by one ability.
	 *
	 * @param string $ability_id The ability.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function where_ability( string $ability_id ): self {
		$this->equals['ability_name'] = $ability_id;
		return $this;
	}

	/**
	 * Changes made in one MCP session (one chat).
	 *
	 * @param string $session_id The session.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function where_session( string $session_id ): self {
		$this->equals['session_id'] = $session_id;
		return $this;
	}

	/**
	 * Changes made as one user, the one who authorised the connection.
	 *
	 * @param int $user_id The user.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function where_user( int $user_id ): self {
		$this->equals['user_id'] = $user_id;
		return $this;
	}

	/**
	 * Changes touching things of these types (`post`, `term`, `user`, ...).
	 *
	 * @param array<int, string> $types Thing types.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function where_thing_types( array $types ): self {
		$this->thing_types = array_values( array_filter( $types, 'is_string' ) );
		return $this;
	}

	/**
	 * Changes touching posts of these post types.
	 *
	 * @param array<int, string> $post_types Post types.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function where_post_types( array $post_types ): self {
		$this->post_types = array_values( array_filter( $post_types, 'is_string' ) );
		return $this;
	}

	/**
	 * Changes touching these things.
	 *
	 * @param array<int, string> $thing_keys Thing keys (`post:47`).
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function where_things( array $thing_keys ): self {
		$this->things = array_values( array_filter( $thing_keys, 'is_string' ) );
		return $this;
	}

	/**
	 * Changes recorded between two UTC datetimes, either end open.
	 *
	 * @param string|null $from_utc `Y-m-d H:i:s`, or null.
	 * @param string|null $to_utc   `Y-m-d H:i:s`, or null.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function where_between( ?string $from_utc, ?string $to_utc ): self {
		$this->between = [ $from_utc, $to_utc ];
		return $this;
	}

	/**
	 * Which page to return.
	 *
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows per page, at most {@see self::MAX_PER_PAGE}.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function page( int $page, int $per_page ): self {
		$this->page     = max( 1, $page );
		$this->per_page = min( self::MAX_PER_PAGE, max( 1, $per_page ) );
		return $this;
	}

	/**
	 * Rows per page.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public function per_page(): int {
		return $this->per_page;
	}

	/**
	 * Rows to skip.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public function offset(): int {
		return ( $this->page - 1 ) * $this->per_page;
	}

	/**
	 * The WHERE clause over `albert_changes c`, with its arguments. Fixed
	 * fragments and placeholders only.
	 *
	 * @param int $blog_id The blog whose journal is read.
	 *
	 * @return array{0: string, 1: array<int, int|string>}
	 * @since 1.7.0
	 */
	public function where_sql( int $blog_id ): array {
		global $wpdb;

		$where = [ "c.status <> 'recording'" ];
		$args  = [];

		foreach ( $this->equals as $column => $value ) {
			$where[] = is_int( $value ) ? 'c.' . $column . ' = %d' : 'c.' . $column . ' = %s';
			$args[]  = $value;
		}

		if ( $this->between[0] !== null ) {
			$where[] = 'c.created_at >= %s';
			$args[]  = $this->between[0];
		}
		if ( $this->between[1] !== null ) {
			$where[] = 'c.created_at <= %s';
			$args[]  = $this->between[1];
		}

		$items = Tables::change_items( $blog_id );

		if ( $this->things !== [] ) {
			$where[] = 'EXISTS (SELECT 1 FROM %i i WHERE i.change_id = c.id AND i.thing_hash IN (' . implode( ',', array_fill( 0, count( $this->things ), '%s' ) ) . '))';
			$args[]  = $items;
			foreach ( $this->things as $key ) {
				$thing  = Thing::from_key( $key );
				$args[] = $thing !== null ? $thing->hash() : '';
			}
		}

		if ( $this->thing_types !== [] ) {
			$where[] = 'EXISTS (SELECT 1 FROM %i i WHERE i.change_id = c.id AND SUBSTRING_INDEX(i.thing_key, \':\', 1) IN (' . implode( ',', array_fill( 0, count( $this->thing_types ), '%s' ) ) . '))';
			$args[]  = $items;
			array_push( $args, ...$this->thing_types );
		}

		if ( $this->post_types !== [] ) {
			$where[] = 'EXISTS (SELECT 1 FROM %i i INNER JOIN %i p ON i.thing_key = CONCAT(\'post:\', p.ID) WHERE i.change_id = c.id AND p.post_type IN (' . implode( ',', array_fill( 0, count( $this->post_types ), '%s' ) ) . '))';
			$args[]  = $items;
			$args[]  = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
			array_push( $args, ...$this->post_types );
		}

		return [ implode( ' AND ', $where ), $args ];
	}
}
