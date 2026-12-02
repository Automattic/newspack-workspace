<?php
/**
 * Class Test Subscription List Sections
 *
 * @package Newspack_Newsletters
 */

use Newspack\Newsletters\Subscription_List;
use Newspack\Newsletters\Subscription_List_Sections;
use Newspack\Newsletters\Subscription_Lists;

/**
 * Sections that group lists on the reader's Newsletters page: their storage,
 * order, REST endpoints, and the migration of free-text section names.
 */
class Subscription_List_Sections_Test extends WP_UnitTestCase {

	/**
	 * Remove the migration flag.
	 */
	public function tear_down() {
		delete_option( Subscription_List_Sections::MIGRATED_OPTION );
		parent::tear_down();
	}

	/**
	 * Create a list, as a post, with a free-text section stored the way it was
	 * before sections were terms.
	 *
	 * @param string $title   List title.
	 * @param string $section Free-text section.
	 * @param string $date    Post date, which drove the list order before.
	 * @return Subscription_List
	 */
	private function create_legacy_list( $title, $section, $date ) {
		$post_id = self::factory()->post->create(
			[
				'post_type'   => Subscription_Lists::CPT,
				'post_title'  => $title,
				'post_status' => 'publish',
				'post_date'   => $date,
			]
		);
		if ( null !== $section ) {
			update_post_meta( $post_id, Subscription_List::SECTION_META, $section );
		}
		return new Subscription_List( $post_id );
	}

	/**
	 * Names of every section, in order.
	 *
	 * @return string[]
	 */
	private function section_names() {
		return wp_list_pluck( Subscription_List_Sections::get_sections(), 'name' );
	}

	/**
	 * Free-text names move into sections, matched ignoring case and spaces, in the
	 * order the reader's page showed them, and no list loses its section.
	 */
	public function test_migration_moves_free_text_names_into_sections() {
		$oldest = $this->create_legacy_list( 'Oldest', 'technology', '2026-01-01 00:00:00' );
		$middle = $this->create_legacy_list( 'Middle', 'Food', '2026-02-01 00:00:00' );
		$newest = $this->create_legacy_list( 'Newest', ' Technology ', '2026-03-01 00:00:00' );
		$none   = $this->create_legacy_list( 'None', '', '2026-04-01 00:00:00' );

		$this->assertTrue( Subscription_List_Sections::migrate_free_text_sections() );

		$this->assertSame( [ 'Technology', 'Food' ], $this->section_names(), 'Sections follow the old page order: newest list first.' );
		$technology = Subscription_List_Sections::find_by_name( 'TECHNOLOGY' );
		$this->assertSame( $technology, ( new Subscription_List( $oldest->get_id() ) )->get_section_id() );
		$this->assertSame( $technology, ( new Subscription_List( $newest->get_id() ) )->get_section_id() );
		$this->assertSame( 'Food', ( new Subscription_List( $middle->get_id() ) )->get_section() );
		$this->assertSame( 0, ( new Subscription_List( $none->get_id() ) )->get_section_id() );
		foreach ( [ $oldest, $middle, $newest, $none ] as $list ) {
			$this->assertSame( '', get_post_meta( $list->get_id(), Subscription_List::SECTION_META, true ), 'The free-text value is gone once moved.' );
		}
	}

	/**
	 * A second run changes nothing, and a name matching an existing section joins it
	 * instead of creating a duplicate.
	 */
	public function test_migration_is_idempotent_and_reuses_existing_sections() {
		$existing = Subscription_List_Sections::create_section( 'Food', 'Kept as is.' );
		$list     = $this->create_legacy_list( 'Recipes', 'FOOD', '2026-01-01 00:00:00' );

		$this->assertTrue( Subscription_List_Sections::migrate_free_text_sections() );
		$this->assertTrue( Subscription_List_Sections::migrate_free_text_sections() );

		$this->assertSame( [ 'Food' ], $this->section_names() );
		$this->assertSame( $existing['id'], ( new Subscription_List( $list->get_id() ) )->get_section_id() );
		$this->assertSame( 'Kept as is.', Subscription_List_Sections::get_section( $existing['id'] )['description'] );
	}

	/**
	 * A list already in a section keeps it, and its leftover free-text value is
	 * cleared rather than moving it.
	 */
	public function test_migration_keeps_a_section_already_set() {
		$news = Subscription_List_Sections::create_section( 'News' );
		$list = $this->create_legacy_list( 'Morning', 'Sports', '2026-01-01 00:00:00' );
		wp_set_object_terms( $list->get_id(), [ $news['id'] ], Subscription_List_Sections::TAXONOMY );

		Subscription_List_Sections::migrate_free_text_sections();

		$this->assertSame( $news['id'], ( new Subscription_List( $list->get_id() ) )->get_section_id() );
		$this->assertSame( [ 'News' ], $this->section_names() );
	}

	/**
	 * The migration runs once, then sets its flag.
	 */
	public function test_migration_runs_once() {
		Subscription_List_Sections::maybe_migrate_free_text_sections();
		$this->assertTrue( (bool) get_option( Subscription_List_Sections::MIGRATED_OPTION ) );

		$list = $this->create_legacy_list( 'Late', 'Late section', '2026-01-01 00:00:00' );
		Subscription_List_Sections::maybe_migrate_free_text_sections();

		$this->assertSame( 0, ( new Subscription_List( $list->get_id() ) )->get_section_id() );
		$this->assertSame( 'Late section', get_post_meta( $list->get_id(), Subscription_List::SECTION_META, true ) );
	}

	/**
	 * Section names are required and unique ignoring case, for new and renamed sections.
	 */
	public function test_section_names_are_required_and_unique() {
		$food = Subscription_List_Sections::create_section( 'Food', 'Recipes.' );

		$this->assertWPError( Subscription_List_Sections::create_section( '  ' ) );
		$duplicate = Subscription_List_Sections::create_section( ' food ' );
		$this->assertWPError( $duplicate );
		$this->assertSame( 'newspack_newsletters_section_exists', $duplicate->get_error_code() );

		$sports = Subscription_List_Sections::create_section( 'Sports' );
		$this->assertWPError( Subscription_List_Sections::update_section( $sports['id'], 'FOOD' ) );

		$renamed = Subscription_List_Sections::update_section( $food['id'], 'Food & Drink', 'Recipes and bars.' );
		$this->assertSame( 'Food & Drink', $renamed['name'] );
		$this->assertSame( 'Recipes and bars.', $renamed['description'] );
		$this->assertSame( 'Recipes and bars.', Subscription_List_Sections::update_section( $food['id'], 'food & drink', 'Recipes and bars.' )['description'], 'A section may change the case of its own name.' );
	}

	/**
	 * New sections go last; reordering puts the given sections first and keeps the rest.
	 */
	public function test_sections_keep_the_order_set() {
		$a = Subscription_List_Sections::create_section( 'A' );
		$b = Subscription_List_Sections::create_section( 'B' );
		$c = Subscription_List_Sections::create_section( 'C' );
		$this->assertSame( [ 'A', 'B', 'C' ], $this->section_names() );

		Subscription_List_Sections::reorder_sections( [ $c['id'], $a['id'] ] );
		$this->assertSame( [ 'C', 'A', 'B' ], $this->section_names() );

		Subscription_List_Sections::delete_section( $a['id'] );
		$this->assertSame( [ 1, 2 ], wp_list_pluck( Subscription_List_Sections::get_sections(), 'order' ), 'Deleting a section closes the gap.' );
		Subscription_List_Sections::create_section( 'D' );
		$this->assertSame( [ 'C', 'B', 'D' ], $this->section_names() );
	}

	/**
	 * Deleting a section keeps its lists, without a section.
	 */
	public function test_deleting_a_section_keeps_its_lists() {
		$section = Subscription_List_Sections::create_section( 'Food' );
		$list    = Subscription_Lists::create_local_list( 'Recipes' );
		$list->update( [ 'section_id' => $section['id'] ] );

		$this->assertTrue( Subscription_List_Sections::delete_section( $section['id'] ) );

		$this->assertNotNull( get_post( $list->get_id() ) );
		$this->assertSame( 0, ( new Subscription_List( $list->get_id() ) )->get_section_id() );
		$this->assertWPError( Subscription_List_Sections::delete_section( $section['id'] ) );
	}

	/**
	 * Lists follow the order set, new lists go last, and a list moved into a
	 * section joins the end of it.
	 */
	public function test_lists_keep_the_order_set() {
		$first  = Subscription_Lists::create_local_list( 'First' );
		$second = Subscription_Lists::create_local_list( 'Second' );
		$third  = Subscription_Lists::create_local_list( 'Third' );
		$titles = function () {
			return array_map(
				function ( $list ) {
					return $list->get_title();
				},
				Subscription_Lists::get_all()
			);
		};
		$this->assertSame( [ 'First', 'Second', 'Third' ], $titles() );

		$this->assertTrue( Subscription_List_Sections::reorder_lists( [ $third->get_id(), $first->get_id(), $second->get_id() ] ) );
		$this->assertSame( [ 'Third', 'First', 'Second' ], $titles() );

		$section = Subscription_List_Sections::create_section( 'News' );
		( new Subscription_List( $third->get_id() ) )->update( [ 'section_id' => $section['id'] ] );
		$this->assertSame( [ 'First', 'Second', 'Third' ], $titles(), 'A list moved into a section goes to its end.' );

		$this->assertWPError( Subscription_List_Sections::reorder_lists( [ self::factory()->post->create() ] ) );
	}

	/**
	 * Only administrators reach the endpoints, which create, update, order and delete sections.
	 */
	public function test_rest_endpoints() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/newspack-newsletters/v1/lists/sections' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request = new WP_REST_Request( 'POST', '/newspack-newsletters/v1/lists/sections' );
		$request->set_body_params(
			[
				'name'        => 'Food',
				'description' => 'Recipes.',
			]
		);
		$food = rest_do_request( $request )->get_data();
		$this->assertSame( 'Food', $food['name'] );

		$request->set_body_params( [ 'name' => 'FOOD' ] );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );

		$request->set_body_params( [ 'name' => 'Sports' ] );
		$sports = rest_do_request( $request )->get_data();

		$request = new WP_REST_Request( 'PATCH', '/newspack-newsletters/v1/lists/sections/' . $food['id'] );
		$request->set_body_params(
			[
				'name'        => 'Food and drink',
				'description' => '',
			]
		);
		$this->assertSame( 'Food and drink', rest_do_request( $request )->get_data()['name'] );

		$request = new WP_REST_Request( 'PUT', '/newspack-newsletters/v1/lists/sections/order' );
		$request->set_body_params( [ 'ids' => [ $sports['id'], $food['id'] ] ] );
		$this->assertSame( [ 'Sports', 'Food and drink' ], wp_list_pluck( rest_do_request( $request )->get_data(), 'name' ) );

		$list    = Subscription_Lists::create_local_list( 'One' );
		$other   = Subscription_Lists::create_local_list( 'Two' );
		$request = new WP_REST_Request( 'PUT', '/newspack-newsletters/v1/lists/order' );
		$request->set_body_params( [ 'ids' => [ $other->get_id(), $list->get_id() ] ] );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertLessThan( ( new Subscription_List( $list->get_id() ) )->get_order(), ( new Subscription_List( $other->get_id() ) )->get_order() );

		$request = new WP_REST_Request( 'DELETE', '/newspack-newsletters/v1/lists/sections/' . $sports['id'] );
		$this->assertTrue( rest_do_request( $request )->get_data()['deleted'] );
		$this->assertSame( 404, rest_do_request( $request )->get_status() );
		$this->assertSame( [ 'Food and drink' ], $this->section_names() );
	}
}
