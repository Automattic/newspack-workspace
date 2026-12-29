<?php
/**
 * Tests for a group owner who manages the group without holding a seat.
 *
 * @package Newspack\Tests
 * @group WooCommerce_Subscriptions_Integration
 */

use Newspack\Access_Rules;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_API;
use Newspack\Group_Subscription_Invite;
use Newspack\Group_Subscription_MyAccount;
use Newspack\Group_Subscription_Settings;
use Newspack\My_Account_Flash_Notice;

/**
 * Test the owner's seat: counting, access, and who may change it.
 *
 * @group WooCommerce_Subscriptions_Integration
 */
class Test_Group_Subscription_Owner_Seat extends WP_UnitTestCase {

	/**
	 * The group's owner.
	 *
	 * @var int
	 */
	private $owner_id;

	/**
	 * A group with three seats, held by the owner only.
	 *
	 * @var WC_Subscription
	 */
	private $group;

	/**
	 * Include WC and filter_input mocks.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 4 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 4 ) . '/mocks/filter-input-mock.php';
	}

	/**
	 * Create the group.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database;
		$subscriptions_database = [];
		Group_Subscription::reset_cache();
		$this->owner_id = $this->create_reader();
		$this->group    = wcs_create_subscription(
			[
				'customer_id'    => $this->owner_id,
				'status'         => 'active',
				'billing_period' => 'month',
			]
		);
		$prefix         = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$this->group->update_meta_data( $prefix . 'enabled', 'yes' );
		$this->group->update_meta_data( $prefix . 'limit', 3 );
	}

	/**
	 * Reset state between tests.
	 */
	public function tear_down() {
		global $subscriptions_database;
		$subscriptions_database = [];
		Group_Subscription::reset_cache();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create a reader.
	 *
	 * @return int User ID.
	 */
	private function create_reader(): int {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $user_id, '_newspack_reader', true );
		return $user_id;
	}

	/**
	 * Post the My Account seat form.
	 *
	 * @param string $seat 'take' or 'give_up'.
	 * @return string The notice it leaves for the owner.
	 * @throws \Exception Re-throws anything other than the redirect interception.
	 */
	private function post_seat_form( string $seat ): string {
		$request_method = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$_POST = [
			'subscription_id' => (string) $this->group->get_id(),
			'seat'            => $seat,
			'_wpnonce'        => wp_create_nonce( Group_Subscription_MyAccount::SET_OWNER_SEAT_NONCE_ACTION ),
		];
		$_REQUEST                  = $_POST;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$location                  = '';
		$capture                   = function ( $url ) use ( &$location ) {
			$location = $url;
			throw new \Exception( 'redirected' );
		};
		$allow_host                = fn( $hosts ) => array_merge( $hosts, [ 'example.com' ] );
		add_filter( 'wp_redirect', $capture );
		add_filter( 'allowed_redirect_hosts', $allow_host );
		try {
			Group_Subscription_MyAccount::handle_set_owner_seat();
		} catch ( \Exception $e ) {
			if ( 'redirected' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			remove_filter( 'wp_redirect', $capture );
			remove_filter( 'allowed_redirect_hosts', $allow_host );
			$_POST    = [];
			$_REQUEST = [];
			if ( null === $request_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $request_method;
			}
		}
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$read_notices = new \ReflectionProperty( My_Account_Flash_Notice::class, 'read' );
		$read_notices->setAccessible( true );
		$read_notices->setValue( null, [] );
		$_GET   = $query;
		$notice = My_Account_Flash_Notice::get_current();
		$_GET   = [];
		return $notice['message'] ?? '';
	}

	/**
	 * The owner holds one of the seats until they give it up. Then every seat is for
	 * members, and the owner still manages the group.
	 */
	public function test_giving_up_the_seat_frees_it_for_a_member() {
		$this->assertSame( 1, Group_Subscription::get_member_count( $this->group ) );
		$this->assertSame( 2, Group_Subscription::get_member_seat_limit( $this->group ) );

		$this->assertTrue( Group_Subscription::set_owner_seat( $this->group, false ) );

		$this->assertSame( 0, Group_Subscription::get_member_count( $this->group ) );
		$this->assertSame( 3, Group_Subscription::get_member_seat_limit( $this->group ) );
		$members = [ $this->create_reader(), $this->create_reader(), $this->create_reader() ];
		$this->assertNotWPError( Group_Subscription::update_members( $this->group, $members ) );
		$this->assertSame( 3, Group_Subscription::get_member_count( $this->group ) );
		$this->assertTrue( Group_Subscription::user_is_manager( $this->owner_id, $this->group ) );
	}

	/**
	 * An owner with no seat can't read through the group, but keeps the access that
	 * their other subscriptions give.
	 */
	public function test_owner_without_a_seat_has_no_access_through_the_group() {
		$this->assertSame( [ $this->group->get_id() ], Access_Rules::get_active_subscription_ids( $this->owner_id, [] ) );

		Group_Subscription::set_owner_seat( $this->group, false );
		$this->assertFalse( Access_Rules::has_active_subscription( $this->owner_id, [] ) );
		$this->assertSame( [], Group_Subscription::get_group_ids_for_user( $this->owner_id ) );

		$own_subscription = wcs_create_subscription(
			[
				'customer_id'    => $this->owner_id,
				'status'         => 'active',
				'billing_period' => 'month',
			]
		);
		$this->assertSame( [ $own_subscription->get_id() ], Access_Rules::get_active_subscription_ids( $this->owner_id, [], false, 1 ) );
	}

	/**
	 * A subscription that stops being a group is its owner's own again, and each switch
	 * is announced, so what is stored about the owner follows.
	 */
	public function test_owner_reads_again_when_the_group_is_turned_off() {
		Group_Subscription::set_owner_seat( $this->group, false );
		$announced = [];
		add_action(
			'newspack_group_subscription_owner_seat_changed',
			function ( $subscription, $owner_id, $holds_seat ) use ( &$announced ) {
				$announced[] = [ $owner_id, $holds_seat ];
			},
			10,
			3
		);

		Group_Subscription_Settings::update_subscription_settings( $this->group, [ 'enabled' => false ] );
		$this->assertTrue( Access_Rules::has_active_subscription( $this->owner_id, [] ) );

		Group_Subscription_Settings::update_subscription_settings( $this->group, [ 'enabled' => true ] );
		$this->assertFalse( Access_Rules::has_active_subscription( $this->owner_id, [] ) );
		$this->assertSame( [ [ $this->owner_id, true ], [ $this->owner_id, false ] ], $announced );
	}

	/**
	 * The owner can take a seat back only while one is free, and a pending invitation holds one.
	 */
	public function test_taking_a_seat_needs_a_free_one() {
		Group_Subscription::set_owner_seat( $this->group, false );
		Group_Subscription::update_members( $this->group, [ $this->create_reader(), $this->create_reader() ] );
		Group_Subscription_Invite::generate_invite( $this->group, 'invited@example.com', false );

		$refused = Group_Subscription::set_owner_seat( $this->group, true );
		$this->assertWPError( $refused );
		$this->assertSame( 409, $refused->get_error_data()['status'] );
		$this->assertTrue( Group_Subscription::is_seatless_owner( $this->owner_id, $this->group ) );

		Group_Subscription_Invite::cancel_invite( $this->group, 'invited@example.com' );
		$this->assertTrue( Group_Subscription::set_owner_seat( $this->group, true ) );
		$this->assertTrue( Access_Rules::has_active_subscription( $this->owner_id, [] ) );
	}

	/**
	 * An owner with no seat leaves the group when it changes hands, and frees none for
	 * the new owner, who holds a seat like any other owner.
	 */
	public function test_change_of_owner_does_not_seat_the_previous_owner() {
		Group_Subscription::set_owner_seat( $this->group, false );
		$members = [ $this->create_reader(), $this->create_reader(), $this->create_reader() ];
		Group_Subscription::update_members( $this->group, $members );

		$this->assertWPError( Group_Subscription::change_owner( $this->group, $this->create_reader() ), 'A reader from outside needs a free seat.' );
		$this->assertTrue( Group_Subscription::change_owner( $this->group, $members[0] ) );

		$this->assertFalse( Access_Rules::has_active_subscription( $this->owner_id, [] ) );
		$this->assertFalse( Group_Subscription::is_seatless_owner( $members[0], $this->group ) );
		$this->assertSame( 3, Group_Subscription::get_member_count( $this->group ) );
	}

	/**
	 * The My Account form belongs to the owner: a manager can't use it.
	 */
	public function test_only_the_owner_can_use_the_my_account_form() {
		$manager_id = $this->create_reader();
		Group_Subscription::update_members( $this->group, [ $manager_id ] );
		Group_Subscription::add_manager( $this->group, $manager_id );

		wp_set_current_user( $manager_id );
		$this->assertStringContainsString( 'Only the owner', $this->post_seat_form( 'give_up' ) );
		$this->assertFalse( Group_Subscription::is_seatless_owner( $this->owner_id, $this->group ) );

		wp_set_current_user( $this->owner_id );
		$this->post_seat_form( 'unknown' );
		$this->assertFalse( Group_Subscription::is_seatless_owner( $this->owner_id, $this->group ) );

		$this->post_seat_form( 'give_up' );
		$this->assertTrue( Group_Subscription::is_seatless_owner( $this->owner_id, $this->group ) );

		$this->post_seat_form( 'take' );
		$this->assertFalse( Group_Subscription::is_seatless_owner( $this->owner_id, $this->group ) );
	}

	/**
	 * An owner refused a seat in a full group reads what they can do about it.
	 */
	public function test_owner_is_told_how_to_free_a_seat() {
		Group_Subscription::set_owner_seat( $this->group, false );
		Group_Subscription::update_members( $this->group, [ $this->create_reader(), $this->create_reader(), $this->create_reader() ] );

		wp_set_current_user( $this->owner_id );
		$this->assertStringContainsString( 'Remove a member to free a seat.', $this->post_seat_form( 'take' ) );
		$this->assertTrue( Group_Subscription::is_seatless_owner( $this->owner_id, $this->group ) );
	}

	/**
	 * Staff change the seat over REST; the owner's own route is the My Account form.
	 */
	public function test_rest_route_is_for_staff() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( 'POST', '/' . Group_Subscription_API::NAMESPACE . '/owner-seat' );
		$request->set_param( 'subscription_id', $this->group->get_id() );
		$request->set_param( 'holds_seat', 'false' );

		wp_set_current_user( $this->owner_id );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );

		$staff_id = $this->create_reader();
		get_user_by( 'id', $staff_id )->add_cap( 'manage_woocommerce' );
		wp_set_current_user( $staff_id );
		$this->assertSame( [ 'ownerHoldsSeat' => false ], rest_get_server()->dispatch( $request )->get_data() );
		$this->assertTrue( Group_Subscription::is_seatless_owner( $this->owner_id, $this->group ) );
	}
}
