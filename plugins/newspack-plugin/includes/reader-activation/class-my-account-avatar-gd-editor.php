<?php
/**
 * GD image editor for My Account avatars.
 *
 * GD writes no EXIF, XMP or IPTC metadata. When an avatar is saved as JPEG,
 * which has no transparency, transparent areas are flattened onto white rather
 * than turning black.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * GD editor that flattens transparency onto white for JPEG output.
 */
class My_Account_Avatar_GD_Editor extends \WP_Image_Editor_GD {
	/**
	 * Flatten for JPEG, then save.
	 *
	 * @param resource|\GdImage $image     Image to save.
	 * @param string|null       $filename  Destination path.
	 * @param string|null       $mime_type Output MIME type.
	 *
	 * @return array|\WP_Error
	 */
	protected function _save( $image, $filename = null, $mime_type = null ) { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- overrides the parent editor method.
		if ( 'image/jpeg' === $mime_type ) {
			$width     = imagesx( $image );
			$height    = imagesy( $image );
			$flattened = imagecreatetruecolor( $width, $height );
			imagefill( $flattened, 0, 0, imagecolorallocate( $flattened, 255, 255, 255 ) );
			imagealphablending( $flattened, true );
			imagecopy( $flattened, $image, 0, 0, 0, 0, $width, $height );
			$image = $flattened;
		}
		return parent::_save( $image, $filename, $mime_type );
	}
}
