<?php
/**
 * Imagick image editor for My Account avatars that saves no metadata.
 *
 * Core's Imagick editor keeps EXIF, XMP and IPTC profiles when it saves, so a
 * photo straight from a phone would keep its GPS position. This editor is only
 * offered to `wp_get_image_editor()` while an avatar is processed, and only when
 * GD, which writes no metadata, is unavailable.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Imagick editor that strips every profile but the ICC color profile before saving,
 * and flattens transparency onto white for JPEG output.
 */
class My_Account_Avatar_Imagick_Editor extends \WP_Image_Editor_Imagick {
	/**
	 * Strip metadata, then save.
	 *
	 * @param \Imagick    $image     Image to save.
	 * @param string|null $filename  Destination path.
	 * @param string|null $mime_type Output MIME type.
	 *
	 * @return array|\WP_Error
	 */
	protected function _save( $image, $filename = null, $mime_type = null ) { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- overrides the parent editor method.
		try {
			$icc = $image->getImageProfiles( 'icc', true );
			$image->stripImage();
			if ( ! empty( $icc['icc'] ) ) {
				$image->profileImage( 'icc', $icc['icc'] );
			}
			if ( 'image/jpeg' === $mime_type ) {
				$image->setImageBackgroundColor( 'white' );
				$image->setImageAlphaChannel( \Imagick::ALPHACHANNEL_REMOVE );
			}
		} catch ( \Exception $e ) {
			return new \WP_Error( 'image_save_error', $e->getMessage(), $filename );
		}
		return parent::_save( $image, $filename, $mime_type );
	}
}
