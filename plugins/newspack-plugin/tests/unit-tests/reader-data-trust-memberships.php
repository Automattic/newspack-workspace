<?php
/**
 * Tests for recomputing active memberships for reader-data rules.
 *
 * @package Newspack\Tests
 * @group reader-data-trust
 */

use Newspack\Access_Rules;
use Newspack\Reader_Data;
use Newspack\Reader_Data_Trust;

/**
 * Tests for Reader_Data::compute_active_memberships() and its use in get_trusted_value().
 *
 * @group reader-data-trust
 */
class Newspack_Test_Reader_Data_Trust_Memberships extends WP_UnitTestCase {

	/**
	 * User ID.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		$this->user_id = $this->factory()->user->create();
		Reader_Data_Trust::reset_cache();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		remove_all_filters( 'newspack_reader_data_compute_active_memberships' );
		Reader_Data_Trust::reset_cache();
		parent::tear_down();
	}

	/**
	 * Report the reader's active plans as the given IDs.
	 *
	 * @param array $plan_ids Plan IDs.
	 */
	private function set_active_plans( $plan_ids ) {
		add_filter(
			'newspack_reader_data_compute_active_memberships',
			function () use ( $plan_ids ) {
				return $plan_ids;
			}
		);
	}

	/**
	 * Store a list the server did not mark, as lists stored before deploy are.
	 *
	 * @param array $plan_ids Plan IDs.
	 */
	private function store_unmarked( $plan_ids ) {
		Reader_Data::update_item( $this->user_id, 'active_memberships', $plan_ids, false );
	}

	/**
	 * An unmarked list that matches the reader's plans is marked and matches.
	 */
	public function test_unmarked_list_is_recomputed_and_matches() {
		$this->store_unmarked( [ 5 ] );
		$this->set_active_plans( [ 5 ] );
		$this->assertTrue( Access_Rules::has_reader_data( $this->user_id, 'active_memberships=[5]' ) );
		$this->assertTrue( Reader_Data_Trust::has_valid_mark( $this->user_id, 'active_memberships' ) );
	}

	/**
	 * An unmarked list keeps its stored order when the plans are the same.
	 */
	public function test_same_plans_keep_stored_order() {
		$this->store_unmarked( [ 7, 5 ] );
		$this->set_active_plans( [ 5, 7 ] );
		$this->assertSame( '[7,5]', Reader_Data_Trust::get_trusted_value( $this->user_id, 'active_memberships' ) );
	}

	/**
	 * An unmarked list that names a plan the reader lacks is corrected, not trusted.
	 */
	public function test_wrong_unmarked_list_is_corrected() {
		$this->store_unmarked( [ 5 ] );
		$this->set_active_plans( [ 9 ] );
		$this->assertFalse( Access_Rules::has_reader_data( $this->user_id, 'active_memberships=[5]' ) );
		$this->assertSame( '[9]', Reader_Data_Trust::get_trusted_value( $this->user_id, 'active_memberships' ) );
	}

	/**
	 * A missing list is computed for a reader who never logged in after deploy.
	 */
	public function test_missing_list_is_computed() {
		$this->set_active_plans( [ 5 ] );
		$this->assertTrue( Access_Rules::has_reader_data( $this->user_id, 'active_memberships=[5]' ) );
	}

	/**
	 * A reader with no memberships gets a marked empty list, which matches no plan.
	 */
	public function test_non_member_gets_marked_empty_list() {
		$this->set_active_plans( [] );
		$this->assertSame( '[]', Reader_Data_Trust::get_trusted_value( $this->user_id, 'active_memberships' ) );
		$this->assertFalse( Access_Rules::has_reader_data( $this->user_id, 'active_memberships=[5]' ) );
	}

	/**
	 * Without WooCommerce Memberships, an unmarked list is left alone and does not match.
	 */
	public function test_unmarked_list_without_memberships_is_not_trusted() {
		if ( function_exists( 'wc_memberships_get_user_memberships' ) ) {
			$this->markTestSkipped( 'WooCommerce Memberships is loaded.' );
		}
		$this->store_unmarked( [ 5 ] );
		$this->assertFalse( Access_Rules::has_reader_data( $this->user_id, 'active_memberships=[5]' ) );
		$this->assertTrue( Reader_Data_Trust::has_unmarked_value( $this->user_id, 'active_memberships' ) );
	}
}
