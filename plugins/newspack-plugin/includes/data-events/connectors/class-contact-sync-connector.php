<?php
/**
 * Newspack Data Events Contact Sync Connector.
 *
 * @package Newspack
 */

namespace Newspack\Data_Events\Connectors;

use Newspack\Data_Events;
use Newspack\Reader_Activation\Contact_Sync;
use Newspack\Reader_Activation\Integrations\Contact_Pull;
use Newspack\WooCommerce_Connection;
use Newspack\Reader_Activation\Sync\WooCommerce as Sync_WooCommerce;
use Newspack\Reader_Activation\Sync\Metadata as Sync_Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * Contact Sync Connector Class.
 */
class Contact_Sync_Connector {
	/**
	 * Initialize hooks.
	 */
	public static function init_hooks() {
		add_action( 'init', [ __CLASS__, 'register_handlers' ] );
		// Store user data before deletion.
		add_action( 'delete_user', [ __CLASS__, 'store_user_data_before_deletion' ], 5 );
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

		/**
		 * Filters the context of the contact sync a new reader's registration
		 * triggers, which Sync Activity shows as the push's trigger.
		 *
		 * @param string $context The context of the sync.
		 * @param array  $data    The event data: `user_id`, `email` and `metadata`.
		 */
		$metadata     = isset( $data['metadata'] ) && is_array( $data['metadata'] ) ? $data['metadata'] : [];
		$from_webhook = Contact_Pull::REGISTRATION_METHOD === ( $metadata['registration_method'] ?? '' );
		$context      = \apply_filters(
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

		// If user is not a Woo customer, don't need to sync them.
		if ( ! $customer->get_order_count() && empty( WooCommerce_Connection::get_active_subscriptions_for_user( $data['user_id'] ) ) ) {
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
