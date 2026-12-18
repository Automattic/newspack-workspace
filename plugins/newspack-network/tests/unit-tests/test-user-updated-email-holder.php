<?php
/**
 * Class Test_User_Updated_Email_Holder
 *
 * @package Newspack_Network
 */

use Newspack\Subscribers_Accounts;
use Newspack_Network\Data_Listeners;
use Newspack_Network\Incoming_Events\User_Updated;
use Newspack_Network\User_Update_Watcher;

require_once __DIR__ . '/mock-reader-activation.php';
require_once __DIR__ . '/mock-subscribers-accounts.php';

/**
 * A reader's email change, where the new email belonged to an empty account
 * the origin site deleted. Other sites can hold their own copy of that
 * account, which would block the change there; and the origin's deletion must
 * not send the deleted account's blanked profile to those sites.
 *
 * @group incoming-user-sync
 */
class Test_User_Updated_Email_Holder extends WP_UnitTestCase {

	/**
	 * Whether the user update watcher was enabled before the test.
	 *
	 * @var bool
	 */
	private $original_watcher_enabled;

	/**
	 * Save the watcher flag and reset the stand-in.
	 */
	public function set_up() {
		parent::set_up();
		$this->original_watcher_enabled = User_Update_Watcher::$enabled;
		Subscribers_Accounts::$empty = [];
		Subscribers_Accounts::$asked = [];
	}

	/**
	 * Restore the watcher flag and clear its queued changes.
	 */
	public function tear_down() {
		User_Update_Watcher::$enabled       = $this->original_watcher_enabled;
		User_Update_Watcher::$updated_users = [];
		parent::tear_down();
	}

	/**
	 * Process an email change for the account with $old_email.
	 *
	 * @param string $old_email The reader's email on the sending site before the change.
	 * @param string $new_email The reader's new email.
	 */
	private function change_email( $old_email, $new_email ) {
		$event = new User_Updated(
			'https://node.example.test',
			[
				'email' => $old_email,
				'prop'  => [ 'user_email' => $new_email ],
			],
			time()
		);
		$event->maybe_update_user();
	}

	/**
	 * The copy of the empty account is deleted, and the reader takes its email.
	 * When the copy has something on it, it keeps the email and the reader
	 * keeps theirs.
	 */
	public function test_email_change_frees_the_email_only_from_an_empty_account() {
		$reader = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader-old@example.test',
			]
		);
		$holder = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader-new@example.test',
			]
		);

		$this->change_email( 'reader-old@example.test', 'reader-new@example.test' );
		$this->assertSame( 'reader-old@example.test', get_userdata( $reader )->user_email );
		$this->assertInstanceOf( WP_User::class, get_userdata( $holder ) );

		Subscribers_Accounts::$empty = [ $holder ];
		$this->change_email( 'reader-old@example.test', 'reader-new@example.test' );
		$this->assertFalse( get_userdata( $holder ) );
		$this->assertSame( 'reader-new@example.test', get_userdata( $reader )->user_email );
	}

	/**
	 * Freeing the email runs after the identity gate, so an event aimed at an
	 * account with a role the network does not sync deletes nothing. This fails
	 * if the call moves above the gate or reads the incoming props directly.
	 */
	public function test_email_change_for_a_non_synced_account_deletes_nothing() {
		$this->factory->user->create(
			[
				'role'       => 'administrator',
				'user_email' => 'staff-old@example.test',
			]
		);
		$holder = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'staff-new@example.test',
			]
		);

		$this->change_email( 'staff-old@example.test', 'staff-new@example.test' );

		$this->assertSame( [], Subscribers_Accounts::$asked );
		$this->assertInstanceOf( WP_User::class, get_userdata( $holder ) );
	}

	/**
	 * Deleting an account removes its meta row by row, which the watcher sees as
	 * profile changes. Those are dropped, or other sites would blank the name of
	 * whichever account holds that email there. The watcher stays on, so a change
	 * to another account later in the same request still reaches the network.
	 */
	public function test_deleted_user_sends_no_profile_update_and_others_still_sync() {
		$domain  = '@example.test';
		$deleted = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'sent-deletion' . $domain,
				'first_name' => 'Deleted',
			]
		);
		$other   = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'other-reader' . $domain,
			]
		);
		User_Update_Watcher::$enabled       = true;
		User_Update_Watcher::$updated_users = [];

		// The listener that builds the payload of a deletion sent to the network.
		$payload = Data_Listeners::user_deleted( $deleted, null, get_userdata( $deleted ) );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $deleted );
		update_user_meta( $other, 'first_name', 'Renamed' );

		$this->assertSame( [ 'email' => 'sent-deletion' . $domain ], $payload );
		$this->assertArrayNotHasKey( $deleted, User_Update_Watcher::$updated_users );
		$this->assertSame( 'Renamed', User_Update_Watcher::$updated_users[ $other ]['meta']['first_name'] ?? null );
	}
}
