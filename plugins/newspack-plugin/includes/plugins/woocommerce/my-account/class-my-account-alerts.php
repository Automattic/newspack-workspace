<?php
/**
 * My Account alerts: a notice at the top of each My Account page and of the My Account
 * drawer when a payment needs the reader.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the reader's payment problems and renders them for My Account and its drawer.
 */
final class My_Account_Alerts {
	/**
	 * The Reader Activation setting that turns the alerts on. On unless saved off.
	 */
	const SETTING = 'my_account_alerts';

	/**
	 * The notice types an alert can take, after its subscription's status badge.
	 */
	const NOTICE_TYPES = [ 'warning', 'error', 'success', 'info' ];

	/**
	 * Per-request memo of the current reader's alerts.
	 *
	 * @var array<int, array[]>
	 */
	private static array $alerts_cache = [];

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_filter( 'sanitize_option_' . Reader_Activation::OPTIONS_PREFIX . self::SETTING, [ __CLASS__, 'sanitize' ] );
		\add_action( 'woocommerce_new_payment_token', [ __CLASS__, 'bust_for_token' ], 10, 2 );
		\add_action( 'woocommerce_payment_token_updated', [ __CLASS__, 'bust_for_token' ], 10, 2 );
		\add_action( 'woocommerce_payment_token_deleted', [ __CLASS__, 'bust_for_token' ], 10, 2 );
		\add_action( 'woocommerce_payment_token_set_default', [ __CLASS__, 'bust_for_token' ], 10, 2 );
		\add_action( 'woocommerce_account_content', [ __CLASS__, 'render_page_alert' ], 0 );
	}

	/**
	 * Store the setting as 1 or 0.
	 *
	 * @param mixed $value Submitted value.
	 * @return int
	 */
	public static function sanitize( mixed $value ): int {
		return \rest_sanitize_boolean( $value ) ? 1 : 0;
	}

	/**
	 * Whether the publisher shows alerts.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return (bool) Reader_Activation::get_setting( self::SETTING );
	}

	/**
	 * Forget the cached drawer of the reader whose saved card changed, so an updated
	 * card clears its alert at once.
	 *
	 * @param mixed $token_id The token ID.
	 * @param mixed $token    The token, when WooCommerce passes it.
	 */
	public static function bust_for_token( mixed $token_id, mixed $token = null ): void {
		if ( ! is_object( $token ) && class_exists( 'WC_Payment_Tokens' ) ) {
			$token = \WC_Payment_Tokens::get( $token_id );
		}
		if ( is_object( $token ) && method_exists( $token, 'get_user_id' ) ) {
			My_Account_Drawer::bust_cache( (int) $token->get_user_id() );
		}
	}

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache(): void {
		self::$alerts_cache = [];
	}

	/**
	 * The signed-in reader's payment problems, most urgent first: renewal payments that
	 * failed or fell due, then cards that expire before the next payment. Only the reader
	 * who pays for a subscription gets its alerts, so a gift recipient or a group member
	 * never learns how the buyer's payments went. Empty while the setting is off.
	 *
	 * @return array[] {
	 *     @type string            $kind            `payment` or `card`.
	 *     @type \WC_Subscription  $subscription    The subscription the problem is on.
	 *     @type int               $order_id        The renewal order to pay, for a payment alert; 0 for a card.
	 *     @type string            $type            Notice type: the subscription's badge severity for a payment, warning for a card.
	 *     @type string            $message         What the notice says.
	 *     @type array             $button          The button that fixes it, as My_Account_Subscriptions::print_notice() takes it.
	 *                                              Its `action` class and `attributes` open the checkout modal, so only My Account uses them.
	 * }
	 */
	public static function get_alerts(): array {
		return self::is_enabled() ? self::find_alerts() : [];
	}

	/**
	 * The signed-in reader's payment problems, as get_alerts() returns them, whatever the setting.
	 *
	 * @return array[]
	 */
	private static function find_alerts(): array {
		$user_id = \get_current_user_id();
		if ( ! $user_id || ! self::is_available() ) {
			return [];
		}
		if ( isset( self::$alerts_cache[ $user_id ] ) ) {
			return self::$alerts_cache[ $user_id ];
		}
		$subscriptions = My_Account_Donations::get_user_subscriptions( $user_id );
		$live          = array_filter(
			array_merge( array_values( $subscriptions['subscriptions'] ), array_values( $subscriptions['donations'] ) ),
			fn( $subscription ) => $subscription instanceof \WC_Subscription && $subscription->has_status( My_Account_Donations::LIVE_STATUSES )
		);
		$payments = [];
		$cards    = [];
		foreach ( $live as $subscription ) {
			if ( Gift_Subscriptions::is_gift( $subscription ) ) {
				$gift_alert = Gift_Subscriptions::is_giver( $subscription, $user_id ) ? self::get_gift_alert( $subscription ) : null;
				if ( $gift_alert ) {
					$payments[] = $gift_alert;
				}
				continue;
			}
			$payment = My_Account_Subscriptions::get_failed_payment( $subscription, $user_id );
			if ( $payment ) {
				$payments[] = self::get_payment_alert( $subscription, $payment );
				continue;
			}
			$card = My_Account_UI_V1::get_card_to_update( $subscription );
			if ( $card ) {
				$cards[] = self::get_card_alert( $subscription, $card );
			}
		}
		self::$alerts_cache[ $user_id ] = array_merge( $payments, $cards );
		return self::$alerts_cache[ $user_id ];
	}

	/**
	 * Whether this site can have alerts: Newspack's My Account and WooCommerce Subscriptions.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return function_exists( 'wcs_get_users_subscriptions' )
			&& class_exists( 'WC_Subscription' )
			&& version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' );
	}

	/**
	 * The alert for a renewal payment that failed or fell due, with its Pay button.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param array            $payment      The payment, from My_Account_Subscriptions::get_failed_payment().
	 * @return array
	 */
	private static function get_payment_alert( \WC_Subscription $subscription, array $payment ): array {
		$is_donation = My_Account_Donations::is_donation_subscription( $subscription );
		return [
			'kind'         => 'payment',
			'subscription' => $subscription,
			'order_id'     => (int) $payment['order_id'],
			'type'         => My_Account_Subscriptions::get_notice_type( $subscription ),
			'message'      => self::get_payment_message( $subscription, $payment ),
			'button'       => [
				'url'        => $payment['pay_url'],
				/* translators: %s: the amount due. */
				'label'      => sprintf( __( 'Pay %s', 'newspack-plugin' ), $payment['amount'] ),
				'action'     => 'pay',
				'context'    => self::get_subscription_title( $subscription ),
				'attributes' => [
					'data-action'          => $is_donation ? 'donation_renewal' : 'subscription_renewal',
					'data-subscription-id' => (string) $subscription->get_id(),
				],
			],
		];
	}

	/**
	 * The alert for a gift its giver ordered and hasn't paid for, with a button to pay the
	 * order. A gift never renews, so no other payment problem applies to it.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return array|null Null when the gift isn't waiting for payment.
	 */
	private static function get_gift_alert( \WC_Subscription $subscription ): ?array {
		$order = $subscription->get_parent();
		if ( 'unpaid' !== Gift_Subscriptions::get_giver_state( $subscription ) || ! is_a( $order, 'WC_Order' ) || ! $order->needs_payment() ) {
			return null;
		}
		$amount = html_entity_decode( \wp_strip_all_tags( \wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' );
		return [
			'kind'         => 'payment',
			'subscription' => $subscription,
			'order_id'     => (int) $order->get_id(),
			'type'         => 'warning',
			/* translators: %s: name or email of the person the gift is for. */
			'message'      => sprintf( __( 'Your gift for %s isn’t paid yet. We’ll send it once you pay.', 'newspack-plugin' ), html_entity_decode( Gift_Subscriptions::get_recipient_name( $subscription ), ENT_QUOTES, 'UTF-8' ) ),
			'button'       => [
				'url'        => $order->get_checkout_payment_url(),
				/* translators: %s: the amount due. */
				'label'      => sprintf( __( 'Pay %s', 'newspack-plugin' ), $amount ),
				'action'     => 'pay',
				'context'    => Gift_Subscriptions::get_title( $subscription ),
				'attributes' => [
					'data-action'          => 'subscription_renewal',
					'data-subscription-id' => (string) $subscription->get_id(),
				],
			],
		];
	}

	/**
	 * The alert for a card that expires before the next payment, with a button to update it.
	 *
	 * @param \WC_Subscription     $subscription Subscription.
	 * @param \WC_Payment_Token_CC $card         The card.
	 * @return array
	 */
	private static function get_card_alert( \WC_Subscription $subscription, $card ): array {
		$link = My_Account_Subscriptions::get_card_update_link( $subscription );
		return [
			'kind'         => 'card',
			'subscription' => $subscription,
			'order_id'     => 0,
			'type'         => 'warning',
			'message'      => self::get_card_message( $subscription, $card ),
			'button'       => [
				'url'        => $link['url'],
				'label'      => __( 'Update payment method', 'newspack-plugin' ),
				'action'     => $link['opens_modal'] ? 'change_payment_method' : '',
				'context'    => self::get_subscription_title( $subscription ),
				'attributes' => [],
			],
		];
	}

	/**
	 * What a payment alert says. Unlike the notice on the subscription's own card, it
	 * names the subscription, because it shows on every page and in the drawer.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param array            $payment      The payment, from My_Account_Subscriptions::get_failed_payment().
	 * @return string
	 */
	private static function get_payment_message( \WC_Subscription $subscription, array $payment ): string {
		$amount = $payment['amount'];
		$date   = My_Account_Donations::format_timestamp( $payment['date'] );
		if ( ! My_Account_Donations::is_donation_subscription( $subscription ) ) {
			$name = self::get_name( $subscription );
			return $payment['attempted']
				/* translators: 1: the amount due, 2: the subscription's name, 3: the date the payment was due. */
				? sprintf( __( "We couldn't take the %1\$s payment for %2\$s on %3\$s. Pay it to restart that subscription.", 'newspack-plugin' ), $amount, $name, $date )
				/* translators: 1: the amount due, 2: the subscription's name, 3: the date the payment was due. */
				: sprintf( __( 'The %1$s payment for %2$s was due on %3$s. Pay it to restart that subscription.', 'newspack-plugin' ), $amount, $name, $date );
		}
		$period = My_Account_Donations::get_single_period( $subscription );
		if ( $payment['attempted'] && 'month' === $period ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			return sprintf( __( "We couldn't take your %1\$s monthly donation on %2\$s. Pay it to restart your donation.", 'newspack-plugin' ), $amount, $date );
		}
		if ( $payment['attempted'] && 'year' === $period ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			return sprintf( __( "We couldn't take your %1\$s yearly donation on %2\$s. Pay it to restart your donation.", 'newspack-plugin' ), $amount, $date );
		}
		if ( $payment['attempted'] ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			return sprintf( __( "We couldn't take your %1\$s recurring donation on %2\$s. Pay it to restart your donation.", 'newspack-plugin' ), $amount, $date );
		}
		if ( 'month' === $period ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			return sprintf( __( 'Your %1$s monthly donation was due on %2$s. Pay it to restart your donation.', 'newspack-plugin' ), $amount, $date );
		}
		if ( 'year' === $period ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			return sprintf( __( 'Your %1$s yearly donation was due on %2$s. Pay it to restart your donation.', 'newspack-plugin' ), $amount, $date );
		}
		/* translators: 1: the amount due, 2: the date the donation was due. */
		return sprintf( __( 'Your %1$s recurring donation was due on %2$s. Pay it to restart your donation.', 'newspack-plugin' ), $amount, $date );
	}

	/**
	 * What a card alert says, naming the subscription the card pays for.
	 *
	 * @param \WC_Subscription     $subscription Subscription.
	 * @param \WC_Payment_Token_CC $card         The card.
	 * @return string
	 */
	private static function get_card_message( \WC_Subscription $subscription, $card ): string {
		$expired = Card_Expiry_Warning::is_card_expired( $card );
		if ( ! My_Account_Donations::is_donation_subscription( $subscription ) ) {
			$name = self::get_name( $subscription );
			return $expired
				/* translators: %s: the subscription's name. */
				? sprintf( __( 'The card for %s has expired.', 'newspack-plugin' ), $name )
				/* translators: %s: the subscription's name. */
				: sprintf( __( 'The card for %s expires before the next payment.', 'newspack-plugin' ), $name );
		}
		$period = My_Account_Donations::get_single_period( $subscription );
		if ( $expired && 'month' === $period ) {
			return __( 'The card for your monthly donation has expired.', 'newspack-plugin' );
		}
		if ( $expired && 'year' === $period ) {
			return __( 'The card for your yearly donation has expired.', 'newspack-plugin' );
		}
		if ( $expired ) {
			return __( 'The card for your recurring donation has expired.', 'newspack-plugin' );
		}
		if ( 'month' === $period ) {
			return __( 'The card for your monthly donation expires before the next donation.', 'newspack-plugin' );
		}
		if ( 'year' === $period ) {
			return __( 'The card for your yearly donation expires before the next donation.', 'newspack-plugin' );
		}
		return __( 'The card for your recurring donation expires before the next donation.', 'newspack-plugin' );
	}

	/**
	 * What a subscription goes by in My Account, which tells screen reader users what an
	 * alert's button acts on: a donation by how often it renews, else its name.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	private static function get_subscription_title( \WC_Subscription $subscription ): string {
		return My_Account_Donations::is_donation_subscription( $subscription ) ? My_Account_Donations::get_frequency_label( $subscription ) : self::get_name( $subscription );
	}

	/**
	 * A subscription's name as plain text. A name can be stored with entities, and the
	 * drawer fills the alert as text, so it would show them; the page escapes it again.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	private static function get_name( \WC_Subscription $subscription ): string {
		return html_entity_decode( My_Account_Subscriptions::get_name( $subscription ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * The alert a My Account page leads with: the most urgent one the page doesn't
	 * already show, on the subscription's own page or card, or in the header of the
	 * renewal order to pay. The Overview leads with it even while the setting is off,
	 * since it is the reader's summary of their account.
	 *
	 * @return array|null
	 */
	public static function get_page_alert(): ?array {
		global $wp;
		$viewed_order = \absint( $wp->query_vars['view-order'] ?? 0 );
		$alerts       = My_Account_Overview::is_current_page() ? self::find_alerts() : self::get_alerts();
		foreach ( $alerts as $alert ) {
			if ( $viewed_order && $alert['order_id'] === $viewed_order ) {
				continue;
			}
			if ( ! My_Account_Subscriptions::shows_subscription_on_current_page( $alert['subscription'] ) ) {
				return $alert;
			}
		}
		return null;
	}

	/**
	 * Whether the current My Account page leads with an alert asking the reader to pay a
	 * subscription's renewal, so no other notice needs to repeat it.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function page_shows_payment( \WC_Subscription $subscription ): bool {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return false;
		}
		$alert = self::get_page_alert();
		return $alert && 'payment' === $alert['kind'] && (int) $alert['subscription']->get_id() === (int) $subscription->get_id();
	}

	/**
	 * Print the alert a My Account page leads with, above its title.
	 */
	public static function render_page_alert(): void {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return;
		}
		$alert = self::get_page_alert();
		if ( $alert ) {
			self::render( $alert );
		}
	}

	/**
	 * Render an alert as the notice above a My Account page's title, with the printer the
	 * subscription cards use, keeping what its button needs to open the checkout modal.
	 *
	 * @param array $alert The alert, from get_alerts().
	 */
	public static function render( array $alert ): void {
		My_Account_Subscriptions::print_notice( $alert['type'], $alert['message'], [ $alert['button'] ], 'content' );
	}

	/**
	 * The alert the drawer leads with, as the drawer's script fills it into the notice
	 * the page prints for its type, or null when nothing needs the reader.
	 *
	 * @return array{kind: string, type: string, message: string, url: string, label: string, context: string}|null
	 */
	public static function get_drawer_alert(): ?array {
		$alert = self::get_alerts()[0] ?? null;
		if ( ! $alert ) {
			return null;
		}
		return [
			'kind'    => $alert['kind'],
			'type'    => in_array( $alert['type'], self::NOTICE_TYPES, true ) ? $alert['type'] : 'info',
			'message' => $alert['message'],
			'url'     => \esc_url_raw( $alert['button']['url'] ),
			'label'   => $alert['button']['label'],
			'context' => (string) ( $alert['button']['context'] ?? '' ),
		];
	}

	/**
	 * Print the notice the drawer fills with an alert of each type, empty.
	 */
	public static function print_drawer_templates(): void {
		foreach ( self::NOTICE_TYPES as $type ) {
			?>
			<template class="newspack-reader-account-drawer__alert-template" data-type="<?php echo \esc_attr( $type ); ?>">
				<?php
				My_Account_Subscriptions::print_notice(
					$type,
					'',
					[
						[
							'url'    => '',
							'label'  => '',
							'action' => '',
						],
					],
					'navigation'
				);
				?>
			</template>
			<?php
		}
	}
}
My_Account_Alerts::init();
