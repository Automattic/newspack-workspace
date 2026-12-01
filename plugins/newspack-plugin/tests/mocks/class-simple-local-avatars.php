<?php
/**
 * Stand-in for the Simple Local Avatars plugin, which is not part of the test
 * environment. Like the real plugin, it serves an avatar from the user's
 * `simple_local_avatar` meta through `pre_get_avatar_data` at priority 10,
 * resolving a numeric ID to a user whatever `user_type` the caller passed.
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
	 * Hook in, as the plugin does when it loads.
	 */
	public function __construct() {
		add_filter( 'pre_get_avatar_data', [ $this, 'get_avatar_data' ], 10, 2 );
		$GLOBALS['simple_local_avatars'] = $this;
	}

	/**
	 * Unhook, as if the plugin were deactivated.
	 */
	public function remove() {
		remove_filter( 'pre_get_avatar_data', [ $this, 'get_avatar_data' ], 10 );
		unset( $GLOBALS['simple_local_avatars'] );
	}

	/**
	 * Serve the user's local avatar.
	 *
	 * @param array $args        Avatar data arguments.
	 * @param mixed $id_or_email User ID, email or WP_User.
	 *
	 * @return array
	 */
	public function get_avatar_data( $args, $id_or_email ) {
		if ( ! empty( $args['force_default'] ) ) {
			return $args;
		}
		$user_id = 0;
		if ( is_numeric( $id_or_email ) ) {
			$user_id = (int) $id_or_email;
		} elseif ( $id_or_email instanceof WP_User ) {
			$user_id = $id_or_email->ID;
		} elseif ( is_string( $id_or_email ) ) {
			$user    = get_user_by( 'email', $id_or_email );
			$user_id = $user ? $user->ID : 0;
		}
		$meta = $user_id ? get_user_meta( $user_id, 'simple_local_avatar', true ) : [];
		if ( is_array( $meta ) && ! empty( $meta['full'] ) ) {
			$args['url']          = $meta['full'];
			$args['found_avatar'] = true;
		}
		return $args;
	}
}
