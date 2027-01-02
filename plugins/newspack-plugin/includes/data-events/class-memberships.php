<?php
/**
 * Newspack Data Events Content Gate and Memberships helper.
 *
 * @package Newspack
 */

namespace Newspack\Data_Events;

use Newspack\Content_Gate;
use Newspack\Reader_Activation;
use Newspack\Data_Events;
use Newspack\Gift_Subscriptions;
use WP_Error;

/**
 * Data Events Memberships Class
 */
final class Memberships {

	const METADATA_NAME = 'gate_post_id';

	/**
	 * The name of the action for form submissions
	 */
	const FORM_SUBMISSION = 'form_submission_received';

	/**
	 * The name of the action for form submissions
	 */
	const FORM_SUBMISSION_SUCCESS = 'form_submission_success';

	/**
	 * The name of the action for form submissions
	 */
	const FORM_SUBMISSION_FAILURE = 'form_submission_failure';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_listeners' ] );
		add_filter( 'newspack_blocks_modal_checkout_cart_item_data', [ __CLASS__, 'checkout_cart_item_data' ], 10, 2 );
		// Donations add to cart through Donations::process_donation_request(), which applies
		// its OWN cart-item-data filter and never the modal-checkout one above. Without this
		// line a gate CTA pointing at the donation page carries `gate_post_id` all the way
		// into `INPUT_GET` and then drops it — verified live, NPPD-1887. The line-item writer
		// below is hooked globally, so this is the only missing link.
		add_filter( 'newspack_donations_cart_item_data', [ __CLASS__, 'checkout_cart_item_data' ] );
		add_action( 'woocommerce_checkout_create_order_line_item', [ __CLASS__, 'checkout_create_order_line_item' ], 10, 4 );
		add_filter( 'newspack_register_reader_metadata', [ __CLASS__, 'register_reader_metadata' ] );
		add_filter( 'newspack_auth_form_metadata', [ __CLASS__, 'register_reader_metadata' ] );
		add_filter( 'newspack_otp_login_metadata', [ __CLASS__, 'register_reader_metadata' ] );
		add_filter( 'newspack_register_reader_form_metadata', [ __CLASS__, 'register_reader_metadata' ] );
		add_filter( 'newspack_newsletters_subscription_form_metadata', [ __CLASS__, 'register_reader_metadata' ] );
	}

	/**
	 * Is this a real gate post?
	 *
	 * The id arrives from a client-supplied form field. It always has (the gate injects
	 * a hidden input into its own forms), but since NPPD-1887 it can also be REPLAYED
	 * from sessionStorage onto a landing-page checkout form, which widens the surface
	 * enough to be worth checking before writing it into order meta. Insights reads
	 * `_gate_post_id` as a gate identity; an arbitrary integer would silently corrupt
	 * the per-gate breakdown.
	 *
	 * Both gate CPTs are accepted: Content_Gate::get_gate_post_id() resolves to a
	 * `np_memberships_gate` when WC Memberships is active and a `np_content_gate`
	 * otherwise, and the client can't tell us which.
	 *
	 * Returns the CAST id, not a bool, so callers persist the integer rather than the
	 * raw candidate. `(int) '1139 OR 1=1'` is 1139 — validating the cast while writing
	 * the original would let a malformed string land in `_gate_post_id`, and Insights
	 * GROUPs by that value.
	 *
	 * @param mixed $gate_post_id Candidate post ID.
	 * @return int|false The validated gate post ID, or false.
	 */
	private static function get_valid_gate_post_id( $gate_post_id ) {
		$gate_post_id = (int) $gate_post_id;
		if ( 0 >= $gate_post_id ) {
			return false;
		}
		$valid_types = [ Content_Gate::GATE_CPT ];
		if ( class_exists( '\Newspack\Memberships' ) ) {
			$valid_types[] = \Newspack\Memberships::GATE_CPT;
		}
		return in_array( get_post_type( $gate_post_id ), $valid_types, true ) ? $gate_post_id : false;
	}

	/**
	 * The page a registration came from. Producers disagree on the key: the
	 * Reader Registration block and the auth modal set `referer`, the Newsletter
	 * Subscription Form block sets `current_page_url` (its form carries the gate
	 * id since it was added to the content gate's stamped forms).
	 *
	 * @param array $metadata Registration metadata.
	 * @return string URL, or '' when neither key is present.
	 */
	private static function referer( array $metadata ): string {
		return (string) ( $metadata['referer'] ?? $metadata['current_page_url'] ?? '' );
	}

	/**
	 * Add content gate metadata to the cart item.
	 *
	 * @param array $cart_item_data The cart item data.
	 *
	 * @return array
	 */
	public static function checkout_cart_item_data( $cart_item_data ) {
		$gate_post_id = filter_input( INPUT_GET, self::METADATA_NAME, FILTER_SANITIZE_NUMBER_INT );
		if ( ! empty( $gate_post_id ) ) {
			$cart_item_data[ self::METADATA_NAME ] = $gate_post_id;
		}
		return $cart_item_data;
	}

	/**
	 * Add content gate metadata from the cart item to the order.
	 *
	 * @param \WC_Order_Item_Product $item The cart item.
	 * @param string                 $cart_item_key The cart item key.
	 * @param array                  $values The cart item values.
	 * @param \WC_Order              $order The order.
	 * @return void
	 */
	public static function checkout_create_order_line_item( $item, $cart_item_key, $values, $order ) {
		if ( empty( $values[ self::METADATA_NAME ] ) ) {
			return;
		}
		$gate_post_id = self::get_valid_gate_post_id( $values[ self::METADATA_NAME ] );
		if ( false !== $gate_post_id ) {
			$order->add_meta_data( '_gate_post_id', $gate_post_id );
		}
	}

	/**
	 * Add content gate metadata on reader registration.
	 *
	 * @param array $metadata The metadata.
	 *
	 * @return array
	 */
	public static function register_reader_metadata( $metadata ) {
		// Validated like the order path: the value is a client-supplied integer, and
		// an arbitrary one would land in the per-gate attribution Insights groups by.
		$gate_post_id = self::get_valid_gate_post_id( filter_input( INPUT_POST, self::METADATA_NAME, FILTER_SANITIZE_NUMBER_INT ) );
		if ( false !== $gate_post_id && ( isset( $metadata['registration_method'] ) || isset( $metadata['login_method'] ) ) ) {
			$metadata['gate_post_id'] = $gate_post_id;
		}
		return $metadata;
	}

	/**
	 * Register listeners.
	 */
	public static function register_listeners() {
		/**
		 * Gate interaction: Registration membership
		 */
		Data_Events::register_listener(
			'newspack_registered_reader',
			'gate_interaction',
			[ __CLASS__, 'registration_submission' ]
		);
		Data_Events::register_listener(
			'newspack_registered_reader',
			'gate_interaction',
			[ __CLASS__, 'registration_submission_with_status' ]
		);

		/**
		 * Gate interaction: Paid membership
		 */
		Data_Events::register_listener(
			'woocommerce_checkout_order_processed',
			'gate_interaction',
			[ __CLASS__, 'woocommerce_checkout_order_processed' ]
		);
		Data_Events::register_listener(
			'woocommerce_order_status_failed',
			'gate_interaction',
			[ __CLASS__, 'woocommerce_order_status_failed' ]
		);
		Data_Events::register_listener(
			'woocommerce_order_status_completed',
			'gate_interaction',
			[ __CLASS__, 'woocommerce_order_status_completed' ]
		);
		Data_Events::register_listener(
			'woocommerce_order_status_processing',
			'gate_interaction',
			[ __CLASS__, 'woocommerce_order_status_processing' ]
		);
	}

	/**
	 * A listener for the registration block form submission
	 *
	 * Will trigger the event with "form_submission" as action in all cases.
	 *
	 * @param string         $email         Email address.
	 * @param bool           $authenticate  Whether to authenticate after registering.
	 * @param false|int      $user_id       The created user id.
	 * @param false|\WP_User $existing_user The existing user object.
	 * @param array          $metadata      Metadata.
	 *
	 * @return ?array
	 */
	public static function registration_submission( $email, $authenticate, $user_id, $existing_user, $metadata ) {
		if ( ! isset( $metadata[ self::METADATA_NAME ] ) ) {
			return;
		}
		$data = array_merge(
			Content_Gate::get_gate_metadata(),
			[
				'action'      => self::FORM_SUBMISSION,
				'action_type' => 'registration',
				'referer'     => self::referer( $metadata ),
			]
		);
		$data['interaction_data']['registration_method'] = $metadata['registration_method'];
		return $data;
	}

	/**
	 * A listener for the registration block form submission
	 *
	 * Will trigger the event with "form_submission" as action in all cases.
	 *
	 * @param string         $email         Email address.
	 * @param bool           $authenticate  Whether to authenticate after registering.
	 * @param false|int      $user_id       The created user id.
	 * @param false|\WP_User $existing_user The existing user object.
	 * @param array          $metadata      Metadata.
	 *
	 * @return ?array
	 */
	public static function registration_submission_with_status( $email, $authenticate, $user_id, $existing_user, $metadata ) {
		if ( ! isset( $metadata[ self::METADATA_NAME ] ) ) {
			return;
		}
		$action = self::FORM_SUBMISSION_SUCCESS;
		if ( ! $user_id || \is_wp_error( $user_id ) ) {
			$action = self::FORM_SUBMISSION_FAILURE;
		}
		$data = array_merge(
			Content_Gate::get_gate_metadata(),
			[
				'action'      => $action,
				'action_type' => 'registration',
				'referer'     => self::referer( $metadata ),
			]
		);
		$data['interaction_data']['registration_method'] = $metadata['registration_method'];
		return $data;
	}

	/**
	 * Get order data.
	 *
	 * @param int       $order_id The order ID.
	 * @param \WC_Order $order    The order object.
	 *
	 * @return ?array
	 */
	private static function get_order_data( $order_id, $order ) {
		$is_from_gate = $order->get_meta( '_gate_post_id' ) ? $order->get_meta( '_gate_post_id' ) : $order->get_meta( '_memberships_content_gate' ); // Handle legacy _memberships_content_gate meta key.
		if ( ! $is_from_gate ) {
			return;
		}
		$items = $order->get_items();
		$item  = array_shift( $items );
		$data = array_merge(
			Content_Gate::get_gate_metadata(),
			[
				'action_type' => 'paid_membership',
				'order_id'    => $order_id,
				'product_id'  => $item->get_product_id(),
				'amount'      => (float) $order->get_total(),
				'currency'    => $order->get_currency(),
				'referer'     => $order->get_meta( '_newspack_referer' ),
			]
		);
		return $data;
	}

	/**
	 * A listener for when a WooCommerce order is processed.
	 *
	 * @param int $order_id The order ID.
	 *
	 * @return ?array
	 */
	public static function woocommerce_checkout_order_processed( $order_id ) {
		$order = \wc_get_order( $order_id );
		if ( ! Reader_Activation\Sync\WooCommerce::should_sync_order( $order ) ) {
			return;
		}
		$data = self::get_order_data( $order_id, $order );
		if ( empty( $data ) ) {
			return;
		}
		$data['action'] = self::FORM_SUBMISSION;
		return $data;
	}

	/**
	 * A listener for when a WooCommerce order has failed.
	 *
	 * @param int       $order_id The order ID.
	 * @param \WC_Order $order    The order object.
	 *
	 * @return ?array
	 */
	public static function woocommerce_order_status_failed( $order_id, $order ) {
		$data = self::get_order_data( $order_id, $order );
		if ( empty( $data ) ) {
			return;
		}
		$data['action'] = self::FORM_SUBMISSION_FAILURE;
		return $data;
	}

	/**
	 * A listener for when a WooCommerce order is completed.
	 *
	 * @param int       $order_id The order ID.
	 * @param \WC_Order $order    The order object.
	 *
	 * @return ?array
	 */
	public static function woocommerce_order_status_completed( $order_id, $order ) {
		$data = self::get_order_data( $order_id, $order );
		if ( empty( $data ) ) {
			return;
		}
		if ( Gift_Subscriptions::is_shipped_gift_order( $order ) && Gift_Subscriptions::mark_purchase_reported( $order, 'gate_interaction' ) ) {
			return;
		}
		$data['action'] = self::FORM_SUBMISSION_SUCCESS;
		return $data;
	}

	/**
	 * A listener for when a WooCommerce order is paid for but not completed. Only a gift that
	 * ships is reported then, since its order is completed once it's sent.
	 *
	 * @param int       $order_id The order ID.
	 * @param \WC_Order $order    The order object.
	 *
	 * @return ?array
	 */
	public static function woocommerce_order_status_processing( $order_id, $order ) {
		return Gift_Subscriptions::is_shipped_gift_order( $order ) ? self::woocommerce_order_status_completed( $order_id, $order ) : null;
	}
}
Memberships::init();
