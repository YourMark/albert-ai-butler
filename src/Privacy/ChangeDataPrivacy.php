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
use Albert\Database\Tables;
use Albert\Undo\Preview;
use Albert\Undo\Storage\Repository;
use Albert\Undo\Window;

/**
 * Exports and erases what the change journal holds about a person: the
 * changes made through connections they authorised, with the assistant's
 * notes and add-ons' entry data, and the earlier versions of their own
 * account and of their comments kept for a revert. A commenter without an
 * account is found by address.
 *
 * Erasing keeps the rows: the owner still sees that something changed and
 * why it cannot be reverted any more. Which connection made a change stays
 * until the change expires, so the site can still tell whose it was.
 *
 * A deleted account's kept versions are erased as it goes: a deleted account
 * is never brought back, and once it is gone the tools above cannot find it.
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
	 * Deleted accounts whose kept versions are still to be erased, with the blogs to erase them on.
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $departed = [];

	/**
	 * The sites each account deleted network-wide belonged to, read before core removes it from them.
	 *
	 * @var array<int, array<int, int>>
	 */
	private array $sites = [];

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'register_eraser' ] );
		add_action( 'wpmu_delete_user', [ $this, 'note_sites' ] );
		add_action( 'deleted_user', [ $this, 'forget_account' ] );
		add_action( 'albert/changes/recorded', [ $this, 'forget_departed' ] );
	}

	/**
	 * Remember the sites of an account being deleted network-wide.
	 *
	 * @param int $user_id The account.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function note_sites( $user_id ): void {
		$this->sites[ (int) $user_id ] = array_map( 'intval', array_keys( get_blogs_of_user( (int) $user_id ) ) );
	}

	/**
	 * Erase a deleted account's kept versions. Inside a recorded call the
	 * call's own versions are written when it closes, so the erase waits
	 * until the change is recorded, or until shutdown when recording failed.
	 *
	 * @param int $user_id The account.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function forget_account( $user_id ): void {
		$user_id = (int) $user_id;

		// On multisite wp_delete_user() only takes the account off a site; the privacy tools still find it.
		if ( $user_id <= 0 || get_userdata( $user_id ) instanceof \WP_User ) {
			return;
		}

		$this->departed[ $user_id ] = array_values( array_unique( [ get_current_blog_id(), ...( $this->sites[ $user_id ] ?? [] ) ] ) );
		unset( $this->sites[ $user_id ] );

		if ( Window::recorder() === null ) {
			$this->forget_departed();
			return;
		}

		// After Window::announce(), which fires `albert/changes/recorded` at PHP_INT_MAX - 1.
		add_action( 'shutdown', [ $this, 'forget_departed' ], PHP_INT_MAX );
	}

	/**
	 * Erase the kept versions of the accounts deleted so far.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function forget_departed(): void {
		$departed       = $this->departed;
		$this->departed = [];

		foreach ( $departed as $user_id => $blog_ids ) {
			foreach ( $blog_ids as $blog_id ) {
				$switched = is_multisite() && $blog_id !== get_current_blog_id() && switch_to_blog( $blog_id );
				try {
					if ( Tables::journal_exists() ) {
						( new Repository( $blog_id ) )->erase_thing( 'user:' . $user_id );
					}
				} catch ( \Throwable $e ) {
					unset( $e );
				} finally {
					if ( $switched ) {
						restore_current_blog();
					}
				}
			}
		}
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
		$user    = get_user_by( 'email', (string) $email );
		$user_id = $user instanceof \WP_User ? $user->ID : 0;
		$page    = max( 1, (int) $page );
		$rows    = $user_id > 0 ? $this->repository()->user_entries( $user_id, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) : [];
		$data    = [];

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
							self::pair( __( 'Add-on data', 'albert-ai-butler' ), is_string( $row['meta'] ?? null ) ? $row['meta'] : '' ),
						]
					)
				),
			];
		}

		if ( $page === 1 ) {
			foreach ( $this->things( (string) $email, $user_id ) as $thing_key ) {
				$is_account = str_starts_with( $thing_key, 'user:' );
				foreach ( $this->repository()->items_of_thing( $thing_key ) as $item ) {
					$fields = [
						...self::fields( is_array( $item['before'] ) ? $item['before'] : [], '' ),
						/* translators: %s: field name. */
						...self::fields( is_array( $item['preview'] ) ? $item['preview'] : [], __( '%s after the change', 'albert-ai-butler' ) ),
					];

					if ( $fields !== [] ) {
						$data[] = [
							'group_id'    => $is_account ? 'albert-change-account' : 'albert-change-comment',
							'group_label' => $is_account ? __( 'Versions of your account kept for a revert', 'albert-ai-butler' ) : __( 'Versions of your comments kept for a revert', 'albert-ai-butler' ),
							'item_id'     => 'albert-change-item-' . (int) $item['id'],
							'data'        => $fields,
						];
					}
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

		$user    = get_user_by( 'email', (string) $email );
		$user_id = $user instanceof \WP_User ? $user->ID : 0;

		$erased = 0;
		foreach ( $this->things( (string) $email, $user_id ) as $thing_key ) {
			$erased += $this->repository()->erase_thing( $thing_key );
		}

		$notes    = $user_id > 0 ? $this->repository()->forget_notes( $user_id ) : 0;
		$retained = $user_id > 0 && $this->repository()->user_entries( $user_id, 1 ) !== [];

		return [
			'items_removed'  => $erased + $notes > 0,
			'items_retained' => $retained,
			'messages'       => $retained ? [ __( 'Albert keeps which of your connections made each change until the change expires, so the site can still revert it.', 'albert-ai-butler' ) ] : [],
			'done'           => true,
		];
	}

	/**
	 * The things whose stored versions hold a person's data: their account,
	 * and the comments they wrote, now or in a version the journal kept.
	 *
	 * @param string $email   The address.
	 * @param int    $user_id Their account, or 0.
	 *
	 * @return array<int, string> Thing keys.
	 */
	private function things( string $email, int $user_id ): array {
		$live = [ ...(array) get_comments( self::comments_by( [ 'author_email' => $email ] ) ) ];
		if ( $user_id > 0 ) {
			$live = [ ...$live, ...(array) get_comments( self::comments_by( [ 'user_id' => $user_id ] ) ) ];
		}

		$keys = [
			...( $user_id > 0 ? [ 'user:' . $user_id ] : [] ),
			...array_map( static fn( $id ): string => 'comment:' . (int) $id, array_filter( $live, 'is_int' ) ),
			...$this->repository()->comment_things_of( $email, $user_id ),
		];

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Comment query args for every status, ids only.
	 *
	 * @param array<string, mixed> $by Who wrote them.
	 *
	 * @return array<string, mixed>
	 */
	private static function comments_by( array $by ): array {
		return $by + [
			'status' => 'any',
			'fields' => 'ids',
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
