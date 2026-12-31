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
		add_filter( 'newspack_access_rule_options', [ __CLASS__, 'add_variation_notices' ], 10, 2 );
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

		$targets = self::get_rule_targets( $product_ids );
		if ( empty( $targets ) ) {
			return [];
		}

		$matches = [];

		// Subscriptions the user owns on other network sites.
		foreach ( self::get_user_network_active_subscriptions( $user_id ) as $site => $subscriptions ) {
			foreach ( $subscriptions as $subscription_id => $subscription ) {
				if ( self::products_match( $site, $subscription['products'] ?? [], $targets ) ) {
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
					if ( in_array( $seat['status'] ?? '', self::ACTIVE_STATUSES, true ) && self::products_match( $site, $seat['products'] ?? [], $targets ) ) {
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
		$targets = self::get_rule_targets( $product_ids );
		if ( empty( $targets ) ) {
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
				if ( self::products_match( $site, $purchase['products'] ?? [], $targets ) ) {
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
	 * Whether any of the products in a reader's record on another site satisfies a rule.
	 *
	 * Products match by Network ID. When the rule names a variation, and the variation
	 * held on the other site has a Network ID of its own as well, the two variations' IDs
	 * must match too. While either has none, the product's ID decides, so readers keep
	 * their access until a publisher has set the IDs on both sites.
	 *
	 * @param string  $site     The site the products belong to.
	 * @param array   $products Products from the record, each with an id.
	 * @param array[] $targets  What the rule asks for; see get_rule_targets().
	 * @return bool
	 */
	private static function products_match( $site, $products, $targets ) {
		$site_products = get_option( Product_Updated::OPTION_NAME, [] )[ $site ] ?? [];
		$held          = [];
		$identified    = [];
		foreach ( (array) $products as $product ) {
			// Cast to string to handle int/string key mismatch from JSON round-tripping.
			$product_id = (string) ( ( (array) $product )['id'] ?? '' );
			if ( empty( $site_products[ $product_id ]['network_id'] ) ) {
				continue;
			}
			$held[ $product_id ] = $site_products[ $product_id ];
			if ( '' !== ( $held[ $product_id ]['variation_network_id'] ?? '' ) ) {
				$identified[] = (int) $held[ $product_id ]['parent_id'];
			}
		}
		foreach ( $targets as $target ) {
			foreach ( $held as $product_id => $product ) {
				if ( $product['network_id'] !== $target['network_id'] ) {
					continue;
				}
				$variation_network_id = $product['variation_network_id'] ?? '';
				if ( '' === $target['variation_network_id'] || $variation_network_id === $target['variation_network_id'] ) {
					return true;
				}
				// An order's record lists the parent beside the variation bought. The parent
				// says nothing about which variation that was, so an identified one answers for it.
				if ( '' === $variation_network_id && ! in_array( (int) $product_id, $identified, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * What a rule's products ask of a purchase on another site.
	 *
	 * @param array $product_ids Local product IDs.
	 * @return array[] One for each product linked to the network, with its 'network_id' and,
	 *                 for a variation with an ID of its own, 'variation_network_id'.
	 */
	private static function get_rule_targets( $product_ids ) {
		$targets = [];
		foreach ( $product_ids as $product_id ) {
			$network_id = Product_Admin::get_network_id( $product_id );
			if ( '' !== $network_id ) {
				$targets[] = [
					'network_id'           => $network_id,
					'variation_network_id' => Product_Admin::get_variation_network_id( $product_id ),
				];
			}
		}
		return $targets;
	}

	/**
	 * Tell a publisher in the gate editor when a variation a rule names cannot be told from
	 * the product's other variations on another site, or has no counterpart there.
	 *
	 * @param array  $options Options of an access rule, each with a value.
	 * @param string $slug    Rule slug.
	 * @return array Options, with a 'notice' on each such variation.
	 */
	public static function add_variation_notices( $options, $slug ) {
		if ( ! in_array( $slug, [ 'subscription', 'one_time_purchase' ], true ) ) {
			return $options;
		}
		$linked_sites = self::get_sites_selling_variations();
		if ( ! $linked_sites ) {
			return $options;
		}
		update_meta_cache( 'post', array_filter( array_map( 'intval', array_column( $options, 'value' ) ) ) );
		foreach ( $options as $key => $option ) {
			$variation_id = (int) ( $option['value'] ?? 0 );
			$sites        = $linked_sites[ Product_Admin::get_network_id( $variation_id ) ] ?? [];
			if ( ! $sites || 'product_variation' !== get_post_type( $variation_id ) ) {
				continue;
			}
			$notice = self::get_variation_notice( $variation_id, $sites );
			if ( '' !== $notice ) {
				$options[ $key ]['notice'] = $notice;
			}
		}
		return $options;
	}

	/**
	 * The caution for a rule that names a variation.
	 *
	 * @param int     $variation_id Local variation linked to the network.
	 * @param array[] $sites        Sites selling variations of the same product; see get_sites_selling_variations().
	 * @return string Empty when purchases on every site are matched by variation.
	 */
	private static function get_variation_notice( $variation_id, $sites ) {
		$product_name = wp_specialchars_decode( get_post_field( 'post_title', wp_get_post_parent_id( $variation_id ) ), ENT_QUOTES );
		$network_id   = Product_Admin::get_variation_network_id( $variation_id );
		$notices      = [];
		$get_names    = fn( $urls ) => array_map( [ Sites::class, 'get_site_name' ], $urls );

		$sites_missing_ids = $get_names( array_keys( array_filter( $sites, fn( $site ) => $site['is_missing_ids'] ) ) );
		if ( '' === $network_id ) {
			array_unshift( $sites_missing_ids, wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		}
		if ( $sites_missing_ids ) {
			$notices[] = sprintf(
				/* translators: 1: product name, 2: list of site names. */
				__( 'For purchases of %1$s on other network sites, this rule can also count variations it does not name. To count only variations it names, give each variation a Network ID, and use the same ID for the same variation on every site. IDs are missing on: %2$s. If a site has them all, update the product there.', 'newspack-network' ),
				$product_name,
				wp_sprintf( '%l', $sites_missing_ids )
			);
		}

		// A variation without an ID still counts by product, but one with another ID doesn't.
		$has_other_ids_only  = fn( $site ) => array_diff( $site['ids'], [ '' ] ) && ! in_array( $network_id, $site['ids'], true );
		$sites_without_match = '' === $network_id ? [] : $get_names( array_keys( array_filter( $sites, $has_other_ids_only ) ) );
		if ( $sites_without_match ) {
			$notices[] = sprintf(
				/* translators: 1: product name, 2: Network ID, 3: list of site names. */
				__( 'No variation of %1$s has the Network ID "%2$s" on: %3$s. Purchases of variations with another ID do not count as this one. If one of them is the same variation, change its ID to this one.', 'newspack-network' ),
				$product_name,
				$network_id,
				wp_sprintf( '%l', $sites_without_match )
			);
		}
		return implode( ' ', $notices );
	}

	/**
	 * The other sites that sell variations of a linked product.
	 *
	 * A product without variations is left out: there is nothing to tell apart. A product
	 * whose site has not reported its variations counts as missing their IDs.
	 *
	 * @return array[] Keyed by the product's Network ID, then by site URL. Each has
	 *                 'is_missing_ids', and the variations' own Network IDs in 'ids'.
	 */
	private static function get_sites_selling_variations() {
		$linked_sites = [];
		foreach ( (array) get_option( Product_Updated::OPTION_NAME, [] ) as $site => $products ) {
			if ( Sites::is_current_site( $site ) ) {
				continue;
			}
			foreach ( $products as $product ) {
				$network_id    = $product['network_id'] ?? '';
				$variation_ids = $product['variation_ids'] ?? null;
				// Only the entry of a product, not of a variation, has a name.
				if ( empty( $network_id ) || ! isset( $product['name'] ) || [] === $variation_ids ) {
					continue;
				}
				$ids  = array_map( fn( $id ) => $products[ $id ]['variation_network_id'] ?? '', (array) $variation_ids );
				$seen = $linked_sites[ $network_id ][ $site ] ?? [
					'is_missing_ids' => false,
					'ids'            => [],
				];

				$linked_sites[ $network_id ][ $site ] = [
					'is_missing_ids' => $seen['is_missing_ids'] || null === $variation_ids || in_array( '', $ids, true ),
					'ids'            => array_merge( $seen['ids'], $ids ),
				];
			}
		}
		return $linked_sites;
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

		$targets = [
			[
				'network_id'           => $network_id,
				'variation_network_id' => '',
			],
		];
		foreach ( $network_subscriptions as $site => $subscriptions ) {
			foreach ( $subscriptions as $subscription ) {
				if ( self::products_match( $site, $subscription['products'] ?? [], $targets ) ) {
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
