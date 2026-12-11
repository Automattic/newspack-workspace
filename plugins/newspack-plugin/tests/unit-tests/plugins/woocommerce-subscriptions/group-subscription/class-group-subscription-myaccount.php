<?php
/**
 * Tests for Group_Subscription_MyAccount My Account integration.
 *
 * @package Newspack\Tests
 * @group group-subscription-myaccount
 */

use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Invite;
use Newspack\Group_Subscription_MyAccount;
use Newspack\Group_Subscription_Settings;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file intentionally mixes stub functions with test class.

// Stub is_account_page() so we can control it in tests.
// The real function is provided by WooCommerce and absent in the test environment.
if ( ! function_exists( 'is_account_page' ) ) {
	/**
	 * Stub for WooCommerce is_account_page().
	 *
	 * @return bool
	 */
	function is_account_page() {
		return $GLOBALS['newspack_test_is_account_page'] ?? false;
	}
}

// Stub wc_get_endpoint_url() used by get_manage_members_url().
if ( ! function_exists( 'wc_get_endpoint_url' ) ) {
	/**
	 * Stub for WooCommerce wc_get_endpoint_url().
	 *
	 * @param string $endpoint  The endpoint slug.
	 * @param string $value     Optional endpoint value.
	 * @param string $permalink Optional base permalink.
	 * @return string
	 */
	function wc_get_endpoint_url( $endpoint, $value = '', $permalink = '' ) {
		return $permalink . $endpoint . '/' . $value;
	}
}

// Stub wc_get_page_permalink() used by get_manage_members_url().
if ( ! function_exists( 'wc_get_page_permalink' ) ) {
	/**
	 * Stub for WooCommerce wc_get_page_permalink().
	 *
	 * @param string $page The page slug.
	 * @return string
	 */
	function wc_get_page_permalink( $page ) {
		return 'https://example.com/my-account/';
	}
}

/**
 * Test Group_Subscription_MyAccount My Account integration.
 *
 * PHPUnit reads @group from the class docblock, not the file's, so the group the
 * file header advertises has to be repeated here to actually take effect.
 *
 * @group group-subscription-myaccount
 */
class Test_Group_Subscription_MyAccount extends WP_UnitTestCase {

	/**
	 * User IDs tracked for teardown.
	 *
	 * @var int[]
	 */
	protected $user_ids = [];

	/**
	 * Set up: simulate being on the account page.
	 */
	public function set_up() {
		parent::set_up();
		global $products_database;
		$products_database                        = [];
		$GLOBALS['newspack_test_is_account_page'] = true;
	}

	/**
	 * Tear down: reset globals and subscriptions DB.
	 */
	public function tear_down() {
		global $subscriptions_database, $products_database, $wcs_mock_item_switchable;
		$subscriptions_database   = [];
		$products_database        = [];
		$wcs_mock_item_switchable = null;

		unset( $GLOBALS['newspack_test_is_account_page'] );

		foreach ( $this->user_ids as $user_id ) {
			wp_delete_user( $user_id );
		}
		$this->user_ids = [];

		wp_set_current_user( 0 );
		parent::tear_down();
	}

	// ---- Helpers ----

	/**
	 * Create a reader user.
	 *
	 * @param string $email Optional email address.
	 * @return int User ID.
	 */
	private function create_reader_user( string $email = '' ): int {
		if ( ! $email ) {
			$email = 'reader-' . wp_generate_password( 6, false ) . '@test.com';
		}
		$user_id = wp_insert_user(
			[
				'user_login' => 'reader-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => $email,
				'role'       => 'subscriber',
			]
		);
		if ( ! is_wp_error( $user_id ) ) {
			update_user_meta( $user_id, '_newspack_reader', true );
			$this->user_ids[] = $user_id;
		}
		return $user_id;
	}

	/**
	 * Create a group subscription owned by $customer_id.
	 *
	 * @param int $customer_id The customer/owner user ID.
	 * @return WC_Subscription
	 */
	private function create_group_subscription( int $customer_id ): WC_Subscription {
		$sub = wcs_create_subscription(
			[
				'customer_id'    => $customer_id,
				'status'         => 'active',
				'billing_period' => 'month',
			]
		);
		$sub->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		return $sub;
	}

	/**
	 * Create a regular (non-group) subscription owned by $customer_id.
	 *
	 * @param int $customer_id The customer/owner user ID.
	 * @return WC_Subscription
	 */
	private function create_regular_subscription( int $customer_id ): WC_Subscription {
		return wcs_create_subscription(
			[
				'customer_id'    => $customer_id,
				'status'         => 'active',
				'billing_period' => 'month',
			]
		);
	}

	/**
	 * Add $member_id as a member of $subscription.
	 *
	 * @param int             $member_id    The user ID to add as a member.
	 * @param WC_Subscription $subscription The group subscription.
	 */
	private function add_member( int $member_id, WC_Subscription $subscription ): void {
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
	}

	// ---- inject_member_group_subscriptions tests ----

	/**
	 * Group subscriptions the user is a member of are injected into the list.
	 */
	public function test_inject_member_group_subscriptions_adds_group_sub() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );
		// Injection only augments the current viewer's own account.
		wp_set_current_user( $member_id );

		// Start with an empty list (member has no owned subscriptions).
		$result = Group_Subscription_MyAccount::inject_member_group_subscriptions( [], $member_id );

		$this->assertArrayHasKey(
			$group_sub->get_id(),
			$result,
			'Group subscription should be injected for the member'
		);
	}

	/**
	 * A subscription already in the list is not duplicated when the member is injected.
	 */
	public function test_inject_does_not_duplicate_existing_subscription() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );
		wp_set_current_user( $member_id );

		// Pre-populate $existing with the group sub — simulates the sub already being present.
		$existing = [ $group_sub->get_id() => $group_sub ];
		$result   = Group_Subscription_MyAccount::inject_member_group_subscriptions( $existing, $member_id );

		$this->assertCount( 1, $result, 'Should not duplicate subscription already in list.' );
	}

	/**
	 * Injection is skipped when not on an account page.
	 */
	public function test_inject_skipped_when_not_on_account_page() {
		$GLOBALS['newspack_test_is_account_page'] = false;

		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );

		$result = Group_Subscription_MyAccount::inject_member_group_subscriptions( [], $member_id );

		$this->assertEmpty( $result, 'Should not inject when not on account page' );
	}

	/**
	 * Trashed group subscriptions are excluded.
	 */
	public function test_inject_excludes_trashed_subscriptions() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();

		// Create a trashed group subscription.
		$trashed_sub = wcs_create_subscription(
			[
				'customer_id'    => $owner_id,
				'status'         => 'trash',
				'billing_period' => 'month',
			]
		);
		$trashed_sub->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$this->add_member( $member_id, $trashed_sub );
		wp_set_current_user( $member_id );

		$result = Group_Subscription_MyAccount::inject_member_group_subscriptions( [], $member_id );

		$this->assertArrayNotHasKey(
			$trashed_sub->get_id(),
			$result,
			'Trashed subscription should not be injected'
		);
	}

	/**
	 * Injection is skipped on the legacy/core My Account UI, where the member-safe
	 * templates that hide the owner's billing details are not active.
	 */
	public function test_inject_skipped_on_legacy_my_account_ui() {
		$legacy = fn() => '0.0.0';
		add_filter( 'newspack_my_account_version', $legacy );

		try {
			$owner_id  = $this->create_reader_user();
			$member_id = $this->create_reader_user();
			$group_sub = $this->create_group_subscription( $owner_id );
			$this->add_member( $member_id, $group_sub );
			wp_set_current_user( $member_id );

			$result = Group_Subscription_MyAccount::inject_member_group_subscriptions( [], $member_id );
		} finally {
			remove_filter( 'newspack_my_account_version', $legacy );
		}

		$this->assertEmpty( $result, 'Should not inject on the legacy My Account UI' );
	}

	/**
	 * Regression (NPPM-3021): injection only augments the *current viewer's* own account.
	 *
	 * A wcs_get_users_subscriptions( $other_user ) call that runs in an account-page
	 * request (an admin view, a cross-user read, or a contact sync) must return only the
	 * subscriptions that user actually owns — never a group sub they are merely a member of.
	 */
	public function test_inject_skipped_for_non_current_user() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$viewer_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );

		// A different user is the current viewer while the member's subscriptions are fetched.
		wp_set_current_user( $viewer_id );

		$result = Group_Subscription_MyAccount::inject_member_group_subscriptions( [], $member_id );

		$this->assertEmpty(
			$result,
			'Member group sub must not be injected when fetched for a non-current user'
		);
	}

	/**
	 * Regression (NPPM-3021): the member-injection filter must NOT run during a
	 * user-deletion cascade.
	 *
	 * WCS's WC_Subscriptions_Manager::trash_users_subscriptions() is hooked on
	 * `delete_user` and force-deletes every subscription that
	 * wcs_get_users_subscriptions() returns. Because self-service account deletion
	 * runs on the My Account page (is_account_page() true), injecting a member's
	 * group subscription here would feed the *owner's* subscription into that
	 * cascade and permanently delete it. Fix A guards the filter with
	 * doing_action( 'delete_user' ). Captured at priority 1 to isolate the guard
	 * from the priority-5 membership cleanup (fix B).
	 */
	public function test_inject_skipped_during_user_deletion_cascade() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );
		// Faithful self-service deletion: the member is the current user and on an account
		// page, so both is_account_page() and the current-user allowlist pass — the
		// delete_user guard is what must stop the injection here.
		wp_set_current_user( $member_id );
		$GLOBALS['newspack_test_is_account_page'] = true;

		$captured = null;
		$capture  = function () use ( &$captured, $member_id ) {
			$captured = Group_Subscription_MyAccount::inject_member_group_subscriptions( [], $member_id );
		};
		add_action( 'delete_user', $capture, 1 );
		try {
			wp_delete_user( $member_id );
		} finally {
			remove_action( 'delete_user', $capture, 1 );
		}

		$this->assertSame(
			[],
			$captured,
			'Owner group subscription must not be injected during the delete_user cascade'
		);
	}

	/**
	 * Regression (NPPM-3021): a deleted user is removed from the groups they are a
	 * member of *before* WCS's deletion cascade runs.
	 *
	 * Fix B hooks `delete_user` at priority 5 (ahead of WCS's
	 * trash_users_subscriptions at priority 10) and clears the departing user's
	 * membership meta, so by the time the cascade queries their subscriptions the
	 * owner's group sub is no longer associated with them. Captured at priority 8:
	 * after the cleanup, before the cascade.
	 */
	public function test_user_deletion_removes_group_memberships_before_cascade() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );

		// Wire the cleanup exactly as Group_Subscription_MyAccount::init() does. init() is
		// gated behind the Access Control feature flag (off in the test bootstrap), so
		// register it here to exercise the priority-5 ordering against WCS's delete_user
		// cascade (priority 10).
		$cleanup = [ Group_Subscription_MyAccount::class, 'remove_deleted_user_from_groups' ];
		add_action( 'delete_user', $cleanup, 5 );

		$still_member_at_cascade_time = null;
		$capture                      = function () use ( &$still_member_at_cascade_time, $member_id, $group_sub ) {
			$still_member_at_cascade_time = Group_Subscription::user_is_member( $member_id, $group_sub );
		};
		add_action( 'delete_user', $capture, 8 );
		try {
			wp_delete_user( $member_id );
		} finally {
			remove_action( 'delete_user', $capture, 8 );
			remove_action( 'delete_user', $cleanup, 5 );
		}

		$this->assertFalse(
			$still_member_at_cascade_time,
			'Deleted user should be removed from their groups before the WCS deletion cascade'
		);
	}

	// ---- grant_group_member_view_order_cap tests ----

	/**
	 * Group members receive the read cap when view_order is checked on a group subscription.
	 */
	public function test_grant_view_order_cap_for_group_member() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );

		$result = Group_Subscription_MyAccount::grant_group_member_view_order_cap(
			[ 'manage_woocommerce' ],
			'view_order',
			$member_id,
			[ $group_sub->get_id() ]
		);

		$this->assertEquals( [ 'read' ], $result, 'Group member should receive read cap for view_order' );
	}

	/**
	 * Non-members do not receive an elevated cap for view_order.
	 */
	public function test_does_not_grant_view_order_cap_for_non_member() {
		$owner_id  = $this->create_reader_user();
		$stranger  = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );

		$original_caps = [ 'manage_woocommerce' ];
		$result        = Group_Subscription_MyAccount::grant_group_member_view_order_cap(
			$original_caps,
			'view_order',
			$stranger,
			[ $group_sub->get_id() ]
		);

		$this->assertEquals( $original_caps, $result, 'Non-member should not receive elevated caps' );
	}

	/**
	 * Cap is not granted when the request is outside of the My Account page.
	 */
	public function test_grant_view_order_cap_skipped_off_account_page() {
		$GLOBALS['newspack_test_is_account_page'] = false;

		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );

		$original_caps = [ 'manage_woocommerce' ];
		$result        = Group_Subscription_MyAccount::grant_group_member_view_order_cap(
			$original_caps,
			'view_order',
			$member_id,
			[ $group_sub->get_id() ]
		);

		$this->assertEquals( $original_caps, $result, 'Should not grant cap outside account page' );
	}

	/**
	 * Caps other than view_order are passed through unchanged.
	 */
	public function test_grant_view_order_cap_ignores_other_caps() {
		$member_id     = $this->create_reader_user();
		$original_caps = [ 'manage_woocommerce' ];

		$result = Group_Subscription_MyAccount::grant_group_member_view_order_cap(
			$original_caps,
			'edit_posts',
			$member_id,
			[ 999 ]
		);

		$this->assertEquals( $original_caps, $result, 'Non-view_order caps should be passed through unchanged' );
	}

	/**
	 * The view_order cap is not granted on the legacy/core My Account UI, which would
	 * otherwise expose the owner's billing details via the stock subscription template.
	 */
	public function test_grant_view_order_cap_skipped_on_legacy_my_account_ui() {
		$legacy = fn() => '0.0.0';
		add_filter( 'newspack_my_account_version', $legacy );

		$original_caps = [ 'manage_woocommerce' ];
		try {
			$owner_id  = $this->create_reader_user();
			$member_id = $this->create_reader_user();
			$group_sub = $this->create_group_subscription( $owner_id );
			$this->add_member( $member_id, $group_sub );

			$result = Group_Subscription_MyAccount::grant_group_member_view_order_cap(
				$original_caps,
				'view_order',
				$member_id,
				[ $group_sub->get_id() ]
			);
		} finally {
			remove_filter( 'newspack_my_account_version', $legacy );
		}

		$this->assertEquals( $original_caps, $result, 'Should not grant view_order cap on the legacy My Account UI' );
	}

	// ---- view_subscription_actions tests ----

	/**
	 * Non-manager group members should receive an empty actions array.
	 */
	public function test_view_subscription_actions_empty_for_non_manager_member() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );

		$result = Group_Subscription_MyAccount::view_subscription_actions(
			[
				'cancel' => [
					'url'  => '#',
					'name' => 'Cancel',
				],
			],
			$group_sub,
			$member_id
		);

		$this->assertEmpty( $result, 'Non-manager group members should see no actions' );
	}

	/**
	 * Managers (subscription owners) receive their existing actions unchanged — no kebab button injected.
	 */
	public function test_view_subscription_actions_passes_through_unchanged_for_manager() {
		$owner_id  = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$actions   = [
			'cancel' => [
				'url'  => '#',
				'name' => 'Cancel',
			],
		];

		$result = Group_Subscription_MyAccount::view_subscription_actions(
			$actions,
			$group_sub,
			$owner_id
		);

		$this->assertArrayNotHasKey( 'manage_members', $result, 'Manager should not see a Manage members kebab action' );
		$this->assertEquals( $actions, $result, 'Manager actions should pass through unchanged' );
	}

	/**
	 * Regular (non-group) subscriptions pass through unchanged.
	 */
	public function test_view_subscription_actions_unchanged_for_regular_subscription() {
		$owner_id    = $this->create_reader_user();
		$regular_sub = $this->create_regular_subscription( $owner_id );
		$actions     = [
			'cancel' => [
				'url'  => '#',
				'name' => 'Cancel',
			],
		];

		$result = Group_Subscription_MyAccount::view_subscription_actions(
			$actions,
			$regular_sub,
			$owner_id
		);

		$this->assertEquals( $actions, $result, 'Regular subscription actions should be returned unchanged' );
	}

	/**
	 * Actions pass through unchanged when not on the account page.
	 */
	public function test_view_subscription_actions_unchanged_off_account_page() {
		$GLOBALS['newspack_test_is_account_page'] = false;

		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$group_sub = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $group_sub );
		$actions = [
			'cancel' => [
				'url'  => '#',
				'name' => 'Cancel',
			],
		];

		$result = Group_Subscription_MyAccount::view_subscription_actions(
			$actions,
			$group_sub,
			$member_id
		);

		$this->assertEquals( $actions, $result, 'Actions should be unchanged when not on account page' );
	}

	// ---- is_subscription_manageable tests ----

	/**
	 * Manageable returns true for an active group sub.
	 */
	public function test_is_subscription_manageable_returns_true_for_active() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );

		$this->assertTrue( Group_Subscription_MyAccount::is_subscription_manageable( $sub->get_id() ) );
	}

	/**
	 * Manageable returns false for a cancelled group sub, so invite and
	 * remove-member are refused (cancel-invite stays allowed for cleanup).
	 */
	public function test_is_subscription_manageable_returns_false_for_cancelled() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$sub->set_status( 'cancelled' );

		$this->assertFalse( Group_Subscription_MyAccount::is_subscription_manageable( $sub->get_id() ) );
	}

	/**
	 * Manageable returns false for an expired group sub.
	 */
	public function test_is_subscription_manageable_returns_false_for_expired() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$sub->set_status( 'expired' );

		$this->assertFalse( Group_Subscription_MyAccount::is_subscription_manageable( $sub->get_id() ) );
	}

	/**
	 * Manageable returns false for a trashed sub.
	 */
	public function test_is_subscription_manageable_returns_false_for_trash() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$sub->set_status( 'trash' );

		$this->assertFalse( Group_Subscription_MyAccount::is_subscription_manageable( $sub->get_id() ) );
	}

	/**
	 * Manageable returns false for a missing subscription.
	 */
	public function test_is_subscription_manageable_returns_false_for_missing() {
		$this->assertFalse( Group_Subscription_MyAccount::is_subscription_manageable( 99999 ) );
	}

	// ---- handle_leave_group tests ----

	/**
	 * Helper that runs handle_leave_group with POST data populated and a redirect
	 * interceptor so we can assert the response without actually exiting.
	 *
	 * @param int    $subscription_id Subscription posted by the form.
	 * @param string $nonce_action    Nonce action; defaults to the correct constant.
	 *
	 * @return string Captured redirect URL.
	 * @throws \Exception Re-throws any exception other than the deliberate redirect interception.
	 */
	private function invoke_leave_group_handler( int $subscription_id, string $nonce_action = Group_Subscription_MyAccount::LEAVE_GROUP_NONCE_ACTION ): string {
		$original_request_method = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended
		$_POST                     = [];
		$_POST['subscription_id']  = (string) $subscription_id;
		$_POST['_wpnonce']         = wp_create_nonce( $nonce_action );
		$_REQUEST                  = $_POST;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		// phpcs:enable

		$captured = '';
		$capture  = function ( $location ) use ( &$captured ) {
			$captured = $location;
			throw new \Exception( 'redirect_intercepted' );
		};
		$allow_host = fn( $hosts ) => array_merge( $hosts, [ 'example.com' ] );
		add_filter( 'wp_redirect', $capture, 1 );
		add_filter( 'allowed_redirect_hosts', $allow_host );

		try {
			Group_Subscription_MyAccount::handle_leave_group();
		} catch ( \Exception $e ) {
			// Only the deliberate redirect interception is expected; surface anything else.
			if ( 'redirect_intercepted' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			remove_filter( 'wp_redirect', $capture, 1 );
			remove_filter( 'allowed_redirect_hosts', $allow_host );
			$_POST = [];
			$_REQUEST = [];
			if ( null === $original_request_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $original_request_method;
			}
		}
		return $captured;
	}

	/**
	 * A logged-in member can leave the group; their meta is cleared and they
	 * land back on the account dashboard.
	 */
	public function test_handle_leave_group_removes_caller_from_members() {
		$owner_id  = $this->create_reader_user();
		$member_id = $this->create_reader_user();
		$sub       = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $sub );
		wp_set_current_user( $member_id );

		$this->assertTrue( Group_Subscription::user_is_member( $member_id, $sub ) );

		$this->invoke_leave_group_handler( $sub->get_id() );

		$this->assertFalse( Group_Subscription::user_is_member( $member_id, $sub ) );
	}

	/**
	 * A user who isn't a member of the subscription cannot use the leave action
	 * to mutate someone else's membership.
	 */
	public function test_handle_leave_group_refuses_non_members() {
		$owner_id   = $this->create_reader_user();
		$member_id  = $this->create_reader_user();
		$outsider_id = $this->create_reader_user();
		$sub        = $this->create_group_subscription( $owner_id );
		$this->add_member( $member_id, $sub );
		wp_set_current_user( $outsider_id );

		$this->invoke_leave_group_handler( $sub->get_id() );

		// Member meta untouched.
		$this->assertTrue( Group_Subscription::user_is_member( $member_id, $sub ) );
	}

	// ---- can_change_seats tests ----

	/**
	 * Build a group subscription whose product bills either per seat or flat, with
	 * a single seat line item. Mirrors what the group page renders against.
	 *
	 * @param int    $customer_id  Owner user ID.
	 * @param string $pricing_mode Group pricing mode meta value.
	 * @param bool   $with_item    Whether to give the subscription a line item.
	 *
	 * @return WC_Subscription
	 */
	private function create_priced_group_subscription( int $customer_id, string $pricing_mode, bool $with_item = true ): WC_Subscription {
		$prefix     = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$product_id = 7301;
		wc_create_mock_product(
			[
				'id'   => $product_id,
				'type' => 'subscription',
				'name' => 'Group plan',
				'meta' => [
					$prefix . 'enabled'      => 'yes',
					$prefix . 'pricing_mode' => $pricing_mode,
					$prefix . 'min_seats'    => 2,
					$prefix . 'max_seats'    => 10,
				],
			]
		);

		$items = $with_item ? [
			new WC_Order_Item_Product(
				[
					'id'         => 7311,
					'product_id' => $product_id,
					'quantity'   => 4,
				]
			),
		] : [];

		$subscription = wcs_create_subscription(
			[
				'customer_id'    => $customer_id,
				'status'         => 'active',
				'billing_period' => 'month',
				'items'          => $items,
			]
		);
		$subscription->update_meta_data( $prefix . 'enabled', 'yes' );
		return $subscription;
	}

	/**
	 * The owner of an active per-seat group can change seats.
	 */
	public function test_can_change_seats_true_for_owner_of_active_per_seat_group() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_priced_group_subscription( $owner_id, Group_Subscription_Settings::PRICING_MODE_PER_SEAT );

		$this->assertTrue( Group_Subscription_MyAccount::can_change_seats( $sub, $owner_id ) );
	}

	/**
	 * A manager is not the payer, so the seat change is refused for them even on
	 * an otherwise eligible group.
	 */
	public function test_can_change_seats_false_for_manager() {
		$owner_id   = $this->create_reader_user();
		$manager_id = $this->create_reader_user();
		$sub        = $this->create_priced_group_subscription( $owner_id, Group_Subscription_Settings::PRICING_MODE_PER_SEAT );
		$this->add_member( $manager_id, $sub );

		$this->assertFalse( Group_Subscription_MyAccount::can_change_seats( $sub, $manager_id ) );
	}

	/**
	 * A flat-priced group sells no seats, so there is nothing to change.
	 */
	public function test_can_change_seats_false_for_flat_group() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_priced_group_subscription( $owner_id, Group_Subscription_Settings::PRICING_MODE_PER_TEAM );

		$this->assertFalse( Group_Subscription_MyAccount::can_change_seats( $sub, $owner_id ) );
	}

	/**
	 * A cancelled subscription can't be switched, so seats can't be changed.
	 */
	public function test_can_change_seats_false_for_inactive_subscription() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_priced_group_subscription( $owner_id, Group_Subscription_Settings::PRICING_MODE_PER_SEAT );
		$sub->set_status( 'cancelled' );

		$this->assertFalse( Group_Subscription_MyAccount::can_change_seats( $sub, $owner_id ) );
	}

	/**
	 * Without a line item there is nothing for the native switch to rewrite.
	 */
	public function test_can_change_seats_false_without_seat_line_item() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_priced_group_subscription( $owner_id, Group_Subscription_Settings::PRICING_MODE_PER_SEAT, false );

		$this->assertFalse( Group_Subscription_MyAccount::can_change_seats( $sub, $owner_id ) );
	}

	/**
	 * WooCommerce Subscriptions has the last word. When it would refuse the
	 * switch — switching turned off, a gateway that can't change the billed
	 * amount — the button must not be offered, because it could only lead to a
	 * dead end.
	 */
	public function test_can_change_seats_false_when_wcs_refuses_the_switch() {
		global $wcs_mock_item_switchable;
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_priced_group_subscription( $owner_id, Group_Subscription_Settings::PRICING_MODE_PER_SEAT );

		$wcs_mock_item_switchable = false;

		$this->assertFalse( Group_Subscription_MyAccount::can_change_seats( $sub, $owner_id ) );
	}

	/**
	 * A logged-out visitor owns nothing.
	 */
	public function test_can_change_seats_false_for_logged_out_visitor() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_priced_group_subscription( $owner_id, Group_Subscription_Settings::PRICING_MODE_PER_SEAT );

		$this->assertFalse( Group_Subscription_MyAccount::can_change_seats( $sub, 0 ) );
	}

	// ---- "Change seats" action rendering ----

	/**
	 * Render the group page for the current user and return its markup.
	 *
	 * @param WC_Subscription $subscription The group subscription.
	 *
	 * @return string The rendered markup.
	 */
	private function render_group_page( WC_Subscription $subscription ): string {
		ob_start();
		Group_Subscription_MyAccount::render_group_page( $subscription );
		return ob_get_clean();
	}

	/**
	 * Rename and "View subscription" are how an owner gets back to a group whose
	 * subscription has lapsed, so they render whatever the status; only inviting is
	 * tied to an active group.
	 */
	public function test_group_page_keeps_rename_and_view_subscription_when_on_hold() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$sub->update_status( 'on-hold' );
		$sub->save();
		wp_set_current_user( $owner_id );

		$html = $this->render_group_page( $sub );

		$this->assertStringContainsString( 'newspack-my-account__group--rename', $html );
		$this->assertStringContainsString( 'View subscription', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__subscription--invite', $html );
	}

	/**
	 * The owner of an active per-seat group gets a link into the switch modal, since
	 * the switch is what prices and takes payment for a seat change.
	 */
	public function test_group_page_renders_change_seats_for_owner() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_priced_group_subscription( $owner_id, Group_Subscription_Settings::PRICING_MODE_PER_SEAT );
		wp_set_current_user( $owner_id );

		$html = $this->render_group_page( $sub );

		$this->assertStringContainsString( 'Change seats', $html );
		$this->assertStringContainsString( 'class="wcs-switch-link', $html );
		// The href carries the params the modal's form re-submits.
		$this->assertStringContainsString( 'switch-subscription=' . $sub->get_id(), $html );
		$this->assertStringContainsString( 'item=7311', $html );
		// And the nonce WooCommerce Subscriptions' switch handler refuses a request
		// without, so the link still works for a reader with JavaScript off.
		$this->assertStringContainsString( '_wcsnonce=', $html );
	}

	/**
	 * Seats for a group with nobody in it but the owner.
	 *
	 * @param int|null $capacity Seats in the group, or null for no limit.
	 *
	 * @return array Seats, shaped as get_seats() returns them.
	 */
	private function empty_group_seats( ?int $capacity ): array {
		return [
			'used'     => 1,
			'capacity' => $capacity,
			'free'     => null === $capacity ? null : $capacity - 1,
			'people'   => 1,
			'members'  => 0,
			'pending'  => 0,
		];
	}

	/**
	 * Seat counts an empty group can have, with the line each one gets.
	 *
	 * @return array
	 */
	public function empty_group_capacity_provider(): array {
		return [
			'five free seats' => [ 6, 'You can add up to 5 people. They get everything your subscription includes, at no extra cost.' ],
			'one free seat'   => [ 2, 'You can add 1 person. They get everything your subscription includes, at no extra cost.' ],
			'no seat limit'   => [ null, 'You can add as many people as you like. They get everything your subscription includes, at no extra cost.' ],
		];
	}

	/**
	 * An empty group with room says how many people the owner can add, rather than
	 * showing a seats meter beside a group nobody has joined.
	 *
	 * @dataProvider empty_group_capacity_provider
	 *
	 * @param int|null $capacity Seats in the group, or null for no limit.
	 * @param string   $text     The line the card should show.
	 */
	public function test_empty_group_copy_names_capacity( ?int $capacity, string $text ) {
		$copy = Group_Subscription_MyAccount::get_empty_group_copy( $this->empty_group_seats( $capacity ), true );

		$this->assertSame( 'Invite people to your group', $copy['heading'] );
		$this->assertSame( $text, $copy['text'] );
	}

	/**
	 * A one-seat group is full with only its owner in it, so the card explains why
	 * inviting is off, and offers more seats only to an owner who can buy them.
	 */
	public function test_empty_group_copy_for_full_one_seat_group() {
		$seats = $this->empty_group_seats( 1 );

		$copy = Group_Subscription_MyAccount::get_empty_group_copy( $seats, true, true );
		$this->assertSame( 'Your group has no free seats', $copy['heading'] );
		$this->assertSame( 'Your subscription only covers you. Add seats to invite more people.', $copy['text'] );

		$copy = Group_Subscription_MyAccount::get_empty_group_copy( $seats, true, false );
		$this->assertSame( 'Your subscription only covers you.', $copy['text'] );
	}

	/**
	 * An inactive group can't invite anyone, so the card says nothing about adding people.
	 */
	public function test_empty_group_copy_for_inactive_group() {
		$copy = Group_Subscription_MyAccount::get_empty_group_copy( $this->empty_group_seats( 6 ), false );

		$this->assertSame( "You haven't added anyone yet", $copy['heading'] );
		$this->assertSame( '', $copy['text'] );
	}

	/**
	 * The heading uses the site's group label.
	 */
	public function test_empty_group_copy_uses_group_label() {
		update_option( Group_Subscription::get_label_option_key( 'singular' ), 'Team' );

		$full = Group_Subscription_MyAccount::get_empty_group_copy( $this->empty_group_seats( 1 ), true );
		$room = Group_Subscription_MyAccount::get_empty_group_copy( $this->empty_group_seats( 6 ), true );

		delete_option( Group_Subscription::get_label_option_key( 'singular' ) );

		$this->assertSame( 'Your team has no free seats', $full['heading'] );
		$this->assertSame( 'Invite people to your team', $room['heading'] );
	}

	/**
	 * An empty group with room renders its capacity in the card, with no seats meter,
	 * and offers two buttons: the email invite and the invite link.
	 */
	public function test_empty_group_page_renders_invite_card_without_seats_meter() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$sub->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'limit', 6 );
		$sub->save();
		wp_set_current_user( $owner_id );

		$html = $this->render_group_page( $sub );

		$this->assertStringNotContainsString( 'newspack-my-account__group-seats"', $html );
		$this->assertStringContainsString( 'You can add up to 5 people.', $html );
		$this->assertSame( 1, preg_match( '/<div class="newspack-my-account__group_subscription__empty-actions">(.*?)<\/div>/s', $html, $actions ) );
		$this->assertSame( 2, preg_match_all( '/<button /', $actions[1] ) );
		$this->assertMatchesRegularExpression( '/<button type="button" class="newspack-ui__button newspack-ui__button--primary newspack-my-account__subscription--invite">Invite by email</', $actions[1] );
		$this->assertMatchesRegularExpression( '/<button type="button" class="newspack-ui__button newspack-ui__button--secondary newspack-my-account__group_subscription__invite-link__copy"[^>]*><span>Copy invite link</', $actions[1] );
		$this->assertStringNotContainsString( 'newspack-ui__dropdown', $actions[1] );
		$this->assertStringNotContainsString( 'More ways to invite', $html );
		$this->assertStringNotContainsString( 'invite-bulk', $html );
	}

	/**
	 * The header of an empty active group has no invite button or copy link of its own,
	 * since the card carries both, but it renders Regenerate and Disable invite link,
	 * hidden until a link exists, so a link copied from the card can be managed there.
	 */
	public function test_empty_group_header_renders_hidden_invite_link_controls() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		wp_set_current_user( $owner_id );

		$header = $this->get_header( $this->render_group_page( $sub ) );

		$this->assertStringNotContainsString( 'newspack-my-account__subscription--invite', $header );
		$this->assertStringNotContainsString( 'invite-link__copy', $header );
		$this->assertMatchesRegularExpression( '/<li class="hidden">\s*<button[^>]*invite-link__confirm-regenerate"/', $header );
		$this->assertMatchesRegularExpression( '/<li class="hidden">\s*<button[^>]*invite-link__confirm-disable"/', $header );
	}

	/**
	 * Once the empty group has an invite link, the header shows Regenerate and Disable
	 * without waiting for a member or an invitation.
	 */
	public function test_empty_group_header_shows_invite_link_controls_once_a_link_exists() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		Group_Subscription_Invite::generate_link_invite( $sub, $owner_id );
		wp_set_current_user( $owner_id );

		$header = $this->get_header( $this->render_group_page( $sub ) );

		$this->assertMatchesRegularExpression( '/<li class="">\s*<button[^>]*invite-link__confirm-regenerate"/', $header );
		$this->assertMatchesRegularExpression( '/<li class="">\s*<button[^>]*invite-link__confirm-disable"/', $header );
	}

	/**
	 * An inactive group renders no invite link controls in the header.
	 */
	public function test_inactive_group_header_has_no_invite_link_controls() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$sub->update_status( 'on-hold' );
		$sub->save();
		wp_set_current_user( $owner_id );

		$header = $this->get_header( $this->render_group_page( $sub ) );

		$this->assertStringNotContainsString( 'invite-link__confirm-regenerate', $header );
		$this->assertStringNotContainsString( 'invite-link__confirm-disable', $header );
	}

	/**
	 * One modal invites one person or many: a single field posts to the invite handler
	 * under the field name it reads, with a CSV upload link beside it, and neither of the
	 * two modals it replaced is left behind.
	 */
	public function test_group_page_renders_one_invite_modal() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		wp_set_current_user( $owner_id );

		$html = $this->render_group_page( $sub );

		$this->assertSame( 1, preg_match( '/<dialog id="newspack-my-account__group_subscription--invite".*?<\/dialog>/s', $html, $modal ) );
		$this->assertStringContainsString( '<h2>Invite by email</h2>', $modal[0] );
		$this->assertStringContainsString( 'name="action" value="newspack_group_subscription_invite"', $modal[0] );
		$this->assertSame( 1, preg_match_all( '/<textarea[^>]*name="newspack-group-subscription-invite-email"/', $modal[0] ) );
		$this->assertStringNotContainsString( 'type="email"', $modal[0] );
		$this->assertMatchesRegularExpression( '/<button type="button" class="newspack-ui__link newspack-my-account__group_subscription__invite__upload"[^>]*>Upload email addresses</', $modal[0] );
		$this->assertStringContainsString( 'Use a spreadsheet saved as a CSV file, with addresses in the first column.', $modal[0] );
		$this->assertStringContainsString( 'id="newspack-group-subscription-invite-filename"', $modal[0] );
		$this->assertMatchesRegularExpression( '/<button[^>]*invite__remove-file" aria-describedby="newspack-group-subscription-invite-filename">Remove file</', $modal[0] );
		$this->assertMatchesRegularExpression( '/<span class="screen-reader-text[^"]*invite__file-status" aria-live="polite"/', $modal[0] );
		$this->assertStringContainsString( 'data-several-label="Send invitations"', $modal[0] );
		$this->assertStringContainsString( 'newspack-my-account__group_subscription__invite__result', $modal[0] );
		$this->assertStringNotContainsString( 'invite__review', $modal[0] );
		$this->assertMatchesRegularExpression( '/<span id="newspack-group-subscription-invite-email-error" class="newspack-ui__inline-error[^"]*hidden" role="alert">/', $modal[0] );
		$this->assertStringNotContainsString( 'group_subscription--invite-member', $html );
		$this->assertStringNotContainsString( 'group_subscription--invite-bulk', $html );
	}

	/**
	 * A send that went through closes the modal for a snackbar, so the modal only keeps a
	 * warning for the sends the reader still has to act on, and no success notice.
	 */
	public function test_invite_modal_result_only_holds_a_warning() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		wp_set_current_user( $owner_id );

		$html = $this->render_group_page( $sub );

		$this->assertSame( 1, preg_match( '/<div class="[^"]*invite__result hidden" tabindex="-1">.*?<\/a>/s', $html, $result ) );
		$this->assertSame( 1, preg_match_all( '/invite__outcome/', $result[0] ) );
		$this->assertStringContainsString( 'newspack-ui__notice--warning newspack-my-account__group_subscription__invite__outcome', $result[0] );
		$this->assertStringNotContainsString( 'newspack-ui__notice--success', $result[0] );
		$this->assertStringNotContainsString( 'data-status=', $result[0] );
		$this->assertMatchesRegularExpression( '/<a href="[^"]*activeTab=invites"[^>]*invite__done">Done</', $result[0] );
	}

	/**
	 * Header markup from a rendered group page.
	 *
	 * @param string $html The rendered page.
	 *
	 * @return string The header markup.
	 */
	private function get_header( string $html ): string {
		$this->assertSame( 1, preg_match( '/<header class="newspack-my-account__subscription--header.*?<\/header>/s', $html, $header ) );
		return $header[0];
	}

	/**
	 * A full one-seat group turns off the email invite and points it at the line that
	 * says why.
	 */
	public function test_full_one_seat_group_page_disables_email_invite() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$filter   = static function ( $settings ) {
			$settings['pricing_mode'] = Group_Subscription_Settings::PRICING_MODE_PER_SEAT;
			$settings['limit']        = 1;
			return $settings;
		};
		add_filter( 'newspack_group_subscription_settings', $filter );
		wp_set_current_user( $owner_id );

		$html = $this->render_group_page( $sub );

		remove_filter( 'newspack_group_subscription_settings', $filter );

		$this->assertStringNotContainsString( 'newspack-my-account__group-seats"', $html );
		$this->assertStringContainsString( 'Your group has no free seats', $html );
		$this->assertSame( 1, preg_match( '/<p id="newspack-my-account__group-seats__hint"[^>]*>([^<]*)<\/p>/', $html, $hint ) );
		$this->assertSame( 'Your subscription only covers you.', $hint[1] );
		$this->assertMatchesRegularExpression( '/class="[^"]*newspack-my-account__subscription--invite" aria-disabled="true" aria-describedby="newspack-my-account__group-seats__hint"/', $html );
	}

	/**
	 * The invites table shows an expired invitation as an error status and an outstanding one as a neutral pending status, each an icon and its label.
	 */
	public function test_invites_table_shows_statuses_as_icon_and_text() {
		$owner_id = $this->create_reader_user();
		$sub      = $this->create_group_subscription( $owner_id );
		$sub->update_meta_data(
			Group_Subscription_Invite::META,
			[
				'pending-key' => [
					'email'      => 'waiting@test.com',
					'expiration' => time() + DAY_IN_SECONDS,
				],
				'expired-key' => [
					'email'      => 'late@test.com',
					'expiration' => time() - DAY_IN_SECONDS,
				],
			]
		);
		$sub->save();
		wp_set_current_user( $owner_id );

		$html = $this->render_group_page( $sub );

		$this->assertSame( 1, preg_match( '/<table[^>]*newspack-my-account__group_subscription__invites.*?<\/table>/s', $html, $table ) );
		$this->assertSame( 1, preg_match( '/<tr[^>]*data-search-text="waiting@test.com".*?<\/tr>/s', $table[0], $pending ) );
		$this->assertSame( 1, preg_match( '/<tr[^>]*data-search-text="late@test.com".*?<\/tr>/s', $table[0], $expired ) );
		$this->assertStringContainsString( 'class="newspack-ui__status"', $pending[0] );
		$this->assertStringContainsString( 'newspack-ui__svg-icon--pending"', $pending[0] );
		$this->assertMatchesRegularExpression( '/<\/svg>Pending<\/span>/', $pending[0] );
		$this->assertStringContainsString( 'class="newspack-ui__status newspack-ui__status--error"', $expired[0] );
		$this->assertStringContainsString( 'newspack-ui__svg-icon--not-allowed"', $expired[0] );
		$this->assertMatchesRegularExpression( '/<\/svg>Expired<\/span>/', $expired[0] );
	}
}
