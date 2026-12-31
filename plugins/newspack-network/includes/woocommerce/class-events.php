<?php
/**
 * Newspack Network Data Listeners for woocommerce.
 *
 * @package Newspack
 */

namespace Newspack_Network\Woocommerce;

use Newspack\Data_Events;
use Newspack_Network\Content_Gate\Access;
use Newspack_Network\Woocommerce_Memberships\Admin as Memberships_Admin;
use Newspack_Network\Woocommerce\Product_Admin;

/**
 * Class to register additional listeners to the Newspack Data Events API
 */
class Events {

	/**
	 * Initialize this class and register hooks
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_listeners' ] );
	}

	/**
	 * Register the listeners to the Newspack Data Events API
	 *
	 * @return void
	 */
	public static function register_listeners() {
		if ( ! class_exists( 'Newspack\Data_Events' ) ) {
			return;
		}

		Data_Events::register_listener( 'woocommerce_order_status_changed', 'newspack_node_order_changed', [ __CLASS__, 'item_changed' ] );
		Data_Events::register_listener( 'woocommerce_subscription_status_changed', 'newspack_node_subscription_changed', [ __CLASS__, 'subscription_changed' ] );
		Data_Events::register_listener( 'woocommerce_order_status_changed', 'newspack_node_one_time_purchase_changed', [ __CLASS__, 'one_time_purchase_changed' ] );
		// Trashing fires one hook for both order storages. Permanent deletion is reported before it
		// happens, while the subscription can still be read, and that hook differs by storage.
		Data_Events::register_listener( 'woocommerce_subscription_trashed', 'newspack_node_subscription_changed', [ __CLASS__, 'subscription_deleted' ] );
		Data_Events::register_listener( 'woocommerce_before_delete_subscription', 'newspack_node_subscription_changed', [ __CLASS__, 'subscription_deleted' ] );
		Data_Events::register_listener( 'before_delete_post', 'newspack_node_subscription_changed', [ __CLASS__, 'subscription_post_deleted' ] );
		Data_Events::register_listener( 'untrashed_post', 'newspack_node_subscription_changed', [ __CLASS__, 'subscription_post_restored' ] );
		Data_Events::register_listener( 'newspack_network_save_product', 'newspack_network_product_updated', [ __CLASS__, 'product_updated' ] );

		// A subscription or order moved to another customer changes no status, so nothing above reports it.
		add_action( 'woocommerce_before_subscription_object_save', [ __CLASS__, 'note_customer_change' ], 10, 1 );
		add_action( 'woocommerce_after_subscription_object_save', [ __CLASS__, 'push_customer_change' ], 10, 1 );
		add_action( 'woocommerce_before_order_object_save', [ __CLASS__, 'note_customer_change' ], 10, 1 );
		add_action( 'woocommerce_after_order_object_save', [ __CLASS__, 'push_order_customer_change' ], 10, 1 );

		// Nor does a group's owner giving up or taking a seat.
		add_action( 'newspack_group_subscription_owner_seat_changed', [ __CLASS__, 'push_owner_seat_change' ], 10, 1 );

		if ( class_exists( 'Newspack\Complimentary_Access' ) ) {
			// Runs once Complimentary_Access has restamped the batch, so the payload carries the new stamp.
			// Only queued restamps fire this action; WooCommerce always ships Action Scheduler.
			add_action( \Newspack\Complimentary_Access::SYNC_ACTION, [ __CLASS__, 'push_restamped' ], 20 );
		}
	}

	/**
	 * The reader email each subscription or order being saved had before its customer changed.
	 *
	 * Keyed by the object, not the item ID, so a save of another copy of the same item
	 * made while this one saves can't take its entry.
	 *
	 * @var ?\WeakMap<\WC_Order, string>
	 */
	private static ?\WeakMap $previous_reader_emails = null;

	/**
	 * Notes the reader a subscription or order names before a save that moves it to
	 * another customer.
	 *
	 * A draft gaining its first customer is not a move, and neither is the erasure of a
	 * reader's personal data, which must not send the erased email out again.
	 *
	 * A previous customer whose account was deleted is named by the billing email, the
	 * only address left. Another site that holds the record under the deleted account's
	 * own email, if it differed, keeps it.
	 * A guest's item with no billing email names no previous reader, so its move reads
	 * as a resend on the other sites.
	 *
	 * @param \WC_Order $item The subscription or order about to be saved.
	 * @return void
	 */
	public static function note_customer_change( $item ): void {
		if ( ! $item->get_id() || ! array_key_exists( 'customer_id', $item->get_changes() ) ) {
			return;
		}
		// get_data() holds the values as last saved; the pending ones are in get_changes().
		$saved = $item->get_data();
		if ( in_array( $saved['status'] ?? '', [ 'auto-draft', 'draft', 'checkout-draft' ], true ) || 'yes' === $item->get_meta( '_anonymized' ) ) {
			return;
		}
		self::$previous_reader_emails        ??= new \WeakMap();
		self::$previous_reader_emails[ $item ] = self::reader_email_for( (int) ( $saved['customer_id'] ?? 0 ), (string) ( $saved['billing']['email'] ?? '' ) );
	}

	/**
	 * Takes the event that tells the other sites a subscription now belongs to another
	 * reader, or null when the save noted no customer change or the reader email stayed
	 * the same. It uses up what note_customer_change() noted, so a second call for the
	 * same save returns null.
	 *
	 * It is the subscription as it stands, with its current status as both before and
	 * after, plus the previous reader's email, so each site moves its record of the
	 * subscription from the previous reader to the new one.
	 *
	 * @param \WC_Subscription $subscription The saved subscription.
	 * @return array|null
	 */
	public static function take_customer_change_event( $subscription ): ?array {
		return self::take_moved_item_event( $subscription, [ __CLASS__, 'subscription_changed' ] );
	}

	/**
	 * Takes the event that tells the hub an order now belongs to another reader, as
	 * take_customer_change_event() does for a subscription. An unpaid renewal order
	 * moves with its subscription.
	 *
	 * @param \WC_Order $order The saved order.
	 * @return array|null
	 */
	public static function take_order_customer_change_event( $order ): ?array {
		return self::take_moved_item_event( $order, [ __CLASS__, 'item_changed' ] );
	}

	/**
	 * Takes the noted previous reader and builds the item's event with it.
	 *
	 * @param \WC_Order $item     The saved subscription or order.
	 * @param callable  $describe Builds the item's event data from its ID, statuses and object.
	 * @return array|null
	 */
	private static function take_moved_item_event( $item, callable $describe ): ?array {
		$previous_email = self::$previous_reader_emails[ $item ] ?? null;
		if ( null === $previous_email ) {
			return null;
		}
		unset( self::$previous_reader_emails[ $item ] );
		$status = $item->get_status();
		$data   = $describe( $item->get_id(), $status, $status, $item );
		if ( 0 === strcasecmp( $previous_email, (string) $data['email'] ) ) {
			return null;
		}
		$data['previous_email'] = $previous_email;
		return $data;
	}

	/**
	 * Sends a subscription whose customer changed to the network.
	 *
	 * @param \WC_Subscription $subscription The saved subscription.
	 * @return void
	 */
	public static function push_customer_change( $subscription ): void {
		$data = self::take_customer_change_event( $subscription );
		if ( $data ) {
			Data_Events::dispatch( 'newspack_node_subscription_changed', $data );
		}
	}

	/**
	 * Whether a subscription is a group whose owner gave up their seat, and with it their
	 * access through the group.
	 *
	 * @param object $subscription The subscription.
	 * @return bool
	 */
	private static function is_owner_seatless( $subscription ): bool {
		return method_exists( 'Newspack\Group_Subscription', 'is_seatless_owner' )
			&& \Newspack\Group_Subscription::is_seatless_owner( (int) $subscription->get_customer_id(), $subscription );
	}

	/**
	 * Sends a group subscription whose owner took a seat or gave theirs up to the
	 * network. Its status is both before and after.
	 *
	 * A group switched off by a plan change sends nothing here. The other sites learn of
	 * it with the subscription's next event.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @return void
	 */
	public static function push_owner_seat_change( $subscription ): void {
		$status = $subscription->get_status();
		$event  = self::subscription_changed( $subscription->get_id(), $status, $status, $subscription );

		// The hub drops an event identical to one logged seconds earlier. The time keeps a
		// seat given up twice in a row distinct.
		$event['owner_seat_changed_at'] = microtime( true );
		Data_Events::dispatch( 'newspack_node_subscription_changed', $event );
	}

	/**
	 * Sends a group subscription to the network if its owner gave up their seat, for a
	 * change that turned the group on or off: it changes whether they read through it.
	 *
	 * Asks for the owner's choice as stored, because is_owner_seatless() is false for
	 * any subscription whose group is off.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @return void
	 */
	public static function push_seatless_owner( $subscription ): void {
		$owner_id = (int) $subscription->get_customer_id();
		if (
			$owner_id
			&& defined( 'Newspack\Group_Subscription::SEATLESS_OWNER_META_KEY' )
			&& (int) $subscription->get_meta( \Newspack\Group_Subscription::SEATLESS_OWNER_META_KEY, true ) === $owner_id
		) {
			self::push_owner_seat_change( $subscription );
		}
	}

	/**
	 * Sends an order whose customer changed to the network.
	 *
	 * This updates the hub's list of orders. Access from a one-time purchase doesn't
	 * move with its order: other sites keep it on the previous reader.
	 *
	 * @param \WC_Order $order The saved order.
	 * @return void
	 */
	public static function push_order_customer_change( $order ): void {
		$data = self::take_order_customer_change_event( $order );
		if ( $data ) {
			Data_Events::dispatch( 'newspack_node_order_changed', $data );
		}
	}

	/**
	 * Whether a subscription or order carries the complimentary access stamp.
	 *
	 * @param object $item The Subscription or Order object.
	 * @return bool
	 */
	private static function is_complimentary( $item ): bool {
		return class_exists( 'Newspack\Complimentary_Access' ) && \Newspack\Complimentary_Access::is_complimentary_order( $item );
	}

	/**
	 * The events that resend restamped subscriptions and their orders.
	 *
	 * Flagging or unflagging a product restamps its subscriptions and their orders without
	 * changing a status, and the hub otherwise only hears of them on a status change. Each
	 * event reports the current status as both before and after.
	 *
	 * @param int[] $subscription_ids Restamped subscription IDs.
	 * @return array[] Each with the action name and the event data.
	 */
	public static function get_restamp_events( array $subscription_ids ): array {
		$events = [];
		foreach ( $subscription_ids as $subscription_id ) {
			$subscription = wcs_get_subscription( $subscription_id );
			if ( ! $subscription ) {
				continue;
			}
			$status   = $subscription->get_status();
			$events[] = [
				'action' => 'newspack_node_subscription_changed',
				'data'   => self::subscription_changed( $subscription->get_id(), $status, $status, $subscription ),
			];
			foreach ( $subscription->get_related_orders( 'ids', 'any' ) as $order_id ) {
				$order = wc_get_order( $order_id );
				if ( ! $order ) {
					continue;
				}
				$status   = $order->get_status();
				$events[] = [
					'action' => 'newspack_node_order_changed',
					'data'   => self::item_changed( $order->get_id(), $status, $status, $order ),
				];
			}
		}
		return $events;
	}

	/**
	 * Sends restamped subscriptions and their orders to the network.
	 *
	 * @param int[] $subscription_ids Restamped subscription IDs.
	 * @return void
	 */
	public static function push_restamped( $subscription_ids ): void {
		if ( ! function_exists( 'wcs_get_subscription' ) ) {
			return;
		}
		foreach ( self::get_restamp_events( (array) $subscription_ids ) as $event ) {
			Data_Events::dispatch( $event['action'], $event['data'] );
		}
		// One queue run can process many batches before shutdown; send each batch on its
		// own so a large restamp doesn't become one oversized scheduled action.
		Data_Events::execute_queued_dispatches();
	}

	/**
	 * Triggers a data event when a product's Network ID is updated.
	 *
	 * @param int $product_id The product post ID.
	 * @return array|void
	 */
	public static function product_updated( $product_id ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}
		return self::get_product_data( $product );
	}

	/**
	 * What other sites need to know to match purchases of a product.
	 *
	 * @param \WC_Product $product The product.
	 * @return array Its variation_ids are empty for a product without variations.
	 */
	public static function get_product_data( $product ) {
		$variation_ids         = $product->is_type( [ 'variable', 'variable-subscription' ] ) ? $product->get_children() : [];
		$variation_network_ids = [];
		foreach ( $variation_ids as $variation_id ) {
			$variation_network_id = Product_Admin::get_variation_network_id( $variation_id );
			if ( '' !== $variation_network_id ) {
				$variation_network_ids[ $variation_id ] = $variation_network_id;
			}
		}
		return [
			'id'                    => $product->get_id(),
			'network_id'            => get_post_meta( $product->get_id(), Product_Admin::NETWORK_ID_META_KEY, true ),
			'name'                  => $product->get_name(),
			'slug'                  => $product->get_slug(),
			'variation_ids'         => $variation_ids,
			'variation_network_ids' => $variation_network_ids,
		];
	}

	/**
	 * Callback for the Data Events API listeners
	 *
	 * @param int    $item_id     The Subscription or Order ID.
	 * @param string $status_from The status before the change.
	 * @param string $status_to   The status after the change.
	 * @param object $item        The Subscription or Order object.
	 * @return array
	 */
	public static function item_changed( $item_id, $status_from, $status_to, $item ) {
		$relationship = 'normal';
		if ( function_exists( 'wcs_order_contains_subscription' ) ) {
			if ( wcs_order_contains_subscription( $item_id, 'renewal' ) ) {
				$relationship = 'renewal';
			} elseif ( wcs_order_contains_subscription( $item_id, 'resubscribe' ) ) {
				$relationship = 'resubscribe';
			} elseif ( wcs_order_contains_subscription( $item_id, 'parent' ) ) {
				$relationship = 'parent';
			}
		}
		$result = [
			'id'                        => $item_id,
			'user_id'                   => $item->get_customer_id(),
			'user_name'                 => '',
			'email'                     => self::get_reader_email( $item ),
			'status_before'             => $status_from,
			'status_after'              => $status_to,
			'formatted_total'           => wp_strip_all_tags( $item->get_formatted_order_total() ),
			'payment_count'             => method_exists( $item, 'get_payment_count' ) ? $item->get_payment_count() : 1,
			'subscription_relationship' => $relationship,
			'currency'                  => $item->get_currency(),
			'total'                     => wc_format_decimal( $item->get_total(), 2 ),
			'payment_method_title'      => $item->get_payment_method_title(),
			'date_created'              => wc_rest_prepare_date_response( $item->get_date_created() ),
			'is_complimentary'          => self::is_complimentary( $item ),
		];
		$user   = $item->get_user();
		if ( $user ) {
			$result['user_name'] = $user->display_name;
		}

		return $result;
	}

	/**
	 * Callback for the one-time purchase listener.
	 *
	 * Only orders holding a one-time product with a Network ID are reported: those
	 * are the ones that can grant access on another site, and every site would
	 * otherwise receive every renewal and untagged order in the network. The
	 * reading site's gate decides how long after the purchase access lasts, so the
	 * event carries the purchase time and nothing about duration. An order with no
	 * creation date reports 0, which fails every finite rule instead of looking new.
	 *
	 * A variable product's line item is the variation, so the event lists the parent
	 * as well: other sites may not have been told about the variation yet.
	 *
	 * A paid order with no customer account is not reported: the one-time rule on the
	 * selling site counts only orders that belong to a reader's account (#1244), so a
	 * guest order grants nothing anywhere until WooCommerce links it to the account,
	 * and the next status change or backfill then sends it. Its unpaid statuses still
	 * go out, under the billing email, so a record an earlier build wrote elsewhere is
	 * revoked rather than left granting.
	 *
	 * @param int       $item_id     The Order ID.
	 * @param string    $status_from The status before the change.
	 * @param string    $status_to   The status after the change.
	 * @param \WC_Order $order       The Order object.
	 * @return array|null Null when the order is a paid one with no customer account, or holds no such product.
	 */
	public static function one_time_purchase_changed( $item_id, $status_from, $status_to, $order ) {
		if ( ! self::get_customer( $order ) && in_array( $status_to, Access::get_paid_statuses(), true ) ) {
			return null;
		}
		$products = [];
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			// A subscription variation also answers to 'variation', so a renewal of a tagged
			// variable subscription would pass the type check below and be sent as a purchase.
			if ( ! $product || self::is_subscription_product( $product ) || ! $product->is_type( [ 'simple', 'variable', 'variation' ] ) ) {
				continue;
			}
			if ( '' === (string) Product_Admin::get_network_id( $product->get_id() ) ) {
				continue;
			}
			$entry                          = [
				'id'   => $product->get_id(),
				'name' => $product->get_name(),
				'slug' => $product->get_slug(),
			];
			$products[ $product->get_id() ] = $entry;
			$parent_id = (int) $product->get_parent_id();
			if ( $parent_id ) {
				$products[ $parent_id ] = array_merge( $entry, [ 'id' => $parent_id ] );
			}
		}
		if ( empty( $products ) ) {
			return null;
		}
		$date_created = $order->get_date_created();
		return [
			'id'           => $item_id,
			'user_id'      => $order->get_customer_id(),
			'email'        => self::get_reader_email( $order ),
			'status_after' => $status_to,
			'purchased_at' => $date_created ? $date_created->getTimestamp() : 0,
			'products'     => $products,
		];
	}

	/**
	 * The customer account behind an order or subscription, if one still exists.
	 *
	 * @param object $item The Subscription or Order object.
	 * @return \WP_User|false
	 */
	private static function get_customer( $item ) {
		$customer_id = (int) $item->get_customer_id();
		return $customer_id ? get_userdata( $customer_id ) : false;
	}

	/**
	 * The email that names the reader on the other sites: the customer account's,
	 * since that is the identity every site matches and creates accounts by, and the
	 * billing email only when no account can be named (a guest order, a customer since
	 * deleted, an account with no email). A reader who checks out with a billing
	 * address other than their login would otherwise be recorded, and have an account
	 * created, under an address they can't log in with.
	 *
	 * @param object $item The Subscription or Order object.
	 * @return string
	 */
	private static function get_reader_email( $item ) {
		return self::reader_email_for( (int) $item->get_customer_id(), (string) $item->get_billing_email() );
	}

	/**
	 * The email that names a reader on the other sites, from a customer ID and billing
	 * email; see get_reader_email().
	 *
	 * @param int    $customer_id   Customer user ID, 0 for a guest.
	 * @param string $billing_email Billing email.
	 * @return string
	 */
	private static function reader_email_for( int $customer_id, string $billing_email ): string {
		$customer = $customer_id ? get_userdata( $customer_id ) : false;
		return $customer && $customer->user_email ? $customer->user_email : $billing_email;
	}

	/**
	 * Whether a product is a subscription product, including a variation of one.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	private static function is_subscription_product( $product ) {
		if ( class_exists( '\WC_Subscriptions_Product' ) ) {
			return \WC_Subscriptions_Product::is_subscription( $product );
		}
		return $product->is_type( [ 'subscription', 'variable-subscription', 'subscription_variation' ] );
	}

	/**
	 * Callback for the Data Events API listeners
	 *
	 * @param int    $item_id     The Subscription ID.
	 * @param string $status_from The status before the change.
	 * @param string $status_to   The status after the change.
	 * @param object $item        The Subscription object.
	 * @return array
	 */
	public static function subscription_changed( $item_id, $status_from, $status_to, $item ) {

		$result = self::item_changed( $item_id, $status_from, $status_to, $item );

		$result['start_date'] = $item->get_date( 'start_date' );
		$result['trial_end_date'] = $item->get_date( 'trial_end_date' );
		$result['next_payment_date'] = $item->get_date( 'next_payment_date' );
		$result['last_payment_date'] = $item->get_date( 'last_order_date_created' );
		$result['end_date'] = $item->get_date( 'end_date' );
		$result['last_paid_date'] = $item->get_date( 'last_order_date_paid' );
		$result['billing_period'] = $item->get_billing_period();
		$result['billing_interval'] = (int) $item->get_billing_interval();
		$result['products'] = self::get_subscription_products( $item );
		// A gift names its buyer as customer; flag it so other sites don't grant the buyer access.
		$result['is_gift'] = class_exists( 'WCS_Gifting' ) && (bool) \WCS_Gifting::is_gifted_subscription( $item );
		// A group's owner can manage it without a seat; flag it so other sites don't grant them access.
		$result['is_owner_seatless'] = self::is_owner_seatless( $item );
		// The hub drops an event identical to one logged seconds earlier. These times keep a second
		// deletion or restore distinct from the first. Any event about a subscription in the trash,
		// such as a restamp, keeps it removed elsewhere.
		if ( 'trash' === $item->get_status() ) {
			$result['deleted_at'] = time();
		} elseif ( 'trash' === $status_from ) {
			$result['restored_at'] = time();
		}

		return $result;
	}

	/**
	 * The event that tells the other sites a subscription was trashed or is about to be deleted.
	 *
	 * It is a subscription event with a mark, not an action of its own: a hub running an older
	 * version rejects an action it doesn't know, and repeated rejections disable the site's
	 * webhook. Such a hub ignores the mark and goes on showing the subscription, with the
	 * status sent here.
	 *
	 * @param int $subscription_id The subscription ID.
	 * @return array|null Null when there is no such subscription, or it names no reader, as a draft doesn't.
	 */
	public static function subscription_deleted( $subscription_id ) {
		$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $subscription_id ) : false;
		if ( ! $subscription || ! self::get_reader_email( $subscription ) ) {
			return null;
		}
		$status = 'trash' === $subscription->get_status() ? 'cancelled' : $subscription->get_status();
		$event  = self::subscription_changed( $subscription->get_id(), $status, $status, $subscription );

		$event['deleted_at'] = time();
		return $event;
	}

	/**
	 * The deletion event for a subscription stored as a post.
	 *
	 * @param int $post_id ID of the post about to be deleted, of any type.
	 * @return array|null Null when the post is not a subscription.
	 */
	public static function subscription_post_deleted( $post_id ) {
		return 'shop_subscription' === get_post_type( $post_id ) ? self::subscription_deleted( $post_id ) : null;
	}

	/**
	 * The event for a subscription restored from the trash by WordPress, as the legacy
	 * subscriptions screen does, which fires no status change.
	 *
	 * WooCommerce's own restore can fire both. The second event then changes nothing.
	 *
	 * @param int $post_id ID of the restored post, of any type.
	 * @return array|null Null when the post is not a subscription.
	 */
	public static function subscription_post_restored( $post_id ) {
		if ( 'shop_subscription' !== get_post_type( $post_id ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return null;
		}
		$subscription = wcs_get_subscription( $post_id );
		return $subscription ? self::subscription_changed( $subscription->get_id(), 'trash', $subscription->get_status(), $subscription ) : null;
	}

	/**
	 * A subscription's products, keyed by ID.
	 *
	 * Line items whose product was deleted are left out rather than failing the event.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return array[] Each with id, name and slug.
	 */
	public static function get_subscription_products( $subscription ) {
		$products = [];
		foreach ( $subscription->get_items() as $item ) {
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}
			$products[ $product->get_id() ] = [
				'id'   => $product->get_id(),
				'name' => $product->get_name(),
				'slug' => $product->get_slug(),
			];
		}
		return $products;
	}
}
