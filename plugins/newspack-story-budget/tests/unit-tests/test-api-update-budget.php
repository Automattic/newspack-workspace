<?php
/**
 * Test renaming budgets through the REST API.
 *
 * @package Newspack_Story_Budget
 */

namespace Newspack_Story_Budget;

/**
 * Budget renames dispatched through PUT /budgets/{id}.
 */
class Test_API_Update_Budget extends \WP_UnitTestCase {

	/**
	 * Setup.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
	}

	/**
	 * Teardown.
	 */
	public function tear_down() {
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create a budget with the given name.
	 *
	 * @param string $name Budget name.
	 *
	 * @return int Budget ID.
	 */
	private function create_budget( $name ) {
		return self::factory()->term->create(
			[
				'taxonomy' => Budgets::TAXONOMY,
				'name'     => $name,
			]
		);
	}

	/**
	 * Rename a budget through the REST server.
	 *
	 * @param int    $budget_id Budget ID.
	 * @param string $name      New name.
	 *
	 * @return \WP_REST_Response
	 */
	private function rename( $budget_id, $name ) {
		$request = new \WP_REST_Request( 'PUT', '/' . API::NAMESPACE . '/budgets/' . $budget_id );
		$request->set_param( 'name', $name );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Names that collide with an existing budget's slug.
	 *
	 * @return array
	 */
	public function names_taken_by_another_budget() {
		return [
			'same name'          => [ 'Desk A' ],
			'name in lower case' => [ 'desk a' ],
		];
	}

	/**
	 * Renaming a budget to another budget's name saves it with a unique slug.
	 *
	 * @dataProvider names_taken_by_another_budget
	 *
	 * @param string $new_name Name to rename to.
	 */
	public function test_rename_to_another_budgets_name_is_saved( $new_name ) {
		$budget_a = $this->create_budget( 'Desk A' );
		$budget_b = $this->create_budget( 'Desk B' );

		$response = $this->rename( $budget_b, $new_name );

		$stored = get_term( $budget_b, Budgets::TAXONOMY );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $new_name, $stored->name );
		$this->assertSame( 'desk-a-2', $stored->slug );
		$this->assertSame( $stored->name, $response->get_data()['name'] );
		$this->assertSame( $stored->slug, $response->get_data()['slug'] );

		$other = get_term( $budget_a, Budgets::TAXONOMY );
		$this->assertSame( 'Desk A', $other->name );
		$this->assertSame( 'desk-a', $other->slug );
	}

	/**
	 * Changing only the case of a budget's own name keeps its slug, even when
	 * a term in another taxonomy shares that slug.
	 */
	public function test_case_only_rename_keeps_slug() {
		// wp_unique_term_slug() looks for the slug in every taxonomy, so this
		// category would give the budget a "-2" slug if the rename made its own
		// slug unique.
		self::factory()->category->create( [ 'name' => 'Desk A' ] );
		$budget_id = $this->create_budget( 'Desk A' );

		$response = $this->rename( $budget_id, 'DESK A' );

		$stored = get_term( $budget_id, Budgets::TAXONOMY );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'DESK A', $stored->name );
		$this->assertSame( 'desk-a', $stored->slug );
	}

	/**
	 * A rename the term update rejects returns an error, not the unsaved name.
	 */
	public function test_rejected_rename_returns_an_error() {
		$budget_id = $this->create_budget( 'Desk B' );

		// Sanitizing strips the markup and leaves an empty name, which the term update rejects.
		$response = $this->rename( $budget_id, '<b></b>' );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'empty_term_name', $response->get_data()['code'] );
		$this->assertSame( 'Desk B', get_term( $budget_id, Budgets::TAXONOMY )->name );
	}
}
