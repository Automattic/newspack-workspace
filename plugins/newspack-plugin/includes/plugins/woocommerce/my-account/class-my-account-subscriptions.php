<?php
/**
 * My Account: the Subscriptions page's lists, and the notice on a canceled subscription's page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lists a reader's subscriptions other than recurring donations in My Account.
 */
class My_Account_Subscriptions {
	/**
	 * Per-request memo of each reader's listed subscriptions.
	 *
	 * @var array<int, array{current: \WC_Subscription[], previous: \WC_Subscription[]}>
	 */
	private static array $listed_cache = [];

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'newspack_woocommerce_after_subscription_header', [ __CLASS__, 'render_cancellation_notice' ], 5, 2 );
		\add_action( 'newspack_woocommerce_after_subscription_header', [ __CLASS__, 'render_card_expiry_notice' ], 5, 2 );
	}

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache(): void {
		self::$listed_cache = [];
	}

	/**
	 * The reader's subscriptions as listed on the Subscriptions page: those still in
	 * progress, and previous ones that have ended, most recently ended first.
	 * Recurring donations are left out, since the Donations page lists them.
	 *
	 * @param int $user_id User ID.
	 * @return array{current: \WC_Subscription[], previous: \WC_Subscription[]}
	 */
	public static function get_listed_subscriptions( int $user_id ): array {
		if ( isset( self::$listed_cache[ $user_id ] ) ) {
			return self::$listed_cache[ $user_id ];
		}
		$current  = [];
		$previous = [];
		foreach ( My_Account_Donations::get_user_subscriptions( $user_id )['subscriptions'] as $subscription ) {
			if ( $subscription->has_status( My_Account_Donations::LIVE_STATUSES ) ) {
				$current[] = $subscription;
			} else {
				$previous[] = [ self::get_sort_timestamp( $subscription ), $subscription ];
			}
		}
		usort(
			$previous,
			function ( array $a, array $b ): int {
				return $b[0] <=> $a[0];
			}
		);
		self::$listed_cache[ $user_id ] = [
			'current'  => $current,
			'previous' => array_column( $previous, 1 ),
		];
		return self::$listed_cache[ $user_id ];
	}

	/**
	 * One page of the reader's subscriptions: every current one on the first page,
	 * and previous ones paginated.
	 *
	 * @param int        $user_id      User ID.
	 * @param int|string $current_page Page number.
	 * @return array{current: \WC_Subscription[], previous: \WC_Subscription[], current_page: int, max_num_pages: int}
	 */
	public static function get_page( int $user_id, $current_page ): array {
		$current_page = max( 1, \absint( $current_page ) );
		$per_page     = max( 1, (int) \get_option( 'posts_per_page' ) );
		$listed       = self::get_listed_subscriptions( $user_id );
		return [
			'current'       => 1 === $current_page ? $listed['current'] : [],
			'previous'      => array_slice( $listed['previous'], ( $current_page - 1 ) * $per_page, $per_page ),
			'current_page'  => $current_page,
			'max_num_pages' => (int) max( 1, ceil( count( $listed['previous'] ) / $per_page ) ),
		];
	}

	/**
	 * When a subscription ended: its end date, else when it was canceled.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return int Timestamp, or 0 when the subscription has neither date.
	 */
	public static function get_end_timestamp( \WC_Subscription $subscription ): int {
		foreach ( [ 'end', 'cancelled' ] as $date_type ) {
			$timestamp = (int) $subscription->get_time( $date_type );
			if ( $timestamp ) {
				return $timestamp;
			}
		}
		return 0;
	}

	/**
	 * Where a previous subscription sorts: when it ended, else when it last took a payment or started.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return int Timestamp.
	 */
	private static function get_sort_timestamp( \WC_Subscription $subscription ): int {
		$timestamp = self::get_end_timestamp( $subscription );
		return $timestamp ? $timestamp : My_Account_Donations::get_history_timestamp( $subscription );
	}

	/**
	 * Render a card for a subscription in progress.
	 *
	 * @param array $args Card arguments, as the subscription-card template documents them.
	 */
	public static function render_card( array $args ): void {
		\load_template( __DIR__ . '/templates/v1/subscription-card.php', false, $args );
	}

	/**
	 * Whether the reader sees a subscription without its billing: a group member sees
	 * the owner's subscription, a gift recipient the buyer's, and a complimentary
	 * subscription has no payments.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      User ID.
	 * @return bool
	 */
	public static function hides_billing( \WC_Subscription $subscription, int $user_id ): bool {
		if ( Group_Subscription::is_group_subscription( $subscription ) && Group_Subscription::user_is_member( $user_id, $subscription ) ) {
			return true;
		}
		if ( Complimentary_Access::is_complimentary_order( $subscription ) ) {
			return true;
		}
		return (int) $subscription->get_customer_id() !== $user_id && WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) === $user_id;
	}

	/**
	 * The name a subscription goes by: its first item's name, else its number.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string
	 */
	public static function get_name( \WC_Subscription $subscription ): string {
		$items = $subscription->get_items();
		$item  = reset( $items );
		if ( $item ) {
			return (string) $item->get_name();
		}
		/* translators: %s: subscription number. */
		return sprintf( _x( '#%s', 'hash before order number', 'newspack-plugin' ), $subscription->get_order_number() );
	}

	/**
	 * Whether a subscription's page says it was canceled and stays active until its
	 * end date. Recurring donations are left out.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function shows_cancellation_notice( \WC_Subscription $subscription ): bool {
		return $subscription->has_status( 'pending-cancel' )
			&& (int) $subscription->get_time( 'end' ) > time()
			&& ! My_Account_Donations::is_donation_subscription( $subscription );
	}

	/**
	 * Render the notice under a canceled subscription's header, with WooCommerce
	 * Subscriptions' reactivate action when the reader can take it.
	 *
	 * @param \WC_Subscription|null $subscription Subscription, from the hook.
	 * @param array                 $actions      The reader's actions on the subscription, keyed by action.
	 */
	public static function render_cancellation_notice( $subscription, $actions = [] ): void {
		if ( ! $subscription instanceof \WC_Subscription || ! self::shows_cancellation_notice( $subscription ) ) {
			return;
		}
		$reactivate_url = is_array( $actions ) && ! empty( $actions['reactivate']['url'] ) ? $actions['reactivate']['url'] : '';
		?>
		<div class="newspack-ui__notice newspack-ui__notice--warning newspack-my-account__subscription-notice" role="status">
			<?php Newspack_UI::print_notice_icon( 'warning' ); ?>
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-start newspack-ui__stack--gap-2">
				<p>
					<?php
					/* translators: %s: the date the canceled subscription ends. */
					echo \esc_html( sprintf( __( 'This subscription is canceled. It stays active until %s.', 'newspack-plugin' ), My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'end' ) ) ) );
					?>
				</p>
				<?php if ( $reactivate_url ) : ?>
					<a class="newspack-ui__button newspack-ui__button--primary newspack-ui__button--small newspack-ui__button--medium-on-mobile reactivate" href="<?php echo \esc_url( $reactivate_url ); ?>"><?php esc_html_e( 'Keep subscription', 'newspack-plugin' ); ?></a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Where the reader updates a subscription's card: WooCommerce Subscriptions'
	 * change payment method action, which My Account opens in the checkout modal,
	 * or the Payment information page when the subscription's gateway can't change it.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param array|null       $actions      The reader's actions on the subscription, when the caller has them.
	 * @return array{url: string, opens_modal: bool}
	 */
	public static function get_card_update_link( \WC_Subscription $subscription, ?array $actions = null ): array {
		if ( null === $actions && function_exists( 'wcs_get_all_user_actions_for_subscription' ) ) {
			$actions = \wcs_get_all_user_actions_for_subscription( $subscription, \get_current_user_id() );
		}
		if ( ! empty( $actions['change_payment_method']['url'] ) ) {
			return [
				'url'         => (string) $actions['change_payment_method']['url'],
				'opens_modal' => true,
			];
		}
		return [
			'url'         => (string) \wc_get_account_endpoint_url( 'payment-methods' ),
			'opens_modal' => false,
		];
	}

	/**
	 * The short message for a card that expires before the next payment, with no
	 * card digits or date.
	 *
	 * @param \WC_Subscription     $subscription Subscription.
	 * @param \WC_Payment_Token_CC $card         The card.
	 * @return string
	 */
	public static function get_card_expiry_short_message( \WC_Subscription $subscription, $card ): string {
		if ( Card_Expiry_Warning::is_card_expired( $card ) ) {
			return __( 'Your card has expired.', 'newspack-plugin' );
		}
		if ( My_Account_Donations::is_donation_subscription( $subscription ) ) {
			return __( 'Your card expires before your next donation.', 'newspack-plugin' );
		}
		return __( 'Your card expires before your next payment.', 'newspack-plugin' );
	}

	/**
	 * The notice on a subscription card whose card expires before the next payment.
	 *
	 * @param \WC_Subscription                $subscription Subscription.
	 * @param \WC_Payment_Token_CC|false|null $card         The card to update, false when the caller knows there is none, or null to look it up.
	 * @param string                          $title        The card's title, which tells screen reader users which subscription the link updates. Defaults to the subscription's name.
	 */
	public static function render_card_expiry_card_notice( \WC_Subscription $subscription, $card = null, string $title = '' ): void {
		$card = $card ?? My_Account_UI_V1::get_card_to_update( $subscription );
		if ( ! $card ) {
			return;
		}
		$message = self::get_card_expiry_short_message( $subscription, $card );
		$link    = self::get_card_update_link( $subscription );
		$title   = '' !== $title ? $title : self::get_name( $subscription );
		?>
		<div class="newspack-ui__notice newspack-ui__notice--warning newspack-my-account__subscription-card__notice">
			<?php Newspack_UI::print_notice_icon( 'warning' ); ?>
			<div>
				<p>
					<?php echo \esc_html( $message ); ?>
					<a<?php echo $link['opens_modal'] ? ' class="change_payment_method"' : ''; ?> href="<?php echo \esc_url( $link['url'] ); ?>"><?php \esc_html_e( 'Update payment method', 'newspack-plugin' ); ?> <span class="screen-reader-text"><?php echo \esc_html( $title ); ?></span></a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the notice under a subscription's header when the card it renews with
	 * expires before the next payment, with a button to update the card.
	 *
	 * @param \WC_Subscription|null $subscription Subscription, from the hook.
	 * @param array                 $actions      The reader's actions on the subscription, keyed by action.
	 */
	public static function render_card_expiry_notice( $subscription, $actions = [] ): void {
		if ( ! $subscription instanceof \WC_Subscription ) {
			return;
		}
		$card = My_Account_UI_V1::get_card_to_update( $subscription );
		if ( ! $card ) {
			return;
		}
		$is_donation  = My_Account_Donations::is_donation_subscription( $subscription );
		$is_expired   = Card_Expiry_Warning::is_card_expired( $card );
		$last4        = (string) $card->get_last4();
		$next_payment = My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'next_payment' ) );
		if ( '' === $last4 ) {
			$message = self::get_card_expiry_short_message( $subscription, $card );
		} elseif ( $is_expired && $is_donation ) {
			/* translators: 1: last four digits of the card, 2: date of the next donation. */
			$message = sprintf( __( 'Your card ending in %1$s has expired. Update it before your next donation on %2$s.', 'newspack-plugin' ), $last4, $next_payment );
		} elseif ( $is_expired ) {
			/* translators: 1: last four digits of the card, 2: date of the next payment. */
			$message = sprintf( __( 'Your card ending in %1$s has expired. Update it before your next payment on %2$s.', 'newspack-plugin' ), $last4, $next_payment );
		} elseif ( $is_donation ) {
			/* translators: 1: last four digits of the card, 2: date of the next donation. */
			$message = sprintf( __( 'Your card ending in %1$s expires before your next donation on %2$s.', 'newspack-plugin' ), $last4, $next_payment );
		} else {
			/* translators: 1: last four digits of the card, 2: date of the next payment. */
			$message = sprintf( __( 'Your card ending in %1$s expires before your next payment on %2$s.', 'newspack-plugin' ), $last4, $next_payment );
		}
		$link    = self::get_card_update_link( $subscription, is_array( $actions ) ? $actions : null );
		$classes = 'newspack-ui__button newspack-ui__button--primary newspack-ui__button--small newspack-ui__button--medium-on-mobile' . ( $link['opens_modal'] ? ' change_payment_method' : '' );
		?>
		<div class="newspack-ui__notice newspack-ui__notice--warning newspack-my-account__subscription-notice" role="status">
			<?php Newspack_UI::print_notice_icon( 'warning' ); ?>
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-start newspack-ui__stack--gap-2">
				<p><?php echo \esc_html( $message ); ?></p>
				<a class="<?php echo \esc_attr( $classes ); ?>" href="<?php echo \esc_url( $link['url'] ); ?>"><?php \esc_html_e( 'Update payment method', 'newspack-plugin' ); ?></a>
			</div>
		</div>
		<?php
	}
}
My_Account_Subscriptions::init();
