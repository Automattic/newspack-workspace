<?php
/**
 * Tests for the rule that decides who holds access through a subscription.
 *
 * @package Newspack\Tests
 */

use Newspack\Group_Subscription;
use Newspack\Subscription_Readers;

require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
require_once dirname( __DIR__, 2 ) . '/mocks/wcs-gifting-mock.php';
require_once __DIR__ . '/traits/trait-readers-export-fixtures.php';

/**
 * Subscription_Readers: which readers hold access through a subscription.
 *
 * @group csv-export
 */
class Newspack_Test_Subscription_Readers extends WP_UnitTestCase {

	use Readers_Export_Fixtures;

	/**
	 * Clear the mock stores the fixtures write to.
	 */
	public function set_up() {
		parent::set_up();
		global $wcs_mock_subscription_search_results, $wcs_mock_hpos_enabled, $wcs_mock_orders_with_meta_query_args;
		$wcs_mock_subscription_search_results = [];
		$wcs_mock_hpos_enabled                = false;
		$wcs_mock_orders_with_meta_query_args = null;
		unset( $GLOBALS['wcs_mock_orders_with_meta_query_result'] );
		WCS_Customer_Store::$mock_user_subscription_ids = [];
	}

	/**
	 * Remove the gifts the test staged.
	 */
	public function tear_down() {
		WCS_Gifting::$recipients = [];
		parent::tear_down();
	}

	/**
	 * A gift's access goes to the recipient, not the buyer.
	 */
	public function test_readers_gift_goes_to_recipient() {
		$fixtures     = $this->seed_export_fixtures();
		$subscription = wcs_get_subscription( $fixtures['subscriptions']['gift_to_grace'] );

		$this->assertSame(
			[ $fixtures['users']['grace'] => 'gift recipient' ],
			Subscription_Readers::readers( $subscription, null )
		);
	}

	/**
	 * A group lists its owner first, then its members.
	 */
	public function test_readers_group_lists_owner_then_members() {
		$fixtures     = $this->seed_export_fixtures();
		$subscription = wcs_get_subscription( $fixtures['subscriptions']['heidi_group'] );
		$users        = $fixtures['users'];

		$this->assertSame(
			[
				$users['heidi'] => 'owner',
				$users['ivan']  => 'group member',
				$users['judy']  => 'group member',
			],
			Subscription_Readers::readers( $subscription, Subscription_Readers::group( $subscription ) )
		);
	}

	/**
	 * A group's owner with no seat keeps their row, for the print list, under a value
	 * that doesn't claim access.
	 */
	public function test_readers_group_owner_without_a_seat() {
		$fixtures     = $this->seed_export_fixtures();
		$subscription = wcs_get_subscription( $fixtures['subscriptions']['heidi_group'] );
		Group_Subscription::set_owner_seat( $subscription, false );

		$readers = Subscription_Readers::readers( $subscription, Subscription_Readers::group( $subscription ) );
		$this->assertSame( 'owner (no seat)', $readers[ $fixtures['users']['heidi'] ] );
	}

	/**
	 * An owner whose account is gone has no access and no row.
	 */
	public function test_readers_deleted_owner_has_no_row() {
		$fixtures = $this->seed_export_fixtures();
		// Deleting an owner who still holds a subscription trips the WooCommerce
		// mock, so the subscription is pointed at an account that never existed.
		$subscription = wcs_get_subscription( $fixtures['subscriptions']['alice_digital'] );
		$subscription->set_customer_id( 999999 );

		$this->assertSame( [], Subscription_Readers::readers( $subscription, null ) );
	}

	/**
	 * A subscription that is not a group has no group.
	 */
	public function test_group_returns_null_for_individual_subscription() {
		$fixtures     = $this->seed_export_fixtures();
		$subscription = wcs_get_subscription( $fixtures['subscriptions']['alice_digital'] );

		$this->assertNull( Subscription_Readers::group( $subscription ) );
	}
}
