<?php
/**
 * Icons for the attention card, status card and notification center
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * Inline SVG icons, always decorative: hidden from assistive technology and
 * never focusable. Whatever an icon means is said in text next to it.
 *
 * @since 1.7.0
 */
final class Icons {

	/**
	 * Icon name => [ viewBox size, inner markup ].
	 *
	 * Level icons differ by shape, not only colour: a filled circle for urgent,
	 * a triangle for a warning.
	 *
	 * @var array<string, array{0: int, 1: string}>
	 * @since 1.7.0
	 */
	private const SHAPES = [
		'urgent'    => [ 20, '<circle cx="10" cy="10" r="9" fill="currentColor"/><path d="M10 5.5v5.25" stroke="#fff" stroke-width="2" stroke-linecap="round"/><circle cx="10" cy="14.25" r="1.25" fill="#fff"/>' ],
		'attention' => [ 20, '<path d="M8.7 3.3a1.5 1.5 0 0 1 2.6 0l6.4 11.2a1.5 1.5 0 0 1-1.3 2.25H3.6a1.5 1.5 0 0 1-1.3-2.25Z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M10 7.75v3.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/><circle cx="10" cy="13.9" r=".9" fill="currentColor"/>' ],
		'close'     => [ 16, '<path d="M4.5 4.5l7 7M11.5 4.5l-7 7" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>' ],
		'bell'      => [ 20, '<path d="M10 3.75a4.25 4.25 0 0 0-4.25 4.25v2.6L4.5 13.25h11L14.25 10.6V8A4.25 4.25 0 0 0 10 3.75Z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M8.4 15.5a1.7 1.7 0 0 0 3.2 0" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>' ],
		'check'     => [ 16, '<path d="M3.5 8.5 6.5 11.5 12.5 5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>' ],
	];

	/**
	 * An icon's markup.
	 *
	 * Built from the constants above only, so it needs no escaping; the
	 * tooltip helper takes it inside a button it parses.
	 *
	 * @since 1.7.0
	 *
	 * @param string $name One of the shape names.
	 * @param int    $size Rendered width and height in pixels.
	 *
	 * @return string Empty for an unknown name.
	 */
	public static function get( string $name, int $size = 20 ): string {
		if ( ! isset( self::SHAPES[ $name ] ) ) {
			return '';
		}

		[ $box, $inner ] = self::SHAPES[ $name ];

		return sprintf(
			'<svg width="%1$d" height="%1$d" viewBox="0 0 %2$d %2$d" aria-hidden="true" focusable="false">%3$s</svg>',
			$size,
			$box,
			$inner
		);
	}

	/**
	 * Print an icon.
	 *
	 * @since 1.7.0
	 *
	 * @param string $name One of the shape names.
	 * @param int    $size Rendered width and height in pixels.
	 *
	 * @return void
	 */
	public static function render( string $name, int $size = 20 ): void {
		echo self::get( $name, $size ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constant markup, see get().
	}
}
