<?php
/**
 * Dashboard "Needs your attention" card
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * Draws the attention list. The card ends after its last item; the bell opens the rest.
 *
 * What qualifies as an item lives in {@see Attention}, where it shows in
 * {@see Placement}; this only draws the attention group it is handed.
 *
 * @since 1.7.0
 */
class AttentionCard {

	/**
	 * Id of the heading while the card has items.
	 *
	 * @var string
	 */
	private const TITLE_ID = 'albert-attention-title';

	/**
	 * Id of the heading in the empty state.
	 *
	 * @var string
	 */
	private const EMPTY_TITLE_ID = 'albert-attention-empty-title';

	/**
	 * Build the card.
	 *
	 * @since 1.7.0
	 *
	 * @param int|null $now Unix time relative dates are measured from. Null for now.
	 */
	public function __construct( private readonly ?int $now = null ) {}

	/**
	 * Render the card.
	 *
	 * Always rendered, never hidden when empty: a card that disappears when
	 * nothing is wrong is indistinguishable from one that is broken. With items,
	 * the empty state is rendered hidden as well, so the script can switch to it
	 * when nothing is left to show without carrying copy of its own.
	 *
	 * @since 1.7.0
	 *
	 * @param NotificationSet $set The current notifications.
	 *
	 * @return void
	 */
	public function render( NotificationSet $set ): void {
		$count    = $set->attention_count();
		$is_empty = $count === 0;
		$renderer = new AttentionItem( $this->now );
		?>
		<section class="albert-attention<?php echo $is_empty ? ' albert-attention--empty' : ''; ?>" aria-labelledby="<?php echo esc_attr( $is_empty ? self::EMPTY_TITLE_ID : self::TITLE_ID ); ?>" data-albert-attention-card>
			<?php if ( ! $is_empty ) { ?>
				<header class="albert-attention__header">
					<h2 class="albert-attention__title" id="<?php echo esc_attr( self::TITLE_ID ); ?>" tabindex="-1"><?php esc_html_e( 'Needs your attention', 'albert-ai-butler' ); ?></h2>
					<span class="albert-attention__count">
						<span class="albert-attention__count-number" aria-hidden="true"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
						<span class="albert-attention__count-text screen-reader-text"><?php echo esc_html( self::count_label( $count ) ); ?></span>
					</span>
				</header>
				<ul class="albert-attention__list">
					<?php
					foreach ( $set->attention as $item ) {
						$renderer->render( $item );
					}
					?>
				</ul>
			<?php } ?>
			<div class="albert-attention__empty"<?php echo $is_empty ? '' : ' hidden'; ?>>
				<span class="albert-attention__empty-icon"><?php Icons::render( 'check', 16 ); ?></span>
				<div>
					<?php // "Everything is in order" would contradict a connection problem in the status card above. ?>
					<?php if ( $set->status === [] ) { ?>
						<h2 class="albert-attention__title" id="<?php echo esc_attr( self::EMPTY_TITLE_ID ); ?>" tabindex="-1"><?php esc_html_e( 'Nothing needs your attention', 'albert-ai-butler' ); ?></h2>
						<p class="albert-attention__empty-text"><?php esc_html_e( 'Everything is in order, and I\'ll mention it here when something comes up.', 'albert-ai-butler' ); ?></p>
					<?php } else { ?>
						<h2 class="albert-attention__title" id="<?php echo esc_attr( self::EMPTY_TITLE_ID ); ?>" tabindex="-1"><?php esc_html_e( 'Nothing else needs your attention', 'albert-ai-butler' ); ?></h2>
						<p class="albert-attention__empty-text"><?php esc_html_e( 'Apart from the connection problem above, everything is in order.', 'albert-ai-butler' ); ?></p>
					<?php } ?>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * The count pill's text for assistive technology.
	 *
	 * @since 1.7.0
	 *
	 * @param int $count Items in the list.
	 *
	 * @return string
	 */
	public static function count_label( int $count ): string {
		/* translators: %s: how many things need attention */
		return sprintf( _n( '%s item', '%s items', $count, 'albert-ai-butler' ), number_format_i18n( $count ) );
	}
}
