<?php
/**
 * The bell and notification panel on every Albert screen
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

use Albert\Admin\Dashboard\Attention;
use Albert\Admin\Dashboard\AttentionCard;
use Albert\Admin\Dashboard\AttentionItem;
use Albert\Admin\Dashboard\Dismissed;
use Albert\Admin\Dashboard\Icons;
use Albert\Admin\Dashboard\NotificationSet;
use Albert\Admin\Dashboard\Placement;
use Albert\Contracts\Interfaces\Hookable;

/**
 * The notification center: a bell after Albert's last tab that opens a
 * panel listing every problem and warning.
 *
 * Lives only on Albert's own screens. There is deliberately no counter in the
 * WordPress admin menu or admin bar, so nothing here runs on any other page.
 * Also owns the dismiss, undo and refresh endpoints, because the card and the panel
 * share them.
 *
 * @since 1.7.0
 */
class NotificationCenter implements Hookable {

	/**
	 * Id of the panel, which the bell controls.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const PANEL_ID = 'albert-notifications';

	/**
	 * The ajax action that dismisses a warning, which doubles as its nonce name.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const DISMISS_ACTION = 'albert_dismiss_attention';

	/**
	 * The ajax action that takes a dismissal back, which doubles as its nonce name.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const UNDO_ACTION = 'albert_undo_dismiss';

	/**
	 * The ajax action that returns the current notifications, which doubles as its nonce name.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const REFRESH_ACTION = 'albert_notifications';

	/**
	 * Capability to see notifications and dismiss warnings: the Dashboard's own.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Script and style handle.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const HANDLE = 'albert-notifications';

	/**
	 * This request's notifications, built on first use.
	 *
	 * @var NotificationSet|null
	 * @since 1.7.0
	 */
	private static ?NotificationSet $current = null;

	/**
	 * Register hooks.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_' . self::DISMISS_ACTION, [ $this, 'handle_dismiss' ] );
		add_action( 'wp_ajax_' . self::UNDO_ACTION, [ $this, 'handle_undo' ] );
		add_action( 'wp_ajax_' . self::REFRESH_ACTION, [ $this, 'handle_refresh' ] );
		// After Assets registers the shared handles at priority 1.
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ], 3 );
	}

	/**
	 * The current user's notifications, computed once per request.
	 *
	 * The tab bar and the Dashboard both need them on one page load, and the
	 * checks behind them are not free.
	 *
	 * @since 1.7.0
	 *
	 * @return NotificationSet
	 */
	public static function current(): NotificationSet {
		self::$current ??= NotificationSet::from_items( ( new Attention() )->items() );

		return self::$current;
	}

	/**
	 * Forget this request's notifications, after a change or between tests.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$current = null;
	}

	/**
	 * Load the styles and script on Albert screens, for people who may see them.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		if ( ! Menu::is_albert_screen() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		wp_enqueue_style(
			self::HANDLE,
			ALBERT_PLUGIN_URL . 'assets/css/admin-notifications.css',
			[ Assets::PRIMITIVES_HANDLE ],
			Assets::version( 'assets/css/admin-notifications.css' )
		);

		wp_enqueue_script(
			self::HANDLE,
			ALBERT_PLUGIN_URL . 'assets/js/admin-notifications.js',
			[ 'wp-a11y', 'wp-i18n' ],
			Assets::version( 'assets/js/admin-notifications.js' ),
			true
		);

		wp_set_script_translations( self::HANDLE, 'albert-ai-butler' );

		wp_localize_script(
			self::HANDLE,
			'albertNotifications',
			[
				'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
				'dismissAction'      => self::DISMISS_ACTION,
				'dismissNonce'       => wp_create_nonce( self::DISMISS_ACTION ),
				'undoAction'         => self::UNDO_ACTION,
				'undoNonce'          => wp_create_nonce( self::UNDO_ACTION ),
				'refreshAction'      => self::REFRESH_ACTION,
				'refreshNonce'       => wp_create_nonce( self::REFRESH_ACTION ),
				// So counts the script redraws are grouped as number_format_i18n() groups them.
				'thousandsSeparator' => self::thousands_separator(),
			]
		);
	}

	/**
	 * The locale's thousands separator, as number_format_i18n() uses it.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function thousands_separator(): string {
		global $wp_locale;

		return isset( $wp_locale->number_format['thousands_sep'] ) ? (string) $wp_locale->number_format['thousands_sep'] : ',';
	}

	/**
	 * Print the bell and the panel, from {@see Menu::render_navigation()}.
	 *
	 * The panel sits directly after the bell in the DOM: it is a non-modal
	 * disclosure, so tab order runs from the bell straight into it, and it is a
	 * plain `div`, not a landmark. The bell renders hidden and the script
	 * reveals it, because without the script it cannot open anything.
	 *
	 * Connection problems lead the list here, on every screen: the bell counts
	 * them, so the panel has to show what it counted.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$set   = self::current();
		$state = $set->bell_state();
		$count = $set->bell_count();
		$items = $set->items();
		?>
		<div class="albert-nav__notifications">
			<button type="button" class="button-link albert-bell" aria-expanded="false" aria-controls="<?php echo esc_attr( self::PANEL_ID ); ?>" aria-label="<?php echo esc_attr( self::bell_label( $set->problem_count(), $set->warning_count() ) ); ?>" hidden>
				<?php Icons::render( 'bell' ); ?>
				<span class="albert-bell__badge albert-bell__badge--<?php echo esc_attr( $state ); ?>" aria-hidden="true"<?php echo $state === NotificationSet::BELL_NONE ? ' hidden' : ''; ?>><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
			</button>
			<div class="albert-notifications" id="<?php echo esc_attr( self::PANEL_ID ); ?>" hidden>
				<div class="albert-notifications__header">
					<h2 class="albert-notifications__title" id="albert-notifications-title" tabindex="-1"><?php esc_html_e( 'Notifications', 'albert-ai-butler' ); ?></h2>
					<span class="albert-attention__count"<?php echo $count > 0 ? '' : ' hidden'; ?>>
						<span class="albert-attention__count-number" aria-hidden="true"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
						<span class="albert-attention__count-text screen-reader-text"><?php echo esc_html( AttentionCard::count_label( $count ) ); ?></span>
					</span>
					<?php // A word, not a cross: in this panel a cross dismisses an item. ?>
					<button type="button" class="button-link albert-attention__quiet albert-notifications__close"><?php esc_html_e( 'Close', 'albert-ai-butler' ); ?></button>
				</div>
				<div class="albert-notifications__body">
					<ul class="albert-notifications__list"<?php echo $items === [] ? ' hidden' : ''; ?>>
						<?php self::render_items( $items ); ?>
					</ul>
					<p class="albert-notifications__none"<?php echo $items === [] ? '' : ' hidden'; ?>><?php esc_html_e( 'Nothing needs your attention.', 'albert-ai-butler' ); ?></p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Print the panel's items.
	 *
	 * @param array<int, array<string, mixed>> $items Items from {@see NotificationSet::items()}.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	private static function render_items( array $items ): void {
		$renderer = new AttentionItem();

		foreach ( $items as $item ) {
			$renderer->render( $item );
		}
	}

	/**
	 * The bell's accessible name: "Notifications", then what applies.
	 *
	 * Repeats in words what the badge's colour says.
	 *
	 * @since 1.7.0
	 *
	 * @param int $problems Problems, connection problems included.
	 * @param int $warnings Warnings.
	 *
	 * @return string
	 */
	public static function bell_label( int $problems, int $warnings ): string {
		$parts = [ __( 'Notifications', 'albert-ai-butler' ) ];

		if ( $problems > 0 ) {
			/* translators: %s: number of problems */
			$parts[] = sprintf( _n( '%s problem', '%s problems', $problems, 'albert-ai-butler' ), number_format_i18n( $problems ) );
		}

		if ( $warnings > 0 ) {
			/* translators: %s: number of warnings */
			$parts[] = sprintf( _n( '%s warning', '%s warnings', $warnings, 'albert-ai-butler' ), number_format_i18n( $warnings ) );
		}

		return array_reduce(
			array_slice( $parts, 1 ),
			/* translators: 1: the bell's name so far, 2: what to add, as in "Notifications, 1 problem" */
			static fn( string $name, string $part ): string => sprintf( _x( '%1$s, %2$s', 'bell label', 'albert-ai-butler' ), $name, $part ),
			$parts[0]
		);
	}

	/**
	 * Dismiss one warning for the whole site.
	 *
	 * Capability first, then the nonce, then the allow-list: only an item that
	 * exists right now and has a cross can be dismissed, so a crafted id cannot
	 * silence a problem. An id that is no longer current answers `gone` (404):
	 * the condition was fixed, or changed, since the page loaded.
	 *
	 * @since 1.4.0 As `Dashboard::handle_dismiss_attention()`.
	 * @since 1.7.0 For the whole site, here for every Albert screen; `gone` for a stale id.
	 *
	 * @return void
	 */
	public function handle_dismiss(): void {
		$this->guard( self::DISMISS_ACTION );

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().

		if ( $id === '' ) {
			wp_send_json_error( [ 'code' => 'missing' ], 400 );
		}

		foreach ( ( new Attention() )->items() as $item ) {
			if ( (string) ( $item['id'] ?? '' ) !== $id ) {
				continue;
			}

			if ( ! Placement::is_dismissible( $item ) ) {
				wp_send_json_error( [ 'code' => 'not_dismissible' ], 400 );
			}

			Dismissed::dismiss( $item );
			self::flush();
			wp_send_json_success();
		}

		wp_send_json_error( [ 'code' => 'gone' ], 404 );
	}

	/**
	 * The panel's items as they are now, for a screen that changed what they depend on.
	 *
	 * Answers the panel's markup, so the script draws exactly what a page load
	 * would. Read only: it changes nothing, apart from narrowing set dismissals
	 * to what is current, as every page load does.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public function handle_refresh(): void {
		$this->guard( self::REFRESH_ACTION );

		self::flush();
		$set = self::current();

		ob_start();
		self::render_items( $set->items() );

		wp_send_json_success( [ 'html' => (string) ob_get_clean() ] );
	}

	/**
	 * Take back a dismissal, for Undo.
	 *
	 * Only takes back a dismissal, so there is nothing to allow-list: an id
	 * that was never dismissed is simply not there to take back.
	 *
	 * @since 1.7.0
	 *
	 * @return void
	 */
	public function handle_undo(): void {
		$this->guard( self::UNDO_ACTION );

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().

		if ( $id === '' ) {
			wp_send_json_error( [ 'code' => 'missing' ], 400 );
		}

		Dismissed::restore( $id );
		self::flush();
		wp_send_json_success();
	}

	/**
	 * Stop a request without the capability or a valid nonce.
	 *
	 * @param string $action Nonce action.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( [ 'code' => 'forbidden' ], 403 );
		}

		check_ajax_referer( $action, 'nonce' );
	}
}
