<?php
/**
 * Group plans given as gifts: the giver pays for the seats, and the recipient owns
 * the group once they start the gift.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Gift group subscriptions.
 *
 * Until its recipient starts it, a group gift belongs to the giver, as every gift does,
 * but nobody manages it. Starting it hands the subscription to the recipient, who then
 * owns the group as its buyer would. The giver keeps their view of the gift, and the
 * order they paid with stays theirs.
 */
final class Gift_Group_Subscriptions {
	/**
	 * Subscription meta holding the giver's user ID once the gift is handed to its
	 * recipient, since the customer is the recipient from then on.
	 */
	const META_GIVER = '_newspack_gift_giver';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		\add_filter( 'newspack_group_subscription_managers', [ __CLASS__, 'keep_giver_out' ], 10, 2 );
		\add_filter( 'newspack_group_subscriptions_managed_for_user', [ __CLASS__, 'leave_out_unstarted' ], 10, 2 );
		\add_filter( 'newspack_group_subscription_name_from_billing', [ __CLASS__, 'skip_name_from_billing' ], 10, 2 );
		\add_filter( 'newspack_blocks_modal_checkout_preserved_cart_item_keys', [ __CLASS__, 'preserve_cart_item_keys' ] );
		\add_filter( 'newspack_blocks_modal_checkout_quantity_field', [ __CLASS__, 'filter_seat_field' ], 20, 3 );
		\add_filter( 'newspack_blocks_modal_checkout_quantity', [ __CLASS__, 'filter_seat_quantity' ], 20, 3 );
		\add_filter( 'user_has_cap', [ __CLASS__, 'let_giver_view_gift' ], 20, 3 );
	}

	/**
	 * Whether group plans can be given: the group page the recipient manages them from
	 * has to exist.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return Content_Gate::is_newspack_feature_enabled() && Group_Subscription_MyAccount::is_group_page_available();
	}

	/**
	 * Whether a gift has been handed to its recipient.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return bool
	 */
	public static function is_handed_over( \WC_Subscription $subscription ): bool {
		return '' !== (string) $subscription->get_meta( self::META_GIVER );
	}

	/**
	 * The user ID of the reader who bought a gift.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return int
	 */
	public static function get_giver_id( \WC_Subscription $subscription ): int {
		return self::is_handed_over( $subscription ) ? (int) $subscription->get_meta( self::META_GIVER ) : (int) $subscription->get_customer_id();
	}

	/**
	 * The record holding the giver's billing details: the gift itself, or once it is
	 * handed over, the order the giver paid with. Null when that order is gone.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return \WC_Subscription|\WC_Order|null
	 */
	public static function get_giver_record( \WC_Subscription $subscription ) {
		if ( ! self::is_handed_over( $subscription ) ) {
			return $subscription;
		}
		$order = $subscription->get_parent();
		return $order ? $order : null;
	}

	/**
	 * Gifts a reader bought that were handed to their recipients.
	 *
	 * @param int $user_id Reader.
	 * @return \WC_Subscription[] Keyed by ID.
	 */
	public static function get_handed_over_gifts( int $user_id ): array {
		if ( ! $user_id || ! function_exists( 'wcs_get_subscriptions' ) ) {
			return [];
		}
		return (array) \wcs_get_subscriptions(
			[
				'subscriptions_per_page' => -1,
				'subscription_status'    => 'any',
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => self::META_GIVER,
						'value' => (string) $user_id,
					],
					[
						'key'   => Gift_Subscriptions::META_GIFT,
						'value' => '1',
					],
				],
			]
		);
	}

	/**
	 * Make the recipient of a group gift its owner: the customer, with their own billing
	 * details, and no payment method on record. Nothing else in the group changes, since
	 * nobody could manage it before.
	 *
	 * @param \WC_Subscription $subscription Gift, just started.
	 * @return bool Whether it was handed over.
	 */
	public static function hand_over( \WC_Subscription $subscription ): bool {
		if ( ! Gift_Subscriptions::is_gift( $subscription ) || self::is_handed_over( $subscription ) || ! Group_Subscription::is_group( $subscription ) ) {
			return false;
		}
		$recipient = \get_userdata( WooCommerce_Subscriptions_Gifting::get_recipient_id( $subscription ) );
		if ( ! $recipient ) {
			return false;
		}
		$giver_id = (int) $subscription->get_customer_id();
		$billing  = Group_Subscription::get_owner_billing( $recipient );
		$previous = [];
		foreach ( array_keys( $billing ) as $field ) {
			$previous[ $field ] = (string) $subscription->{ 'get_billing_' . $field }();
		}
		try {
			foreach ( $billing as $field => $value ) {
				$subscription->{ 'set_billing_' . $field }( $value );
			}
		} catch ( \WC_Data_Exception $e ) {
			foreach ( $previous as $field => $value ) {
				$subscription->{ 'set_billing_' . $field }( $value );
			}
			Logger::error( 'Gift group subscription could not be handed to its recipient: ' . $e->getMessage() );
			return false;
		}
		$subscription->set_customer_id( $recipient->ID );
		if ( '' !== (string) $subscription->get_payment_method() ) {
			$subscription->set_payment_method( '' );
		}
		$subscription->update_meta_data( self::META_GIVER, $giver_id );
		$subscription->add_order_note(
			sprintf(
				/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
				__( 'The recipient started the gift and now owns the %s.', 'newspack-plugin' ),
				Group_Subscription::get_label_lower( 'singular' )
			)
		);
		$subscription->save();
		Group_Subscription::reset_cache();
		Gift_Subscriptions::flush_cache();
		foreach ( array_filter( [ $giver_id, $recipient->ID ] ) as $user_id ) {
			Reader_Activation\Contact_Sync::schedule_sync( $user_id, sprintf( 'Gift group subscription %d handed to its recipient.', $subscription->get_id() ), 0 );
		}
		return true;
	}

	/**
	 * Where a recipient lands once their gift starts: the group page of a group gift,
	 * otherwise the given address.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @param string           $fallback     Address for any other gift.
	 * @return string
	 */
	public static function get_started_url( \WC_Subscription $subscription, string $fallback ): string {
		return self::is_handed_over( $subscription ) ? Group_Subscription_MyAccount::get_group_url( $subscription ) : $fallback;
	}

	/**
	 * What the recipient of a group gift can do with it, for the dialogs that start it.
	 *
	 * @param \WC_Subscription $subscription Gift.
	 * @return string Empty for any other gift.
	 */
	public static function get_start_text( \WC_Subscription $subscription ): string {
		if ( ! Group_Subscription::is_group( $subscription ) ) {
			return '';
		}
		$label    = Group_Subscription::get_label_lower( 'singular' );
		$capacity = Group_Subscription::get_member_capacity( $subscription );
		if ( null === $capacity ) {
			/* translators: %s: lowercase singular group label (e.g. "group", "team"). */
			return sprintf( __( 'You can invite as many people as you like to join your %s.', 'newspack-plugin' ), $label );
		}
		$invitees = max( 1, $capacity - 1 );
		return sprintf(
			/* translators: 1: number of people the recipient can invite, 2: lowercase singular group label (e.g. "group", "team"). */
			_n( 'You can invite up to %1$s person to join your %2$s.', 'You can invite up to %1$s people to join your %2$s.', $invitees, 'newspack-plugin' ),
			number_format_i18n( $invitees ),
			$label
		);
	}

	/**
	 * Keep the giver from managing a group they gave until it is handed over, after which
	 * they are no longer its customer.
	 *
	 * @param int[]                  $managers     Manager user IDs.
	 * @param \WC_Subscription|mixed $subscription Group subscription.
	 * @return int[]
	 */
	public static function keep_giver_out( $managers, $subscription ) {
		if ( ! $subscription instanceof \WC_Subscription || ! Gift_Subscriptions::is_gift( $subscription ) || self::is_handed_over( $subscription ) ) {
			return $managers;
		}
		return array_values( array_diff( array_map( 'intval', (array) $managers ), [ (int) $subscription->get_customer_id() ] ) );
	}

	/**
	 * Leave group gifts nobody has started out of the groups their giver manages.
	 *
	 * @param \WC_Subscription[]|int[] $managed Managed group subscriptions or IDs.
	 * @param int                      $user_id User ID.
	 * @return \WC_Subscription[]|int[]
	 */
	public static function leave_out_unstarted( $managed, $user_id ) {
		return array_values(
			array_filter(
				(array) $managed,
				function ( $item ) {
					$subscription = $item instanceof \WC_Subscription ? $item : WooCommerce_Subscriptions::sanitize_subscription( (int) $item );
					return ! ( $subscription instanceof \WC_Subscription && Gift_Subscriptions::is_gift( $subscription ) && ! self::is_handed_over( $subscription ) );
				}
			)
		);
	}

	/**
	 * Leave a group bought as a gift unnamed, rather than naming it after the giver's
	 * billing details. Its recipient names it.
	 *
	 * @param bool                   $enabled      Whether to name the group.
	 * @param \WC_Subscription|mixed $subscription Subscription created at checkout.
	 * @return bool
	 */
	public static function skip_name_from_billing( $enabled, $subscription ) {
		return Gift_Subscriptions::is_gift( $subscription ) ? false : $enabled;
	}

	/**
	 * Keep a gift a gift when the modal checkout rebuilds the cart at a new seat count.
	 *
	 * @param string[] $keys Cart item keys carried over.
	 * @return string[]
	 */
	public static function preserve_cart_item_keys( $keys ) {
		return array_merge( (array) $keys, [ Gift_Subscriptions::CART_ITEM_KEY, Gift_Subscriptions::CART_ITEM_CHECKBOX ] );
	}

	/**
	 * The seat field of a group gift: at least the seats a group needs, one of them for
	 * the recipient.
	 *
	 * @param null|array  $args      Field args, or null when the product sells no seats.
	 * @param \WC_Product $product   Product in the cart.
	 * @param array       $cart_item Cart item.
	 * @return null|array
	 */
	public static function filter_seat_field( $args, $product = null, $cart_item = [] ) {
		if ( empty( $args ) || ! is_array( $args ) || empty( $cart_item[ Gift_Subscriptions::CART_ITEM_KEY ] ) ) {
			return $args;
		}
		$min         = max( (int) ( $args['min'] ?? 1 ), Group_Subscription_Settings::MIN_SEATS );
		$args['min'] = $min;
		if ( ! empty( $args['max'] ) && (int) $args['max'] < $min ) {
			$args['max'] = $min;
		}
		$args['help'] = sprintf(
			/* translators: %d: fewest seats the gift can have, including the recipient's. */
			_n(
				'This plan starts at %d seat, including one for the person you’re giving it to. You pay the plan price once for each seat.',
				'This plan starts at %d seats, including one for the person you’re giving it to. You pay the plan price once for each seat.',
				$min,
				'newspack-plugin'
			),
			$min
		);
		return $args;
	}

	/**
	 * Open a group gift's checkout at no fewer seats than a group needs.
	 *
	 * @param null|int $vouched    Seat count vouched for, or null when the product sells no seats.
	 * @param int      $product_id Product.
	 * @param int      $requested  Requested seat count.
	 * @return null|int
	 */
	public static function filter_seat_quantity( $vouched, $product_id = 0, $requested = 1 ) {
		if ( null === $vouched || ! self::is_gift_request( (int) $product_id ) ) {
			return $vouched;
		}
		return max( (int) $vouched, Group_Subscription_Settings::MIN_SEATS );
	}

	/**
	 * Whether a product is being added to the cart as a gift, from the gift plan picker,
	 * or is the gift the cart already holds.
	 *
	 * @param int $product_id Product or variation.
	 * @return bool
	 */
	private static function is_gift_request( int $product_id ): bool {
		if ( ! empty( $_REQUEST[ Gift_Subscriptions::CART_ITEM_KEY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only raises a seat count to the minimum.
			return Gift_Subscriptions::is_enabled();
		}
		$item = Gift_Subscriptions::is_gift_cart() ? Gift_Subscriptions::get_cart_gift_item() : null;
		return $item && in_array( $product_id, [ (int) ( $item['product_id'] ?? 0 ), (int) ( $item['variation_id'] ?? 0 ) ], true );
	}

	/**
	 * Whether a gift cart item has enough seats: a plan sold per seat needs the seats of a group.
	 *
	 * @param array $cart_item Cart item.
	 * @return bool
	 */
	public static function has_enough_seats( array $cart_item ): bool {
		$product_id = ! empty( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : (int) ( $cart_item['product_id'] ?? 0 );
		if ( ! $product_id || ! Group_Subscription_Settings::is_per_seat( $product_id ) ) {
			return true;
		}
		return (int) ( $cart_item['quantity'] ?? 1 ) >= Group_Subscription_Settings::MIN_SEATS;
	}

	/**
	 * Let the giver of a group gift keep seeing it once it is handed over, as they could
	 * while they were its customer.
	 *
	 * @param array $allcaps The user's capabilities.
	 * @param array $caps    Capabilities asked for.
	 * @param array $args    Capability, user ID, object ID.
	 * @return array
	 */
	public static function let_giver_view_gift( $allcaps, $caps, $args ) {
		if ( 'view_order' !== ( $caps[0] ?? '' ) || empty( $args[1] ) || empty( $args[2] ) || ! function_exists( 'wcs_is_subscription' ) || ! \wcs_is_subscription( $args[2] ) ) {
			return $allcaps;
		}
		$subscription = \wcs_get_subscription( $args[2] );
		if ( $subscription && Gift_Subscriptions::is_gift( $subscription ) && self::is_handed_over( $subscription ) && self::get_giver_id( $subscription ) === (int) $args[1] ) {
			$allcaps['view_order'] = true;
		}
		return $allcaps;
	}
}
Gift_Group_Subscriptions::init();
