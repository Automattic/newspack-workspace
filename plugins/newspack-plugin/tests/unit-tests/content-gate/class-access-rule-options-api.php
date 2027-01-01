<?php
/**
 * Tests for the route that answers the access rule pickers.
 *
 * @package Newspack\Tests
 */

use Newspack\Access_Rules;
use Newspack\Institution;

require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * A picker holds only the names of the values a rule already stores and one page of
 * suggestions for what the publisher typed. Both come from this route, so the page
 * itself carries no option list.
 *
 * @group Access_Rules
 */
class Newspack_Test_Access_Rule_Options_API extends WP_UnitTestCase {
	/**
	 * Act as an editor, who can open the block editor's picker.
	 */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'editor' ] ) );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Ask the route for a rule's options.
	 *
	 * @param string $slug   The rule.
	 * @param array  $params The query.
	 *
	 * @return WP_REST_Response
	 */
	private function get_options( $slug, $params = [] ) {
		$request = new WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/content-gate/access-rule-options/' . $slug );
		$request->set_query_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The labels of an answer's options, by value.
	 *
	 * @param WP_REST_Response $response The answer.
	 *
	 * @return array
	 */
	private function labels( $response ) {
		return array_column( $response->get_data()['options'], 'label', 'value' );
	}

	/**
	 * Create a variation post under a mock product.
	 *
	 * @param int    $parent_id The parent product ID.
	 * @param string $title     The variation title.
	 * @param string $status    The variation status.
	 *
	 * @return int
	 */
	private function create_variation_post( $parent_id, $title, $status = 'publish' ) {
		return $this->factory->post->create(
			[
				'post_type'    => 'product_variation',
				'post_parent'  => $parent_id,
				'post_title'   => $title,
				'post_status'  => $status,
				// The factory's default excerpt holds a number, which a search by ID would match.
				'post_excerpt' => '',
			]
		);
	}

	/**
	 * The rules printed into the page say their options are fetched, and carry none.
	 */
	public function test_localized_rules_carry_no_option_lists() {
		wc_create_mock_product(
			[
				'id'   => 700,
				'type' => 'simple',
				'name' => 'Day pass',
			]
		);
		$this->factory->post->create( [ 'post_type' => Institution::POST_TYPE ] );

		foreach ( [ 'one_time_purchase', 'subscription', 'institution' ] as $slug ) {
			$rule = Access_Rules::get_access_rules_for_client()[ $slug ];
			$this->assertTrue( $rule['has_options'], $slug );
			$this->assertTrue( $rule['has_remote_options'], $slug );
			$this->assertEmpty( $rule['options'] ?? [], $slug );
			$this->assertArrayNotHasKey( 'options_query', $rule, $slug );
		}
	}

	/**
	 * A search reads one page of products by name, says when there are more, and matches
	 * the words typed as one phrase, because the picker filters its suggestions that way.
	 * A product named exactly what was typed comes first, or a page of longer names
	 * holding it would leave nothing more to type to reach it.
	 */
	public function test_search_returns_one_page_of_name_matches() {
		foreach ( [ 'Week pass', 'Archive pass', 'Day pass', 'Pass for a day', 'Tote bag', 'Pass' ] as $index => $name ) {
			wc_create_mock_product(
				[
					'id'   => 710 + $index,
					'type' => 'simple',
					'name' => $name,
				]
			);
		}

		$page = $this->get_options(
			'one_time_purchase',
			[
				'search'   => 'pass',
				'per_page' => 2,
			]
		);
		$this->assertSame( [ 'Pass', 'Archive pass' ], array_values( $this->labels( $page ) ), 'The exact name, then name order.' );
		$this->assertTrue( $page->get_data()['has_more'] );

		$phrase = $this->get_options( 'one_time_purchase', [ 'search' => 'day pass' ] );
		$this->assertSame( [ 712 => 'Day pass' ], $this->labels( $phrase ), '"Pass for a day" holds both words but not the phrase.' );
		$this->assertFalse( $phrase->get_data()['has_more'] );

		$this->assertSame( [], $this->get_options( 'one_time_purchase', [ 'search' => '0' ] )->get_data()['options'], 'A number that is no ID offers nothing.' );
	}

	/**
	 * A variation is found by its parent's name, by its own title, and by its ID, which
	 * is what a token shows. A variation of another product type is not offered, and does
	 * not use up the places a search reads.
	 */
	public function test_search_offers_variations() {
		wc_create_mock_product(
			[
				'id'   => 720,
				'type' => 'variable',
				'name' => 'Archive pass',
			]
		);
		wc_create_mock_product(
			[
				'id'   => 721,
				'type' => 'variable-subscription',
				'name' => 'Membership',
			]
		);
		$week_id = $this->create_variation_post( 720, 'Archive pass - Week' );
		$year_id = $this->create_variation_post( 720, 'Archive pass - Year' );
		$this->create_variation_post( 720, 'Archive pass - Two Year' );
		$tier_id = $this->create_variation_post( 721, 'Membership - Year' );

		$this->assertSame(
			[ 720, $week_id, $year_id, $year_id + 1 ],
			array_keys( $this->labels( $this->get_options( 'one_time_purchase', [ 'search' => 'archive' ] ) ) ),
			'A product is offered with its variations.'
		);
		$this->assertSame(
			[ $year_id, $year_id + 1 ],
			array_keys( $this->labels( $this->get_options( 'one_time_purchase', [ 'search' => 'year' ] ) ) ),
			'A word only the variations hold finds them, and not the subscription variation.'
		);
		$this->assertSame(
			[ $tier_id ],
			array_keys(
				$this->labels(
					$this->get_options(
						'subscription',
						[
							'search'   => 'year',
							'per_page' => 1,
						]
					)
				)
			),
			'Two one-time variations match first, and a page of one still reaches the tier.'
		);
		$this->assertSame(
			[ $week_id => 'Archive pass - Week' ],
			$this->labels( $this->get_options( 'one_time_purchase', [ 'search' => (string) $week_id ] ) )
		);
	}

	/**
	 * A saved rule's values are named in one request per hundred, whatever page of a
	 * search they would fall on. A value the rule cannot name is left out, which the
	 * picker shows as "not listed". A trashed subscription is named but cannot be picked.
	 */
	public function test_include_names_stored_values() {
		wc_create_mock_product(
			[
				'id'   => 730,
				'type' => 'variable',
				'name' => 'Archive pass',
			]
		);
		$week_id = $this->create_variation_post( 730, 'Archive pass - Week' );
		$this->create_variation_post( 730, 'Archive pass - Year' );
		$stored = [];
		for ( $id = 800; $id < 800 + Access_Rules::OPTIONS_MAX_PER_PAGE - 2; $id++ ) {
			wc_create_mock_product(
				[
					'id'   => $id,
					'type' => 'simple',
					'name' => 'Pass ' . $id,
				]
			);
			$stored[] = $id;
		}
		wc_create_mock_product(
			[
				'id'     => 731,
				'type'   => 'subscription',
				'name'   => 'Retired tier',
				'status' => 'trash',
			]
		);

		$named = $this->labels( $this->get_options( 'one_time_purchase', [ 'include' => array_merge( $stored, [ $week_id, 999999 ] ) ] ) );
		$this->assertCount( count( $stored ) + 1, $named, 'Every stored product is named, past the size of a search page.' );
		$this->assertSame( 'Archive pass - Week', $named[ $week_id ] );
		$this->assertArrayNotHasKey( 999999, $named );
		$this->assertArrayNotHasKey( 730, $named, 'Only the values asked for are answered.' );

		$retired = $this->get_options( 'subscription', [ 'include' => [ 731 ] ] )->get_data()['options'];
		$this->assertSame( 'Retired tier [trash]', $retired[0]['label'] );
		$this->assertFalse( $retired[0]['selectable'] );
		$this->assertSame( [], $this->get_options( 'subscription', [ 'search' => 'retired' ] )->get_data()['options'], 'A search never offers it.' );

		$too_many = $this->get_options( 'one_time_purchase', [ 'include' => range( 1, Access_Rules::OPTIONS_MAX_PER_PAGE + 1 ) ] );
		$this->assertSame( 400, $too_many->get_status() );
	}

	/**
	 * Institutions answer the same two questions, matching the words typed as one phrase
	 * in the title, exact title first.
	 */
	public function test_institutions_are_searched_and_named() {
		$library_id = $this->factory->post->create(
			[
				'post_type'  => Institution::POST_TYPE,
				'post_title' => 'City Library',
			]
		);
		$this->factory->post->create(
			[
				'post_type'    => Institution::POST_TYPE,
				'post_title'   => 'State University',
				'post_content' => 'Next to the city library.',
			]
		);
		$reversed_id = $this->factory->post->create(
			[
				'post_type'  => Institution::POST_TYPE,
				'post_title' => 'Library of the City',
			]
		);
		$exact_id    = $this->factory->post->create(
			[
				'post_type'  => Institution::POST_TYPE,
				'post_title' => 'Library',
			]
		);
		$draft_id = $this->factory->post->create(
			[
				'post_type'   => Institution::POST_TYPE,
				'post_title'  => 'Draft Library',
				'post_status' => 'draft',
			]
		);

		$this->assertSame( [ $exact_id, $library_id, $reversed_id ], array_keys( $this->labels( $this->get_options( 'institution', [ 'search' => 'library' ] ) ) ) );
		$this->assertSame( [ $library_id ], array_keys( $this->labels( $this->get_options( 'institution', [ 'search' => 'city library' ] ) ) ) );
		$this->assertSame( [], $this->get_options( 'institution', [ 'search' => '-library' ] )->get_data()['options'], 'A leading hyphen is part of the name, not an exclusion.' );
		$this->assertSame( [ $library_id ], array_keys( $this->labels( $this->get_options( 'institution', [ 'include' => [ $library_id, $draft_id ] ] ) ) ) );
	}

	/**
	 * Only someone who is shown a picker may read the options, and only for a rule that
	 * has options to fetch.
	 */
	public function test_route_is_limited_to_picker_users_and_option_rules() {
		$this->assertSame( 404, $this->get_options( 'email_domain' )->get_status() );

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'author' ] ) );
		$this->assertSame( 403, $this->get_options( 'one_time_purchase' )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get_options( 'one_time_purchase' )->get_status() );
	}

	/**
	 * Another plugin can attach a notice to an option, whether the option names a stored
	 * value or answers a search, because either can become a token.
	 */
	public function test_options_filter_reaches_both_kinds_of_answer() {
		wc_create_mock_product(
			[
				'id'   => 790,
				'type' => 'simple',
				'name' => 'Noticed pass',
			]
		);
		$add_notice = function ( $options, $slug ) {
			return array_map( fn( $option ) => $option + [ 'notice' => $slug ], $options );
		};
		add_filter( 'newspack_access_rule_options', $add_notice, 10, 2 );
		foreach ( [ [ 'include' => [ 790 ] ], [ 'search' => 'Noticed' ] ] as $params ) {
			$this->assertSame( [ 'one_time_purchase' ], array_column( $this->get_options( 'one_time_purchase', $params )->get_data()['options'], 'notice' ) );
		}
		remove_filter( 'newspack_access_rule_options', $add_notice );
	}
}
