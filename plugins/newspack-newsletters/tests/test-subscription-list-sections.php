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
 * order and REST endpoints.
 */
class Subscription_List_Sections_Test extends WP_UnitTestCase {

	/**
	 * Names of every section, in order.
	 *
	 * @return string[]
	 */
	private function section_names() {
		return wp_list_pluck( Subscription_List_Sections::get_sections(), 'name' );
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
	 * Lists that all share one position, as every list did before lists had an
	 * order, take the order of a drag.
	 */
	public function test_reordering_lists_that_share_a_position() {
		$first  = Subscription_Lists::create_local_list( 'First' );
		$second = Subscription_Lists::create_local_list( 'Second' );
		$third  = Subscription_Lists::create_local_list( 'Third' );
		foreach ( [ $first, $second, $third ] as $list ) {
			Subscription_List_Sections::set_list_order( $list->get_id(), 0 );
		}

		$this->assertTrue( Subscription_List_Sections::reorder_lists( [ $third->get_id(), $first->get_id(), $second->get_id() ] ) );

		$this->assertSame(
			[ 'Third', 'First', 'Second' ],
			array_map(
				function ( $list ) {
					return $list->get_title();
				},
				Subscription_Lists::get_all()
			)
		);
		$this->assertSame(
			[ 0, 1, 2 ],
			[
				( new Subscription_List( $third->get_id() ) )->get_order(),
				( new Subscription_List( $first->get_id() ) )->get_order(),
				( new Subscription_List( $second->get_id() ) )->get_order(),
			]
		);
	}

	/**
	 * A name and description with characters core escapes or strips come back
	 * from the REST API as the administrator typed them, and still block a
	 * duplicate name.
	 */
	public function test_section_text_round_trips_through_the_rest_api() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$name        = 'News & Views \\ x';
		$description = 'Q&A "quoted" C:\\path <3';

		$request = new WP_REST_Request( 'POST', '/newspack-newsletters/v1/lists/sections' );
		$request->set_body_params(
			[
				'name'        => $name,
				'description' => $description,
			]
		);
		$created = rest_do_request( $request )->get_data();
		$this->assertSame( $name, $created['name'] );
		$this->assertSame( $description, $created['description'] );

		$request = new WP_REST_Request( 'GET', '/newspack-newsletters/v1/lists/sections' );
		$listed  = rest_do_request( $request )->get_data();
		$this->assertSame( $name, $listed[0]['name'] );
		$this->assertSame( $description, $listed[0]['description'] );

		$request = new WP_REST_Request( 'PATCH', '/newspack-newsletters/v1/lists/sections/' . $created['id'] );
		$request->set_body_params(
			[
				'name'        => $name,
				'description' => $description,
			]
		);
		$updated = rest_do_request( $request )->get_data();
		$this->assertSame( $name, $updated['name'] );
		$this->assertSame( $description, $updated['description'] );

		$this->assertSame( $created['id'], Subscription_List_Sections::find_by_name( ' news & views \\ X ' ) );
		$request = new WP_REST_Request( 'POST', '/newspack-newsletters/v1/lists/sections' );
		$request->set_body_params( [ 'name' => 'NEWS & VIEWS \\ x' ] );
		$this->assertSame( 400, rest_do_request( $request )->get_status(), 'A duplicate name is refused.' );
	}

	/**
	 * Updating a section without a description keeps the one it has.
	 */
	public function test_update_without_a_description_keeps_it() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$section = Subscription_List_Sections::create_section( 'Food', 'Recipes.' );

		$request = new WP_REST_Request( 'PATCH', '/newspack-newsletters/v1/lists/sections/' . $section['id'] );
		$request->set_body_params( [ 'name' => 'Food and drink' ] );
		$updated = rest_do_request( $request )->get_data();

		$this->assertSame( 'Food and drink', $updated['name'] );
		$this->assertSame( 'Recipes.', $updated['description'] );
	}

	/**
	 * Only administrators reach the endpoints.
	 */
	public function test_rest_endpoints_refuse_non_administrators() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/newspack-newsletters/v1/lists/sections' ) )->get_status() );
		$request = new WP_REST_Request( 'PUT', '/newspack-newsletters/v1/lists/order' );
		$request->set_body_params( [ 'ids' => [ Subscription_Lists::create_local_list( 'One' )->get_id() ] ] );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}

	/**
	 * The endpoints create, update, order and delete sections, and order lists.
	 */
	public function test_rest_endpoints_create_update_order_and_delete() {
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
