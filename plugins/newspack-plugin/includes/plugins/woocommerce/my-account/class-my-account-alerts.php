<?php
/**
 * My Account alerts: a notice at the top of each My Account page and of the My Account
 * drawer when a payment needs the reader, and a warning line on the menu item that fixes it.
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
	 *     @type string            $nav_label       The warning line on the menu item that fixes it.
	 *     @type string[]          $endpoints       The menu items that fix it, in order of preference.
	 * }
	 */
	public static function get_alerts(): array {
		$user_id = \get_current_user_id();
		if ( ! $user_id || ! self::is_enabled() || ! self::is_available() ) {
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
	 * The alert for a renewal payment that failed or fell due, in the words of the
	 * subscription's own notice and with its Pay button.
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
			'message'      => My_Account_Subscriptions::get_payment_failed_message( $subscription, $payment ),
			'button'       => [
				'url'        => $payment['pay_url'],
				/* translators: %s: the amount due. */
				'label'      => sprintf( __( 'Pay %s', 'newspack-plugin' ), $payment['amount'] ),
				'action'     => 'pay',
				'primary'    => true,
				'context'    => self::get_subscription_title( $subscription ),
				'attributes' => [
					'data-action'          => $is_donation ? 'donation_renewal' : 'subscription_renewal',
					'data-subscription-id' => (string) $subscription->get_id(),
				],
			],
			'nav_label'    => My_Account_UI_V1::get_subscription_status_label( $subscription, true ),
			'endpoints'    => self::get_subscription_endpoints( $subscription ),
		];
	}

	/**
	 * The alert for a card that expires before the next payment, in the words of the
	 * subscription card's notice and with a button to update it.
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
			'message'      => My_Account_Subscriptions::get_card_expiry_short_message( $subscription, $card ),
			'button'       => [
				'url'        => $link['url'],
				'label'      => __( 'Update payment method', 'newspack-plugin' ),
				'action'     => $link['opens_modal'] ? 'change_payment_method' : '',
				'primary'    => true,
				'context'    => self::get_subscription_title( $subscription ),
				'attributes' => [],
			],
			'nav_label'    => Card_Expiry_Warning::is_card_expired( $card ) ? __( 'Card expired', 'newspack-plugin' ) : __( 'Card expires soon', 'newspack-plugin' ),
			'endpoints'    => array_merge( [ 'payment-methods' ], self::get_subscription_endpoints( $subscription ) ),
		];
	}

	/**
	 * What a subscription goes by in My Account, which tells screen reader users what an
	 * alert's button acts on: a donation by how often it renews, else its name.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	private static function get_subscription_title( \WC_Subscription $subscription ): string {
		return My_Account_Donations::is_donation_subscription( $subscription ) ? My_Account_Donations::get_frequency_label( $subscription ) : My_Account_Subscriptions::get_name( $subscription );
	}

	/**
	 * The menu items that lead to a subscription: the Donations page for a donation,
	 * then the Subscriptions page.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string[]
	 */
	private static function get_subscription_endpoints( \WC_Subscription $subscription ): array {
		if ( My_Account_Donations::is_donation_subscription( $subscription ) ) {
			return array_values( array_unique( [ My_Account_Donations::get_host_endpoint(), My_Account_Donations::ENDPOINT, 'subscriptions' ] ) );
		}
		return [ 'subscriptions' ];
	}

	/**
	 * The warning line for each menu item that fixes one of the alerts, keyed by endpoint.
	 * Each alert marks the first of its menu items the menu has.
	 *
	 * @param array[]  $alerts    Alerts, from get_alerts().
	 * @param string[] $endpoints The menu's endpoints.
	 * @return array<string, string>
	 */
	public static function get_menu_labels( array $alerts, array $endpoints ): array {
		$labels = [];
		foreach ( $alerts as $alert ) {
			foreach ( $alert['endpoints'] as $endpoint ) {
				if ( in_array( $endpoint, $endpoints, true ) ) {
					$labels[ $endpoint ] = $labels[ $endpoint ] ?? $alert['nav_label'];
					break;
				}
			}
		}
		return $labels;
	}

	/**
	 * The alert a My Account page leads with: the most urgent one the page doesn't
	 * already show, on the subscription's own page or card, or in the header of the
	 * renewal order to pay.
	 *
	 * @return array|null
	 */
	public static function get_page_alert(): ?array {
		global $wp;
		$viewed_order = \absint( $wp->query_vars['view-order'] ?? 0 );
		foreach ( self::get_alerts() as $alert ) {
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
			self::render( $alert, true );
		}
	}

	/**
	 * Render an alert as a notice, with the printer the subscription cards use.
	 *
	 * @param array $alert         The alert, from get_alerts().
	 * @param bool  $on_my_account Whether it leads a My Account page, where its button opens the checkout modal.
	 */
	public static function render( array $alert, bool $on_my_account = false ): void {
		$button = $alert['button'];
		if ( ! $on_my_account ) {
			$button['action']     = '';
			$button['attributes'] = [];
		}
		My_Account_Subscriptions::print_notice( $alert['type'], $alert['message'], [ $button ], $on_my_account ? 'content' : 'navigation' );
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
							'url'     => '',
							'label'   => '',
							'action'  => '',
							'primary' => true,
						],
					],
					'navigation'
				);
				?>
			</template>
			<?php
		}
	}

	/**
	 * Print a menu item's warning line.
	 *
	 * @param string $label The line's text.
	 */
	public static function print_menu_label( string $label ): void {
		?>
		<span class="newspack-my-account__nav-alert"><span class="newspack-ui__status newspack-ui__status--warning"><?php Newspack_UI_Icons::print_svg( Newspack_UI::get_notice_icons()['warning'] ); ?><span class="newspack-my-account__nav-alert-label"><?php echo \esc_html( $label ); ?></span></span></span>
		<?php
	}
}
My_Account_Alerts::init();
