<?php
/**
 * Personal data in the change journal, for WordPress's privacy tools.
 *
 * @package Albert
 * @subpackage Privacy
 * @since      1.7.0
 */

namespace Albert\Privacy;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\Undo\Preview;
use Albert\Undo\Storage\Repository;

/**
 * Exports and erases what the change journal holds about a person: the
 * changes made through connections they authorised, with the assistant's
 * notes, and the earlier versions of their own account kept for a revert.
 *
 * Erasing keeps the rows: the owner still sees that something changed and
 * why it cannot be reverted any more. Which connection made a change stays
 * until the change expires, so the site can still tell whose it was.
 *
 * @since 1.7.0
 */
class ChangeDataPrivacy implements Hookable {

	/**
	 * Exporter and eraser key.
	 *
	 * @var string
	 */
	public const KEY = 'albert-ai-butler-changes';

	/**
	 * Changes exported per page.
	 *
	 * @var int
	 */
	private const PER_PAGE = 50;

	/**
	 * Build the privacy hooks.
	 *
	 * @param Repository|null $repository Journal storage; the current blog's by default.
	 */
	public function __construct( private ?Repository $repository = null ) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'register_eraser' ] );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Exporters so far.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	public function register_exporter( $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : [];
		$exporters[ self::KEY ] = [
			'exporter_friendly_name' => __( 'Albert assistant changes', 'albert-ai-butler' ),
			'callback'               => [ $this, 'export' ],
		];

		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Erasers so far.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	public function register_eraser( $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : [];
		$erasers[ self::KEY ] = [
			'eraser_friendly_name' => __( 'Albert assistant changes', 'albert-ai-butler' ),
			'callback'             => [ $this, 'erase' ],
		];

		return $erasers;
	}

	/**
	 * Export one page: the changes of the person's connections, then (on the
	 * first page) the earlier versions of their account.
	 *
	 * @param string $email The person's email address.
	 * @param int    $page  Page, from 1.
	 *
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 * @since 1.7.0
	 */
	public function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User ) {
			return [
				'data' => [],
				'done' => true,
			];
		}

		$page = max( 1, (int) $page );
		$rows = $this->repository()->user_entries( $user->ID, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$data = [];

		foreach ( $rows as $row ) {
			$data[] = [
				'group_id'    => 'albert-changes',
				'group_label' => __( 'Changes made by your assistants', 'albert-ai-butler' ),
				'item_id'     => 'albert-change-' . (int) $row['id'],
				'data'        => array_values(
					array_filter(
						[
							self::pair( __( 'When', 'albert-ai-butler' ), (string) $row['created_at'] ),
							self::pair( __( 'Assistant', 'albert-ai-butler' ), (string) ( $row['client_name'] ?? '' ) ),
							self::pair( __( 'Ability', 'albert-ai-butler' ), (string) $row['ability_name'] ),
							self::pair( __( 'Note from the assistant', 'albert-ai-butler' ), (string) ( $row['note'] ?? '' ) ),
						]
					)
				),
			];
		}

		if ( $page === 1 ) {
			foreach ( $this->repository()->items_of_thing( 'user:' . $user->ID ) as $item ) {
				$fields = [
					...self::fields( is_array( $item['before'] ) ? $item['before'] : [], '' ),
					/* translators: %s: field name. */
					...self::fields( is_array( $item['preview'] ) ? $item['preview'] : [], __( '%s after the change', 'albert-ai-butler' ) ),
				];

				if ( $fields !== [] ) {
					$data[] = [
						'group_id'    => 'albert-change-account',
						'group_label' => __( 'Versions of your account kept for a revert', 'albert-ai-butler' ),
						'item_id'     => 'albert-change-item-' . (int) $item['id'],
						'data'        => $fields,
					];
				}
			}
		}

		return [
			'data' => $data,
			'done' => count( $rows ) < self::PER_PAGE,
		];
	}

	/**
	 * Erase: the earlier versions of the person's account, and the notes on
	 * the changes their connections made.
	 *
	 * @param string $email The person's email address.
	 * @param int    $page  Page; everything is erased on the first.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 * @since 1.7.0
	 */
	public function erase( $email, $page = 1 ): array {
		unset( $page );

		$user = get_user_by( 'email', (string) $email );
		if ( ! $user instanceof \WP_User ) {
			return [
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => [],
				'done'           => true,
			];
		}

		$erased   = $this->repository()->erase_thing( 'user:' . $user->ID );
		$notes    = $this->repository()->forget_notes( $user->ID );
		$retained = $this->repository()->user_entries( $user->ID, 1 ) !== [];

		return [
			'items_removed'  => $erased + $notes > 0,
			'items_retained' => $retained,
			'messages'       => $retained ? [ __( 'Albert keeps which of your connections made each change until the change expires, so the site can still revert it.', 'albert-ai-butler' ) ] : [],
			'done'           => true,
		];
	}

	/**
	 * Journal storage.
	 *
	 * @return Repository
	 */
	private function repository(): Repository {
		$this->repository ??= new Repository();

		return $this->repository;
	}

	/**
	 * Export pairs of a stored state or preview.
	 *
	 * @param array<mixed> $values Field => value.
	 * @param string       $format Name format with `%s` for the field, or '' for the field alone.
	 *
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function fields( array $values, string $format ): array {
		$fields = [];
		foreach ( $values as $field => $value ) {
			$text = Preview::text( $value );
			$pair = is_string( $field ) && $field !== Preview::BLOCKS && $text !== null ? self::pair( $format === '' ? $field : sprintf( $format, $field ), $text ) : null;
			if ( $pair !== null ) {
				$fields[] = $pair;
			}
		}

		return $fields;
	}

	/**
	 * One name and value of an export item, or null when the value is empty.
	 *
	 * @param string $name  The name.
	 * @param string $value The value.
	 *
	 * @return array{name: string, value: string}|null
	 */
	private static function pair( string $name, string $value ): ?array {
		return $value === '' ? null : [
			'name'  => $name,
			'value' => $value,
		];
	}
}
