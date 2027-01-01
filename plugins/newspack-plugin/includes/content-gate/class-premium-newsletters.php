<?php
/**
 * Premium Newsletters.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack_Newsletters_Contacts;
use Newspack_Newsletters_Subscription;
use Newspack\Newsletters\Subscription_List;

defined( 'ABSPATH' ) || exit;

/**
 * Premium Newsletters integration and access control.
 *
 * Registers filters, data-event handlers, and scheduled hooks for premium newsletters.
 */
class Premium_Newsletters {
	/**
	 * Cache of premium newsletter gates.
	 *
	 * @var array|null
	 */
	private static $gates = null;

	/**
	 * Gated lists each reader passed just before their integration data
	 * changed, keyed by user ID. Lives for the one store call it brackets.
	 *
	 * @var array<int, int[]>
	 */
	private static $lists_passed_before_change = [];

	/**
	 * Cache of restricted lists.
	 *
	 * @var int[]
	 */
	private static $restricted_lists = [];

	/**
	 * Why the sign-up being filtered lost a gated list, if it did. One of
	 * 'not_own_address', 'no_access', or '' when nothing was refused.
	 *
	 * Read when the refusal is turned into a message for the reader.
	 *
	 * @var string
	 */
	private static $sign_up_refusal = '';

	/**
	 * The address, lowercased, that $sign_up_refusal was recorded for.
	 *
	 * A sign-up that never reaches filter_subscribe_lists() resets nothing, yet its
	 * error can carry the same code. Keeping the address lets the message callback
	 * claim only an error raised for the address the refusal was recorded for.
	 *
	 * @var string
	 */
	private static $sign_up_refusal_email = '';

	/**
	 * Hook name for the scheduled access check action.
	 */
	const SCHEDULED_HOOK = 'newspack_premium_newsletters_access_check';

	/**
	 * WP option key for the queue of pending access checks.
	 * Stores one entry per reader; see normalize_queue_entry() for the shapes.
	 */
	const QUEUE_OPTION = 'newspack_premium_newsletters_access_check_queue';

	/**
	 * WP option key for the site-wide auto-signup setting: whether a reader who gains
	 * access to a restricted list is added to it. A gate set to "default" follows it.
	 * Stores: bool (1 or 0); absent reads as on, so read it through
	 * is_site_auto_signup_on().
	 */
	const AUTO_SIGNUP_OPTION = 'newspack_premium_newsletters_auto_signup';

	/**
	 * Log a warning once the queue exceeds this many unique user IDs.
	 */
	const MAX_QUEUE_SIZE = 500;

	/**
	 * How many times a reader's access check is tried before it is given up on.
	 * A check that fails stays queued for the next scheduled run, so with hourly
	 * runs this rides out an ESP outage of about four hours.
	 */
	const MAX_CHECK_ATTEMPTS = 5;

	/**
	 * Code of the failed access checks in the Newspack log.
	 */
	const FAILED_CHECK_LOG_CODE = 'newspack_premium_newsletters_access_check';

	/**
	 * Seconds a queue change waits for another request's change to finish.
	 */
	const QUEUE_LOCK_WAIT = 5;

	/**
	 * Queue-entry source tags. Each access-check queue entry records which event
	 * enqueued it so that downstream logic (e.g. consulting the renewal snapshot)
	 * can be scoped to the originating event instead of leaking into unrelated
	 * flows that happen to dequeue the same user. Plan-switch,
	 * one-time-purchase-ended, gift-removed and access-kept entries are
	 * remove-only: check_access() never adds lists for them, and they never
	 * replace another entry for the same user. A one-time purchase that ends, or a
	 * gift handed to someone else, can't grant access, and a status change between
	 * two statuses that both grant it leaves access as it was, so adding lists
	 * there would only re-add lists the reader had left;
	 * maybe_enqueue_access_check() covers the plan-switch and access-kept cases.
	 * A change to a reader's integration data is told apart the same way: it
	 * queues an access-gained entry only when the reader now passes a list they
	 * did not before, a remove-only access-lost entry when they only stopped
	 * passing some, and nothing when their lists are as they were.
	 */
	const SOURCE_RENEWAL                 = 'renewal';
	const SOURCE_SUBSCRIPTION_CHANGED    = 'subscription_changed';
	const SOURCE_DONATION_CHANGED        = 'donation_changed';
	const SOURCE_READER_VERIFIED         = 'reader_verified';
	const SOURCE_GROUP_MEMBERSHIP        = 'group_membership';
	const SOURCE_PLAN_SWITCH             = 'plan_switch';
	const SOURCE_ONE_TIME_PURCHASE       = 'one_time_purchase';
	const SOURCE_ONE_TIME_PURCHASE_ENDED = 'one_time_purchase_ended';
	const SOURCE_GIFT_RECEIVED           = 'gift_received';
	const SOURCE_GIFT_REMOVED            = 'gift_removed';
	const SOURCE_ACCESS_KEPT             = 'access_kept';
	const SOURCE_INTEGRATION_ACCESS_GAINED = 'integration_access_gained';
	const SOURCE_INTEGRATION_ACCESS_LOST   = 'integration_access_lost';

	/**
	 * WP option key for how far the one-time purchase lapse sweep has checked.
	 * Stores: array<string,int>, keyed by duration (e.g. '30 days'): the order
	 * creation time, as a Unix timestamp, up to which lapses have been queued.
	 */
	const ONE_TIME_PURCHASE_SWEEP_OPTION = 'newspack_premium_newsletters_one_time_purchase_sweep';

	/**
	 * Most pages of orders the lapse sweep reads for one duration in one run.
	 * Every paid order created in the window is loaded, not only one-time
	 * orders, so this bounds the run's memory; a sweep that reaches it resumes
	 * from the last order it read on the next run.
	 */
	const SWEEP_MAX_PAGES = 10;

	/**
	 * Orders per page in the lapse sweep. Tests shrink it to exercise the walk.
	 *
	 * @var int
	 */
	private static $sweep_page_size = 100;

	/**
	 * User meta key for the renewal-time snapshot of the contact's full ESP list
	 * membership. Captured by set_subscribed_lists() when a renewal fires; consulted
	 * by check_access() to suppress auto-signup of any restricted list the contact
	 * had unsubscribed from before the renewal. Cleared after a successful access
	 * check. Note: this stores the contact's complete ESP list set, not only the
	 * restricted lists — the auto-signup branch filters down to restricted lists
	 * at check time.
	 *
	 * Stores: string[] of public list IDs.
	 */
	const SUBSCRIBED_LISTS_META_KEY = '_newspack_newsletters_subscribed_lists';

	/**
	 * User meta key for the lists automatic sign-up has already added the reader to.
	 *
	 * Automatic sign-up adds a list to a reader at most once. After that, only the
	 * reader puts themselves back on it, so leaving the list, in My Account or
	 * through the ESP's own unsubscribe link, is never undone by a later access
	 * check. The record outlives the reader's access: a reader who lapses and
	 * regains access is not signed up again.
	 *
	 * Stores: int[] of list post IDs. Not prefixed per site: a table-prefix change
	 * on a site move would orphan a prefixed record and silently re-enable the
	 * re-adds, and Newspack sites are single-site.
	 */
	const AUTO_ADDED_LISTS_META_KEY = '_newspack_premium_newsletters_auto_added_lists';

	/**
	 * Option holding the progress of the seed that marks readers who had access
	 * before the auto-added record existed. Until it is done, holds
	 * [ 'last_user_id' => int, 'max_user_id' => int, 'list_ids' => int[] ]; then SEED_DONE.
	 */
	const SEED_OPTION = 'newspack_premium_newsletters_auto_added_seed';

	/**
	 * SEED_OPTION value once every reader has been seeded.
	 */
	const SEED_DONE = 'done';

	/**
	 * Hook for one batch of the seed.
	 */
	const SEED_HOOK = 'newspack_premium_newsletters_seed_auto_added';

	/**
	 * Readers per seed batch. Tests shrink it to exercise the batching.
	 *
	 * @var int
	 */
	private static int $seed_batch_size = 200;

	/**
	 * Seconds one seed run may spend before it hands the rest to the next run.
	 * Kept short of PHP's usual 30-second limit.
	 *
	 * @var int
	 */
	private static int $seed_time_budget = 20;

	/**
	 * Initialize.
	 */
	public static function init() {
		// Filter the subscription lists.
		add_filter( 'newspack_newsletters_subscription_lists', [ __CLASS__, 'filter_subscription_lists' ] );

		// Refuse sign-ups to gated lists unless the reader is signing up their own address.
		add_filter( 'newspack_newsletters_subscribe_lists', [ __CLASS__, 'filter_subscribe_lists' ], 10, 2 );

		// Tell a reader who was refused a premium list what to do about it.
		add_filter( 'newspack_newsletters_add_contact_reader_error_message', [ __CLASS__, 'filter_sign_up_error_message' ], 20, 3 );

		// Tell the Newsletter Subscription Form block which lists are gated.
		add_filter( 'newspack_newsletters_subscription_list_gates', [ __CLASS__, 'filter_list_gates' ] );

		// Before the default priority, so a site's own callback has the last word.
		add_filter( 'newspack_post_registration_newsletters_lists', [ __CLASS__, 'filter_signup_modal_lists' ], 5 );

		add_filter( 'newspack_newsletters_my_account_premium_cta_default_product', [ __CLASS__, 'filter_my_account_cta_default_product' ] );
		add_filter( 'newspack_newsletters_my_account_premium_cta_products', [ __CLASS__, 'filter_my_account_cta_products' ] );
		add_filter( 'newspack_newsletters_my_account_premium_cta_product_button', [ __CLASS__, 'filter_my_account_cta_product_button' ], 10, 5 );

		// Register Data Events handlers.
		add_action( 'init', [ __CLASS__, 'register_handlers' ] );

		// Re-check a reader whose integration data changed which lists they pass.
		add_action( 'newspack_integration_contact_data_before_change', [ __CLASS__, 'handle_integration_data_before_change' ], 10, 3 );
		add_action( 'newspack_integration_contact_data_changed', [ __CLASS__, 'handle_integration_data_changed' ], 10, 3 );

		// Register the scheduled-event callback (works for both WP cron and ActionScheduler).
		add_action( 'init', [ __CLASS__, 'register_access_check_event' ] );
		add_action( self::SCHEDULED_HOOK, [ __CLASS__, 'process_access_check_queue' ] );
		add_action( self::SEED_HOOK, [ __CLASS__, 'seed_auto_added_lists' ] );

		// Joining or leaving a group changes a reader's access without any Data Event
		// naming them, so the membership write itself has to trigger their check.
		add_action( 'added_user_meta', [ __CLASS__, 'maybe_enqueue_group_membership_check' ], 10, 3 );
		add_action( 'deleted_user_meta', [ __CLASS__, 'maybe_enqueue_group_membership_check' ], 10, 3 );
		add_action( 'newspack_group_subscription_owner_seat_changed', [ __CLASS__, 'handle_owner_seat_changed' ], 10, 2 );

		// Nor does handing a gift to another reader, or turning a group on or off.
		add_action( 'newspack_subscription_readers_changed', [ __CLASS__, 'handle_readers_changed' ], 10, 3 );

		// Clean up the queue option on plugin deactivation.
		add_action( 'newspack_deactivation', [ __CLASS__, 'unschedule_access_check_event' ] );
	}

	/**
	 * Get all active premium newsletter gates.
	 * If the results have been previously fetched, return the cached results.
	 *
	 * @return array The premium newsletter gates.
	 */
	public static function get_gates() {
		if ( null !== self::$gates ) {
			return self::$gates;
		}
		self::$gates = Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', true );
		return self::$gates;
	}

	/**
	 * Whether the site has any premium newsletter gate.
	 *
	 * Without one no list can be gated, so callers skip their per-list work. Only
	 * these gates can restrict a list: Content_Restriction_Control::get_post_gates()
	 * reads no others for a list post.
	 *
	 * Reads Content_Gate directly rather than get_gates(): that one memoizes in a
	 * static nothing clears outside tests, so a process that outlives a request
	 * would never see a gate published after its first check. Content_Gate's own
	 * cache is flushed on every post and meta write. That covers this check only:
	 * the per-list answer comes from Content_Restriction_Control's memo, another
	 * static nothing clears, so in such a process a list keeps the answer it got
	 * the first time it was judged.
	 *
	 * @return bool
	 */
	private static function has_newsletter_gates(): bool {
		return ! empty( Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', true ) );
	}

	/**
	 * Register Data Events handlers.
	 * To trigger an access check, add a handler for a Data Event that includes `user_id` in the data payload.
	 */
	public static function register_handlers() {
		Data_Events::register_handler( [ __CLASS__, 'set_subscribed_lists' ], 'subscription_renewal_attempt' );
		Data_Events::register_handler( [ __CLASS__, 'handle_product_subscription_changed' ], 'product_subscription_changed' );
		Data_Events::register_handler( [ __CLASS__, 'handle_donation_subscription_changed' ], 'donation_subscription_changed' );
		Data_Events::register_handler( [ __CLASS__, 'handle_reader_verified' ], 'reader_verified' );
		Data_Events::register_handler( [ __CLASS__, 'handle_woo_order_updated' ], 'woo_order_updated' );
	}

	/**
	 * Data Events handler for `product_subscription_changed`.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function handle_product_subscription_changed( $timestamp, $data, $client_id ) {
		self::maybe_enqueue_access_check( $timestamp, $data, $client_id, self::SOURCE_SUBSCRIPTION_CHANGED );
	}

	/**
	 * Data Events handler for `donation_subscription_changed`.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function handle_donation_subscription_changed( $timestamp, $data, $client_id ) {
		self::maybe_enqueue_access_check( $timestamp, $data, $client_id, self::SOURCE_DONATION_CHANGED );
	}

	/**
	 * Data Events handler for `reader_verified`.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function handle_reader_verified( $timestamp, $data, $client_id ) {
		self::maybe_enqueue_access_check( $timestamp, $data, $client_id, self::SOURCE_READER_VERIFIED );
	}

	/**
	 * Data Events handler for `woo_order_updated`.
	 *
	 * An order for a product a one-time purchase rule names grants access only
	 * while it counts as paid, so its buyer is checked when it starts or stops
	 * counting: on payment, and on a later refund or cancellation. The event
	 * fires once per line item; the queue keeps one entry per reader.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function handle_woo_order_updated( $timestamp, $data, $client_id ) {
		// Bail before the gate lookup; add_users_to_queue() would refuse the entry anyway.
		if ( ! self::is_access_control_active() ) {
			return;
		}
		$paid_statuses = self::get_paid_order_statuses();
		$was_paid      = in_array( $data['status_from'] ?? '', $paid_statuses, true );
		$is_paid       = in_array( $data['status'] ?? '', $paid_statuses, true );
		if ( $was_paid === $is_paid ) {
			return;
		}
		if ( ! in_array( (int) ( $data['product_id'] ?? 0 ), self::get_one_time_purchase_event_product_ids(), true ) ) {
			return;
		}
		// The event names a line item by its parent product, so a sibling of a gated
		// variation gets this far; the order's own line items settle it.
		$order = function_exists( 'wc_get_order' ) ? \wc_get_order( (int) ( $data['order_id'] ?? 0 ) ) : false;
		if ( ! $order instanceof \WC_Order || ! Access_Rules::order_has_product( $order, self::get_one_time_purchase_product_ids() ) ) {
			return;
		}
		self::add_users_to_queue(
			self::get_order_reader_ids( (int) $order->get_customer_id(), (string) $order->get_billing_email() ),
			$is_paid ? self::SOURCE_ONE_TIME_PURCHASE : self::SOURCE_ONE_TIME_PURCHASE_ENDED
		);
	}

	/**
	 * Queue a remove-only check for each reader whose one-time purchase access
	 * ran out since the last sweep.
	 *
	 * Runs as part of every scheduled queue run, so a lapse reaches the ESP
	 * within about an hour. The sweep keeps no state per order: it walks paid
	 * orders by creation date, so an order placed before the sweep existed is
	 * still checked when its access ends. A reader who bought again keeps their
	 * lists, because the check looks at all of their qualifying orders, not only
	 * the one that lapsed.
	 *
	 * The first sweep for a duration starts from that moment, so access that had
	 * already lapsed is not reconciled here. The position survives access control
	 * standing down, so lapses from that time are swept once it comes back.
	 *
	 * @return void
	 */
	public static function enqueue_lapsed_one_time_purchases(): void {
		if ( ! self::is_access_control_active() || ! function_exists( 'wc_get_orders' ) ) {
			return;
		}
		$positions = get_option( self::ONE_TIME_PURCHASE_SWEEP_OPTION, [] );
		$positions = is_array( $positions ) ? $positions : [];
		$now       = time();
		$updated   = [];
		foreach ( self::get_finite_one_time_purchase_rules() as $duration => $value ) {
			$cutoff   = (int) Access_Rules::get_one_time_purchase_cutoff( $value, $now );
			$position = isset( $positions[ $duration ] ) ? (int) $positions[ $duration ] : $cutoff;
			// A position ahead of the cutoff, for example after the site timezone changes,
			// comes back to it: orders between the two grant access again until the
			// cutoff reaches them, and their readers are owed a check then.
			$position = min( $position, $cutoff );
			if ( $cutoff > $position ) {
				// The rule grants only to orders created after the cutoff, so an order
				// created at the last position had lapsed already and one created a
				// second later is the first that may have lapsed since.
				$position = self::enqueue_readers_with_orders_between( $value['product_ids'], $position + 1, $cutoff );
			}
			$updated[ $duration ] = $position;
		}
		update_option( self::ONE_TIME_PURCHASE_SWEEP_OPTION, $updated, false );
	}

	/**
	 * Queue a remove-only check for the readers of each paid order, created in a
	 * time range, that contains one of the given products.
	 *
	 * @param int[] $product_ids Product IDs to look for.
	 * @param int   $start       Unix timestamp; orders created at or after it count.
	 * @param int   $end         Unix timestamp; orders created at or before it count.
	 *
	 * @return int The creation time the walk covered up to: $end, or earlier when
	 *             the page cap stopped it.
	 */
	private static function enqueue_readers_with_orders_between( array $product_ids, int $start, int $end ): int {
		$page_size = max( 1, (int) self::$sweep_page_size );
		$query     = [
			// Default order types include refunds, which copy the order's line items
			// but have no customer to check.
			'type'         => 'shop_order',
			'status'       => self::get_paid_order_statuses(),
			'date_created' => $start . '...' . $end,
			'orderby'      => 'date ID',
			'order'        => 'ASC',
			'limit'        => $page_size,
			'return'       => 'objects',
		];
		$user_ids     = [];
		$last_created = null;
		for ( $page = 1; $page <= self::SWEEP_MAX_PAGES; $page++ ) {
			$query['page'] = $page;
			$orders        = \wc_get_orders( $query );
			foreach ( $orders as $order ) {
				if ( ! $order instanceof \WC_Order ) {
					continue;
				}
				$last_created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : $last_created;
				if ( Access_Rules::order_has_product( $order, $product_ids ) ) {
					$user_ids = array_merge( $user_ids, self::get_order_reader_ids( (int) $order->get_customer_id(), (string) $order->get_billing_email() ) );
				}
			}
			if ( count( $orders ) < $page_size ) {
				self::add_users_to_queue( $user_ids, self::SOURCE_ONE_TIME_PURCHASE_ENDED );
				return $end;
			}
		}
		self::add_users_to_queue( $user_ids, self::SOURCE_ONE_TIME_PURCHASE_ENDED );
		if ( null === $last_created ) {
			return $end;
		}
		Logger::log(
			sprintf( 'One-time purchase lapse sweep read %d orders and continues on the next run.', $page_size * self::SWEEP_MAX_PAGES ),
			'PREMIUM-NEWSLETTERS'
		);
		// Orders created in the same second as the last one read may be on the next
		// page, so the next run starts from that second again. max() keeps the sweep
		// moving when one second holds more orders than a run reads: it skips that
		// second's remaining orders rather than re-reading the same ones forever.
		return max( $start, $last_created - 1 );
	}

	/**
	 * The one-time purchase rules of every premium newsletter gate that grants
	 * paid access.
	 *
	 * @return array<int, array{product_ids: int[], duration_value: int, duration_unit: string}> Sanitized rule values.
	 */
	private static function get_one_time_purchase_rules(): array {
		$rules = [];
		foreach ( self::get_gates() as $gate ) {
			if ( empty( $gate['custom_access']['active'] ) ) {
				continue;
			}
			foreach ( (array) ( $gate['custom_access']['access_rules'] ?? [] ) as $group ) {
				foreach ( (array) $group as $rule ) {
					if ( ! is_array( $rule ) || 'one_time_purchase' !== ( $rule['slug'] ?? '' ) ) {
						continue;
					}
					$value = Access_Rules::sanitize_one_time_purchase_value( $rule['value'] ?? [] );
					if ( ! empty( $value['product_ids'] ) ) {
						$rules[] = $value;
					}
				}
			}
		}
		return $rules;
	}

	/**
	 * The one-time purchase rules that can lapse, merged so each duration is
	 * swept once.
	 *
	 * Lifetime access never lapses, and a misconfigured duration never granted
	 * anything, so neither is returned.
	 *
	 * @return array<string, array{product_ids: int[], duration_value: int, duration_unit: string}> Sanitized
	 *         rule values keyed by duration, e.g. '30 days'.
	 */
	private static function get_finite_one_time_purchase_rules(): array {
		$rules = [];
		foreach ( self::get_one_time_purchase_rules() as $value ) {
			if ( ! is_int( Access_Rules::get_one_time_purchase_cutoff( $value ) ) ) {
				continue;
			}
			$duration = $value['duration_value'] . ' ' . $value['duration_unit'];
			if ( isset( $rules[ $duration ] ) ) {
				$value['product_ids'] = array_values( array_unique( array_merge( $rules[ $duration ]['product_ids'], $value['product_ids'] ) ) );
			}
			$rules[ $duration ] = $value;
		}
		return $rules;
	}

	/**
	 * Product and variation IDs that any one-time purchase rule names.
	 *
	 * @return int[]
	 */
	private static function get_one_time_purchase_product_ids(): array {
		$product_ids = [];
		foreach ( self::get_one_time_purchase_rules() as $value ) {
			$product_ids = array_merge( $product_ids, $value['product_ids'] );
		}
		return array_values( array_unique( $product_ids ) );
	}

	/**
	 * Product IDs that let a `woo_order_updated` event through to the order
	 * lookup. The event names a line item by its parent product, so a rule that
	 * names a variation is matched here through the variation's parent.
	 *
	 * @return int[]
	 */
	private static function get_one_time_purchase_event_product_ids(): array {
		$product_ids = self::get_one_time_purchase_product_ids();
		foreach ( $product_ids as $product_id ) {
			$parent_id = (int) wp_get_post_parent_id( $product_id );
			if ( $parent_id ) {
				$product_ids[] = $parent_id;
			}
		}
		return array_values( array_unique( $product_ids ) );
	}

	/**
	 * The readers an order counts toward: its customer, and the account whose
	 * email matches the billing email. The one-time purchase rule matches orders
	 * both ways, which is how a guest order grants access to an account.
	 *
	 * @param int    $customer_id   Order customer ID; 0 for a guest order.
	 * @param string $billing_email Order billing email.
	 *
	 * @return int[] User IDs.
	 */
	private static function get_order_reader_ids( int $customer_id, string $billing_email ): array {
		$user_ids = $customer_id ? [ $customer_id ] : [];
		if ( $billing_email ) {
			$user = get_user_by( 'email', $billing_email );
			if ( $user ) {
				$user_ids[] = (int) $user->ID;
			}
		}
		return array_values( array_unique( $user_ids ) );
	}

	/**
	 * Order statuses the one-time purchase rule counts as paid.
	 *
	 * @return string[]
	 */
	private static function get_paid_order_statuses(): array {
		return function_exists( 'wc_get_is_paid_statuses' ) ? \wc_get_is_paid_statuses() : [ 'processing', 'completed' ];
	}

	/**
	 * Remember which gated lists a reader passes before their integration data
	 * changes, so the change can be judged by what it did to their access.
	 *
	 * @param int                                     $user_id     Reader whose data is about to change.
	 * @param \Newspack\Reader_Activation\Integration $integration The integration the data came from.
	 * @param string[]                                $keys        Field keys about to change.
	 *
	 * @return void
	 */
	public static function handle_integration_data_before_change( $user_id, $integration, $keys ) {
		unset( self::$lists_passed_before_change[ $user_id ] );
		if ( ! self::can_integration_data_change_access( $integration, $keys ) ) {
			return;
		}
		self::$lists_passed_before_change[ $user_id ] = self::get_lists_reader_passes( (int) $user_id );
	}

	/**
	 * Queue an access check for a reader whose integration data changed which
	 * gated lists they pass.
	 *
	 * A reader who gained lists gets a check that can add those lists and no
	 * others, so auto-signup reaches the new one without touching a list they
	 * already had access to. One who only lost lists gets a remove-only check. One whose lists are as
	 * they were gets none: a full check adds every auto-signup list the reader
	 * passes and is not on, so running it for a change that left access alone
	 * would sign readers back up to lists they had left.
	 *
	 * @param int                                     $user_id     Reader whose data changed.
	 * @param \Newspack\Reader_Activation\Integration $integration The integration the data came from.
	 * @param string[]                                $keys        Field keys that changed.
	 *
	 * @return void
	 */
	public static function handle_integration_data_changed( $user_id, $integration, $keys ) {
		if ( ! isset( self::$lists_passed_before_change[ $user_id ] ) ) {
			return;
		}
		$before = self::$lists_passed_before_change[ $user_id ];
		unset( self::$lists_passed_before_change[ $user_id ] );

		$after  = self::get_lists_reader_passes( (int) $user_id );
		$gained = array_values( array_diff( $after, $before ) );
		if ( ! empty( $gained ) ) {
			self::add_users_to_queue( [ (int) $user_id ], self::SOURCE_INTEGRATION_ACCESS_GAINED, $gained );
		} elseif ( ! empty( array_diff( $before, $after ) ) ) {
			self::add_user_to_queue( $user_id, self::SOURCE_INTEGRATION_ACCESS_LOST );
		}
	}

	/**
	 * Whether a change to these fields of an integration can change a reader's
	 * access: gates govern access on this site, a list is gated, and one of the
	 * fields is exposed as an access rule.
	 *
	 * @param \Newspack\Reader_Activation\Integration $integration The integration the data came from.
	 * @param string[]                                $keys        Field keys.
	 *
	 * @return bool
	 */
	private static function can_integration_data_change_access( $integration, $keys ): bool {
		if ( ! $integration instanceof \Newspack\Reader_Activation\Integration || empty( $keys ) ) {
			return false;
		}
		if ( ! self::is_access_control_active() || empty( self::get_restricted_lists() ) ) {
			return false;
		}
		foreach ( $integration->get_enabled_incoming_fields() as $field ) {
			if ( $field->is_access_rule() && in_array( $field->get_key(), $keys, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The gated lists a reader passes right now.
	 *
	 * Asked twice in one request, either side of a change, so each answer has
	 * to be worked out afresh: the restriction check remembers a refusal for
	 * the rest of the request, which would hide access the change just granted
	 * and would hand the earlier refusal to an access check run later in the
	 * same request.
	 *
	 * @param int $user_id Reader.
	 *
	 * @return int[] List post IDs.
	 */
	private static function get_lists_reader_passes( int $user_id ): array {
		return Content_Restriction_Control::with_gate_resolution_isolated(
			function () use ( $user_id ) {
				$passed = [];
				foreach ( self::get_restricted_lists() as $list_id ) {
					if ( ! Content_Restriction_Control::is_post_restricted( false, $list_id, $user_id ) ) {
						$passed[] = (int) $list_id;
					}
				}
				return $passed;
			}
		);
	}

	/**
	 * Whether a queue entry from this source may only remove lists. See the
	 * SOURCE_* constants.
	 *
	 * @param string $source Queue entry source.
	 *
	 * @return bool
	 */
	private static function is_remove_only_source( string $source ): bool {
		return in_array( $source, [ self::SOURCE_PLAN_SWITCH, self::SOURCE_ONE_TIME_PURCHASE_ENDED, self::SOURCE_GIFT_REMOVED, self::SOURCE_ACCESS_KEPT, self::SOURCE_INTEGRATION_ACCESS_LOST ], true );
	}

	/**
	 * Filter the subscription lists to prevent premium newsletters from being shown when restricted
	 * or when their gate hides them.
	 *
	 * Newsletters builds every reader-facing list surface from the lists this returns: My Account,
	 * sign-up forms, registration and the post-checkout modal. Dropping a hidden list here is what
	 * keeps it off all of them. It also keeps a hidden list out of the set My Account removes a
	 * reader from when they save, so saving that form can never unsubscribe them from it.
	 *
	 * Admin screens keep every list, so an editor can still pick any of them. An admin-ajax
	 * request leaves hidden lists out ({@see leaves_hidden_lists_out()}), and keeps
	 * restricted lists as every admin request does.
	 *
	 * @param array $lists The lists.
	 *
	 * @return array The filtered lists.
	 */
	public static function filter_subscription_lists( $lists ) {
		if ( ! self::leaves_hidden_lists_out() ) {
			return $lists;
		}

		// With no gate of either kind, no list can be restricted, so skip the
		// per-list check entirely.
		if ( empty( self::get_gates() ) && empty( Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish' ) ) ) {
			return $lists;
		}

		// Restricted lists stand down on every admin request, admin-ajax included.
		$is_admin = is_admin();

		// Goes inert with the rest of gating (NPPD-1846). With Audience Management off
		// Access Control restricts nothing at all, and that includes premium lists:
		// restricted lists reappear in signup forms and anyone can join them. That is
		// the intended feature, not a leak — "Audience Management off" is meant to be
		// indistinguishable, for readers, from never having enabled Access Control.
		// The disable confirmation says so before the publisher commits to it.
		$lists = array_values(
			array_filter(
				$lists,
				function( $list ) use ( $is_admin ) {
					return ( $is_admin || ! Content_Restriction_Control::is_post_restricted( false, $list->get_id() ) )
						&& ! self::is_list_hidden( $list->get_id() );
				}
			)
		);
		return $lists;
	}

	/**
	 * Whether lists hidden from readers are left out of this request.
	 *
	 * Admin screens show them, so an editor can still pick any list. An admin-ajax
	 * request isn't an admin screen. Background jobs run under admin-ajax (Action
	 * Scheduler's async runner, Data Events' remote-post dispatch) as well as WP-Cron,
	 * where is_admin() is false. Treating admin-ajax the same way leaves hidden lists
	 * out under either runner, so a job that rewrites a reader's lists from this set
	 * can't drop a hidden one. The access check still adds and removes readers on
	 * hidden lists ({@see is_list_hidden()}). Restricted lists are unaffected:
	 * filter_subscription_lists() keeps them on any admin request. No first-party
	 * reader page renders through admin-ajax.
	 *
	 * The lists filter and the list-gates filter both ask this. The Subscribe block's
	 * "show premium lists" mode only works when they agree.
	 *
	 * @return bool
	 */
	private static function leaves_hidden_lists_out(): bool {
		return ! is_admin() || wp_doing_ajax();
	}

	/**
	 * Remove lists a reader may not join from a sign-up.
	 *
	 * Display is all filter_subscription_lists() decides. Without this, a request
	 * naming a gated list's ID subscribes the contact anyway, and they stay
	 * subscribed until a later event queues their access check.
	 *
	 * A gated list can be joined only by the logged-in reader signing up their
	 * own address, and only if their account has access. The submitted address is
	 * compared with the session reader's own and nothing more: the account behind
	 * it, if there is one, is never looked up. If the result depended on that
	 * account, anyone could submit another person's address and learn from it
	 * whether that person has access.
	 *
	 * @param string[] $lists   Public IDs of the lists requested.
	 * @param array    $contact Contact information, with an `email` key.
	 *
	 * @return string[] The lists the sign-up may proceed with.
	 */
	public static function filter_subscribe_lists( $lists, $contact = [] ) {
		// Reset before any early return, so a refusal recorded here is never read for a later sign-up.
		self::$sign_up_refusal       = '';
		self::$sign_up_refusal_email = '';
		if ( ! is_array( $lists ) || empty( $lists ) || ! self::is_access_control_active() ) {
			return $lists;
		}
		if ( ! self::has_newsletter_gates() ) {
			return $lists;
		}
		if ( ! class_exists( 'Newspack\Newsletters\Subscription_Lists' ) || ! method_exists( 'Newspack\Newsletters\Subscription_List', 'from_public_id' ) ) {
			return $lists;
		}
		$session_user   = wp_get_current_user();
		$email          = is_array( $contact ) && isset( $contact['email'] ) && is_string( $contact['email'] ) ? trim( $contact['email'] ) : '';
		$is_own_address = $session_user->exists() && '' !== $email && 0 === strcasecmp( $email, $session_user->user_email );

		return array_values(
			array_filter(
				$lists,
				function ( $public_id ) use ( $is_own_address, $session_user, $email ) {
					$list = Subscription_List::from_public_id( $public_id );
					// A public ID can name any post, not only a list. Judging those would
					// turn a sign-up attempt into a way to probe every gate on the site,
					// so anything that isn't a list passes through unjudged.
					if ( ! $list || \Newspack\Newsletters\Subscription_Lists::CPT !== get_post_type( $list->get_id() ) ) {
						return true;
					}
					if ( ! Content_Restriction_Control::post_has_restrictions( false, $list->get_id() ) ) {
						return true;
					}
					// The reason comes from the same two facts as the rule: whether this is the
					// session reader's own address, and whether that reader has access. The
					// access check stays behind the address check, so it never runs for an
					// address that isn't theirs.
					if ( ! $is_own_address ) {
						self::$sign_up_refusal       = 'not_own_address';
						self::$sign_up_refusal_email = strtolower( $email );
						return false;
					}
					if ( Content_Restriction_Control::is_post_restricted( false, $list->get_id(), $session_user->ID ) ) {
						self::$sign_up_refusal       = 'no_access';
						self::$sign_up_refusal_email = strtolower( $email );
						return false;
					}
					return true;
				}
			)
		);
	}

	/**
	 * Replace the generic sign-up error with one that explains a premium list
	 * refusal.
	 *
	 * The generic message tells a refused reader nothing. These two say what
	 * happened, and neither says anything about another account's access: the
	 * first goes to every request for an address that is not the session
	 * reader's, whatever that address's account can read, and the second is
	 * about the session reader's own account.
	 *
	 * They do tell a new address from a registered one. A sign-up form can
	 * create an account for a new address and sign the visitor in as it before
	 * the lists are checked, so that visitor gets the second message. The same
	 * response already says as much: it carries the new reader's login cookie.
	 *
	 * @param string $message   The reader-facing message so far.
	 * @param array  $params    Details of the sign-up request, with an `email` key.
	 * @param mixed  $raw_error The error the sign-up produced.
	 *
	 * @return string
	 */
	public static function filter_sign_up_error_message( $message, $params = [], $raw_error = null ) {
		if ( ! is_wp_error( $raw_error ) || 'newspack_newsletters_lists_not_allowed' !== $raw_error->get_error_code() ) {
			return $message;
		}
		$email = is_array( $params ) && isset( $params['email'] ) && is_string( $params['email'] ) ? strtolower( trim( $params['email'] ) ) : '';
		if ( '' === self::$sign_up_refusal || $email !== self::$sign_up_refusal_email ) {
			return $message;
		}
		if ( 'not_own_address' === self::$sign_up_refusal ) {
			return __( 'Sign in with this email address to subscribe to premium newsletters.', 'newspack-plugin' );
		}
		if ( 'no_access' === self::$sign_up_refusal ) {
			return __( 'This account doesn\'t include access to premium newsletters.', 'newspack-plugin' );
		}
		return $message;
	}

	/**
	 * Report the premium newsletter gates that restrict each subscription list.
	 *
	 * Uses the same matcher that decides access, so a gate is listed here exactly
	 * when it can restrict the list: published, with registration or paid access
	 * switched on, and content rules that match. The one exception is a request that
	 * isn't an admin screen ({@see leaves_hidden_lists_out()}), where a list hidden
	 * from readers is left out of the map, so the Subscribe block's "show premium
	 * lists" mode never renders it.
	 *
	 * @param array[] $list_gates Gates keyed by public list ID.
	 *
	 * @return array[] Gates keyed by public list ID. Each gate has `id` and `title`,
	 *                 plus `edit_url` for users who can open the wizard.
	 */
	public static function filter_list_gates( $list_gates ) {
		$list_gates = is_array( $list_gates ) ? $list_gates : [];
		if ( ! self::is_access_control_active() || ! class_exists( 'Newspack\Newsletters\Subscription_Lists' ) ) {
			return $list_gates;
		}
		if ( ! self::has_newsletter_gates() ) {
			return $list_gates;
		}
		// The Premium Newsletters wizard's capability and page slug. The link goes
		// to the wizard's edit route rather than the gate's post editor, which
		// edits the layout readers see and not the gate's rules.
		$can_edit = current_user_can( Capabilities::MANAGE_ACCESS_CONTROL );
		foreach ( \Newspack\Newsletters\Subscription_Lists::get_all() as $list ) {
			// The marker must mean the same thing as the sign-up check, which honors
			// a list marked exempt. get_post_gates() alone would mark it as gated
			// while anyone can join it.
			if ( ! Content_Restriction_Control::post_has_restrictions( false, $list->get_id() ) ) {
				continue;
			}
			// The editor reads this map from an admin request and keeps the gate, so it
			// can still name a hidden list.
			if ( self::leaves_hidden_lists_out() && self::is_list_hidden( $list->get_id() ) ) {
				continue;
			}
			$gates = Content_Restriction_Control::get_post_gates( $list->get_id() );
			if ( empty( $gates ) ) {
				continue;
			}
			$list_gates[ $list->get_public_id() ] = array_map(
				function ( $gate ) use ( $can_edit ) {
					$item = [
						'id'    => (int) $gate['id'],
						'title' => (string) $gate['title'],
					];
					if ( $can_edit ) {
						$item['edit_url'] = admin_url( 'admin.php?page=newspack-premium-newsletters#/edit/' . (int) $gate['id'] );
					}
					return $item;
				},
				array_values( $gates )
			);
		}
		return $list_gates;
	}

	/**
	 * Default the Newsletters page's subscribe link to the primary subscription
	 * tier product, as the countdown banner does.
	 *
	 * @param int $product_id Product ID, or 0 for none.
	 *
	 * @return int
	 */
	public static function filter_my_account_cta_default_product( $product_id ) {
		if ( ! empty( $product_id ) || ! class_exists( 'Newspack\Subscriptions_Tiers' ) ) {
			return $product_id;
		}
		$product = Subscriptions_Tiers::get_primary_subscription_tier_product();
		return $product ? (int) $product->get_id() : $product_id;
	}

	/**
	 * Offer the same products for the Newsletters page's subscribe link as the
	 * content gate and countdown banner settings do, leaving out the unpublished
	 * ones the link can't check out.
	 *
	 * @param array[] $products Each with a `label` and a `value`.
	 *
	 * @return array[]
	 */
	public static function filter_my_account_cta_products( $products ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return $products;
		}
		$published = array_filter(
			Content_Gate::get_purchasable_product_options(),
			function ( $option ) {
				$product = \wc_get_product( $option['value'] );
				return $product && 'publish' === $product->get_status();
			}
		);
		return array_merge( is_array( $products ) ? $products : [], array_values( $published ) );
	}

	/**
	 * Render the Newsletters page's subscribe link as a modal checkout for a
	 * published product, the way the countdown banner's button works. A reader who
	 * already holds a tier of the primary subscription gets the upgrade flow instead.
	 *
	 * @param string $button     Button markup so far.
	 * @param int    $product_id Product ID.
	 * @param string $label      Link label, as plain text.
	 * @param string $classes    Link classes.
	 * @param string $page_url   URL of the Newsletters page, where the upgrade flow opens.
	 *
	 * @return string
	 */
	public static function filter_my_account_cta_product_button( $button, $product_id, $label, $classes, $page_url = '' ) {
		// Both the checkout and the upgrade flow open in the modal checkout.
		if ( '' !== $button || ! function_exists( 'wc_get_product' ) || ! class_exists( 'Newspack_Blocks\Modal_Checkout' ) ) {
			return $button;
		}
		$product = \wc_get_product( $product_id );
		if ( ! $product || 'publish' !== $product->get_status() ) {
			return $button;
		}
		$icon = (string) Newspack_UI_Icons::get_svg( 'arrowRight' );
		if ( self::should_upgrade_instead( $product ) ) {
			return sprintf(
				'<a href="%1$s" class="%2$s">%3$s</a>',
				esc_url( Subscriptions_Tiers::get_upgrade_subscription_url( null, $page_url ) ),
				esc_attr( $classes ),
				Content_Gate::get_label_with_icon( (string) $label, $icon )
			);
		}
		$markup = Content_Gate::get_modal_checkout_button( $product, (string) $label, (string) $classes, $icon );
		return '' !== $markup ? $markup : $button;
	}

	/**
	 * Whether the reader owns a tier of the primary subscription, so the subscribe
	 * link should switch that subscription rather than sell a second one. A group
	 * member sees the owner's subscription among their own but can't switch it, so
	 * only a subscription the reader owns counts.
	 *
	 * @param \WC_Product $product Product the link checks out: the primary subscription or one of its tiers.
	 *
	 * @return bool
	 */
	private static function should_upgrade_instead( \WC_Product $product ): bool {
		if ( ! is_user_logged_in() || ! class_exists( 'Newspack\Subscriptions_Tiers' ) ) {
			return false;
		}
		$primary = Subscriptions_Tiers::get_primary_subscription_tier_product();
		if ( ! $primary ) {
			return false;
		}
		$tier_ids = array_map( 'intval', array_merge( [ $primary->get_id() ], $primary->get_children() ) );
		if ( ! in_array( (int) $product->get_id(), $tier_ids, true ) ) {
			return false;
		}
		return null !== Subscriptions_Tiers::get_owned_subscription( $primary );
	}

	/**
	 * Given a local list ID, return the public list ID.
	 *
	 * @param string $list_id The local list ID.
	 *
	 * @return string|null The public list ID, or null if $list_id is not a valid local list ID.
	 */
	private static function get_public_id( $list_id ) {
		if ( ! class_exists( 'Newspack\Newsletters\Subscription_List' ) ) {
			return null;
		}
		$list = new Subscription_List( $list_id );
		if ( ! $list ) {
			return null;
		}
		return $list->get_public_id();
	}

	/**
	 * Add a user to the given lists.
	 *
	 * @param string   $email The email address of the user.
	 * @param string[] $lists_to_add The list IDs to add the user to.
	 * @param string[] $lists_to_remove The list IDs to remove the user from.
	 * @param string   $context The context of the action.
	 *
	 * @return bool|\WP_Error True when there was nothing to do or the contacts API
	 *                       reported success, WP_Error when the ESP could not say
	 *                       which lists the reader is on or refused the change, or
	 *                       when the provider can't change lists at all. That
	 *                       last error means nothing reached the ESP, and that
	 *                       trying again would fail the same way.
	 */
	private static function add_and_remove_lists( $email, $lists_to_add, $lists_to_remove, $context = 'Updating premium newsletter lists' ) {
		if ( ! self::is_newsletters_available() ) {
			return true;
		}
		if ( empty( $lists_to_add ) && empty( $lists_to_remove ) ) {
			return true;
		}
		if ( ! Newspack_Newsletters_Subscription::has_subscription_management() ) {
			return new \WP_Error( Reader_Activation\Integrations\ESP::LIST_MANAGEMENT_UNSUPPORTED_ERROR_CODE, 'The email service provider cannot change a contact\'s lists.' );
		}
		$lists_to_add    = array_map( [ __CLASS__, 'get_public_id' ], $lists_to_add );
		$lists_to_remove = array_map( [ __CLASS__, 'get_public_id' ], $lists_to_remove );
		$current_lists   = Newspack_Newsletters_Subscription::get_contact_lists( $email );
		if ( is_wp_error( $current_lists ) ) {
			return $current_lists;
		}
		if ( ! is_array( $current_lists ) ) {
			$current_lists = [];
		}
		// Providers answer a failed lookup with an empty list, the same as for a
		// reader they have no contact for. Removing nothing is right only for the
		// second, so a reader who seems to be on no list is looked up by contact.
		// This catches a provider that is down for both requests. It does not catch
		// a list request that fails after the contact was found, as ActiveCampaign's
		// separate one can: only the provider can report that.
		if ( empty( $current_lists ) && ! empty( array_filter( $lists_to_remove ) ) ) {
			$contact = Newspack_Newsletters_Subscription::get_contact_data( $email );
			if ( is_wp_error( $contact ) && ! self::is_contact_not_found_error( $contact ) ) {
				return $contact;
			}
		}

		// No need to add the user to lists they are already subscribed to.
		$lists_to_add = array_values( array_diff( array_filter( $lists_to_add ), $current_lists ) );

		// No need to remove the user from lists they're not subscribed to.
		$lists_to_remove = array_values( array_intersect( array_filter( $lists_to_remove ), $current_lists ) );

		if ( empty( $lists_to_add ) && empty( $lists_to_remove ) ) {
			return true;
		}

		return Newspack_Newsletters_Contacts::add_and_remove_lists( $email, $lists_to_add, $lists_to_remove, $context );
	}

	/**
	 * Whether an error from the ESP's contact lookup means it has no such contact,
	 * not that the lookup failed.
	 *
	 * Mailchimp, ActiveCampaign and Constant Contact each use their own code
	 * for it, and all three end in `_contact_not_found`. A provider with no such
	 * code has every lookup error treated as a failure. The same codes are listed
	 * one by one in Reader_Activation\Integrations\ESP, so a new provider's code
	 * goes there too.
	 *
	 * @param \WP_Error $error The error the contact lookup returned.
	 *
	 * @return bool
	 */
	public static function is_contact_not_found_error( \WP_Error $error ): bool {
		return str_ends_with( (string) $error->get_error_code(), '_contact_not_found' );
	}

	/**
	 * Whether the Newsletters plugin's contact API is loaded.
	 *
	 * @return bool
	 */
	private static function is_newsletters_available(): bool {
		return class_exists( 'Newspack_Newsletters_Contacts' ) && class_exists( 'Newspack_Newsletters_Subscription' );
	}

	/**
	 * Get the lists that content gates sign readers up to and take them off.
	 *
	 * Not every list that needs access: see {@see self::get_rule_list_ids()} for the ones
	 * left out. To find out whether a list needs access, use
	 * {@see Content_Restriction_Control::post_has_restrictions()}.
	 *
	 * @return int[] List post IDs.
	 */
	public static function get_restricted_lists() {
		if ( ! empty( self::$restricted_lists ) ) {
			return self::$restricted_lists;
		}
		$gates = self::get_gates();
		if ( empty( $gates ) ) {
			return [];
		}
		$restricted_lists = [];
		foreach ( $gates as $gate ) {
			foreach ( Content_Rules::get_gate_content_rules( $gate['id'] ) as $content_rule ) {
				$restricted_lists = array_merge( $restricted_lists, self::get_rule_list_ids( $content_rule ) );
			}
		}
		self::$restricted_lists = array_values( array_unique( $restricted_lists ) );
		return self::$restricted_lists;
	}

	/**
	 * The lists a premium newsletter gate's content rule signs readers up to and takes
	 * them off.
	 *
	 * A rule that restricts every list stores no IDs. Every list needs access then, but
	 * only the ones a reader could join count here: active, from the site's current
	 * email provider, and restricted by a gate. A list no gate restricts, such as an
	 * exempt one, is open to everyone, and the access check would sign everyone up to it.
	 *
	 * @param array $rule Content rule, as {@see Content_Rules::get_gate_content_rules()} returns it.
	 *
	 * @return int[] List post IDs.
	 */
	public static function get_rule_list_ids( array $rule ): array {
		if ( 'newsletters' !== ( $rule['slug'] ?? '' ) ) {
			return [];
		}
		if ( ! Content_Rules::is_all_lists_rule( $rule ) ) {
			return array_map( 'intval', (array) ( $rule['value'] ?? [] ) );
		}
		return array_values(
			array_filter(
				self::get_active_list_ids(),
				function ( $list_id ) {
					return Content_Restriction_Control::post_has_restrictions( false, $list_id );
				}
			)
		);
	}

	/**
	 * The active lists from the site's current email provider.
	 *
	 * @return int[] List post IDs.
	 */
	private static function get_active_list_ids(): array {
		if ( ! class_exists( 'Newspack\Newsletters\Subscription_Lists' ) ) {
			return [];
		}
		// Not get_configured_for_current_provider(): its filter drops the lists the
		// current user has no access to, and cron has no user. Newspack Newsletters
		// before 3.43.0 has no way to skip that filter.
		$lists = \Newspack\Newsletters\Subscription_Lists::get_filtered(
			function ( $list ) {
				return $list->is_active() && $list->is_configured_for_current_provider();
			}
		);
		return array_map(
			function ( $list ) {
				return (int) $list->get_id();
			},
			$lists
		);
	}

	/**
	 * Whether premium newsletter gates govern access on this site yet.
	 *
	 * Access still belongs to Woo Memberships until a site cuts over, so the
	 * restriction filter hands back whatever it was given while Memberships is
	 * active. That is harmless for a render decision and wrong for an access one:
	 * this class asks by passing `false`, which comes back reading as "nobody is
	 * restricted", and with auto-signup on that subscribes every queued reader to
	 * every gated list. Gates are safe to create ahead of a cutover only because
	 * everything here stands down until Memberships is gone.
	 *
	 * @return bool
	 */
	private static function is_access_control_active(): bool {
		return Content_Gate::is_gating_active() && ! Memberships::is_active();
	}

	/**
	 * Whether a gate hides a list from readers.
	 *
	 * Asked of the gates that currently restrict the list, so a draft gate, or one with
	 * neither registration nor paid access on, hides nothing. One gate that hides the
	 * list is enough, even when another gate covering it shows it. A list marked exempt
	 * is never hidden: Access Control does not govern it, and the sign-up check and the
	 * list markers already treat it that way. Hiding only changes what readers see: the
	 * access check still adds and removes readers on a hidden list.
	 *
	 * @param int $list_id List post ID.
	 *
	 * @return bool
	 */
	public static function is_list_hidden( int $list_id ): bool {
		// Gates are inert until they take over from Memberships: see is_access_control_active().
		if ( ! self::is_access_control_active() ) {
			return false;
		}
		if ( ! Content_Restriction_Control::post_has_restrictions( false, $list_id ) ) {
			return false;
		}
		foreach ( Content_Restriction_Control::get_post_gates( $list_id ) as $gate ) {
			if ( ! empty( $gate['hide_lists'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the site-wide auto-signup option is on.
	 *
	 * An option that was never saved reads as on. Every read of the option goes
	 * through here, so the access check, the editor's "Default" label and
	 * the migrator's summary can't disagree about a site that never saved it.
	 *
	 * @return bool
	 */
	public static function is_site_auto_signup_on(): bool {
		return (bool) get_option( self::AUTO_SIGNUP_OPTION, 1 );
	}

	/**
	 * Whether a gate signs readers up to its lists automatically.
	 *
	 * A gate set to "on" or "off" decides for itself. Any other value, including a
	 * gate saved before the setting existed, follows the site-wide option, so a site
	 * that never touches the per-gate setting behaves as it always has.
	 *
	 * @param array $gate Gate data from {@see Content_Gate::get_gate()}.
	 *
	 * @return bool
	 */
	private static function gate_signs_up_readers( array $gate ): bool {
		$mode = $gate['auto_signup'] ?? 'default';
		if ( 'on' === $mode ) {
			return true;
		}
		if ( 'off' === $mode ) {
			return false;
		}
		return self::is_site_auto_signup_on();
	}

	/**
	 * Whether a reader who has access to a list is signed up to it automatically.
	 *
	 * Callers ask this only after finding the reader unrestricted for the list, and
	 * a list can sit behind several gates. The gates that admit the reader by their
	 * own rules decide, so a reader who got in through a gate set to "off" is left
	 * to opt in themselves even when another gate covering the list is set to "on"
	 * and does not admit them. One admitting gate set to "on" is enough to sign them up.
	 *
	 * When no gate admits the reader by its own rules, they were let in some other way:
	 * a staff account that skips access checks, a user who can edit the list post, a
	 * list whose gates have no access mode on, or every gate refusing without a layout
	 * to show. The lists' own gates decide then, and any of them resolving to "on" signs
	 * the reader up. With every gate on "default" both paths reduce to the site-wide option,
	 * so that is returned without judging the reader against any gate.
	 *
	 * Callers ask only about a list a published gate covers. For any other list the answer
	 * is the site-wide option while no gate sets its own auto-signup, and false once one does.
	 *
	 * @param int $list_id List post ID.
	 * @param int $user_id Reader to decide for.
	 *
	 * @return bool
	 */
	public static function is_auto_signup_list( int $list_id, int $user_id ): bool {
		if ( ! self::has_auto_signup_override() ) {
			return self::is_site_auto_signup_on();
		}

		$admitting_gates = array_filter(
			Content_Restriction_Control::get_post_gates( $list_id ),
			function ( $gate ) use ( $user_id ) {
				return ! Content_Restriction_Control::evaluate_gate( $gate, $user_id )['restricted'];
			}
		);
		if ( ! empty( $admitting_gates ) ) {
			return self::any_gate_signs_up( $admitting_gates );
		}

		$list_gates = array_filter(
			Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', true ),
			function ( $gate ) use ( $list_id ) {
				foreach ( $gate['content_rules'] as $content_rule ) {
					if ( in_array( $list_id, self::get_rule_list_ids( $content_rule ), true ) ) {
						return true;
					}
				}
				return false;
			}
		);
		return self::any_gate_signs_up( $list_gates );
	}

	/**
	 * Whether any of the given gates signs readers up automatically.
	 *
	 * @param array[] $gates Gate data from {@see Content_Gate::get_gate()}.
	 *
	 * @return bool
	 */
	private static function any_gate_signs_up( array $gates ): bool {
		foreach ( $gates as $gate ) {
			if ( self::gate_signs_up_readers( $gate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether any published premium newsletter gate sets its own auto-signup.
	 *
	 * Reads Content_Gate directly, like can_any_list_auto_signup().
	 *
	 * @return bool
	 */
	private static function has_auto_signup_override(): bool {
		foreach ( Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', true ) as $gate ) {
			if ( in_array( $gate['auto_signup'] ?? 'default', [ 'on', 'off' ], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether auto-signup can apply to any list on the site.
	 *
	 * True when the site-wide option is on, or any gate is set to "on". It is the
	 * cheap test for work that only matters if some list might sign a reader up,
	 * such as the renewal snapshot and the per-list auto-signup lookup. Reads
	 * Content_Gate directly: its cache is flushed on every gate write, where
	 * self::$gates is not.
	 *
	 * @return bool
	 */
	public static function can_any_list_auto_signup(): bool {
		if ( self::is_site_auto_signup_on() ) {
			return true;
		}
		foreach ( Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', true ) as $gate ) {
			if ( 'on' === ( $gate['auto_signup'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check list access for the user.
	 *
	 * The renewal snapshot is only consulted when this access check was enqueued
	 * by a renewal event (source === SOURCE_RENEWAL). Other event flows that
	 * happen to dequeue the same user must not be silently filtered by a snapshot
	 * that was captured for a different reason.
	 *
	 * @param int    $user_id The ID of the user to check access for.
	 * @param string $source  The originating event source for this queue entry.
	 *                        One of the SOURCE_* constants, or empty string for
	 *                        legacy/untagged entries.
	 * @param int[]  $lists   The lists the reader gained from integration data. For
	 *                        SOURCE_INTEGRATION_ACCESS_GAINED they are the only ones
	 *                        the check may add; for SOURCE_RENEWAL they are added
	 *                        even though the renewal snapshot cannot name them.
	 *
	 * @return true|\WP_Error True when the reader's lists are as they should be,
	 *                        WP_Error when the ESP failed and the check has to run
	 *                        again, or when the provider can't change lists at
	 *                        all: see add_and_remove_lists().
	 */
	private static function check_access( $user_id, $source = '', $lists = [] ) {
		// Bail before any per-user or per-list lookup: see is_access_control_active().
		if ( ! self::is_access_control_active() ) {
			return true;
		}
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return true;
		}
		$restricted_lists = self::get_restricted_lists() ?? [];
		if ( empty( $restricted_lists ) ) {
			return true;
		}
		$is_renewal_check = self::SOURCE_RENEWAL === $source;
		$subscribed_lists = $is_renewal_check
			? get_user_meta( $user_id, self::SUBSCRIBED_LISTS_META_KEY, true )
			: '';
		// A remove-only check never adds lists; see the SOURCE_* constants. Nor does
		// any check while no list can sign a reader up, and asking that once here
		// spares judging the reader against every gate on every list. While the seed
		// waits, nothing yet tells a reader who left a list from one who never joined.
		$can_add_lists   = ! self::is_remove_only_source( $source ) && self::can_any_list_auto_signup() && ! self::is_seed_on_hold();
		$lists_to_add    = [];
		$lists_to_remove = [];
		$auto_added      = [];
		if ( $can_add_lists ) {
			self::maybe_seed_reader( (int) $user_id );
			$auto_added = self::get_auto_added_lists( (int) $user_id );
		}

		// When a renewal snapshot is present we need to compare each restricted list's
		// public ID against the snapshot. Build the local→public map once per run so
		// we don't instantiate a Subscription_List per list per user per cron tick.
		// Lists whose public ID can't be resolved are intentionally skipped from
		// auto-signup — they can't be matched against the snapshot, and silently
		// adding them would defeat the unsubscribe-respecting behavior.
		$restricted_public_ids = [];
		if ( is_array( $subscribed_lists ) ) {
			foreach ( $restricted_lists as $list_id ) {
				$public_id = self::get_public_id( $list_id );
				if ( null !== $public_id ) {
					$restricted_public_ids[ $list_id ] = $public_id;
				}
			}
		}

		foreach ( $restricted_lists as $list_id ) {
			if ( Content_Restriction_Control::is_post_restricted( false, $list_id, $user_id ) ) {
				if ( ! self::is_kept_by_on_hold_subscription( (int) $list_id, (int) $user_id ) ) {
					$lists_to_remove[] = $list_id;
				}
			} elseif (
				$can_add_lists
				&& ! in_array( (int) $list_id, $auto_added, true )
				&& self::is_auto_signup_list( (int) $list_id, (int) $user_id )
			) {
				// The reader passed every other list before the change too, so
				// not being on one of them is their choice.
				if ( self::SOURCE_INTEGRATION_ACCESS_GAINED === $source && ! in_array( (int) $list_id, $lists, true ) ) {
					continue;
				}
				if ( ! is_array( $subscribed_lists ) || in_array( (int) $list_id, $lists, true ) ) {
					$lists_to_add[] = $list_id;
				} elseif (
					isset( $restricted_public_ids[ $list_id ] )
					&& in_array( $restricted_public_ids[ $list_id ], $subscribed_lists, true )
				) {
					$lists_to_add[] = $list_id;
				}
			}
		}

		$email  = $user->user_email;
		$result = self::add_and_remove_lists( $email, $lists_to_add, $lists_to_remove );

		// $lists_to_add includes lists the reader is already on, and those count as
		// added too: leaving them later must stick. Only lists that reached the ESP
		// are recorded, so a failed call, a missing Newsletters plugin or a list with
		// no public ID leaves the sign-up for the next check.
		$sent_lists = self::is_newsletters_available() && ! is_wp_error( $result )
			? array_filter(
				$lists_to_add,
				function ( $list_id ) {
					return null !== self::get_public_id( $list_id );
				}
			)
			: [];
		if ( ! empty( $sent_lists ) ) {
			update_user_meta(
				$user_id,
				self::AUTO_ADDED_LISTS_META_KEY,
				array_values( array_unique( array_merge( $auto_added, array_map( 'intval', $sent_lists ) ) ) )
			);
		}

		// Only clear the renewal snapshot when this was a renewal-source check AND
		// the ESP call succeeded. Non-renewal sources never touch the snapshot, so
		// they can't accidentally consume it; provider failures leave the snapshot
		// in place so the next renewal-source enqueue still respects the unsubscribe.
		if ( $is_renewal_check && ! is_wp_error( $result ) ) {
			delete_user_meta( $user_id, self::SUBSCRIBED_LISTS_META_KEY );
		}
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Normalize a queue entry into [ user_id, source, lists, attempts ].
	 *
	 * Entries persisted by older versions of this class were bare integers; current
	 * entries are arrays carrying the originating event source. This helper hides
	 * the difference so callers don't have to.
	 *
	 * @param mixed $entry Queue entry.
	 *
	 * @return array{0:int,1:string,2:int[],3:int} [ user_id, source, lists, attempts ].
	 *                                             user_id is 0 for invalid entries;
	 *                                             lists holds the lists the reader
	 *                                             gained from integration data;
	 *                                             attempts counts the checks that
	 *                                             failed for this entry.
	 */
	private static function normalize_queue_entry( mixed $entry ): array {
		if ( is_array( $entry ) ) {
			return [
				(int) ( $entry['user_id'] ?? 0 ),
				(string) ( $entry['source'] ?? '' ),
				array_map( 'intval', (array) ( $entry['lists'] ?? [] ) ),
				max( 0, (int) ( $entry['attempts'] ?? 0 ) ),
			];
		}
		return [ (int) $entry, '', [], 0 ];
	}

	/**
	 * Name of the database lock that guards the queue. Lock names are shared by
	 * every site on the database server, so it includes this site's options table.
	 *
	 * @return string
	 */
	private static function get_queue_lock_name(): string {
		global $wpdb;
		return 'newspack_pn_queue_' . md5( DB_NAME . $wpdb->options );
	}

	/**
	 * Change the queue while no other request can.
	 *
	 * The queue is one option, so every change reads it, edits it and writes it
	 * back. Two requests doing that at the same moment, such as several orders
	 * completing together, would each write back a copy without the other's
	 * reader. The lock makes them take turns. A request that can't get it in time
	 * changes the queue anyway: dropping its own reader for certain is worse than
	 * the chance of overwriting another.
	 *
	 * @param callable $change Reads and writes the queue.
	 *
	 * @return mixed What $change returns.
	 */
	private static function with_queue_lock( callable $change ): mixed {
		global $wpdb;
		$lock_name = self::get_queue_lock_name();
		$is_locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock_name, self::QUEUE_LOCK_WAIT ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			return $change();
		} finally {
			if ( $is_locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Read the queue as it is in the database.
	 *
	 * A run lasts as long as its ESP calls, and other requests add to the queue
	 * meanwhile. The object cache keeps the copy this request loaded first, and
	 * writing that copy back would erase what they added. The same goes for a
	 * cached record that the option does not exist.
	 *
	 * @return array Queue entries; see normalize_queue_entry() for the shapes.
	 */
	private static function read_queue(): array {
		wp_cache_delete( self::QUEUE_OPTION, 'options' );
		$missing_options = wp_cache_get( 'notoptions', 'options' );
		if ( isset( $missing_options[ self::QUEUE_OPTION ] ) ) {
			wp_cache_delete( 'notoptions', 'options' );
		}
		return (array) get_option( self::QUEUE_OPTION, [] );
	}

	/**
	 * Remove a reader's entry from the queue and return it.
	 *
	 * @param int $user_id User ID; 0 takes an invalid entry.
	 *
	 * @return array|null Normalized entry, or null when the reader has none; see
	 *                    normalize_queue_entry().
	 */
	private static function take_from_queue( int $user_id ): ?array {
		return self::with_queue_lock(
			static function () use ( $user_id ) {
				$queue = self::read_queue();
				foreach ( $queue as $index => $queued_entry ) {
					$entry = self::normalize_queue_entry( $queued_entry );
					if ( $entry[0] === $user_id ) {
						unset( $queue[ $index ] );
						update_option( self::QUEUE_OPTION, array_values( $queue ), false );
						return $entry;
					}
				}
				return null;
			}
		);
	}

	/**
	 * Single-user form of add_users_to_queue().
	 *
	 * @param int    $user_id The ID of the user to schedule the access check for.
	 * @param string $source  Source event tag (one of the SOURCE_* constants, or
	 *                        empty string for an untagged enqueue).
	 *
	 * @return void
	 */
	private static function add_user_to_queue( $user_id, $source = '' ) {
		self::add_users_to_queue( [ (int) $user_id ], (string) $source );
	}

	/**
	 * Add users to the access-check queue in one write, each entry tagged with
	 * the same source event.
	 *
	 * Entries are deduplicated by user_id. When an entry already exists for the
	 * user, a renewal-source enqueue overrides any non-renewal source, but a
	 * non-renewal source never downgrades an existing renewal entry. This keeps
	 * the renewal-snapshot semantics intact when multiple events fire for the
	 * same user within a single cron window. A remove-only source never replaces
	 * an existing entry either, so it can't cancel a pending check that would add
	 * lists.
	 *
	 * An access-gained entry may add only the lists it names, so it yields to
	 * any entry already queued that can add every list, and two of them for the
	 * same user merge their lists. A renewal entry adds only the lists in its
	 * snapshot, which never holds a list gained since, so the gained lists are
	 * kept on whichever entry survives until a renewal check can use them.
	 *
	 * A check that failed comes back through here with its attempts so far, and
	 * meets whatever was queued for its reader meanwhile on the same terms. The
	 * count belongs to one event: whenever a failed check and a newer event for
	 * the same reader meet, whichever entry survives starts counting again. A
	 * check that has used up its attempts is queued only when it meets one.
	 *
	 * @param int[]  $user_ids The IDs of the users to schedule the access check for.
	 * @param string $source   Source event tag (one of the SOURCE_* constants, or
	 *                         empty string for an untagged enqueue).
	 * @param int[]  $lists    For SOURCE_INTEGRATION_ACCESS_GAINED, the lists gained.
	 *                         For a failed check, the lists its entry carried.
	 * @param int    $attempts For a failed check, how many times it has failed.
	 *
	 * @return void
	 */
	private static function add_users_to_queue( array $user_ids, string $source = '', array $lists = [], int $attempts = 0 ): void {
		// Guarded at the chokepoint rather than per handler: the renewal handler
		// reaches this directly rather than through maybe_enqueue_access_check(), and
		// any new entry point would otherwise have to remember on its own. Nothing
		// accumulates while access control is inactive, so re-enabling processes current
		// events rather than a backlog of stale ones.
		if ( ! self::is_access_control_active() ) {
			return;
		}
		$user_ids = array_unique( array_filter( array_map( 'intval', $user_ids ) ) );
		if ( empty( $user_ids ) ) {
			return;
		}
		self::with_queue_lock(
			static function () use ( $user_ids, $source, $lists, $attempts ) {
				self::merge_into_queue( $user_ids, $source, $lists, $attempts );
			}
		);
	}

	/**
	 * Read the queue, merge entries for the given users into it and write it back.
	 * See add_users_to_queue(), which calls this while it holds the queue's lock.
	 *
	 * @param int[]  $user_ids User IDs, already validated.
	 * @param string $source   Source event tag.
	 * @param int[]  $lists    Lists the entry carries.
	 * @param int    $attempts How many times the check has failed.
	 *
	 * @return void
	 */
	private static function merge_into_queue( array $user_ids, string $source, array $lists, int $attempts ): void {
		$queue = self::read_queue();

		foreach ( $user_ids as $user_id ) {
			// Find an existing entry for this user (handles legacy int entries too).
			$existing_index  = null;
			$existing_source = '';
			$existing_lists  = [];
			foreach ( $queue as $i => $entry ) {
				[ $entry_user_id, $entry_source, $entry_lists ] = self::normalize_queue_entry( $entry );
				if ( $entry_user_id === $user_id ) {
					$existing_index  = $i;
					$existing_source = $entry_source;
					$existing_lists  = $entry_lists;
					break;
				}
			}

			// Gained lists stay with whichever entry survives: a renewal check queued
			// later needs them, however many other entries came between.
			$gained_lists = self::SOURCE_INTEGRATION_ACCESS_GAINED === $source || $attempts ? array_map( 'intval', $lists ) : [];
			$gained_lists = array_values( array_unique( array_merge( $existing_lists, $gained_lists ) ) );
			$new_entry    = [
				'user_id' => $user_id,
				'source'  => $source,
			];
			if ( ! empty( $gained_lists ) || self::SOURCE_INTEGRATION_ACCESS_GAINED === $source ) {
				$new_entry['lists'] = $gained_lists;
			}

			if ( null === $existing_index ) {
				if ( $attempts >= self::MAX_CHECK_ATTEMPTS ) {
					continue;
				}
				if ( $attempts ) {
					$new_entry['attempts'] = $attempts;
				}
				$queue[] = $new_entry;
			} elseif ( self::SOURCE_INTEGRATION_ACCESS_GAINED === $source ) {
				if ( self::SOURCE_INTEGRATION_ACCESS_GAINED !== $existing_source && ! self::is_remove_only_source( $existing_source ) ) {
					// The entry queued can add more than these lists, so it keeps its
					// source and only takes note of them.
					$new_entry['source'] = $existing_source;
				}
				$queue[ $existing_index ] = $new_entry;
			} elseif ( self::SOURCE_RENEWAL !== $existing_source && ! self::is_remove_only_source( $source ) ) {
				// Never downgrade an existing renewal entry, and never let a remove-only
				// entry replace a check that can add lists.
				$queue[ $existing_index ] = $new_entry;
			} elseif ( $attempts && $gained_lists !== $existing_lists && is_array( $queue[ $existing_index ] ) ) {
				// The entry queued since the failed check started outranks it, and
				// takes over the gained lists it carried.
				$queue[ $existing_index ]['lists'] = $gained_lists;
			}
			if ( null !== $existing_index && is_array( $queue[ $existing_index ] ) ) {
				unset( $queue[ $existing_index ]['attempts'] );
			}
		}

		$queue = array_values( $queue );

		// Warn if the queue is growing unusually large — likely indicates a cron outage.
		if ( count( $queue ) > self::MAX_QUEUE_SIZE ) {
			Logger::log(
				sprintf(
					'Access-check queue has grown to %d entries — WP-Cron or ActionScheduler may not be running.',
					count( $queue )
				),
				'PREMIUM-NEWSLETTERS'
			);
		}

		// Persist updated queue (autoload = false to avoid loading on every request).
		update_option(
			self::QUEUE_OPTION,
			$queue,
			false
		);
	}

	/**
	 * Schedule a recurring event to check access for the users in the queue.
	 *
	 * @return void
	 */
	public static function register_access_check_event() {
		// Runs on every `init`, which is what makes this self-healing: the event is
		// cleared on the first request after gating goes inactive and re-armed on the
		// first request after it comes back, whatever changed the setting. A hook on the
		// setting transition would miss a direct option write, and unscheduling from
		// there would be undone by this method on the very next request anyway.
		//
		// Clearing discards pending entries rather than holding them, so re-enabling
		// processes current events instead of replaying a stale backlog. The cost is
		// that entitlement changes made during the off window are not reconciled: a
		// reader who cancels while access control is inactive keeps their premium list
		// membership until their next subscription event. Accepted deliberately —
		// acting on hours-old subscription state is the worse failure — but it means
		// the off window is not free, and a reconciliation sweep on re-enable is the
		// fix if that ever bites. One-time purchase lapses are the exception: they
		// come from order dates rather than stored events, so the lapse sweep keeps
		// its position and catches up once access control comes back. One-time
		// purchases and refunds made during the window are not reconciled.
		if ( ! self::is_access_control_active() ) {
			if ( wp_next_scheduled( self::SCHEDULED_HOOK ) || ! empty( get_option( self::QUEUE_OPTION, [] ) ) ) {
				self::unschedule_access_check_event();
			}
			return;
		}
		if ( ! wp_next_scheduled( self::SCHEDULED_HOOK ) ) {
			// The lapse sweep waits for the event scheduled here, which is due at once:
			// after a long off window its catch-up is too much work for a page load.
			self::process_queued_checks();
			wp_schedule_event( time(), 'hourly', self::SCHEDULED_HOOK );
		}
		if ( self::SEED_DONE !== get_option( self::SEED_OPTION ) && ! wp_next_scheduled( self::SEED_HOOK ) && ! self::is_seed_on_hold() ) {
			// Fixes the seed's upper bound now, not when the cron run gets to it.
			self::get_seed_state();
			wp_schedule_single_event( time(), self::SEED_HOOK );
		}
	}

	/**
	 * Process all pending access checks, then run the one-time purchase lapse
	 * sweep and process the checks it queued.
	 *
	 * Registered as the callback for the SCHEDULED_HOOK cron event. Checks
	 * already queued run before the sweep, so a sweep that dies, even on a fatal
	 * error no catch can stop, delays only lapses rather than every reader's
	 * check. A sweep that fails keeps its previous position, so the next run
	 * retries the same orders. The failure goes to the persistent Newspack log as
	 * well, since a sweep that keeps failing is otherwise invisible: readers whose
	 * access ended stay on premium lists, and nothing else reports it.
	 *
	 * @return void
	 */
	public static function process_access_check_queue() {
		$checked_user_ids = self::process_queued_checks();
		try {
			self::enqueue_lapsed_one_time_purchases();
		} catch ( \Throwable $e ) {
			$message = sprintf( 'One-time purchase lapse sweep failed: %s', $e->getMessage() );
			Logger::log( $message, 'PREMIUM-NEWSLETTERS' );
			// An empty email keeps the log from naming whoever's request ran the sweep.
			Logger::newspack_log(
				'newspack_premium_newsletters_sweep',
				$message,
				[
					'file'       => 'newspack_premium_newsletters',
					'user_email' => '',
				],
				'error'
			);
		}
		// A list refused to a reader stays refused for the whole request, so a second
		// check here could miss access they gained since their first.
		self::process_queued_checks( $checked_user_ids );
	}

	/**
	 * Check each reader who is in the queue when the pass starts.
	 *
	 * An entry leaves the queue just before its check, so a check queued during the
	 * pass stays queued, even for a reader the pass already checked. A run that dies
	 * loses only the check it was on.
	 *
	 * Each entry is processed in its own try/catch so a single bad entry (e.g. a
	 * deleted list post referenced from the restriction rules) cannot abort the
	 * rest of the batch. A check that fails, because the ESP did or because it
	 * threw, goes back on the queue for a later run: see handle_failed_check().
	 * check_access() leaves the renewal snapshot in place meanwhile, so the retry
	 * still respects it.
	 *
	 * @param int[] $skip_user_ids Readers whose entries stay in the queue.
	 *
	 * @return int[] The readers who were in the queue when the pass started, less the
	 *               skipped ones.
	 */
	private static function process_queued_checks( array $skip_user_ids = [] ): array {
		$user_ids = array_column( array_map( [ __CLASS__, 'normalize_queue_entry' ], self::read_queue() ), 0 );
		$user_ids = array_diff( array_unique( $user_ids ), $skip_user_ids );
		foreach ( $user_ids as $user_id ) {
			$entry = self::take_from_queue( $user_id );
			if ( ! $user_id || ! $entry ) {
				continue;
			}
			[ , $source, $lists, $attempts ] = $entry;
			try {
				$result  = self::check_access( $user_id, $source, $lists );
				$failure = is_wp_error( $result ) && Reader_Activation\Integrations\ESP::LIST_MANAGEMENT_UNSUPPORTED_ERROR_CODE !== $result->get_error_code() ? $result->get_error_message() : null;
			} catch ( \Throwable $e ) {
				$failure = $e->getMessage();
			}
			if ( null !== $failure ) {
				self::handle_failed_check( $user_id, $source, $lists, $attempts + 1, $failure );
			}
		}
		return $user_ids;
	}

	/**
	 * Log a failed access check and hand it back to the queue, which drops a
	 * check that has used up its attempts: see add_users_to_queue().
	 *
	 * Every failure goes to the persistent Newspack log, under the reader's
	 * address: a reader who lost access stays on a paid list while their check
	 * fails, and nothing else reports it.
	 *
	 * @param int    $user_id  Reader whose check failed.
	 * @param string $source   Source event tag of the failed entry.
	 * @param int[]  $lists    Lists the failed entry carried.
	 * @param int    $attempts How many times the check has failed, this one included.
	 * @param string $reason   What went wrong.
	 *
	 * @return void
	 */
	private static function handle_failed_check( int $user_id, string $source, array $lists, int $attempts, string $reason ): void {
		$gives_up = $attempts >= self::MAX_CHECK_ATTEMPTS;
		$message  = $gives_up
			? sprintf( 'Premium newsletter access check for user %1$d failed %2$d times and will not run again unless a newer event queues one. Their lists at the ESP may not match their access. Last error: %3$s', $user_id, $attempts, $reason )
			: sprintf( 'Premium newsletter access check for user %1$d failed (attempt %2$d of %3$d) and will run again: %4$s', $user_id, $attempts, self::MAX_CHECK_ATTEMPTS, $reason );
		Logger::error( $message, 'PREMIUM-NEWSLETTERS' );
		$user = get_user_by( 'id', $user_id );
		Logger::newspack_log(
			self::FAILED_CHECK_LOG_CODE,
			$message,
			[
				'file'       => 'newspack_premium_newsletters',
				'user_email' => $user ? $user->user_email : '',
			],
			'error'
		);
		// A check that has given up is still merged: an event queued for the reader
		// since may be weaker, and must not lose what this one could do.
		self::add_users_to_queue( [ $user_id ], $source, $lists, $attempts );
	}

	/**
	 * Whether a reader the list restricts would have it with their on-hold
	 * subscriptions active: their own, one gifted to them, or a group subscription
	 * they belong to.
	 *
	 * An on-hold subscription can still come back, so the reader keeps a list it
	 * grants until the subscription is cancelled or expires. The gate decides which
	 * subscription grants the list, even one without payment-recovery grace.
	 *
	 * @param int $list_id List post ID.
	 * @param int $user_id Reader.
	 *
	 * @return bool
	 */
	public static function is_kept_by_on_hold_subscription( int $list_id, int $user_id ): bool {
		if ( ! function_exists( 'wcs_get_users_subscriptions' ) ) {
			return false;
		}
		$on_hold_ids = [];
		$subscriptions = array_merge(
			array_values( wcs_get_users_subscriptions( $user_id ) ),
			Group_Subscription::get_group_subscriptions_for_user( $user_id )
		);
		foreach ( $subscriptions as $subscription ) {
			if ( $subscription && $subscription->has_status( 'on-hold' ) ) {
				$on_hold_ids[] = (int) $subscription->get_id();
			}
		}
		if ( empty( $on_hold_ids ) ) {
			return false;
		}
		$counts_as_active = function ( $has_status, $order, $status ) use ( $on_hold_ids ) {
			return $has_status || ( in_array( (int) $order->get_id(), $on_hold_ids, true ) && in_array( 'active', (array) $status, true ) );
		};
		add_filter( 'woocommerce_order_has_status', $counts_as_active, 10, 3 );
		try {
			return Content_Restriction_Control::with_gate_resolution_isolated(
				function () use ( $list_id, $user_id ) {
					return ! Content_Restriction_Control::is_post_restricted( false, $list_id, $user_id );
				}
			);
		} finally {
			remove_filter( 'woocommerce_order_has_status', $counts_as_active, 10 );
		}
	}

	/**
	 * Lists automatic sign-up has already added the reader to.
	 *
	 * @param int $user_id Reader.
	 *
	 * @return int[] List post IDs.
	 */
	private static function get_auto_added_lists( int $user_id ): array {
		$lists = get_user_meta( $user_id, self::AUTO_ADDED_LISTS_META_KEY, true );
		return is_array( $lists ) ? array_map( 'intval', $lists ) : [];
	}

	/**
	 * Whether automatic sign-up has spent its one sign-up on a list for a reader.
	 *
	 * A reader the seed has not reached yet counts as spent for the lists the seed
	 * covers: the access check seeds them before it adds anything, and the seed
	 * records every such list they have access to. Callers ask only about a list the
	 * reader has access to and that signs them up.
	 *
	 * @param int $list_id List post ID.
	 * @param int $user_id Reader.
	 *
	 * @return bool
	 */
	public static function is_auto_signup_spent( int $list_id, int $user_id ): bool {
		if ( in_array( $list_id, self::get_auto_added_lists( $user_id ), true ) ) {
			return true;
		}
		$state = self::get_seed_state();
		return self::is_seed_pending_for( $user_id ) && in_array( $list_id, $state['list_ids'], true );
	}

	/**
	 * Flag the premium lists in the newsletter sign-up modal, and pre-select the ones
	 * automatic sign-up would add the current reader to.
	 *
	 * The next access check adds those lists whether or not the reader sees them
	 * here, so the modal shows them ticked and first. Unticking one is how the
	 * reader declines it: see record_declined_lists(). Automatic sign-up never adds a
	 * list twice, so a list it is done with is never pre-selected. Any other premium
	 * list keeps the publisher's pre-selection.
	 *
	 * @param array[] $lists List configuration, as Subscription_List::to_array() returns it.
	 *
	 * @return array[] The lists, with `premium` set on every list and `preselected`
	 *                 on those ticked here.
	 */
	public static function filter_signup_modal_lists( $lists ) {
		if ( ! is_array( $lists ) ) {
			return $lists;
		}
		$premium_lists = self::filter_list_gates( [] );
		$reader_id     = get_current_user_id();
		$preselected   = [];
		$others        = [];
		foreach ( $lists as $key => $list ) {
			$list['premium'] = ! empty( $premium_lists[ $list['id'] ] );
			$list_id         = $list['premium'] && $reader_id ? (int) ( $list['db_id'] ?? 0 ) : 0;
			if ( $list_id && ! Content_Restriction_Control::is_post_restricted( false, $list_id, $reader_id ) ) {
				if ( in_array( $list_id, self::get_auto_added_lists( $reader_id ), true ) ) {
					$list['checked'] = false;
				} elseif ( self::is_auto_signup_list( $list_id, $reader_id ) ) {
					$list['checked']     = ! self::is_auto_signup_spent( $list_id, $reader_id );
					$list['preselected'] = $list['checked'];
				}
			}
			if ( ! empty( $list['preselected'] ) ) {
				$preselected[ $key ] = $list;
			} else {
				$others[ $key ] = $list;
			}
		}
		return $preselected + $others;
	}

	/**
	 * Record the premium lists a reader declined in the sign-up modal, so automatic
	 * sign-up never adds them. The reader can still join from My Account.
	 *
	 * Only the logged-in reader can decline, and only for their own address.
	 *
	 * @param string[] $public_ids Public IDs of the pre-selected lists left unticked.
	 * @param string   $email      Address the modal was submitted for.
	 */
	public static function record_declined_lists( array $public_ids, string $email ): void {
		$reader = wp_get_current_user();
		if ( ! $reader->exists() || 0 !== strcasecmp( $email, $reader->user_email ) || ! self::is_access_control_active() ) {
			return;
		}
		$declined = array_values( array_intersect( array_map( [ __CLASS__, 'get_list_post_id' ], $public_ids ), self::get_restricted_lists() ) );
		if ( empty( $declined ) ) {
			return;
		}
		// The seed skips a reader who has a record, so it has to run before this writes one.
		self::maybe_seed_reader( $reader->ID );
		update_user_meta(
			$reader->ID,
			self::AUTO_ADDED_LISTS_META_KEY,
			array_values( array_unique( array_merge( self::get_auto_added_lists( $reader->ID ), $declined ) ) )
		);
		// An access check that ran while the modal was open has already added them.
		$removed = self::add_and_remove_lists( $reader->user_email, [], $declined, 'Premium newsletter declined in the sign-up modal' );
		if ( is_wp_error( $removed ) && Reader_Activation\Integrations\ESP::LIST_MANAGEMENT_UNSUPPORTED_ERROR_CODE !== $removed->get_error_code() ) {
			Logger::error( sprintf( 'Could not take reader %d off the newsletters they declined: %s', $reader->ID, $removed->get_error_message() ), 'PREMIUM-NEWSLETTERS' );
		}
	}

	/**
	 * Given a public list ID, return the list's post ID.
	 *
	 * @param string $public_id Public list ID.
	 *
	 * @return int The post ID, or 0 if no list has that public ID.
	 */
	private static function get_list_post_id( string $public_id ): int {
		if ( ! method_exists( 'Newspack\Newsletters\Subscription_List', 'from_public_id' ) ) {
			return 0;
		}
		$list = Subscription_List::from_public_id( $public_id );
		return $list ? (int) $list->get_id() : 0;
	}

	/**
	 * Whether the seed has to wait before it starts: a gate restricts every list, but
	 * there are no active lists to read, for example because no email provider is
	 * connected.
	 *
	 * The seed fixes its lists when it starts. One started now would miss the lists of a
	 * gate that restricts all of them, and once the provider's lists came back, readers
	 * who had left them would be signed up again. One active list is enough to start it,
	 * so a list activated after that isn't seeded, as for a list gated later.
	 *
	 * @return bool
	 */
	private static function is_seed_on_hold(): bool {
		if ( false !== get_option( self::SEED_OPTION ) ) {
			return false;
		}
		foreach ( Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', true ) as $gate ) {
			if ( array_filter( $gate['content_rules'], [ Content_Rules::class, 'is_all_lists_rule' ] ) ) {
				return empty( self::get_active_list_ids() );
			}
		}
		return false;
	}

	/**
	 * The seed's progress, started on first read. Null once the seed is done, and
	 * while it is on hold.
	 *
	 * Fixes two bounds when it starts. Readers registered later have IDs above
	 * max_user_id, and lists gated later are not in list_ids: automatic sign-up
	 * records everything it does for either, so neither needs seeding.
	 *
	 * @return array{last_user_id:int,max_user_id:int,list_ids:int[]}|null
	 */
	private static function get_seed_state(): ?array {
		$state = get_option( self::SEED_OPTION );
		if ( self::SEED_DONE === $state ) {
			return null;
		}
		if ( is_array( $state ) && isset( $state['last_user_id'], $state['max_user_id'], $state['list_ids'] ) ) {
			return $state;
		}
		if ( self::is_seed_on_hold() ) {
			return null;
		}
		$max_user_id = get_users(
			[
				'blog_id'     => 0,
				'number'      => 1,
				'orderby'     => 'ID',
				'order'       => 'DESC',
				'fields'      => 'ID',
				'count_total' => false,
			]
		);
		$state       = [
			'last_user_id' => 0,
			'max_user_id'  => (int) ( $max_user_id[0] ?? 0 ),
			'list_ids'     => array_map( 'intval', self::get_restricted_lists() ?? [] ),
		];
		update_option( self::SEED_OPTION, $state, true );
		return $state;
	}

	/**
	 * Whether the seed has yet to reach a reader.
	 *
	 * @param int $user_id Reader.
	 *
	 * @return bool
	 */
	private static function is_seed_pending_for( int $user_id ): bool {
		$state = self::get_seed_state();
		return null !== $state
			&& $user_id > $state['last_user_id']
			&& $user_id <= $state['max_user_id']
			&& ! metadata_exists( 'user', $user_id, self::AUTO_ADDED_LISTS_META_KEY );
	}

	/**
	 * The lists a reader has access to and would be signed up to automatically.
	 *
	 * The record starts empty for readers who had access before it existed, and
	 * some of them have left a list since. Treating every such list as added keeps
	 * them off it. Auto-signup turned on for a list after the seed counts as its
	 * first sign-up for everyone.
	 *
	 * @param int   $user_id  Reader.
	 * @param int[] $list_ids Lists to judge.
	 *
	 * @return int[] List post IDs.
	 */
	private static function get_lists_to_seed( int $user_id, array $list_ids ): array {
		$lists = [];
		foreach ( $list_ids as $list_id ) {
			if (
				! Content_Restriction_Control::is_post_restricted( false, $list_id, $user_id )
				&& self::is_auto_signup_list( $list_id, $user_id )
			) {
				$lists[] = $list_id;
			}
		}
		return $lists;
	}

	/**
	 * Seed a reader the seed has not reached yet, before their access check.
	 *
	 * The record is written even when empty, so the batch skips the reader.
	 *
	 * @param int $user_id Reader.
	 */
	private static function maybe_seed_reader( int $user_id ): void {
		if ( ! self::is_seed_pending_for( $user_id ) ) {
			return;
		}
		$state = self::get_seed_state();
		update_user_meta( $user_id, self::AUTO_ADDED_LISTS_META_KEY, self::get_lists_to_seed( $user_id, $state['list_ids'] ) );
	}

	/**
	 * Seed readers in batches until the time budget runs out, then schedule the
	 * next run, until every reader registered before the seed started is seeded.
	 *
	 * A reader with no access to an auto-signup list gets no record: the cursor
	 * already says they were seeded. Until the seed is done, an existing reader who
	 * gains access before it reaches them is recorded as added and is not signed up,
	 * so the seed is kept to as few runs as it can.
	 */
	public static function seed_auto_added_lists(): void {
		// register_access_check_event() schedules the seed again once gating is back.
		if ( ! self::is_access_control_active() ) {
			return;
		}
		$state = self::get_seed_state();
		if ( null === $state ) {
			return;
		}
		// No list can have signed a reader up, or none can now.
		if ( empty( $state['list_ids'] ) || ! self::can_any_list_auto_signup() ) {
			update_option( self::SEED_OPTION, self::SEED_DONE, true );
			return;
		}

		global $wpdb;
		$started = microtime( true );
		do {
			// Keyset paging: WP_User_Query pages by offset, which skips a reader whenever one is deleted mid-seed.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
			$user_ids = array_map(
				'intval',
				$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->users} WHERE ID > %d AND ID <= %d ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
						$state['last_user_id'],
						$state['max_user_id'],
						self::$seed_batch_size
					)
				)
			);
			cache_users( $user_ids );
			foreach ( $user_ids as $user_id ) {
				if ( metadata_exists( 'user', $user_id, self::AUTO_ADDED_LISTS_META_KEY ) ) {
					continue;
				}
				try {
					$lists = self::get_lists_to_seed( $user_id, $state['list_ids'] );
				} catch ( \Throwable $e ) {
					// Fail closed: a reader the seed cannot judge is kept off every list.
					$lists = $state['list_ids'];
					Logger::log( sprintf( 'Seeding auto-added lists for user %d failed, so every premium list is recorded: %s', $user_id, $e->getMessage() ), 'PREMIUM-NEWSLETTERS' );
				}
				if ( ! empty( $lists ) ) {
					update_user_meta( $user_id, self::AUTO_ADDED_LISTS_META_KEY, $lists );
				}
			}
			if ( count( $user_ids ) < self::$seed_batch_size ) {
				update_option( self::SEED_OPTION, self::SEED_DONE, true );
				return;
			}
			$state['last_user_id'] = end( $user_ids );
			update_option( self::SEED_OPTION, $state, true );
			// Each batch loads readers' subscriptions and orders, which nothing reads again.
			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( microtime( true ) - $started < self::$seed_time_budget );

		wp_schedule_single_event( time(), self::SEED_HOOK );
	}

	/**
	 * Delete the queue option entirely.
	 *
	 * Called when access control goes inactive and on plugin deactivation
	 * (via the newspack_deactivation hook registered in init()).
	 *
	 * @return void
	 */
	public static function clear_queue() {
		delete_option( self::QUEUE_OPTION );
	}

	/**
	 * Unschedule the recurring event.
	 *
	 * @return void
	 */
	public static function unschedule_access_check_event() {
		// Remove any existing WP Cron events.
		wp_clear_scheduled_hook( self::SCHEDULED_HOOK );
		wp_clear_scheduled_hook( self::SEED_HOOK );

		// Delete the queue option.
		self::clear_queue();
	}

	/**
	 * Set the user's subscribed lists so they can be checked before auto-signup.
	 * The recipient of a gifted subscription and a group's members are snapshotted too.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function set_subscribed_lists( $timestamp, $data, $client_id ) {
		// Bail before the work, not just before the queue write: the snapshot below
		// costs a remote ESP round-trip and a user-meta write, and it exists only to
		// inform an access check that cannot run while access control is inactive.
		if ( ! self::is_access_control_active() ) {
			return;
		}
		if ( empty( $data['user_id'] ) ) {
			return;
		}
		$user = get_user_by( 'id', (int) $data['user_id'] );
		if ( ! $user ) {
			return;
		}

		self::snapshot_lists_and_enqueue_renewal_check( $user );

		// A gift's renewal events name the purchaser, but the recipient holds the
		// subscription, so they need the same snapshot to keep auto-signup from
		// re-adding a premium list they left.
		$recipient_id = self::get_gift_recipient_id( $data );
		$recipient    = $recipient_id ? get_user_by( 'id', $recipient_id ) : false;
		if ( $recipient ) {
			self::snapshot_lists_and_enqueue_renewal_check( $recipient );
		}

		// A group's renewal moves it through On hold and back to Active, which
		// re-checks every member. Members get the same snapshot as the owner, so
		// auto-signup can't re-add a premium list a member left on their own.
		foreach ( self::get_group_member_ids( $data ) as $member_id ) {
			$member = get_user_by( 'id', $member_id );
			if ( $member ) {
				self::snapshot_lists_and_enqueue_renewal_check( $member );
			}
		}
	}

	/**
	 * Snapshot a reader's current lists and queue their renewal-source access check.
	 *
	 * @param \WP_User $user The reader whose access the renewal decides.
	 */
	private static function snapshot_lists_and_enqueue_renewal_check( $user ) {
		// Capture the renewal-time snapshot when auto-signup can apply to any list.
		// Without it the snapshot has no effect (check_access only consults it
		// inside the auto-signup branch), so skip the ESP fetch in that case.
		if ( self::can_any_list_auto_signup() && class_exists( 'Newspack_Newsletters_Subscription' ) ) {
			$email         = $user->user_email;
			$current_lists = Newspack_Newsletters_Subscription::get_contact_lists( $email );
			if ( is_array( $current_lists ) ) {
				update_user_meta( $user->ID, self::SUBSCRIBED_LISTS_META_KEY, $current_lists );
			}
		}

		// Always enqueue the renewal-source check so the snapshot governs THIS
		// access check (and only this one). If product_subscription_changed also
		// fires for the same user, the dedup logic in add_users_to_queue() keeps
		// the renewal source.
		self::add_user_to_queue( (int) $user->ID, self::SOURCE_RENEWAL );
	}

	/**
	 * Get the members of the group subscription a Data Event concerns.
	 *
	 * Subscription events name only the owner, yet a group subscription's status
	 * decides its members' access too. Without this, members keep premium lists
	 * after the group lapses and never gain them when it comes back.
	 *
	 * @param array $data Data associated with the event.
	 *
	 * @return int[] Member user IDs, leaving out the owner and a gift recipient. Empty
	 *               when the event names no enabled group subscription.
	 */
	private static function get_group_member_ids( $data ) {
		if ( empty( $data['subscription_id'] ) ) {
			return [];
		}
		return WooCommerce_Subscriptions::get_subscription_readers( (int) $data['subscription_id'] )['members'];
	}

	/**
	 * Get the recipient of the gifted subscription a Data Event concerns.
	 *
	 * Subscription events name the purchaser, but content gates grant a gift only
	 * to its recipient. Without this, the recipient never gains the premium lists
	 * the gift covers, and keeps them after it lapses.
	 *
	 * @param array $data Data associated with the event.
	 *
	 * @return int The recipient's user ID, or 0 when the event names no gift with a
	 *             recipient account, or its recipient is the user the event names.
	 */
	private static function get_gift_recipient_id( array $data ): int {
		if ( empty( $data['subscription_id'] ) ) {
			return 0;
		}
		$recipient_id = WooCommerce_Subscriptions::get_subscription_readers( (int) $data['subscription_id'] )['recipient'];
		return $recipient_id === (int) ( $data['user_id'] ?? 0 ) ? 0 : $recipient_id;
	}

	/**
	 * Queue access checks for the readers a change of holder affects, because no
	 * subscription event fires when a gift changes hands or a group is turned on or off.
	 *
	 * Readers who gained the subscription are checked for lists to add: the members of a
	 * group that is turned on, or a gift's holder, who is its recipient, or the buyer when
	 * it isn't a gift any more. The others only lose lists: a remove-only check can't
	 * re-add one they left. A gift that lost its recipient account but kept the address is
	 * still a gift, which content gates give to no one.
	 *
	 * @param int[]            $user_ids        Readers who may have gained or lost the subscription.
	 * @param \WC_Subscription $subscription    The subscription.
	 * @param bool             $is_group_toggle Whether a group was turned on or off.
	 *
	 * @return void
	 */
	public static function handle_readers_changed( $user_ids, $subscription, $is_group_toggle = false ): void {
		$readers = WooCommerce_Subscriptions::get_subscription_readers( $subscription );
		$gainers = [ $readers['recipient'] ];
		if ( $is_group_toggle ) {
			$gainers = $readers['members'];
		} elseif ( ! $readers['recipient'] && ! ( class_exists( 'WCS_Gifting' ) && \WCS_Gifting::is_gifted_subscription( $subscription ) ) ) {
			$gainers = [ $readers['purchaser'] ];
		}
		$user_ids = array_map( 'intval', (array) $user_ids );
		self::add_users_to_queue( array_intersect( $user_ids, $gainers ), $is_group_toggle ? self::SOURCE_GROUP_MEMBERSHIP : self::SOURCE_GIFT_RECEIVED );
		self::add_users_to_queue( array_diff( $user_ids, $gainers ), self::SOURCE_GIFT_REMOVED );
	}

	/**
	 * Queue an access check for a reader who just joined or left a group subscription.
	 *
	 * @param int|int[] $meta_ids ID(s) of the affected meta row(s).
	 * @param int       $user_id  ID of the user whose meta changed.
	 * @param string    $meta_key Meta key.
	 */
	public static function maybe_enqueue_group_membership_check( $meta_ids, $user_id, $meta_key ) {
		if ( Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY !== $meta_key ) {
			return;
		}
		self::add_user_to_queue( (int) $user_id, self::SOURCE_GROUP_MEMBERSHIP );
	}

	/**
	 * Queue an access check for a group's owner who took a seat or gave theirs up.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param int              $owner_id     The owner.
	 */
	public static function handle_owner_seat_changed( $subscription, $owner_id ): void {
		self::add_user_to_queue( (int) $owner_id, self::SOURCE_GROUP_MEMBERSHIP );
	}

	/**
	 * Maybe add or remove the user from restricted lists based on their access status.
	 * The recipient of a gifted subscription is queued too, and so are a group
	 * subscription's members when the event can change their access. When it
	 * can't, the owner and the recipient get a remove-only check.
	 *
	 * @param int    $timestamp Timestamp of the event.
	 * @param array  $data      Data associated with the event.
	 * @param int    $client_id ID of the client that triggered the event.
	 * @param string $source    Optional source tag for the queue entry. The
	 *                          per-event handle_*() wrappers pass the matching
	 *                          SOURCE_* constant; direct callers (including tests)
	 *                          may omit this for an untagged enqueue.
	 */
	public static function maybe_enqueue_access_check( $timestamp, $data, $client_id, $source = '' ) {
		if ( empty( $data['user_id'] ) ) {
			return;
		}
		// A move between two statuses that both grant access, Active to Pending
		// cancel or back, leaves access as it was. With auto-signup on, a full check
		// would re-add every premium list the reader had left, so the owner and the
		// recipient get a remove-only check, which keeps the usual cleanup of lists
		// they no longer have access to.
		$changes_access = self::event_changes_access( $data );
		$check_source   = $changes_access ? $source : self::SOURCE_ACCESS_KEPT;
		self::add_user_to_queue( (int) $data['user_id'], $check_source );
		// A gift's status decides its recipient's access, so the recipient is checked
		// on every event like the owner, not skipped like a group member when the
		// status keeps access.
		$recipient_id = self::get_gift_recipient_id( $data );
		if ( $recipient_id ) {
			self::add_user_to_queue( $recipient_id, $check_source );
		}
		if ( ! $changes_access ) {
			return;
		}
		// A plan switch keeps the same status on both sides, so the event can't tell
		// a seat-count change, which leaves access alone, from a move to other
		// products. Members get a remove-only check: a downgrade still takes away
		// lists the new plan doesn't cover, and auto-signup can't re-add lists they
		// left. The cost is that an upgrade doesn't auto-add newly covered lists for
		// existing members, though the owner, checked the usual way, gets them.
		$is_plan_switch = ! empty( $data['status_before'] ) && ( $data['status_after'] ?? '' ) === $data['status_before'];
		foreach ( self::get_group_member_ids( $data ) as $member_id ) {
			self::add_user_to_queue( $member_id, $is_plan_switch ? self::SOURCE_PLAN_SWITCH : $source );
		}
	}

	/**
	 * Whether a subscription event can change what its readers are entitled to.
	 * See WooCommerce_Connection::status_change_affects_access().
	 *
	 * @param array $data Data associated with the event.
	 *
	 * @return bool
	 */
	private static function event_changes_access( $data ) {
		return WooCommerce_Connection::status_change_affects_access( (string) ( $data['status_before'] ?? '' ), (string) ( $data['status_after'] ?? '' ) );
	}
}

Premium_Newsletters::init();
