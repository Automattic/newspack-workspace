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
		// A move to a guest with no email still has to stop naming the previous reader.
		if ( ! $this->get_email() && ! $this->get_previous_email() ) {
			return;
		}

		$subscription_id = $this->get_id();

		if ( ! $subscription_id ) {
			return;
		}

		if ( ! $this->claim_turn() ) {
			return;
		}

		if ( $this->is_deleted() ) {
			Subscriptions::remove( $this );
		} else {
			Subscriptions::persist( $this );
		}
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
		$applies = $this->claim_turn();

		// Comes before the checks below: a move that arrives late still has to end the
		// previous reader's access, and a subscription can move to a guest with no email.
		$this->remove_previous_reader_record();

		$email = $this->get_email();

		if ( ! $email ) {
			return;
		}

		Debugger::log( 'Processing subscription_changed with email: ' . $email );

		if ( ! $applies ) {
			return;
		}
		if ( $this->is_deleted() ) {
			$this->remove_record( $email );
			return;
		}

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
		// buyer access, and the seat flag does the same for a group's owner who holds no
		// seat. An older node doesn't send them, so what is already recorded stays.
		$recorded = $current_value[ $this->get_site() ][ $this->get_id() ] ?? [];
		$current_value[ $this->get_site() ][ $this->get_id() ] = [
			'id'                => $this->get_id(),
			'status'            => $this->get_status_after(),
			'products'          => $this->get_products(),
			'billing'           => $this->get_billing(),
			'is_gift'           => (bool) ( $this->data->is_gift ?? $recorded['is_gift'] ?? false ),
			'is_owner_seatless' => (bool) ( $this->data->is_owner_seatless ?? $recorded['is_owner_seatless'] ?? false ),
		];

		Debugger::log( sprintf( 'Adding meta for site %s and subscription id %d. Value: %s', $this->get_site(), $this->get_id(), wp_json_encode( $current_value, true ) ) );

		update_user_meta( $existing_user->ID, self::USER_SUBSCRIPTIONS_META_KEY, $current_value );
	}

	/**
	 * Removes the subscription from the record of the reader it moved away from, so
	 * it stops granting them access here.
	 *
	 * The reader named by the latest event applied keeps it: the subscription can have
	 * moved back to them before this move arrived.
	 *
	 * @return void
	 */
	private function remove_previous_reader_record(): void {
		$previous_email = $this->get_previous_email();
		$latest         = get_transient( $this->get_latest_event_key() );
		$current_email  = (string) ( $latest['email'] ?? $this->get_email() );
		if ( $previous_email && 0 !== strcasecmp( $previous_email, $current_email ) ) {
			$this->remove_record( $previous_email );
		}
	}

	/**
	 * Whether the subscription was trashed or deleted on its own site.
	 *
	 * @return bool
	 */
	public function is_deleted(): bool {
		return ! empty( $this->data->deleted_at );
	}

	/**
	 * Removes the subscription from a reader's records. Their records of other
	 * subscriptions stay, including one with the same ID on another site.
	 *
	 * @param string $email The reader's email.
	 * @return void
	 */
	private function remove_record( string $email ): void {
		$reader  = get_user_by( 'email', $email );
		$records = $reader ? get_user_meta( $reader->ID, self::USER_SUBSCRIPTIONS_META_KEY, true ) : [];
		if ( ! isset( $records[ $this->get_site() ][ $this->get_id() ] ) ) {
			return;
		}
		unset( $records[ $this->get_site() ][ $this->get_id() ] );
		if ( empty( $records[ $this->get_site() ] ) ) {
			unset( $records[ $this->get_site() ] );
		}
		Debugger::log( sprintf( 'Removing subscription %d of site %s from user %d', $this->get_id(), $this->get_site(), $reader->ID ) );
		update_user_meta( $reader->ID, self::USER_SUBSCRIPTIONS_META_KEY, $records );
	}

	/**
	 * Whether this event still applies, given the latest one applied for the subscription.
	 * If it does, it becomes the latest.
	 *
	 * Deliveries are retried on their own, so they can arrive out of order. A late deletion
	 * would remove a subscription that has since been restored. Deleting also cancels first,
	 * in the same second: that cancellation, arriving last, would recreate what the deletion
	 * removed.
	 *
	 * The latest one is kept for longer than a site goes on retrying a delivery. It is a
	 * transient, so a flushed object cache loses it, and late events then apply.
	 *
	 * The hub asks twice for each event, and gets the same answer both times.
	 *
	 * @return bool
	 */
	private function claim_turn(): bool {
		// A backfill states the subscription as it is now, but carries its creation date.
		if ( '' === $this->get_status_before() ) {
			return true;
		}

		$key       = $this->get_latest_event_key();
		$latest    = get_transient( $key );
		$timestamp = (int) $this->get_timestamp();

		if ( is_array( $latest ) ) {
			$is_same_second_cancellation = $timestamp === $latest['timestamp'] && $latest['is_deleted'] && ! $this->is_deleted() && 'trash' !== $this->get_status_before();
			// One admin save can move a subscription and change its status. The status event
			// already names the new reader, so the move has nothing newer to say.
			$is_same_second_move = $timestamp === $latest['timestamp'] && $this->get_previous_email() && empty( $latest['is_move'] ) && 0 === strcasecmp( (string) $this->get_email(), $latest['email'] ?? '' );
			if ( $timestamp < $latest['timestamp'] || $is_same_second_cancellation || $is_same_second_move ) {
				Debugger::log( sprintf( 'Ignoring an event for subscription %d of site %s, older than the latest one applied.', $this->get_id(), $this->get_site() ) );
				return false;
			}
		}

		set_transient(
			$key,
			[
				'timestamp'  => $timestamp,
				'is_deleted' => $this->is_deleted(),
				'email'      => (string) $this->get_email(),
				'is_move'    => (bool) $this->get_previous_email(),
			],
			WEEK_IN_SECONDS
		);
		return true;
	}

	/**
	 * The transient that holds the latest event applied for this subscription.
	 *
	 * @return string
	 */
	private function get_latest_event_key(): string {
		return 'np_network_sub_latest_' . md5( $this->get_site() . '|' . $this->get_id() );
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
