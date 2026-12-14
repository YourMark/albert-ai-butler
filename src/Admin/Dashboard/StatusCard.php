<?php
/**
 * The status card's problem state
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * Says at the top of the Dashboard that assistants can't connect.
 *
 * Takes the place of "Albert is connected and ready" while a connection error
 * exists and goes when it is fixed. A state, not a message: the explanation
 * and the action are in the "Needs your attention" card below, so the card
 * has no controls and nothing to announce.
 *
 * @since 1.7.0
 */
class StatusCard {

	/**
	 * Render the problem state: the danger icon and a heading.
	 *
	 * One problem's title is the heading; several share "Assistants can't connect".
	 *
	 * @since 1.7.0
	 *
	 * @param array<int, array<string, mixed>> $problems Items placed in {@see Placement::STATUS}. Not empty.
	 *
	 * @return void
	 */
	public function render( array $problems ): void {
		$single = $problems[0]['title'] ?? null;
		$single = count( $problems ) === 1 && is_scalar( $single ) ? (string) $single : null;
		?>
		<section class="albert-setupdone albert-setupdone--problem" aria-labelledby="albert-status-title">
			<span class="albert-setupdone__icon"><?php Icons::render( 'urgent' ); ?></span>
			<div class="albert-setupdone__text">
				<?php if ( $single !== null ) { ?>
					<h2 class="albert-setupdone__title" id="albert-status-title"><span class="screen-reader-text"><?php echo esc_html( AttentionItem::level_text( 'urgent' ) ); ?></span><?php echo esc_html( $single ); ?></h2>
				<?php } else { ?>
					<h2 class="albert-setupdone__title" id="albert-status-title"><?php esc_html_e( 'Assistants can\'t connect', 'albert-ai-butler' ); ?></h2>
				<?php } ?>
			</div>
		</section>
		<?php
	}
}
