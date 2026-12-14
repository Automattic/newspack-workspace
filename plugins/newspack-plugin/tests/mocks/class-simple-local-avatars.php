<?php
/**
 * Stand-in for the Simple Local Avatars plugin, which is not part of the test
 * environment. Like the real plugin, it serves an avatar from the user's
 * `simple_local_avatar` meta through `pre_get_avatar_data` at priority 10,
 * resolving a numeric ID to a user whatever `user_type` the caller passed, and
 * skipping an avatar rated above the site's avatar rating. With its "Local
 * Avatars Only" option on, it sets its default avatar as the URL for every user
 * without an avatar it can serve.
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
	 * Plugin settings, as stored in the `simple_local_avatars` option.
	 *
	 * @var array
	 */
	public $options;

	/**
	 * Hook in, as the plugin does when it loads.
	 *
	 * @param array $options Plugin settings, such as `only` for local avatars only.
	 */
	public function __construct( array $options = [] ) {
		$this->options = $options;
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
		$meta = $user_id ? $this->get_user_local_avatar( $user_id ) : [];
		if ( ! empty( $meta['full'] ) && $this->is_rating_allowed( $user_id ) ) {
			$args['url'] = $meta['full'];
		} elseif ( ! empty( $this->options['only'] ) ) {
			$args['url'] = $this->get_default_avatar_url( $args['size'] );
		}
		if ( ! empty( $args['url'] ) ) {
			$args['found_avatar'] = true;
		}
		return $args;
	}

	/**
	 * Whether the site's avatar rating allows the user's avatar.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	private function is_rating_allowed( $user_id ) {
		$ratings       = [ 'G', 'PG', 'R', 'X' ];
		$avatar_rating = get_user_meta( $user_id, 'simple_local_avatar_rating', true );
		$site_rating   = get_option( 'avatar_rating' );
		if ( empty( $avatar_rating ) || 'G' === $avatar_rating || ! $site_rating ) {
			return true;
		}
		$avatar_weight = array_search( $avatar_rating, $ratings, true );
		return false === $avatar_weight || $avatar_weight <= array_search( $site_rating, $ratings, true );
	}

	/**
	 * The user's local avatar data.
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
	 * Assign an avatar to a user, writing the meta the plugin reads.
	 *
	 * @param int|string $url_or_media_id Attachment ID or URL.
	 * @param int        $user_id         User ID.
	 */
	public function assign_new_user_avatar( $url_or_media_id, $user_id ) {
		$meta = [];
		if ( is_numeric( $url_or_media_id ) ) {
			$meta['media_id'] = (int) $url_or_media_id;
			$url_or_media_id  = wp_get_attachment_url( (int) $url_or_media_id );
		}
		$meta['full']    = $url_or_media_id;
		$meta['blog_id'] = get_current_blog_id();
		update_user_meta( $user_id, 'simple_local_avatar', $meta );
	}

	/**
	 * Remove a user's avatar.
	 *
	 * @param int $user_id User ID.
	 */
	public function avatar_delete( $user_id ) {
		delete_user_meta( $user_id, 'simple_local_avatar' );
	}

	/**
	 * The default avatar URL for a size.
	 *
	 * @param int $size Requested avatar size.
	 *
	 * @return string
	 */
	public function get_default_avatar_url( $size ) {
		return "https://secure.gravatar.com/avatar/ad516503a11cd5ca435acc9bb6523536?s={$size}";
	}
}
