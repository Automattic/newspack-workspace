<?php
/**
 * My Account avatar: lets a reader upload a profile photo in Account settings,
 * which `get_avatar()` then shows wherever the site shows avatars.
 *
 * Readers lack `upload_files`, so the upload is handled here rather than through
 * the media library: the file is validated, cropped to a square, re-encoded with
 * an editor that writes no EXIF, XMP or IPTC metadata, and saved outside the
 * media library. With Simple Local
 * Avatars active, the photo is stored in its format so it shows everywhere that
 * plugin reaches; otherwise it is stored in our own user meta and served through
 * `pre_get_avatar_data`.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * My Account avatar.
 */
final class My_Account_Avatar {
	/**
	 * User option holding the uploaded photo when Simple Local Avatars is not active:
	 * paths of the full and small copies, relative to the site's uploads directory.
	 * Stored per site, like the files.
	 */
	const META_KEY = 'newspack_reader_avatar';

	/**
	 * User meta Simple Local Avatars stores its avatar in, read directly only
	 * while that plugin is inactive.
	 */
	const SIMPLE_LOCAL_AVATARS_META_KEY = 'simple_local_avatar';

	/**
	 * Form fields.
	 */
	const ACTION       = 'newspack_my_account_avatar';
	const NONCE_ACTION = 'newspack_my_account_avatar';
	const NONCE_FIELD  = 'newspack_my_account_avatar_nonce';
	const FILE_FIELD   = 'newspack_avatar';
	const SUBMIT_FIELD = 'newspack_avatar_action';

	/**
	 * Directory inside uploads that holds the photos.
	 */
	const DIRECTORY = 'newspack-avatars';

	/**
	 * Largest accepted file, in bytes.
	 */
	const MAX_FILE_SIZE = 5 * MB_IN_BYTES;

	/**
	 * Largest accepted image area, in pixels, so an image that is small on disk
	 * but huge once decoded cannot exhaust memory.
	 */
	const MAX_PIXELS = 25000000;

	/**
	 * Side of the stored square photo, and of the small copy served to small avatars.
	 */
	const SIZE       = 512;
	const SMALL_SIZE = 128;

	/**
	 * Uploads a reader can make in RATE_LIMIT_WINDOW seconds.
	 */
	const RATE_LIMIT        = 10;
	const RATE_LIMIT_WINDOW = HOUR_IN_SECONDS;
	const RATE_LIMIT_PREFIX = 'newspack_avatar_uploads_';

	/**
	 * Accepted file types, when the image editor can write them.
	 */
	const MIME_TYPES = [
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'webp'         => 'image/webp',
	];

	/**
	 * Formats the photo is saved in, whatever was uploaded: WebP when the image
	 * editor can write it, otherwise JPEG.
	 */
	const OUTPUT_FORMATS = [
		'webp' => 'image/webp',
		'jpg'  => 'image/jpeg',
	];

	/**
	 * Quality the photo is saved at.
	 */
	const OUTPUT_QUALITY = 80;

	/**
	 * Image editors used for avatars, in order of preference.
	 */
	const IMAGE_EDITORS = [ 'Newspack\\My_Account_Avatar_GD_Editor', 'Newspack\\My_Account_Avatar_Imagick_Editor' ];

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_action( 'template_redirect', [ __CLASS__, 'handle_request' ], 10, 0 );
		\add_filter( 'pre_get_avatar_data', [ __CLASS__, 'filter_avatar_data' ], 20, 2 );
		\add_action( 'delete_user', [ __CLASS__, 'delete_user_avatar' ], 10, 1 );
		\add_action( 'wpmu_delete_user', [ __CLASS__, 'delete_network_user_avatar' ], 10, 1 );
	}

	/**
	 * Whether readers can set a photo: only while the site shows avatars.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		/**
		 * Filters whether readers can upload a profile photo in My Account.
		 *
		 * @param bool $enabled Whether the upload is offered. Defaults to the "Show Avatars" setting.
		 */
		return (bool) \apply_filters( 'newspack_my_account_avatar_enabled', (bool) \get_option( 'show_avatars' ) );
	}

	/**
	 * The Simple Local Avatars instance, when that plugin is active.
	 *
	 * @return object|null
	 */
	public static function get_simple_local_avatars(): ?object {
		global $simple_local_avatars;
		if (
			is_object( $simple_local_avatars )
			&& is_a( $simple_local_avatars, 'Simple_Local_Avatars' )
			&& method_exists( $simple_local_avatars, 'assign_new_user_avatar' )
			&& method_exists( $simple_local_avatars, 'avatar_delete' )
			&& method_exists( $simple_local_avatars, 'get_user_local_avatar' )
		) {
			return $simple_local_avatars;
		}
		return null;
	}

	/**
	 * Path and URL of the directory that holds the photos.
	 *
	 * @return array{path: string, url: string}
	 */
	public static function get_directory(): array {
		$uploads = \wp_get_upload_dir();
		return [
			'path' => \trailingslashit( $uploads['basedir'] ) . self::DIRECTORY,
			'url'  => \trailingslashit( $uploads['baseurl'] ) . self::DIRECTORY,
		];
	}

	/**
	 * Whether the user can change the photo of the given account: only their own,
	 * and not while My Account is locked pending email verification. Uploading
	 * also needs the site to show avatars; removing does not.
	 *
	 * @param int $user_id User whose photo would change.
	 *
	 * @return bool
	 */
	public static function can_change( int $user_id ): bool {
		if ( ! $user_id || \get_current_user_id() !== $user_id ) {
			return false;
		}
		if ( ! \current_user_can( 'edit_user', $user_id ) ) {
			return false;
		}
		if ( class_exists( 'Newspack\WooCommerce_My_Account' ) && WooCommerce_My_Account::is_account_locked_for_user( $user_id ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether the user has a photo of their own rather than the Gravatar or default.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public static function has_avatar( int $user_id ): bool {
		if ( self::get_stored_paths( $user_id ) ) {
			return true;
		}
		if ( self::get_simple_local_avatars() ) {
			$meta = self::get_simple_local_avatar_meta( $user_id );
			return ! empty( $meta['full'] );
		}
		return null !== self::get_orphaned_simple_local_avatar_url( $user_id );
	}

	/**
	 * Messages for the errors an upload can end in.
	 *
	 * @param string $code Error code.
	 *
	 * @return string
	 */
	public static function get_error_message( string $code ): string {
		switch ( $code ) {
			case 'no_file':
				return \__( 'Choose a photo first.', 'newspack-plugin' );
			case 'too_large':
				return sprintf(
					/* translators: %s: largest accepted file size, such as "5 MB". */
					\__( 'That photo is over %s. Try a smaller one.', 'newspack-plugin' ),
					self::get_max_file_size_label()
				);
			case 'too_many_pixels':
				return \__( 'That photo is too large to use. Try a smaller version of it.', 'newspack-plugin' );
			case 'invalid_type':
				return \__( 'That file isn\'t a photo we can use. Try a JPG or PNG.', 'newspack-plugin' );
			case 'rate_limited':
				return \__( 'You\'ve changed your photo several times in the last hour. Try again later.', 'newspack-plugin' );
			case 'disabled':
				return \__( 'Profile photos are turned off on this site.', 'newspack-plugin' );
			case 'expired':
				return \__( 'This page expired. Reload it and try again.', 'newspack-plugin' );
			case 'not_allowed':
				return \__( 'Verify your email address to change your photo.', 'newspack-plugin' );
			default:
				return \__( 'We couldn\'t use that photo. Try a different one.', 'newspack-plugin' );
		}
	}

	/**
	 * Handle the Account settings form: upload, replace or remove the photo, then
	 * redirect back to Account settings with a notice.
	 *
	 * @codeCoverageIgnore
	 */
	public static function handle_request(): void {
		$result = self::process_request();
		if ( null === $result ) {
			return;
		}
		self::add_notice( $result['message'], $result['type'] );
		$redirect = My_Account::get_endpoint_url( My_Account::ENDPOINT_EDIT_ACCOUNT );
		\wp_safe_redirect( $redirect ? $redirect : \home_url( '/' ) );
		exit;
	}

	/**
	 * Process a submitted Account settings photo form. Only ever acts on the
	 * current user's own photo; no user ID is read from the request.
	 *
	 * @return array{type: string, message: string}|null The notice to show, or null when the request is not this form.
	 */
	public static function process_request(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- routing only; the nonce is verified below before anything changes.
		if ( ! isset( $_POST['action'] ) || self::ACTION !== \sanitize_text_field( \wp_unslash( $_POST['action'] ) ) ) {
			return null;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! \is_user_logged_in() ) {
			return null;
		}

		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? \sanitize_text_field( \wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! \wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return [
				'type'    => 'error',
				'message' => self::get_error_message( 'expired' ),
			];
		}

		$user_id = \get_current_user_id();
		if ( ! self::can_change( $user_id ) ) {
			return [
				'type'    => 'error',
				'message' => self::get_error_message( 'not_allowed' ),
			];
		}

		$operation = isset( $_POST[ self::SUBMIT_FIELD ] ) ? \sanitize_key( \wp_unslash( $_POST[ self::SUBMIT_FIELD ] ) ) : 'upload';
		if ( 'remove' === $operation ) {
			self::remove_avatar( $user_id );
			return [
				'type'    => 'success',
				'message' => \__( 'Profile photo removed.', 'newspack-plugin' ),
			];
		}

		if ( ! self::is_enabled() ) {
			return [
				'type'    => 'error',
				'message' => self::get_error_message( 'disabled' ),
			];
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is validated in handle_upload().
		$file   = isset( $_FILES[ self::FILE_FIELD ] ) && is_array( $_FILES[ self::FILE_FIELD ] ) ? $_FILES[ self::FILE_FIELD ] : [];
		$result = self::handle_upload( $user_id, $file );
		if ( \is_wp_error( $result ) ) {
			return [
				'type'    => 'error',
				'message' => self::get_error_message( $result->get_error_code() ),
			];
		}
		return [
			'type'    => 'success',
			'message' => \__( 'Profile photo updated.', 'newspack-plugin' ),
		];
	}

	/**
	 * Check an entry from `$_FILES` and set it as the user's photo.
	 *
	 * @param int   $user_id User ID.
	 * @param array $file    Entry from `$_FILES`.
	 *
	 * @return true|\WP_Error
	 */
	public static function handle_upload( int $user_id, array $file ): bool|\WP_Error {
		if ( ! isset( $file['error'], $file['tmp_name'], $file['name'] ) || is_array( $file['error'] ) ) {
			return new \WP_Error( 'no_file' );
		}
		switch ( (int) $file['error'] ) {
			case UPLOAD_ERR_OK:
				break;
			case UPLOAD_ERR_NO_FILE:
				return new \WP_Error( 'no_file' );
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return new \WP_Error( 'too_large' );
			default:
				return new \WP_Error( 'upload_failed' );
		}
		if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new \WP_Error( 'upload_failed' );
		}
		return self::set_avatar( $user_id, (string) $file['tmp_name'], \sanitize_file_name( (string) $file['name'] ) );
	}

	/**
	 * Validate an image file, crop it to a square, and make it the user's photo,
	 * replacing any photo they had.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $file_path Path of the image to use. It is read, never moved or kept.
	 * @param string $file_name Original file name, used to check the extension.
	 *
	 * @return true|\WP_Error
	 */
	public static function set_avatar( int $user_id, string $file_path, string $file_name ): bool|\WP_Error {
		if ( ! self::is_enabled() ) {
			return new \WP_Error( 'disabled' );
		}
		if ( ! $user_id || ! \get_userdata( $user_id ) ) {
			return new \WP_Error( 'not_allowed' );
		}
		if ( self::is_rate_limited( $user_id ) ) {
			return new \WP_Error( 'rate_limited' );
		}
		if ( ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			return new \WP_Error( 'no_file' );
		}
		if ( filesize( $file_path ) > self::get_max_file_size() ) {
			return new \WP_Error( 'too_large' );
		}

		$mime_types = self::get_mime_types();
		$check      = \wp_check_filetype_and_ext( $file_path, $file_name, $mime_types );
		if ( empty( $check['type'] ) || empty( $check['ext'] ) ) {
			return new \WP_Error( 'invalid_type' );
		}
		$image = \wp_getimagesize( $file_path );
		if ( ! $image || empty( $image['mime'] ) || ! in_array( $image['mime'], $mime_types, true ) || $image['mime'] !== $check['type'] ) {
			return new \WP_Error( 'invalid_type' );
		}
		if ( empty( $image[0] ) || empty( $image[1] ) ) {
			return new \WP_Error( 'invalid_image' );
		}
		if ( $image[0] * $image[1] > self::MAX_PIXELS ) {
			return new \WP_Error( 'too_many_pixels' );
		}
		if ( self::is_animated( $file_path, $image['mime'] ) ) {
			return new \WP_Error( 'invalid_image' );
		}

		self::record_upload( $user_id );

		$use_simple_local_avatars = null !== self::get_simple_local_avatars();
		$files                    = self::create_files( $file_path, $image['mime'], ! $use_simple_local_avatars );
		if ( \is_wp_error( $files ) ) {
			return $files;
		}

		self::remove_avatar( $user_id );

		$simple_local_avatars = self::get_simple_local_avatars();
		if ( $simple_local_avatars ) {
			$simple_local_avatars->assign_new_user_avatar( self::get_url( $files['full'] ), $user_id );
		} else {
			\update_user_option( $user_id, self::META_KEY, $files );
		}

		/**
		 * Fires after a reader sets a profile photo in My Account.
		 *
		 * @param int $user_id User ID.
		 */
		\do_action( 'newspack_my_account_avatar_updated', $user_id );
		return true;
	}

	/**
	 * Remove the user's photo and delete the files we created for it.
	 *
	 * A Simple Local Avatars avatar set elsewhere, such as from the media library
	 * in wp-admin, is unassigned when $include_assigned is true; its media is kept.
	 *
	 * @param int  $user_id          User ID.
	 * @param bool $include_assigned Whether to also unassign a Simple Local Avatars avatar we did not upload.
	 */
	public static function remove_avatar( int $user_id, bool $include_assigned = true ): void {
		foreach ( self::get_stored_paths( $user_id ) as $relative_path ) {
			self::delete_file( $relative_path );
		}
		\delete_user_option( $user_id, self::META_KEY );

		$meta = self::get_simple_local_avatar_meta( $user_id );
		if ( empty( $meta['full'] ) || ! is_string( $meta['full'] ) ) {
			return;
		}
		$is_own = null !== self::get_relative_path( $meta['full'] );
		if ( ! $is_own && ! $include_assigned ) {
			return;
		}
		$simple_local_avatars = self::get_simple_local_avatars();
		if ( $simple_local_avatars ) {
			$simple_local_avatars->avatar_delete( $user_id );
			return;
		}
		if ( $is_own ) {
			foreach ( $meta as $url ) {
				$relative_path = is_string( $url ) ? self::get_relative_path( $url ) : null;
				if ( $relative_path ) {
					self::delete_file( $relative_path );
				}
			}
			\delete_user_meta( $user_id, self::SIMPLE_LOCAL_AVATARS_META_KEY );
		}
	}

	/**
	 * Delete a user's uploaded photo along with their account. On multisite this
	 * hook only removes the user from one site, so deletion is left to
	 * `wpmu_delete_user`.
	 *
	 * @param int $user_id User ID.
	 */
	public static function delete_user_avatar( $user_id ): void {
		if ( \is_multisite() ) {
			return;
		}
		self::remove_avatar( (int) $user_id, false );
	}

	/**
	 * Delete a network user's uploaded photos on every site they belong to.
	 *
	 * @param int $user_id User ID.
	 */
	public static function delete_network_user_avatar( $user_id ): void {
		foreach ( \get_blogs_of_user( (int) $user_id ) as $site ) {
			\switch_to_blog( (int) $site->userblog_id );
			self::remove_avatar( (int) $user_id, false );
			\restore_current_blog();
		}
	}

	/**
	 * Serve the uploaded photo through `get_avatar()` when Simple Local Avatars
	 * has not already supplied one.
	 *
	 * @param array $args        Avatar data arguments.
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post or WP_Comment.
	 *
	 * @return array
	 */
	public static function filter_avatar_data( $args, $id_or_email ) {
		if ( ! is_array( $args ) || isset( $args['url'] ) || ! empty( $args['force_default'] ) ) {
			return $args;
		}
		if ( isset( $args['user_type'] ) && 'guest-user' === $args['user_type'] ) {
			return $args;
		}
		$user_id = self::get_user_id( $id_or_email );
		if ( ! $user_id ) {
			return $args;
		}
		$paths = self::get_stored_paths( $user_id );
		if ( ! empty( $paths['full'] ) ) {
			$size = isset( $args['size'] ) ? (int) $args['size'] : 96;
			$url  = self::get_url( ! empty( $paths['small'] ) && $size <= self::SMALL_SIZE ? $paths['small'] : $paths['full'] );
		} else {
			$url = self::get_orphaned_simple_local_avatar_url( $user_id );
		}
		if ( null === $url ) {
			return $args;
		}

		$args['url']          = $url;
		$args['found_avatar'] = true;
		return $args;
	}

	/**
	 * Print the photo controls for Account settings: the current avatar, a file
	 * field, and Upload or Replace and Remove buttons. A plain form post, so it
	 * works without JavaScript.
	 *
	 * @param \WP_User $user The signed-in user.
	 */
	public static function render_settings( $user ): void {
		if ( ! $user instanceof \WP_User || ! self::can_change( (int) $user->ID ) ) {
			return;
		}
		$has_avatar = self::has_avatar( (int) $user->ID );
		if ( ! self::is_enabled() ) {
			if ( $has_avatar ) {
				self::render_remove_only();
			}
			return;
		}
		$hint_id    = self::FILE_FIELD . '_hint';
		$hint       = sprintf(
			/* translators: %s: largest accepted file size, such as "5 MB". */
			\__( 'Shows next to your comments. Up to %s.', 'newspack-plugin' ),
			self::get_max_file_size_label()
		);
		?>
		<form class="newspack-my-account__avatar-form newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--align-start newspack-ui__stack--gap-5" method="post" action="" enctype="multipart/form-data">
			<?php
			echo \get_avatar( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_avatar() escapes its markup.
				$user->ID,
				64,
				'',
				'',
				[
					'class'      => 'newspack-my-account__avatar-preview',
					'extra_attr' => 'aria-hidden="true"',
				]
			);
			?>
			<div class="newspack-my-account__avatar-control newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-1">
				<label for="<?php echo \esc_attr( self::FILE_FIELD ); ?>"><?php \esc_html_e( 'Profile photo', 'newspack-plugin' ); ?></label>
				<input type="hidden" name="MAX_FILE_SIZE" value="<?php echo \esc_attr( (string) self::get_max_file_size() ); ?>" />
				<input
					type="file"
					class="newspack-my-account__avatar-input"
					name="<?php echo \esc_attr( self::FILE_FIELD ); ?>"
					id="<?php echo \esc_attr( self::FILE_FIELD ); ?>"
					accept="<?php echo \esc_attr( implode( ',', self::get_mime_types() ) ); ?>"
					aria-describedby="<?php echo \esc_attr( $hint_id ); ?>"
				/>
				<span class="newspack-ui__helper-text" id="<?php echo \esc_attr( $hint_id ); ?>"><?php echo \esc_html( $hint ); ?></span>
				<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--gap-2 newspack-ui__spacing-top--1">
					<?php \wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
					<input type="hidden" name="action" value="<?php echo \esc_attr( self::ACTION ); ?>" />
					<button type="submit" name="<?php echo \esc_attr( self::SUBMIT_FIELD ); ?>" value="upload" class="newspack-ui__button newspack-ui__button--secondary newspack-ui__button--small newspack-ui--block-on-interaction">
						<?php echo \esc_html( $has_avatar ? \__( 'Change photo', 'newspack-plugin' ) : \__( 'Upload photo', 'newspack-plugin' ) ); ?>
					</button>
					<?php if ( $has_avatar ) : ?>
					<button type="submit" name="<?php echo \esc_attr( self::SUBMIT_FIELD ); ?>" value="remove" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--destructive newspack-ui__button--small newspack-ui--block-on-interaction">
						<?php \esc_html_e( 'Remove photo', 'newspack-plugin' ); ?>
					</button>
					<?php endif; ?>
				</div>
			</div>
		</form>
		<?php
	}

	/**
	 * Print just the Remove action, for a reader who has a photo while the site
	 * no longer shows avatars.
	 */
	private static function render_remove_only(): void {
		?>
		<form class="newspack-my-account__avatar-form" method="post" action="">
			<?php \wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
			<input type="hidden" name="action" value="<?php echo \esc_attr( self::ACTION ); ?>" />
			<button type="submit" name="<?php echo \esc_attr( self::SUBMIT_FIELD ); ?>" value="remove" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--destructive newspack-ui__button--small newspack-ui--block-on-interaction">
				<?php \esc_html_e( 'Remove photo', 'newspack-plugin' ); ?>
			</button>
		</form>
		<?php
	}

	/**
	 * Largest accepted file, in bytes: our cap or the server's, whichever is lower.
	 *
	 * @return int
	 */
	private static function get_max_file_size(): int {
		$server_max = (int) \wp_max_upload_size();
		return $server_max > 0 ? min( self::MAX_FILE_SIZE, $server_max ) : self::MAX_FILE_SIZE;
	}

	/**
	 * The largest accepted file size for display, such as "5 MB", kept on one line.
	 *
	 * @return string
	 */
	private static function get_max_file_size_label(): string {
		return str_replace( ' ', "\u{00A0}", (string) \size_format( self::get_max_file_size() ) );
	}

	/**
	 * Whether the user has used up their uploads for now.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	private static function is_rate_limited( int $user_id ): bool {
		/**
		 * Filters how many profile photos a reader can upload in an hour.
		 *
		 * @param int $limit   Uploads allowed per hour.
		 * @param int $user_id User ID.
		 */
		$limit = (int) \apply_filters( 'newspack_my_account_avatar_upload_limit', self::RATE_LIMIT, $user_id );
		if ( $limit <= 0 ) {
			return false;
		}
		return count( self::get_recent_uploads( $user_id ) ) >= $limit;
	}

	/**
	 * Count an upload towards the user's limit.
	 *
	 * @param int $user_id User ID.
	 */
	private static function record_upload( int $user_id ): void {
		$uploads   = self::get_recent_uploads( $user_id );
		$uploads[] = time();
		\set_transient( self::RATE_LIMIT_PREFIX . $user_id, $uploads, self::RATE_LIMIT_WINDOW );
	}

	/**
	 * Times of the user's uploads within the rate limit window.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return int[]
	 */
	private static function get_recent_uploads( int $user_id ): array {
		$uploads = \get_transient( self::RATE_LIMIT_PREFIX . $user_id );
		if ( ! is_array( $uploads ) ) {
			return [];
		}
		$since = time() - self::RATE_LIMIT_WINDOW;
		return array_values(
			array_filter(
				$uploads,
				function ( $time ) use ( $since ) {
					return is_int( $time ) && $time > $since;
				}
			)
		);
	}

	/**
	 * Whether a PNG or WebP is animated. The image size functions only read the
	 * first frame, so an animation would pass the checks above and then be
	 * processed in full.
	 *
	 * @param string $file_path Image path.
	 * @param string $mime_type Image MIME type.
	 *
	 * @return bool
	 */
	public static function is_animated( string $file_path, string $mime_type ): bool {
		if ( 'image/png' !== $mime_type && 'image/webp' !== $mime_type ) {
			return false;
		}
		$contents = file_get_contents( $file_path ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		if ( false === $contents ) {
			return true;
		}
		if ( 'image/webp' === $mime_type ) {
			return 'VP8X' === substr( $contents, 12, 4 ) && ( ord( $contents[20] ?? "\0" ) & 0x02 );
		}
		$offset = 8;
		$length = strlen( $contents );
		while ( $offset + 8 <= $length ) {
			$chunk = unpack( 'Nlength', substr( $contents, $offset, 4 ) );
			$type  = substr( $contents, $offset + 4, 4 );
			if ( 'acTL' === $type ) {
				return true;
			}
			if ( 'IDAT' === $type || 'IEND' === $type ) {
				return false;
			}
			$offset += 12 + $chunk['length'];
		}
		return false;
	}

	/**
	 * Accepted file types: JPEG and PNG, plus WebP when the avatar image editor
	 * can write it.
	 *
	 * @return array<string, string> Extension patterns => MIME types.
	 */
	public static function get_mime_types(): array {
		$mime_types = self::MIME_TYPES;
		\add_filter( 'wp_image_editors', [ __CLASS__, 'image_editors' ], PHP_INT_MAX );
		$supports_webp = \wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] );
		\remove_filter( 'wp_image_editors', [ __CLASS__, 'image_editors' ], PHP_INT_MAX );
		if ( ! $supports_webp ) {
			unset( $mime_types['webp'] );
		}
		return $mime_types;
	}

	/**
	 * The image editors offered to `wp_get_image_editor()` while an avatar is
	 * processed: GD, which writes no metadata, or else Imagick with metadata stripped.
	 *
	 * @return string[]
	 */
	public static function image_editors(): array {
		require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
		require_once __DIR__ . '/class-my-account-avatar-gd-editor.php';
		require_once __DIR__ . '/class-my-account-avatar-imagick-editor.php';
		return self::IMAGE_EDITORS;
	}

	/**
	 * Crop the image to a centered square, scale it down, and save it in the
	 * photos directory under a random name, without the source's metadata, as
	 * WebP or else JPEG at a fixed quality, so stored photos stay small whatever
	 * was uploaded.
	 *
	 * @param string $file_path    Source image.
	 * @param string $mime_type    Source MIME type.
	 * @param bool   $create_small Whether to also save the small copy.
	 *
	 * @return array{full: string, small?: string}|\WP_Error Paths relative to the uploads directory.
	 */
	private static function create_files( string $file_path, string $mime_type, bool $create_small ) {
		\add_filter( 'wp_image_editors', [ __CLASS__, 'image_editors' ], PHP_INT_MAX );
		$editor = \wp_get_image_editor( $file_path, [ 'mime_type' => $mime_type ] );
		\remove_filter( 'wp_image_editors', [ __CLASS__, 'image_editors' ], PHP_INT_MAX );
		if ( \is_wp_error( $editor ) ) {
			return new \WP_Error( 'invalid_image' );
		}
		$editor->maybe_exif_rotate();
		$editor->set_quality( self::OUTPUT_QUALITY );
		$output_mime_type = $editor::supports_mime_type( 'image/webp' ) ? 'image/webp' : 'image/jpeg';
		$extension        = array_search( $output_mime_type, self::OUTPUT_FORMATS, true );
		$size             = $editor->get_size();
		if ( empty( $size['width'] ) || empty( $size['height'] ) ) {
			return new \WP_Error( 'invalid_image' );
		}
		$side   = (int) min( $size['width'], $size['height'] );
		$target = min( $side, self::SIZE );
		$crop   = $editor->crop(
			(int) floor( ( $size['width'] - $side ) / 2 ),
			(int) floor( ( $size['height'] - $side ) / 2 ),
			$side,
			$side,
			$target,
			$target
		);
		if ( \is_wp_error( $crop ) ) {
			return new \WP_Error( 'invalid_image' );
		}

		$directory = self::get_directory();
		if ( ! \wp_mkdir_p( $directory['path'] ) ) {
			return new \WP_Error( 'upload_failed' );
		}
		$name = \wp_unique_filename( $directory['path'], strtolower( \wp_generate_password( 20, false ) ) . '.' . $extension );

		$saved = $editor->save( \trailingslashit( $directory['path'] ) . $name, $output_mime_type );
		if ( \is_wp_error( $saved ) || empty( $saved['file'] ) ) {
			return new \WP_Error( 'invalid_image' );
		}
		$files = [ 'full' => self::DIRECTORY . '/' . $saved['file'] ];

		if ( $create_small ) {
			if ( $target > self::SMALL_SIZE ) {
				$resized = $editor->resize( self::SMALL_SIZE, self::SMALL_SIZE, true );
				if ( \is_wp_error( $resized ) ) {
					return $files;
				}
			}
			$small_name = pathinfo( $saved['file'], PATHINFO_FILENAME ) . '-' . self::SMALL_SIZE . '.' . $extension;
			$small      = $editor->save( \trailingslashit( $directory['path'] ) . $small_name, $output_mime_type );
			if ( ! \is_wp_error( $small ) && ! empty( $small['file'] ) ) {
				$files['small'] = self::DIRECTORY . '/' . $small['file'];
			}
		}
		return $files;
	}

	/**
	 * Paths of the user's stored photo, relative to the uploads directory.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array<string, string>
	 */
	public static function get_stored_paths( int $user_id ): array {
		$meta = \get_user_option( self::META_KEY, $user_id );
		if ( ! is_array( $meta ) || empty( $meta['full'] ) ) {
			return [];
		}
		$paths = [];
		foreach ( [ 'full', 'small' ] as $key ) {
			if ( ! empty( $meta[ $key ] ) && is_string( $meta[ $key ] ) && self::is_own_path( $meta[ $key ] ) ) {
				$paths[ $key ] = $meta[ $key ];
			}
		}
		return isset( $paths['full'] ) ? $paths : [];
	}

	/**
	 * The user's Simple Local Avatars data: through the plugin when it is active,
	 * otherwise straight from its user meta.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array
	 */
	private static function get_simple_local_avatar_meta( int $user_id ): array {
		$simple_local_avatars = self::get_simple_local_avatars();
		$meta                 = $simple_local_avatars
			? $simple_local_avatars->get_user_local_avatar( $user_id )
			: \get_user_meta( $user_id, self::SIMPLE_LOCAL_AVATARS_META_KEY, true );
		return is_array( $meta ) ? $meta : [];
	}

	/**
	 * The photo a reader uploaded through Simple Local Avatars, once that plugin is
	 * no longer active to serve it.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string|null URL, or null when there is none or the plugin is active.
	 */
	private static function get_orphaned_simple_local_avatar_url( int $user_id ): ?string {
		if ( self::get_simple_local_avatars() ) {
			return null;
		}
		$meta = self::get_simple_local_avatar_meta( $user_id );
		if ( empty( $meta['full'] ) || ! is_string( $meta['full'] ) || null === self::get_relative_path( $meta['full'] ) ) {
			return null;
		}
		return $meta['full'];
	}

	/**
	 * Whether a path relative to the uploads directory points inside the photos directory.
	 *
	 * @param string $relative_path Path relative to the uploads directory.
	 *
	 * @return bool
	 */
	private static function is_own_path( string $relative_path ): bool {
		return 0 === strpos( $relative_path, self::DIRECTORY . '/' )
			&& false === strpos( $relative_path, '..' )
			&& false === strpos( $relative_path, '\\' )
			&& false === strpos( substr( $relative_path, strlen( self::DIRECTORY ) + 1 ), '/' );
	}

	/**
	 * The path, relative to the uploads directory, of a URL inside the photos directory.
	 *
	 * @param string $url URL.
	 *
	 * @return string|null Null when the URL is not one of ours.
	 */
	private static function get_relative_path( string $url ): ?string {
		$uploads = \wp_get_upload_dir();
		$base    = \trailingslashit( $uploads['baseurl'] );
		if ( 0 !== strpos( $url, $base ) ) {
			return null;
		}
		$relative_path = substr( $url, strlen( $base ) );
		return self::is_own_path( $relative_path ) ? $relative_path : null;
	}

	/**
	 * URL of a path relative to the uploads directory.
	 *
	 * @param string $relative_path Path relative to the uploads directory.
	 *
	 * @return string
	 */
	private static function get_url( string $relative_path ): string {
		$uploads = \wp_get_upload_dir();
		return \trailingslashit( $uploads['baseurl'] ) . $relative_path;
	}

	/**
	 * Delete a file inside the photos directory.
	 *
	 * @param string $relative_path Path relative to the uploads directory.
	 */
	private static function delete_file( string $relative_path ): void {
		if ( ! self::is_own_path( $relative_path ) ) {
			return;
		}
		$uploads = \wp_get_upload_dir();
		$path    = \trailingslashit( $uploads['basedir'] ) . $relative_path;
		if ( file_exists( $path ) ) {
			\wp_delete_file( $path );
		}
	}

	/**
	 * The user an avatar request is for.
	 *
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post or WP_Comment.
	 *
	 * @return int User ID, or 0.
	 */
	private static function get_user_id( $id_or_email ): int {
		if ( is_numeric( $id_or_email ) ) {
			return (int) $id_or_email;
		}
		if ( $id_or_email instanceof \WP_User ) {
			return (int) $id_or_email->ID;
		}
		if ( $id_or_email instanceof \WP_Post ) {
			return (int) $id_or_email->post_author;
		}
		if ( $id_or_email instanceof \WP_Comment ) {
			return (int) $id_or_email->user_id;
		}
		if ( is_string( $id_or_email ) && \is_email( $id_or_email ) ) {
			$user = \get_user_by( 'email', $id_or_email );
			return $user ? (int) $user->ID : 0;
		}
		return 0;
	}

	/**
	 * Show a notice on the Account settings page the reader is sent back to.
	 *
	 * @param string $message Message.
	 * @param string $type    'success' or 'error'.
	 */
	private static function add_notice( string $message, string $type ): void {
		if ( My_Account::woocommerce_owns_shell() && function_exists( 'wc_add_notice' ) ) {
			\wc_add_notice( $message, $type );
			return;
		}
		My_Account::set_notice( $message, $type );
	}
}
My_Account_Avatar::init();
