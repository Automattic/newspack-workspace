<?php
/**
 * Create a reader from the Customer field of the subscription screen.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lets staff create a reader account while adding or editing a subscription in wp-admin.
 *
 * The Customer field of the subscription screen only finds accounts that exist. Staff
 * who grant access to a reader with no account would otherwise create the user under
 * Users first, which the roles that manage subscriptions often can't do.
 *
 * The capability asked for is the one that opens the subscription screen and searches
 * its Customer field, not `create_users`. What it creates is narrower than a WordPress
 * user: always a reader, with the role any reader gets on registration.
 */
class Subscription_Reader_Creation {
	/**
	 * Capability required to create a reader: the one WooCommerce Subscriptions asks
	 * for to edit a subscription, and WooCommerce to search customers.
	 */
	const CAPABILITY = 'edit_shop_orders';

	/**
	 * REST route, under the Newspack API namespace.
	 */
	const ROUTE = '/subscriptions/readers';

	/**
	 * Registration method recorded on the readers created here.
	 */
	const REGISTRATION_METHOD = 'admin-subscription';

	/**
	 * Handle of the script and style of the subscription screen.
	 */
	const SCRIPT_HANDLE = 'newspack-subscription-reader-creation';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'rest_api_init', [ __CLASS__, 'register_rest_route' ] );
		\add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
	}

	/**
	 * Whether the current user can create a reader. Without Audience Management there
	 * is no reader account to create, and without WooCommerce Subscriptions no screen
	 * to create one from, so nobody can.
	 */
	public static function api_permissions_check(): bool {
		return class_exists( 'WC_Subscriptions' ) && Reader_Activation::is_enabled() && \current_user_can( self::CAPABILITY );
	}

	/**
	 * Register the REST route.
	 */
	public static function register_rest_route(): void {
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			self::ROUTE,
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'api_create_reader' ],
				'permission_callback' => [ __CLASS__, 'api_permissions_check' ],
				'args'                => [
					// Not sanitized: that would turn a malformed address into a different, valid one.
					'email'      => [
						'required' => true,
						'type'     => 'string',
					],
					'first_name' => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'last_name'  => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Create a reader and return it as an option of the Customer field.
	 *
	 * @param \WP_REST_Request $request Request with `email` and optional `first_name` and `last_name`.
	 */
	public static function api_create_reader( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$email      = trim( (string) $request->get_param( 'email' ) );
		$first_name = trim( (string) $request->get_param( 'first_name' ) );
		$last_name  = trim( (string) $request->get_param( 'last_name' ) );

		if ( ! \is_email( $email ) ) {
			return new \WP_Error(
				'newspack_subscription_reader_invalid_email',
				__( 'Please enter a valid email address.', 'newspack-plugin' ),
				[ 'status' => 400 ]
			);
		}
		// Checked here because registering an address that has an account reports nothing.
		if ( \email_exists( $email ) ) {
			return new \WP_Error(
				'newspack_subscription_reader_exists',
				__( 'An account with this email address already exists. Search for it in the Customer field.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}

		// The registration splits a display name at its first space, which breaks a first name of two words.
		$set_name = function ( $user_data ) use ( $first_name, $last_name ) {
			$user_data['first_name'] = $first_name;
			$user_data['last_name']  = $last_name;
			return $user_data;
		};
		\add_filter( 'newspack_register_reader_user_data', $set_name );
		// An account that appears after the check above must not be emailed a sign-in link its owner didn't ask for.
		\add_filter( 'newspack_reader_activation_send_magic_link_on_reregistration', '__return_false', PHP_INT_MAX );
		try {
			$user_id = Reader_Activation::register_reader(
				$email,
				trim( "$first_name $last_name" ),
				false,
				[ 'registration_method' => self::REGISTRATION_METHOD ]
			);
		} finally {
			\remove_filter( 'newspack_register_reader_user_data', $set_name );
			\remove_filter( 'newspack_reader_activation_send_magic_link_on_reregistration', '__return_false', PHP_INT_MAX );
		}

		if ( \is_wp_error( $user_id ) ) {
			$user_id->add_data( [ 'status' => 400 ] );
			return $user_id;
		}
		$reader = $user_id ? \get_user_by( 'id', $user_id ) : false;
		if ( ! $reader ) {
			return new \WP_Error(
				'newspack_subscription_reader_not_created',
				__( 'The reader could not be created. Please try again.', 'newspack-plugin' ),
				[ 'status' => 500 ]
			);
		}

		return \rest_ensure_response(
			[
				'id'         => $reader->ID,
				'text'       => self::get_customer_label( $reader ),
				'email_sent' => self::send_account_email( $reader ),
			]
		);
	}

	/**
	 * Tell a new reader that their account exists, with the Verification email. Its
	 * link verifies the address and signs them in.
	 *
	 * The link works in the reader's browser because a link requested by somebody
	 * other than its recipient is never tied to the requester's browser. A send that
	 * fails doesn't fail the request, since the account exists either way and the
	 * reader can still sign in.
	 *
	 * @param \WP_User $reader The new reader.
	 */
	private static function send_account_email( \WP_User $reader ): bool {
		try {
			return true === Reader_Activation::send_verification_email( $reader );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Label of a reader in the Customer field, in the format WooCommerce gives its
	 * search results. The field renders labels as HTML, so this one is escaped.
	 *
	 * @param \WP_User $reader The reader.
	 */
	private static function get_customer_label( \WP_User $reader ): string {
		$name = trim( $reader->first_name . ' ' . $reader->last_name );
		return \esc_html(
			sprintf(
				/* translators: 1: reader name, 2: user ID, 3: email address. */
				__( '%1$s (#%2$d – %3$s)', 'newspack-plugin' ),
				'' !== $name ? $name : $reader->display_name,
				$reader->ID,
				$reader->user_email
			)
		);
	}

	/**
	 * Enqueue the script that adds the option to the subscription screen.
	 */
	public static function enqueue_scripts(): void {
		if ( ! function_exists( 'wcs_get_page_screen_id' ) || ! self::api_permissions_check() ) {
			return;
		}
		$screen = \get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, [ 'shop_subscription', \wcs_get_page_screen_id( 'shop_subscription' ) ], true ) ) {
			return;
		}
		\wp_enqueue_script(
			self::SCRIPT_HANDLE,
			Newspack::plugin_url() . '/dist/subscription-reader-creation.js',
			[ 'wp-a11y', 'wp-api-fetch' ],
			Newspack::asset_version( 'subscription-reader-creation' ),
			true
		);
		\wp_enqueue_style(
			self::SCRIPT_HANDLE,
			Newspack::plugin_url() . '/dist/subscription-reader-creation.css',
			[],
			Newspack::asset_version( 'subscription-reader-creation' )
		);
		\wp_localize_script(
			self::SCRIPT_HANDLE,
			'newspackSubscriptionReaderCreation',
			[
				'path'   => '/' . NEWSPACK_API_NAMESPACE . self::ROUTE,
				'labels' => [
					'open'          => __( 'Create a new reader', 'newspack-plugin' ),
					'email'         => __( 'Email address', 'newspack-plugin' ),
					'first_name'    => __( 'First name (optional)', 'newspack-plugin' ),
					'last_name'     => __( 'Last name (optional)', 'newspack-plugin' ),
					'submit'        => __( 'Create reader', 'newspack-plugin' ),
					'cancel'        => __( 'Cancel', 'newspack-plugin' ),
					'help'          => __( 'Creates a reader account straight away, even if you don\'t save the subscription, and selects it as the customer. Check the address: the reader gets an email with a link to sign in. The link expires soon; after that, they can sign in with this email address.', 'newspack-plugin' ),
					'invalid_email' => __( 'Please enter a valid email address.', 'newspack-plugin' ),
					'creating'      => __( 'Creating reader…', 'newspack-plugin' ),
					'created'       => __( 'Reader created and selected as the customer. A sign-in email is on its way to them.', 'newspack-plugin' ),
					'created_quiet' => __( 'Reader created and selected as the customer, but the sign-in email could not be sent. Tell the reader they can sign in with this email address.', 'newspack-plugin' ),
					'error'         => __( 'The reader could not be created. Please try again.', 'newspack-plugin' ),
				],
			]
		);
	}
}
