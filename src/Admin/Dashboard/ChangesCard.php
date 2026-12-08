<?php
/**
 * Dashboard card: what assistants changed.
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

use Albert\Admin\ChangesPage;
use Albert\Admin\Rest\ChangesController;
use Albert\Database\Tables;
use Albert\Undo\ChangeQuery;
use Albert\Undo\History;
use Albert\Undo\Storage\Repository;

/**
 * The three most recently changed things, how many changes the week held,
 * and the way to the Changes screen. Shaped like the other Dashboard cards,
 * with no upgrade pitch.
 *
 * @since 1.7.0
 */
class ChangesCard {

	/**
	 * Things listed.
	 *
	 * @var int
	 */
	private const ROWS = 3;

	/**
	 * Render the card.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function render(): void {
		if ( ! Tables::journal_exists() ) {
			return;
		}

		try {
			$scope = ChangesController::viewer_scope();
			$list  = ( new ChangeQuery() )->page( 1, self::ROWS );
			$week  = ( new ChangeQuery() )->where_between( gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ), null )->page( 1, 1 );
			if ( $scope > 0 ) {
				$list->where_user( $scope );
				$week->where_user( $scope );
			}

			$things = ( new History() )->for_user( $scope )->things( $list )['things'];
			$week   = ( new Repository() )->find( $week )['total'];
			$days   = History::retention()['days'];
		} catch ( \Throwable $e ) {
			return;
		}

		$url = admin_url( 'admin.php?page=' . ChangesPage::PAGE_SLUG );
		?>
		<section class="albert-card albert-changes-card" aria-labelledby="albert-changes-card-title">
			<div class="albert-card__header">
				<div class="albert-card__text">
					<h2 class="albert-card__title" id="albert-changes-card-title"><?php esc_html_e( 'Assistant changes', 'albert-ai-butler' ); ?></h2>
					<p class="albert-card__description">
						<?php
						if ( $days === 0 ) {
							echo esc_html( $things === [] ? __( 'No assistant changes to revert.', 'albert-ai-butler' ) : __( 'The latest changes assistants made', 'albert-ai-butler' ) );
						} else {
							echo esc_html(
								$things === []
									/* translators: %d: number of days changes are kept. */
									? sprintf( _n( 'No assistant changes in the last %d day.', 'No assistant changes in the last %d days.', $days, 'albert-ai-butler' ), $days )
									/* translators: %d: number of days changes are kept. */
									: sprintf( _n( 'What assistants changed in the last %d day', 'What assistants changed in the last %d days', $days, 'albert-ai-butler' ), $days )
							);
						}
						?>
					</p>
				</div>
			</div>
			<?php if ( $things !== [] ) { ?>
				<ul class="albert-changes-card__list">
					<?php foreach ( $things as $thing ) { ?>
						<li class="albert-changes-card__item">
							<a class="albert-changes-card__what" href="<?php echo esc_url( add_query_arg( 'thing', rawurlencode( (string) $thing['key'] ), $url ) ); ?>"><?php echo esc_html( (string) $thing['label'] ); ?></a>
							<time datetime="<?php echo esc_attr( (string) $thing['latest_at'] ); ?>"><?php echo esc_html( self::when( (string) $thing['latest_at'] ) ); ?></time>
							<span class="albert-changes-card__meta"><?php echo esc_html( self::meta( $thing ) ); ?></span>
						</li>
					<?php } ?>
				</ul>
			<?php } ?>
			<div class="albert-changes-card__foot">
				<?php if ( $week > 0 ) { ?>
					<span>
						<?php
						/* translators: %d: number of changes. */
						echo esc_html( sprintf( _n( '%d change this week', '%d changes this week', $week, 'albert-ai-butler' ), $week ) );
						?>
					</span>
				<?php } ?>
				<a class="button" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'See all changes', 'albert-ai-butler' ); ?></a>
			</div>
		</section>
		<?php
	}

	/**
	 * A thing's line: how many changes by whom, and whether the latest can be reverted.
	 *
	 * @param array<string, mixed> $thing A row of {@see History::things()}.
	 *
	 * @return string
	 */
	private static function meta( array $thing ): string {
		$count   = (int) ( $thing['changes']['assistant'] ?? 0 );
		$clients = (array) ( $thing['changes']['last_clients'] ?? [] );
		$by      = $clients === [] ? __( 'an assistant', 'albert-ai-butler' ) : wp_sprintf( '%l', $clients );

		// Only what holds without reading the site: whether it is revertable now is the screen's to say.
		$state = match ( $thing['latest']['revert']['state'] ?? null ) {
			'reverted' => __( 'Reverted', 'albert-ai-butler' ),
			'cannot'   => __( 'Can\'t be reverted', 'albert-ai-butler' ),
			default    => '',
		};

		/* translators: 1: number of changes, 2: assistant names, such as "Claude and ChatGPT". */
		$line = sprintf( _n( '%1$d change by %2$s', '%1$d changes by %2$s', $count, 'albert-ai-butler' ), $count, $by );

		/* translators: 1: number of changes and by whom, 2: whether the latest can be reverted. */
		return $state === '' ? $line : sprintf( __( '%1$s · %2$s', 'albert-ai-butler' ), $line, $state );
	}

	/**
	 * When, in the site's time: the time today, else the date.
	 *
	 * @param string $iso ISO 8601 UTC.
	 *
	 * @return string
	 */
	private static function when( string $iso ): string {
		$timestamp = (int) strtotime( $iso );

		return wp_date( 'Y-m-d' ) === wp_date( 'Y-m-d', $timestamp )
			? (string) wp_date( (string) get_option( 'time_format' ), $timestamp )
			: (string) wp_date( (string) get_option( 'date_format' ), $timestamp );
	}
}
