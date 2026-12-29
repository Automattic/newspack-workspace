<?php
/**
 * Newspack Data Events Contact Sync Connector.
 *
 * @package Newspack
 */

namespace Newspack\Data_Events\Connectors;

use Newspack\Access_Rules;
use Newspack\Data_Events;
use Newspack\Gift_Subscriptions;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Reader_Activation\Contact_Sync;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\WooCommerce_Connection;
use Newspack\WooCommerce_Subscriptions;
use Newspack\Reader_Activation\Sync\WooCommerce as Sync_WooCommerce;
use Newspack\Reader_Activation\Sync\Metadata as Sync_Metadata;
use Newspack\Reader_Activation\Sync\Contact_Metadata\Content_Gate as Content_Access_Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * Contact Sync Connector Class.
 */
class Contact_Sync_Connector {
	/**
	 * Background action that syncs the readers of the groups a product turned on or off.
	 */
	const GROUP_PRODUCT_SYNC_HOOK = 'newspack_group_product_readers_sync';

	/**
	 * Groups one run of that action looks at before leaving the rest to the next run.
	 */
	const GROUPS_PER_RUN = 50;

	/**
	 * Initialize hooks.
	 */
	public static function init_hooks() {
		add_action( 'init', [ __CLASS__, 'register_handlers' ] );
		// Store user data before deletion.
		add_action( 'delete_user', [ __CLASS__, 'store_user_data_before_deletion' ], 5 );
		add_action( self::GROUP_PRODUCT_SYNC_HOOK, [ __CLASS__, 'sync_group_product_readers' ], 10, 2 );
	}

	/**
	 * Register handlers.
	 */
	public static function register_handlers() {
		if ( ! Contact_Sync::has_one_syncable_integration() ) {
			return;
		}
		Data_Events::register_handler( [ __CLASS__, 'reader_registered' ], 'reader_registered' );
		// Deletion always routes through Contact_Sync::handle_account_deletion(),
		// which honors each integration's own account_deletion_handling setting.
		Data_Events::register_handler( [ __CLASS__, 'reader_delete_sync' ], 'reader_delete_sync' );
		Data_Events::register_handler( [ __CLASS__, 'reader_logged_in' ], 'reader_logged_in' );
		Data_Events::register_handler( [ __CLASS__, 'order_completed' ], 'order_completed' );
		Data_Events::register_handler( [ __CLASS__, 'subscription_updated' ], 'donation_subscription_changed' );
		Data_Events::register_handler( [ __CLASS__, 'subscription_updated' ], 'product_subscription_changed' );
		Data_Events::register_handler( [ __CLASS__, 'subscription_renewal_attempt' ], 'subscription_renewal_attempt' );
		Data_Events::register_handler( [ __CLASS__, 'newsletter_updated' ], 'newsletter_subscribed' );
		Data_Events::register_handler( [ __CLASS__, 'newsletter_updated' ], 'newsletter_updated' );

		if ( class_exists( 'Newspack_Network\Initializer' ) ) {
			Data_Events::register_handler( [ __CLASS__, 'network_new_reader' ], 'network_new_reader' );
		}

		// Changes to a gift or a group that no data event reports.
		add_action( 'newspack_subscription_readers_changed', [ __CLASS__, 'subscription_readers_changed' ], 10, 3 );
		add_action( 'newspack_group_subscription_memberships_changed', [ __CLASS__, 'group_memberships_changed' ] );
		add_action( 'newspack_group_subscription_settings_updated', [ __CLASS__, 'group_settings_updated' ], 10, 2 );
		add_action( 'newspack_group_subscription_product_toggled', [ __CLASS__, 'group_product_toggled' ] );
	}

	/**
	 * Store user data before deletion.
	 *
	 * @param int $user_id User ID being deleted.
	 */
	public static function store_user_data_before_deletion( $user_id ) {
		if ( ! class_exists( 'WC_Customer' ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		// Get WooCommerce customer data.
		$customer = new \WC_Customer( $user_id );
		$contact = Sync_WooCommerce::get_contact_from_customer( $customer );

		$data_to_store = [
			'email'         => $user->user_email,
			'user_id'       => $user_id,
			'customer_data' => $contact,
		];
		set_transient( 'newspack_user_deletion_data_' . $user_id, $data_to_store, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Handle a reader registering.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function reader_registered( $timestamp, $data, $client_id ) {
		if ( empty( $data['user_id'] ) ) {
			return;
		}

		$metadata     = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? $data['metadata'] : [];
		$from_webhook = Contact_Pull::REGISTRATION_METHOD === ( $metadata['registration_method'] ?? '' );

		/**
		 * Filters the context of the contact sync a new reader's registration
		 * triggers, which Sync Activity shows as the push's trigger.
		 *
		 * @param string $context The context of the sync.
		 * @param array  $data    The event data: `user_id`, `email` and `metadata`.
		 */
		$context = \apply_filters(
			'newspack_reader_registered_sync_context',
			$from_webhook ? Contact_Pull::NEW_READER_SYNC_CONTEXT : 'RAS Reader registration',
			$data
		);

		// A reader an integration's webhook created is announced to the other
		// integrations, not back to the platform that reported them.
		$options = [];
		if ( $from_webhook && ! empty( $metadata['integration_id'] ) ) {
			$options['exclude_integrations'] = [ (string) $metadata['integration_id'] ];
		}
		Contact_Sync::sync_contact( $data['user_id'], $context, false, $options );
	}

	/**
	 * Sync reader data on login.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function reader_logged_in( $timestamp, $data, $client_id ) {
		if ( empty( $data['email'] ) || empty( $data['user_id'] ) ) {
			return;
		}

		// Without WooCommerce there are no orders or subscriptions that could
		// make a login worth a resync, and WC_Customer does not exist.
		if ( ! class_exists( 'WC_Customer' ) ) {
			return;
		}

		$customer = new \WC_Customer( $data['user_id'] );

		// Skip a reader with no orders who holds no active subscription: their own, a
		// gift, or a group seat.
		if ( ! $customer->get_order_count() && empty( Access_Rules::get_active_subscription_ids( $data['user_id'], [], false, 1 ) ) ) {
			return;
		}

		Contact_Sync::sync_contact( $data['user_id'], 'RAS Reader login' );
	}

	/**
	 * Handle a completed order of any type.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function order_completed( $timestamp, $data, $client_id ) {
		if ( ! isset( $data['platform_data']['order_id'] ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		// If order is a subscription renewal, ignore it here as it's handled by
		// the subscription_updated event.
		if ( ! empty( $data['is_renewal'] ) ) {
			return;
		}

		$order_id = $data['platform_data']['order_id'];
		$order = \wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		Contact_Sync::sync_contact( $order, 'RAS Order completed' );
	}

	/**
	 * Handle a change in subscription status.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function subscription_updated( $timestamp, $data, $client_id ) {
		if ( empty( $data['status_before'] ) || empty( $data['status_after'] ) || empty( $data['subscription_id'] ) || ! function_exists( 'wcs_get_subscription' ) ) {
			return;
		}

		// A gift's recipient holds it like the customer does once they start it; before that,
		// syncing them could spoil the surprise. A group's members can only gain or lose
		// Content Access, and a group can be large.
		$subscription_id = (int) $data['subscription_id'];
		$readers         = WooCommerce_Subscriptions::get_subscription_readers( $subscription_id );
		if ( $readers['recipient'] && $readers['recipient'] !== $readers['purchaser'] && ! Gift_Subscriptions::is_unstarted( \wcs_get_subscription( $subscription_id ) ) ) {
			Contact_Sync::sync_contact(
				$readers['recipient'],
				sprintf( 'RAS Gift subscription %d updated. Status changed from %s to %s', $subscription_id, $data['status_before'], $data['status_after'] )
			);
		}
		if ( WooCommerce_Connection::status_change_affects_access( $data['status_before'], $data['status_after'] ) && self::is_content_access_pushed() ) {
			self::schedule_syncs( $readers['members'], sprintf( 'RAS Group subscription %d changed', $subscription_id ) );
		}

		$order = \wcs_get_subscription( $data['subscription_id'] );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		Contact_Sync::sync_contact(
			$order,
			sprintf(
				'RAS Woo Subscription updated. Status changed from %s to %s',
				$data['status_before'],
				$data['status_after']
			)
		);
	}

	/**
	 * Handle a subscription renewal attempt.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function subscription_renewal_attempt( $timestamp, $data, $client_id ) {
		if ( empty( $data['subscription_id'] ) || empty( $data['user_id'] ) || empty( $data['email'] ) ) {
			return;
		}

		/**
		* When a renewal happens, it triggers two syncs to the ESP, one setting the subscription as on hold, and a
		* second one setting it back to active. This sometimes creates a race condition on the ESP side.
		* This third request will make sure the ESP always has the correct and most up to date data about the reader.
		*/
		Contact_Sync::schedule_sync(
			$data['user_id'],
			sprintf(
				// Translators: %d is the subscription ID and %s is the customer's email address.
				'RAS Woo subscription %d for %s renewed.',
				$data['subscription_id'],
				$data['email']
			),
			120 // Schedule an ESP sync in 2 minutes.
		);
		// A gift's recipient got the same two syncs, so they get the third one too.
		$recipient_id = WooCommerce_Subscriptions::get_subscription_readers( (int) $data['subscription_id'] )['recipient'];
		if ( $recipient_id && $recipient_id !== (int) $data['user_id'] ) {
			Contact_Sync::schedule_sync( $recipient_id, sprintf( 'RAS Gift subscription %d renewed.', $data['subscription_id'] ), 120 );
		}
	}

	/**
	 * Sync the readers a gift or group moved. A group's members only when Content
	 * Access is sent: it holds the only fields of theirs a toggle changes. Not the
	 * recipients of a gift that hasn't started, which counts for no one yet.
	 *
	 * @param int[]            $user_ids        Readers who may have gained or lost the subscription.
	 * @param \WC_Subscription $subscription    The subscription.
	 * @param bool             $is_group_toggle Whether a group was turned on or off.
	 */
	public static function subscription_readers_changed( $user_ids, $subscription, $is_group_toggle = false ) {
		if ( ! $is_group_toggle && Gift_Subscriptions::is_unstarted( $subscription ) ) {
			return;
		}
		if ( ! $is_group_toggle || self::is_content_access_pushed() ) {
			self::schedule_syncs( (array) $user_ids, sprintf( 'RAS Subscription %d readers changed', $subscription->get_id() ) );
		}
	}

	/**
	 * Sync a reader who joined or left a group, which can change their Content Access.
	 *
	 * @param int $user_id The reader.
	 */
	public static function group_memberships_changed( $user_id ) {
		if ( self::is_content_access_pushed() ) {
			self::schedule_syncs( [ $user_id ], 'RAS Group subscription membership changed' );
		}
	}

	/**
	 * Sync the readers whose Content Access Group a group's settings change: the owner
	 * when it is turned on or off, and everyone in it when it is renamed. A toggle's
	 * members arrive through subscription_readers_changed().
	 *
	 * The owner is not announced there because Newspack Network reports every reader
	 * named there as holding a seat, and an owner holds none.
	 *
	 * @param \WC_Subscription $subscription The group subscription.
	 * @param string[]         $changed_keys The settings that changed.
	 */
	public static function group_settings_updated( $subscription, $changed_keys ) {
		$is_toggle = in_array( 'enabled', (array) $changed_keys, true );
		if ( ! $is_toggle && ! in_array( 'name', (array) $changed_keys, true ) ) {
			return;
		}
		if ( ! Sync_Metadata::is_field_push_enabled( 'Content_Access_Group' ) || ! self::can_grant_access( $subscription ) ) {
			return;
		}
		if ( ! $is_toggle && ! Group_Subscription_Settings::get_subscription_settings( $subscription )['enabled'] ) {
			return;
		}
		$readers  = WooCommerce_Subscriptions::get_subscription_readers( $subscription );
		$user_ids = [ $readers['purchaser'], $readers['recipient'] ];
		if ( ! $is_toggle ) {
			$user_ids = array_merge( $user_ids, $readers['members'] );
		}
		self::schedule_syncs( $user_ids, sprintf( 'RAS Group subscription %d settings changed', $subscription->get_id() ) );
	}

	/**
	 * Queue a background look at the groups a product turned on or off. A product can
	 * have many, so none of them is loaded in the request that saves it.
	 *
	 * @param int $product_id Product or variation ID.
	 */
	public static function group_product_toggled( $product_id ) {
		if ( function_exists( 'as_enqueue_async_action' ) && self::is_content_access_pushed() ) {
			\as_enqueue_async_action( self::GROUP_PRODUCT_SYNC_HOOK, [ (int) $product_id, 0 ], 'newspack' );
		}
	}

	/**
	 * Schedule a sync for the readers of the groups that follow a product's toggle, a
	 * batch of groups per run.
	 *
	 * Only groups that have members are covered. Without members, a toggle changes one
	 * field of the owner's (Content Access Group), and syncing every subscriber of the
	 * product for it would cost more than waiting for their next sync.
	 *
	 * @param int $product_id Product or variation ID.
	 * @param int $after_id   Subscription ID the previous run stopped at.
	 */
	public static function sync_group_product_readers( $product_id, $after_id = 0 ) {
		if ( ! function_exists( 'wcs_get_subscription' ) || ! Contact_Sync::has_one_syncable_integration() || ! self::is_content_access_pushed() ) {
			return;
		}
		$subscription_ids = Group_Subscription_Settings::get_subscription_ids_with_members( (int) $after_id, self::GROUPS_PER_RUN );
		// Queued before the batch, so a batch that dies doesn't take the later ones with it.
		if ( count( $subscription_ids ) === self::GROUPS_PER_RUN ) {
			\as_enqueue_async_action( self::GROUP_PRODUCT_SYNC_HOOK, [ (int) $product_id, end( $subscription_ids ) ], 'newspack' );
		}
		foreach ( $subscription_ids as $subscription_id ) {
			$subscription = \wcs_get_subscription( $subscription_id );
			if ( ! $subscription || ! Group_Subscription_Settings::inherits_toggle_from( $subscription, (int) $product_id ) || ! self::can_grant_access( $subscription ) ) {
				continue;
			}
			// Read from the group itself: get_subscription_readers() lists no members once it is off.
			$user_ids = Group_Subscription::get_members( $subscription );
			if ( Sync_Metadata::is_field_push_enabled( 'Content_Access_Group' ) ) {
				$readers  = WooCommerce_Subscriptions::get_subscription_readers( $subscription );
				$user_ids = array_merge( $user_ids, [ $readers['purchaser'], $readers['recipient'] ] );
			}
			self::schedule_syncs( $user_ids, sprintf( 'RAS Group subscriptions changed for product %d', $product_id ) );
		}
	}

	/**
	 * Whether a subscription's status can give its readers access. When it can't, their
	 * Content Access fields don't mention it, whatever its group settings say.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 *
	 * @return bool
	 */
	private static function can_grant_access( $subscription ): bool {
		return $subscription->has_status( WooCommerce_Connection::ACTIVE_SUBSCRIPTION_STATUSES )
			|| WooCommerce_Connection::is_subscription_in_payment_recovery( $subscription );
	}

	/**
	 * Whether an integration sends any of the Content Access fields.
	 *
	 * @return bool
	 */
	private static function is_content_access_pushed() {
		return (bool) array_filter( array_keys( Content_Access_Metadata::get_fields() ), [ Sync_Metadata::class, 'is_field_push_enabled' ] );
	}

	/**
	 * Schedule a background ESP sync per reader on Contact_Sync's own hook, unless
	 * an identical one is pending. A context naming only the subscription lets a
	 * renewal's on-hold and active events share one. A running sync doesn't count: it
	 * may have read the reader's data before this change.
	 *
	 * @param int[]  $user_ids Readers to sync.
	 * @param string $context  Why they need syncing.
	 */
	private static function schedule_syncs( array $user_ids, string $context ): void {
		foreach ( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) as $user_id ) {
			$args = [ $user_id, $context ];
			// Not AS's $unique flag, which ignores the arguments and would keep only the first reader.
			$pending = \as_get_scheduled_actions(
				[
					'hook'     => 'newspack_scheduled_esp_sync',
					'args'     => $args,
					'group'    => 'newspack',
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
				],
				'ids'
			);
			if ( empty( $pending ) ) {
				\as_enqueue_async_action( 'newspack_scheduled_esp_sync', $args, 'newspack' );
			}
		}
	}

	/**
	 * Handle a reader delete sync.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function reader_delete_sync( $timestamp, $data, $client_id ) {
		if ( empty( $data['email'] ) ) {
			return;
		}
		$email   = $data['email'];
		$user_id = $data['user_id'] ?? 0;

		$stored_data = $user_id ? get_transient( 'newspack_user_deletion_data_' . $user_id ) : false;
		if ( $stored_data && ! empty( $stored_data['customer_data'] ) ) {
			$contact = $stored_data['customer_data'];
		} else {
			$contact = [
				'email'    => $email,
				'metadata' => $user_id ? [ 'account' => $user_id ] : [],
			];
		}

		if ( $user_id ) {
			delete_transient( 'newspack_user_deletion_data_' . $user_id );
		}

		Contact_Sync::handle_account_deletion( $email, $contact, 'RAS Reader deletion' );
	}

	/**
	 * Handle a newsletter subscription change.
	 *
	 * The contact is rebuilt from stored data, so the "Newsletter Selection"
	 * field comes from the legacy metadata class rather than from this handler.
	 * The reader-data handler for the same event stores the lists that class
	 * reads, and the queued sync runs at shutdown, after both handlers.
	 *
	 * That field is the only synced field a list change affects, so the sync
	 * is skipped when no push-enabled integration sends it. It is part of the
	 * legacy era's default selection and off by default on new-schema sites,
	 * where a publisher can still enable it from the Legacy panel. Where it is
	 * sent, every list change syncs the reader, including bulk ones such as
	 * membership activation and the membership-tied subscribers CLI, which
	 * fan out one upsert per reader. That is what keeps the field current; a
	 * publisher who unticks the field everywhere pays nothing per change.
	 *
	 * @param int   $timestamp Timestamp.
	 * @param array $data      Data.
	 */
	public static function newsletter_updated( $timestamp, $data ) {
		if ( empty( $data['user_id'] ) ) {
			return;
		}
		if ( ! Sync_Metadata::is_field_push_enabled( 'newsletter_selection' ) ) {
			return;
		}
		Contact_Sync::sync_contact( $data['user_id'], 'RAS Newsletter subscription updated' );
	}

	/**
	 * Handle a a new network added in the Newspack Network plugin.
	 *
	 * @param int   $timestamp Timestamp of the event.
	 * @param array $data      Data associated with the event.
	 * @param int   $client_id ID of the client that triggered the event.
	 */
	public static function network_new_reader( $timestamp, $data, $client_id ) {
		$user_id = $data['user_id'];
		$registration_site = $data['registration_site'];

		$site_url = get_site_url();
		Contact_Sync::sync_contact( $user_id, sprintf( 'RAS Newspack Network: User propagated from another site in the network. Propagated from %s to %s.', $registration_site, $site_url ) );
	}
}
Contact_Sync_Connector::init_hooks();
