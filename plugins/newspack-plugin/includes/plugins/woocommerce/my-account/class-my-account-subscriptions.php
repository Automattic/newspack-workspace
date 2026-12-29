<?php
/**
 * My Account: the Subscriptions page's lists, and the notices on a subscription's page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lists a reader's subscriptions other than recurring donations in My Account, and
 * renders the notices on subscription and recurring donation pages and cards: a payment
 * to make, why one ended, and when a canceled one ends.
 */
class My_Account_Subscriptions {
	/**
	 * Per-request memo of each reader's listed subscriptions.
	 *
	 * @var array<int, array{current: \WC_Subscription[], previous: \WC_Subscription[]}>
	 */
	private static array $listed_cache = [];

	/**
	 * Per-request memo of the plans a reader can subscribe to from the Subscriptions page.
	 *
	 * @var array<string, \WC_Product[]>|null
	 */
	private static ?array $subscribe_tiers = null;

	/**
	 * ID of the plan picker that opens from the Subscriptions page's Subscribe section.
	 */
	const SUBSCRIBE_PICKER_ID = 'subscribe-plan-picker';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		\add_action( 'newspack_woocommerce_after_subscription_header', [ __CLASS__, 'render_payment_failed_notice' ], 5, 2 );
		\add_action( 'newspack_woocommerce_after_subscription_header', [ __CLASS__, 'render_ended_notice' ], 5, 2 );
		\add_action( 'newspack_woocommerce_after_subscription_header', [ __CLASS__, 'render_cancellation_notice' ], 5, 2 );
		\add_action( 'newspack_woocommerce_after_subscription_header', [ __CLASS__, 'render_card_expiry_notice' ], 5, 2 );
	}

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache(): void {
		self::$listed_cache    = [];
		self::$subscribe_tiers = null;
	}

	/**
	 * The plans a reader can subscribe to from the Subscriptions page, by frequency: the
	 * site's published subscription plans shown in its shop, leaving out donations and
	 * plans sold only as a gift.
	 *
	 * @return array<string, \WC_Product[]>
	 */
	public static function get_subscribe_tiers(): array {
		if ( null !== self::$subscribe_tiers ) {
			return self::$subscribe_tiers;
		}
		$tiers = [];
		if ( class_exists( Subscriptions_Tiers::class ) ) {
			foreach ( Subscriptions_Tiers::get_tiers_by_frequency() as $frequency => $products ) {
				$products = array_values( array_filter( $products, [ __CLASS__, 'is_offered_to_subscribe' ] ) );
				if ( $products ) {
					$tiers[ $frequency ] = $products;
				}
			}
		}
		/**
		 * Filters the plans the Subscriptions page offers a reader who has no subscription,
		 * by frequency. With none, the page isn't shown to a reader it lists nothing for.
		 *
		 * @param array<string, \WC_Product[]> $tiers Plans by frequency.
		 */
		self::$subscribe_tiers = array_filter( (array) \apply_filters( 'newspack_my_account_subscribe_tiers', $tiers ) );
		return self::$subscribe_tiers;
	}

	/**
	 * Whether the Subscriptions page offers a plan to subscribe to.
	 *
	 * @param \WC_Product $product Plan.
	 * @return bool
	 */
	private static function is_offered_to_subscribe( \WC_Product $product ): bool {
		$parent = $product->get_parent_id() ? \wc_get_product( $product->get_parent_id() ) : $product;
		return $parent instanceof \WC_Product
			&& 'publish' === $parent->get_status()
			&& ! Donations::is_donation_product( $parent->get_id() )
			&& ! Donations::is_donation_product( $product->get_id() )
			&& in_array( $parent->get_catalog_visibility( 'edit' ), [ 'visible', 'catalog' ], true );
	}

	/**
	 * Whether a reader has access that no subscription on the page accounts for: an active
	 * WooCommerce membership, or anything else a content gate lets them through for.
	 *
	 * @param int $user_id Reader.
	 * @return bool
	 */
	public static function has_other_access( int $user_id ): bool {
		if ( function_exists( 'wc_memberships_get_user_active_memberships' ) && ! empty( \wc_memberships_get_user_active_memberships( $user_id ) ) ) {
			return true;
		}
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return false;
		}
		foreach ( Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish' ) as $gate ) {
			$groups = \is_wp_error( $gate ) || empty( $gate['custom_access']['active'] ) ? [] : array_filter( Access_Rules::normalize_rules( $gate['custom_access']['access_rules'] ?? [] ) );
			if ( ! $groups ) {
				continue;
			}
			$context = [ 'payment_recovery_grace' => $gate['custom_access']['payment_recovery_grace'] ?? true ];
			if ( Access_Rules::evaluate_rules( $groups, $user_id, $context ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What a reader with no subscription is told about it.
	 *
	 * @param bool $has_access Whether they have access some other way.
	 * @return string
	 */
	public static function get_no_subscription_text( bool $has_access ): string {
		return $has_access
			? __( 'You have access without a subscription.', 'newspack-plugin' )
			: __( 'You don’t have a subscription yet.', 'newspack-plugin' );
	}

	/**
	 * For a reader with no subscription: a way to subscribe, which opens a picker of the
	 * site's plans.
	 */
	public static function render_subscribe_section(): void {
		if ( empty( self::get_subscribe_tiers() ) || ! class_exists( '\Newspack_Blocks\Modal_Checkout' ) ) {
			return;
		}
		\Newspack_Blocks\Modal_Checkout::enqueue_modal();
		$has_access = self::has_other_access( \get_current_user_id() );
		echo '<section class="newspack-my-account__subscriptions newspack-my-account__subscriptions--subscribe">';
		echo '<h2>' . esc_html__( 'Subscribe', 'newspack-plugin' ) . '</h2>';
		My_Account_UI_V1::render_callout(
			'',
			self::get_no_subscription_text( $has_access ),
			My_Account_UI_V1::get_modal_button( __( 'See plans', 'newspack-plugin' ), $has_access ? 'outline' : 'primary', self::SUBSCRIBE_PICKER_ID )
		);
		echo '</section>';
		\add_action( 'wp_footer', [ __CLASS__, 'render_subscribe_picker' ] );
	}

	/**
	 * The picker of plans to subscribe to, as the site's subscription tiers modal shows
	 * them, which opens the checkout for the plan picked.
	 */
	public static function render_subscribe_picker(): void {
		$tiers  = self::get_subscribe_tiers();
		$supply = function ( $form_tiers, $product ) use ( $tiers ) {
			return null === $product ? $tiers : $form_tiers;
		};
		\add_filter( 'newspack_subscriptions_tiers_form_tiers', $supply, 10, 2 );
		Subscriptions_Tiers::render_modal( null, __( 'Subscribe', 'newspack-plugin' ), __( 'Continue', 'newspack-plugin' ), null, 'closed', 'newspack-my-account__' . self::SUBSCRIBE_PICKER_ID );
		\remove_filter( 'newspack_subscriptions_tiers_form_tiers', $supply, 10 );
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
	 * One page of the reader's subscriptions: every current one on the first page, and
	 * their history paginated, previous subscriptions and ended one-time purchases
	 * together, most recently ended first.
	 *
	 * @param int        $user_id      User ID.
	 * @param int|string $current_page Page number.
	 * @return array{current: \WC_Subscription[], previous: array<\WC_Subscription|array>, has_ended_purchases: bool, current_page: int, max_num_pages: int}
	 *         Each previous entry is a subscription, or an ended one-time purchase as
	 *         My_Account_One_Time_Access::get_entries() returns it. `has_ended_purchases` is whether
	 *         the history, across every page, holds an ended one-time purchase.
	 */
	public static function get_page( int $user_id, $current_page ): array {
		$current_page = max( 1, \absint( $current_page ) );
		$per_page     = max( 1, (int) \get_option( 'posts_per_page' ) );
		$listed       = self::get_listed_subscriptions( $user_id );
		$one_time     = My_Account_One_Time_Access::get_ended_entries( $user_id );
		$history      = [];
		foreach ( $listed['previous'] as $subscription ) {
			$history[] = [ self::get_sort_timestamp( $subscription ), $subscription ];
		}
		foreach ( $one_time as $entry ) {
			$history[] = [ (int) $entry['ends'], $entry ];
		}
		usort( $history, fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		return [
			'current'             => 1 === $current_page ? $listed['current'] : [],
			'previous'            => array_column( array_slice( $history, ( $current_page - 1 ) * $per_page, $per_page ), 1 ),
			'has_ended_purchases' => ! empty( $one_time ),
			'current_page'        => $current_page,
			'max_num_pages'       => (int) max( 1, ceil( count( $history ) / $per_page ) ),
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
	 * The markup a card's title and lines may carry: post HTML, plus the `bdi` element
	 * WooCommerce wraps prices in, so amounts read in the right direction in any language.
	 *
	 * @return array
	 */
	public static function get_allowed_html(): array {
		return array_merge( \wp_kses_allowed_html( 'post' ), [ 'bdi' => [] ] );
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
	 * The label of a current subscription card's link. A group member can only view the
	 * subscription someone else pays for, so their card doesn't offer to manage it.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      User ID.
	 * @return string
	 */
	public static function get_card_action_label( \WC_Subscription $subscription, int $user_id ): string {
		if ( Group_Subscription::is_group_subscription( $subscription ) && Group_Subscription::user_is_member( $user_id, $subscription ) ) {
			return __( 'View subscription', 'newspack-plugin' );
		}
		return __( 'Manage subscription', 'newspack-plugin' );
	}

	/**
	 * Whether the reader sees a subscription without its billing: a group member sees
	 * the owner's subscription, a gift recipient the buyer's, even once a group gift
	 * makes them its customer, and a complimentary subscription has no payments.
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
		return WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) === $user_id && Gift_Group_Subscriptions::get_giver_id( $subscription ) !== $user_id;
	}

	/**
	 * What the Payment method row shows for a subscription, or an empty string when the
	 * row has nothing to say: the reader does not see the payer's billing, the
	 * subscription has ended or is ending, so no further payment will be taken, or no
	 * method is on file.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      User ID.
	 * @return string
	 */
	public static function get_payment_method_label( \WC_Subscription $subscription, int $user_id ): string {
		if ( self::hides_billing( $subscription, $user_id ) || $subscription->has_status( [ 'cancelled', 'expired', 'switched', 'pending-cancel' ] ) ) {
			return '';
		}
		if ( $subscription->is_manual() ) {
			if ( ! $subscription->has_status( [ 'active', 'on-hold' ] ) ) {
				return '';
			}
			return WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription )
				? __( 'We email you when each donation is due', 'newspack-plugin' )
				: __( 'We email you when each payment is due', 'newspack-plugin' );
		}
		$title = trim( (string) $subscription->get_payment_method_title() );
		if ( '' === (string) $subscription->get_payment_method() && '' === $title ) {
			return '';
		}
		$label = trim( (string) $subscription->get_payment_method_to_display( 'customer' ) );
		// Stripe replaces the whole label with its placeholder when it can't find the card, and
		// a gateway that's been turned off leaves WooCommerce Subscriptions' bare "Via" prefix.
		if ( in_array( $label, [ __( 'N/A', 'woocommerce-gateway-stripe' ), trim( sprintf( __( 'Via %s', 'woocommerce-subscriptions' ), '' ) ) ], true ) ) { // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch, WordPress.WP.I18n.MissingTranslatorsComment -- matches the gateways' own strings.
			return '';
		}
		return $label;
	}

	/**
	 * The name a subscription goes by: a donation's frequency, such as "Monthly donation",
	 * else, for a reader who is a member of its group, the group's name, else its first
	 * item's name, else its number.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      The reader looking at it, or 0 for the subscription's own name.
	 * @return string
	 */
	public static function get_name( \WC_Subscription $subscription, int $user_id = 0 ): string {
		$group_title = $user_id ? Group_Subscription_MyAccount::get_member_title( $subscription, $user_id ) : '';
		if ( '' !== $group_title ) {
			return $group_title;
		}
		if ( WooCommerce_Update_Payment_Notice::is_donation_subscription( $subscription ) ) {
			return My_Account_Donations::get_frequency_label( $subscription );
		}
		$items = $subscription->get_items();
		$item  = reset( $items );
		if ( $item ) {
			return (string) $item->get_name();
		}
		/* translators: %s: subscription number. */
		return sprintf( _x( '#%s', 'hash before order number', 'newspack-plugin' ), $subscription->get_order_number() );
	}

	/**
	 * The renewal payment a reader can still make on a subscription that is on hold
	 * because that payment failed. Only the reader who pays for the subscription gets it,
	 * and not when they already hold access that replaces it.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      User ID.
	 * @return array{order_id: int, amount: string, date: int, pay_url: string, attempted: bool}|null Null when there is no payment to make.
	 *         `attempted` says whether a charge was tried and declined, rather than the payment just falling due.
	 */
	public static function get_failed_payment( \WC_Subscription $subscription, int $user_id ): ?array {
		if ( ! $user_id || (int) $subscription->get_customer_id() !== $user_id || self::hides_billing( $subscription, $user_id ) ) {
			return null;
		}
		if ( ! My_Account_UI_V1::subscription_payment_failed( $subscription ) || WooCommerce_Update_Payment_Notice::has_replacement_access( $subscription, $user_id ) ) {
			return null;
		}
		$order   = $subscription->get_last_order( 'all', [ 'renewal' ] );
		$created = $order->get_date_created();
		if ( ! $created ) {
			return null;
		}
		return [
			'order_id'  => (int) $order->get_id(),
			'amount'    => html_entity_decode( \wp_strip_all_tags( \wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' ),
			'date'      => $created->getTimestamp(),
			'pay_url'   => $order->get_checkout_payment_url(),
			'attempted' => self::was_charge_attempted( $order ),
		];
	}

	/**
	 * Whether a charge for a renewal order was tried and declined: the order failed, or
	 * WooCommerce Subscriptions has a payment retry for it, which it only schedules after
	 * a declined charge and which puts the order back to pending. A pending order without
	 * one was never charged, as with a manual renewal. With retries off the retry table
	 * may not exist, so it isn't read.
	 *
	 * @param \WC_Order $order Renewal order.
	 * @return bool
	 */
	public static function was_charge_attempted( $order ): bool {
		if ( $order->has_status( 'failed' ) ) {
			return true;
		}
		if ( ! class_exists( 'WCS_Retry_Manager' ) || ! \WCS_Retry_Manager::is_retry_enabled() ) {
			return false;
		}
		return (int) \WCS_Retry_Manager::store()->get_retry_count_for_order( $order->get_id() ) > 0;
	}

	/**
	 * Whether the current My Account page shows a subscription's failed payment with the
	 * amount and a button to pay it: the subscription's own page, and the first page of
	 * the list whose cards include it. A donor whose Subscriptions page sends them to
	 * their donations sees the card there, so the queued notice would follow them.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function shows_payment_notice_on_current_page( \WC_Subscription $subscription ): bool {
		return self::shows_subscription_on_current_page( $subscription ) && null !== self::get_failed_payment( $subscription, \get_current_user_id() );
	}

	/**
	 * Whether the current My Account page shows a subscription with its notices: the
	 * subscription's own page, and the first page of the list whose cards include it.
	 *
	 * Reads `$wp->query_vars`, as WooCommerce does for endpoints: an endpoint with no
	 * value is set to an empty string, which `get_query_var()` can't tell from unset.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function shows_subscription_on_current_page( \WC_Subscription $subscription ): bool {
		if ( ! function_exists( 'is_account_page' ) || ! \is_account_page() ) {
			return false;
		}
		if ( Gift_Subscriptions::is_giver( $subscription, \get_current_user_id() ) ) {
			return false;
		}
		global $wp;
		$query_vars = $wp->query_vars ?? [];
		if ( isset( $query_vars['view-subscription'] ) ) {
			return \absint( $query_vars['view-subscription'] ) === (int) $subscription->get_id();
		}
		$is_donation = My_Account_Donations::is_donation_subscription( $subscription );
		if ( isset( $query_vars['subscriptions'] ) ) {
			return ! $is_donation && \absint( $query_vars['subscriptions'] ) <= 1;
		}
		$host = My_Account_Donations::get_host_endpoint();
		return $is_donation && isset( $query_vars[ $host ] ) && \absint( $query_vars[ $host ] ) <= 1;
	}

	/**
	 * Whether a subscription ended because a renewal payment didn't go through: it
	 * expired, and its newest order is a renewal that was never paid. Newspack expires
	 * a subscription left on hold by a failed renewal; a cancellation is always the
	 * reader's or the publisher's choice, so it never counts.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function ended_after_failed_payment( \WC_Subscription $subscription ): bool {
		if ( ! $subscription->has_status( 'expired' ) ) {
			return false;
		}
		$last_renewal = $subscription->get_last_order( 'all', [ 'renewal' ] );
		if ( ! is_a( $last_renewal, 'WC_Order' ) || ! $last_renewal->has_status( [ 'failed', 'pending' ] ) ) {
			return false;
		}
		$last_order = $subscription->get_last_order( 'all', 'any' );
		return is_a( $last_order, 'WC_Order' ) && (int) $last_order->get_id() === (int) $last_renewal->get_id();
	}

	/**
	 * Whether a subscription's page says it ended because a renewal payment didn't go
	 * through. Only the reader who paid for it is told, so a group member or a gift
	 * recipient never learns how the buyer's payments went.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      User ID.
	 * @return bool
	 */
	public static function shows_ended_notice( \WC_Subscription $subscription, int $user_id ): bool {
		if ( ! $user_id || (int) $subscription->get_customer_id() !== $user_id || self::hides_billing( $subscription, $user_id ) ) {
			return false;
		}
		return self::ended_after_failed_payment( $subscription ) && self::get_end_timestamp( $subscription ) > 0;
	}

	/**
	 * The reader's actions on a subscription, keyed by action.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      User ID.
	 * @return array
	 */
	public static function get_actions( \WC_Subscription $subscription, int $user_id ): array {
		return function_exists( 'wcs_get_all_user_actions_for_subscription' ) ? (array) \wcs_get_all_user_actions_for_subscription( $subscription, $user_id ) : [];
	}

	/**
	 * The notice a subscription's card carries: the failed payment to make, or why it ended.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      User ID.
	 * @param string           $card_title   The card's title as plain text, which tells screen reader users which card a button acts on.
	 * @return string Notice markup, escaped, or an empty string.
	 */
	public static function get_card_notice( \WC_Subscription $subscription, int $user_id, string $card_title = '' ): string {
		ob_start();
		if ( self::get_failed_payment( $subscription, $user_id ) ) {
			self::render_payment_failed_notice( $subscription, self::get_actions( $subscription, $user_id ), true, $card_title );
		} elseif ( self::shows_ended_notice( $subscription, $user_id ) ) {
			self::render_ended_notice( $subscription, self::get_actions( $subscription, $user_id ), true, $card_title );
		}
		return trim( (string) ob_get_clean() );
	}

	/**
	 * The previous subscription the Subscriptions or Donations page leads with when the
	 * reader has no current one: the most recently ended subscription in the first page
	 * of the history, when it ended because a renewal payment didn't go through and the
	 * reader can subscribe again. Ended one-time purchases in the history, which the
	 * Subscriptions page lists with them, are passed over.
	 *
	 * @param array $previous Previous subscriptions, and any ended one-time purchases, most recent first.
	 * @param int   $user_id  User ID.
	 * @return \WC_Subscription|null
	 */
	public static function get_lead_ended_subscription( array $previous, int $user_id ): ?\WC_Subscription {
		foreach ( $previous as $row ) {
			if ( ! $row instanceof \WC_Subscription ) {
				continue;
			}
			if ( ! self::shows_ended_notice( $row, $user_id ) ) {
				return null;
			}
			return '' === self::get_resubscribe_url( $row, $user_id, self::get_actions( $row, $user_id ) ) ? null : $row;
		}
		return null;
	}

	/**
	 * Where the ended notice's button sends the reader to subscribe again: WooCommerce
	 * Subscriptions' resubscribe action, unless they already hold access that replaces
	 * it, so the notice doesn't urge them to buy it twice. When this is empty the header
	 * keeps resubscribe in its menu, so the reader can still choose it.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param int              $user_id      User ID.
	 * @param array            $actions      The reader's actions on the subscription, keyed by action.
	 * @return string The URL, or an empty string.
	 */
	public static function get_resubscribe_url( \WC_Subscription $subscription, int $user_id, $actions ): string {
		if ( ! is_array( $actions ) || empty( $actions['resubscribe']['url'] ) ) {
			return '';
		}
		return WooCommerce_Update_Payment_Notice::has_replacement_access( $subscription, $user_id ) ? '' : (string) $actions['resubscribe']['url'];
	}

	/**
	 * Whether a subscription's page says it was canceled and stays active until its end date.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return bool
	 */
	public static function shows_cancellation_notice( \WC_Subscription $subscription ): bool {
		return $subscription->has_status( 'pending-cancel' ) && (int) $subscription->get_time( 'end' ) > time();
	}

	/**
	 * The notice type for a subscription's notices: the same severity as its status
	 * badge, so the two never disagree, or a neutral notice when the badge is neutral.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return string Notice type: success, warning, error, or info.
	 */
	public static function get_notice_type( \WC_Subscription $subscription ): string {
		$modifier = My_Account_UI_V1::get_subscription_status_modifier( $subscription );
		return $modifier ? $modifier : 'info';
	}

	/**
	 * Print a notice under a subscription's header, on its card, or above a My Account
	 * page's title, with its buttons. Only the notice under a header announces itself.
	 *
	 * @param string $type      Notice type: success, warning, error, or info for a neutral notice.
	 * @param string $message   Message, unescaped.
	 * @param array  $buttons   Buttons, each with `url`, `label`, `action` (a class the modal checkout picks up, or an empty string), and optional `primary`, `attributes` and `context`, screen reader text naming what the button acts on.
	 * @param string $placement Where the notice sits: `page`, `card`, or `content` (above a page's title).
	 */
	public static function print_notice( string $type, string $message, array $buttons = [], string $placement = 'page' ): void {
		$placement_classes = [
			'page'    => 'newspack-my-account__subscription-notice',
			'card'    => 'newspack-my-account__subscription-card__notice',
			'content' => 'newspack-my-account__alert',
		];
		$classes           = [ 'newspack-ui__notice', $placement_classes[ $placement ] ?? $placement_classes['page'] ];
		if ( 'info' !== $type ) {
			$classes[] = 'newspack-ui__notice--' . $type;
		}
		?>
		<div class="<?php echo \esc_attr( implode( ' ', $classes ) ); ?>"<?php echo 'page' === $placement ? ' role="status"' : ''; ?>>
			<?php Newspack_UI::print_notice_icon( $type ); ?>
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--align-start newspack-ui__stack--gap-2">
				<p><?php echo \esc_html( $message ); ?></p>
				<?php if ( ! empty( $buttons ) ) : ?>
					<div class="newspack-ui__stack newspack-ui__stack--horizontal newspack-ui__stack--wrap newspack-ui__stack--gap-1">
						<?php foreach ( $buttons as $button ) : ?>
							<?php
							$button_classes = array_filter(
								[
									'newspack-ui__button',
									! empty( $button['primary'] ) ? 'newspack-ui__button--primary' : 'newspack-ui__button--outline',
									'newspack-ui__button--small',
									'newspack-ui__button--medium-on-mobile',
									\sanitize_html_class( $button['action'] ),
								]
							);
							$attributes     = '';
							foreach ( (array) ( $button['attributes'] ?? [] ) as $name => $value ) {
								$attributes .= sprintf( ' %s="%s"', \esc_attr( $name ), \esc_attr( $value ) );
							}
							$context = empty( $button['context'] ) ? '' : ' <span class="screen-reader-text">' . \esc_html( $button['context'] ) . '</span>';
							?>
							<a class="<?php echo \esc_attr( implode( ' ', $button_classes ) ); ?>" href="<?php echo \esc_url( $button['url'] ); ?>"<?php echo $attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped as it was built. ?>><?php echo \esc_html( $button['label'] ); ?><?php echo $context; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped as it was built. ?></a>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * What the notice on a failed or due renewal payment says: the amount and date of
	 * that payment, and what paying it restarts, in donation wording for a donation.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @param array            $payment      The payment, from get_failed_payment().
	 * @return string
	 */
	public static function get_payment_failed_message( \WC_Subscription $subscription, array $payment ): string {
		$is_donation = My_Account_Donations::is_donation_subscription( $subscription );
		$amount      = $payment['amount'];
		$date        = My_Account_Donations::format_timestamp( $payment['date'] );
		$period      = My_Account_Donations::get_single_period( $subscription );
		if ( ! $is_donation && $payment['attempted'] ) {
			/* translators: 1: the amount due, 2: the date the payment was due. */
			$message = sprintf( __( "We couldn't take your %1\$s payment on %2\$s. Pay it to restart your subscription.", 'newspack-plugin' ), $amount, $date );
		} elseif ( ! $is_donation ) {
			/* translators: 1: the amount due, 2: the date the payment was due. */
			$message = sprintf( __( 'Your %1$s payment was due on %2$s. Pay it to restart your subscription.', 'newspack-plugin' ), $amount, $date );
		} elseif ( $payment['attempted'] && 'month' === $period ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			$message = sprintf( __( "We couldn't take your %1\$s donation on %2\$s. Pay it to restart your monthly donation.", 'newspack-plugin' ), $amount, $date );
		} elseif ( $payment['attempted'] && 'year' === $period ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			$message = sprintf( __( "We couldn't take your %1\$s donation on %2\$s. Pay it to restart your yearly donation.", 'newspack-plugin' ), $amount, $date );
		} elseif ( $payment['attempted'] ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			$message = sprintf( __( "We couldn't take your %1\$s donation on %2\$s. Pay it to restart your recurring donation.", 'newspack-plugin' ), $amount, $date );
		} elseif ( 'month' === $period ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			$message = sprintf( __( 'Your %1$s donation was due on %2$s. Pay it to restart your monthly donation.', 'newspack-plugin' ), $amount, $date );
		} elseif ( 'year' === $period ) {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			$message = sprintf( __( 'Your %1$s donation was due on %2$s. Pay it to restart your yearly donation.', 'newspack-plugin' ), $amount, $date );
		} else {
			/* translators: 1: the amount due, 2: the date the donation was due. */
			$message = sprintf( __( 'Your %1$s donation was due on %2$s. Pay it to restart your recurring donation.', 'newspack-plugin' ), $amount, $date );
		}
		return $message;
	}

	/**
	 * Render the notice on a subscription on hold because a renewal payment failed:
	 * the amount and date of that payment, and a button to pay it. The payment page
	 * takes a new card, and WooCommerce Subscriptions offers no card change while a
	 * subscription is on hold.
	 *
	 * @param \WC_Subscription|null $subscription Subscription, from the hook.
	 * @param array                 $actions      The reader's actions on the subscription, keyed by action.
	 * @param bool                  $in_card      Whether the notice sits on the subscription's card.
	 * @param string                $card_title   The card's title as plain text, for screen reader users.
	 */
	public static function render_payment_failed_notice( $subscription, $actions = [], bool $in_card = false, string $card_title = '' ): void {
		if ( ! $subscription instanceof \WC_Subscription ) {
			return;
		}
		$payment = self::get_failed_payment( $subscription, \get_current_user_id() );
		if ( ! $payment ) {
			return;
		}
		$is_donation = My_Account_Donations::is_donation_subscription( $subscription );
		$amount      = $payment['amount'];
		$message     = self::get_payment_failed_message( $subscription, $payment );
		$buttons = [
			[
				'url'        => $payment['pay_url'],
				/* translators: %s: the amount due. */
				'label'      => sprintf( __( 'Pay %s', 'newspack-plugin' ), $amount ),
				'action'     => 'pay',
				'primary'    => true,
				'context'    => $card_title,
				'attributes' => [
					'data-action'          => $is_donation ? 'donation_renewal' : 'subscription_renewal',
					'data-subscription-id' => $subscription->get_id(),
				],
			],
		];
		self::print_notice( self::get_notice_type( $subscription ), $message, $buttons, $in_card ? 'card' : 'page' );
	}

	/**
	 * Render the notice on a subscription that ended because a renewal payment didn't
	 * go through, with WooCommerce Subscriptions' resubscribe action when the reader can take it.
	 *
	 * @param \WC_Subscription|null $subscription Subscription, from the hook.
	 * @param array                 $actions      The reader's actions on the subscription, keyed by action.
	 * @param bool                  $in_card      Whether the notice sits on the subscription's card.
	 * @param string                $card_title   The card's title as plain text, for screen reader users.
	 */
	public static function render_ended_notice( $subscription, $actions = [], bool $in_card = false, string $card_title = '' ): void {
		if ( ! $subscription instanceof \WC_Subscription || ! self::shows_ended_notice( $subscription, \get_current_user_id() ) ) {
			return;
		}
		$is_donation = My_Account_Donations::is_donation_subscription( $subscription );
		$date        = My_Account_Donations::format_timestamp( self::get_end_timestamp( $subscription ) );
		$message = $is_donation
			/* translators: %s: the date the donation ended. */
			? sprintf( __( "This donation ended on %s because the payment didn't go through.", 'newspack-plugin' ), $date )
			/* translators: %s: the date the subscription ended. */
			: sprintf( __( "This subscription ended on %s because the payment didn't go through.", 'newspack-plugin' ), $date );
		$buttons         = [];
		$resubscribe_url = self::get_resubscribe_url( $subscription, \get_current_user_id(), $actions );
		if ( '' !== $resubscribe_url ) {
			$label     = $is_donation ? __( 'Restart donation', 'newspack-plugin' ) : __( 'Subscribe again', 'newspack-plugin' );
			$buttons[] = [
				'url'        => $resubscribe_url,
				'label'      => $label,
				'action'     => 'resubscribe',
				'primary'    => true,
				'context'    => $card_title,
				'attributes' => [ 'data-title' => $label ],
			];
		}
		self::print_notice( self::get_notice_type( $subscription ), $message, $buttons, $in_card ? 'card' : 'page' );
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
		$end = My_Account_Donations::format_timestamp( (int) $subscription->get_time( 'end' ) );
		if ( My_Account_Donations::is_donation_subscription( $subscription ) ) {
			$period = My_Account_Donations::get_single_period( $subscription );
			if ( 'month' === $period ) {
				/* translators: %s: the date the canceled donation ends. */
				$message = sprintf( __( "Your monthly donation ends on %s. We won't take any more payments.", 'newspack-plugin' ), $end );
			} elseif ( 'year' === $period ) {
				/* translators: %s: the date the canceled donation ends. */
				$message = sprintf( __( "Your yearly donation ends on %s. We won't take any more payments.", 'newspack-plugin' ), $end );
			} else {
				/* translators: %s: the date the canceled donation ends. */
				$message = sprintf( __( "Your recurring donation ends on %s. We won't take any more payments.", 'newspack-plugin' ), $end );
			}
			$label = __( 'Keep donation', 'newspack-plugin' );
		} else {
			/* translators: %s: the date the canceled subscription ends. */
			$message = sprintf( __( 'This subscription is canceled. It stays active until %s.', 'newspack-plugin' ), $end );
			$label   = __( 'Keep subscription', 'newspack-plugin' );
		}
		$buttons = [];
		if ( is_array( $actions ) && ! empty( $actions['reactivate']['url'] ) ) {
			$buttons[] = [
				'url'     => $actions['reactivate']['url'],
				'label'   => $label,
				'action'  => 'reactivate',
				'primary' => true,
			];
		}
		self::print_notice( self::get_notice_type( $subscription ), $message, $buttons );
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
		$link = self::get_card_update_link( $subscription, is_array( $actions ) ? $actions : null );
		?>
		<div class="newspack-ui__notice newspack-ui__notice--warning newspack-my-account__subscription-notice" role="status">
			<?php Newspack_UI::print_notice_icon( 'warning' ); ?>
			<div>
				<p>
					<?php echo \esc_html( $message ); ?>
					<a<?php echo $link['opens_modal'] ? ' class="change_payment_method"' : ''; ?> href="<?php echo \esc_url( $link['url'] ); ?>"><?php \esc_html_e( 'Update payment method', 'newspack-plugin' ); ?> <span class="screen-reader-text"><?php echo \esc_html( self::get_name( $subscription ) ); ?></span></a>
				</p>
			</div>
		</div>
		<?php
	}
}
My_Account_Subscriptions::init();
