<?php
/**
 * Tests for the network's data listeners.
 *
 * @package Newspack_Network
 */

use Newspack_Network\Data_Listeners;
use Newspack_Network\User_Update_Watcher;

/**
 * Test the data listeners.
 */
class TestDataListeners extends \WP_UnitTestCase {

	/**
	 * Watcher state before the test.
	 *
	 * @var bool
	 */
	private $original_watcher_enabled;

	/**
	 * Save the watcher state.
	 */
	public function set_up() {
		parent::set_up();
		$this->original_watcher_enabled = User_Update_Watcher::$enabled;
	}

	/**
	 * Restore the watcher state.
	 */
	public function tear_down() {
		User_Update_Watcher::$enabled = $this->original_watcher_enabled;
		remove_filter( 'newspack_network_process_user_deleted', '__return_false' );
		parent::tear_down();
	}

	/**
	 * A deletion kept off the network still never becomes a network update.
	 */
	public function test_unbroadcast_deletion_stops_watching_updates() {
		$user = self::factory()->user->create_and_get();
		add_filter( 'newspack_network_process_user_deleted', '__return_false' );
		User_Update_Watcher::$enabled = true;

		$this->assertNull( Data_Listeners::user_deleted( $user->ID, null, $user ) );
		$this->assertFalse( User_Update_Watcher::$enabled );
	}

	/**
	 * A broadcast deletion is no network update either.
	 */
	public function test_broadcast_deletion_stops_watching_updates() {
		$user = self::factory()->user->create_and_get();
		User_Update_Watcher::$enabled = true;

		$this->assertSame( [ 'email' => $user->user_email ], Data_Listeners::user_deleted( $user->ID, null, $user ) );
		$this->assertFalse( User_Update_Watcher::$enabled );
	}
}
