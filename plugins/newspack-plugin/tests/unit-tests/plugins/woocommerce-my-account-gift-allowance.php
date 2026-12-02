<?php
/**
 * Tests for the gift allowance on the single subscription page in My Account.
 *
 * @package Newspack\Tests
 */

use Newspack\Content_Gifting;
use Newspack\My_Account_Donations;
use Newspack\My_Account_Gift_Allowance;
use Newspack\WooCommerce_My_Account;
use Newspack\WooCommerce_Products;

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';

/**
 * The allowance shows a reader how many articles they can still gift, under an active
 * subscription that is not a donation.
 *
 * @group My_Account_Gift_Allowance
 */
class Newspack_Test_My_Account_Gift_Allowance extends WP_UnitTestCase {

	const DONATION = 9201;
	const DIGITAL  = 9202;

	/**
	 * The signed-in reader.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * Set up a reader on a site with gifting on, and two products.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $orders_database, $products_database;
		$subscriptions_database = [];
		$orders_database        = [];
		$products_database      = [];
		foreach ( [ self::DONATION, self::DIGITAL ] as $product_id ) {
			wc_create_mock_product(
				[
					'id'   => $product_id,
					'name' => 'Product ' . $product_id,
				]
			);
		}
		update_post_meta( self::DONATION, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		Content_Gifting::set_enabled( true );
		Content_Gifting::set_gifting_limit( 10 );
		Content_Gifting::set_gifting_reset_interval( 'month' );
		Content_Gifting::set_expiration_time( 5 );
		Content_Gifting::set_expiration_time_unit( 'days' );
		$this->reader_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->reader_id );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		remove_all_filters( 'newspack_my_account_gift_allowance_available' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A subscription for the reader.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $status     Subscription status.
	 * @return WC_Subscription
	 */
	private function make_subscription( int $product_id = self::DIGITAL, string $status = 'active' ): WC_Subscription {
		return wcs_create_subscription(
			[
				'customer_id' => $this->reader_id,
				'status'      => $status,
				'items'       => [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ],
			]
		);
	}

	/**
	 * Record gifts made in the current period.
	 *
	 * @param int $used Gifts made.
	 */
	private function store_used( int $used ): void {
		update_user_meta(
			$this->reader_id,
			Content_Gifting::META,
			[
				'keys'   => [],
				'limits' => [ Content_Gifting::get_current_expiration_timestamp() => $used ],
			]
		);
	}

	/**
	 * The rendered block for a subscription.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return string
	 */
	private function render( $subscription ): string {
		ob_start();
		My_Account_Gift_Allowance::render( $subscription );
		return (string) ob_get_clean();
	}

	/**
	 * The count is the limit less the gifts made in the current period; gifts from an
	 * earlier period don't count, and the count resets when the period ends.
	 */
	public function test_allowance_counts_current_period_and_resets_with_it() {
		$period = Content_Gifting::get_current_expiration_timestamp();
		update_user_meta(
			$this->reader_id,
			Content_Gifting::META,
			[
				'keys'   => [],
				'limits' => [
					$period                       => 3,
					$period - 31 * DAY_IN_SECONDS => 5,
				],
			]
		);

		$allowance = My_Account_Gift_Allowance::get_allowance( $this->reader_id );

		$this->assertSame( 10, $allowance['limit'] );
		$this->assertSame( 3, $allowance['used'] );
		$this->assertSame( 7, $allowance['remaining'] );
		$this->assertSame( $period, $allowance['resets_at'] );
	}

	/**
	 * A lowered limit never shows a negative count.
	 */
	public function test_allowance_never_goes_negative_when_limit_is_lowered() {
		$this->store_used( 4 );
		Content_Gifting::set_gifting_limit( 3 );
		$this->assertSame( 0, My_Account_Gift_Allowance::get_allowance( $this->reader_id )['remaining'] );
	}

	/**
	 * The reset date as the block shows it.
	 *
	 * @return string
	 */
	private function reset_date(): string {
		return My_Account_Donations::format_timestamp( Content_Gifting::get_current_expiration_timestamp() );
	}

	/**
	 * The meter element in the rendered block.
	 *
	 * @param string $html Rendered block.
	 * @return string
	 */
	private function meter( string $html ): string {
		$this->assertSame( 1, preg_match( '/<div class="newspack-my-account__gift-meter"[^>]*>\s*<span[^>]*><\/span>/', $html, $matches ), 'The block has one meter.' );
		return $matches[0];
	}

	/**
	 * Under an active subscription the block shows the count, a meter that says the same,
	 * when the count resets, the link lifetime and how gifting works.
	 */
	public function test_render_shows_allowance_under_active_subscription() {
		$this->store_used( 3 );
		$html  = $this->render( $this->make_subscription() );
		$meter = $this->meter( $html );

		$this->assertStringContainsString( 'Gift articles', $html );
		$this->assertStringContainsString( 'Articles with limited access show a gift button when you can read them.', $html );
		$this->assertStringContainsString( '>7 of 10 left</p>', $html );
		$this->assertStringContainsString( '>Back to 10 on ' . $this->reset_date() . '</p>', $html );
		$this->assertStringContainsString( 'Each gift link works for 5 days.', $html );
		$this->assertStringNotContainsString( 'newspack-ui__box', $html );

		$this->assertStringContainsString( 'role="meter"', $meter );
		$this->assertStringContainsString( 'aria-label="Articles left to gift"', $meter );
		$this->assertStringContainsString( 'aria-valuemin="0"', $meter );
		$this->assertStringContainsString( 'aria-valuemax="10"', $meter );
		$this->assertStringContainsString( 'aria-valuenow="7"', $meter );
		$this->assertStringContainsString( 'aria-valuetext="7 of 10 left"', $meter );
		$this->assertStringContainsString( 'style="inline-size: 70%"', $meter );
	}

	/**
	 * A reader who hasn't gifted yet sees the full count and how often it renews, without
	 * a reset date.
	 */
	public function test_render_when_nothing_used() {
		$html  = $this->render( $this->make_subscription() );
		$meter = $this->meter( $html );

		$this->assertStringContainsString( '>10 of 10 left</p>', $html );
		$this->assertStringContainsString( '>10 each month</p>', $html );
		$this->assertStringNotContainsString( 'Back to', $html );
		$this->assertStringNotContainsString( $this->reset_date(), $html );
		$this->assertStringContainsString( 'aria-valuenow="10"', $meter );
		$this->assertStringContainsString( 'style="inline-size: 100%"', $meter );
	}

	/**
	 * The renewal wording follows the period the publisher chose.
	 */
	public function test_render_when_nothing_used_names_the_period() {
		foreach ( [ 'day', 'week', 'month' ] as $interval ) {
			Content_Gifting::set_gifting_reset_interval( $interval );
			$this->assertStringContainsString( '>10 each ' . $interval . '</p>', $this->render( $this->make_subscription() ), $interval );
		}
	}

	/**
	 * A reader who has used every gift is told when they can gift again, and the meter is
	 * empty.
	 */
	public function test_render_when_no_gifts_left() {
		$this->store_used( 10 );
		$html  = $this->render( $this->make_subscription() );
		$meter = $this->meter( $html );

		$this->assertStringContainsString( '>0 of 10 left</p>', $html );
		$this->assertStringContainsString( '>You can gift again on ' . $this->reset_date() . '</p>', $html );
		$this->assertStringNotContainsString( 'Back to', $html );
		$this->assertStringContainsString( 'aria-valuenow="0"', $meter );
		$this->assertStringContainsString( 'aria-valuetext="0 of 10 left"', $meter );
		$this->assertStringContainsString( 'style="inline-size: 0%"', $meter );
	}

	/**
	 * A subscription that is about to end still shows the block.
	 */
	public function test_render_for_pending_cancel_subscription() {
		$this->assertStringContainsString( 'role="meter"', $this->render( $this->make_subscription( self::DIGITAL, 'pending-cancel' ) ) );
	}

	/**
	 * A subscription that is not active shows nothing.
	 */
	public function test_nothing_for_inactive_subscription() {
		foreach ( [ 'on-hold', 'cancelled', 'expired' ] as $status ) {
			$this->assertSame( '', $this->render( $this->make_subscription( self::DIGITAL, $status ) ), $status );
		}
	}

	/**
	 * A donation shows nothing, even while active.
	 */
	public function test_nothing_for_donation() {
		$this->assertSame( '', $this->render( $this->make_subscription( self::DONATION ) ) );
	}

	/**
	 * With gifting off, or no reader signed in, nothing shows.
	 */
	public function test_nothing_when_reader_cannot_gift() {
		$subscription = $this->make_subscription();

		Content_Gifting::set_enabled( false );
		$this->assertSame( '', $this->render( $subscription ) );

		Content_Gifting::set_enabled( true );
		wp_set_current_user( 0 );
		$this->assertSame( '', $this->render( $subscription ) );
	}

	/**
	 * A limit of zero shows nothing: there is no allowance to describe.
	 */
	public function test_nothing_when_limit_is_zero() {
		Content_Gifting::set_gifting_limit( 0 );
		$this->assertSame( '', $this->render( $this->make_subscription() ) );
	}

	/**
	 * The block hooks under the subscription details table in the v1 My Account.
	 */
	public function test_register_hooks_adds_render_action_in_v1() {
		remove_action( 'woocommerce_subscription_details_table', [ My_Account_Gift_Allowance::class, 'render' ], 20 );
		$this->assertSame( '1.0.0', WooCommerce_My_Account::get_version() );

		My_Account_Gift_Allowance::register_hooks();

		$this->assertSame( 20, has_action( 'woocommerce_subscription_details_table', [ My_Account_Gift_Allowance::class, 'render' ] ) );
	}

	/**
	 * The core WooCommerce My Account (v0) does not get the block.
	 */
	public function test_register_hooks_does_nothing_in_v0() {
		remove_action( 'woocommerce_subscription_details_table', [ My_Account_Gift_Allowance::class, 'render' ], 20 );
		$use_v0 = fn() => '0.0.0';
		add_filter( 'newspack_my_account_version', $use_v0 );

		My_Account_Gift_Allowance::register_hooks();
		remove_filter( 'newspack_my_account_version', $use_v0 );

		$this->assertFalse( has_action( 'woocommerce_subscription_details_table', [ My_Account_Gift_Allowance::class, 'render' ] ) );
	}

	/**
	 * The filter can hide the block, and receives the reader and the subscription.
	 */
	public function test_filter_hides_block_and_receives_subscription() {
		$subscription = $this->make_subscription();
		$received     = null;
		add_filter(
			'newspack_my_account_gift_allowance_available',
			function ( $available, $user_id, $viewed ) use ( &$received ) {
				$received = [ $available, $user_id, $viewed ];
				return false;
			},
			10,
			3
		);

		$this->assertSame( '', $this->render( $subscription ) );
		$this->assertSame( [ true, $this->reader_id, $subscription ], $received );
	}
}
