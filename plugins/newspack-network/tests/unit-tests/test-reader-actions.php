<?php
/**
 * Class TestReaderActions
 *
 * @package Newspack_Network_Hub
 */

use Newspack\Abilities\Access_Abilities;
use Newspack\Abilities\Audit_Log;
use Newspack\Abilities\Reader_Abilities;
use Newspack\Abilities\Test_Ability;
use Newspack_Network\Crypto;
use Newspack_Network\Hub\Nodes;
use Newspack_Network\Hub\Reader_Actions;
use Newspack_Network\Incoming_Events\Order_Changed;
use Newspack_Network\Incoming_Events\Subscription_Changed;
use Newspack_Network\Node\Reader_Actions_Endpoint;
use Newspack_Network\Site_Role;

/**
 * Staff on the Hub act on a reader's records on a Node.
 *
 * The test site plays both parts: a request the Hub side makes is answered by the Node
 * endpoint in the same process, so each test covers what one sends and the other accepts.
 */
class TestReaderActions extends WP_UnitTestCase {

	const NODE_URL = 'http://93.184.216.34';

	/**
	 * The Node's ID on the Hub.
	 *
	 * @var int
	 */
	private $site_id;

	/**
	 * Calls the abilities received, as [ name, input, current user ].
	 *
	 * @var array
	 */
	private $calls = [];

	/**
	 * The last request sent to the Node.
	 *
	 * @var array|null
	 */
	private $sent = null;

	/**
	 * Answers the Hub gets in place of the Node's, if set.
	 *
	 * @var array|WP_Error|null
	 */
	private $answer = null;

	/**
	 * What the abilities return, or a function that returns it.
	 *
	 * @var mixed
	 */
	private $result = [ 'done' => true ];

	/**
	 * Link one Node, register the abilities and sign in as staff.
	 */
	public function set_up() {
		parent::set_up();
		foreach ( [ 'class-newspack-abilities', 'wc-order-functions', 'wcs-functions', 'class-newspack-network-test-comp-order' ] as $mock ) {
			require_once dirname( __DIR__ ) . "/mocks/$mock.php";
		}
		Audit_Log::$results       = [];
		Test_Ability::$refundable = 25.0;

		$secret_key    = Crypto::generate_secret_key();
		$this->site_id = self::factory()->post->create(
			[
				'post_type'  => Nodes::POST_TYPE_SLUG,
				'post_title' => 'Valley News',
			]
		);
		update_post_meta( $this->site_id, 'node-url', self::NODE_URL );
		update_post_meta( $this->site_id, 'secret-key', $secret_key );
		update_option( Site_Role::OPTION_NAME, Site_Role::HUB_ROLE );
		update_option( 'newspack_node_secret_key', $secret_key );

		$this->register_ability( 'newspack/refund-order', true );
		$this->register_ability( 'newspack/grant-access', false );
		add_filter( 'pre_http_request', [ $this, 'answer_as_node' ], 10, 3 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Remove the abilities.
	 */
	public function tear_down() {
		wp_unregister_ability( 'newspack/refund-order' );
		wp_unregister_ability( 'newspack/grant-access' );
		unset( $GLOBALS['newspack_network_test_group'], $GLOBALS['newspack_network_test_orders'] );
		parent::tear_down();
	}

	/**
	 * Register an ability that records its calls and needs an administrator.
	 *
	 * @param string $name        Ability name.
	 * @param bool   $moves_money Whether it needs an approval.
	 */
	private function register_ability( $name, $moves_money ) {
		global $wp_current_filter;
		wp_get_abilities();
		$wp_current_filter[] = 'wp_abilities_api_categories_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( ! wp_has_ability_category( 'newspack-readers' ) ) {
			wp_register_ability_category(
				'newspack-readers',
				[
					'label'       => 'Readers',
					'description' => 'Readers',
				]
			);
		}
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_register_ability(
			$name,
			[
				'label'               => $name,
				'description'         => $name,
				'category'            => 'newspack-readers',
				'ability_class'       => Test_Ability::class,
				'input_schema'        => [ 'type' => 'object' ],
				'permission_callback' => fn() => current_user_can( 'manage_options' ),
				'execute_callback'    => function ( $input ) use ( $name ) {
					$this->calls[] = [ $name, $input, get_current_user_id() ];
					return $this->result instanceof Closure ? ( $this->result )() : $this->result;
				},
				'meta'                => [ 'newspack' => [ 'needs_approval' => $moves_money ] ],
			]
		);
		array_pop( $wp_current_filter );
		array_pop( $wp_current_filter );
	}

	/**
	 * Answer the Hub's request with the Node endpoint, run with no one signed in.
	 *
	 * @param false|array $preempt Preempt value.
	 * @param array       $args    Request args.
	 * @param string      $url     Request URL.
	 * @return array|WP_Error
	 */
	public function answer_as_node( $preempt, $args, $url ) {
		$this->sent = [
			'url'  => $url,
			'args' => $args,
		];
		if ( null !== $this->answer ) {
			return $this->answer;
		}
		$hub_user = get_current_user_id();
		wp_set_current_user( 0 );
		$response = $this->deliver( json_decode( $args['body'], true ) );
		$this->assertSame( 0, get_current_user_id(), 'The Node must not stay signed in as the operator.' );
		wp_set_current_user( $hub_user );
		return self::http_response( $response->get_status(), $response->get_data() );
	}

	/**
	 * Pass a request body to the Node endpoint.
	 *
	 * @param array $body The request body.
	 * @return WP_REST_Response
	 */
	private function deliver( $body ) {
		$request = new WP_REST_Request( 'POST', '/newspack-network/v1' . Reader_Actions_Endpoint::ROUTE );
		$request->set_body_params( $body );
		$response = Reader_Actions_Endpoint::handle( $request );
		return is_wp_error( $response ) ? rest_convert_error_to_response( $response ) : $response;
	}

	/**
	 * Build an HTTP response.
	 *
	 * @param int   $code Status code.
	 * @param mixed $body Body, sent as JSON.
	 * @return array
	 */
	private static function http_response( $code, $body ) {
		return [
			'headers'  => [],
			'body'     => wp_json_encode( $body ),
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'  => [],
		];
	}

	/**
	 * A refund runs on the Node as the operator's account there, once per key, and only
	 * while it would still do what the operator saw.
	 */
	public function test_refund_runs_once_as_previewed() {
		$input       = [ 'order_id' => 7 ];
		$expectation = Reader_Actions::preview( $this->site_id, 'newspack/refund-order', $input );
		$this->assertEquals(
			[
				'order_id' => 7,
				'amount'   => 25,
			],
			$expectation
		);
		$this->assertSame( [], $this->calls, 'A preview runs nothing.' );

		$confirmed = [
			'idempotency_key' => 'click-1',
			'expectation'     => $expectation,
		];
		$this->assertSame( [ 'done' => true ], Reader_Actions::run( $this->site_id, 'newspack/refund-order', $input, $confirmed ) );
		$this->assertSame( [ [ 'newspack/refund-order', $input, get_current_user_id() ] ], $this->calls );

		// The refund used up the amount. A repeat of the same click still gets its result.
		Test_Ability::$refundable = 0.0;
		$this->assertSame( [ 'done' => true ], Reader_Actions::run( $this->site_id, 'newspack/refund-order', $input, $confirmed ) );
		$this->assertCount( 1, $this->calls );

		// A new click that saw the old amount does not run.
		$confirmed['idempotency_key'] = 'click-2';
		$this->assertSame( 'newspack_network_expectation_changed', Reader_Actions::run( $this->site_id, 'newspack/refund-order', $input, $confirmed )->get_error_code() );
		$this->assertCount( 1, $this->calls );
	}

	/**
	 * A reader is found on the Node by email. The Hub's own ID for them is dropped, since
	 * it can belong to someone else there.
	 */
	public function test_reader_is_named_by_email() {
		$reader_id = self::factory()->user->create( [ 'user_email' => 'reader@example.com' ] );
		$input     = [
			'method'  => 'complimentary',
			'user_id' => 999999,
		];
		Reader_Actions::run( $this->site_id, 'newspack/grant-access', $input, [ 'reader' => 'reader@example.com' ] );
		$this->assertSame( $reader_id, $this->calls[0][1]['user_id'] );

		$unknown = Reader_Actions::run( $this->site_id, 'newspack/grant-access', $input, [ 'reader' => 'nobody@example.com' ] );
		$this->assertSame( 'newspack_network_reader_not_found', $unknown->get_error_code() );
		$this->assertCount( 1, $this->calls );

		Reader_Actions::run( $this->site_id, 'newspack/grant-access', $input );
		$this->assertSame( [ 'method' => 'complimentary' ], $this->calls[1][1] );
	}

	/**
	 * Being staff on the Hub gives no rights on the Node: the operator needs an account
	 * there with the capability. The error names the site.
	 */
	public function test_operator_needs_their_own_rights_on_the_node() {
		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber );
		$this->assertWPError( Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] ) );
		$forbidden = Reader_Actions::preview( $this->site_id, 'newspack/refund-order', [ 'order_id' => 7 ] );
		$this->assertSame( 'newspack_network_forbidden', $forbidden->get_error_code() );

		wp_set_current_user( 0 );
		$no_account = Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] );
		$this->assertSame( 'newspack_network_operator_not_found', $no_account->get_error_code() );
		$this->assertStringStartsWith( 'Valley News: ', $no_account->get_error_message() );
		$this->assertSame( [], $this->calls );
	}

	/**
	 * Only the listed abilities are reachable.
	 */
	public function test_other_abilities_are_refused() {
		$refused = Reader_Actions::run( $this->site_id, 'core/get-site-info', [] );
		$this->assertSame( 'newspack_network_ability_not_allowed', $refused->get_error_code() );
	}

	/**
	 * A message is accepted once, while fresh, for this endpoint, and unaltered.
	 */
	public function test_message_authentication() {
		$secret_key = get_option( 'newspack_node_secret_key' );
		$seal       = function ( $overrides, $key ) {
			$nonce   = Crypto::generate_nonce();
			$message = array_merge(
				[
					'endpoint_id' => Reader_Actions_Endpoint::ENDPOINT_ID,
					'timestamp'   => time(),
					'operation'   => Reader_Actions_Endpoint::OPERATION_COMPLIMENTARY_PRODUCTS,
				],
				$overrides
			);
			return [
				'message' => Crypto::encrypt_message( wp_json_encode( $message ), $key, $nonce ),
				'nonce'   => $nonce,
			];
		};

		$valid = $seal( [], $secret_key );
		$this->assertSame( 200, $this->deliver( $valid )->get_status() );
		$this->assertSame( 401, $this->deliver( $valid )->get_status(), 'A repeat is refused.' );
		$this->assertSame( 401, $this->deliver( $seal( [ 'timestamp' => time() - 120 ], $secret_key ) )->get_status() );
		$this->assertSame( 401, $this->deliver( $seal( [ 'timestamp' => time() + 120 ], $secret_key ) )->get_status() );
		$this->assertSame( 401, $this->deliver( $seal( [ 'endpoint_id' => 'info' ], $secret_key ) )->get_status() );
		$this->assertSame( 401, $this->deliver( $seal( [], Crypto::generate_secret_key() ) )->get_status() );
		$this->assertSame( 401, $this->deliver( [] )->get_status() );
	}

	/**
	 * The Hub's copy of a record is current as soon as the action returns, and an action
	 * that fails half way still reports what it changed.
	 */
	public function test_hub_copies_follow_the_action() {
		$this->receive_subscription( 55, 'active' );
		$subscription = new class( 55, 'active' ) extends Newspack_Network_Test_Comp_Order {
			/**
			 * The reader's email.
			 */
			public function get_billing_email() {
				return 'reader@example.com';
			}
		};
		$GLOBALS['newspack_network_test_group']['subscriptions'][55] = $subscription;

		$act = function ( $new_status, $result ) use ( $subscription ) {
			$this->result = function () use ( $subscription, $new_status, $result ) {
				$old_status           = $subscription->status;
				$subscription->status = $new_status;
				do_action( 'woocommerce_subscription_status_changed', 55, $old_status, $new_status, $subscription );
				return $result;
			};
			return Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] );
		};

		$this->assertSame( [], $act( 'cancelled', [] ) );
		$this->assertSame( 'cancelled', Reader_Actions::get_records( 'reader@example.com' )['subscriptions'][0]['status'] );

		$this->assertWPError( $act( 'expired', new WP_Error( 'failed', 'Failed.' ) ) );
		$this->assertSame( 'expired', Reader_Actions::get_records( 'reader@example.com' )['subscriptions'][0]['status'] );
	}

	/**
	 * An error for a key already on record keeps its code and gains the list of changed
	 * records, by which callers tell the action's own answer from a failed request.
	 */
	public function test_an_error_for_a_known_key_carries_the_changed_records() {
		$code = 'newspack_abilities_call_crashed';
		Audit_Log::$results['key-1'] = new WP_Error( $code, 'The site stopped.', [ 'status' => 409 ] );

		$answer = Reader_Actions::run( $this->site_id, 'newspack/refund-order', [ 'order_id' => 7 ], [ 'idempotency_key' => 'key-1' ] );

		$this->assertSame( $code, $answer->get_error_code() );
		$this->assertSame(
			[
				'orders'        => [],
				'subscriptions' => [],
			],
			$answer->get_error_data()['changed']
		);
		$this->assertSame( [], $this->calls );
	}

	/**
	 * A reader's groups, orders and donation totals come from the Node itself, with links to
	 * its records. No one has to be signed in on either site.
	 */
	public function test_reader_details() {
		$email = 'reader@example.com';
		$order = [
			'order_id' => 70,
			'status'   => 'failed',
			'total'    => 10.5,
			'refunded' => 0.0,
			'currency' => 'USD',
		];
		$total = [
			'currency' => 'USD',
			'paid'     => 25.0,
			'refunded' => 5.0,
		];

		Reader_Abilities::$orders = [
			'orders'          => [ $order ],
			'donation_totals' => [ 'by_currency' => [ $total ] ],
		];
		Access_Abilities::$access = [
			'groups' => [
				[
					'subscription_id' => 55,
					'status'          => 'active',
					'role'            => 'member',
				],
			],
		];
		$GLOBALS['newspack_network_test_group']['subscriptions'][55] = new class() {
			/**
			 * The group's products.
			 */
			public function get_items() {
				return [
					new class() {
						/**
						 * Product name.
						 */
						public function get_name() {
							return 'Newsroom plan';
						}
					},
				];
			}
		};
		wp_set_current_user( 0 );

		$details = Reader_Actions::get_details( $this->site_id, $email );
		$this->assertSame( $email, Reader_Abilities::$asked['email'] );
		$this->assertEquals( [ $order + [ 'edit_url' => self::NODE_URL . '/wp-admin/post.php?post=70&action=edit' ] ], $details['orders'] );
		$this->assertEquals( [ $total ], $details['donation_totals'] );
		$this->assertSame(
			[
				[
					'subscription_id' => 55,
					'status'          => 'active',
					'role'            => 'member',
					'products'        => [ 'Newsroom plan' ],
					'edit_url'        => self::NODE_URL . '/wp-admin/post.php?post=55&action=edit',
				],
			],
			$details['groups']
		);
		$this->assertSame( Reader_Actions::LOOKUP_TIMEOUT, $this->sent['args']['timeout'] );

		// A guest has orders but no account, so no groups.
		Access_Abilities::$access = new WP_Error( 'newspack_reader_not_found', 'No reader account matches.' );
		$of_guest                 = Reader_Actions::get_details( $this->site_id, $email );
		$this->assertSame( [ [], $details['orders'] ], [ $of_guest['groups'], $of_guest['orders'] ] );

		// What the Node can't look up is an error, never an empty list.
		Reader_Abilities::$orders = new WP_Error( 'newspack_reader_not_found', 'No reader account matches.' );
		$this->assertWPError( Reader_Actions::get_details( $this->site_id, $email ) );
	}

	/**
	 * When the Node gives no usable answer, the error says whether something may have run.
	 */
	public function test_unusable_answers() {
		$this->answer = new WP_Error( 'http_request_failed', 'Timed out.' );
		$this->assertSame( 'newspack_network_no_answer', Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] )->get_error_code() );

		$this->answer = self::http_response(
			404,
			[
				'code'    => 'rest_no_route',
				'message' => 'No route.',
			]
		);
		$this->assertSame( 'newspack_network_node_outdated', Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] )->get_error_code() );

		$this->answer = self::http_response( 301, '' );
		$this->assertSame( 'newspack_network_node_redirects', Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] )->get_error_code() );
		$this->assertSame( 0, $this->sent['args']['redirection'], 'A request that can move money never follows a redirect.' );

		// WordPress reports a crash this way, and the crash can come after the refund.
		$server_error = fn( $code ) => self::http_response(
			500,
			[
				'code'    => $code,
				'message' => 'Error.',
			]
		);
		$this->answer = $server_error( 'internal_server_error' );
		$this->assertSame( 'newspack_network_no_answer', Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] )->get_error_code() );
		$this->answer = $server_error( 'newspack_abilities_audit_unavailable' );
		$this->assertSame( 'newspack_abilities_audit_unavailable', Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] )->get_error_code() );

		$this->sent = null;
		update_post_meta( $this->site_id, 'node-url', 'http://10.0.0.1' );
		$this->assertSame( 'newspack_network_unsafe_peer_url', Reader_Actions::run( $this->site_id, 'newspack/grant-access', [] )->get_error_code() );
		$this->assertNull( $this->sent );
	}

	/**
	 * A reader's records come from every Node, labeled with it, without the Hub's own.
	 */
	public function test_records_are_the_nodes_only() {
		$this->receive_subscription( 55, 'active' );
		$order = [
			'id'            => 70,
			'email'         => 'reader@example.com',
			'status_before' => 'pending',
			'status_after'  => 'completed',
			'total'         => '10.00',
			'currency'      => 'USD',
			'date_created'  => '2026-11-09T20:00:00',
		];
		( new Order_Changed( self::NODE_URL, $order, time() ) )->always_process_in_hub();
		( new Order_Changed( get_bloginfo( 'url' ), array_merge( $order, [ 'id' => 71 ] ), time() ) )->always_process_in_hub();

		$records = Reader_Actions::get_records( 'reader@example.com' );
		$this->assertSame(
			[
				[
					'site_id'       => $this->site_id,
					'id'            => 70,
					'status'        => 'completed',
					'total'         => '10.00',
					'currency'      => 'USD',
					'complimentary' => false,
					'edit_url'      => self::NODE_URL . '/wp-admin/post.php?post=70&action=edit',
					'date'          => '2026-11-09T20:00:00',
				],
			],
			$records['orders']
		);
		$this->assertSame( [ 55, 'active', 'month', 1, 'Digital' ], [ $records['subscriptions'][0]['id'], $records['subscriptions'][0]['status'], $records['subscriptions'][0]['billing_period'], $records['subscriptions'][0]['billing_interval'], $records['subscriptions'][0]['products'][0]['name'] ] );

		delete_option( Site_Role::OPTION_NAME );
		$this->assertSame( [], Reader_Actions::get_sites() );
		$this->assertSame( [], Reader_Actions::get_records( 'reader@example.com' )['orders'] );
	}

	/**
	 * Each Node's newest orders are listed, in whatever order the Hub received them. One
	 * Node's orders don't push out another's.
	 */
	public function test_newest_orders_of_each_node() {
		$other_url  = 'http://93.184.216.35';
		$other_site = self::factory()->post->create( [ 'post_type' => Nodes::POST_TYPE_SLUG ] );
		update_post_meta( $other_site, 'node-url', $other_url );
		$receive = fn( $url, $id, $date ) => ( new Order_Changed(
			$url,
			[
				'id'            => $id,
				'email'         => 'reader@example.com',
				'status_before' => '',
				'status_after'  => 'completed',
				'date_created'  => $date,
			],
			time()
		) )->always_process_in_hub();

		$receive( $other_url, 5, '2025-01-01T00:00:00' );
		$receive( self::NODE_URL, 73, '2026-03-01T00:00:00' );
		$receive( self::NODE_URL, 72, '2026-02-01T00:00:00' );
		$receive( self::NODE_URL, 71, '2026-01-01T00:00:00' );
		$receive( self::NODE_URL, 74, null );

		$this->assertSame( [ 73, 72, 5 ], array_column( Reader_Actions::get_records( 'reader@example.com', 2 )['orders'], 'id' ) );
	}

	/**
	 * Data of a subscription event.
	 *
	 * @param int    $id     Subscription ID on the Node.
	 * @param string $status Its status.
	 * @param string $before Its status before.
	 * @return array
	 */
	private function subscription_data( $id, $status, $before = 'pending' ) {
		return [
			'id'               => $id,
			'email'            => 'reader@example.com',
			'status_before'    => $before,
			'status_after'     => $status,
			'total'            => '10.00',
			'currency'         => 'USD',
			'billing_period'   => 'month',
			'billing_interval' => 1,
			'products'         => [
				3 => [
					'id'   => 3,
					'name' => 'Digital',
				],
			],
		];
	}

	/**
	 * Have the Hub process a subscription event from the Node.
	 *
	 * @param int    $id     Subscription ID on the Node.
	 * @param string $status Its status.
	 */
	private function receive_subscription( $id, $status ) {
		( new Subscription_Changed( self::NODE_URL, $this->subscription_data( $id, $status ), time() - 60 ) )->always_process_in_hub();
	}
}
