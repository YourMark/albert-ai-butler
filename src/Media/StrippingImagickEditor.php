<?php
/**
 * Imagick image editor that can drop a picture's metadata
 *
 * @package Albert
 * @subpackage Media
 * @since      1.7.0
 */

namespace Albert\Media;

defined( 'ABSPATH' ) || exit;

use WP_Image_Editor_Imagick;

/**
 * Imagick keeps EXIF, IPTC and XMP through a resize and a save, location included.
 *
 * Only offered through `wp_image_editors`, which core applies after loading
 * the parent class.
 *
 * @since 1.7.0
 */
class StrippingImagickEditor extends WP_Image_Editor_Imagick {

	/**
	 * Remove every profile and comment except the colour profile, which carries no personal data.
	 *
	 * @return bool False when Imagick could not strip the image.
	 * @since 1.7.0
	 */
	public function strip_metadata(): bool {
		try {
			$icc = $this->image->getImageProfiles( 'icc', true )['icc'] ?? null;
			$this->image->stripImage();
			if ( is_string( $icc ) && $icc !== '' ) {
				$this->image->profileImage( 'icc', $icc );
			}
		} catch ( \Exception $e ) {
			return false;
		}

		return true;
	}
}
