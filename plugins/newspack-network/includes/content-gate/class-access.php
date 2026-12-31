<?php
/**
 * Newspack Network Content Gate Access integration.
 *
 * Hooks into newspack-plugin's access rules to grant access when a reader holds,
 * on another network site, something for a product with a matching Network ID: a
 * subscription they own, a seat on someone else's group subscription, or a paid
 * one-time order. A gift's recipient reads through a seat record (see `Group_Seats`).
 *
 * @package Newspack
 */

namespace Newspack_Network\Content_Gate;

use Newspack_Network\Incoming_Events\Reader_Product_Changed;
use Newspack_Network\Incoming_Events\Subscription_Changed;
use Newspack_Network\Incoming_Events\Product_Updated;
use Newspack_Network\Utils\Sites;
use Newspack_Network\Woocommerce\Product_Admin;

/**
 * Class to handle network-aware content gate access.
 */
class Access {

	/**
	 * Subscription statuses that grant access, for owned subscriptions and group seats alike.
	 */
	const ACTIVE_STATUSES = [ 'active', 'pending-cancel' ];

	/**
	 * Order statuses that count as paid when WooCommerce isn't loaded to say.
	 */
	const PAID_STATUSES = [ 'processing', 'completed' ];

	/**
	 * Order statuses that count as paid: WooCommerce's own list where it's loaded.
	 *
	 * @return string[]
	 */
	public static function get_paid_statuses() {
		return function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : self::PAID_STATUSES;
	}

	/**
	 * Initializer.
	 */
	public static function init() {
		add_filter( 'newspack_access_rules_has_active_subscription', [ __CLASS__, 'check_network_subscriptions' ], 10, 4 );
		add_filter( 'newspack_access_rules_network_subscription_records', [ __CLASS__, 'filter_network_subscription_records' ], 10, 3 );
		add_filter( 'newspack_access_rules_has_one_time_purchase', [ __CLASS__, 'check_network_one_time_purchases' ], 10, 3 );
	}

	/**
	 * Check if the user has an active subscription on another network site
	 * for a product with a matching Network ID.
	 *
	 * Seats on another site's group subscription count too, unless the check is
	 * strict: newspack-plugin's access attribution runs the strict check to tell an
	 * owner from a group member, so a seat must fail it.
	 *
	 * @param bool  $has_subscription Whether the user already has an active subscription (from local checks).
	 * @param int   $user_id          User ID.
	 * @param array $product_ids      Required product IDs (local).
	 * @param bool  $strict           Only count subscriptions the user owns.
	 * @return bool
	 */
	public static function check_network_subscriptions( $has_subscription, $user_id, $product_ids, $strict = false ) {
		// If local check already passed, no need to check network.
		if ( $has_subscription ) {
			return true;
		}

		// If no products specified, we can't match by Network ID.
		if ( empty( $product_ids ) ) {
			return $has_subscription;
		}

		return ! empty( self::get_network_subscription_matches( $user_id, (array) $product_ids, $strict ) ) || $has_subscription;
	}

	/**
	 * The records on other network sites that satisfy a subscription rule.
	 *
	 * This is the one place that decides what satisfies the rule, shared by the access
	 * check and the record list. It looks only at what the reader holds on other sites,
	 * never at local subscriptions, so it lists every match even when the reader also
	 * passes locally.
	 *
	 * @param int   $user_id     User ID.
	 * @param array $product_ids Required product IDs (local).
	 * @param bool  $strict      Only count subscriptions the user owns, not group seats.
	 * @return array[] Matches in the order the reader's records list them, owned subscriptions
	 *                 first. Each has 'site' (the site's URL), 'id' (the subscription's ID on
	 *                 that site) and 'type' ('subscription' for one the reader owns, 'group'
	 *                 for a seat on someone else's group subscription).
	 */
	public static function get_network_subscription_matches( $user_id, $product_ids, $strict = false ) {
		// If no products specified, we can't match by Network ID.
		if ( empty( $product_ids ) ) {
			return [];
		}

		// Get Network IDs for the required local products.
		$network_ids = self::get_network_ids_for_products( $product_ids );
		if ( empty( $network_ids ) ) {
			return [];
		}

		$matches = [];

		// Subscriptions the user owns on other network sites.
		foreach ( self::get_user_network_active_subscriptions( $user_id ) as $site => $subscriptions ) {
			foreach ( $subscriptions as $subscription_id => $subscription ) {
				if ( self::products_match( $site, $subscription['products'] ?? [], $network_ids ) ) {
					$matches[] = [
						'site' => $site,
						'id'   => (int) ( $subscription['id'] ?? $subscription_id ),
						'type' => 'subscription',
					];
				}
			}
		}

		// Seats on group subscriptions owned by someone else.
		if ( ! $strict ) {
			foreach ( self::get_user_products( $user_id, 'group' ) as $site => $seats ) {
				foreach ( $seats as $seat ) {
					if ( in_array( $seat['status'] ?? '', self::ACTIVE_STATUSES, true ) && self::products_match( $site, $seat['products'] ?? [], $network_ids ) ) {
						$matches[] = [
							'site' => $site,
							'id'   => (int) ( $seat['id'] ?? 0 ),
							'type' => 'group',
						];
					}
				}
			}
		}

		return $matches;
	}

	/**
	 * Add the network records that satisfy a subscription rule to the list of records behind it.
	 *
	 * Group seats count, as they do for the access check when it isn't strict.
	 *
	 * @param array $records     Records already listed for the rule, such as local subscriptions.
	 * @param int   $user_id     User ID.
	 * @param array $product_ids Required product IDs (local).
	 * @return array The records, with one added for each match on another site.
	 */
	public static function filter_network_subscription_records( $records, $user_id, $product_ids ) {
		$records = is_array( $records ) ? $records : [];
		foreach ( self::get_network_subscription_matches( $user_id, (array) $product_ids, false ) as $match ) {
			$records[] = [
				'id'        => $match['id'],
				'site_url'  => $match['site'],
				'site_name' => Sites::get_site_name( $match['site'] ),
				'edit_url'  => Sites::get_subscription_edit_url( $match['site'], $match['id'] ),
			];
		}
		return $records;
	}

	/**
	 * Check if the user has a paid one-time order on another network site for a
	 * product with a matching Network ID, placed within the rule's duration.
	 *
	 * @param bool  $has_purchase Whether the user already has a qualifying local purchase.
	 * @param int   $user_id      User ID.
	 * @param array $value        Sanitized rule value (product_ids, duration_value, duration_unit).
	 * @return bool
	 */
	public static function check_network_one_time_purchases( $has_purchase, $user_id, $value ) {
		if ( $has_purchase ) {
			return true;
		}
		$product_ids = is_array( $value ) ? (array) ( $value['product_ids'] ?? [] ) : [];
		if ( empty( $product_ids ) ) {
			return $has_purchase;
		}
		$cutoff = self::get_one_time_purchase_cutoff( $value );
		if ( false === $cutoff ) {
			return $has_purchase;
		}
		$network_ids = self::get_network_ids_for_products( $product_ids );
		if ( empty( $network_ids ) ) {
			return $has_purchase;
		}
		$paid_statuses = self::get_paid_statuses();

		foreach ( self::get_user_products( $user_id, 'purchase' ) as $site => $purchases ) {
			foreach ( $purchases as $purchase ) {
				if ( ! in_array( $purchase['status'] ?? '', $paid_statuses, true ) ) {
					continue;
				}
				if ( null !== $cutoff && (int) ( $purchase['purchased_at'] ?? 0 ) <= $cutoff ) {
					continue;
				}
				if ( self::products_match( $site, $purchase['products'] ?? [], $network_ids ) ) {
					return true;
				}
			}
		}

		return $has_purchase;
	}

	/**
	 * The point in time a one-time order must postdate to satisfy a rule.
	 *
	 * Mirrors newspack-plugin's Access_Rules::get_one_time_purchase_cutoff(), which is
	 * internal to that plugin, so an order on another site is held to exactly the local
	 * rule's window. An unknown unit fails closed, so a unit added there grants nothing
	 * here until it is added here too.
	 *
	 * @param array    $value Rule value.
	 * @param int|null $now   Unix timestamp to measure back from; null for now.
	 * @return int|null|false Unix timestamp; null for lifetime access; false for a misconfigured duration.
	 */
	private static function get_one_time_purchase_cutoff( $value, $now = null ) {
		$unit           = $value['duration_unit'] ?? '';
		$duration_value = absint( $value['duration_value'] ?? 0 );
		if ( 'forever' === $unit ) {
			return null;
		}
		if ( ! in_array( $unit, [ 'days', 'months' ], true ) || $duration_value <= 0 ) {
			return false;
		}
		$now = $now ?? time();
		if ( 'days' === $unit ) {
			return $now - $duration_value * DAY_IN_SECONDS;
		}
		// Held inside the target day, because the cutoff itself is already denied.
		[ $cutoff, $next_day ] = self::shift_by_months( $now, -$duration_value );
		return min( $cutoff, $next_day - 1 );
	}

	/**
	 * Move a timestamp by whole months on the site's calendar.
	 *
	 * Mirrors newspack-plugin's Access_Rules::shift_by_months().
	 *
	 * Dates are worked out in UTC and each local midnight is built from its date, so a
	 * clock change at midnight can't push a day boundary into the next day. The time of
	 * day is the seconds elapsed since midnight: on a day when the clocks change it can
	 * read up to an hour off, but later moments never land before earlier ones.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @param int $months    Months to move by; negative to move back.
	 * @return int[] The moved timestamp, and the start of the day after the target day.
	 *               When the target month has no such date, its last day is the target
	 *               and both are the start of the day after it.
	 */
	private static function shift_by_months( $timestamp, $months ) {
		$timezone     = wp_timezone();
		$get_midnight = fn( $date ) => ( new \DateTimeImmutable( $date->format( 'Y-m-d' ) . ' 00:00:00', $timezone ) )->getTimestamp();
		$local        = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone );
		// A thousand years at most, so the year stays in the range a date string can hold.
		$months       = max( -12000, min( 12000, $months ) );
		$target_month = ( new \DateTimeImmutable( $local->format( 'Y-m-01' ), new \DateTimeZone( 'UTC' ) ) )->modify( $months . ' months' );
		$day          = (int) $local->format( 'j' );
		$last_day     = (int) $target_month->format( 't' );
		$target_day   = $target_month->modify( '+' . ( min( $day, $last_day ) - 1 ) . ' days' );
		$next_day     = $get_midnight( $target_day->modify( '+1 day' ) );
		if ( $day > $last_day ) {
			return [ $next_day, $next_day ];
		}
		return [ min( $next_day, $get_midnight( $target_day ) + $timestamp - $get_midnight( $local ) ), $next_day ];
	}

	/**
	 * The reader's products on other sites, of one type, keyed by site.
	 *
	 * @param int    $user_id User ID.
	 * @param string $type    'group' or 'purchase'.
	 * @return array Site URL => records.
	 */
	private static function get_user_products( $user_id, $type ) {
		$by_site = [];
		foreach ( Reader_Product_Changed::get_user_products( $user_id ) as $site => $records ) {
			foreach ( (array) $records as $record ) {
				if ( is_array( $record ) && ( $record['type'] ?? '' ) === $type ) {
					$by_site[ $site ][] = $record;
				}
			}
		}
		return $by_site;
	}

	/**
	 * Whether any of a site's products, as another site synced them, carries one of the Network IDs.
	 *
	 * @param string   $site        The site the products belong to.
	 * @param array    $products    Products from the record, each with an id.
	 * @param string[] $network_ids Network IDs to match.
	 * @return bool
	 */
	private static function products_match( $site, $products, $network_ids ) {
		$site_products = get_option( Product_Updated::OPTION_NAME, [] )[ $site ] ?? [];
		foreach ( (array) $products as $product ) {
			// Cast to string to handle int/string key mismatch from JSON round-tripping.
			$product_id        = (string) ( ( (array) $product )['id'] ?? '' );
			$remote_network_id = $site_products[ $product_id ]['network_id'] ?? '';
			if ( ! empty( $remote_network_id ) && in_array( $remote_network_id, $network_ids, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get Network IDs for the given local product IDs.
	 *
	 * @param array $product_ids Local product IDs.
	 * @return array Array of Network IDs (non-empty values only).
	 */
	public static function get_network_ids_for_products( $product_ids ) {
		$network_ids = [];
		foreach ( $product_ids as $product_id ) {
			$network_id = Product_Admin::get_network_id( $product_id );
			if ( ! empty( $network_id ) ) {
				$network_ids[] = $network_id;
			}
		}
		return array_unique( $network_ids );
	}

	/**
	 * Check if a user has an active network subscription for a given Network ID.
	 *
	 * @param int    $user_id    The user ID.
	 * @param string $network_id The product Network ID to match.
	 * @return array|false Array with 'site' and 'subscription' keys if found, false otherwise.
	 */
	public static function user_has_active_network_subscription_for_network_id( $user_id, $network_id ) {
		$network_subscriptions = self::get_user_network_active_subscriptions( $user_id );
		if ( empty( $network_subscriptions ) ) {
			return false;
		}

		foreach ( $network_subscriptions as $site => $subscriptions ) {
			foreach ( $subscriptions as $subscription ) {
				if ( self::products_match( $site, $subscription['products'] ?? [], [ $network_id ] ) ) {
					return [
						'site'         => $site,
						'subscription' => $subscription,
					];
				}
			}
		}

		return false;
	}

	/**
	 * Gets all active subscriptions for a user across all network sites.
	 *
	 * Skips a gift the user bought for someone else, and a group they own without holding
	 * a seat; a record from an older node has neither flag and still counts.
	 *
	 * @param int $user_id The user ID.
	 * @return array An array with the site as key and an array of subscriptions as value.
	 */
	public static function get_user_network_active_subscriptions( $user_id ) {
		$meta = get_user_meta( $user_id, Subscription_Changed::USER_SUBSCRIPTIONS_META_KEY, true );
		if ( ! $meta ) {
			return [];
		}

		$returned_subs = [];

		foreach ( $meta as $site => $subscriptions ) {
			$returned_subs[ $site ] = array_filter(
				$subscriptions,
				function ( $sub ) {
					return in_array( $sub['status'], self::ACTIVE_STATUSES, true ) && empty( $sub['is_gift'] ) && empty( $sub['is_owner_seatless'] );
				}
			);
			if ( empty( $returned_subs[ $site ] ) ) {
				unset( $returned_subs[ $site ] );
			}
		}

		return $returned_subs;
	}
}
