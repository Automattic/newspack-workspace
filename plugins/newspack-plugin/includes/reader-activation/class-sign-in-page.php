<?php
/**
 * Signs readers in on a full-screen page instead of the modal.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Publishers choose whether readers sign in through the modal or on a page,
 * which is the signed-out My Account page, with an optional logo and image.
 */
final class Sign_In_Page {
	/**
	 * Readers sign in through the modal.
	 */
	const DISPLAY_MODAL = 'modal';

	/**
	 * Readers sign in on the page.
	 */
	const DISPLAY_PAGE = 'page';

	/**
	 * Sides of the form the image can sit on.
	 */
	const POSITIONS = [ 'left', 'right' ];

	/**
	 * Whether readers sign in on the page.
	 *
	 * Only where the modal would otherwise sign them in, so WooCommerce My
	 * Account v0 keeps its own form.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return Reader_Activation::is_enabled()
			&& self::DISPLAY_PAGE === Reader_Activation::get_setting( 'sign_in_display' )
			&& My_Account_Sign_In_Redirect::signs_in_with_modal();
	}

	/**
	 * The logo and image the page shows.
	 *
	 * @return array{logo: ?array{id:int,url:string}, image: ?array{id:int,url:string}}
	 */
	public static function get_media(): array {
		return [
			'logo'  => self::get_attachment( (int) Reader_Activation::get_setting( 'sign_in_logo' ) ),
			'image' => self::get_attachment( (int) Reader_Activation::get_setting( 'sign_in_image' ) ),
		];
	}

	/**
	 * An image attachment's ID and full-size URL.
	 *
	 * @param int $id Attachment ID.
	 *
	 * @return ?array{id:int,url:string} Null when the attachment has no image.
	 */
	private static function get_attachment( int $id ): ?array {
		if ( ! $id ) {
			return null;
		}
		$url = \wp_get_attachment_image_url( $id, 'full' );
		if ( ! $url ) {
			return null;
		}
		return [
			'id'  => $id,
			'url' => $url,
		];
	}
}
