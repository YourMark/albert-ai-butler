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
 * exists and goes when it is fixed. There is no dismiss: the only way to clear
 * it is to fix what it describes.
 *
 * @since 1.7.0
 */
class StatusCard {

	/**
	 * Render the problem state.
	 *
	 * One problem is the heading itself, with its detail and action. Several
	 * share one heading and a line each.
	 *
	 * @since 1.7.0
	 *
	 * @param array<int, array<string, mixed>> $problems Items placed in {@see Placement::STATUS}. Not empty.
	 *
	 * @return void
	 */
	public function render( array $problems ): void {
		$single = count( $problems ) === 1 ? $problems[0] : null;
		?>
		<section class="albert-setupdone albert-setupdone--problem" aria-labelledby="albert-status-title">
			<span class="albert-setupdone__icon"><?php Icons::render( 'urgent' ); ?></span>
			<div class="albert-setupdone__text">
				<?php if ( $single !== null ) { ?>
					<h2 class="albert-setupdone__title" id="albert-status-title"><span class="screen-reader-text"><?php echo esc_html( AttentionItem::level_text( 'urgent' ) ); ?></span><?php echo esc_html( (string) ( $single['title'] ?? '' ) ); ?></h2>
					<?php if ( is_scalar( $single['detail'] ?? null ) && (string) $single['detail'] !== '' ) { ?>
						<p class="albert-setupdone__detail"><?php echo esc_html( (string) $single['detail'] ); ?></p>
					<?php } ?>
				<?php } else { ?>
					<h2 class="albert-setupdone__title" id="albert-status-title"><?php esc_html_e( 'Assistants can\'t connect', 'albert-ai-butler' ); ?></h2>
					<ul class="albert-setupdone__problems">
						<?php foreach ( $problems as $problem ) { ?>
							<li class="albert-setupdone__problem">
								<span><?php echo esc_html( (string) ( $problem['title'] ?? '' ) ); ?></span>
								<?php $this->render_action( $problem ); ?>
							</li>
						<?php } ?>
					</ul>
				<?php } ?>
			</div>
			<?php
			if ( $single !== null ) {
				$this->render_action( $single );
			}
			?>
		</section>
		<?php
	}

	/**
	 * Print an item's action as WordPress's small button, the same as in an item, if it has one.
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return void
	 */
	private function render_action( array $item ): void {
		$action = $item['action'] ?? null;

		if ( ! is_array( $action ) || empty( $action['url'] ) || empty( $action['label'] ) ) {
			return;
		}
		?>
		<a class="button button-small albert-attention__button albert-setupdone__action" href="<?php echo esc_url( (string) $action['url'] ); ?>"><?php echo esc_html( (string) $action['label'] ); ?></a>
		<?php
	}
}
