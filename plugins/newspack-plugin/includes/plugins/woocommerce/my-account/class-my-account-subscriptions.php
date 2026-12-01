<?php
/**
 * My Account: the Subscriptions page's lists.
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
	private static $listed_cache = [];

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache() {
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
				$previous[] = [ self::get_end_timestamp( $subscription ), $subscription ];
			}
		}
		usort(
			$previous,
			function ( $a, $b ) {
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
	 * When a subscription ended: its end date, else when it was canceled, else when it last took a payment or started.
	 *
	 * @param \WC_Subscription $subscription Subscription.
	 * @return int Timestamp.
	 */
	public static function get_end_timestamp( $subscription ): int {
		foreach ( [ 'end', 'cancelled' ] as $date_type ) {
			$timestamp = (int) $subscription->get_time( $date_type );
			if ( $timestamp ) {
				return $timestamp;
			}
		}
		return My_Account_Donations::get_history_timestamp( $subscription );
	}

	/**
	 * Render a card for a subscription in progress.
	 *
	 * @param array $args Card arguments, as the subscription-card template documents them.
	 */
	public static function render_card( array $args ) {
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
	public static function hides_billing( $subscription, int $user_id ): bool {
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
	public static function get_name( $subscription ): string {
		$items = $subscription->get_items();
		$item  = reset( $items );
		if ( $item ) {
			return (string) $item->get_name();
		}
		/* translators: %s: subscription number. */
		return sprintf( _x( '#%s', 'hash before order number', 'newspack-plugin' ), $subscription->get_order_number() );
	}
}
