<?php
/**
 * Newspack User Updated Incoming Event class
 *
 * @package Newspack
 */

namespace Newspack_Network\Incoming_Events;

use Newspack_Network\User_Update_Watcher;
use Newspack_Network\Debugger;
use Newspack_Network\Utils\Users as User_Utils;

/**
 * Class to handle the User Updated Event
 *
 * This event is always sent from the Hub and received by Nodes.
 */
class User_Updated extends Abstract_Incoming_Event {

	/**
	 * Processes the event
	 *
	 * @return void
	 */
	public function post_process_in_hub() {
		$this->maybe_update_user();
	}

	/**
	 * Process event in Node
	 *
	 * @return void
	 */
	public function process_in_node() {
		$this->maybe_update_user();
	}

	/**
	 * Maybe updates a new WP user based on this event
	 *
	 * @return void
	 */
	public function maybe_update_user() {
		$email = $this->get_email();
		Debugger::log( sprintf( 'Processing user_updated for %s from %s.', $email, $this->get_site() ) );
		if ( ! $email ) {
			return;
		}
		$existing_user = get_user_by( 'email', $email );

		if ( ! $existing_user ) {
			Debugger::log( 'User not found, skipping.' );
			return;
		}

		User_Update_Watcher::$enabled = false;

		$data = $this->get_data();

		// Only the fixed set of profile fields and meta keys that the user sync tracks are
		// applied. The incoming payload is signed by the sending site but not otherwise
		// validated, so an arbitrary key (e.g. user_pass, role, wp_capabilities,
		// _application_passwords) must never reach wp_update_user() / update_user_meta().
		//
		// The display name and email address are further gated on the target's own role:
		// they only apply to an account the sync itself is allowed to resolve into (a synced
		// reader, or one with no role at all), never to a role set outside the network. The
		// user URL and watched meta (bio, social links, etc.) are unaffected by this gate—
		// that sync also covers staff bylines, which legitimately hold a role outside the
		// synced set.
		if ( isset( $data->prop ) ) {
			$incoming_props      = (array) $data->prop;
			$can_sync_identity   = User_Utils::is_syncable_account( $existing_user );
			$identity_prop_keys  = [ 'display_name', 'user_email' ];
			$update_array        = [
				'ID' => $existing_user->ID,
			];
			foreach ( User_Update_Watcher::$user_props as $prop_key ) {
				if ( ! isset( $incoming_props[ $prop_key ] ) ) {
					continue;
				}
				if ( in_array( $prop_key, $identity_prop_keys, true ) && ! $can_sync_identity ) {
					continue;
				}
				$update_array[ $prop_key ] = $incoming_props[ $prop_key ];
			}
			$freed_from = isset( $update_array['user_email'] ) ? $this->maybe_free_email( $existing_user, (string) $update_array['user_email'] ) : 0;
			// Only update if at least one allowed prop is present; $update_array always has 'ID'.
			if ( count( $update_array ) > 1 ) {
				Debugger::log( 'Updating user with data: ' . print_r( $update_array, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
				$result = wp_update_user( $update_array );
				if ( is_wp_error( $result ) ) {
					Debugger::log(
						$freed_from
							? sprintf( 'User update failed after deleting user %d to free the email: %s', $freed_from, $result->get_error_message() )
							: 'User update failed: ' . $result->get_error_message()
					);
				}
			}
		}

		if ( isset( $data->meta ) ) {
			$incoming_meta = (array) $data->meta;
			foreach ( User_Update_Watcher::get_writable_meta() as $meta_key ) {
				if ( isset( $incoming_meta[ $meta_key ] ) ) {
					Debugger::log( 'Updating user meta: ' . $meta_key );
					update_user_meta( $existing_user->ID, $meta_key, $incoming_meta[ $meta_key ] );
				}
			}

			User_Utils::maybe_sideload_avatar( $existing_user->ID, $data->meta, true );
		}
	}

	/**
	 * Free the reader's new email when another account on this site holds it.
	 *
	 * The Subscribers wizard lets an admin give a reader the email of an empty
	 * account, which it deletes on that site only. This site can hold its own
	 * copy of that account, which would block the email change. The same holds
	 * for any synced email change that collides here: a reader's verified change
	 * in My Account, or an admin's edit in wp-admin on another site. Email is the
	 * reader's identity across the network, as it is for user deletion, so the
	 * holder is deleted when the Newspack plugin finds it empty on this site. An
	 * account with anything on it keeps the email, and the update fails and is logged.
	 *
	 * The holder goes before the update, which needs the email free. If the
	 * update still fails, the log names the deleted account.
	 *
	 * @param \WP_User $reader    The reader whose email changes.
	 * @param string   $new_email The reader's new email.
	 *
	 * @return int The ID of the account deleted to free the email, or 0.
	 */
	private function maybe_free_email( \WP_User $reader, string $new_email ): int {
		$holder = get_user_by( 'email', $new_email );
		if ( ! $holder || (int) $holder->ID === (int) $reader->ID ) {
			return 0;
		}
		if ( ! method_exists( '\Newspack\Subscribers_Accounts', 'free_email' ) ) {
			Debugger::log( sprintf( 'Email %s is held by user %d, and the Newspack plugin cannot free it.', $new_email, $holder->ID ) );
			return 0;
		}
		if ( ! \Newspack\Subscribers_Accounts::free_email( $holder ) ) {
			Debugger::log( sprintf( 'User %d holds %s and is not empty, so it was kept.', $holder->ID, $new_email ) );
			return 0;
		}
		Debugger::log( sprintf( 'Deleted empty user %d to free %s.', $holder->ID, $new_email ) );
		return (int) $holder->ID;
	}
}
