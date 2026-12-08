<?php
/**
 * Site Health check on the change journal's size.
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

use Albert\Contracts\Interfaces\Hookable;
use Albert\Undo\FailureCounter;
use Albert\Undo\Storage\Repository;

/**
 * Tells the owner when the change history grows large, and lets an
 * administrator empty it.
 *
 * Free keeps the last three sessions per item with no size cap, so a site with many
 * items can grow the journal without bound. A notice the owner can act on,
 * rather than a silent cap that would drop changes they still expect to revert.
 *
 * @since 1.7.0
 */
class ChangeJournalHealth implements Hookable {

	/**
	 * Size above which Site Health recommends emptying the history: 200 MB.
	 * Filtered through `albert/changes/size_notice_bytes`.
	 *
	 * @var int
	 */
	public const NOTICE_BYTES = 209715200;

	/**
	 * The admin-post action that empties the history.
	 *
	 * @var string
	 */
	public const ACTION = 'albert_empty_change_history';

	/**
	 * Site Health test id.
	 *
	 * @var string
	 */
	public const TEST = 'albert_change_history_size';

	/**
	 * Query argument the handler redirects with once done.
	 *
	 * @var string
	 */
	public const DONE_ARG = 'albert-history-emptied';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function register_hooks(): void {
		add_filter( 'site_status_tests', [ $this, 'add_test' ] );
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle_empty' ] );
		add_action( 'admin_notices', [ $this, 'render_done_notice' ] );
		add_filter( 'removable_query_args', [ $this, 'removable_query_args' ] );
	}

	/**
	 * The size above which the test recommends emptying the history.
	 *
	 * @return int Bytes.
	 * @since 1.7.0
	 */
	public static function threshold(): int {
		/**
		 * Filters the change-history size above which Site Health recommends emptying it.
		 *
		 * @since 1.7.0
		 *
		 * @param int $bytes Default {@see ChangeJournalHealth::NOTICE_BYTES} (200 MB).
		 */
		return max( 1, (int) apply_filters( 'albert/changes/size_notice_bytes', self::NOTICE_BYTES ) );
	}

	/**
	 * Register the Site Health test.
	 *
	 * @param mixed $tests Registered tests.
	 *
	 * @return mixed
	 * @since 1.7.0
	 */
	public function add_test( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		$tests['direct'][ self::TEST ] = [
			'label' => __( 'Albert change history size', 'albert-ai-butler' ),
			'test'  => [ $this, 'run_test' ],
		];

		return $tests;
	}

	/**
	 * The Site Health result.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function run_test(): array {
		$size   = ( new Repository() )->size_bytes();
		$result = [
			'label'       => __( 'Albert\'s change history is a reasonable size', 'albert-ai-butler' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Albert', 'albert-ai-butler' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html(
				sprintf(
					/* translators: %s: size, such as "12 MB". */
					__( 'Albert keeps the last three conversations that changed each item, so you can revert them. The history takes %s.', 'albert-ai-butler' ),
					size_format( $size )
				)
			) . '</p>',
			'test'        => self::TEST,
		];

		if ( $size <= self::threshold() ) {
			return $result;
		}

		$result['label']          = __( 'Albert\'s change history is large', 'albert-ai-butler' );
		$result['status']         = 'recommended';
		$result['badge']['color'] = 'orange';
		$result['description']    = '<p>' . esc_html(
			sprintf(
				/* translators: 1: size of the history, 2: the size this check allows, such as "200 MB". */
				__( 'Albert\'s change history takes %1$s, more than %2$s. It keeps the last three conversations that changed each item, without a size limit, so it grows with your site.', 'albert-ai-butler' ),
				size_format( $size ),
				size_format( self::threshold() )
			)
		) . '</p><p>' . esc_html__( 'Emptying it frees the space. Your content stays as it is, but no change made so far can be reverted afterwards.', 'albert-ai-butler' ) . '</p>';

		if ( current_user_can( 'manage_options' ) ) {
			$result['actions'] = $this->empty_form();
		}

		return $result;
	}

	/**
	 * Empty the change history.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function handle_empty(): void {
		check_admin_referer( self::ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to do this.', 'albert-ai-butler' ), '', [ 'response' => 403 ] );
		}

		if ( empty( $_POST['confirm'] ) ) {
			wp_die( esc_html__( 'Tick the box to confirm, then empty the change history.', 'albert-ai-butler' ), '', [ 'response' => 400 ] );
		}

		try {
			( new Repository() )->delete_all();
			$done = '1';
		} catch ( \RuntimeException $e ) {
			FailureCounter::record( 1 );
			$done = '0';
		}

		wp_safe_redirect( add_query_arg( self::DONE_ARG, $done, admin_url( 'site-health.php' ) ) );
		exit;
	}

	/**
	 * Say how emptying went, once back on Site Health.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function render_done_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		$done = isset( $_GET[ self::DONE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::DONE_ARG ] ) ) : null;
		if ( $done === null || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_admin_notice(
			$done === '1'
				? esc_html__( 'Albert\'s change history is empty. There is nothing to revert until an assistant changes something again.', 'albert-ai-butler' )
				: esc_html__( 'Albert could not empty the change history. Try again, or check the database error log.', 'albert-ai-butler' ),
			[
				'type'        => $done === '1' ? 'success' : 'error',
				'dismissible' => true,
			]
		);
	}

	/**
	 * Let core strip the result argument from the address bar.
	 *
	 * @param mixed $args Removable query arguments.
	 *
	 * @return mixed
	 * @since 1.7.0
	 */
	public function removable_query_args( $args ) {
		if ( is_array( $args ) ) {
			$args[] = self::DONE_ARG;
		}

		return $args;
	}

	/**
	 * The form behind the action: a required confirmation, then the button.
	 * No script, so it works wherever Site Health renders the result.
	 *
	 * @return string Escaped HTML.
	 */
	private function empty_form(): string {
		return sprintf(
			'<form method="post" action="%1$s"><input type="hidden" name="action" value="%2$s">%3$s<p><label><input type="checkbox" name="confirm" value="1" required> %4$s</label></p><p><button type="submit" class="button">%5$s</button></p></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( self::ACTION ),
			wp_nonce_field( self::ACTION, '_wpnonce', true, false ),
			esc_html__( 'I understand that no change made so far can be reverted after this.', 'albert-ai-butler' ),
			esc_html__( 'Empty the change history', 'albert-ai-butler' )
		);
	}
}
