<?php
/**
 * Newspack Network group subscription seats.
 *
 * @package Newspack
 */

namespace Newspack_Network\Woocommerce_Subscriptions;

use Newspack\Data_Events;
use Newspack_Network\Content_Gate\Access;
use Newspack_Network\Site_Role;
use Newspack_Network\Woocommerce\Events as Woo_Events;

/**
 * Reports each change to a seat on one of this site's group subscriptions, so the
 * member can read on the other network sites as the group's owner can.
 *
 * One event per member, shaped like a subscription event: the seat carries the
 * subscription's status, so a reading site applies the same status rules, while
 * keeping seats apart from the subscriptions a reader owns. Membership is user meta on
 * this site and changes through several routes (adding and removing members, leaving
 * a group, deleting a user), so the meta itself is watched. A deleted user is gone by
 * the end of the request, so the member's email is kept when the seat is queued and
 * the seat is reported as cancelled.
 *
 * A gift subscription's recipient holds a seat on it too, read through WooCommerce
 * Subscriptions' gifting class.
 */
class Group_Seats {

	/**
	 * Data Events action sent to the hub and pulled by nodes.
	 */
	const ACTION = 'newspack_node_group_seat_changed';

	/**
	 * Hook fired once per changed seat at the end of the request.
	 */
	const HOOK = 'newspack_network_group_seat_changed';

	/**
	 * User meta newspack-plugin records a member's group subscription IDs in
	 * (its `Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY`), read here directly
	 * rather than through that class: the WooCommerce Subscriptions status hook fires
	 * whether or not newspack-plugin is active, and calling its `get_members()` from
	 * there would be a fatal error without it.
	 */
	const MEMBER_META_KEY = '_newspack_group_subscription';

	/**
	 * Background action that finds the groups a product turned on or off.
	 */
	const PRODUCT_GROUPS_HOOK = 'newspack_network_product_groups_changed';

	/**
	 * Background action that reports the seats of one of those groups.
	 */
	const PRODUCT_GROUP_SEATS_HOOK = 'newspack_network_product_group_seats';

	/**
	 * Groups one run of the first action looks at before leaving the rest to the next run.
	 */
	const GROUPS_PER_RUN = 50;

	/**
	 * Seats that changed this request: user ID => [ subscription ID => true ].
	 *
	 * @var array
	 */
	private static $queue = [];

	/**
	 * Emails of the members in the queue, kept for any whose account is deleted before
	 * the seat is reported: user ID => email.
	 *
	 * @var string[]
	 */
	private static $emails = [];

	/**
	 * The site that handles this request, which every seat is reported as.
	 *
	 * @var int
	 */
	private static $site_id = 0;

	/**
	 * Initializer.
	 */
	public static function init() {
		self::$site_id = get_current_blog_id();
		add_action( 'init', [ __CLASS__, 'register_listener' ] );
		add_action( 'added_user_meta', [ __CLASS__, 'queue_from_meta' ], 10, 4 );
		add_action( 'delete_user_meta', [ __CLASS__, 'queue_from_meta_ids' ], 10, 3 );
		add_action( 'woocommerce_subscription_status_changed', [ __CLASS__, 'queue_subscription_members' ] );
		add_action( 'newspack_group_subscription_settings_updated', [ __CLASS__, 'queue_from_settings' ], 10, 2 );
		add_action( 'newspack_group_subscription_product_toggled', [ __CLASS__, 'schedule_product_groups' ] );
		add_action( self::PRODUCT_GROUPS_HOOK, [ __CLASS__, 'schedule_product_group_seats' ], 10, 2 );
		add_action( self::PRODUCT_GROUP_SEATS_HOOK, [ __CLASS__, 'report_product_group_seats' ], 10, 2 );
		add_action( 'newspack_subscription_readers_changed', [ __CLASS__, 'queue_readers' ], 10, 2 );
		add_action( 'set_user_role', [ __CLASS__, 'queue_user_seats' ] );
		add_action( 'add_user_role', [ __CLASS__, 'queue_user_seats' ] );
		add_action( 'remove_user_role', [ __CLASS__, 'queue_user_seats' ] );
		add_action( 'shutdown', [ __CLASS__, 'dispatch_queued' ] );
	}

	/**
	 * Register the Data Events listener that sends each seat to the hub.
	 */
	public static function register_listener() {
		if ( ! class_exists( 'Newspack\Data_Events' ) ) {
			return;
		}
		Data_Events::register_listener( self::HOOK, self::ACTION, [ __CLASS__, 'get_event_data' ] );
	}

	/**
	 * Queue a seat recorded by membership meta.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $user_id    User ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value A group subscription ID.
	 */
	public static function queue_from_meta( $meta_id, $user_id, $meta_key, $meta_value ) {
		if ( self::MEMBER_META_KEY === $meta_key ) {
			self::queue( $user_id, $meta_value );
		}
	}

	/**
	 * Queue the seats recorded by membership meta about to be deleted.
	 *
	 * Read before the rows go, since a deletion without a value removes every
	 * membership at once.
	 *
	 * @param int|int[] $meta_ids Meta IDs.
	 * @param int       $user_id  User ID.
	 * @param string    $meta_key Meta key.
	 */
	public static function queue_from_meta_ids( $meta_ids, $user_id, $meta_key ) {
		if ( self::MEMBER_META_KEY !== $meta_key ) {
			return;
		}
		foreach ( (array) $meta_ids as $meta_id ) {
			$meta = get_metadata_by_mid( 'user', $meta_id );
			if ( $meta ) {
				// The hook's user ID is 0 when the deletion matched rows by value alone.
				self::queue( $meta->user_id, $meta->meta_value );
			}
		}
	}

	/**
	 * Queue every seat a user holds when their roles change.
	 *
	 * Whether a member may hold a seat follows their roles (staff are excluded), so a
	 * promotion can end a seat with no membership change for the meta hooks to see.
	 *
	 * @param int $user_id User ID.
	 */
	public static function queue_user_seats( $user_id ) {
		foreach ( get_user_meta( $user_id, self::MEMBER_META_KEY, false ) as $subscription_id ) {
			self::queue( $user_id, $subscription_id );
		}
	}

	/**
	 * Queue every seat on a group subscription whose status changed.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public static function queue_subscription_members( $subscription_id ) {
		foreach ( self::get_member_ids( $subscription_id ) as $member_id ) {
			self::queue( $member_id, $subscription_id );
		}
	}

	/**
	 * Queue every seat on a group subscription turned on or off.
	 *
	 * @param \WC_Subscription|int $subscription Subscription.
	 * @param string[]             $changed_keys Settings that changed.
	 */
	public static function queue_from_settings( $subscription, $changed_keys ) {
		if ( ! in_array( 'enabled', (array) $changed_keys, true ) ) {
			return;
		}
		self::queue_subscription_members( is_object( $subscription ) ? $subscription->get_id() : $subscription );
	}

	/**
	 * Schedule a background look at the groups a product turned on or off. A product can
	 * have many, so the request that saves it loads none.
	 *
	 * @param int $product_id Product or variation ID.
	 */
	public static function schedule_product_groups( $product_id ) {
		if ( function_exists( 'as_enqueue_async_action' ) && Site_Role::has_role() && get_current_blog_id() === self::$site_id ) {
			as_enqueue_async_action( self::PRODUCT_GROUPS_HOOK, [ (int) $product_id, 0 ], 'newspack' );
		}
	}

	/**
	 * Schedule a report for each group that follows a product's group setting, so that one
	 * that fails costs no other group its report. A group with a setting of its own is
	 * left alone.
	 *
	 * Only groups whose subscription is active are covered: any other status gives no
	 * access on the other sites, and becoming active reports every seat anyway.
	 *
	 * @param int $product_id Product or variation ID.
	 * @param int $after_id   Subscription ID the previous run stopped at.
	 */
	public static function schedule_product_group_seats( $product_id, $after_id = 0 ) {
		if ( ! function_exists( 'wcs_get_subscription' ) || ! method_exists( 'Newspack\Group_Subscription_Settings', 'get_subscription_ids_with_members' ) ) {
			return;
		}
		$subscription_ids = \Newspack\Group_Subscription_Settings::get_subscription_ids_with_members( (int) $after_id, self::GROUPS_PER_RUN );
		// Queued before the batch, so a batch that dies doesn't take the later ones with it.
		if ( count( $subscription_ids ) === self::GROUPS_PER_RUN ) {
			as_enqueue_async_action( self::PRODUCT_GROUPS_HOOK, [ (int) $product_id, end( $subscription_ids ) ], 'newspack' );
		}
		foreach ( $subscription_ids as $subscription_id ) {
			$subscription = wcs_get_subscription( $subscription_id );
			if (
				$subscription
				&& in_array( $subscription->get_status(), Access::ACTIVE_STATUSES, true )
				&& \Newspack\Group_Subscription_Settings::inherits_toggle_from( $subscription, (int) $product_id )
			) {
				as_enqueue_async_action( self::PRODUCT_GROUP_SEATS_HOOK, [ (int) $product_id, $subscription_id ], 'newspack' );
			}
		}
	}

	/**
	 * Report every seat on a group whose product turned it on or off, and its owner if
	 * they gave up their seat.
	 *
	 * @param int $product_id      Product or variation ID.
	 * @param int $subscription_id Subscription ID.
	 */
	public static function report_product_group_seats( $product_id, $subscription_id ) {
		self::forget_cached( [ $product_id, $subscription_id ] );
		$subscription = function_exists( 'wcs_get_subscription' ) ? wcs_get_subscription( $subscription_id ) : false;
		if ( ! $subscription || ! class_exists( 'Newspack\Data_Events' ) ) {
			return;
		}
		self::queue_subscription_members( $subscription_id );
		self::dispatch_queued();
		Woo_Events::push_seatless_owner( $subscription );
		// The events are already in the hub's log, or in a node's webhook queue. This passes them
		// to any other handlers a group at a time, as one worker can run many of these actions.
		Data_Events::execute_queued_dispatches();
	}

	/**
	 * Drop this process's copies of products and subscriptions. A queue worker runs many
	 * actions, and Action Scheduler can't clear its memory between them with every object
	 * cache drop-in, so it could report a setting or a status that has changed since.
	 *
	 * @param int[] $ids Product and subscription IDs.
	 */
	private static function forget_cached( $ids ) {
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
			if ( class_exists( 'WC_Cache_Helper' ) ) {
				\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );
			}
			// With HPOS, subscriptions are in WooCommerce's order cache instead.
			if ( class_exists( 'Automattic\WooCommerce\Caches\OrderCache' ) ) {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
			}
		}
	}

	/**
	 * Queue the readers newspack-plugin says gained or lost a seat or gift on a subscription.
	 *
	 * @param int[]                $user_ids     User IDs.
	 * @param \WC_Subscription|int $subscription Subscription.
	 */
	public static function queue_readers( $user_ids, $subscription ) {
		foreach ( (array) $user_ids as $user_id ) {
			self::queue( $user_id, is_object( $subscription ) ? $subscription->get_id() : $subscription );
		}
	}

	/**
	 * Queue a seat, keeping the member's email in case the account goes before the seat is reported.
	 *
	 * @param int   $user_id         Member user ID.
	 * @param mixed $subscription_id Subscription ID.
	 */
	public static function queue( $user_id, $subscription_id ) {
		$user_id         = absint( $user_id );
		$subscription_id = absint( $subscription_id );
		if ( ! $user_id || ! $subscription_id ) {
			return;
		}
		// Seats are reported as the site that handled the request. For another site of a
		// multisite, that would describe whichever subscription has the same ID here.
		if ( get_current_blog_id() !== self::$site_id ) {
			return;
		}
		self::$queue[ $user_id ][ $subscription_id ] = true;
		if ( ! isset( self::$emails[ $user_id ] ) ) {
			$user = get_userdata( $user_id );
			if ( $user && $user->user_email ) {
				self::$emails[ $user_id ] = $user->user_email;
			}
		}
	}

	/**
	 * The email kept for a queued member.
	 *
	 * @param int $user_id Member user ID.
	 * @return string|null Null when none was kept.
	 */
	public static function get_queued_email( $user_id ) {
		return self::$emails[ absint( $user_id ) ] ?? null;
	}

	/**
	 * Report each queued seat once.
	 */
	public static function dispatch_queued() {
		$queued       = self::$queue;
		$emails       = self::$emails;
		self::$queue  = [];
		self::$emails = [];
		foreach ( $queued as $user_id => $subscription_ids ) {
			// Hand the kept email to the listener for the length of this member's reports.
			if ( isset( $emails[ $user_id ] ) ) {
				self::$emails[ $user_id ] = $emails[ $user_id ];
			}
			foreach ( array_keys( $subscription_ids ) as $subscription_id ) {
				do_action( self::HOOK, $user_id, $subscription_id );
			}
			unset( self::$emails[ $user_id ] );
		}
	}

	/**
	 * The event for a seat, from this site's current state.
	 *
	 * @param int $user_id         Member user ID.
	 * @param int $subscription_id Subscription ID.
	 * @return array|null Null when there's nothing to report.
	 */
	public static function get_event_data( $user_id, $subscription_id ) {
		$user_id         = absint( $user_id );
		$subscription_id = absint( $subscription_id );
		if ( ! function_exists( 'wcs_get_subscription' ) || ! class_exists( 'Newspack\Group_Subscription' ) || ! class_exists( 'Newspack\Group_Subscription_Settings' ) ) {
			return null;
		}
		// A deleted member has no account left, so the email kept at queue time stands in and the seat is gone.
		$user         = get_userdata( $user_id );
		$email        = $user ? $user->user_email : self::get_queued_email( $user_id );
		if ( ! $email ) {
			return null;
		}
		$subscription = wcs_get_subscription( $subscription_id );
		if ( ! $subscription ) {
			// Deleting an owner's account cancels and then force-deletes their subscriptions in the
			// same request, after the status change queued every seat; by now there is nothing to load,
			// and the members' seats are gone with it.
			return [
				'email'        => $email,
				'user_id'      => $user_id,
				'id'           => $subscription_id,
				'status_after' => 'cancelled',
				'products'     => [],
			];
		}
		$settings    = \Newspack\Group_Subscription_Settings::get_subscription_settings( $subscription );
		$seat_active = $user
			&& ! empty( $settings['enabled'] )
			&& in_array( $subscription_id, array_map( 'absint', get_user_meta( $user_id, self::MEMBER_META_KEY, false ) ), true )
			&& \Newspack\Group_Subscription::is_eligible_member( $user_id );
		// A gift's current recipient holds a seat whatever the group settings say.
		$seat_active = $seat_active || ( $user && self::get_gift_recipient_id( $subscription ) === $user_id );
		return self::build_event_data( $email, $user_id, $subscription, $seat_active );
	}

	/**
	 * The event payload for a seat.
	 *
	 * While the seat is active it carries the subscription's own status, so the
	 * reading site applies the same status rules it applies to owned subscriptions.
	 * A seat that is gone is reported as cancelled.
	 *
	 * @param string $email        Member email.
	 * @param int    $user_id      Member user ID.
	 * @param object $subscription The group subscription.
	 * @param bool   $seat_active  Whether the member still holds an eligible seat on an enabled group, or the gift.
	 * @return array
	 */
	public static function build_event_data( $email, $user_id, $subscription, $seat_active ) {
		return [
			'email'        => $email,
			'user_id'      => (int) $user_id,
			'id'           => (int) $subscription->get_id(),
			'status_after' => $seat_active ? $subscription->get_status() : 'cancelled',
			'products'     => Woo_Events::get_subscription_products( $subscription ),
		];
	}

	/**
	 * IDs of the users holding a seat on a subscription, from the meta itself
	 * (see MEMBER_META_KEY for why not newspack-plugin's `get_members()`), plus a
	 * gift's recipient.
	 *
	 * Keep `fields => 'ID'`: newspack-plugin's `get_members()` runs the same SQL, and
	 * WordPress caches user queries by their SQL alone, so a different `fields` shape
	 * here would hand each query the other's cached rows.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return int[]
	 */
	public static function get_member_ids( $subscription_id ) {
		$member_ids = array_map(
			'intval',
			get_users(
				[
					'fields'      => 'ID',
					'count_total' => false,
					'meta_query'  => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						[
							'key'   => self::MEMBER_META_KEY,
							'value' => absint( $subscription_id ),
						],
					],
				]
			)
		);
		$recipient_id = self::get_gift_recipient_id( $subscription_id );
		if ( $recipient_id && ! in_array( $recipient_id, $member_ids, true ) ) {
			$member_ids[] = $recipient_id;
		}
		return $member_ids;
	}

	/**
	 * The recipient of a gift subscription, read through WooCommerce Subscriptions only,
	 * which works whether or not newspack-plugin is active.
	 *
	 * @param \WC_Subscription|int $subscription Subscription or its ID.
	 * @return int 0 when it isn't a gift or its recipient has no account.
	 */
	private static function get_gift_recipient_id( $subscription ) {
		if ( ! class_exists( 'WCS_Gifting' ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return 0;
		}
		$subscription = is_object( $subscription ) ? $subscription : wcs_get_subscription( $subscription );
		$recipient_id = $subscription ? \WCS_Gifting::get_recipient_user( $subscription ) : '';
		// The meta can be '' or '0' on a subscription that was never a gift.
		return is_numeric( $recipient_id ) ? absint( $recipient_id ) : 0;
	}
}
