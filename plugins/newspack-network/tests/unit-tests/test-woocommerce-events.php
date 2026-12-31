<?php
/**
 * Class TestWoocommerceEvents
 *
 * @package Newspack_Network
 */

use Newspack\Data_Events;
use Newspack\Group_Subscription;
use Newspack_Network\Woocommerce\Events;
use Newspack_Network\Woocommerce\Product_Admin;

require_once dirname( __DIR__ ) . '/mocks/wc-order-functions.php';
require_once dirname( __DIR__ ) . '/mocks/class-wcs-gifting.php';
require_once dirname( __DIR__ ) . '/mocks/class-group-subscription.php';
require_once __DIR__ . '/content-distribution/mock-data-events.php';

/**
 * What subscription and order events tell the network about their products.
 */
class TestWoocommerceEvents extends WP_UnitTestCase {

	/**
	 * The customer account behind the stand-in orders.
	 *
	 * @var int
	 */
	private $customer_id;

	/**
	 * Orders belong to a real account unless a test says otherwise: a paid order
	 * without one isn't sent.
	 */
	public function set_up() {
		parent::set_up();
		$this->customer_id = self::factory()->user->create( [ 'user_email' => 'customer@example.test' ] );
	}

	/**
	 * A stand-in product; the suite doesn't load WooCommerce.
	 *
	 * @param int    $id        Product ID.
	 * @param string $type      Product type.
	 * @param int    $parent_id Parent product ID, for a variation.
	 * @return object
	 */
	private function product( $id, $type = 'simple', $parent_id = 0 ) {
		return new class( $id, $type, $parent_id ) {
			/**
			 * Constructor.
			 *
			 * @param int    $id        Product ID.
			 * @param string $type      Product type.
			 * @param int    $parent_id Parent product ID.
			 */
			public function __construct( public $id, public $type, public $parent_id ) {}

			/**
			 * Product ID.
			 *
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * Parent product ID.
			 *
			 * @return int
			 */
			public function get_parent_id() {
				return $this->parent_id;
			}

			/**
			 * Product name.
			 *
			 * @return string
			 */
			public function get_name() {
				return 'Product ' . $this->id;
			}

			/**
			 * Product slug.
			 *
			 * @return string
			 */
			public function get_slug() {
				return 'product-' . $this->id;
			}

			/**
			 * Whether the product is one of the given types.
			 *
			 * @param string|string[] $types Types.
			 * @return bool
			 */
			public function is_type( $types ) {
				// WooCommerce Subscriptions makes a subscription variation answer to 'variation' too.
				if ( 'subscription_variation' === $this->type && in_array( 'variation', (array) $types, true ) ) {
					return true;
				}
				return in_array( $this->type, (array) $types, true );
			}
		};
	}

	/**
	 * A stand-in line item for a product, or for one that no longer exists.
	 *
	 * @param object|false $product Product.
	 * @return object
	 */
	private function item( $product ) {
		return new class( $product ) {
			/**
			 * Constructor.
			 *
			 * @param object|false $product Product.
			 */
			public function __construct( public $product ) {}

			/**
			 * The item's product.
			 *
			 * @return object|false
			 */
			public function get_product() {
				return $this->product;
			}
		};
	}

	/**
	 * A stand-in order or subscription.
	 *
	 * @param int      $id          ID.
	 * @param array    $items       Line items.
	 * @param string   $status      Status.
	 * @param int      $created     Creation time.
	 * @param int|null $customer_id Customer ID; 0 for a guest order, null for the test's customer.
	 * @return object
	 */
	private function order( $id, $items, $status = 'completed', $created = 0, $customer_id = null ) {
		$customer_id = null === $customer_id ? $this->customer_id : $customer_id;
		return new class( $id, $items, $status, $created, $customer_id ) {
			/**
			 * Meta values by key.
			 *
			 * @var array
			 */
			public $meta = [];

			/**
			 * Constructor.
			 *
			 * @param int    $id          ID.
			 * @param array  $items       Line items.
			 * @param string $status      Status.
			 * @param int    $created     Creation time.
			 * @param int    $customer_id Customer ID; 0 for a guest order.
			 */
			public function __construct( public $id, public $items, public $status, public $created, public $customer_id ) {}

			/**
			 * ID.
			 *
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * Status.
			 *
			 * @return string
			 */
			public function get_status() {
				return $this->status;
			}

			/**
			 * Line items.
			 *
			 * @return array
			 */
			public function get_items() {
				return $this->items;
			}

			/**
			 * Customer ID.
			 *
			 * @return int
			 */
			public function get_customer_id() {
				return $this->customer_id;
			}

			/**
			 * Billing email.
			 *
			 * @return string
			 */
			public function get_billing_email() {
				return 'reader@example.test';
			}

			/**
			 * Creation date.
			 *
			 * @return DateTime
			 */
			public function get_date_created() {
				return new DateTime( '@' . $this->created );
			}

			/**
			 * The customer account, as WooCommerce resolves it.
			 *
			 * @return WP_User|false
			 */
			public function get_user() {
				return $this->customer_id ? get_userdata( $this->customer_id ) : false;
			}

			/**
			 * Formatted total.
			 *
			 * @return string
			 */
			public function get_formatted_order_total() {
				return '$10.00';
			}

			/**
			 * Currency.
			 *
			 * @return string
			 */
			public function get_currency() {
				return 'USD';
			}

			/**
			 * Total.
			 *
			 * @return string
			 */
			public function get_total() {
				return '10';
			}

			/**
			 * Payment method title.
			 *
			 * @return string
			 */
			public function get_payment_method_title() {
				return 'Card';
			}

			/**
			 * Meta, none of which is set unless a test sets it.
			 *
			 * @param string $key Meta key.
			 * @return mixed
			 */
			public function get_meta( $key = '' ) {
				return $this->meta[ $key ] ?? '';
			}

			/**
			 * Subscription dates and billing terms, which the stand-in leaves empty.
			 *
			 * @param string $name Method name.
			 * @param array  $args Arguments.
			 * @return null
			 */
			public function __call( $name, $args ) {
				return null;
			}
		};
	}

	/**
	 * A subscription event says whether the subscription is a gift, so other sites
	 * can keep it from granting its buyer access.
	 */
	public function test_subscription_event_says_whether_it_is_a_gift() {
		$GLOBALS['newspack_network_test_group']['recipients'] = [ 42 => 7 ];

		$this->assertTrue( Events::subscription_changed( 42, 'pending', 'active', $this->order( 42, [], 'active' ) )['is_gift'] ?? null );
		$this->assertFalse( Events::subscription_changed( 43, 'pending', 'active', $this->order( 43, [], 'active' ) )['is_gift'] ?? null );
	}

	/**
	 * A subscription event says whether it is a group whose owner holds no seat, so
	 * other sites can keep it from granting that owner access.
	 */
	public function test_subscription_event_says_whether_its_owner_holds_no_seat() {
		$group    = $this->order( 42, [], 'active' );
		$owner_id = (int) $group->get_customer_id();
		$GLOBALS['newspack_network_test_group']['seatless_owners'] = [ 42 => $owner_id ];

		$this->assertTrue( Events::subscription_changed( 42, 'active', 'active', $group )['is_owner_seatless'] );
		$this->assertFalse( Events::subscription_changed( 43, 'active', 'active', $this->order( 43, [], 'active' ) )['is_owner_seatless'] );
	}

	/**
	 * An owner's seat change is sent at once, and no two are identical: the hub drops an
	 * event that repeats a recent one, which would leave the wrong choice on other sites.
	 */
	public function test_each_owner_seat_change_is_sent_as_its_own_event() {
		$group    = $this->order( 42, [], 'active' );
		$owner_id = (int) $group->get_customer_id();
		Data_Events::$dispatched = [];

		$GLOBALS['newspack_network_test_group']['seatless_owners'] = [ 42 => $owner_id ];
		Events::push_owner_seat_change( $group );
		Events::push_owner_seat_change( $group );

		$sent = Data_Events::$dispatched['newspack_node_subscription_changed'];
		$this->assertSame( [ true, true ], array_column( $sent, 'is_owner_seatless' ) );
		$this->assertNotEquals( $sent[0], $sent[1] );
	}

	/**
	 * Turning a group on or off sends its subscription only when the owner gave up their
	 * seat, since it changes nothing for one who holds a seat. While the group is off,
	 * they read as any subscriber does.
	 */
	public function test_group_toggle_sends_only_an_owner_without_a_seat() {
		$group                   = $this->order( 42, [], 'active' );
		Data_Events::$dispatched = [];

		Events::push_seatless_owner( $group );
		$this->assertSame( [], Data_Events::$dispatched );

		$group->meta[ Group_Subscription::SEATLESS_OWNER_META_KEY ] = $group->get_customer_id();
		Events::push_seatless_owner( $group );
		$this->assertSame( [ false ], array_column( Data_Events::$dispatched['newspack_node_subscription_changed'], 'is_owner_seatless' ) );
	}

	/**
	 * A line item whose product was deleted is left out instead of failing the event.
	 */
	public function test_subscription_products_skip_deleted_products() {
		$subscription = $this->order( 42, [ $this->item( $this->product( 7, 'subscription' ) ), $this->item( false ) ] );

		$this->assertSame(
			[
				7 => [
					'id'   => 7,
					'name' => 'Product 7',
					'slug' => 'product-7',
				],
			],
			Events::get_subscription_products( $subscription )
		);
	}

	/**
	 * A product post tagged with a Network ID, as a stand-in product.
	 *
	 * @param string $network_id Network ID or ''.
	 * @param string $type       Product type.
	 * @return object
	 */
	private function tagged_product( $network_id, $type = 'simple' ) {
		$id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		if ( $network_id ) {
			update_post_meta( $id, Product_Admin::NETWORK_ID_META_KEY, $network_id );
		}
		return $this->product( $id, $type );
	}

	/**
	 * An order is reported with only its one-time products that carry a Network ID.
	 * A subscription product sharing a Network ID must not turn a renewal into a purchase.
	 */
	public function test_one_time_purchase_event_lists_tagged_one_time_products() {
		$pass    = $this->tagged_product( 'annual-pass' );
		$order   = $this->order(
			86,
			[
				$this->item( $pass ),
				$this->item( $this->tagged_product( 'premium', 'subscription' ) ),
				$this->item( $this->tagged_product( '' ) ),
				$this->item( false ),
			],
			'completed',
			1700000000
		);
		$payload = Events::one_time_purchase_changed( 86, 'processing', 'completed', $order );

		$this->assertSame( 'customer@example.test', $payload['email'] );
		$this->assertSame( $this->customer_id, $payload['user_id'] );
		$this->assertSame( 86, $payload['id'] );
		$this->assertSame( 'completed', $payload['status_after'] );
		$this->assertSame( 1700000000, $payload['purchased_at'] );
		$this->assertSame( [ $pass->id ], array_keys( $payload['products'] ) );
	}

	/**
	 * A renewal of a variable subscription is a subscription variation, which
	 * WooCommerce Subscriptions reports as a 'variation' too. It must never be
	 * sent as a one-time purchase, even when the parent carries a Network ID.
	 */
	public function test_subscription_variation_renewal_is_not_a_purchase() {
		$parent    = $this->tagged_product( 'premium', 'variable-subscription' );
		$variation = $this->product( self::factory()->post->create( [ 'post_type' => 'product' ] ), 'subscription_variation', $parent->id );
		update_post_meta( $variation->id, Product_Admin::NETWORK_ID_META_KEY, 'premium' );
		$order = $this->order( 88, [ $this->item( $variation ) ] );

		$this->assertTrue( $variation->is_type( 'variation' ), 'The stand-in mirrors the WooCommerce Subscriptions quirk.' );
		$this->assertNull( Events::one_time_purchase_changed( 88, 'pending', 'completed', $order ) );
	}

	/**
	 * An order with no tagged one-time product sends nothing: most orders are
	 * renewals or untagged, and every site would otherwise receive them all.
	 */
	public function test_order_without_tagged_one_time_product_sends_nothing() {
		$order = $this->order( 87, [ $this->item( $this->tagged_product( 'premium', 'subscription' ) ), $this->item( $this->tagged_product( '' ) ) ] );

		$this->assertNull( Events::one_time_purchase_changed( 87, 'pending', 'completed', $order ) );
	}

	/**
	 * An order line item for a variable product is the variation, but another site's
	 * synced product list only knows the parent, so the event reports both.
	 */
	public function test_variation_purchase_also_reports_its_parent_product() {
		$parent_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		// The suite has no wc_get_product() to resolve a variation to its parent, so the tag sits on the variation.
		$variation_id = self::factory()->post->create( [ 'post_type' => 'product_variation' ] );
		update_post_meta( $variation_id, Product_Admin::NETWORK_ID_META_KEY, 'annual-pass' );

		$variation = $this->product( $variation_id, 'variation', $parent_id );
		$order     = $this->order( 88, [ $this->item( $variation ) ], 'completed', 1700000000 );
		$payload   = Events::one_time_purchase_changed( 88, 'processing', 'completed', $order );

		$this->assertArrayHasKey( $variation_id, $payload['products'] );
		$this->assertArrayHasKey( $parent_id, $payload['products'] );
		$this->assertSame( $parent_id, $payload['products'][ $parent_id ]['id'] );
		$this->assertSame( $variation_id, $payload['products'][ $variation_id ]['id'] );
	}

	/**
	 * The event names the reader by their account email, which is what the other sites
	 * match and create accounts by, so the stand-in's billing address of
	 * reader@example.test never reaches them for a logged-in customer.
	 */
	public function test_purchase_event_names_the_customer_by_account_email() {
		$customer = self::factory()->user->create( [ 'user_email' => 'account@example.test' ] );
		$order    = $this->order( 86, [ $this->item( $this->tagged_product( 'annual-pass' ) ) ], 'completed', 0, $customer );

		$this->assertSame( 'account@example.test', Events::one_time_purchase_changed( 86, '', 'completed', $order )['email'] );
	}

	/**
	 * A paid order with no customer account grants nothing on the selling site, so it
	 * isn't sent to the others; the same goes for a customer since deleted. Its unpaid
	 * statuses still go out, under the billing email, to revoke a record an earlier
	 * build may have written.
	 */
	public function test_order_without_a_customer_account_is_sent_only_to_revoke() {
		$product = $this->tagged_product( 'annual-pass' );

		$this->assertNull( Events::one_time_purchase_changed( 87, 'pending', 'completed', $this->order( 87, [ $this->item( $product ) ], 'completed', 0, 0 ) ) );
		$this->assertNull( Events::one_time_purchase_changed( 88, 'pending', 'completed', $this->order( 88, [ $this->item( $product ) ], 'completed', 0, 999999 ) ) );

		$refund = Events::one_time_purchase_changed( 87, 'completed', 'refunded', $this->order( 87, [ $this->item( $product ) ], 'refunded', 0, 0 ) );
		$this->assertSame( 'refunded', $refund['status_after'] );
		$this->assertSame( 'reader@example.test', $refund['email'] );
	}

	/**
	 * Subscription and order events name the reader by account email too: the other
	 * sites find or create the reader by it, so the stand-in's billing address of
	 * reader@example.test never reaches them for a logged-in customer, and a guest
	 * order falls back to it.
	 */
	public function test_order_and_subscription_events_name_the_customer_by_account_email() {
		$event = Events::item_changed( 42, 'pending', 'active', $this->order( 42, [], 'active' ) );
		$this->assertSame( 'customer@example.test', $event['email'] );
		$this->assertSame( $this->customer_id, $event['user_id'] );

		$guest = Events::item_changed( 43, 'pending', 'completed', $this->order( 43, [], 'completed', 0, 0 ) );
		$this->assertSame( 'reader@example.test', $guest['email'] );
	}
}
