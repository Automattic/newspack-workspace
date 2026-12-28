<?php
/**
 * Tests for the facts the gates list needs to warn about gate priority.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Audience_Content_Gates;
use Newspack\Content_Gate;
use Newspack\Content_Gate_API;
use Newspack\Content_Restriction_Control;

/**
 * The gates list warns when a gate's rank lets it decide against a gate below it on
 * content the two share. It judges that from each gate's rules, so the server sends
 * along what the rules don't store: which terms sit under the terms a rule names, and
 * which product a variation belongs to.
 *
 * @group content-gate
 */
class Test_Gate_Priority_Hints extends \WP_UnitTestCase {

	/**
	 * Enable the content gating feature flag.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Start from an empty term memo, since term IDs repeat across tests.
	 */
	public function set_up() {
		parent::set_up();
		Content_Restriction_Control::flush_term_descendants_memo();
	}

	/**
	 * A gate as the REST API returns it, holding only what the hints are read from.
	 *
	 * @param array $content_rules The gate's content rules.
	 * @param array $access_rules  The gate's paid access rules, as one group.
	 * @return array
	 */
	private function gate( $content_rules, $access_rules = [] ) {
		return [
			'id'            => 1,
			'content_rules' => $content_rules,
			'custom_access' => [
				'active'       => true,
				'access_rules' => [ $access_rules ],
			],
		];
	}

	/**
	 * A category rule on a parent matches posts filed under its children and their
	 * children, so the gate lists all of them under the term the rule names. Terms
	 * with nothing under them, tags and non-taxonomy rules are left out.
	 */
	public function test_gate_lists_the_terms_under_each_term_its_content_rules_name() {
		$news_id      = $this->factory->category->create();
		$elections_id = $this->factory->category->create( [ 'parent' => $news_id ] );
		$results_id   = $this->factory->category->create( [ 'parent' => $elections_id ] );
		$sports_id    = $this->factory->category->create();
		$tag_id       = $this->factory->tag->create();

		$gate = Content_Gate_API::add_priority_hints(
			$this->gate(
				[
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
					[
						'slug'  => 'category',
						// Stored as strings, the way the editor saves term IDs.
						'value' => [ (string) $news_id, (string) $sports_id ],
					],
					[
						'slug'  => 'post_tag',
						'value' => [ (string) $tag_id ],
					],
				]
			)
		);

		$term_descendants = (array) $gate['priority_hints']['term_descendants'];
		$this->assertSame( [ 'category' ], array_keys( $term_descendants ) );
		$this->assertSame( [ $news_id ], array_keys( $term_descendants['category'] ) );
		$this->assertEqualSets( [ $elections_id, $results_id ], $term_descendants['category'][ $news_id ] );
	}

	/**
	 * A subscription to a variation passes a rule naming its parent product, so the
	 * gate names the parent of each variation in its subscription and one-time
	 * purchase rules.
	 */
	public function test_gate_names_the_parent_of_each_product_variation_in_its_access_rules() {
		$product_id       = $this->factory->post->create( [ 'post_type' => 'product' ] );
		$variation_id     = $this->factory->post->create(
			[
				'post_type'   => 'product_variation',
				'post_parent' => $product_id,
			]
		);
		$book_id          = $this->factory->post->create( [ 'post_type' => 'product' ] );
		$book_edition_id  = $this->factory->post->create(
			[
				'post_type'   => 'product_variation',
				'post_parent' => $book_id,
			]
		);
		$child_page_id    = $this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_parent' => $product_id,
			]
		);
		$orphan_id        = $this->factory->post->create( [ 'post_type' => 'product_variation' ] );

		$gate = Content_Gate_API::add_priority_hints(
			$this->gate(
				[],
				[
					[
						'slug'  => 'subscription',
						'value' => [ (string) $product_id, (string) $variation_id, (string) $child_page_id, (string) $orphan_id ],
					],
					[
						'slug'  => 'one_time_purchase',
						'value' => [
							'product_ids'    => [ $book_edition_id ],
							'duration_value' => 0,
							'duration_unit'  => 'forever',
						],
					],
				]
			)
		);

		$this->assertSame(
			[
				$variation_id    => $product_id,
				$book_edition_id => $book_id,
			],
			(array) $gate['priority_hints']['product_parents']
		);
	}

	/**
	 * The wizard's gates carry the hints, and saving a gate neither stores them nor
	 * lets them stand in the way.
	 */
	public function test_wizard_gates_carry_hints_that_are_never_stored() {
		$news_id      = $this->factory->category->create();
		$elections_id = $this->factory->category->create( [ 'parent' => $news_id ] );
		$gate_id      = Content_Gate::create_gate( [ 'title' => 'News' ] );
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'content_rules' => [
					[
						'slug'  => 'category',
						'value' => [ (string) $news_id ],
					],
				],
			]
		);

		$gates = ( new Audience_Content_Gates() )->get_config()->get_data()['gates'];

		$this->assertSame( [ $elections_id ], ( (array) $gates[0]['priority_hints']['term_descendants'] )['category'][ $news_id ] );
		$this->assertArrayNotHasKey( 'priority_hints', Content_Gate_API::sanitize_gate( $gates[0] ) );
		$this->assertArrayNotHasKey( 'priority_hints', Content_Gate::get_gate( $gate_id ), 'Front-end gate reads stay free of the lookups.' );
	}
}
