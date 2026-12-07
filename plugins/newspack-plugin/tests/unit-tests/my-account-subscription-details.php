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
		require_once dirname( __DIR__ ) . '/mocks/wcs-gifting-mock.php';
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
	 * @param array  $extra  More subscription data, such as the payment method.
	 * @return WC_Subscription
	 */
	private function paid_subscription( $status, $next, $extra = [] ) {
		return new class(
			$extra + [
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

	/**
	 * An active or on-hold manual-renewal subscription says the reader pays each renewal, not "Via Manual Renewal".
	 *
	 * @dataProvider manual_renewal_statuses
	 *
	 * @param string $status Subscription status.
	 */
	public function test_manual_renewal_reads_as_the_reader_paying_each_renewal( $status ) {
		$html = $this->render_details(
			$this->paid_subscription(
				$status,
				strtotime( '+20 days' ),
				[
					'requires_manual_renewal' => true,
					'payment_method_title'    => 'Via Manual Renewal',
				]
			)
		);

		$this->assertStringContainsString( 'We email you when each payment is due', $html );
		$this->assertStringNotContainsString( 'Manual Renewal', $html );
	}

	/**
	 * Statuses that still show the manual-renewal wording.
	 *
	 * @return array
	 */
	public function manual_renewal_statuses() {
		return [
			'active'  => [ 'active' ],
			'on hold' => [ 'on-hold' ],
		];
	}

	/**
	 * Ended and ending subscriptions have no payment method row.
	 *
	 * @dataProvider payment_method_hidden_statuses
	 *
	 * @param string $status Subscription status.
	 * @param bool   $manual Whether it renews manually.
	 */
	public function test_ended_subscription_has_no_payment_method_row( $status, $manual ) {
		$html = $this->render_details(
			$this->paid_subscription(
				$status,
				strtotime( '+20 days' ),
				[
					'requires_manual_renewal' => $manual,
					'payment_method_title'    => 'Visa ending in 4242',
				]
			)
		);

		$this->assertStringNotContainsString( 'Payment method', $html );
		$this->assertStringNotContainsString( 'Manual Renewal', $html );
		$this->assertStringNotContainsString( 'We email you when each payment is due', $html );
	}

	/**
	 * Statuses whose Payment method row is left out.
	 *
	 * @return array
	 */
	public function payment_method_hidden_statuses() {
		return [
			'cancelled card'        => [ 'cancelled', false ],
			'expired card'          => [ 'expired', false ],
			'cancelled manual'      => [ 'cancelled', true ],
			'expired manual'        => [ 'expired', true ],
			'pending cancel manual' => [ 'pending-cancel', true ],
			'pending cancel card'   => [ 'pending-cancel', false ],
		];
	}

	/**
	 * A card stays as WooCommerce words it, and a subscription with no method on file has no row, not "N/A".
	 */
	public function test_card_method_stays_and_a_missing_method_has_no_row() {
		$card = $this->render_details( $this->paid_subscription( 'active', strtotime( '+20 days' ), [ 'payment_method_title' => 'Visa ending in 4242' ] ) );
		$none = $this->render_details( $this->paid_subscription( 'active', strtotime( '+20 days' ), [ 'payment_method_title' => 'N/A' ] ) );
		$bare = $this->render_details( $this->paid_subscription( 'active', strtotime( '+20 days' ) ) );

		$this->assertStringContainsString( 'Visa ending in 4242', $card );
		$this->assertStringContainsString( 'Payment method', $card );
		$this->assertStringNotContainsString( 'Payment method', $none );
		$this->assertStringNotContainsString( 'N/A', $none );
		$this->assertStringNotContainsString( 'Payment method', $bare );
	}

	/**
	 * The Stripe gateway replaces the label with "N/A" when it can't find the card, while the
	 * method title stays the gateway's name. The row is left out rather than showing it.
	 */
	public function test_stripe_placeholder_label_has_no_row() {
		$stripe_placeholder = function () {
			return 'N/A';
		};
		add_filter( 'woocommerce_my_subscriptions_payment_method', $stripe_placeholder );
		$html = $this->render_details(
			$this->paid_subscription(
				'active',
				strtotime( '+20 days' ),
				[
					'payment_method'       => 'stripe',
					'payment_method_title' => 'Credit / Debit Card',
				]
			)
		);
		remove_filter( 'woocommerce_my_subscriptions_payment_method', $stripe_placeholder );

		$this->assertStringNotContainsString( 'Payment method', $html );
		$this->assertStringNotContainsString( 'N/A', $html );
	}

	/**
	 * A gateway that has been turned off leaves only the "Via" prefix, which says nothing.
	 */
	public function test_bare_via_label_has_no_row() {
		$bare_via = function () {
			return 'Via';
		};
		add_filter( 'woocommerce_my_subscriptions_payment_method', $bare_via );
		$html = $this->render_details(
			$this->paid_subscription(
				'active',
				strtotime( '+20 days' ),
				[ 'payment_method' => 'retired_gateway' ]
			)
		);
		remove_filter( 'woocommerce_my_subscriptions_payment_method', $bare_via );

		$this->assertStringNotContainsString( 'Payment method', $html );
	}

	/**
	 * A gift recipient does not see the buyer's payment method.
	 */
	public function test_gift_recipient_does_not_see_the_buyers_payment_method() {
		$buyer     = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$recipient = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$gift      = $this->paid_subscription(
			'active',
			strtotime( '+20 days' ),
			[
				'customer_id'          => $buyer,
				'payment_method_title' => 'Visa ending in 4242',
			]
		);
		WCS_Gifting::$recipients[ $gift->get_id() ] = $recipient;

		wp_set_current_user( $recipient );
		$recipient_html = $this->render_details( $gift );
		wp_set_current_user( $buyer );
		$buyer_html = $this->render_details( $gift );
		WCS_Gifting::$recipients = [];

		$this->assertStringNotContainsString( 'Visa ending in 4242', $recipient_html );
		$this->assertStringContainsString( 'Visa ending in 4242', $buyer_html );
	}

	/**
	 * An ended subscription has no next payment row.
	 *
	 * @dataProvider ended_statuses
	 *
	 * @param string $status Subscription status.
	 */
	public function test_ended_subscription_has_no_next_payment_row( $status ) {
		$html = $this->render_details( $this->paid_subscription( $status, strtotime( '+20 days' ) ) );

		$this->assertStringNotContainsString( 'Next payment', $html );
	}

	/**
	 * Statuses of subscriptions that have ended.
	 *
	 * @return array
	 */
	public function ended_statuses() {
		return [
			'cancelled' => [ 'cancelled' ],
			'expired'   => [ 'expired' ],
		];
	}
}
