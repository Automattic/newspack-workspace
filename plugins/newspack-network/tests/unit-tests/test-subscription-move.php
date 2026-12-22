<?php
/**
 * Class TestSubscriptionMove
 *
 * @package Newspack_Network
 */

use Newspack_Network\Hub\Node;
use Newspack_Network\Hub\Nodes;
use Newspack_Network\Hub\Stores\Event_Log_Items\Order_Changed as Order_Changed_Log_Item;
use Newspack_Network\Hub\Stores\Event_Log_Items\Subscription_Changed as Subscription_Changed_Log_Item;
use Newspack_Network\Hub\Stores\Orders;
use Newspack_Network\Hub\Stores\Subscriptions;
use Newspack_Network\Incoming_Events\Order_Changed;
use Newspack_Network\Incoming_Events\Subscription_Changed;
use Newspack_Network\Woocommerce\Events;

require_once dirname( __DIR__ ) . '/mocks/class-newspack-network-test-comp-order.php';

/**
 * A subscription moved to another customer changes no status. The site it moved on
 * tells the others, and they move their record of it from the previous reader to the
 * new one. Its unpaid renewal orders move with it.
 */
class TestSubscriptionMove extends WP_UnitTestCase {

	const SITE = 'https://a.example.test';

	/**
	 * Register the sending site as a node.
	 */
	public function set_up() {
		parent::set_up();
		$node_id = self::factory()->post->create( [ 'post_type' => Nodes::POST_TYPE_SLUG ] );
		update_post_meta( $node_id, 'node-url', self::SITE );
	}

	/**
	 * A subscription or order as WooCommerce holds it during a save: the customer last saved,
	 * and a pending change to another customer when $new_customer_id is given.
	 *
	 * @param int      $saved_customer_id Customer ID as last saved, 0 for a guest.
	 * @param int|null $new_customer_id   Pending customer ID, if the save changes it.
	 * @param string   $saved_status      Status as last saved.
	 * @param bool     $is_anonymized     Whether the save erases personal data.
	 * @return Newspack_Network_Test_Comp_Order
	 */
	private function subscription( $saved_customer_id, $new_customer_id = null, $saved_status = 'active', $is_anonymized = false ) {
		return new class( $saved_customer_id, $new_customer_id, $saved_status, $is_anonymized ) extends Newspack_Network_Test_Comp_Order {
			/**
			 * Constructor.
			 *
			 * @param int      $saved_customer_id Customer ID as last saved.
			 * @param int|null $new_customer_id   Pending customer ID.
			 * @param string   $saved_status      Status as last saved.
			 * @param bool     $is_anonymized     Whether the save erases personal data.
			 */
			public function __construct( public int $saved_customer_id, public ?int $new_customer_id, public string $saved_status, public bool $is_anonymized ) {
				parent::__construct( 42, 'active' );
			}

			/**
			 * Pending changes: the customer, or else only the billing email.
			 *
			 * @return array
			 */
			public function get_changes() {
				return null === $this->new_customer_id
					? [ 'billing' => [ 'email' => 'current-billing@example.test' ] ]
					: [ 'customer_id' => $this->new_customer_id ];
			}

			/**
			 * Values as last saved.
			 *
			 * @return array
			 */
			public function get_data() {
				return [
					'customer_id' => $this->saved_customer_id,
					'status'      => $this->saved_status,
					'billing'     => [ 'email' => 'guest-billing@example.test' ],
				];
			}

			/**
			 * Meta, the pending changes included.
			 *
			 * @param string $key Meta key.
			 * @return string
			 */
			public function get_meta( $key ) {
				return '_anonymized' === $key && $this->is_anonymized ? 'yes' : '';
			}

			/**
			 * Current customer ID, the pending one included.
			 *
			 * @return int
			 */
			public function get_customer_id() {
				return $this->new_customer_id ?? $this->saved_customer_id;
			}

			/**
			 * Current billing email, which differs from the one last saved.
			 *
			 * @return string
			 */
			public function get_billing_email() {
				return 'current-billing@example.test';
			}

			/**
			 * Current customer account.
			 *
			 * @return WP_User|false
			 */
			public function get_user() {
				return get_userdata( $this->get_customer_id() );
			}
		};
	}

	/**
	 * Runs a save of the subscription through the before- and after-save steps.
	 *
	 * @param object $subscription The subscription.
	 * @return array|null The event the save sends.
	 */
	private function save( $subscription ) {
		Events::note_customer_change( $subscription );
		return Events::take_customer_change_event( $subscription );
	}

	/**
	 * A subscription event from another site.
	 *
	 * @param string $email  Reader email.
	 * @param array  $extra  Fields added to the event.
	 * @param int    $id     Subscription ID.
	 * @return Subscription_Changed
	 */
	private function incoming( $email, $extra = [], $id = 42 ) {
		return $this->incoming_as( Subscription_Changed::class, $email, $extra, $id );
	}

	/**
	 * A subscription or order event from another site.
	 *
	 * @param string $event_class Incoming event class.
	 * @param string $email       Reader email.
	 * @param array  $extra       Fields added to the event.
	 * @param int    $id          Item ID.
	 * @param string $site        Sending site.
	 * @param int    $sent        Seconds from now the event was sent.
	 * @return Subscription_Changed|Order_Changed
	 */
	private function incoming_as( $event_class, $email, $extra = [], $id = 42, $site = self::SITE, $sent = 0 ) {
		return new $event_class(
			$site,
			$extra + [
				'email'         => $email,
				'id'            => $id,
				'status_before' => 'active',
				'status_after'  => 'active',
				'products'      => [],
			],
			time() + $sent
		);
	}

	/**
	 * A user's records of subscriptions on the other site.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	private function records( $user_id ) {
		return get_user_meta( $user_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true )[ self::SITE ] ?? [];
	}

	/**
	 * A save that moves the subscription sends it under the new reader's email, with
	 * its status unchanged and the previous reader's email. A guest's previous reader
	 * is named by billing email. A save that leaves the customer alone sends nothing,
	 * even when it changes a guest's billing email.
	 */
	public function test_customer_change_is_sent_with_the_previous_reader() {
		$from = self::factory()->user->create( [ 'user_email' => 'from@example.test' ] );
		$to   = self::factory()->user->create( [ 'user_email' => 'to@example.test' ] );

		$event = $this->save( $this->subscription( $from, $to ) );
		$this->assertSame( 'to@example.test', $event['email'] );
		$this->assertSame( 'from@example.test', $event['previous_email'] );
		$this->assertSame( [ 'active', 'active' ], [ $event['status_before'], $event['status_after'] ] );

		$this->assertSame( 'guest-billing@example.test', $this->save( $this->subscription( 0, $to ) )['previous_email'] );
		$this->assertNull( $this->save( $this->subscription( 0 ) ) );

		$order = $this->subscription( $from, $to );
		Events::note_customer_change( $order );
		$order_event = Events::take_order_customer_change_event( $order );
		$this->assertSame( 'to@example.test', $order_event['email'] );
		$this->assertSame( 'from@example.test', $order_event['previous_email'] );
		$this->assertArrayNotHasKey( 'products', $order_event );
	}

	/**
	 * Some saves change the customer without moving anything between readers: linking a
	 * guest's past order to their new account, naming a draft's first customer, and
	 * erasing a reader's personal data, whose email must not be sent out again.
	 */
	public function test_customer_change_that_is_not_a_move_sends_nothing() {
		$reader  = self::factory()->user->create( [ 'user_email' => 'reader@example.test' ] );
		$account = self::factory()->user->create( [ 'user_email' => 'Guest-Billing@example.test' ] );

		$this->assertNull( $this->save( $this->subscription( 0, $account ) ), 'Linked to the same reader.' );
		$this->assertNull( $this->save( $this->subscription( 0, $reader, 'auto-draft' ) ), 'Draft in the admin.' );
		$this->assertNull( $this->save( $this->subscription( 0, $reader, 'checkout-draft' ) ), 'Draft at checkout.' );
		$this->assertNull( $this->save( $this->subscription( $reader, 0, 'active', true ) ), 'Personal data erased.' );
	}

	/**
	 * A callback that saves the item again while it saves, through the same object or
	 * another copy, doesn't lose the move.
	 */
	public function test_nested_save_keeps_the_move() {
		$from         = self::factory()->user->create( [ 'user_email' => 'from@example.test' ] );
		$to           = self::factory()->user->create( [ 'user_email' => 'to@example.test' ] );
		$subscription = $this->subscription( $from, $to );

		Events::note_customer_change( $subscription );
		$this->assertNull( $this->save( $this->subscription( $from ) ), 'Another copy.' );
		$subscription->saved_customer_id = $to;
		$subscription->new_customer_id   = null;
		$event                           = $this->save( $subscription );

		$this->assertSame( 'from@example.test', $event['previous_email'] );
		$this->assertNull( Events::take_customer_change_event( $subscription ) );
	}

	/**
	 * The receiving site moves its record: the new reader gets it, the previous reader
	 * loses it, and the previous reader's other records stay.
	 */
	public function test_move_takes_the_record_from_the_previous_reader() {
		$from = self::factory()->user->create( [ 'user_email' => 'from@example.test' ] );
		$to   = self::factory()->user->create( [ 'user_email' => 'to@example.test' ] );
		$this->incoming( 'from@example.test' )->process_in_node();
		$this->incoming( 'from@example.test', [], 43 )->process_in_node();

		$this->incoming( 'to@example.test', [ 'previous_email' => 'from@example.test' ] )->process_in_node();

		$this->assertSame( [ 43 ], array_keys( $this->records( $from ) ) );
		$this->assertSame( 'active', $this->records( $to )[42]['status'] ?? null );

		$this->incoming( '', [ 'previous_email' => 'to@example.test' ] )->process_in_node();
		$this->assertSame( [], $this->records( $to ), 'Moved to a guest with no email.' );
	}

	/**
	 * Delivers a subscription event to the hub.
	 *
	 * @param int    $sent  Seconds from now the event was sent.
	 * @param string $email Reader email.
	 * @param array  $extra Fields added to the event.
	 */
	private function deliver_to_hub( $sent, $email, $extra = [] ) {
		$this->incoming_as( Subscription_Changed::class, $email, $extra, 42, self::SITE, $sent )->process_in_hub();
	}

	/**
	 * The reader the hub's list names for the subscription.
	 *
	 * @return string
	 */
	private function listed_reader() {
		$posts = get_posts(
			[
				'post_type'   => 'np_hub_subscriptions',
				'post_status' => 'any',
				'title'       => '#42',
			]
		);
		$this->assertCount( 1, $posts );
		return get_post_meta( $posts[0]->ID, 'user_email', true );
	}

	/**
	 * A move that arrives after a newer event still ends the previous reader's access,
	 * and the newer event has already named the new reader in the hub's list.
	 */
	public function test_late_move_still_ends_the_previous_readers_access() {
		$from = self::factory()->user->create( [ 'user_email' => 'from@example.test' ] );
		$to   = self::factory()->user->create( [ 'user_email' => 'to@example.test' ] );
		$this->deliver_to_hub( 0, 'from@example.test' );

		$this->deliver_to_hub( 20, 'to@example.test', [ 'status_after' => 'on-hold' ] );
		$this->assertSame( 'to@example.test', $this->listed_reader() );
		$this->deliver_to_hub( 10, 'to@example.test', [ 'previous_email' => 'from@example.test' ] );

		$this->assertSame( [], $this->records( $from ) );
		$this->assertSame( 'on-hold', $this->records( $to )[42]['status'], 'The newer status stays.' );
	}

	/**
	 * When a subscription moved away and back, the first move arriving last doesn't
	 * take it from the reader who has it now.
	 */
	public function test_late_move_keeps_a_subscription_that_moved_back() {
		$owner = self::factory()->user->create( [ 'user_email' => 'from@example.test' ] );
		$other = self::factory()->user->create( [ 'user_email' => 'to@example.test' ] );
		$this->deliver_to_hub( 0, 'from@example.test' );

		$this->deliver_to_hub( 20, 'from@example.test', [ 'previous_email' => 'to@example.test' ] );
		$this->deliver_to_hub( 10, 'to@example.test', [ 'previous_email' => 'from@example.test' ] );

		$this->assertSame( [ 42 ], array_keys( $this->records( $owner ) ) );
		$this->assertSame( [], $this->records( $other ) );
		$this->assertSame( 'from@example.test', $this->listed_reader() );
	}

	/**
	 * One admin save can move a subscription and cancel it, in the same second. The
	 * move, arriving last, doesn't make the subscription active again.
	 */
	public function test_move_arriving_after_a_same_second_cancellation_keeps_it_cancelled() {
		$from = self::factory()->user->create( [ 'user_email' => 'from@example.test' ] );
		$to   = self::factory()->user->create( [ 'user_email' => 'to@example.test' ] );
		$this->deliver_to_hub( 0, 'from@example.test' );

		$this->deliver_to_hub( 10, 'to@example.test', [ 'status_after' => 'cancelled' ] );
		$this->deliver_to_hub( 10, 'to@example.test', [ 'previous_email' => 'from@example.test' ] );

		$this->assertSame( 'cancelled', $this->records( $to )[42]['status'] );
		$this->assertSame( [], $this->records( $from ) );
	}

	/**
	 * A subscription that moves to a guest with no email stops naming its previous
	 * reader in the hub's list.
	 */
	public function test_move_to_a_guest_with_no_email_clears_the_hub_list() {
		$this->deliver_to_hub( 0, 'from@example.test' );
		$this->deliver_to_hub( 10, '', [ 'previous_email' => 'from@example.test' ] );
		$this->assertSame( '', $this->listed_reader() );
	}

	/**
	 * An order event older than the last one stored doesn't change the reader the hub
	 * lists, whether it is a status change from before a move or a move since undone.
	 */
	public function test_late_order_event_keeps_the_listed_reader() {
		$receive = function ( $sent, $email, $extra = [] ) {
			$post_id = Orders::persist( $this->incoming_as( Order_Changed::class, $email, $extra, 42, self::SITE, $sent ) );
			return get_post_meta( $post_id, 'user_email', true );
		};

		$receive( 0, 'from@example.test' );
		$receive( 20, 'to@example.test', [ 'previous_email' => 'from@example.test' ] );
		$this->assertSame( 'to@example.test', $receive( 10, 'from@example.test' ) );

		$receive( 40, 'to@example.test', [ 'previous_email' => 'from@example.test' ] );
		$this->assertSame( 'to@example.test', $receive( 30, 'from@example.test', [ 'previous_email' => 'to@example.test' ] ) );
	}

	/**
	 * The hub stores that list network items.
	 *
	 * @return array
	 */
	public function hub_stores() {
		return [
			'subscriptions' => [ Subscriptions::class, Subscription_Changed::class ],
			'orders'        => [ Orders::class, Order_Changed::class ],
		];
	}

	/**
	 * The hub's lists of network subscriptions and orders name the new reader after a move.
	 *
	 * @dataProvider hub_stores
	 *
	 * @param string $store       Hub store class.
	 * @param string $event_class Incoming event class.
	 */
	public function test_move_names_the_new_reader_in_the_hub_list( $store, $event_class ) {
		self::factory()->user->create( [ 'user_email' => 'from@example.test' ] );
		$to = self::factory()->user->create( [ 'user_email' => 'to@example.test' ] );

		$post_id = $store::persist( $this->incoming_as( $event_class, 'from@example.test' ) );
		$store::persist(
			$this->incoming_as(
				$event_class,
				'to@example.test',
				[
					'previous_email' => 'from@example.test',
					'user_name'      => 'To Reader',
				]
			)
		);

		$this->assertSame( 'to@example.test', get_post_meta( $post_id, 'user_email', true ) );
		$this->assertSame( 'To Reader', get_post_meta( $post_id, 'user_name', true ) );
		$this->assertSame( $to, (int) get_post_field( 'post_author', $post_id ) );
	}

	/**
	 * The hub's event log tells a move apart from a resend.
	 */
	public function test_event_log_names_a_move() {
		$log_item = fn( $data, $log_class = Subscription_Changed_Log_Item::class ) => new $log_class(
			[
				'id'          => 1,
				'node'        => new Node( 0 ),
				'action_name' => 'newspack_node_subscription_changed',
				'data'        => wp_json_encode(
					$data + [
						'id'            => 42,
						'email'         => 'to@example.test',
						'status_before' => 'active',
						'status_after'  => 'active',
					]
				),
			]
		);

		$this->assertStringContainsString( 'moved from from@example.test to to@example.test', $log_item( [ 'previous_email' => 'from@example.test' ] )->get_summary() );
		$this->assertStringContainsString( 're-sent', $log_item( [] )->get_summary() );
		$this->assertStringContainsString( 'Order #42 moved from from@example.test to to@example.test', $log_item( [ 'previous_email' => 'from@example.test' ], Order_Changed_Log_Item::class )->get_summary() );
	}

	/**
	 * A move gives the new reader an account where they have none, as a new subscription
	 * would. A resend with an unchanged status and no previous reader doesn't.
	 */
	public function test_move_creates_the_new_readers_account() {
		$this->incoming( 'resent@example.test' )->process_in_node();
		$this->assertFalse( get_user_by( 'email', 'resent@example.test' ) );

		$this->incoming( 'moved-to@example.test', [ 'previous_email' => 'nobody-here@example.test' ] )->process_in_node();
		$user = get_user_by( 'email', 'moved-to@example.test' );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( 'active', $this->records( $user->ID )[42]['status'] ?? null );
	}
}
