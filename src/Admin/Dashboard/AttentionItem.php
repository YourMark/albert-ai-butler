<?php
/**
 * One attention item, as the card and the notification center draw it
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * Draws one item: icon, title, explanation, a row with one action button and the date, and the cross.
 *
 * Every part but the icon and the title is optional, so an add-on item renders
 * cleanly with any of them missing. Everything an item carries is treated as
 * untrusted and escaped on the way out.
 *
 * @since 1.7.0
 */
class AttentionItem {

	/**
	 * Build the renderer.
	 *
	 * @since 1.7.0
	 *
	 * @param int|null $now Unix time relative dates are measured from. Null for now.
	 */
	public function __construct( private readonly ?int $now = null ) {}

	/**
	 * Print the item as a list item.
	 *
	 * Title, the explanation, then one row with the action button and the
	 * date. The cross comes last in the DOM, so focus reaches the action
	 * first, and CSS places it top right. The level reaches assistive
	 * technology as hidden text before the title, so it never rests on the
	 * icon alone (WCAG 1.4.1).
	 *
	 * @since 1.7.0
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return void
	 */
	public function render( array $item ): void {
		$id          = (string) ( $item['id'] ?? '' );
		$level       = Placement::level( $item );
		$title       = is_scalar( $item['title'] ?? null ) ? (string) $item['title'] : '';
		$detail      = is_scalar( $item['detail'] ?? null ) ? (string) $item['detail'] : '';
		$date        = is_numeric( $item['date'] ?? null ) && (int) $item['date'] > 0 ? (int) $item['date'] : null;
		$action      = $this->action( $item );
		$dismissible = Placement::is_dismissible( $item );
		?>
		<li class="albert-attention__item albert-attention__item--<?php echo esc_attr( $level ); ?><?php echo $dismissible ? ' albert-attention__item--dismissible' : ''; ?>" data-albert-item="<?php echo esc_attr( $id ); ?>">
			<span class="albert-attention__icon"><?php Icons::render( $level ); ?></span>
			<div class="albert-attention__body">
				<div class="albert-attention__top">
					<p class="albert-attention__heading"><span class="screen-reader-text"><?php echo esc_html( self::level_text( $level ) ); ?></span><?php echo esc_html( $title ); ?></p>
				</div>
				<?php if ( $detail !== '' ) { ?>
					<p class="albert-attention__detail"><?php echo esc_html( $detail ); ?></p>
				<?php } ?>
				<?php if ( $action !== null || $date !== null ) { ?>
					<div class="albert-attention__actions">
						<?php if ( $action !== null ) { ?>
							<a class="button button-small albert-attention__button" href="<?php echo esc_url( $action['url'] ); ?>"<?php $this->render_data_attributes( $action['attributes'] ); ?>><?php echo esc_html( $action['label'] ); ?></a>
						<?php } ?>
						<?php if ( $date !== null ) { ?>
							<time class="albert-attention__date" datetime="<?php echo esc_attr( (string) wp_date( DATE_W3C, $date ) ); ?>" title="<?php echo esc_attr( $this->full_date( $date ) ); ?>"><?php echo esc_html( $this->relative_date( $date ) ); ?></time>
						<?php } ?>
					</div>
				<?php } ?>
			</div>
			<?php if ( $dismissible ) { ?>
				<?php // The only cross in the card and the panel. Hidden by CSS until the script that dismisses is running. ?>
				<button type="button" class="albert-attention__dismiss" data-albert-dismiss="<?php echo esc_attr( $id ); ?>" aria-label="<?php /* translators: %s: the title of the item to dismiss */ echo esc_attr( sprintf( __( 'Dismiss: %s', 'albert-ai-butler' ), $title ) ); ?>" title="<?php esc_attr_e( 'Dismiss', 'albert-ai-butler' ); ?>"><?php Icons::render( 'close', 16 ); ?></button>
			<?php } ?>
		</li>
		<?php
	}

	/**
	 * The item's action, or null when it has no usable one.
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return array{label: string, url: string, attributes: mixed}|null
	 */
	private function action( array $item ): ?array {
		$action = $item['action'] ?? null;

		if ( ! is_array( $action ) || empty( $action['url'] ) || empty( $action['label'] ) ) {
			return null;
		}

		return [
			'label'      => (string) $action['label'],
			'url'        => (string) $action['url'],
			'attributes' => $action['attributes'] ?? [],
		];
	}

	/**
	 * Hidden text that says the level, read before the title.
	 *
	 * @since 1.7.0
	 *
	 * @param string $level urgent|attention.
	 *
	 * @return string
	 */
	public static function level_text( string $level ): string {
		return match ( $level ) {
			'urgent' => __( 'Problem: ', 'albert-ai-butler' ),
			default  => __( 'Warning: ', 'albert-ai-butler' ),
		};
	}

	/**
	 * When the condition began, relative to today in the site's time zone: "since …".
	 *
	 * @param int $timestamp Unix time.
	 *
	 * @return string
	 */
	private function relative_date( int $timestamp ): string {
		$now = $this->now ?? time();
		$day = (string) wp_date( 'Y-m-d', $timestamp );

		if ( $day === wp_date( 'Y-m-d', $now ) ) {
			$when = (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $timestamp );
		} elseif ( $day === wp_date( 'Y-m-d', $now - DAY_IN_SECONDS ) ) {
			return __( 'since yesterday', 'albert-ai-butler' );
		} else {
			$format = wp_date( 'Y', $timestamp ) === wp_date( 'Y', $now )
				/* translators: date format for this year, see https://www.php.net/manual/datetime.format.php */
				? _x( 'j M', 'short date this year', 'albert-ai-butler' )
				/* translators: date format for another year, see https://www.php.net/manual/datetime.format.php */
				: _x( 'j M Y', 'short date another year', 'albert-ai-butler' );
			$when = (string) wp_date( $format, $timestamp );
		}

		/* translators: %s: a time today or a date, e.g. 14:32 or 1 Dec */
		return sprintf( __( 'since %s', 'albert-ai-butler' ), $when );
	}

	/**
	 * The full date and time, for the tooltip.
	 *
	 * @param int $timestamp Unix time.
	 *
	 * @return string
	 */
	private function full_date( int $timestamp ): string {
		return sprintf(
			/* translators: 1: date, 2: time */
			_x( '%1$s, %2$s', 'date and time', 'albert-ai-butler' ),
			wp_date( (string) get_option( 'date_format', 'j F Y' ), $timestamp ),
			wp_date( (string) get_option( 'time_format', 'H:i' ), $timestamp )
		);
	}

	/**
	 * Print an action's `data-*` attributes, ignoring anything else.
	 *
	 * @param mixed $attributes Attribute name => value.
	 *
	 * @return void
	 */
	private function render_data_attributes( $attributes ): void {
		if ( ! is_array( $attributes ) ) {
			return;
		}

		foreach ( $attributes as $name => $value ) {
			if ( ! is_string( $name ) || ! preg_match( '/^data-[a-z0-9-]+$/', $name ) || ! is_scalar( $value ) ) {
				continue;
			}

			printf( ' %1$s="%2$s"', esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}
}
