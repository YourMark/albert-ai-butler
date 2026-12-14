<?php
/**
 * Prints a Dashboard page with the real attention, status and notification
 * markup, for the browser test in notifications.mjs.
 *
 * Runs without WordPress: the unit stubs stand in for core, and the state
 * comes from the reference in docs/design/notification-center.
 *
 * Usage: php tests/Dashboard/render-fixture.php busy|calm|two|warnings|addon|status [rtl] [current tab]
 * Or, for what the refresh endpoint answers: php tests/Dashboard/render-fixture.php items limit,skills
 *
 * @package Albert
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.EnqueuedResources -- A test fixture that prints its own page.

use Albert\Admin\Dashboard\AttentionCard;
use Albert\Admin\Dashboard\NotificationSet;
use Albert\Admin\Dashboard\StatusCard;
use Albert\Admin\NotificationCenter;

require_once dirname( __DIR__ ) . '/Unit/stubs/wordpress.php';
require_once dirname( __DIR__ ) . '/bootstrap-unit.php';

foreach (
	[
		'esc_attr'           => static fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ),
		'esc_attr_e'         => static function ( $text ): void {
			echo htmlspecialchars( (string) $text, ENT_QUOTES );
		},
		'esc_attr__'         => static fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ),
		'_x'                 => static fn( $text ) => $text,
		'wp_kses'            => static fn( $html ) => $html,
		'wp_date'            => static fn( $format, $timestamp ) => gmdate( $format, $timestamp ),
		'get_current_screen' => static fn() => null,
		'human_time_diff'    => static function ( $from, $to ) {
			$seconds = abs( $to - $from );
			foreach ( [ [ 86400, 'day' ], [ 3600, 'hour' ], [ 60, 'min' ] ] as [ $size, $unit ] ) {
				if ( $seconds >= $size || $unit === 'min' ) {
					$n = max( 1, (int) round( $seconds / $size ) );
					return $n . ' ' . $unit . ( $n === 1 ? '' : 's' );
				}
			}
		},
	] as $name => $callback
) {
	if ( ! function_exists( $name ) ) {
		$GLOBALS['albert_fixture_functions'][ $name ] = $callback;
		eval( "function {$name}( ...\$args ) { return \$GLOBALS['albert_fixture_functions']['{$name}']( ...\$args ); }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Stub definitions only.
	}
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

$now   = strtotime( '2026-12-07 15:00:00 UTC' );
$items = [
	'permalinks' => [
		'id'                 => 'permalinks-plain',
		'tone'               => 'danger',
		'title'              => 'Assistants can\'t connect while permalinks are set to Plain',
		'detail'             => 'Albert\'s sign-in addresses need a permalink structure. Choose any other setting, such as Post name.',
		'action'             => [
			'label' => 'Change permalinks',
			'url'   => '#permalinks',
		],
		'blocks_connections' => true,
	],
	'limit'      => [
		'id'                 => 'client-limit-reached',
		'tone'               => 'danger',
		'title'              => 'New assistants can\'t connect: the connection limit is reached',
		'detail'             => 'This site allows 25 connected apps, and every place is in use.',
		'action'             => [
			'label' => 'Open Connections screen',
			'url'   => '#connections',
		],
		'blocks_connections' => true,
	],
	'endpoint'   => [
		'id'          => 'endpoint-override-invalid',
		'tone'        => 'warning',
		'title'       => 'Assistants get this site\'s own address, not the one set in code',
		'detail'      => 'The albert/mcp/external_url filter returns http://tunnel.test:3000, which Albert can\'t use: it uses port 3000, which WordPress doesn\'t allow.',
		'action'      => [
			'label' => 'See address on Connections',
			'url'   => '#connections',
		],
		'dismissible' => true,
	],
	'urgent'     => [
		'id'    => 'addon-urgent',
		'tone'  => 'danger',
		'title' => 'An add-on reports something urgent',
	],
	'abilities'  => [
		'id'          => 'abilities-to-review',
		'tone'        => 'warning',
		'title'       => '5 new abilities are switched off until you review them',
		'detail'      => 'An update or another plugin added them after you saved your abilities, so assistants can\'t use them yet. Switch each one on or off, or mark it as reviewed to keep it off.',
		'action'      => [
			'label' => 'Review new abilities',
			'url'   => '#abilities',
		],
		'dismissible' => true,
		'date'        => strtotime( '2026-12-01 09:42:00 UTC' ),
	],
	'skills'     => [
		'id'          => 'skills-unreachable',
		'tone'        => 'warning',
		'title'       => '3 skills apply to this site but no assistant can read them',
		'detail'      => 'Fetching a skill needs the Get skill ability, which is switched off.',
		'action'      => [
			'label' => 'Switch on Get skill ability',
			'url'   => '#skills',
		],
		'dismissible' => true,
		'date'        => strtotime( '2026-12-02 15:05:00 UTC' ),
	],
	'bare'       => [
		'id'    => 'addon-bare',
		'tone'  => 'warning',
		'title' => 'An add-on noticed something, with no date, detail, link or cross',
	],
];

$state = $argv[1] ?? 'busy';

if ( $state === 'items' ) {
	$keys = array_filter( explode( ',', $argv[2] ?? '' ) );
	$set  = NotificationSet::from_items( Albert\Admin\Dashboard\FirstSeen::stamp( array_map( static fn( string $key ): array => $items[ $key ], $keys ), $now - 3 * 3600 ) );
	$item = new Albert\Admin\Dashboard\AttentionItem( $now );

	foreach ( $set->items() as $one ) {
		$item->render( $one );
	}

	return;
}

$keys = match ( $state ) {
	'calm'     => [],
	'two'      => [ 'permalinks', 'limit', 'endpoint', 'abilities', 'skills' ],
	'warnings' => [ 'endpoint', 'abilities', 'skills' ],
	// The tab bar, and with it the panel, is left out when there is one tab.
	'no-panel' => [ 'endpoint', 'abilities', 'skills' ],
	'addon'    => [ 'abilities', 'bare', 'skills' ],
	'status'   => [ 'limit' ],
	default    => [ 'limit', 'urgent', 'endpoint', 'abilities', 'skills' ],
};

// Dated as Attention::items() dates them: the source's own date, else first seen, now.
$set = NotificationSet::from_items( Albert\Admin\Dashboard\FirstSeen::stamp( array_map( static fn( string $key ): array => $items[ $key ], $keys ), $now - 3 * 3600 ) );

( new ReflectionProperty( NotificationCenter::class, 'current' ) )->setValue( null, $set );

?>
<!DOCTYPE html>
<html lang="en" dir="<?php echo ( $argv[2] ?? '' ) === 'rtl' ? 'rtl' : 'ltr'; ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Albert Dashboard fixture</title>
<link rel="stylesheet" href="/wp-includes/css/dashicons.css">
<link rel="stylesheet" href="/wp-includes/css/buttons.css">
<link rel="stylesheet" href="/wp-admin/css/common.css">
<link rel="stylesheet" href="/assets/css/albert-tokens.css">
<link rel="stylesheet" href="/assets/css/albert-primitives.css">
<link rel="stylesheet" href="/assets/css/admin-settings.css">
<link rel="stylesheet" href="/assets/css/admin-notifications.css">
<style>body{margin:0;background:#f0f0f1;font:13px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}.fixture-content{padding-inline:20px}.fixture-content .wrap{margin:10px 20px 0 2px}.wrap{max-width:1186px}</style>
</head><body class="wp-admin wp-core-ui">
<?php if ( $state !== 'no-panel' ) { ?>
<div class="albert-nav" style="margin-inline-start:0;padding-inline-start:20px">
	<div class="albert-nav__inner">
		<nav class="albert-nav__menu" aria-label="Albert">
			<span class="albert-nav__brand">Albert</span>
			<ul class="albert-nav__list">
				<?php foreach ( [ 'Dashboard', 'Abilities', 'Skills', 'Context', 'Connections', 'Approvals', 'Settings' ] as $tab_label ) : ?>
					<li class="albert-nav__item"><a class="albert-nav__link" data-label="<?php echo $tab_label; ?>" href="#"<?php echo $tab_label === ( $argv[3] ?? 'Dashboard' ) ? ' aria-current="page"' : ''; ?>><?php echo $tab_label; ?></a></li>
				<?php endforeach; ?>
			</ul>
		</nav>
		<?php ( new NotificationCenter() )->render(); ?>
	</div>
</div>
<?php } ?>
<main class="fixture-content"><div class="wrap albert-dashboard-page"><div class="albert-page">
	<div class="albert-page__header"><div class="albert-page__text"><h1 class="albert-page__title">Albert</h1></div></div>
	<div class="albert-page__body">
		<?php
		if ( $set->status !== [] ) {
			( new StatusCard() )->render( $set->status );
		} else {
			echo '<section class="albert-setupdone"><span class="albert-setupdone__icon dashicons dashicons-yes-alt" aria-hidden="true"></span><div class="albert-setupdone__text"><p class="albert-setupdone__title">Albert is connected and ready</p><p class="albert-setupdone__detail">Setup complete. 1 assistant connected, 41 of 71 abilities enabled.</p></div></section>';
		}
		?>
		<?php ( new AttentionCard( $now ) )->render( $set ); ?>
		<p><a href="#after" id="after">A link after the card</a></p>
	</div>
</div></div></main>
<script>
window.wp = {
	i18n: {
		__: ( text ) => text,
		_n: ( one, many, count ) => ( count === 1 ? one : many ),
		_x: ( text ) => text,
		sprintf: ( format, ...args ) => {
			let i = 0;
			return format.replace( /%(?:(\d+)\$)?[sd]/g, ( m, n ) => String( n ? args[ n - 1 ] : args[ i++ ] ) );
		},
	},
	a11y: { speak: ( message ) => window.spoken.push( message ) },
};
window.spoken = [];
window.albertNotifications = { ajaxUrl: '/ajax', dismissAction: 'albert_dismiss_attention', dismissNonce: 'n1', undoAction: 'albert_undo_dismiss', undoNonce: 'n2', refreshAction: 'albert_notifications', refreshNonce: 'n3' };
</script>
<script src="/assets/js/admin-notifications.js"></script>
</body></html>
