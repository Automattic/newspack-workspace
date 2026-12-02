<?php
/**
 * Tests for the dates on the single subscription page.
 *
 * @package Newspack\Tests
 */

use Newspack\Complimentary_Access;
use Newspack\Group_Subscription;

/**
 * Dates read as calendar dates, as they do on the subscription cards, even when they fall within a week.
 *
 * @group my-account-subscription-details
 */
class Newspack_Test_My_Account_Subscription_Details extends WP_UnitTestCase {

	/**
	 * Load the mocks the subscription fixture leans on.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__ ) . '/mocks/wc-mocks.php';
	}

	/**
	 * Clear cached group lookups.
	 */
	public function set_up() {
		parent::set_up();
		Group_Subscription::reset_cache();
	}

	/**
	 * A date three days out is shown as that date, not as "In 3 days".
	 */
	public function test_upcoming_date_is_not_relative() {
		$end          = strtotime( '+3 days' );
		$subscription = new class(
			[
				'id'    => 9001,
				'meta'  => [ Complimentary_Access::META_KEY => 'yes' ],
				'dates' => [
					'start_date' => '2026-11-05 12:00:00',
					'end'        => gmdate( 'Y-m-d H:i:s', $end ),
				],
				'times' => [
					'start_date' => strtotime( '2026-11-05 12:00:00' ),
					'end'        => $end,
				],
			]
		) extends WC_Subscription {
			/**
			 * WooCommerce Subscriptions words dates within a week relatively.
			 *
			 * @param string $type Date type.
			 * @return string
			 */
			public function get_date_to_display( $type ) {
				return 'In 3 days';
			}

			/**
			 * No notes on the fixture.
			 *
			 * @return array
			 */
			public function get_customer_order_notes() {
				return [];
			}
		};

		ob_start();
		include dirname( __DIR__, 2 ) . '/includes/plugins/woocommerce/my-account/templates/v1/subscription-details.php';
		$html = ob_get_clean();

		$this->assertStringContainsString( wp_date( wc_date_format(), $end ), $html );
		$this->assertStringNotContainsString( 'In 3 days', $html );
	}
}
