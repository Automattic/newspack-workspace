<?php
/**
 * Tests for the dates on the single subscription page.
 *
 * @package Newspack\Tests
 */

use Newspack\Complimentary_Access;
use Newspack\Group_Subscription;
use Newspack\My_Account_UI_V1;

/**
 * Dates read as calendar dates, as they do on the subscription cards, except Latest and Next payment,
 * which read relative within 30 days and carry the calendar date as their title.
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

	/**
	 * A paid subscription fixture with a stored next payment.
	 *
	 * @param string $status Subscription status.
	 * @param int    $next   Next payment timestamp.
	 * @return WC_Subscription
	 */
	private function paid_subscription( $status, $next ) {
		return new class(
			[
				'id'     => 9002,
				'status' => $status,
				'meta'   => [],
				'dates'  => [
					'start_date'   => '2026-11-05 12:00:00',
					'next_payment' => gmdate( 'Y-m-d H:i:s', $next ),
				],
				'times'  => [
					'start_date'   => strtotime( '2026-11-05 12:00:00' ),
					'next_payment' => $next,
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

			/**
			 * Recurring.
			 *
			 * @return bool
			 */
			public function is_one_payment() {
				return false;
			}
		};
	}

	/**
	 * Render the details table for a subscription.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return string
	 */
	private function render_details( $subscription ) {
		ob_start();
		include dirname( __DIR__, 2 ) . '/includes/plugins/woocommerce/my-account/templates/v1/subscription-details.php';
		return ob_get_clean();
	}

	/**
	 * Render the cancel modal for a logged-in reader.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @return string
	 */
	private function render_cancel_modal( $subscription ) {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $user_id, \Newspack\Reader_Activation::READER, true );
		wp_set_current_user( $user_id );
		ob_start();
		My_Account_UI_V1::cancel_subscription_modal( $subscription );
		return ob_get_clean();
	}

	/**
	 * An active subscription shows a next payment within 30 days as relative text, with the calendar date as its title.
	 */
	public function test_active_next_payment_is_relative_with_the_calendar_date_as_title() {
		$next = strtotime( '+3 days' );
		$html = $this->render_details( $this->paid_subscription( 'active', $next ) );

		$this->assertStringContainsString( 'In 3 days', $html );
		$this->assertStringContainsString( 'title="' . wp_date( wc_date_format(), $next ) . '"', $html );
	}

	/**
	 * A subscription that is not active shows no next payment, even with one stored.
	 *
	 * @dataProvider inactive_statuses
	 *
	 * @param string $status Subscription status.
	 */
	public function test_inactive_next_payment_is_a_dash( $status ) {
		$next = strtotime( '+3 days' );
		$html = $this->render_details( $this->paid_subscription( $status, $next ) );

		$this->assertMatchesRegularExpression( '#<td>Next payment</td>\s*<td>\s*—\s*</td>#u', $html );
		$this->assertStringNotContainsString( wp_date( wc_date_format(), $next ), $html );
	}

	/**
	 * Statuses that stop billing.
	 *
	 * @return array
	 */
	public function inactive_statuses() {
		return [
			'on hold'        => [ 'on-hold' ],
			'pending cancel' => [ 'pending-cancel' ],
		];
	}

	/**
	 * The cancel dialog names the date an active subscription runs until.
	 */
	public function test_cancel_modal_names_the_calendar_date_when_active() {
		$next = strtotime( '+3 days' );
		$html = $this->render_cancel_modal( $this->paid_subscription( 'active', $next ) );

		$this->assertStringContainsString( wp_date( wc_date_format(), $next ), $html );
		$this->assertStringNotContainsString( 'In 3 days', $html );
	}

	/**
	 * The cancel dialog for an on-hold subscription carries no date.
	 */
	public function test_cancel_modal_has_no_date_when_on_hold() {
		$next = strtotime( '+3 days' );
		$html = $this->render_cancel_modal( $this->paid_subscription( 'on-hold', $next ) );

		$this->assertStringContainsString( 'Cancel subscription', $html );
		$this->assertStringContainsString( 'until the end of your current billing period', $html );
		$this->assertStringNotContainsString( wp_date( wc_date_format(), $next ), $html );
	}
}
