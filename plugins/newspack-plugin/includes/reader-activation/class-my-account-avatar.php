<?php
/**
 * My Account avatar: lets a reader upload a profile photo in Account settings,
 * which `get_avatar()` then shows wherever the site shows avatars.
 *
 * Readers lack `upload_files`, so the upload is handled here: the file is
 * validated, cropped to a square, and re-encoded with an editor that writes no
 * EXIF, XMP or IPTC metadata. The result is then added to the media library as an
 * attachment authored by the reader, so offload, CDN and backup tools handle it
 * like any other upload, and hidden from the library's listings unless an editor
 * asks for reader photos. The attachment is served through `pre_get_avatar_data`
 * only, never through Simple Local Avatars, whose own avatars still win.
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
	 * Reader Activation setting that lets readers upload a photo. Off by default,
	 * because the photos are public wherever the site shows avatars.
	 */
	const SETTING = 'my_account_avatar_upload';

	/**
	 * User option holding the attachment ID of the reader's photo. Stored per
	 * site, like the attachment.
	 */
	const META_KEY = 'newspack_reader_avatar';

	/**
	 * Post meta marking an attachment as a reader's photo.
	 */
	const ATTACHMENT_FLAG = '_newspack_reader_avatar';

	/**
	 * The one image size generated for reader photos, served to small avatars.
	 */
	const IMAGE_SIZE = 'newspack-reader-avatar';

	/**
	 * Autoloaded option set once the site has a reader photo. Until then, none of
	 * the hooks that only matter for reader photos run.
	 */
	const HAS_AVATARS_OPTION = 'newspack_has_reader_avatars';

	/**
	 * Media Library filter value that lists reader photos.
	 */
	const LIBRARY_FILTER = 'newspack-reader-photo';

	/**
	 * Media Library list query parameter that lists reader photos.
	 */
	const LIST_FILTER_PARAM = 'newspack_reader_photos';

	/**
	 * Form fields.
	 */
	const ACTION       = 'newspack_my_account_avatar';
	const NONCE_ACTION = 'newspack_my_account_avatar';
	const NONCE_FIELD  = 'newspack_my_account_avatar_nonce';
	const FILE_FIELD   = 'newspack_avatar';
	const SUBMIT_FIELD = 'newspack_avatar_action';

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
	 * Size, in pixels, of the photo shown in Account settings.
	 */
	const PREVIEW_SIZE = 72;

	/**
	 * Avatar sizes, in pixels, sent back to a photo form sent with `fetch`: the
	 * account menu's and the preview's, each at 1x and 2x.
	 */
	const JSON_AVATAR_SIZES = [ 32, 64, self::PREVIEW_SIZE, self::PREVIEW_SIZE * 2 ];

	/**
	 * User meta caching whether the reader has a Gravatar: a fingerprint of the
	 * Gravatar URL checked, the result, and when it expires.
	 */
	const GRAVATAR_META_KEY = 'newspack_reader_gravatar';

	/**
	 * Gravatar's page for changing the photo on a Gravatar account.
	 */
	const GRAVATAR_MANAGE_URL = 'https://gravatar.com/profile/avatars';

	/**
	 * Seconds to wait for Gravatar before showing the photo row as if the reader
	 * had none.
	 */
	const GRAVATAR_TIMEOUT = 1;

	/**
	 * How long each Gravatar check result is kept, in seconds. A reader who has no
	 * Gravatar yet may be setting one up, and an unanswered check is retried soon.
	 */
	const GRAVATAR_CACHE_TTL = [
		'found'   => DAY_IN_SECONDS,
		'missing' => HOUR_IN_SECONDS,
		'unknown' => 10 * MINUTE_IN_SECONDS,
	];

	/**
	 * Image editors used for avatars, in order of preference.
	 */
	const IMAGE_EDITORS = [ 'Newspack\\My_Account_Avatar_GD_Editor', 'Newspack\\My_Account_Avatar_Imagick_Editor' ];

	/**
	 * Whether a reader photo is being added to the media library right now.
	 *
	 * @var bool
	 */
	private static $processing = false;

	/**
	 * Whether reader photos are enabled, before the
	 * `newspack_my_account_avatar_enabled` filter, keyed by site ID.
	 *
	 * @var array<int, bool>
	 */
	private static $enabled_by_site = [];

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_action( 'template_redirect', [ __CLASS__, 'handle_request' ], 10, 0 );
		\add_filter( 'sanitize_option_' . Reader_Activation::OPTIONS_PREFIX . self::SETTING, [ __CLASS__, 'sanitize_setting' ], 10, 1 );
		\add_filter( 'pre_get_avatar_data', [ __CLASS__, 'filter_avatar_data' ], 20, 2 );
		\add_action( 'delete_user', [ __CLASS__, 'delete_user_avatar' ], 10, 1 );
		\add_action( 'remove_user_from_blog', [ __CLASS__, 'delete_user_avatar' ], 10, 1 );
		\add_filter( 'intermediate_image_sizes_advanced', [ __CLASS__, 'filter_image_sizes' ], 10, 3 );
		\add_filter( 'wp_privacy_personal_data_exporters', [ __CLASS__, 'register_exporter' ], 10, 1 );
		\add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_eraser' ], 10, 1 );
		foreach ( [ Reader_Activation::OPTIONS_PREFIX . self::SETTING, 'show_avatars' ] as $option ) {
			\add_action( "add_option_{$option}", [ __CLASS__, 'reset_enabled_cache' ], 10, 0 );
			\add_action( "update_option_{$option}", [ __CLASS__, 'reset_enabled_cache' ], 10, 0 );
			\add_action( "delete_option_{$option}", [ __CLASS__, 'reset_enabled_cache' ], 10, 0 );
		}
		foreach ( [ 'switch_theme', 'start_previewing_theme', 'stop_previewing_theme' ] as $hook ) {
			\add_action( $hook, [ __CLASS__, 'reset_enabled_cache' ], 10, 0 );
		}
		if ( self::has_reader_avatars() ) {
			self::register_reader_avatar_hooks();
		}
	}

	/**
	 * Whether the site has ever stored a reader photo.
	 *
	 * @return bool
	 */
	public static function has_reader_avatars(): bool {
		return (bool) \get_option( self::HAS_AVATARS_OPTION );
	}

	/**
	 * Record that the site has a reader photo, and hook in what that needs.
	 */
	private static function mark_has_reader_avatars(): void {
		if ( self::has_reader_avatars() ) {
			return;
		}
		\update_option( self::HAS_AVATARS_OPTION, 1, true );
		self::register_reader_avatar_hooks();
	}

	/**
	 * Hook in what only matters once reader photos exist: the image size, keeping
	 * them out of media listings, and tidying up when one is deleted.
	 */
	public static function register_reader_avatar_hooks(): void {
		if ( \has_filter( 'rest_attachment_query', [ __CLASS__, 'filter_rest_media_query' ] ) ) {
			return;
		}
		if ( \did_action( 'init' ) ) {
			self::register_image_size();
		} else {
			\add_action( 'init', [ __CLASS__, 'register_image_size' ], 10, 0 );
		}
		\add_action( 'delete_attachment', [ __CLASS__, 'handle_deleted_attachment' ], 10, 1 );
		\add_filter( 'ajax_query_attachments_args', [ __CLASS__, 'filter_media_modal_query' ], 10, 1 );
		\add_action( 'pre_get_posts', [ __CLASS__, 'filter_media_list_query' ], 10, 1 );
		\add_filter( 'rest_attachment_query', [ __CLASS__, 'filter_rest_media_query' ], 10, 1 );
		\add_filter( 'post_mime_types', [ __CLASS__, 'add_library_filter' ], 10, 1 );
		\add_action( 'restrict_manage_posts', [ __CLASS__, 'render_library_list_filter' ], 10, 1 );
	}

	/**
	 * Register the image size generated for reader photos.
	 */
	public static function register_image_size(): void {
		\add_image_size( self::IMAGE_SIZE, self::SMALL_SIZE, self::SMALL_SIZE, true );
	}

	/**
	 * Whether the publisher can offer reader photo uploads: on block themes only.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return \wp_is_block_theme();
	}

	/**
	 * Whether reader photos are on, so readers can upload one and stored photos
	 * are shown: only on a block theme, while the publisher allows it and the
	 * site shows avatars. With uploads off, stored photos are kept but not
	 * shown, and Account settings offers no photo controls; turning uploads
	 * back on shows the photos again. The settings and theme are read once per
	 * request and site, and again after either changes, since `get_avatar()`
	 * asks on every call; the filter below still runs every time.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		$site_id = \get_current_blog_id();
		if ( ! isset( self::$enabled_by_site[ $site_id ] ) ) {
			self::$enabled_by_site[ $site_id ] = self::is_available() && (bool) \get_option( 'show_avatars' ) && (bool) Reader_Activation::get_setting( self::SETTING );
		}
		$enabled = self::$enabled_by_site[ $site_id ];

		/**
		 * Filters whether reader profile photos are on: whether readers can upload
		 * one in My Account, and whether stored photos are shown wherever the site
		 * shows avatars. Returning false hides every stored reader photo, not only
		 * the upload; the photos are kept and show again once this returns true.
		 * This filter runs on every call, while filters on the underlying options
		 * and settings are read once per request, so a per-call override belongs
		 * here.
		 *
		 * @param bool $enabled Whether readers can upload a photo and stored photos are shown.
		 *                      Defaults to a block theme with the Reader Profile Photos and
		 *                      "Show Avatars" settings both on.
		 */
		return (bool) \apply_filters( 'newspack_my_account_avatar_enabled', $enabled );
	}

	/**
	 * Forget whether reader photos are enabled, so the next check reads the
	 * settings and theme again.
	 */
	public static function reset_enabled_cache(): void {
		self::$enabled_by_site = [];
	}

	/**
	 * Store the Reader Profile Photos setting as 1 or 0.
	 *
	 * @param mixed $value Submitted value.
	 *
	 * @return int
	 */
	public static function sanitize_setting( $value ): int {
		return is_scalar( $value ) && \rest_sanitize_boolean( $value ) ? 1 : 0;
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
	 * Whether the user has uploaded a photo.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public static function has_avatar( int $user_id ): bool {
		return (bool) self::get_attachment_id( $user_id );
	}

	/**
	 * Whether the avatar the site shows for the user is their own Gravatar. Asked
	 * only while reader photos are on and the user has not uploaded one, and only
	 * when the site would show a Gravatar at all: another plugin's avatar, or a
	 * forced default image, means the answer would never be seen. Gravatar is
	 * asked for the same image URL `get_avatar()` uses, so only the email hash it
	 * already prints leaves the site. The answer is kept per user, keyed to that
	 * URL, so a changed email address or avatar rating asks again.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool|null True when the user has a Gravatar, false when they have
	 *                   none, null when it was not asked or Gravatar did not answer.
	 */
	public static function has_gravatar( int $user_id ): ?bool {
		if ( ! $user_id || ! self::is_enabled() || self::has_avatar( $user_id ) ) {
			return null;
		}

		/**
		 * Filters whether to ask Gravatar if a reader has a Gravatar, so Account
		 * settings can say where their photo comes from. Returning false skips the
		 * request, and the photo row shows as it does for a reader without one.
		 *
		 * @param bool $check   Whether to ask Gravatar.
		 * @param int  $user_id User ID.
		 */
		if ( ! \apply_filters( 'newspack_my_account_gravatar_check', true, $user_id ) ) {
			return null;
		}

		$url = self::get_gravatar_check_url( $user_id );
		if ( ! $url ) {
			return null;
		}

		$key    = md5( $url );
		$cached = \get_user_option( self::GRAVATAR_META_KEY, $user_id );
		if (
			is_array( $cached )
			&& isset( $cached['key'], $cached['status'], $cached['expires'] )
			&& is_string( $cached['status'] )
			&& isset( self::GRAVATAR_CACHE_TTL[ $cached['status'] ] )
			&& $key === $cached['key']
			&& (int) $cached['expires'] > time()
		) {
			$status = $cached['status'];
		} else {
			$status = self::request_gravatar_status( $url );
			\update_user_option(
				$user_id,
				self::GRAVATAR_META_KEY,
				[
					'key'     => $key,
					'status'  => $status,
					'expires' => time() + self::GRAVATAR_CACHE_TTL[ $status ],
				]
			);
		}

		if ( 'unknown' === $status ) {
			return null;
		}
		return 'found' === $status;
	}

	/**
	 * The URL that asks Gravatar for the user's own image and nothing else: the
	 * avatar URL `get_avatar()` would print, with a 404 in place of the default
	 * image. Empty when that avatar is not a Gravatar, or always the default one.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string
	 */
	private static function get_gravatar_check_url( int $user_id ): string {
		$avatar_url = \get_avatar_url( $user_id, [ 'size' => self::PREVIEW_SIZE ] );
		if ( ! $avatar_url ) {
			return '';
		}
		$parts = \wp_parse_url( $avatar_url );
		if (
			empty( $parts['host'] )
			|| empty( $parts['path'] )
			|| ! preg_match( '/(^|\.)gravatar\.com$/', strtolower( $parts['host'] ) )
			|| ! preg_match( '#^/avatar/([a-f0-9]{32}|[a-f0-9]{64})$#', strtolower( $parts['path'] ), $matches )
		) {
			return '';
		}
		$query = [];
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
		}
		if ( isset( $query['f'] ) && 'y' === $query['f'] ) {
			return '';
		}
		$args = [
			's' => self::PREVIEW_SIZE,
			'd' => '404',
		];
		if ( ! empty( $query['r'] ) && is_string( $query['r'] ) ) {
			$args['r'] = $query['r'];
		}
		return \add_query_arg( rawurlencode_deep( $args ), 'https://secure.gravatar.com/avatar/' . $matches[1] );
	}

	/**
	 * Ask Gravatar whether it has an image for the URL.
	 *
	 * @param string $url URL from get_gravatar_check_url().
	 *
	 * @return string 'found', 'missing' or 'unknown'.
	 */
	private static function request_gravatar_status( string $url ): string {
		$response = \wp_safe_remote_head(
			$url,
			[
				'timeout'     => self::GRAVATAR_TIMEOUT,
				'redirection' => 0,
			]
		);
		if ( \is_wp_error( $response ) ) {
			return 'unknown';
		}
		return match ( (int) \wp_remote_retrieve_response_code( $response ) ) {
			200     => 'found',
			404     => 'missing',
			default => 'unknown',
		};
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
	 * redirect back to Account settings with a notice, or reply with JSON when the
	 * form was sent with `fetch`. A form sent with `fetch` after the reader has
	 * signed out elsewhere gets the reload message as JSON, rather than the
	 * page's HTML, which the script could not read.
	 */
	public static function handle_request(): void {
		$result = self::process_request();
		if ( \wp_is_json_request() ) {
			$response = null === $result ? self::get_signed_out_json_response() : self::get_json_response( $result, \get_current_user_id() );
			if ( null !== $response ) {
				\wp_send_json( $response );
			}
		}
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
	 * The reply to a photo form sent with `fetch`, which stays on the page: the
	 * notice, whether the user now has a photo, whether the avatar shown in its
	 * place is their Gravatar, and their avatar URLs at the sizes Account
	 * settings and the account menu show, so both can update in place.
	 *
	 * @param array{type: string, message: string} $result  Result from process_request().
	 * @param int                                  $user_id User whose photo the form changed.
	 *
	 * @return array{success: bool, message: string, has_avatar: bool, has_gravatar: bool, avatar_urls: array<int, string>}
	 */
	public static function get_json_response( array $result, int $user_id ): array {
		$avatar_urls = [];
		foreach ( self::JSON_AVATAR_SIZES as $size ) {
			$url = $user_id ? \get_avatar_url( $user_id, [ 'size' => $size ] ) : false;
			if ( $url ) {
				$avatar_urls[ $size ] = $url;
			}
		}
		return [
			'success'      => 'success' === $result['type'],
			'message'      => $result['message'],
			'has_avatar'   => $user_id && self::has_avatar( $user_id ),
			'has_gravatar' => $user_id && 'success' === $result['type'] && true === self::has_gravatar( $user_id ),
			'avatar_urls'  => $avatar_urls,
		];
	}

	/**
	 * The reply to a photo form sent with `fetch` by a visitor who is no longer
	 * signed in.
	 *
	 * @return array{success: bool, message: string, has_avatar: bool, has_gravatar: bool, avatar_urls: array<int, string>}|null Null when the request is not this form, or the visitor is signed in.
	 */
	private static function get_signed_out_json_response(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; nothing changes.
		if ( \is_user_logged_in() || ! isset( $_POST['action'] ) || self::ACTION !== \sanitize_text_field( \wp_unslash( $_POST['action'] ) ) ) {
			return null;
		}
		return [
			'success'      => false,
			'message'      => self::get_error_message( 'expired' ),
			'has_avatar'   => false,
			'has_gravatar' => false,
			'avatar_urls'  => [],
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

		$processed = self::create_file( $file_path, $image['mime'] );
		if ( \is_wp_error( $processed ) ) {
			return $processed;
		}
		$attachment_id = self::insert_attachment( $user_id, $processed );
		if ( \is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		$previous_id = self::get_attachment_id( $user_id );
		\update_user_option( $user_id, self::META_KEY, $attachment_id );
		if ( $previous_id && $previous_id !== $attachment_id ) {
			\wp_delete_attachment( $previous_id, true );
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
	 * Remove the user's photo, deleting every reader photo attachment they authored,
	 * including any a failed replace left behind. The current photo is deleted by
	 * ID, since `pre_get_posts` and `parse_query` filters, such as a translation
	 * plugin's language query, still run with `suppress_filters` and can hide it
	 * from the search for the rest.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return int Number of attachments deleted.
	 */
	public static function remove_avatar( int $user_id ): int {
		$current_id = $user_id ? self::get_attachment_id( $user_id ) : 0;
		\delete_user_option( $user_id, self::META_KEY );
		if ( ! $user_id ) {
			return 0;
		}
		$deleted = 0;
		if ( $current_id && \wp_delete_attachment( $current_id, true ) ) {
			++$deleted;
		}
		$attachment_ids = \get_posts(
			[
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'author'           => $user_id,
				'meta_key'         => self::ATTACHMENT_FLAG, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'fields'           => 'ids',
				'posts_per_page'   => 100,
				'no_found_rows'    => true,
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Stops posts_* clause filters, such as a translation plugin's, hiding the reader's photos.
			]
		);
		foreach ( array_map( 'intval', $attachment_ids ) as $attachment_id ) {
			if ( ! self::is_reader_photo_of( $attachment_id, $user_id ) ) {
				continue;
			}
			if ( \wp_delete_attachment( $attachment_id, true ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Whether an attachment is a reader photo authored by the user. Checked
	 * before serving or deleting one, since the user option can point anywhere
	 * and a `pre_get_posts` filter can widen the search for a reader's photos.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $user_id       User ID.
	 *
	 * @return bool
	 */
	private static function is_reader_photo_of( int $attachment_id, int $user_id ): bool {
		return 'attachment' === \get_post_type( $attachment_id )
			&& (int) \get_post_field( 'post_author', $attachment_id ) === $user_id
			&& (bool) \get_post_meta( $attachment_id, self::ATTACHMENT_FLAG, true );
	}

	/**
	 * Delete a user's photos on the current site whenever the user leaves it:
	 * when their account is deleted, when they are removed from the site, when
	 * a network user is deleted, and when the site itself is deleted. Runs on
	 * `delete_user`, before content is reassigned to another user, which would
	 * otherwise make that user the photos' author and leave the files public,
	 * and on `remove_user_from_blog`, which fires with the site switched in
	 * for the other cases. Sites that have never stored a reader photo are
	 * skipped, since deleting a site removes every member in turn.
	 *
	 * @param int $user_id User ID.
	 */
	public static function delete_user_avatar( $user_id ): void {
		if ( ! self::has_reader_avatars() ) {
			return;
		}
		self::remove_avatar( (int) $user_id );
	}

	/**
	 * Serve the uploaded photo through `get_avatar()` while uploads are on and no
	 * earlier filter, such as Simple Local Avatars for a staff member, has
	 * supplied one. The default avatar Simple Local Avatars sets in its local-only
	 * mode does not count. Guest author lookups are skipped, since a guest
	 * author's ID can match a reader's. With uploads off, or when this steps
	 * aside for any other reason, `get_avatar()` shows what it would without a
	 * reader photo, such as the reader's Gravatar when they have one.
	 *
	 * @param array $args        Avatar data arguments.
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post or WP_Comment.
	 *
	 * @return array
	 */
	public static function filter_avatar_data( $args, $id_or_email ) {
		if ( ! is_array( $args ) || ! empty( $args['force_default'] ) || ! self::has_reader_avatars() || ! self::is_enabled() ) {
			return $args;
		}
		if ( isset( $args['url'] ) ) {
			$simple_local_avatars = self::get_local_only_simple_local_avatars();
			if ( ! $simple_local_avatars || ! self::is_simple_local_avatars_default( $simple_local_avatars, $args ) ) {
				return $args;
			}
		}
		if ( isset( $args['user_type'] ) && 'guest-user' === $args['user_type'] ) {
			return $args;
		}
		$user_id = self::get_user_id( $id_or_email );
		if ( ! $user_id ) {
			return $args;
		}
		$attachment_id = self::get_attachment_id( $user_id );
		if ( ! $attachment_id ) {
			return $args;
		}
		$size = isset( $args['size'] ) ? (int) $args['size'] : 96;
		$url  = $size <= self::SMALL_SIZE ? \wp_get_attachment_image_url( $attachment_id, self::IMAGE_SIZE ) : \wp_get_attachment_url( $attachment_id );
		if ( ! $url ) {
			return $args;
		}

		$args['url']          = $url;
		$args['found_avatar'] = true;
		return $args;
	}

	/**
	 * Print the photo controls for Account settings: the current avatar, a file
	 * field, and Upload or Change and Remove buttons. A plain form post, so it
	 * works without JavaScript; with it, the form is sent with `fetch` and the
	 * page stays put. Remove is printed hidden when there is no photo, so it can
	 * be shown once one is uploaded. When the avatar shown is the reader's
	 * Gravatar, a note says so and a link opens Gravatar to change it there; both
	 * are printed hidden otherwise, so they can show again once a photo is removed.
	 *
	 * @param \WP_User $user The signed-in user.
	 */
	public static function render_settings( $user ): void {
		if ( ! $user instanceof \WP_User || ! self::can_change( (int) $user->ID ) ) {
			return;
		}
		$has_avatar = self::has_avatar( (int) $user->ID );
		if ( $has_avatar ) {
			self::mark_has_reader_avatars();
		}
		if ( ! self::is_enabled() ) {
			return;
		}
		$hint_id      = self::FILE_FIELD . '_hint';
		$hint         = sprintf(
			/* translators: %s: largest accepted file size, such as "5 MB". */
			\__( 'Up to %s.', 'newspack-plugin' ),
			self::get_max_file_size_label()
		);
		$gravatar_id  = self::FILE_FIELD . '_gravatar';
		$has_gravatar = ! $has_avatar && true === self::has_gravatar( (int) $user->ID );
		$describedby  = $has_gravatar ? $gravatar_id . ' ' . $hint_id : $hint_id;
		?>
		<form
			class="newspack-my-account__avatar-form newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--align-start newspack-ui__stack--gap-4"
			method="post"
			action=""
			enctype="multipart/form-data"
			data-label-upload="<?php \esc_attr_e( 'Upload photo', 'newspack-plugin' ); ?>"
			data-label-change="<?php \esc_attr_e( 'Change photo', 'newspack-plugin' ); ?>"
			data-error-upload="<?php \esc_attr_e( 'We couldn\'t upload your photo. Try again.', 'newspack-plugin' ); ?>"
			data-error-remove="<?php \esc_attr_e( 'We couldn\'t remove your photo. Try again.', 'newspack-plugin' ); ?>"
			data-error-too-large="<?php echo \esc_attr( self::get_error_message( 'too_large' ) ); ?>"
		>
			<?php
			echo \get_avatar( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_avatar() escapes its markup.
				$user->ID,
				self::PREVIEW_SIZE,
				'',
				'',
				[
					'class'      => 'newspack-my-account__avatar-preview',
					'extra_attr' => 'aria-hidden="true"',
				]
			);
			?>
			<div class="newspack-my-account__avatar-control newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-2">
				<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-half">
					<label for="<?php echo \esc_attr( self::FILE_FIELD ); ?>"><?php \esc_html_e( 'Profile photo', 'newspack-plugin' ); ?></label>
					<span class="screen-reader-text newspack-my-account__avatar-gravatar<?php echo $has_gravatar ? '' : ' hidden'; ?>" id="<?php echo \esc_attr( $gravatar_id ); ?>"<?php echo $has_gravatar ? '' : ' hidden'; ?>>
						<?php
						echo \esc_html(
							sprintf(
								/* translators: %s: Gravatar, a brand name. */
								\__( 'Your photo comes from %s. Uploading one here changes it on this site only.', 'newspack-plugin' ),
								'Gravatar'
							)
						);
						?>
					</span>
					<span class="newspack-ui__helper-text" id="<?php echo \esc_attr( $hint_id ); ?>"><?php echo \esc_html( $hint ); ?></span>
				</div>
				<input type="hidden" name="MAX_FILE_SIZE" value="<?php echo \esc_attr( (string) self::get_max_file_size() ); ?>" />
				<input
					type="file"
					class="newspack-my-account__avatar-input"
					name="<?php echo \esc_attr( self::FILE_FIELD ); ?>"
					id="<?php echo \esc_attr( self::FILE_FIELD ); ?>"
					accept="<?php echo \esc_attr( implode( ',', self::get_mime_types() ) ); ?>"
					aria-describedby="<?php echo \esc_attr( $describedby ); ?>"
				/>
				<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--align-center newspack-ui__stack--gap-1">
					<?php \wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
					<input type="hidden" name="action" value="<?php echo \esc_attr( self::ACTION ); ?>" />
					<button type="submit" name="<?php echo \esc_attr( self::SUBMIT_FIELD ); ?>" value="upload" class="newspack-ui__button newspack-ui__button--outline newspack-ui__button--small">
						<?php echo \esc_html( $has_avatar ? \__( 'Change photo', 'newspack-plugin' ) : \__( 'Upload photo', 'newspack-plugin' ) ); ?>
					</button>
					<span class="newspack-my-account__avatar-secondary">
						<button type="submit" name="<?php echo \esc_attr( self::SUBMIT_FIELD ); ?>" value="remove" class="newspack-ui__button newspack-ui__button--ghost newspack-ui__button--small<?php echo $has_avatar ? '' : ' hidden'; ?>"<?php echo $has_avatar ? '' : ' hidden'; ?>>
							<?php \esc_html_e( 'Remove photo', 'newspack-plugin' ); ?>
						</button>
						<a href="<?php echo \esc_url( self::GRAVATAR_MANAGE_URL ); ?>" class="newspack-ui__link newspack-my-account__avatar-gravatar newspack-my-account__avatar-gravatar-link<?php echo $has_gravatar ? '' : ' hidden'; ?>" target="_blank" rel="noopener"<?php echo $has_gravatar ? '' : ' hidden'; ?>>
							<?php
							$link_label = sprintf(
								/* translators: %s: Gravatar, a brand name. */
								\__( 'Change on %s', 'newspack-plugin' ),
								'Gravatar'
							);
							$link_words = preg_split( '/\s+/u', trim( $link_label ) );
							$link_last  = (string) array_pop( $link_words );
							echo \esc_html( $link_words ? implode( ' ', $link_words ) . ' ' : '' ) . '<span class="newspack-my-account__avatar-gravatar-link-end">' . \esc_html( $link_last );
							Newspack_UI_Icons::print_svg( \is_rtl() ? 'arrowUpLeft' : 'arrowUpRight' );
							echo '</span>';
							?>
							<span class="screen-reader-text"><?php \esc_html_e( '(opens in a new tab)', 'newspack-plugin' ); ?></span>
						</a>
					</span>
				</div>
			</div>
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
	 * Crop the image to a centered square, scale it down, and save it to a
	 * temporary file without the source's metadata, as WebP or else JPEG at a
	 * fixed quality, so stored photos stay small whatever was uploaded.
	 *
	 * @param string $file_path Source image.
	 * @param string $mime_type Source MIME type.
	 *
	 * @return array{path: string, extension: string}|\WP_Error
	 */
	private static function create_file( string $file_path, string $mime_type ) {
		\add_filter( 'wp_image_editors', [ __CLASS__, 'image_editors' ], PHP_INT_MAX );
		$editor = \wp_get_image_editor( $file_path, [ 'mime_type' => $mime_type ] );
		\remove_filter( 'wp_image_editors', [ __CLASS__, 'image_editors' ], PHP_INT_MAX );
		if ( \is_wp_error( $editor ) ) {
			return new \WP_Error( 'invalid_image' );
		}
		$editor->maybe_exif_rotate();
		$editor->set_quality( self::OUTPUT_QUALITY );
		$output_mime_type = $editor::supports_mime_type( 'image/webp' ) ? 'image/webp' : 'image/jpeg';
		$extension        = (string) array_search( $output_mime_type, self::OUTPUT_FORMATS, true );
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

		$path  = \trailingslashit( \get_temp_dir() ) . \wp_unique_filename( \get_temp_dir(), 'newspack-avatar-' . strtolower( \wp_generate_password( 12, false ) ) . '.' . $extension );
		$saved = $editor->save( $path, $output_mime_type );
		if ( \is_wp_error( $saved ) || empty( $saved['path'] ) ) {
			return new \WP_Error( 'invalid_image' );
		}
		return [
			'path'      => $saved['path'],
			'extension' => $extension,
		];
	}

	/**
	 * Add a processed photo to the media library as the reader's attachment, with
	 * only the reader avatar size generated for it. The attachment is private, so
	 * its ID never leads to the reader through the REST API, oEmbed or an
	 * attachment page; the file itself stays public, as avatars must.
	 *
	 * @param int   $user_id   Reader's user ID, the attachment's author.
	 * @param array $processed The file from create_file().
	 *
	 * @return int|\WP_Error Attachment ID.
	 */
	private static function insert_attachment( int $user_id, array $processed ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$file = [
			'name'     => 'reader-avatar-' . strtolower( \wp_generate_password( 12, false ) ) . '.' . $processed['extension'],
			'tmp_name' => $processed['path'],
		];

		self::$processing = true;
		\add_filter( 'wp_image_editors', [ __CLASS__, 'image_editors' ], PHP_INT_MAX );
		\add_filter( 'wp_editor_set_quality', [ __CLASS__, 'output_quality' ], PHP_INT_MAX );
		$attachment_id = \media_handle_sideload(
			$file,
			0,
			null,
			[
				'post_author' => $user_id,
				'post_title'  => \__( 'Reader profile photo', 'newspack-plugin' ),
				'post_status' => 'private',
				'meta_input'  => [ self::ATTACHMENT_FLAG => 1 ],
			]
		);
		\remove_filter( 'wp_editor_set_quality', [ __CLASS__, 'output_quality' ], PHP_INT_MAX );
		\remove_filter( 'wp_image_editors', [ __CLASS__, 'image_editors' ], PHP_INT_MAX );
		self::$processing = false;

		if ( file_exists( $processed['path'] ) ) {
			\wp_delete_file( $processed['path'] );
		}
		if ( \is_wp_error( $attachment_id ) ) {
			return new \WP_Error( 'upload_failed' );
		}
		self::mark_has_reader_avatars();
		return (int) $attachment_id;
	}

	/**
	 * Quality the reader avatar size is saved at.
	 *
	 * @return int
	 */
	public static function output_quality(): int {
		return self::OUTPUT_QUALITY;
	}

	/**
	 * Generate only the reader avatar size for reader photos, and never generate it
	 * for anything else.
	 *
	 * @param array $sizes         Image sizes to generate.
	 * @param array $metadata      Attachment metadata.
	 * @param int   $attachment_id Attachment ID.
	 *
	 * @return array
	 */
	public static function filter_image_sizes( $sizes, $metadata = [], $attachment_id = 0 ) {
		if ( self::$processing || ( $attachment_id && \get_post_meta( (int) $attachment_id, self::ATTACHMENT_FLAG, true ) ) ) {
			return [
				self::IMAGE_SIZE => [
					'width'  => self::SMALL_SIZE,
					'height' => self::SMALL_SIZE,
					'crop'   => true,
				],
			];
		}
		if ( is_array( $sizes ) ) {
			unset( $sizes[ self::IMAGE_SIZE ] );
		}
		return $sizes;
	}

	/**
	 * When a reader photo is deleted elsewhere, such as from the media library,
	 * stop pointing the reader's avatar at it.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public static function handle_deleted_attachment( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! \get_post_meta( $post_id, self::ATTACHMENT_FLAG, true ) ) {
			return;
		}
		$user_id = (int) \get_post_field( 'post_author', $post_id );
		if ( ! $user_id ) {
			return;
		}
		if ( (int) \get_user_option( self::META_KEY, $user_id ) === $post_id ) {
			\delete_user_option( $user_id, self::META_KEY );
		}
	}

	/**
	 * The meta query that keeps reader photos out of a media listing, or lists only them.
	 *
	 * @param bool $only_reader_photos Whether to list only reader photos.
	 *
	 * @return array
	 */
	private static function get_library_meta_query( bool $only_reader_photos ): array {
		return [
			'key'     => self::ATTACHMENT_FLAG,
			'compare' => $only_reader_photos ? 'EXISTS' : 'NOT EXISTS',
		];
	}

	/**
	 * Add a meta query clause to query arguments, keeping any already there.
	 *
	 * @param array $args   Query arguments.
	 * @param array $clause Meta query clause.
	 *
	 * @return array
	 */
	private static function add_meta_query( array $args, array $clause ): array {
		$existing           = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : [];
		$meta_query         = [ $clause ];
		if ( ! empty( $existing ) ) {
			$meta_query = [
				'relation' => 'AND',
				$existing,
				$clause,
			];
		}
		$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		return $args;
	}

	/**
	 * Keep reader photos out of the media modal and the Media Library grid,
	 * unless the grid's Reader photos filter is chosen.
	 *
	 * @param array $query Query arguments.
	 *
	 * @return array
	 */
	public static function filter_media_modal_query( $query ) {
		if ( ! is_array( $query ) ) {
			return $query;
		}
		$only_reader_photos = isset( $query['post_mime_type'] ) && in_array( self::LIBRARY_FILTER, (array) $query['post_mime_type'], true );
		if ( $only_reader_photos ) {
			unset( $query['post_mime_type'] );
		}
		return self::add_meta_query( $query, self::get_library_meta_query( $only_reader_photos ) );
	}

	/**
	 * Keep reader photos out of the Media Library list, unless its Reader photos
	 * filter is chosen.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function filter_media_list_query( $query ): void {
		global $pagenow;
		if ( ! \is_admin() || ! $query->is_main_query() || 'upload.php' !== $pagenow ) {
			return;
		}
		$only_reader_photos = self::is_reader_photos_list_requested();
		$query->set( 'meta_query', self::add_meta_query( [ 'meta_query' => $query->get( 'meta_query' ) ], self::get_library_meta_query( $only_reader_photos ) )['meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	}

	/**
	 * Keep reader photos out of the REST API's media listing.
	 *
	 * @param array $args Query arguments.
	 *
	 * @return array
	 */
	public static function filter_rest_media_query( $args ) {
		return is_array( $args ) ? self::add_meta_query( $args, self::get_library_meta_query( false ) ) : $args;
	}

	/**
	 * Offer Reader photos in the Media Library's type filter, for moderation.
	 *
	 * @param array $post_mime_types Media types the library can filter by.
	 *
	 * @return array
	 */
	public static function add_library_filter( $post_mime_types ) {
		global $pagenow;
		if ( ! \is_admin() || 'upload.php' !== $pagenow || ! is_array( $post_mime_types ) ) {
			return $post_mime_types;
		}
		$post_mime_types[ self::LIBRARY_FILTER ] = [
			\__( 'Reader photos', 'newspack-plugin' ),
			\__( 'Manage Reader Photos', 'newspack-plugin' ),
			/* translators: %s: number of reader photos. */
			\_n_noop( 'Reader photo <span class="count">(%s)</span>', 'Reader photos <span class="count">(%s)</span>', 'newspack-plugin' ),
		];
		return $post_mime_types;
	}

	/**
	 * Add a Reader photos filter to the Media Library list. The list's own type
	 * filter only offers types it finds by MIME type, which reader photos are not.
	 *
	 * @param string $post_type Post type of the list.
	 */
	public static function render_library_list_filter( $post_type ): void {
		if ( 'attachment' !== $post_type ) {
			return;
		}
		$selected = self::is_reader_photos_list_requested();
		?>
		<label for="newspack-reader-photos-filter" class="screen-reader-text"><?php \esc_html_e( 'Filter by reader photos', 'newspack-plugin' ); ?></label>
		<select name="<?php echo \esc_attr( self::LIST_FILTER_PARAM ); ?>" id="newspack-reader-photos-filter">
			<option value=""><?php \esc_html_e( 'Hide reader photos', 'newspack-plugin' ); ?></option>
			<option value="1" <?php \selected( $selected ); ?>><?php \esc_html_e( 'Reader photos only', 'newspack-plugin' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Whether the Media Library list was asked for reader photos.
	 *
	 * @return bool
	 */
	private static function is_reader_photos_list_requested(): bool {
		return ! empty( $_GET[ self::LIST_FILTER_PARAM ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only listing filter.
	}

	/**
	 * The attachment ID of the user's photo, when it is still a reader photo of theirs.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return int Attachment ID, or 0.
	 */
	public static function get_attachment_id( int $user_id ): int {
		$attachment_id = (int) \get_user_option( self::META_KEY, $user_id );
		if ( ! $attachment_id || ! self::is_reader_photo_of( $attachment_id, $user_id ) ) {
			return 0;
		}
		return $attachment_id;
	}

	/**
	 * The Simple Local Avatars instance when that plugin is active with its
	 * "Local Avatars Only" option on.
	 *
	 * @return object|null
	 */
	private static function get_local_only_simple_local_avatars(): ?object {
		global $simple_local_avatars;
		if (
			! is_object( $simple_local_avatars )
			|| ! is_a( $simple_local_avatars, 'Simple_Local_Avatars' )
			|| ! method_exists( $simple_local_avatars, 'get_default_avatar_url' )
			|| ! isset( $simple_local_avatars->options )
			|| empty( $simple_local_avatars->options['only'] )
		) {
			return null;
		}
		return $simple_local_avatars;
	}

	/**
	 * Whether the avatar URL is the default Simple Local Avatars sets for a user
	 * without an avatar it can serve, rather than their own avatar or one another
	 * filter supplied. A user whose own avatar it skips, such as one rated above
	 * the site's avatar rating, gets the default too, so their reader photo shows.
	 *
	 * @param object $simple_local_avatars Simple Local Avatars instance.
	 * @param array  $args                 Avatar data arguments.
	 *
	 * @return bool
	 */
	private static function is_simple_local_avatars_default( $simple_local_avatars, array $args ): bool {
		$size = isset( $args['size'] ) ? (int) $args['size'] : 96;
		return $args['url'] === $simple_local_avatars->get_default_avatar_url( $size );
	}

	/**
	 * Register the personal data exporter for reader photos.
	 *
	 * @param array $exporters Exporters.
	 *
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['newspack-reader-avatar'] = [
			'exporter_friendly_name' => \__( 'Reader Profile Photo', 'newspack-plugin' ),
			'callback'               => [ __CLASS__, 'export_personal_data' ],
		];
		return $exporters;
	}

	/**
	 * Register the personal data eraser for reader photos.
	 *
	 * @param array $erasers Erasers.
	 *
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['newspack-reader-avatar'] = [
			'eraser_friendly_name' => \__( 'Reader Profile Photo', 'newspack-plugin' ),
			'callback'             => [ __CLASS__, 'erase_personal_data' ],
		];
		return $erasers;
	}

	/**
	 * Export the URL of the reader's photo.
	 *
	 * @param string $email_address Email address of the reader.
	 *
	 * @return array
	 */
	public static function export_personal_data( $email_address ): array {
		$user          = \get_user_by( 'email', (string) $email_address );
		$attachment_id = $user ? self::get_attachment_id( (int) $user->ID ) : 0;
		$data          = [];
		if ( $attachment_id ) {
			$data[] = [
				'group_id'    => 'newspack-reader-avatar',
				'group_label' => \__( 'Profile Photo', 'newspack-plugin' ),
				'item_id'     => 'newspack-reader-avatar-' . $attachment_id,
				'data'        => [
					[
						'name'  => \__( 'Photo URL', 'newspack-plugin' ),
						'value' => (string) \wp_get_attachment_url( $attachment_id ),
					],
				],
			];
		}
		return [
			'data' => $data,
			'done' => true,
		];
	}

	/**
	 * Delete the reader's photo.
	 *
	 * @param string $email_address Email address of the reader.
	 *
	 * @return array
	 */
	public static function erase_personal_data( $email_address ): array {
		$user    = \get_user_by( 'email', (string) $email_address );
		$removed = $user ? self::remove_avatar( (int) $user->ID ) : 0;
		$cleared = $user && \delete_user_option( (int) $user->ID, self::GRAVATAR_META_KEY );
		return [
			'items_removed'  => $removed > 0 || $cleared,
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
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
