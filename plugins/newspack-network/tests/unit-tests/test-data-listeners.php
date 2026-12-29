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
		User_Update_Watcher::$enabled       = $this->original_watcher_enabled;
		User_Update_Watcher::$updated_users = [];
		remove_filter( 'newspack_network_process_user_deleted', '__return_false' );
		parent::tear_down();
	}

	/**
	 * A deletion kept off the network never becomes a profile update there, and a change
	 * to another account in the same request still reaches it.
	 */
	public function test_unbroadcast_deletion_sends_no_profile_update_and_others_still_sync() {
		$deleted = self::factory()->user->create( [ 'first_name' => 'Deleted' ] );
		$other   = self::factory()->user->create();
		add_filter( 'newspack_network_process_user_deleted', '__return_false' );
		User_Update_Watcher::$enabled       = true;
		User_Update_Watcher::$updated_users = [];

		$this->assertNull( Data_Listeners::user_deleted( $deleted, null, get_userdata( $deleted ) ) );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $deleted );
		update_user_meta( $other, 'first_name', 'Renamed' );

		$this->assertArrayNotHasKey( $deleted, User_Update_Watcher::$updated_users );
		$this->assertSame( 'Renamed', User_Update_Watcher::$updated_users[ $other ]['meta']['first_name'] ?? null );
	}
}
