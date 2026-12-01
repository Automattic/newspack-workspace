<?php
/**
 * Stand-in for the Simple Local Avatars plugin, which is not part of the test
 * environment, with the storage behavior the My Account avatar upload relies on:
 * assigning writes the user meta, deleting unlinks non-media files under uploads.
 *
 * @package Newspack\Tests
 */

if ( class_exists( 'Simple_Local_Avatars' ) ) {
	return;
}

/**
 * Simple Local Avatars mock.
 */
class Simple_Local_Avatars {
	/**
	 * User IDs avatar_delete() ran for.
	 *
	 * @var int[]
	 */
	public $deleted = [];

	/**
	 * Assign an avatar.
	 *
	 * @param string|int $url_or_media_id URL or attachment ID.
	 * @param int        $user_id         User ID.
	 */
	public function assign_new_user_avatar( $url_or_media_id, $user_id ) {
		$this->avatar_delete( $user_id );
		$meta = [];
		if ( is_numeric( $url_or_media_id ) ) {
			$meta['media_id'] = $url_or_media_id;
			$url_or_media_id  = wp_get_attachment_url( $url_or_media_id );
		}
		$meta['full']    = $url_or_media_id;
		$meta['blog_id'] = get_current_blog_id();
		update_user_meta( $user_id, 'simple_local_avatar', $meta );
	}

	/**
	 * The user's avatar data.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array
	 */
	public function get_user_local_avatar( $user_id ) {
		$meta = get_user_meta( $user_id, 'simple_local_avatar', true );
		return is_array( $meta ) ? $meta : [];
	}

	/**
	 * Delete an avatar.
	 *
	 * @param int $user_id User ID.
	 */
	public function avatar_delete( $user_id ) {
		$this->deleted[] = (int) $user_id;
		$meta            = get_user_meta( $user_id, 'simple_local_avatar', true );
		if ( ! is_array( $meta ) || empty( $meta ) ) {
			return;
		}
		if ( array_key_exists( 'media_id', $meta ) ) {
			unset( $meta['media_id'], $meta['full'] );
		}
		unset( $meta['blog_id'] );
		$uploads = wp_get_upload_dir();
		foreach ( $meta as $url ) {
			if ( 0 === strpos( $url, $uploads['baseurl'] ) ) {
				$path = str_replace( $uploads['baseurl'], $uploads['basedir'], $url );
				if ( file_exists( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
		delete_user_meta( $user_id, 'simple_local_avatar' );
	}
}
