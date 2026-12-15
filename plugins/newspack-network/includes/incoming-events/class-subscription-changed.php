<?php
/**
 * Newspack Hub Subscription Changed Incoming Event class
 *
 * @package Newspack
 */

namespace Newspack_Network\Incoming_Events;

use Newspack_Network\Content_Gate\Access;
use Newspack_Network\Hub\Stores\Subscriptions;
use Newspack_Network\Debugger;
use Newspack_Network\User_Update_Watcher;
use Newspack_Network\Utils\Users;

/**
 * Class to handle the Subscription Changed Incoming Event
 */
class Subscription_Changed extends Woo_Item_Changed {

	const USER_SUBSCRIPTIONS_META_KEY = '_newspack_network_subscriptions';

	/**
	 * Processes the event
	 *
	 * @return void
	 */
	public function always_process_in_hub() {
		$email = $this->get_email();
		if ( ! $email ) {
			return;
		}

		$subscription_id = $this->get_id();

		if ( ! $subscription_id ) {
			return;
		}

		Subscriptions::persist( $this );
	}

	/**
	 * Processes the event
	 *
	 * @return void
	 */
	public function post_process_in_hub() {
		$this->maybe_update_user_meta();
	}

	/**
	 * Process event in Node
	 *
	 * @return void
	 */
	public function process_in_node() {
		$this->maybe_update_user_meta();
	}

	/**
	 * Updates the user meta with the subscription data
	 *
	 * @return void
	 */
	public function maybe_update_user_meta() {
		$email = $this->get_email();

		if ( ! $email ) {
			return;
		}

		Debugger::log( 'Processing subscription_changed with email: ' . $email );

		$this->remove_previous_reader_record();

		// The reader may not have an account here yet (the registration event can arrive later, or never),
		// so create it rather than lose the subscription: nothing re-sends it once the account exists.
		// Only a subscription that grants access earns an account: deleting a reader cancels their
		// subscriptions, and that cancellation would otherwise bring the account back on every other site.
		// A resend with an unchanged status (a complimentary access restamp) only updates what
		// is already here: it reaches every site at once, and would otherwise bring back
		// accounts their sites deleted.
		$existing_user = get_user_by( 'email', $email );
		if ( ! $existing_user ) {
			// A move to another reader also keeps its status, but its new reader is as new
			// here as a new subscriber, so it is not treated as a resend.
			$is_resend = $this->get_status_before() === $this->get_status_after() && ! $this->get_previous_email();
			if ( ! in_array( $this->get_status_after(), Access::ACTIVE_STATUSES, true ) || $is_resend ) {
				return;
			}
			User_Update_Watcher::$enabled = false;
			$existing_user                = Users::get_or_create_user_by_email( $email, $this->get_site(), $this->data->user_id ?? '' );
		}

		if ( ! $existing_user instanceof \WP_User ) {
			Debugger::log( 'Could not find or create a user for subscription: ' . $email );
			return;
		}

		Debugger::log( 'Found user: ' . $existing_user->ID );

		$current_value = get_user_meta( $existing_user->ID, self::USER_SUBSCRIPTIONS_META_KEY, true );

		if ( ! is_array( $current_value ) ) {
			$current_value = [];
		}

		if ( ! isset( $current_value[ $this->get_site() ] ) ) {
			$current_value[ $this->get_site() ] = [];
		}

		// The billing details let other sites show this subscription's dates and price
		// without reaching back to this one. The gift flag keeps a gift from granting its
		// buyer access. An older node doesn't send it, so what is already recorded stays.
		$current_value[ $this->get_site() ][ $this->get_id() ] = [
			'id'       => $this->get_id(),
			'status'   => $this->get_status_after(),
			'products' => $this->get_products(),
			'billing'  => $this->get_billing(),
			'is_gift'  => (bool) ( $this->data->is_gift ?? $current_value[ $this->get_site() ][ $this->get_id() ]['is_gift'] ?? false ),
		];

		Debugger::log( sprintf( 'Adding meta for site %s and subscription id %d. Value: %s', $this->get_site(), $this->get_id(), wp_json_encode( $current_value, true ) ) );

		update_user_meta( $existing_user->ID, self::USER_SUBSCRIPTIONS_META_KEY, $current_value );
	}

	/**
	 * The email of the reader the subscription belonged to before it moved to this
	 * event's reader, or an empty string when it didn't move.
	 *
	 * @return string
	 */
	public function get_previous_email(): string {
		return (string) ( $this->data->previous_email ?? '' );
	}

	/**
	 * Removes the subscription from the record of the reader it moved away from, so
	 * it stops granting them access here. Their records of other subscriptions stay.
	 *
	 * @return void
	 */
	private function remove_previous_reader_record() {
		$previous_email = $this->get_previous_email();
		if ( ! $previous_email || 0 === strcasecmp( $previous_email, (string) $this->get_email() ) ) {
			return;
		}
		$previous_reader = get_user_by( 'email', $previous_email );
		if ( ! $previous_reader ) {
			Debugger::log( sprintf( 'No account here for the previous reader of subscription %d of site %s; nothing to remove.', $this->get_id(), $this->get_site() ) );
			return;
		}
		$records = get_user_meta( $previous_reader->ID, self::USER_SUBSCRIPTIONS_META_KEY, true );
		if ( ! is_array( $records ) || ! isset( $records[ $this->get_site() ][ $this->get_id() ] ) ) {
			return;
		}
		unset( $records[ $this->get_site() ][ $this->get_id() ] );
		if ( empty( $records[ $this->get_site() ] ) ) {
			unset( $records[ $this->get_site() ] );
		}
		Debugger::log( sprintf( 'Removing subscription %d of site %s from previous reader %d', $this->get_id(), $this->get_site(), $previous_reader->ID ) );
		update_user_meta( $previous_reader->ID, self::USER_SUBSCRIPTIONS_META_KEY, $records );
	}

	/**
	 * Returns the start_date property
	 *
	 * @return ?string
	 */
	public function get_start_date() {
		return $this->data->start_date ?? null;
	}

	/**
	 * Returns the trial_end_date property
	 *
	 * @return ?string
	 */
	public function get_trial_end_date() {
		return $this->data->trial_end_date ?? null;
	}

	/**
	 * Returns the next_payment_date property
	 *
	 * @return ?string
	 */
	public function get_next_payment_date() {
		return $this->data->next_payment_date ?? null;
	}

	/**
	 * Returns the last_payment_date property
	 *
	 * @return ?string
	 */
	public function get_last_payment_date() {
		return $this->data->last_payment_date ?? null;
	}

	/**
	 * Returns the end_date property
	 *
	 * @return ?string
	 */
	public function get_end_date() {
		return $this->data->end_date ?? null;
	}

	/**
	 * Returns what the subscription costs, how often, and its dates, as the node sent them.
	 *
	 * Dates are GMT 'Y-m-d H:i:s' strings. A node running an older version sends no
	 * billing period or interval, and a date the subscription doesn't have is empty.
	 *
	 * @return array
	 */
	public function get_billing() {
		return [
			'start_date'        => $this->get_start_date(),
			'next_payment_date' => $this->get_next_payment_date(),
			'last_payment_date' => $this->get_last_payment_date(),
			'last_paid_date'    => $this->data->last_paid_date ?? null,
			'end_date'          => $this->get_end_date(),
			'total'             => $this->data->total ?? null,
			'currency'          => $this->data->currency ?? null,
			'billing_period'    => $this->data->billing_period ?? null,
			'billing_interval'  => $this->data->billing_interval ?? null,
		];
	}

	/**
	 * Returns the products property
	 *
	 * This is an array of products included in the subscription.
	 * Each product has an id, a name and a slug.
	 *
	 * @return array
	 */
	public function get_products() {
		return $this->data->products ?? [];
	}
}
