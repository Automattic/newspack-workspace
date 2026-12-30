<?php
/**
 * Tests for the Content Gates class.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Reader_Activation;
use Newspack\Access_Rules;
use Newspack\Content_Rules;
use Newspack\Content_Gate;
use Newspack\Content_Gate_API;
use Newspack\Content_Restriction_Control;
use Newspack\Content_Gate\IP_Access_Rule;
use Newspack\Institution;

/**
 * Tests for the Content Gates class.
 *
 * @group content-gate
 */
class Test_Content_Gates extends \WP_UnitTestCase {

	use \Newspack\Tests\Content_Gate\Traits\Trait_Restriction_Cache_Test;

	/**
	 * Post ID
	 *
	 * @var int[]
	 */
	protected $post_ids = [];

	/**
	 * Gates array.
	 *
	 * @var int[]
	 */
	protected $gate_ids = [];

	/**
	 * Original $_SERVER['REMOTE_ADDR'] saved in set_up and restored in tear_down
	 * so the institutional-access scenarios can mutate it without leaking into
	 * other test classes.
	 *
	 * @var string|null
	 */
	private $original_remote_addr;

	/**
	 * Define the Content Gates feature flag for this test class only and force
	 * the REST server to re-init so audience-content-gates routes register with
	 * the flag on. Defining in bootstrap would flip the flag for every test in
	 * the suite — including any future test that asserts feature-off behavior.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		$GLOBALS['wp_rest_server'] = null;
		do_action( 'rest_api_init', rest_get_server() );
	}

	/**
	 * Test set up.
	 */
	public function set_up() {
		parent::set_up();
		// Post IDs are reused across test cases (each case is rolled back), so a
		// gate lookup cached for the same ID by an earlier case would otherwise be
		// served here — reporting "no gates" for a post that has one.
		$this->reset_restriction_cache();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
		$this->original_remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null;
		$this->gate_ids[] = Content_Gate::create_gate( [ 'title' => 'Draft Gate' ] );
		Content_Gate::update_gate_settings(
			$this->gate_ids[0],
			[
				'title'         => 'Draft Gate',
				'status'        => 'draft',
				'priority'      => 0,
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'registration'  => [
					'active'               => true,
					'metering'             => [
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					],
					'require_verification' => false,
					'gate_id'              => 0,
				],
			]
		);
		$this->gate_ids[] = Content_Gate::create_gate( [ 'title' => 'Trash Gate' ] );
		Content_Gate::update_gate_settings(
			$this->gate_ids[1],
			[
				'title'         => 'Trash Gate',
				'status'        => 'trash',
				'priority'      => 1,
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'registration'  => [
					'active'               => true,
					'metering'             => [
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					],
					'require_verification' => false,
					'gate_id'              => 0,
				],
			]
		);
		$this->gate_ids[] = Content_Gate::create_gate( [ 'title' => 'Published Gate' ] );
		Content_Gate::update_gate_settings(
			$this->gate_ids[2],
			[
				'title'         => 'Published Gate',
				'status'        => 'publish',
				'priority'      => 2,
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'registration'  => [
					'active'               => true,
					'metering'             => [
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					],
					'require_verification' => false,
					'gate_id'              => 0,
				],
			]
		);
		$this->gate_ids[] = Content_Gate::create_gate( [ 'title' => 'Published Gate w/ missing config' ] );
		Content_Gate::update_gate_settings(
			$this->gate_ids[3],
			[
				'title'         => 'Published Gate',
				'status'        => 'publish',
				'priority'      => 3,
				'content_rules' => [],
				'registration'  => [
					'active'               => false,
					'metering'             => [
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					],
					'require_verification' => false,
					'gate_id'              => 0,
				],
				'custom_access' => [
					'active'       => false,
					'metering'     => [
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					],
					'gate_id'      => 0,
					'access_rules' => [],
				],
			]
		);
		$this->post_ids[] = $this->factory->post->create();
	}

	/**
	 * Teardown after tests.
	 */
	public function tear_down() {
		// Both buckets: get_gates() defaults to content gates only, so premium newsletter gates
		// would otherwise survive into later tests and skew title/priority derivation there.
		$gates = array_merge( Content_Gate::get_gates(), Content_Gate::get_gates( Content_Gate::GATE_CPT, null, true ) );
		foreach ( $gates as $gate ) {
			wp_delete_post( $gate['id'], true );
		}
		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->reset_restriction_cache();
		// Statics persist across tests (they are not rolled back with the DB), so
		// reset them here — including after an assertion failure leaves them dirty.
		$this->reset_gate_render_state();
		// phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		if ( null === $this->original_remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->original_remote_addr;
		}
		unset( $_COOKIE[ IP_Access_Rule::COOKIE_NAME ] );
		// phpcs:enable
		delete_transient( Institution::TRANSIENT_KEY );
		parent::tear_down();
	}

	/**
	 * Test get_gates().
	 */
	public function test_get_gates() {
		$gates = Content_Gate::get_gates();
		$this->assertCount( 4, $gates, 'Default params get gates with all statuses' );
		$this->assertEquals( $this->gate_ids[0], $gates[0]['id'] );
		$this->assertEquals( $this->gate_ids[1], $gates[1]['id'] );
		$this->assertEquals( $this->gate_ids[2], $gates[2]['id'] );
		$this->assertEquals( $this->gate_ids[3], $gates[3]['id'] );

		$gates = Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish' );
		$this->assertCount( 2, $gates, 'If passing a post status, only get gates with that status' );
		$this->assertEquals( $this->gate_ids[2], $gates[0]['id'] );
		$this->assertEquals( $this->gate_ids[3], $gates[1]['id'] );
	}

	/**
	 * Test get_post_gates() (for front-end display).
	 */
	public function test_get_post_gates() {
		$gates = Content_Restriction_Control::get_post_gates( $this->post_ids[0] );
		$this->assertCount( 1, $gates, 'One gate for the post' );
		$this->assertEquals( $this->gate_ids[2], $gates[0]['id'], 'Gate with publish status and matching rules configuration is included' );
		$this->assertNotContains( $this->gate_ids[3], $gates, 'Gate with publish status but no rules configuration is not included' );
	}

	/**
	 * Test content rules.
	 */
	public function test_content_rules() {
		// Create test categories.
		$cat1 = $this->factory->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Test Category 1',
			]
		);
		$cat2 = $this->factory->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Test Category 2',
			]
		);

		// Create test posts.
		$post1 = $this->factory->post->create( [ 'post_category' => [ $cat1 ] ] );
		$post2 = $this->factory->post->create( [ 'post_category' => [ $cat2 ] ] );
		$post3 = $this->factory->post->create( [ 'post_category' => [] ] );
		$this->post_ids[] = $post1;
		$this->post_ids[] = $post2;
		$this->post_ids[] = $post3;

		// Update content rules to match posts in category 1.
		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'category',
					'value' => [ $cat1 ],
				],
			]
		);
		$this->reset_restriction_cache();

		$gates = Content_Restriction_Control::get_post_gates( $post1 );
		$this->assertCount( 1, $gates, 'One gate for the post in category 1' );
		$this->assertEquals( $this->gate_ids[2], $gates[0]['id'], 'Gate with publish status and matching rules configuration is included' );
		$this->assertNotContains( $this->gate_ids[3], $gates, 'Gate with publish status but no rules configuration is not included' );

		$gates = Content_Restriction_Control::get_post_gates( $post2 );
		$this->assertCount( 0, $gates, 'No gates for the post in category 2' );

		$gates = Content_Restriction_Control::get_post_gates( $post3 );
		$this->assertCount( 0, $gates, 'No gate for the post with no categories' );

		// Update content rules to add an empty post_type value.
		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'post_types',
					'value' => [],
				],
				[
					'slug'  => 'category',
					'value' => [ $cat1 ],
				],
			]
		);
		$this->reset_restriction_cache();
		$gates = Content_Restriction_Control::get_post_gates( $post1 );
		$this->assertCount( 1, $gates, 'One gate for the post in category 1' );
		$this->assertEquals( $this->gate_ids[2], $gates[0]['id'], 'Rule with an empty array-like value is ignored; category rule still matches' );

		// Make the content rule an exclusion rule.
		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'      => 'category',
					'value'     => [ $cat1 ],
					'exclusion' => true,
				],
			]
		);
		$this->reset_restriction_cache();

		$gates = Content_Restriction_Control::get_post_gates( $post1 );
		$this->assertCount( 0, $gates, 'No gates for the post in category 1' );

		$gates = Content_Restriction_Control::get_post_gates( $post2 );
		$this->assertCount( 1, $gates, 'One gate for the post in category 2' );
		$this->assertEquals( $this->gate_ids[2], $gates[0]['id'], 'Gate with publish status and matching rules configuration is included' );

		$gates = Content_Restriction_Control::get_post_gates( $post3 );
		$this->assertCount( 1, $gates, 'One gate for the post with no categories' );
		$this->assertEquals( $this->gate_ids[2], $gates[0]['id'], 'Gate with publish status and matching rules configuration is included' );
	}

	/**
	 * Test that a content rule targeting a parent term in a hierarchical
	 * taxonomy cascades to descendant terms, matching WooCommerce Memberships.
	 */
	public function test_content_rules_hierarchical_child_terms() {
		// Build a category tree: parent > child > grandchild.
		$parent_cat = $this->factory->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Parent Category',
			]
		);
		$child_cat = $this->factory->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Child Category',
				'parent'   => $parent_cat,
			]
		);
		$grandchild_cat = $this->factory->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Grandchild Category',
				'parent'   => $child_cat,
			]
		);
		// An unrelated category outside the parent's subtree.
		$other_cat = $this->factory->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Other Category',
			]
		);

		// Posts assigned only to a descendant term, never directly to the parent.
		$parent_post     = $this->factory->post->create( [ 'post_category' => [ $parent_cat ] ] );
		$child_post      = $this->factory->post->create( [ 'post_category' => [ $child_cat ] ] );
		$grandchild_post = $this->factory->post->create( [ 'post_category' => [ $grandchild_cat ] ] );
		$other_post      = $this->factory->post->create( [ 'post_category' => [ $other_cat ] ] );
		$this->post_ids  = array_merge( $this->post_ids, [ $parent_post, $child_post, $grandchild_post, $other_post ] );

		// Inclusion rule targeting only the parent term.
		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'category',
					'value' => [ $parent_cat ],
				],
			]
		);
		$this->reset_restriction_cache();

		$gates = Content_Restriction_Control::get_post_gates( $child_post );
		$this->assertCount( 1, $gates, 'Post in a child of the targeted parent category is gated' );

		$gates = Content_Restriction_Control::get_post_gates( $grandchild_post );
		$this->assertCount( 1, $gates, 'Post in a grandchild of the targeted parent category is gated' );

		$gates = Content_Restriction_Control::get_post_gates( $other_post );
		$this->assertCount( 0, $gates, 'Post outside the targeted subtree is not gated' );

		// Exclusion rule targeting the parent term: descendants are excluded too.
		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'      => 'category',
					'value'     => [ $parent_cat ],
					'exclusion' => true,
				],
			]
		);
		$this->reset_restriction_cache();

		$gates = Content_Restriction_Control::get_post_gates( $child_post );
		$this->assertCount( 0, $gates, 'Post in a child of an excluded parent category is not gated' );

		$gates = Content_Restriction_Control::get_post_gates( $grandchild_post );
		$this->assertCount( 0, $gates, 'Post in a grandchild of an excluded parent category is not gated' );

		$gates = Content_Restriction_Control::get_post_gates( $other_post );
		$this->assertCount( 1, $gates, 'Post outside the excluded subtree is still gated' );

		// The cascade is one-directional: a rule targeting a child term does NOT
		// pull in posts that only carry the parent term.
		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'category',
					'value' => [ $child_cat ],
				],
			]
		);
		$this->reset_restriction_cache();

		$gates = Content_Restriction_Control::get_post_gates( $parent_post );
		$this->assertCount( 0, $gates, 'Post in the parent term is not gated by a rule targeting a child term' );

		$gates = Content_Restriction_Control::get_post_gates( $child_post );
		$this->assertCount( 1, $gates, 'Post in the targeted child term is gated' );

		// Stored rule values may be strings; the cascade must still match because the
		// helper normalizes term IDs to integers before intersecting.
		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'category',
					'value' => [ (string) $parent_cat ],
				],
			]
		);
		$this->reset_restriction_cache();

		$gates = Content_Restriction_Control::get_post_gates( $child_post );
		$this->assertCount( 1, $gates, 'Stringified parent term ID still cascades to gate a child-category post' );
	}

	/**
	 * Test that a content rule on a non-hierarchical taxonomy (tags) matches
	 * only the targeted term, with no descendant expansion.
	 */
	public function test_content_rules_non_hierarchical_terms() {
		$tag         = $this->factory->term->create( [ 'taxonomy' => 'post_tag' ] );
		$other_tag   = $this->factory->term->create( [ 'taxonomy' => 'post_tag' ] );
		$tagged_post = $this->factory->post->create();
		$other_post  = $this->factory->post->create();
		wp_set_post_terms( $tagged_post, [ $tag ], 'post_tag' );
		wp_set_post_terms( $other_post, [ $other_tag ], 'post_tag' );
		$this->post_ids = array_merge( $this->post_ids, [ $tagged_post, $other_post ] );

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'post_tag',
					'value' => [ $tag ],
				],
			]
		);

		$gates = Content_Restriction_Control::get_post_gates( $tagged_post );
		$this->assertCount( 1, $gates, 'Post with the targeted tag is gated' );

		$gates = Content_Restriction_Control::get_post_gates( $other_post );
		$this->assertCount( 0, $gates, 'Post with a different tag is not gated' );
	}

	/**
	 * Test that gate layouts are created when a gate is created.
	 */
	public function test_create_gate_creates_layouts() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Gate' ] );
		$this->gate_ids[] = $gate_id;

		$gate = Content_Gate::get_gate( $gate_id );
		$this->assertNotEmpty( $gate['registration']['gate_layout_id'], 'Registration layout ID should be set' );
		$this->assertNotEmpty( $gate['custom_access']['gate_layout_id'], 'Custom access layout ID should be set' );

		// Verify the layout posts exist.
		$registration_layout = get_post( $gate['registration']['gate_layout_id'] );
		$custom_access_layout = get_post( $gate['custom_access']['gate_layout_id'] );

		$this->assertNotNull( $registration_layout, 'Registration layout post should exist' );
		$this->assertNotNull( $custom_access_layout, 'Custom access layout post should exist' );
		$this->assertEquals( Content_Gate::GATE_LAYOUT_CPT, $registration_layout->post_type, 'Registration layout should be correct post type' );
		$this->assertEquals( Content_Gate::GATE_LAYOUT_CPT, $custom_access_layout->post_type, 'Custom access layout should be correct post type' );
		$this->assertEquals( 'publish', $registration_layout->post_status, 'Registration layout should be published' );
		$this->assertEquals( 'publish', $custom_access_layout->post_status, 'Custom access layout should be published' );
	}

	/**
	 * Test that layouts are deleted when a gate is permanently deleted.
	 */
	public function test_delete_gate_deletes_layouts() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Gate for Deletion' ] );
		$gate = Content_Gate::get_gate( $gate_id );

		$registration_layout_id = $gate['registration']['gate_layout_id'];
		$custom_access_layout_id = $gate['custom_access']['gate_layout_id'];

		// Verify layouts exist before deletion.
		$this->assertNotNull( get_post( $registration_layout_id ), 'Registration layout should exist before deletion' );
		$this->assertNotNull( get_post( $custom_access_layout_id ), 'Custom access layout should exist before deletion' );

		// Permanently delete the gate.
		wp_delete_post( $gate_id, true );

		// Verify layouts are deleted.
		$this->assertNull( get_post( $registration_layout_id ), 'Registration layout should be deleted' );
		$this->assertNull( get_post( $custom_access_layout_id ), 'Custom access layout should be deleted' );
	}

	/**
	 * Test that only layouts associated with the deleted gate are removed.
	 */
	public function test_delete_gate_only_deletes_own_layouts() {
		$gate1_id = Content_Gate::create_gate( [ 'title' => 'Gate 1' ] );
		$gate2_id = Content_Gate::create_gate( [ 'title' => 'Gate 2' ] );
		$this->gate_ids[] = $gate2_id;

		$gate1 = Content_Gate::get_gate( $gate1_id );
		$gate2 = Content_Gate::get_gate( $gate2_id );

		$gate1_registration_layout_id = $gate1['registration']['gate_layout_id'];
		$gate2_registration_layout_id = $gate2['registration']['gate_layout_id'];
		$gate2_custom_access_layout_id = $gate2['custom_access']['gate_layout_id'];

		// Delete gate 1.
		wp_delete_post( $gate1_id, true );

		// Gate 1's layout should be deleted.
		$this->assertNull( get_post( $gate1_registration_layout_id ), 'Gate 1 registration layout should be deleted' );

		// Gate 2's layouts should still exist.
		$this->assertNotNull( get_post( $gate2_registration_layout_id ), 'Gate 2 registration layout should still exist' );
		$this->assertNotNull( get_post( $gate2_custom_access_layout_id ), 'Gate 2 custom access layout should still exist' );
	}

	/**
	 * Test that deleting a gate handles missing layouts gracefully.
	 */
	public function test_delete_gate_handles_missing_layouts() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Gate' ] );
		$gate = Content_Gate::get_gate( $gate_id );

		$registration_layout_id = $gate['registration']['gate_layout_id'];

		// Manually delete one layout first.
		wp_delete_post( $registration_layout_id, true );
		$this->assertNull( get_post( $registration_layout_id ), 'Registration layout should be deleted' );

		// Deleting the gate should not cause errors even with missing layout.
		wp_delete_post( $gate_id, true );

		// Verify the gate is deleted.
		$this->assertNull( get_post( $gate_id ), 'Gate should be deleted' );
	}

	/**
	 * Test that deleting a gate handles gates without layouts (e.g., legacy gates).
	 */
	public function test_delete_gate_handles_gates_without_layouts() {
		// Create a gate and manually remove layout IDs to simulate a legacy gate.
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Legacy Gate' ] );
		$gate = Content_Gate::get_gate( $gate_id );

		// Delete the auto-created layouts and clear the settings.
		wp_delete_post( $gate['registration']['gate_layout_id'], true );
		wp_delete_post( $gate['custom_access']['gate_layout_id'], true );

		Content_Gate::update_registration_settings( $gate_id, [ 'gate_layout_id' => 0 ] );
		Content_Gate::update_custom_access_settings( $gate_id, [ 'gate_layout_id' => 0 ] );

		// Deleting the gate should not cause errors.
		wp_delete_post( $gate_id, true );

		// Verify the gate is deleted.
		$this->assertNull( get_post( $gate_id ), 'Gate should be deleted' );
	}

	/**
	 * Test that get_inline_gate_content_for_post returns default content when layout post doesn't exist.
	 */
	public function test_inline_gate_content_with_missing_layout() {
		$non_existent_id = 999999;

		$content = Content_Gate::get_inline_gate_content_for_post( $non_existent_id );

		// Should contain the clearfix div.
		$this->assertStringContainsString( 'clear:both', $content, 'Clearfix div should be present' );

		// Should contain the default gate content.
		$this->assertStringContainsString( 'This post is only available to members', $content, 'Default content should be present' );

		// Should be wrapped in gate container.
		$this->assertStringContainsString( 'newspack-content-gate__inline-gate', $content, 'Gate container should be present' );
	}

	/**
	 * Test that get_inline_gate_content_for_post returns actual content when layout post exists.
	 */
	public function test_inline_gate_content_with_existing_layout() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Gate' ] );
		$this->gate_ids[] = $gate_id;

		$gate = Content_Gate::get_gate( $gate_id );
		$layout_id = $gate['registration']['gate_layout_id'];

		// Update the layout with custom content.
		$custom_content = '<!-- wp:paragraph --><p>Custom gate message for testing.</p><!-- /wp:paragraph -->';
		wp_update_post(
			[
				'ID'           => $layout_id,
				'post_content' => $custom_content,
			]
		);

		// Set style to inline.
		update_post_meta( $layout_id, 'style', 'inline' );

		$content = Content_Gate::get_inline_gate_content_for_post( $layout_id );

		// Should contain the clearfix div.
		$this->assertStringContainsString( 'clear:both', $content, 'Clearfix div should be present' );

		// Should contain the custom content.
		$this->assertStringContainsString( 'Custom gate message for testing', $content, 'Custom content should be present' );

		// Should NOT contain the default content.
		$this->assertStringNotContainsString( 'This post is only available to members', $content, 'Default content should not be present' );

		// Should be wrapped in gate container.
		$this->assertStringContainsString( 'newspack-content-gate__inline-gate', $content, 'Gate container should be present' );
	}

	/**
	 * Test that get_inline_gate_content_for_post returns empty string for overlay style.
	 */
	public function test_inline_gate_content_returns_empty_for_overlay_style() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Gate' ] );
		$this->gate_ids[] = $gate_id;

		$gate = Content_Gate::get_gate( $gate_id );
		$layout_id = $gate['registration']['gate_layout_id'];

		// Set style to overlay.
		update_post_meta( $layout_id, 'style', 'overlay' );

		$content = Content_Gate::get_inline_gate_content_for_post( $layout_id );

		$this->assertEmpty( $content, 'Should return empty string for overlay style' );
	}

	/**
	 * Test that get_restricted_post_excerpt_for_gate uses defaults when layout doesn't exist.
	 */
	public function test_restricted_excerpt_with_missing_layout() {
		$post_id = $this->factory->post->create(
			[
				'post_content' => '<p>First paragraph.</p><p>Second paragraph.</p><p>Third paragraph.</p><p>Fourth paragraph.</p>',
			]
		);
		$this->post_ids[] = $post_id;

		$post = get_post( $post_id );
		$non_existent_id = 999999;

		$excerpt = Content_Gate::get_restricted_post_excerpt_for_gate( $post, $non_existent_id );

		// Default visible_paragraphs is 2, so should have first two paragraphs.
		$this->assertStringContainsString( 'First paragraph', $excerpt, 'First paragraph should be present' );
		$this->assertStringContainsString( 'Second paragraph', $excerpt, 'Second paragraph should be present' );
		$this->assertStringNotContainsString( 'Third paragraph', $excerpt, 'Third paragraph should not be present' );
	}

	/**
	 * The stylesheet fades the element right before a gate that carries the fade
	 * class, so the class follows the layout's fade setting and needs a teaser.
	 */
	public function test_inline_gate_carries_the_fade_class_only_when_it_has_a_teaser_to_fade() {
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Fade Gate' ] );
		$this->gate_ids[] = $gate_id;
		$layout_id        = Content_Gate::get_gate( $gate_id )['registration']['gate_layout_id'];
		$fade_class       = 'newspack-content-gate--with-fade';
		update_post_meta( $layout_id, 'style', 'inline' );
		update_post_meta( $layout_id, 'visible_paragraphs', 2 );

		update_post_meta( $layout_id, 'inline_fade', true );
		$this->assertStringContainsString( $fade_class, Content_Gate::get_inline_gate_content_for_post( $layout_id ) );
		$this->assertStringNotContainsString( $fade_class, Content_Gate::get_inline_gate_content_for_post( $layout_id, false ), 'The caller turned the fade off.' );

		update_post_meta( $layout_id, 'visible_paragraphs', 0 );
		$this->assertStringNotContainsString( $fade_class, Content_Gate::get_inline_gate_content_for_post( $layout_id ), 'No teaser is shown.' );

		update_post_meta( $layout_id, 'visible_paragraphs', 2 );
		update_post_meta( $layout_id, 'inline_fade', false );
		$this->assertStringNotContainsString( $fade_class, Content_Gate::get_inline_gate_content_for_post( $layout_id ), 'The layout has the fade turned off.' );
	}

	/**
	 * Test that get_restricted_post_excerpt_for_gate respects layout settings.
	 */
	public function test_restricted_excerpt_with_existing_layout() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Gate' ] );
		$this->gate_ids[] = $gate_id;

		$gate = Content_Gate::get_gate( $gate_id );
		$layout_id = $gate['registration']['gate_layout_id'];

		// Set visible paragraphs to 3.
		update_post_meta( $layout_id, 'visible_paragraphs', 3 );
		update_post_meta( $layout_id, 'style', 'inline' );
		update_post_meta( $layout_id, 'use_more_tag', false );

		$post_id = $this->factory->post->create(
			[
				'post_content' => '<p>First paragraph.</p><p>Second paragraph.</p><p>Third paragraph.</p><p>Fourth paragraph.</p>',
			]
		);
		$this->post_ids[] = $post_id;

		$post = get_post( $post_id );
		$excerpt = Content_Gate::get_restricted_post_excerpt_for_gate( $post, $layout_id );

		// Should have first three paragraphs.
		$this->assertStringContainsString( 'First paragraph', $excerpt, 'First paragraph should be present' );
		$this->assertStringContainsString( 'Second paragraph', $excerpt, 'Second paragraph should be present' );
		$this->assertStringContainsString( 'Third paragraph', $excerpt, 'Third paragraph should be present' );
		$this->assertStringNotContainsString( 'Fourth paragraph', $excerpt, 'Fourth paragraph should not be present' );
	}

	/**
	 * Test access rules normalization from flat to grouped format.
	 */
	public function test_normalize_access_rules() {
		// Empty rules should return empty array.
		$result = Access_Rules::normalize_rules( [] );
		$this->assertEmpty( $result, 'Empty rules should return empty array' );

		// Flat rules should each become their own group (OR logic).
		$flat_rules = [
			[
				'slug'  => 'subscription',
				'value' => [ 1, 2 ],
			],
			[
				'slug'  => 'email_domain',
				'value' => 'example.com',
			],
		];
		$result = Access_Rules::normalize_rules( $flat_rules );
		$this->assertCount( 2, $result, 'Each flat rule should become its own group' );
		$this->assertEquals( [ $flat_rules[0] ], $result[0], 'First group should contain first rule' );
		$this->assertEquals( [ $flat_rules[1] ], $result[1], 'Second group should contain second rule' );

		// Already grouped rules should remain unchanged.
		$grouped_rules = [
			[
				[
					'slug'  => 'subscription',
					'value' => [ 1 ],
				],
			],
			[
				[
					'slug'  => 'email_domain',
					'value' => 'example.com',
				],
			],
		];
		$result = Access_Rules::normalize_rules( $grouped_rules );
		$this->assertCount( 2, $result, 'Grouped rules should have 2 groups' );
		$this->assertEquals( $grouped_rules, $result, 'Grouped rules should remain unchanged' );
	}

	/**
	 * Test access rules evaluation with grouped OR logic.
	 */
	public function test_evaluate_access_rules_grouped() {
		// Empty rules should grant access.
		$result = Access_Rules::evaluate_rules( [] );
		$this->assertTrue( $result, 'Empty rules should grant access' );

		// Single empty group should grant access.
		$result = Access_Rules::evaluate_rules( [ [] ] );
		$this->assertTrue( $result, 'Single empty group should grant access' );
	}

	/**
	 * Test access rules evaluation with real pass/fail combinations.
	 */
	public function test_evaluate_access_rules_pass_fail_combinations() {
		// Create a test user with a specific email domain.
		$user_id = $this->factory->user->create(
			[
				'user_email' => 'test@allowed-domain.com',
			]
		);
		wp_set_current_user( $user_id );

		// Test 1: Flat legacy rules with passing rule.
		$flat_rules_pass = [
			[
				'slug'  => 'email_domain',
				'value' => 'allowed-domain.com',
			],
		];
		$result = Access_Rules::evaluate_rules( $flat_rules_pass );
		$this->assertFalse( $result, 'Flat rules with passing email_domain should deny access for unverified reader' );

		// Test 2: Flat legacy rules with passing rule for verified reader.
		Reader_Activation::set_reader_verified( $user_id );
		$result = Access_Rules::evaluate_rules( $flat_rules_pass );
		$this->assertTrue( $result, 'Flat rules with passing email_domain should grant access for verified reader' );

		// Test 3: Flat legacy rules with failing rule.
		$flat_rules_fail = [
			[
				'slug'  => 'email_domain',
				'value' => 'other-domain.com',
			],
		];
		$result = Access_Rules::evaluate_rules( $flat_rules_fail );
		$this->assertFalse( $result, 'Flat rules with non-matching email_domain should deny access' );

		// Test 4: Flat rules with mixed pass/fail (OR logic - should pass).
		$flat_rules_mixed = [
			[
				'slug'  => 'email_domain',
				'value' => 'allowed-domain.com', // Passes.
			],
			[
				'slug'  => 'email_domain',
				'value' => 'other-domain.com', // Fails.
			],
		];
		$result = Access_Rules::evaluate_rules( $flat_rules_mixed );
		$this->assertTrue( $result, 'Flat rules with mixed results should grant access (OR logic)' );

		// Test 5: Multiple groups - first group fails, second passes (OR logic - should pass).
		$grouped_rules_or_pass = [
			// Group 1: Fails (non-matching domain).
			[
				[
					'slug'  => 'email_domain',
					'value' => 'other-domain.com',
				],
			],
			// Group 2: Passes (matching domain).
			[
				[
					'slug'  => 'email_domain',
					'value' => 'allowed-domain.com',
				],
			],
		];
		$result = Access_Rules::evaluate_rules( $grouped_rules_or_pass );
		$this->assertTrue( $result, 'Multiple groups with at least one passing should grant access (OR logic)' );

		// Test 6: Multiple groups - all groups fail (OR logic - should fail).
		$grouped_rules_all_fail = [
			[
				[
					'slug'  => 'email_domain',
					'value' => 'domain-a.com',
				],
			],
			[
				[
					'slug'  => 'email_domain',
					'value' => 'domain-b.com',
				],
			],
		];
		$result = Access_Rules::evaluate_rules( $grouped_rules_all_fail );
		$this->assertFalse( $result, 'Multiple groups with all failing should deny access' );

		// Test 7: Group with AND logic - both rules must pass.
		$grouped_and_logic = [
			[
				[
					'slug'  => 'email_domain',
					'value' => 'allowed-domain.com', // Passes.
				],
				[
					'slug'  => 'email_domain',
					'value' => 'other-domain.com', // Fails.
				],
			],
		];
		$result = Access_Rules::evaluate_rules( $grouped_and_logic );
		$this->assertFalse( $result, 'Single group with mixed AND rules should deny access' );

		// Clean up.
		wp_delete_user( $user_id );
	}

	/**
	 * Test access rules evaluation with invalid or missing slug entries.
	 */
	public function test_evaluate_access_rules_invalid_entries() {
		// Create a test user.
		$user_id = $this->factory->user->create(
			[
				'user_email' => 'test@example.com',
			]
		);
		wp_set_current_user( $user_id );

		// Test 1: Rule with missing slug should be skipped (not block access).
		$rules_missing_slug = [
			[
				[
					'value' => 'some-value', // Missing 'slug' key.
				],
			],
		];
		$result = Access_Rules::evaluate_rules( $rules_missing_slug );
		$this->assertTrue( $result, 'Rules with missing slug should be skipped and grant access' );

		// Test 2: Rule with non-existent slug should not block access.
		$rules_nonexistent_slug = [
			[
				[
					'slug'  => 'nonexistent_rule',
					'value' => 'some-value',
				],
			],
		];
		$result = Access_Rules::evaluate_rules( $rules_nonexistent_slug );
		$this->assertTrue( $result, 'Rules with non-existent slug should not block access' );

		// Test 3: Mixed valid failing rule and invalid rule in same group.
		$rules_mixed_valid_invalid = [
			[
				[
					'slug'  => 'email_domain',
					'value' => 'other-domain.com', // Valid rule, fails.
				],
				[
					'slug'  => 'nonexistent_rule', // Invalid, passes.
					'value' => 'some-value',
				],
			],
		];
		$result = Access_Rules::evaluate_rules( $rules_mixed_valid_invalid );
		$this->assertFalse( $result, 'Group with valid failing rule should deny access even with invalid rules' );

		// Test 4: Group with only invalid rules should pass.
		$rules_all_invalid = [
			[
				[
					'slug'  => 'nonexistent_rule_1',
					'value' => 'value1',
				],
				[
					'value' => 'no-slug', // Missing slug.
				],
			],
		];
		$result = Access_Rules::evaluate_rules( $rules_all_invalid );
		$this->assertTrue( $result, 'Group with only invalid/skipped rules should grant access' );

		// Clean up.
		wp_delete_user( $user_id );
	}

	/**
	 * Test access rules evaluation requires logged-in user.
	 */
	public function test_evaluate_access_rules_requires_login() {
		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		// Any valid rule should fail when user is not logged in.
		$rules = [
			[
				[
					'slug'  => 'email_domain',
					'value' => 'example.com',
				],
			],
		];
		$result = Access_Rules::evaluate_rules( $rules );
		$this->assertFalse( $result, 'Rules should deny access when user is not logged in' );
	}

	/**
	 * Test that a post marked as exempt bypasses the content gate restriction.
	 */
	public function test_exempt_post_is_not_restricted() {
		$post_id = $this->post_ids[0];

		// Without the exemption flag, the post should be restricted by the published gate.
		$is_restricted = apply_filters( 'newspack_is_post_restricted', false, $post_id );
		$this->assertTrue( $is_restricted, 'Post matched by a published gate should be restricted' );

		// Set the exemption meta key on the post.
		update_post_meta( $post_id, Content_Restriction_Control::IS_EXEMPT_META_KEY, true );

		// With the exemption flag set, the post should not be restricted even though it matches a gate.
		$is_restricted = apply_filters( 'newspack_is_post_restricted', false, $post_id );
		$this->assertFalse( $is_restricted, 'Post with exemption flag should not be restricted' );
	}

	/**
	 * Test that custom_access settings return grouped access_rules format.
	 */
	public function test_custom_access_returns_grouped_rules() {
		// Create a gate with flat access rules (legacy format).
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Grouped Rules Gate' ] );
		$this->gate_ids[] = $gate_id;

		// Save flat rules directly to post meta (simulating legacy data).
		$custom_access = [
			'active'       => true,
			'metering'     => [
				'enabled' => false,
				'count'   => 0,
				'period'  => 'month',
			],
			'access_rules' => [
				[
					'slug'  => 'email_domain',
					'value' => 'example.com',
				],
			],
		];
		\update_post_meta( $gate_id, 'custom_access', $custom_access );

		// Retrieve settings - should be normalized to grouped format.
		$settings = Content_Gate::get_custom_access_settings( $gate_id );
		$this->assertTrue( $settings['active'], 'Active should be true' );
		$this->assertIsArray( $settings['access_rules'], 'access_rules should be an array' );

		// Check that flat rules were normalized to grouped format.
		$this->assertCount( 1, $settings['access_rules'], 'Should have one group' );
		$this->assertIsArray( $settings['access_rules'][0], 'First element should be an array (group)' );
		$this->assertCount( 1, $settings['access_rules'][0], 'Group should have one rule' );
		$this->assertEquals( 'email_domain', $settings['access_rules'][0][0]['slug'], 'Rule slug should be preserved' );
	}

	/**
	 * Helper to set a private static property on Content_Gate via reflection.
	 *
	 * @param string $property Property name.
	 * @param mixed  $value    Value to set.
	 */
	private function set_content_gate_property( $property, $value ) {
		$reflection = new \ReflectionProperty( Content_Gate::class, $property );
		$reflection->setAccessible( true );
		$reflection->setValue( null, $value );
	}

	/**
	 * Helper to read a private static property on Content_Gate via reflection.
	 *
	 * @param string $property Property name.
	 *
	 * @return mixed
	 */
	private function get_content_gate_property( $property ) {
		$reflection = new \ReflectionProperty( Content_Gate::class, $property );
		$reflection->setAccessible( true );
		return $reflection->getValue();
	}

	/**
	 * Reset the render-time static flags on Content_Gate so a test driving
	 * restrict_post() starts from a clean slate, independent of test ordering
	 * (restrict_post() short-circuits on has_rendered()).
	 */
	private function reset_gate_render_state() {
		$this->set_content_gate_property( 'gate_rendered', false );
		$this->set_content_gate_property( 'is_gated', false );
		$this->set_content_gate_property( 'is_content_locked', false );
		$this->set_content_gate_property( 'restricted_content', [] );
		$this->set_content_gate_property( 'article_restriction', [] );
		$this->set_content_gate_property( 'pending_gates', [] );
	}

	/**
	 * Test comment filters gate a fully locked post (reader has no access).
	 */
	public function test_comments_closed_on_locked_post() {
		$post_id = $this->post_ids[0];

		$this->set_content_gate_property( 'is_content_locked', true );

		// Simulate queried object.
		$this->go_to( get_permalink( $post_id ) );

		$this->assertFalse( Content_Gate::filter_comments_open( true, $post_id ), 'Comments should be closed on a locked post' );
		$this->assertEmpty( Content_Gate::filter_comments_array( [ 'comment1', 'comment2' ], $post_id ), 'Comments array should be empty on a locked post' );
		$this->assertSame( 0, Content_Gate::filter_comments_number( 5, $post_id ), 'Comment count should be 0 on a locked post' );
	}

	/**
	 * Test comment filters pass through when the content is not locked.
	 *
	 * This covers metered (still-readable) and unrestricted posts alike: neither
	 * locks the content, so commenting is left to the site's Discussion Settings.
	 * Critically, the filters key off the access decision ($is_content_locked),
	 * not the render-time $is_gated flag, which is also raised while rendering an
	 * overlay gate for a metered post (NPPD-1829).
	 */
	public function test_comments_pass_through_when_not_locked() {
		$post_id = $this->post_ids[0];

		$this->set_content_gate_property( 'is_content_locked', false );
		// $is_gated may be raised by overlay/excerpt rendering on a readable post;
		// it must not gate comments on its own.
		$this->set_content_gate_property( 'is_gated', true );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertTrue( Content_Gate::filter_comments_open( true, $post_id ), 'Comments should remain open when the content is not locked' );
		$comments = [ 'comment1', 'comment2' ];
		$this->assertSame( $comments, Content_Gate::filter_comments_array( $comments, $post_id ), 'Existing comments should remain visible when the content is not locked' );
		$this->assertSame( 5, Content_Gate::filter_comments_number( 5, $post_id ), 'Comment count should be unchanged when the content is not locked' );
	}

	/**
	 * Test comment filters do not affect unrelated posts.
	 */
	public function test_comments_unaffected_on_other_posts() {
		$post_id = $this->post_ids[0];
		$other_post_id = $this->factory->post->create();
		$this->post_ids[] = $other_post_id;

		$this->set_content_gate_property( 'is_content_locked', true );

		// Simulate queried object as the locked post.
		$this->go_to( get_permalink( $post_id ) );

		// Filters should not affect the other post.
		$this->assertTrue( Content_Gate::filter_comments_open( true, $other_post_id ), 'Comments should remain open on the non-locked post' );
		$comments = [ 'comment1' ];
		$this->assertSame( $comments, Content_Gate::filter_comments_array( $comments, $other_post_id ), 'Comments array should be unchanged on the non-locked post' );
		$this->assertSame( 3, Content_Gate::filter_comments_number( 3, $other_post_id ), 'Comment count should be unchanged on the non-locked post' );
	}

	/**
	 * Metered (currently-accessible) content must leave commenting governed by
	 * the site's Discussion Settings, not force it closed.
	 *
	 * Regression test for NPPD-1829: a Paid Access gate left logged-out readers
	 * unable to comment on posts they could still read via metering, even on a
	 * site that allows unauthenticated commenting.
	 */
	public function test_metered_post_keeps_commenting_per_discussion_settings() {
		$post_id = $this->post_ids[0];

		$this->reset_gate_render_state();

		// Site allows logged-out commenting (name + email), per Discussion Settings.
		update_option( 'comment_registration', 0 );
		wp_update_post(
			[
				'ID'             => $post_id,
				'comment_status' => 'open',
			]
		);

		// Logged-out reader.
		wp_set_current_user( 0 );

		// The published gate restricts this post for the anonymous reader...
		$this->assertNotFalse( Content_Gate::is_post_restricted( $post_id ), 'Post should be restricted for the logged-out reader' );

		// ...but metering grants read access for this view. The Metering class
		// signals that by returning false from this filter.
		add_filter( 'newspack_content_gate_restrict_post', '__return_false' );

		// Render the post through the gate's restriction logic.
		$this->go_to( get_permalink( $post_id ) );
		$post = get_post( $post_id );
		Content_Gate::restrict_post( $post, $GLOBALS['wp_query'] );

		remove_filter( 'newspack_content_gate_restrict_post', '__return_false' );

		$this->assertSame( 'open', $post->comment_status, 'Metered post must not have its comment status force-closed' );
		// Assert the gate filter directly (not only via comments_open()) so the
		// pass/fail hinge is explicit and does not depend on the filter being
		// registered through init() at runtime.
		$this->assertTrue( Content_Gate::filter_comments_open( true, $post_id ), 'Gate filter must not close comments on a metered post' );
		$this->assertTrue( comments_open( $post_id ), 'Logged-out reader must be able to comment on a metered post when Discussion Settings allow it' );
	}

	/**
	 * The companion invariant to NPPD-1829: a fully gated post (reader has no
	 * access, no metering grace) must still lock commenting end-to-end.
	 */
	public function test_gated_post_locks_commenting() {
		$post_id = $this->post_ids[0];

		$this->reset_gate_render_state();

		update_option( 'comment_registration', 0 );
		wp_update_post(
			[
				'ID'             => $post_id,
				'comment_status' => 'open',
			]
		);

		// Logged-out reader with no access and no metering grace (default filter).
		wp_set_current_user( 0 );
		$this->assertNotFalse( Content_Gate::is_post_restricted( $post_id ), 'Post should be restricted for the logged-out reader' );

		// Render the post through the gate's restriction logic (gated branch).
		$this->go_to( get_permalink( $post_id ) );
		$post = get_post( $post_id );
		Content_Gate::restrict_post( $post, $GLOBALS['wp_query'] );

		$this->assertSame( 'closed', $post->comment_status, 'Gated post should have its comment status closed' );
		$this->assertFalse( comments_open( $post_id ), 'Gated post must not accept comments' );
		$this->assertFalse( Content_Gate::filter_comments_open( true, $post_id ), 'Comment filter should report closed on a gated post' );
		$this->assertSame( 0, Content_Gate::filter_comments_number( 5, $post_id ), 'Comment count should be 0 on a gated post' );
	}

	/**
	 * A page configured as excluded from gating (the site's Privacy Policy
	 * page here) is never gated, even when it matches a published gate's
	 * content rules.
	 */
	public function test_excluded_page_is_never_gated() {
		$excluded_post_id = $this->post_ids[0];
		wp_set_current_user( 0 );

		// Precondition: this post matches the published 'post_types' => ['post']
		// gate from set_up() and would ordinarily be restricted.
		$this->assertNotFalse(
			Content_Gate::is_post_restricted( $excluded_post_id ),
			'Precondition: the post must be restricted before the exclusion is configured.'
		);

		update_option( 'wp_page_for_privacy_policy', $excluded_post_id );

		$this->assertNull(
			Content_Gate::get_restriction_for_post( get_post( $excluded_post_id ) ),
			'The Privacy Policy page must never be gated, regardless of content rules.'
		);

		// Control: an ordinary post matching the same gate, not configured as
		// any excluded page, is still gated.
		$control_post_id  = $this->factory->post->create();
		$this->post_ids[] = $control_post_id;

		$this->assertIsArray(
			Content_Gate::get_restriction_for_post( get_post( $control_post_id ) ),
			'An ordinary post matching the gate must still be restricted.'
		);
	}

	/**
	 * Every exclusion source in is_excluded_from_gating() defaults to a
	 * non-positive value when unconfigured: get_option( 'wp_page_for_privacy_policy' )
	 * and Accessibility_Statement_Page::get_page_id() both return 0, and
	 * wc_get_page_id() returns -1. Confirms a post ID of 0 -- a
	 * degenerate value a caller with no real post in context could pass --
	 * cannot spuriously match those unconfigured defaults (the
	 * `array_filter( …, $id > 0 )` guard this pins), and that a WooCommerce
	 * page which IS configured is excluded exactly like the Privacy Policy
	 * page.
	 */
	public function test_non_positive_ids_do_not_spuriously_match_unconfigured_pages() {
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		wp_set_current_user( 0 );

		// is_excluded_from_gating() is private; reach it directly via
		// reflection so this can assert on its actual output rather than
		// inferring it from a real post's ID. A real ID is always positive,
		// and comparing a positive ID against an all-negative/zero excluded
		// array cannot fail whether or not the array_filter() is there, so a
		// post-based version of this test would pass either way.
		$method = new \ReflectionMethod( Content_Gate::class, 'is_excluded_from_gating' );
		$method->setAccessible( true );

		$this->assertFalse(
			$method->invoke( null, 0 ),
			'A post ID of 0 must not spuriously match unconfigured (non-positive) exclusion sources.'
		);

		// A real post matching the gate is still restricted while every
		// exclusion source is unconfigured.
		$this->assertIsArray(
			Content_Gate::get_restriction_for_post( get_post( $this->post_ids[0] ) ),
			'An unconfigured WooCommerce page must not exclude a real post from gating.'
		);

		// Configured: a real myaccount page ID is excluded, same as the
		// Privacy Policy page.
		$myaccount_post_id = $this->factory->post->create();
		$this->post_ids[]  = $myaccount_post_id;
		update_option( 'woocommerce_myaccount_page_id', $myaccount_post_id );

		$this->assertNull(
			Content_Gate::get_restriction_for_post( get_post( $myaccount_post_id ) ),
			'A configured WooCommerce myaccount page must never be gated.'
		);
	}

	/**
	 * Test that already grouped access_rules remain unchanged.
	 */
	public function test_custom_access_preserves_grouped_rules() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Preserve Grouped Rules Gate' ] );
		$this->gate_ids[] = $gate_id;

		// Save already grouped rules.
		$grouped_rules = [
			[
				[
					'slug'  => 'subscription',
					'value' => [ 1 ],
				],
			],
			[
				[
					'slug'  => 'email_domain',
					'value' => 'example.com',
				],
			],
		];
		$custom_access = [
			'active'       => true,
			'metering'     => [
				'enabled' => false,
				'count'   => 0,
				'period'  => 'month',
			],
			'access_rules' => $grouped_rules,
		];
		\update_post_meta( $gate_id, 'custom_access', $custom_access );

		// Retrieve settings - should remain grouped.
		$settings = Content_Gate::get_custom_access_settings( $gate_id );
		$this->assertCount( 2, $settings['access_rules'], 'Should have two groups' );
		$this->assertEquals( $grouped_rules, $settings['access_rules'], 'Grouped rules should be preserved' );
	}

	// =========================================================================
	// Newsletter content rule (added in feat/access-control-premium-newsletters)
	// =========================================================================

	/**
	 * A gate with a `newsletters` content rule must NOT apply to a post whose
	 * ID is not in the rule's value array.
	 */
	public function test_newsletter_content_rule_does_not_match_other_posts() {
		$list_post_id     = $this->factory->post->create();
		$other_post_id    = $this->factory->post->create();
		$this->post_ids[] = $list_post_id;
		$this->post_ids[] = $other_post_id;

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2], // Published gate from set_up().
			[
				[
					'slug'  => 'newsletters',
					'value' => [ $list_post_id ],
				],
			]
		);

		// $other_post_id is NOT in the newsletters rule value.
		$gates = Content_Restriction_Control::get_post_gates( $other_post_id );
		$this->assertEmpty( $gates, 'Newsletter content rule must not match posts not in its value array.' );
	}

	/**
	 * An empty `newsletters` rule means every list only on a premium newsletter gate.
	 * On a content gate it is ignored like any other empty rule: it gates no post by
	 * itself, and the gate's other rules still apply.
	 */
	public function test_empty_newsletters_rule_is_ignored_on_a_content_gate() {
		$category_id  = $this->factory->category->create();
		$gated_post   = $this->factory->post->create( [ 'post_category' => [ $category_id ] ] );
		$ungated_post = $this->factory->post->create();
		$empty_rule   = [
			'slug'  => 'newsletters',
			'value' => [],
		];

		Content_Rules::update_gate_content_rules( $this->gate_ids[2], [ $empty_rule ] );
		$this->reset_restriction_cache();
		$this->assertSame( [], Content_Restriction_Control::get_post_gates( $ungated_post ) );

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				$empty_rule,
				[
					'slug'  => 'category',
					'value' => [ $category_id ],
				],
			]
		);
		$this->reset_restriction_cache();
		$this->assertSame( [ $this->gate_ids[2] ], wp_list_pluck( Content_Restriction_Control::get_post_gates( $gated_post ), 'id' ) );
		$this->assertSame( [], Content_Restriction_Control::get_post_gates( $ungated_post ) );
	}

	/**
	 * A gate with a `newsletters` content rule MUST apply to a post whose
	 * ID is in the rule's value array.
	 */
	public function test_newsletter_content_rule_matches_listed_post() {
		$list_post_id     = $this->factory->post->create();
		$this->post_ids[] = $list_post_id;

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2], // Published gate from set_up().
			[
				[
					'slug'  => 'newsletters',
					'value' => [ $list_post_id ],
				],
			]
		);

		$gates = Content_Restriction_Control::get_post_gates( $list_post_id );
		$this->assertCount( 1, $gates, 'Newsletter content rule must match a post whose ID is in the value array.' );
		$this->assertEquals( $this->gate_ids[2], $gates[0]['id'] );
	}

	/**
	 * Test that the specific_posts content rule is registered.
	 */
	public function test_specific_posts_rule_is_registered() {
		$rules = Content_Rules::get_content_rules();
		$this->assertArrayHasKey( 'specific_posts', $rules, 'specific_posts rule is registered' );

		$rule = $rules['specific_posts'];
		$this->assertSame( __( 'Specific posts', 'newspack-plugin' ), $rule['name'] );
		$this->assertSame( [], $rule['default'] );
		$this->assertTrue( $rule['include_only'], 'specific_posts is include-only (no exclusion mode)' );
		$this->assertSame( '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search', $rule['endpoint'], 'endpoint matches the registered REST route' );
		$this->assertStringContainsStringIgnoringCase( 'restrict specific posts', $rule['description'], 'description signals override behavior' );
	}

	/**
	 * Test taxonomy rules carry the REST route the token field searches.
	 */
	public function test_taxonomy_rules_carry_rest_endpoint() {
		$this->assertSame( '/wp/v2/categories', Content_Rules::get_content_rules()['category']['endpoint'] );

		register_taxonomy(
			'np_test_custom_base',
			'post',
			[
				'show_in_rest' => true,
				'rest_base'    => 'custom-base',
			]
		);
		$offer = function( $taxonomies ) {
			$taxonomies[] = [
				'slug'        => 'np_test_custom_base',
				'label'       => 'Custom',
				'description' => '',
			];
			return $taxonomies;
		};
		add_filter( 'newspack_content_gate_supported_taxonomies', $offer );
		$rules = Content_Rules::get_content_rules();
		remove_filter( 'newspack_content_gate_supported_taxonomies', $offer );
		unregister_taxonomy( 'np_test_custom_base' );

		$this->assertSame( '/wp/v2/custom-base', $rules['np_test_custom_base']['endpoint'] );
	}

	/**
	 * Test only stored rules the editor doesn't offer are described.
	 */
	public function test_unoffered_rules_lists_only_stored_unoffered_slugs() {
		register_taxonomy(
			'np_test_section',
			'post',
			[
				'show_in_rest' => true,
				'labels'       => [ 'name' => 'Test Sections' ],
			]
		);
		$gates = [
			[
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
					[
						'slug'  => 'category',
						'value' => [ 1 ],
					],
				],
			],
			[
				'content_rules' => [
					[
						'slug'  => 'specific_posts',
						'value' => [ 1 ],
					],
					[
						'slug'  => 'np_test_section',
						'value' => [ 2 ],
					],
					[
						'slug'  => 'gone_taxonomy',
						'value' => [ 3 ],
					],
				],
			],
		];
		$extra = Content_Rules::get_unoffered_content_rules( $gates );
		unregister_taxonomy( 'np_test_section' );

		$this->assertSame( [ 'np_test_section', 'gone_taxonomy' ], array_keys( $extra ) );
		$this->assertSame(
			[
				'name'     => 'Test Sections',
				'default'  => [],
				'endpoint' => '/wp/v2/np_test_section',
			],
			$extra['np_test_section']
		);
		$this->assertSame(
			[
				'name'        => 'gone_taxonomy',
				'default'     => [],
				'unavailable' => true,
			],
			$extra['gone_taxonomy']
		);
	}

	/**
	 * Describing stored rules runs on every Access Control load, so it must not ask
	 * the ESP for its lists, and a stored newsletter rule still counts as known.
	 */
	public function test_unoffered_rules_make_no_esp_call() {
		require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-mocks.php';
		\Newspack_Newsletters::$esp_lists_calls = 0;
		$gates = [
			[
				'content_rules' => [
					[
						'slug'  => 'newsletters',
						'value' => [ 'list-1' ],
					],
				],
			],
		];

		$extra = Content_Rules::get_unoffered_content_rules( $gates );

		$this->assertSame( 0, \Newspack_Newsletters::$esp_lists_calls );
		$this->assertSame( [], $extra );
	}

	/**
	 * A gate's own copy of the premium newsletter rule saves whether or not the ESP can list
	 * its lists, as a draft and as a publish, and a save never asks the ESP.
	 */
	public function test_sanitize_gate_keeps_newsletters_rule_without_asking_the_esp() {
		require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-mocks.php';
		\Newspack_Newsletters::$esp_lists_fixture = new \WP_Error( 'esp_down', 'The ESP is down.' );
		\Newspack_Newsletters::$esp_lists_calls   = 0;
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		$rules   = [
			[
				'slug'  => 'newsletters',
				'value' => [ 'list-1' ],
			],
		];
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Newsletter gate' ] );
		Content_Rules::update_gate_content_rules( $gate_id, $rules );
		$request = new \WP_REST_Request( 'POST', '/newspack/v1/wizard/audience-content-gates/' . $gate_id );
		$request->set_url_params( [ 'id' => $gate_id ] );

		try {
			foreach ( [ 'draft', 'publish' ] as $status ) {
				$sanitized = Content_Gate_API::sanitize_gate(
					[
						'status'        => $status,
						'content_rules' => $rules,
					],
					$request
				);
				$this->assertNotWPError( $sanitized, $status );
				$this->assertSame( $rules, $sanitized['content_rules'], $status );
			}
			$this->assertSame( 0, \Newspack_Newsletters::$esp_lists_calls );
		} finally {
			\Newspack_Newsletters::$esp_lists_fixture = [];
			wp_delete_post( $gate_id, true );
		}
	}

	/**
	 * A lists rule with no usable list IDs must not save as an empty rule, which
	 * restricts every list. An empty rule in the request is a choice, and saves.
	 */
	public function test_sanitize_content_rule_rejects_a_lists_rule_with_no_usable_ids() {
		$rules = [
			[],
			[ 'value' => null ],
			[ 'value' => [ '' ] ],
			[ 'value' => [ 0 ] ],
			[ 'value' => [ [ '7' ] ] ],
		];
		foreach ( $rules as $rule ) {
			$sanitized = Content_Gate_API::sanitize_content_rule( [ 'slug' => 'newsletters' ] + $rule );
			$this->assertWPError( $sanitized, wp_json_encode( $rule ) );
			$this->assertSame( 'invalid_content_rule_value', $sanitized->get_error_code() );
		}

		$all_lists = [
			'slug'  => 'newsletters',
			'value' => [],
		];
		$this->assertSame( $all_lists, Content_Gate_API::sanitize_content_rule( $all_lists ) );
	}

	/**
	 * Test the posts-search REST endpoint returns published posts of supported post types.
	 */
	public function test_posts_search_endpoint_returns_published_posts() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$published_post = $this->factory->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Searchable Post',
			]
		);
		$draft_post     = $this->factory->post->create(
			[
				'post_status' => 'draft',
				'post_title'  => 'Searchable Draft',
			]
		);
		$published_page = $this->factory->post->create(
			[
				'post_status' => 'publish',
				'post_type'   => 'page',
				'post_title'  => 'Searchable Page',
			]
		);
		$this->post_ids[] = $published_post;
		$this->post_ids[] = $draft_post;
		$this->post_ids[] = $published_page;

		$request = new \WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search' );
		$request->set_param( 'search', 'Searchable' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$ids  = wp_list_pluck( $data, 'id' );

		$this->assertContains( $published_post, $ids, 'Includes published post' );
		$this->assertContains( $published_page, $ids, 'Includes published page (other supported post type)' );
		$this->assertNotContains( $draft_post, $ids, 'Excludes non-published post' );

		foreach ( $data as $item ) {
			$this->assertArrayHasKey( 'id', $item );
			$this->assertArrayHasKey( 'name', $item );
			$this->assertArrayHasKey( 'type_label', $item );
		}
	}

	/**
	 * Test the posts-search endpoint can hydrate saved tokens via include.
	 */
	public function test_posts_search_endpoint_supports_include() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$post_a = $this->factory->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'A',
			]
		);
		$post_b = $this->factory->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'B',
			]
		);
		$this->post_ids[] = $post_a;
		$this->post_ids[] = $post_b;

		$request = new \WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search' );
		$request->set_param( 'include', $post_a . ',' . $post_b );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$ids = wp_list_pluck( $response->get_data(), 'id' );
		$this->assertEqualsCanonicalizing( [ $post_a, $post_b ], $ids );
	}

	/**
	 * Test the posts-search endpoint requires admin permissions.
	 *
	 * The shared `api_permissions_check` helper used by all wizard routes returns a
	 * WP_Error with status 403 when `current_user_can( $this->capability )` fails.
	 * That error code is preserved by WP_REST_Server (it only re-maps to 401 when the
	 * permission callback returns boolean false / null).
	 */
	public function test_posts_search_endpoint_requires_permissions() {
		wp_set_current_user( 0 );

		$request  = new \WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Test specific_posts overrides post_types: a page in specific_posts is restricted
	 * even when the gate's post_types rule only allows posts.
	 */
	public function test_specific_posts_overrides_post_types_rule() {
		$page_id = $this->factory->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
			]
		);
		$this->post_ids[] = $page_id;

		// Reuse the published gate (gate_ids[2]) — currently restricts post_types=['post'].
		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'post_types',
					'value' => [ 'post' ],
				],
				[
					'slug'  => 'specific_posts',
					'value' => [ (string) $page_id ],
				],
			]
		);

		$gates = Content_Restriction_Control::get_post_gates( $page_id );
		$this->assertCount( 1, $gates, 'Page is gated because it is listed in specific_posts, despite post_types=post' );
		$this->assertSame( $this->gate_ids[2], $gates[0]['id'] );
	}

	/**
	 * Test specific_posts with no match: gate falls back to AND evaluation of other rules.
	 */
	public function test_specific_posts_no_match_falls_through_to_other_rules() {
		$post_id          = $this->factory->post->create( [ 'post_status' => 'publish' ] );
		$other_id         = $this->factory->post->create( [ 'post_status' => 'publish' ] );
		$this->post_ids[] = $post_id;
		$this->post_ids[] = $other_id;

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'post_types',
					'value' => [ 'post' ],
				],
				[
					'slug'  => 'specific_posts',
					'value' => [ (string) $other_id ],
				],
			]
		);

		$gates = Content_Restriction_Control::get_post_gates( $post_id );
		$this->assertCount( 1, $gates, 'Post is gated by post_types AND-chain (specific_posts did not match it)' );
	}

	/**
	 * Test specific_posts alone (no post_types rule) restricts only the listed posts.
	 */
	public function test_specific_posts_alone_restricts_only_listed_posts() {
		$gated_id         = $this->factory->post->create( [ 'post_status' => 'publish' ] );
		$ungated_id       = $this->factory->post->create( [ 'post_status' => 'publish' ] );
		$this->post_ids[] = $gated_id;
		$this->post_ids[] = $ungated_id;

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'specific_posts',
					'value' => [ (string) $gated_id ],
				],
			]
		);

		$this->assertCount( 1, Content_Restriction_Control::get_post_gates( $gated_id ) );
		$this->assertCount( 0, Content_Restriction_Control::get_post_gates( $ungated_id ) );
	}

	/**
	 * Test specific_posts override wins against a category rule, too.
	 */
	public function test_specific_posts_overrides_taxonomy_rule() {
		$cat_id = $this->factory->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Restricted Only',
			]
		);

		// Post with NO category — would fail the taxonomy rule normally.
		$post_id          = $this->factory->post->create( [ 'post_status' => 'publish' ] );
		$this->post_ids[] = $post_id;

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'category',
					'value' => [ $cat_id ],
				],
				[
					'slug'  => 'specific_posts',
					'value' => [ (string) $post_id ],
				],
			]
		);

		$gates = Content_Restriction_Control::get_post_gates( $post_id );
		$this->assertCount( 1, $gates, 'Post is gated via specific_posts override despite not matching the category rule' );
	}

	/**
	 * Test empty specific_posts value does NOT trigger the override and — when it's
	 * the gate's only rule — does NOT accidentally include the gate.
	 */
	public function test_specific_posts_empty_value_does_not_match() {
		$post_id          = $this->factory->post->create( [ 'post_status' => 'publish' ] );
		$this->post_ids[] = $post_id;

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'specific_posts',
					'value' => [],
				],
			]
		);

		$this->assertCount( 0, Content_Restriction_Control::get_post_gates( $post_id ), 'Empty specific_posts does not include any gate' );
	}

	/**
	 * Test the posts-search endpoint treats a numeric search as a post ID lookup.
	 */
	public function test_posts_search_endpoint_numeric_search_is_id_lookup() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$target           = $this->factory->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Findable',
			]
		);
		$other            = $this->factory->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Decoy',
			]
		);
		$this->post_ids[] = $target;
		$this->post_ids[] = $other;

		$request = new \WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search' );
		$request->set_param( 'search', (string) $target );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$ids = wp_list_pluck( $response->get_data(), 'id' );
		$this->assertSame( [ $target ], $ids, 'Numeric search returns only the post with that ID' );
	}

	/**
	 * Test that include hydrates non-published tokens so the editor keeps
	 * showing items whose status changed after the gate was saved.
	 */
	public function test_posts_search_endpoint_include_hydrates_non_published() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$draft = $this->factory->post->create(
			[
				'post_status' => 'draft',
				'post_title'  => 'Was Published, Now Draft',
			]
		);
		$this->post_ids[] = $draft;

		// `include` should return the draft.
		$request = new \WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search' );
		$request->set_param( 'include', (string) $draft );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$ids = wp_list_pluck( $response->get_data(), 'id' );
		$this->assertContains( $draft, $ids, 'include hydrates non-published tokens' );

		// `search` should NOT return the draft (search-mode stays publish-only).
		$request2 = new \WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search' );
		$request2->set_param( 'search', 'Was Published' );
		$response2 = rest_get_server()->dispatch( $request2 );
		$this->assertSame( 200, $response2->get_status() );
		$ids2 = wp_list_pluck( $response2->get_data(), 'id' );
		$this->assertNotContains( $draft, $ids2, 'search-mode does not surface non-published posts' );
	}

	/**
	 * Test that per_page=0 or per_page=500 are rejected at the schema boundary with a 400 status.
	 */
	public function test_posts_search_endpoint_per_page_below_minimum() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$request = new \WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search' );
		$request->set_param( 'per_page', 0 );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status(), 'per_page=0 fails schema validation' );

		$request->set_param( 'per_page', 500 );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 400, $response->get_status(), 'per_page=500 fails schema validation' );
	}

	/**
	 * Test that include with many IDs is capped at 100 results.
	 */
	public function test_posts_search_endpoint_caps_include_results() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$ids = [];
		for ( $i = 0; $i < 105; $i++ ) {
			$ids[] = $this->factory->post->create( [ 'post_status' => 'publish' ] );
		}
		$this->post_ids = array_merge( $this->post_ids, $ids );

		$request = new \WP_REST_Request( 'GET', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/posts-search' );
		$request->set_param( 'include', implode( ',', $ids ) );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertLessThanOrEqual( 100, count( $response->get_data() ), 'Include result set is capped at 100' );
	}

	// =========================================================================
	// Institutional access bypassing registration (NPPD-1494)
	//
	// When a gate has both registration mode and custom_access mode active,
	// anonymous visitors must be able to pass via custom_access rules that
	// support anonymous evaluation (currently `institution`). The institution
	// rule re-checks the visitor's live IP, so a stale IP-access cookie alone
	// must not be enough to grant access.
	// =========================================================================

	/**
	 * Configure the gate at $this->gate_ids[2] (the published gate from set_up)
	 * with the given registration and custom_access blocks. Returns the
	 * gate's registration and custom_access layout IDs for layout assertions.
	 *
	 * @param array $registration  Registration block.
	 * @param array $custom_access Custom access block.
	 *
	 * @return array{registration_layout_id:int, custom_access_layout_id:int}
	 */
	private function configure_published_gate( $registration, $custom_access ) {
		$gate_id = $this->gate_ids[2];
		$gate    = Content_Gate::get_gate( $gate_id );

		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'         => 'Published Gate',
				'status'        => 'publish',
				'priority'      => 2,
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'registration'  => array_merge(
					[
						'gate_layout_id'       => $gate['registration']['gate_layout_id'],
						'metering'             => [
							'enabled' => false,
							'count'   => 0,
							'period'  => 'month',
						],
						'require_verification' => false,
						'gate_id'              => 0,
					],
					$registration
				),
				'custom_access' => array_merge(
					[
						'gate_layout_id' => $gate['custom_access']['gate_layout_id'],
						'metering'       => [
							'enabled' => false,
							'count'   => 0,
							'period'  => 'month',
						],
						'gate_id'        => 0,
						'access_rules'   => [],
					],
					$custom_access
				),
			]
		);

		return [
			'registration_layout_id'  => (int) $gate['registration']['gate_layout_id'],
			'custom_access_layout_id' => (int) $gate['custom_access']['gate_layout_id'],
		];
	}

	/**
	 * Set the visitor's IP and the cache-bypass cookie for anonymous IP rule
	 * evaluation. Pair with reset_visitor_state() in tear-down or between
	 * scenarios.
	 *
	 * @param string $ip          Visitor IP.
	 * @param bool   $with_cookie Whether to also set the IP_Access_Rule cookie.
	 */
	private function set_visitor_ip( $ip, $with_cookie = true ) {
		// phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$_SERVER['REMOTE_ADDR'] = $ip;
		if ( $with_cookie ) {
			$_COOKIE[ IP_Access_Rule::COOKIE_NAME ] = '1'; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		} else {
			unset( $_COOKIE[ IP_Access_Rule::COOKIE_NAME ] );
		}
		// phpcs:enable
	}

	/**
	 * Clear visitor IP, cookie, current user, institution cache, and the
	 * per-request restriction cache. Call at the end of each scenario to
	 * avoid leaking state into other tests in the suite.
	 */
	private function reset_visitor_state() {
		// phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		unset( $_SERVER['REMOTE_ADDR'] );
		unset( $_COOKIE[ IP_Access_Rule::COOKIE_NAME ] );
		// phpcs:enable
		wp_set_current_user( 0 );
		delete_transient( Institution::TRANSIENT_KEY );
		$this->reset_restriction_cache();
	}

	/**
	 * Anonymous visitor whose IP matches an institution allowed by the gate's
	 * custom_access rules must be granted access even when registration mode
	 * is also active.
	 */
	public function test_anonymous_with_matching_ip_bypasses_registration() {
		$inst_id = Institution::create( 'University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );

		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $inst_id ],
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertFalse(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor with matching institutional IP must not be restricted.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * Anonymous visitor on a matching IP but without the IP-access bypass
	 * cookie must still be restricted. The cookie is the page-cache-safety
	 * signal that lets Institution::user_matches_institution evaluate the
	 * IP server-side. First-time on-campus visitors have to complete the
	 * institutional-access check (which sets the cookie) before subsequent
	 * gated requests can grant access via IP — landing directly on a gated
	 * post does not.
	 */
	public function test_anonymous_with_matching_ip_without_cookie_is_restricted() {
		$inst_id = Institution::create( 'University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );

		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $inst_id ],
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		// Matching IP, but no cookie — institution rule won't run server-side.
		$this->set_visitor_ip( '10.1.2.3', false );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor on matching IP without the IP-access cookie must be restricted.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * Anonymous visitor without a matching IP must be restricted, and the
	 * gate layout shown must be the registration layout (not the
	 * custom_access one), since registration is the relevant prompt for an
	 * anonymous visitor.
	 */
	public function test_anonymous_without_matching_ip_is_restricted_with_registration_layout() {
		$inst_id = Institution::create( 'University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );

		$layouts = $this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $inst_id ],
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '192.168.1.1' );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor with non-matching IP must be restricted.'
		);
		$this->assertSame(
			$layouts['registration_layout_id'],
			Content_Restriction_Control::get_gate_layout_id( $this->post_ids[0] ),
			'Anonymous visitor must see the registration layout, not the custom_access one.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * A stale IP-access cookie (e.g., set on campus, visitor now at home)
	 * must not grant access on its own — the institution rule re-checks the
	 * live IP, so a non-matching current IP results in restriction.
	 */
	public function test_anonymous_with_stale_cookie_but_changed_ip_is_restricted() {
		$inst_id = Institution::create( 'University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );

		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $inst_id ],
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		// Cookie present (stale from a previous on-campus session) but IP no longer matches.
		$this->set_visitor_ip( '192.168.1.1', true );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Stale IP cookie alone must not grant access — the live IP must match.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * Anonymous visitor on a registration-only gate (no custom_access) must
	 * be restricted regardless of cookie or IP.
	 */
	public function test_anonymous_on_registration_only_gate_is_restricted() {
		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => false,
				'access_rules' => [],
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor must be restricted by a registration-only gate.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * When custom_access is active but its access_rules array is empty,
	 * anonymous visitors must still be restricted — empty rules cannot
	 * grant access (even though Access_Rules::evaluate_rules returns true
	 * for empty inputs).
	 */
	public function test_anonymous_with_empty_access_rules_is_restricted() {
		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [],
			]
		);

		wp_set_current_user( 0 );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor must be restricted when custom_access has no rules to evaluate.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * When custom_access only contains rules that don't support anonymous
	 * evaluation (subscription, email_domain, reader_data), anonymous
	 * visitors must remain restricted.
	 */
	public function test_anonymous_cannot_bypass_via_non_anonymous_rules() {
		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'email_domain',
							'value' => 'example.com',
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor must not bypass registration via rules that require login.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * An institution rule saved with no institutions selected (`value => []`)
	 * must not grant anonymous access. The rule names no condition, so
	 * Institution::evaluate() satisfies nobody with it, and the registration
	 * bypass requires a populated rule that actually matches.
	 */
	public function test_anonymous_with_unpopulated_institution_rule_is_restricted() {
		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [],
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		// Even with a matching IP and the cookie set, an unpopulated rule must not bypass.
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'An institution rule with no institutions selected must not grant anonymous access.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * Anonymous visitor with a matching IP must remain restricted when the
	 * institution rule is AND-grouped with a non-anonymous-capable rule
	 * (e.g. email_domain). AND-within-group means the group can only pass
	 * if every rule passes; email_domain returns false for `user_id = 0`,
	 * so the group fails even with a matching institutional IP.
	 */
	public function test_anonymous_with_matching_ip_and_grouped_with_email_domain_is_restricted() {
		$inst_id = Institution::create( 'University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );

		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $inst_id ],
						],
						[
							'slug'  => 'email_domain',
							'value' => 'example.com',
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor must be restricted when institution is AND-grouped with email_domain (which requires login).'
		);

		$this->reset_visitor_state();
	}

	/**
	 * On a custom_access-only gate (no registration), an anonymous visitor
	 * with a non-matching IP must be restricted, and the gate layout shown
	 * must be the custom_access layout.
	 */
	public function test_anonymous_on_custom_access_only_gate_is_restricted_with_custom_layout() {
		$inst_id = Institution::create( 'University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );

		$layouts = $this->configure_published_gate(
			[ 'active' => false ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $inst_id ],
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '192.168.1.1' );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor must be restricted by a custom_access-only gate when IP does not match.'
		);
		$this->assertSame(
			$layouts['custom_access_layout_id'],
			Content_Restriction_Control::get_gate_layout_id( $this->post_ids[0] ),
			'Custom-access-only gate must surface the custom_access layout.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * On a custom_access-only gate, an anonymous visitor with a matching IP
	 * must pass.
	 */
	public function test_anonymous_on_custom_access_only_gate_passes_with_matching_ip() {
		$inst_id = Institution::create( 'University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );

		$this->configure_published_gate(
			[ 'active' => false ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $inst_id ],
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertFalse(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Anonymous visitor with matching IP must not be restricted by a custom_access-only gate.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * A logged-in unverified user with `require_verification` must remain
	 * restricted — the IP cookie must not bypass email verification.
	 */
	public function test_unverified_user_with_require_verification_is_restricted_despite_cookie() {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		// Intentionally not setting EMAIL_VERIFIED meta.

		$this->configure_published_gate(
			[
				'active'               => true,
				'require_verification' => true,
			],
			[
				'active'       => false,
				'access_rules' => [],
			]
		);

		wp_set_current_user( $user_id );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertTrue(
			apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ),
			'Unverified user must remain restricted even with the IP-access cookie set.'
		);

		wp_delete_user( $user_id );
		$this->reset_visitor_state();
	}

	/**
	 * Each is_post_restricted() call must evaluate restrictions for its own
	 * $user_id, both for the bool return and for the cache slot it writes.
	 * Regression coverage for Newspack_Premium_Newsletters::process_queue,
	 * which loops over multiple user IDs in a single request.
	 */
	public function test_is_post_restricted_evaluates_each_user_independently() {
		$inst_id = Institution::create( 'University', '', [ 'email_domain' => 'university.edu' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );

		$this->configure_published_gate(
			[ 'active' => true ],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $inst_id ],
						],
					],
				],
			]
		);

		$matching_user = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'a@university.edu',
			]
		);
		update_user_meta( $matching_user, Reader_Activation::EMAIL_VERIFIED, true );
		$other_user = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'b@other.com',
			]
		);
		update_user_meta( $other_user, Reader_Activation::EMAIL_VERIFIED, true );

		$this->reset_restriction_cache();

		// Call order must not affect outcome: the matching user passes regardless of who was checked first.
		$this->assertTrue(
			Content_Restriction_Control::is_post_restricted( false, $this->post_ids[0], $other_user ),
			'Non-matching user must be restricted.'
		);
		$this->assertFalse(
			Content_Restriction_Control::is_post_restricted( false, $this->post_ids[0], $matching_user ),
			'Matching user must not be restricted, even when called after a different user.'
		);

		wp_delete_user( $matching_user );
		wp_delete_user( $other_user );
		$this->reset_visitor_state();
	}

	// =========================================================================
	// Institutions on registered access (NPPD-2310)
	//
	// A registration wall can name institutions whose visitors count as
	// registered. Unlike institutions in paid access, which count as paying and
	// so skip both walls, these skip registration only: a gate that also has
	// paid access still asks the visitor to pay.
	// =========================================================================

	/**
	 * Create an institution matching the 10.0.0.0/8 range.
	 *
	 * @return int Institution ID.
	 */
	private function create_ip_institution() {
		$inst_id          = Institution::create( 'University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		$this->post_ids[] = $inst_id;
		delete_transient( Institution::TRANSIENT_KEY );
		return $inst_id;
	}

	/**
	 * Access rules naming one institution, in grouped format.
	 *
	 * @param int $inst_id Institution ID.
	 *
	 * @return array
	 */
	private function institution_rules( $inst_id ) {
		return [
			[
				[
					'slug'  => 'institution',
					'value' => [ $inst_id ],
				],
			],
		];
	}

	/**
	 * The case the setting exists for: a registration wall with no paid access
	 * lets an on-campus visitor read without an account.
	 */
	public function test_registration_institutions_admit_a_matching_anonymous_visitor() {
		$inst_id = $this->create_ip_institution();
		$this->configure_published_gate(
			[
				'active'       => true,
				'access_rules' => $this->institution_rules( $inst_id ),
			],
			[ 'active' => false ]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertFalse( apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ) );

		$this->reset_visitor_state();
	}

	/**
	 * Any other anonymous visitor still meets the registration wall.
	 */
	public function test_registration_institutions_show_other_anonymous_visitors_the_registration_layout() {
		$inst_id = $this->create_ip_institution();
		$layouts = $this->configure_published_gate(
			[
				'active'       => true,
				'access_rules' => $this->institution_rules( $inst_id ),
			],
			[ 'active' => false ]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '192.168.1.1' );
		$this->reset_restriction_cache();

		$this->assertTrue( apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ) );
		$this->assertSame( $layouts['registration_layout_id'], Content_Restriction_Control::get_gate_layout_id( $this->post_ids[0] ) );

		$this->reset_visitor_state();
	}

	/**
	 * Institutions add a way past the wall and take nothing from readers who
	 * registered. Under Paid Access, institutions wall these readers (NPPD-2310);
	 * this pins that Registered Access doesn't.
	 */
	public function test_registration_institutions_never_narrow_access_for_logged_in_readers() {
		$inst_id = $this->create_ip_institution();
		$this->configure_published_gate(
			[
				'active'       => true,
				'access_rules' => $this->institution_rules( $inst_id ),
			],
			[ 'active' => false ]
		);

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'subscriber' ] ) );
		$this->set_visitor_ip( '192.168.1.1' );
		$this->reset_restriction_cache();

		$this->assertFalse( apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ) );

		$this->reset_visitor_state();
	}

	/**
	 * Counting as registered is not counting as paying. The visitor gets past
	 * the registration wall and meets paid access, like a registered reader
	 * without a subscription would.
	 */
	public function test_registration_institutions_do_not_skip_paid_access() {
		$inst_id = $this->create_ip_institution();
		$layouts = $this->configure_published_gate(
			[
				'active'       => true,
				'access_rules' => $this->institution_rules( $inst_id ),
			],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'email_domain',
							'value' => 'paid.example',
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertTrue( apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ) );
		$this->assertSame(
			$layouts['custom_access_layout_id'],
			Content_Restriction_Control::get_gate_layout_id( $this->post_ids[0] ),
			'The visitor got past registration, so the wall they meet is the paid one.'
		);

		$this->reset_visitor_state();
	}

	/**
	 * Institutions in paid access keep skipping both walls when registered
	 * access names institutions of its own.
	 */
	public function test_paid_access_institutions_still_skip_both_walls() {
		$paid_inst_id         = $this->create_ip_institution();
		$registration_inst_id = Institution::create( 'Library', '', [ 'ip_range' => '172.16.0.0/12' ] );
		$this->post_ids[]     = $registration_inst_id;
		delete_transient( Institution::TRANSIENT_KEY );
		$this->configure_published_gate(
			[
				'active'       => true,
				'access_rules' => $this->institution_rules( $registration_inst_id ),
			],
			[
				'active'       => true,
				'access_rules' => $this->institution_rules( $paid_inst_id ),
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertFalse( apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ) );

		$this->reset_visitor_state();
	}

	/**
	 * A reader who signed in but hasn't verified still has to verify. The
	 * institutions stand in for an account, not for verifying one.
	 */
	public function test_registration_institutions_do_not_skip_email_verification() {
		$inst_id = $this->create_ip_institution();
		$this->configure_published_gate(
			[
				'active'               => true,
				'require_verification' => true,
				'access_rules'         => $this->institution_rules( $inst_id ),
			],
			[ 'active' => false ]
		);

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $user_id );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertTrue( apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ) );

		wp_delete_user( $user_id );
		$this->reset_visitor_state();
	}

	/**
	 * The institutions belong to the registration wall, so a gate with
	 * registered access off doesn't apply them.
	 */
	public function test_registration_institutions_do_nothing_while_registered_access_is_off() {
		$inst_id = $this->create_ip_institution();
		$layouts = $this->configure_published_gate(
			[
				'active'       => false,
				'access_rules' => $this->institution_rules( $inst_id ),
			],
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'email_domain',
							'value' => 'paid.example',
						],
					],
				],
			]
		);

		wp_set_current_user( 0 );
		$this->set_visitor_ip( '10.1.2.3' );
		$this->reset_restriction_cache();

		$this->assertTrue( apply_filters( 'newspack_is_post_restricted', false, $this->post_ids[0] ) );
		$this->assertSame( $layouts['custom_access_layout_id'], Content_Restriction_Control::get_gate_layout_id( $this->post_ids[0] ) );

		$this->reset_visitor_state();
	}

	/**
	 * The stored rules come back in grouped format, and a gate saved before
	 * the setting existed reads as naming none.
	 */
	public function test_registration_settings_carry_access_rules() {
		$gate_id = $this->gate_ids[2];
		$this->assertSame( [], Content_Gate::get_registration_settings( $gate_id )['access_rules'] );

		Content_Gate::update_registration_settings(
			$gate_id,
			[
				'access_rules' => [
					[
						'slug'  => 'institution',
						'value' => [ 12 ],
					],
				],
			]
		);

		$this->assertSame(
			[
				[
					[
						'slug'  => 'institution',
						'value' => [ 12 ],
					],
				],
			],
			Content_Gate::get_registration_settings( $gate_id )['access_rules']
		);
	}

	/**
	 * Pin the gate-layout cache contract: get_gate_layout_id() must read for
	 * the *current* user (via get_current_user_id()), not for whichever user
	 * happened to populate the cache via an earlier is_post_restricted()
	 * call. This protects the page-render viewer from seeing a queue
	 * worker's or REST callback's cached layout.
	 */
	public function test_get_gate_layout_id_does_not_return_other_users_cached_layout() {
		$queue_user = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		// $queue_user is intentionally unverified — gate's require_verification will restrict it.
		$page_user = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $page_user, Reader_Activation::EMAIL_VERIFIED, true );

		$this->configure_published_gate(
			[
				'active'               => true,
				'require_verification' => true,
			],
			[
				'active'       => false,
				'access_rules' => [],
			]
		);

		$this->reset_restriction_cache();

		// Queue-worker pattern: is_post_restricted called with an explicit, non-current user.
		// This must populate the cache under $queue_user only.
		$this->assertTrue(
			Content_Restriction_Control::is_post_restricted( false, $this->post_ids[0], $queue_user ),
			'Unverified queue user must be restricted by the require_verification gate.'
		);

		// Switch to the page-render viewer.
		wp_set_current_user( $page_user );

		$this->assertFalse(
			Content_Restriction_Control::get_gate_layout_id( $this->post_ids[0] ),
			'get_gate_layout_id must not surface a cache entry written for a different user.'
		);
		$this->assertFalse(
			Content_Restriction_Control::get_gate_post_id( $this->post_ids[0] ),
			'get_gate_post_id must not surface a cache entry written for a different user.'
		);

		wp_delete_user( $queue_user );
		wp_delete_user( $page_user );
		$this->reset_visitor_state();
	}

	/**
	 * The sanitize_gate() method passes content_rules_match through and defaults invalid values to 'all'.
	 */
	public function test_sanitize_gate_preserves_content_rules_match() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Sanitize Test Gate' ] );
		$this->gate_ids[] = $gate_id;

		$sanitized = Content_Gate_API::sanitize_gate(
			[
				'id'                  => $gate_id,
				'title'               => 'Sanitize Test Gate',
				'status'              => 'draft',
				'content_rules_match' => 'any',
			]
		);
		$this->assertArrayHasKey( 'content_rules_match', $sanitized, 'sanitize_gate() must include content_rules_match in output' );
		$this->assertSame( 'any', $sanitized['content_rules_match'], 'Valid value "any" must be preserved' );

		$sanitized_invalid = Content_Gate_API::sanitize_gate(
			[
				'id'                  => $gate_id,
				'title'               => 'Sanitize Test Gate',
				'status'              => 'draft',
				'content_rules_match' => 'garbage',
			]
		);
		$this->assertSame( 'all', $sanitized_invalid['content_rules_match'], 'Invalid value must fall back to "all"' );

		$sanitized_missing = Content_Gate_API::sanitize_gate(
			[
				'id'    => $gate_id,
				'title' => 'Sanitize Test Gate',
			]
		);
		$this->assertArrayNotHasKey( 'content_rules_match', $sanitized_missing, 'Missing field must not be injected into the sanitized output' );
	}

	/**
	 * 'any' mode restricts a post matching only one of several rule types;
	 * 'all' mode does not. Reproduces the The Assembly leak.
	 */
	public function test_content_rules_match_any() {
		$cat_id  = self::factory()->category->create( [ 'name' => 'All Access' ] );
		$post_id = self::factory()->post->create();
		wp_set_post_terms( $post_id, [ $cat_id ], 'category' );
		$this->post_ids[] = $post_id;

		$gate_id = Content_Gate::create_gate( [ 'title' => 'AND/OR Gate' ] );
		$this->gate_ids[] = $gate_id;
		$rules   = [
			[
				'slug'  => 'category',
				'value' => [ $cat_id ],
			],
			[
				'slug'  => 'newsletters',
				'value' => [ 999999 ],
			], // A list this post can never belong to.
		];

		// AND (default): post fails the newsletters rule -> gate does NOT apply.
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'               => 'AND/OR Gate',
				'priority'            => 0,
				'content_rules'       => $rules,
				'content_rules_match' => 'all',
				'registration'        => [ 'active' => true ],
			]
		);
		$this->reset_restriction_cache();
		$gate_ids = wp_list_pluck( Content_Restriction_Control::get_post_gates( $post_id ), 'id' );
		$this->assertNotContains( $gate_id, $gate_ids, 'AND should not gate a category-only post' );

		// OR: post matches the category rule -> gate applies.
		Content_Gate::update_gate_setting( $gate_id, 'content_rules_match', 'any' );
		$this->reset_restriction_cache();
		$gate_ids = wp_list_pluck( Content_Restriction_Control::get_post_gates( $post_id ), 'id' );
		$this->assertContains( $gate_id, $gate_ids, 'OR should gate a post matching any one rule' );
	}

	/**
	 * Exclusion rules are always-applied carve-outs: in 'any' (OR) mode a post that
	 * matches an inclusion rule is still NOT gated when an exclusion rule covers it.
	 * Without this, OR mode would gate the very content the publisher excluded.
	 */
	public function test_exclusion_rule_carves_out_under_or() {
		$free_cat = self::factory()->category->create( [ 'name' => 'Free' ] );

		// A post that matches the inclusion rule (post_types) and is not excluded.
		$gated_post = self::factory()->post->create();
		$this->post_ids[] = $gated_post;

		// A post that matches the inclusion rule but is carved out by the exclusion.
		$carved_post = self::factory()->post->create();
		wp_set_post_terms( $carved_post, [ $free_cat ], 'category' );
		$this->post_ids[] = $carved_post;

		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Carve-out Gate' ] );
		$this->gate_ids[] = $gate_id;
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'               => 'Carve-out Gate',
				'priority'            => 0,
				'content_rules'       => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
					[
						'slug'      => 'category',
						'value'     => [ $free_cat ],
						'exclusion' => true,
					],
				],
				'content_rules_match' => 'any',
				'registration'        => [ 'active' => true ],
			]
		);

		$this->reset_restriction_cache();
		$gated = wp_list_pluck( Content_Restriction_Control::get_post_gates( $gated_post ), 'id' );
		$this->assertContains( $gate_id, $gated, 'OR should gate a post matching the inclusion rule' );

		$this->reset_restriction_cache();
		$carved = wp_list_pluck( Content_Restriction_Control::get_post_gates( $carved_post ), 'id' );
		$this->assertNotContains( $gate_id, $carved, 'An excluded post is carved out under OR even though it matches the inclusion rule' );

		// "Match all" is unchanged: the exclusion still carves the post out, and a
		// non-excluded post matching the inclusion is still gated.
		Content_Gate::update_gate_setting( $gate_id, 'content_rules_match', 'all' );
		$this->reset_restriction_cache();
		$gated_all = wp_list_pluck( Content_Restriction_Control::get_post_gates( $gated_post ), 'id' );
		$this->assertContains( $gate_id, $gated_all, 'AND should gate a post matching the inclusion rule and not excluded' );
		$this->reset_restriction_cache();
		$carved_all = wp_list_pluck( Content_Restriction_Control::get_post_gates( $carved_post ), 'id' );
		$this->assertNotContains( $gate_id, $carved_all, 'An excluded post is carved out under AND too' );
	}

	/**
	 * A gate's match mode persists and defaults to 'all'.
	 */
	public function test_content_rules_match_persistence() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Match Mode Gate' ] );

		// Defaults to 'all' when never set.
		$gate = Content_Gate::get_gate( $gate_id );
		$this->assertSame( 'all', $gate['content_rules_match'] );

		// Persists via update_gate_settings.
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'               => 'Match Mode Gate',
				'priority'            => 0,
				'content_rules'       => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'content_rules_match' => 'any',
			]
		);
		$this->assertSame( 'any', Content_Gate::get_gate( $gate_id )['content_rules_match'] );

		// Persists via single-setting update.
		Content_Gate::update_gate_setting( $gate_id, 'content_rules_match', 'all' );
		$this->assertSame( 'all', Content_Gate::get_gate( $gate_id )['content_rules_match'] );
	}

	/**
	 * A gate created with a match mode persists it immediately.
	 */
	public function test_create_gate_persists_content_rules_match() {
		$gate_id = Content_Gate::create_gate(
			[
				'title'               => 'Created Match Mode Gate',
				'content_rules_match' => 'any',
			]
		);
		$this->gate_ids[] = $gate_id;

		$this->assertSame( 'any', Content_Gate::get_gate( $gate_id )['content_rules_match'] );
	}

	/**
	 * Updating a gate via a payload that omits content_rules_match must not reset
	 * an existing 'any' (OR) gate back to the 'all' (AND) default.
	 */
	public function test_update_gate_without_match_field_preserves_stored_mode() {
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'OR Gate' ] );
		$this->gate_ids[] = $gate_id;

		// Establish the gate with OR mode.
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'               => 'OR Gate',
				'priority'            => 0,
				'content_rules'       => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'content_rules_match' => 'any',
			]
		);
		$this->assertSame( 'any', Content_Rules::get_gate_content_rules_match( $gate_id ), 'Pre-condition: stored mode is any' );

		// Simulate a REST update that omits the content_rules_match field.
		$raw_payload  = [
			'title'    => 'OR Gate',
			'priority' => 1,
		];
		$sanitized    = Content_Gate_API::sanitize_gate( $raw_payload );
		Content_Gate::update_gate_settings( $gate_id, $sanitized );

		$this->assertSame( 'any', Content_Rules::get_gate_content_rules_match( $gate_id ), 'Stored match mode must not be reset when the field is absent from the update payload' );
	}

	/**
	 * Updating a gate via a payload that omits status must not reset a published
	 * gate to draft (a draft gate stops enforcing).
	 */
	public function test_update_gate_without_status_preserves_stored_status() {
		$gate_id          = Content_Gate::create_gate(
			[
				'title'  => 'Published Gate',
				'status' => 'publish',
			]
		);
		$this->gate_ids[] = $gate_id;
		$this->assertSame( 'publish', get_post_status( $gate_id ), 'Pre-condition: gate is published' );

		// Simulate a REST update that omits the status field.
		$sanitized = Content_Gate_API::sanitize_gate(
			[
				'title'    => 'Published Gate',
				'priority' => 1,
			]
		);
		$this->assertArrayNotHasKey( 'status', $sanitized, 'Missing status must not be injected into the sanitized output' );

		Content_Gate::update_gate_settings( $gate_id, $sanitized );
		$this->assertSame( 'publish', get_post_status( $gate_id ), 'Stored status must not be reset when the field is absent from the update payload' );
	}

	/**
	 * A partial REST update (e.g. title/priority only) must not wipe a published
	 * gate's content rules, registration, or custom access settings (an empty
	 * content_rules set stops the gate from enforcing).
	 */
	public function test_update_gate_without_rules_preserves_stored_rules_and_status() {
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Rules Gate' ] );
		$this->gate_ids[] = $gate_id;

		// Establish the gate as published with content rules.
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'         => 'Rules Gate',
				'priority'      => 0,
				'status'        => 'publish',
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
			]
		);
		$this->assertSame( 'publish', get_post_status( $gate_id ), 'Pre-condition: gate is published' );
		$this->assertNotEmpty( Content_Rules::get_gate_content_rules( $gate_id ), 'Pre-condition: gate has content rules' );

		// Simulate a REST update that only sends title and priority.
		$sanitized = Content_Gate_API::sanitize_gate(
			[
				'title'    => 'Rules Gate',
				'priority' => 1,
			]
		);
		$this->assertArrayNotHasKey( 'content_rules', $sanitized, 'Missing content_rules must not be injected into the sanitized output' );
		$this->assertArrayNotHasKey( 'registration', $sanitized, 'Missing registration must not be injected into the sanitized output' );
		$this->assertArrayNotHasKey( 'custom_access', $sanitized, 'Missing custom_access must not be injected into the sanitized output' );
		$this->assertArrayNotHasKey( 'status', $sanitized, 'Missing status must not be injected into the sanitized output' );

		Content_Gate::update_gate_settings( $gate_id, $sanitized );

		$this->assertNotEmpty( Content_Rules::get_gate_content_rules( $gate_id ), 'Stored content rules must not be wiped when the field is absent from the update payload' );
		$this->assertSame( 'publish', get_post_status( $gate_id ), 'Stored status must not be reset when the field is absent from the update payload' );
	}

	/**
	 * A status-only REST update payload must not clobber the gate's stored
	 * title or priority.
	 */
	public function test_update_gate_status_only_preserves_title_and_priority() {
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Original Title' ] );
		$this->gate_ids[] = $gate_id;

		// Establish the gate as published with a distinct title and priority.
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'    => 'Original Title',
				'priority' => 5,
				'status'   => 'publish',
			]
		);
		$this->assertSame( 'Original Title', get_post( $gate_id )->post_title, 'Pre-condition: gate has the expected title' );
		$this->assertSame( '5', get_post_meta( $gate_id, 'gate_priority', true ), 'Pre-condition: gate has the expected priority' );

		// Simulate a REST update that only sends status.
		$sanitized = Content_Gate_API::sanitize_gate( [ 'status' => 'draft' ] );
		$this->assertSame( [ 'status' => 'draft' ], $sanitized, 'Sanitized output must contain only the explicitly provided status field' );

		Content_Gate::update_gate_settings( $gate_id, $sanitized );

		$this->assertSame( 'Original Title', get_post( $gate_id )->post_title, 'Stored title must not be reset when the field is absent from the update payload' );
		$this->assertSame( '5', get_post_meta( $gate_id, 'gate_priority', true ), 'Stored priority must not be reset when the field is absent from the update payload' );
		$this->assertSame( 'draft', get_post_status( $gate_id ), 'Status must be updated to the explicitly provided value' );
	}

	/**
	 * A sparse nested registration/custom_access update payload (e.g. only
	 * toggling `active`) must not wipe the stored metering, verification, or
	 * access rules for that mode.
	 */
	public function test_update_gate_sparse_nested_settings_preserve_stored_values() {
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Sparse Nested Gate' ] );
		$this->gate_ids[] = $gate_id;

		// Establish the gate with full registration and custom_access settings.
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'         => 'Sparse Nested Gate',
				'priority'      => 0,
				'registration'  => [
					'active'               => true,
					'metering'             => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
					],
					'require_verification' => true,
				],
				'custom_access' => [
					'active'       => true,
					'access_rules' => [
						[
							'slug'  => 'email_domain',
							'value' => 'example.com',
						],
					],
				],
			]
		);

		// Sparse update: only toggle registration.active.
		$sanitized_registration = Content_Gate_API::sanitize_registration( [ 'active' => false ] );
		$this->assertSame( [ 'active' => false ], $sanitized_registration, 'Sanitized registration must contain only the explicitly provided field' );

		Content_Gate::update_gate_settings( $gate_id, [ 'registration' => $sanitized_registration ] );

		$registration = Content_Gate::get_registration_settings( $gate_id );
		$this->assertFalse( $registration['active'], 'Registration active must be updated to the explicitly provided value' );
		$this->assertTrue( $registration['metering']['enabled'], 'Stored registration metering must not be wiped by a sparse update' );
		$this->assertSame( 3, $registration['metering']['count'], 'Stored registration metering count must not be wiped by a sparse update' );
		$this->assertTrue( $registration['require_verification'], 'Stored require_verification must not be wiped by a sparse update' );

		// Sparse update: only toggle custom_access.active.
		$sanitized_custom_access = Content_Gate_API::sanitize_custom_access( [ 'active' => false ] );
		$this->assertSame( [ 'active' => false ], $sanitized_custom_access, 'Sanitized custom_access must contain only the explicitly provided field' );

		Content_Gate::update_gate_settings( $gate_id, [ 'custom_access' => $sanitized_custom_access ] );

		$custom_access = Content_Gate::get_custom_access_settings( $gate_id );
		$this->assertFalse( $custom_access['active'], 'Custom access active must be updated to the explicitly provided value' );
		$this->assertSame( 'email_domain', $custom_access['access_rules'][0][0]['slug'], 'Stored access_rules must not be wiped by a sparse update' );
	}

	/**
	 * A sparse metering update (e.g. only toggling `enabled`) must not wipe
	 * the stored `count`/`period`, since the storage layer's shallow merge
	 * would otherwise replace the whole metering array wholesale.
	 */
	public function test_update_gate_sparse_metering_preserve_stored_values() {
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Sparse Metering Gate' ] );
		$this->gate_ids[] = $gate_id;

		// Establish the gate with full registration and custom_access metering.
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'         => 'Sparse Metering Gate',
				'priority'      => 0,
				'registration'  => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'week',
					],
				],
				'custom_access' => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'week',
					],
				],
			]
		);

		// Sparse update: only toggle registration.metering.enabled.
		$sanitized_registration = Content_Gate_API::sanitize_registration( [ 'metering' => [ 'enabled' => false ] ] );
		$this->assertSame( [ 'metering' => [ 'enabled' => false ] ], $sanitized_registration, 'Sanitized registration metering must contain only the explicitly provided field' );

		Content_Gate::update_gate_settings( $gate_id, [ 'registration' => $sanitized_registration ] );

		$registration = Content_Gate::get_registration_settings( $gate_id );
		$this->assertFalse( $registration['metering']['enabled'], 'Registration metering enabled must be updated to the explicitly provided value' );
		$this->assertSame( 3, $registration['metering']['count'], 'Stored registration metering count must not be wiped by a sparse update' );
		$this->assertSame( 'week', $registration['metering']['period'], 'Stored registration metering period must not be wiped by a sparse update' );

		// Sparse update: only toggle custom_access.metering.enabled.
		$sanitized_custom_access = Content_Gate_API::sanitize_custom_access( [ 'metering' => [ 'enabled' => false ] ] );
		$this->assertSame( [ 'metering' => [ 'enabled' => false ] ], $sanitized_custom_access, 'Sanitized custom_access metering must contain only the explicitly provided field' );

		Content_Gate::update_gate_settings( $gate_id, [ 'custom_access' => $sanitized_custom_access ] );

		$custom_access = Content_Gate::get_custom_access_settings( $gate_id );
		$this->assertFalse( $custom_access['metering']['enabled'], 'Custom access metering enabled must be updated to the explicitly provided value' );
		$this->assertSame( 3, $custom_access['metering']['count'], 'Stored custom_access metering count must not be wiped by a sparse update' );
		$this->assertSame( 'week', $custom_access['metering']['period'], 'Stored custom_access metering period must not be wiped by a sparse update' );
	}

	/**
	 * A negative metering count must be floored at 0 (NPPD-2056). Signed intval()
	 * would persist -1, which Metering::get_registered_settings() reads back through
	 * absint() as 1 free view - silently granting a view to a publisher who asked for
	 * none. The admin UI clamps too; this closes the direct REST-caller path.
	 */
	public function test_sanitize_metering_floors_negative_count() {
		$negative_count = Content_Gate_API::sanitize_metering(
			[
				'enabled' => true,
				'count'   => -1,
				'period'  => 'month',
			]
		);
		$this->assertSame( 0, $negative_count['count'], 'A negative metering count must be floored at 0 rather than persisted as a negative' );

		$explicit_zero = Content_Gate_API::sanitize_metering( [ 'count' => 0 ] );
		$this->assertSame( 0, $explicit_zero['count'], 'An explicitly entered 0 must survive sanitization' );

		$positive_count = Content_Gate_API::sanitize_metering( [ 'count' => 3 ] );
		$this->assertSame( 3, $positive_count['count'], 'A positive metering count must pass through unchanged' );
	}

	/**
	 * Creating a gate must fall back to a default title when the payload
	 * omits one, since sanitize_gate() no longer guarantees a title.
	 */
	public function test_create_gate_without_title_uses_default_title() {
		$gate_id          = Content_Gate::create_gate( [] );
		$this->gate_ids[] = $gate_id;

		$this->assertSame( 'Untitled Content Gate', get_post( $gate_id )->post_title );
	}

	/**
	 * The site-wide default-status option is applied to new-gate payloads that omit
	 * status, without overriding an explicit status, and without affecting direct
	 * PHP callers of create_gate() (e.g. WooCommerce Memberships), which rely on
	 * the 'publish' fallback.
	 */
	public function test_with_default_new_gate_status() {
		Content_Gate::set_default_new_gate_status( 'publish' );

		$defaulted = Content_Gate::with_default_new_gate_status( [ 'title' => 'New Gate' ] );
		$this->assertSame( 'publish', $defaulted['status'], 'Omitted status must be filled from the site-wide default' );

		$explicit = Content_Gate::with_default_new_gate_status(
			[
				'title'  => 'New Gate',
				'status' => 'draft',
			]
		);
		$this->assertSame( 'draft', $explicit['status'], 'Explicit status must not be overridden by the default' );

		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Direct PHP Gate' ] );
		$this->gate_ids[] = $gate_id;
		$this->assertSame( 'publish', get_post_status( $gate_id ), 'Direct create_gate() callers keep the publish fallback regardless of the option' );

		Content_Gate::set_default_new_gate_status( 'draft' );
		$gate_id_2        = Content_Gate::create_gate( [ 'title' => 'Direct PHP Gate 2' ] );
		$this->gate_ids[] = $gate_id_2;
		$this->assertSame( 'publish', get_post_status( $gate_id_2 ), 'Memberships-style callers must not be affected by a draft default' );

		delete_option( Content_Gate::DEFAULT_STATUS_OPTION );
	}

	/**
	 * Gate priority orders overlapping gates, so two gates must never be created with the same
	 * one — the tie would leave an arbitrary gate deciding what a reader sees. Deriving the
	 * priority from the gate count collides as soon as a gate has been deleted from the middle
	 * of the list, since priorities are positions, not a counter.
	 */
	public function test_create_gate_priority_survives_a_mid_list_delete() {
		// The fixture leaves gates at priorities 0..3. Delete one from the middle.
		wp_delete_post( $this->gate_ids[1], true );

		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Gate After Delete' ] );
		$this->gate_ids[] = $gate_id;

		$priorities = wp_list_pluck( Content_Gate::get_gates(), 'priority' );
		$this->assertSame( array_unique( $priorities ), $priorities, 'No two gates share a priority' );
		$this->assertSame( 4, Content_Gate::get_gate( $gate_id )['priority'], 'The new gate goes after the last gate, not at the deleted gate’s position' );
	}

	/**
	 * Premium newsletter gates are prioritized in their own bucket, so a new one must be
	 * numbered against the other newsletter gates — not against however many content gates the
	 * site happens to have.
	 */
	public function test_create_newsletter_gate_priority_uses_the_newsletter_bucket() {
		// The fixture already created four content gates, whose count must not leak in here.
		$first_id  = Content_Gate::create_gate( [ 'title' => 'Newsletter Gate 1' ], Content_Gate::GATE_CPT, true );
		$second_id = Content_Gate::create_gate( [ 'title' => 'Newsletter Gate 2' ], Content_Gate::GATE_CPT, true );

		$this->assertSame( 0, Content_Gate::get_gate( $first_id )['priority'], 'The first newsletter gate starts the bucket at 0' );
		$this->assertSame( 1, Content_Gate::get_gate( $second_id )['priority'], 'The second newsletter gate follows it, rather than tying with it' );
	}

	/**
	 * A duplicate carries over every setting of its source, but is always created
	 * inactive and last in the list — a copy of a live gate silently going live
	 * would change site-wide access behavior.
	 */
	public function test_duplicate_gate_copies_settings() {
		$source_id = $this->gate_ids[2]; // 'Published Gate'.
		Content_Gate::update_gate_settings(
			$source_id,
			[
				'content_rules_match' => 'all',
				'custom_access'       => [
					'active'       => true,
					'metering'     => [
						'enabled' => true,
						'count'   => 5,
						'period'  => 'week',
					],
					'access_rules' => [
						[
							[
								'slug'  => 'subscriptions',
								'value' => [ 123 ],
							],
						],
					],
				],
			]
		);
		$source = Content_Gate::get_gate( $source_id );

		$copy_id = Content_Gate::duplicate_gate( $source_id );
		$this->assertNotWPError( $copy_id, 'Duplicating a valid gate succeeds' );
		$copy = Content_Gate::get_gate( $copy_id );

		$this->assertSame( 'Published Gate copy', $copy['title'] );
		$this->assertSame( 'draft', $copy['status'], 'A copy is always inactive, even when the source is published' );
		$this->assertSame( $source['content_rules'], $copy['content_rules'] );
		$this->assertSame( $source['content_rules_match'], $copy['content_rules_match'] );

		// Layout IDs are deep-copied (asserted in test_duplicate_gate_deep_copies_layouts), so compare everything else.
		unset( $source['registration']['gate_layout_id'], $copy['registration']['gate_layout_id'] );
		unset( $source['custom_access']['gate_layout_id'], $copy['custom_access']['gate_layout_id'] );
		$this->assertSame( $source['registration'], $copy['registration'] );
		$this->assertSame( $source['custom_access'], $copy['custom_access'] );

		// get_gates() returns content gates ordered by priority, so the copy coming last means
		// it was appended rather than sorted in among the existing gates.
		$content_gates = Content_Gate::get_gates();
		$this->assertSame( $copy_id, end( $content_gates )['id'], 'The copy is appended to the end of the gate list' );
		$this->assertGreaterThan( $source['priority'], $copy['priority'], 'The copy sorts after its source' );
	}

	/**
	 * A layout's presentation settings live as meta on the layout post, and they gate how
	 * much of the restricted article a reader can see. Dropping them on the copy would not
	 * just look wrong: an overlay layout revealing no paragraphs would come back as an
	 * inline one revealing the article's first two.
	 */
	public function test_duplicate_gate_copies_layout_settings() {
		$source_id     = $this->gate_ids[2];
		$source        = Content_Gate::get_gate( $source_id );
		$source_layout_id = $source['registration']['gate_layout_id'];

		$layout_settings = [
			'style'              => 'overlay',
			'visible_paragraphs' => 0,
			'overlay_position'   => 'bottom',
			'overlay_size'       => 'large',
			'inline_fade'        => false,
			'use_more_tag'       => false,
		];
		foreach ( $layout_settings as $key => $value ) {
			update_post_meta( $source_layout_id, $key, $value );
		}

		$copy_id   = Content_Gate::duplicate_gate( $source_id );
		$copy      = Content_Gate::get_gate( $copy_id );
		$copy_layout_id = $copy['registration']['gate_layout_id'];

		foreach ( $layout_settings as $key => $value ) {
			$this->assertEquals(
				get_post_meta( $source_layout_id, $key, true ),
				get_post_meta( $copy_layout_id, $key, true ),
				sprintf( 'Layout setting "%s" must carry over to the copy', $key )
			);
		}
	}

	/**
	 * Protected (`_`-prefixed) meta must not carry over to the copy. Keys like `_edit_lock`
	 * are WordPress bookkeeping bound to the source post; copying them would misattribute
	 * that state to the copy. Both copy loops (gate meta and layout meta) skip these keys,
	 * and this pins that so a future refactor can't quietly start copying them through.
	 */
	public function test_duplicate_gate_skips_protected_meta() {
		$source_id        = $this->gate_ids[2];
		$source           = Content_Gate::get_gate( $source_id );
		$source_layout_id = $source['registration']['gate_layout_id'];

		add_post_meta( $source_id, '_private', 'gate-secret' );
		add_post_meta( $source_layout_id, '_private', 'layout-secret' );

		$copy_id = Content_Gate::duplicate_gate( $source_id );
		$this->assertNotWPError( $copy_id );
		$copy = Content_Gate::get_gate( $copy_id );

		$this->assertSame( '', get_post_meta( $copy_id, '_private', true ), 'Protected meta on the gate is not copied' );
		$this->assertSame( '', get_post_meta( $copy['registration']['gate_layout_id'], '_private', true ), 'Protected meta on the layout is not copied' );
	}

	/**
	 * Layouts must be deep-copied. Sharing layout posts between two gates would let
	 * delete_gate_layouts() destroy the surviving gate's reader-facing content.
	 */
	public function test_duplicate_gate_deep_copies_layouts() {
		$source_id = $this->gate_ids[2];
		$source    = Content_Gate::get_gate( $source_id );

		// Customize the source layouts — the publisher's edits are the main thing worth duplicating.
		wp_update_post(
			[
				'ID'           => $source['registration']['gate_layout_id'],
				'post_content' => '<!-- wp:paragraph --><p>Custom registration layout</p><!-- /wp:paragraph -->',
			]
		);
		wp_update_post(
			[
				'ID'           => $source['custom_access']['gate_layout_id'],
				'post_content' => '<!-- wp:paragraph --><p>Custom paid access layout</p><!-- /wp:paragraph -->',
			]
		);

		$copy_id = Content_Gate::duplicate_gate( $source_id );
		$copy    = Content_Gate::get_gate( $copy_id );

		$copy_registration_layout_id  = $copy['registration']['gate_layout_id'];
		$copy_custom_access_layout_id = $copy['custom_access']['gate_layout_id'];

		$this->assertNotEmpty( $copy_registration_layout_id, 'The copy has its own registration layout' );
		$this->assertNotEmpty( $copy_custom_access_layout_id, 'The copy has its own paid access layout' );
		$this->assertNotEquals( $source['registration']['gate_layout_id'], $copy_registration_layout_id, 'Layout posts are not shared between gates' );
		$this->assertNotEquals( $source['custom_access']['gate_layout_id'], $copy_custom_access_layout_id, 'Layout posts are not shared between gates' );

		$this->assertStringContainsString( 'Custom registration layout', get_post( $copy_registration_layout_id )->post_content, 'The customized layout content is carried over' );
		$this->assertStringContainsString( 'Custom paid access layout', get_post( $copy_custom_access_layout_id )->post_content, 'The customized layout content is carried over' );

		// Permanently deleting the source must not take the copy's layouts with it.
		wp_delete_post( $source_id, true );

		$this->assertNotNull( get_post( $copy_registration_layout_id ), "The copy's registration layout survives deletion of the source gate" );
		$this->assertNotNull( get_post( $copy_custom_access_layout_id ), "The copy's paid access layout survives deletion of the source gate" );
	}

	/**
	 * A layout a publisher deliberately emptied must stay empty on the copy — not fall back to
	 * the default "only available to members" content, which the source doesn't show.
	 */
	public function test_duplicate_gate_preserves_empty_layout_content() {
		$source_id        = $this->gate_ids[2];
		$source           = Content_Gate::get_gate( $source_id );
		$source_layout_id = $source['registration']['gate_layout_id'];

		wp_update_post(
			[
				'ID'           => $source_layout_id,
				'post_content' => '',
			]
		);

		$copy_id = Content_Gate::duplicate_gate( $source_id );
		$copy    = Content_Gate::get_gate( $copy_id );

		$this->assertSame( '', get_post( $copy['registration']['gate_layout_id'] )->post_content, 'An intentionally blank layout stays blank on the copy' );
	}

	/**
	 * If a layout can't be created, the half-built copy must not be left behind pointing at
	 * the source's layouts: deleting that copy would then permanently delete the layouts the
	 * source gate is still serving to readers.
	 */
	public function test_duplicate_gate_cleans_up_when_layout_creation_fails() {
		$source_id = $this->gate_ids[2];
		$source    = Content_Gate::get_gate( $source_id );

		$get_layout_ids = function () {
			return get_posts(
				[
					'post_type'      => Content_Gate::GATE_LAYOUT_CPT,
					'post_status'    => 'any',
					'posts_per_page' => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging -- Unbounded queries are acceptable in tests.
					'fields'         => 'ids',
				]
			);
		};
		$layout_ids_before = $get_layout_ids();

		// Fail the *second* layout insert only. That's the branch worth protecting: the copy
		// already owns a registration layout, so the cleanup has a layout of its own to reap.
		$layout_inserts             = 0;
		$fail_second_layout_creation = function ( $maybe_empty, $postarr ) use ( &$layout_inserts ) {
			if ( Content_Gate::GATE_LAYOUT_CPT !== $postarr['post_type'] ) {
				return $maybe_empty;
			}
			++$layout_inserts;
			return $layout_inserts > 1;
		};
		add_filter( 'wp_insert_post_empty_content', $fail_second_layout_creation, 10, 2 );
		$result = Content_Gate::duplicate_gate( $source_id );
		remove_filter( 'wp_insert_post_empty_content', $fail_second_layout_creation, 10 );

		$this->assertWPError( $result, 'Duplication fails when a layout cannot be created' );
		$this->assertSame( 2, $layout_inserts, 'The first layout was created before the second one failed' );

		$gate_titles = wp_list_pluck( Content_Gate::get_gates(), 'title' );
		$this->assertNotContains( 'Published Gate copy', $gate_titles, 'The half-built copy is cleaned up rather than left in the list' );

		// The copy's own layout goes with it — no orphaned layout posts left behind.
		$this->assertEqualsCanonicalizing( $layout_ids_before, $get_layout_ids(), 'No layout posts are added or removed by a failed duplication' );

		// The whole point: the source gate is untouched and still owns its layouts.
		$this->assertNotNull( get_post( $source['registration']['gate_layout_id'] ), "The source's registration layout is untouched" );
		$this->assertNotNull( get_post( $source['custom_access']['gate_layout_id'] ), "The source's paid access layout is untouched" );
	}

	/**
	 * Repeated duplication produces unique, numbered titles.
	 */
	public function test_duplicate_gate_title_uniqueness() {
		$source_id = $this->gate_ids[2];

		$first_copy_id = Content_Gate::duplicate_gate( $source_id );
		$this->assertSame( 'Published Gate copy', get_post( $first_copy_id )->post_title );

		$second_copy_id = Content_Gate::duplicate_gate( $source_id );
		$this->assertSame( 'Published Gate copy 2', get_post( $second_copy_id )->post_title );

		// Duplicating a copy reads as a copy of that copy.
		$copy_of_copy_id = Content_Gate::duplicate_gate( $first_copy_id );
		$this->assertSame( 'Published Gate copy copy', get_post( $copy_of_copy_id )->post_title );
	}

	/**
	 * A gate whose layout post is gone (stale ID) still duplicates, getting a fresh
	 * layout with default content — mirroring create_gate()'s self-healing.
	 */
	public function test_duplicate_gate_missing_layout_falls_back() {
		$source_id = $this->gate_ids[2];
		$source    = Content_Gate::get_gate( $source_id );

		wp_delete_post( $source['registration']['gate_layout_id'], true );

		$copy_id = Content_Gate::duplicate_gate( $source_id );
		$this->assertNotWPError( $copy_id, 'A stale layout ID does not break duplication' );

		$copy = Content_Gate::get_gate( $copy_id );
		$this->assertNotEmpty( $copy['registration']['gate_layout_id'], 'A fresh registration layout is created' );

		$layout = get_post( $copy['registration']['gate_layout_id'] );
		$this->assertNotNull( $layout );
		$this->assertNotEmpty( $layout->post_content, 'The fresh layout gets default content' );
	}

	/**
	 * A premium newsletter gate duplicates into the newsletter bucket: it keeps the
	 * is_newsletter flag and stays out of the content gates list.
	 */
	public function test_duplicate_newsletter_gate() {
		$newsletter_gate_id = Content_Gate::create_gate( [ 'title' => 'Premium Newsletter Gate' ], Content_Gate::GATE_CPT, true );

		$copy_id = Content_Gate::duplicate_gate( $newsletter_gate_id );
		$this->assertNotWPError( $copy_id );

		$this->assertSame( 'Premium Newsletter Gate copy', get_post( $copy_id )->post_title );
		$this->assertNotEmpty( get_post_meta( $copy_id, 'is_newsletter', true ), 'The copy stays a newsletter gate' );

		$newsletter_gate_ids = wp_list_pluck( Content_Gate::get_gates( Content_Gate::GATE_CPT, null, true ), 'id' );
		$this->assertContains( $copy_id, $newsletter_gate_ids, 'The copy is listed with the premium newsletter gates' );

		$content_gate_ids = wp_list_pluck( Content_Gate::get_gates(), 'id' );
		$this->assertNotContains( $copy_id, $content_gate_ids, 'The copy is not listed with the content gates' );

		// get_gates() returns the bucket ordered by priority, so the copy being last means it
		// was appended within the newsletter bucket rather than sorted in among the others.
		$this->assertSame( $copy_id, end( $newsletter_gate_ids ), 'The copy is appended to the end of the newsletter bucket' );
		$this->assertGreaterThan(
			Content_Gate::get_gate( $newsletter_gate_id )['priority'],
			Content_Gate::get_gate( $copy_id )['priority'],
			'The copy sorts after its source'
		);
	}

	/**
	 * A non-gate post ID cannot be duplicated.
	 */
	public function test_duplicate_gate_rejects_non_gate() {
		$this->assertWPError( Content_Gate::duplicate_gate( $this->post_ids[0] ), 'A regular post is not a gate' );
		$this->assertWPError( Content_Gate::duplicate_gate( 999999 ), 'A non-existent post is not a gate' );
	}

	/**
	 * The access control wizard's duplicate route returns the full gate shape the
	 * frontend consumes.
	 */
	public function test_duplicate_gate_endpoint() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$request  = new \WP_REST_Request( 'POST', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/' . $this->gate_ids[2] . '/duplicate' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 'Published Gate copy', $data['title'] );
		$this->assertSame( 'draft', $data['status'] );
		$this->assertArrayHasKey( 'registration', $data );
		$this->assertArrayHasKey( 'custom_access', $data );
		$this->assertArrayHasKey( 'content_rules', $data );
		$this->assertNotEquals( $this->gate_ids[2], $data['id'] );
	}

	/**
	 * Each wizard only duplicates gates from its own bucket: a copy made from the
	 * wrong wizard would be invisible in the list it was created from.
	 */
	public function test_duplicate_gate_endpoint_rejects_cross_wizard_gates() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$newsletter_gate_id = Content_Gate::create_gate( [ 'title' => 'Premium Newsletter Gate' ], Content_Gate::GATE_CPT, true );

		$request  = new \WP_REST_Request( 'POST', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/' . $newsletter_gate_id . '/duplicate' );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 400, $response->get_status(), 'The access control wizard rejects newsletter gates' );

		// The Premium Newsletters wizard bails out of registering its routes when the
		// Newsletters plugin is absent (as it is in this suite), so exercise its
		// callback directly.
		$premium_newsletters_wizard = \Newspack\Wizards::get_wizard( 'premium-newsletters' );

		$content_gate_request = new \WP_REST_Request( 'POST', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-premium-newsletters/' . $this->gate_ids[2] . '/duplicate' );
		// Where the server puts a route's captures when it dispatches, and where the
		// handlers read the gate ID from — a body parameter must not name the gate.
		$content_gate_request->set_url_params( [ 'id' => $this->gate_ids[2] ] );
		$rejection = $premium_newsletters_wizard->api_duplicate_gate( $content_gate_request );
		$this->assertWPError( $rejection, 'The premium newsletters wizard rejects content gates' );
		$this->assertSame( 400, $rejection->get_error_data()['status'] );

		$newsletter_request = new \WP_REST_Request( 'POST', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-premium-newsletters/' . $newsletter_gate_id . '/duplicate' );
		$newsletter_request->set_url_params( [ 'id' => $newsletter_gate_id ] );
		$success = $premium_newsletters_wizard->api_duplicate_gate( $newsletter_request );
		$this->assertNotWPError( $success );
		$this->assertSame( 'Premium Newsletter Gate copy', $success->get_data()['title'] );
	}

	/**
	 * Drive a restricted render of $post_id and return the rendered content.
	 *
	 * Mirrors a front-end request: the gate populates its per-post state on
	 * 'the_post', then the theme runs the post through 'the_content'.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string
	 */
	private function render_restricted_post( $post_id ) {
		$this->reset_restriction_cache();
		$this->reset_gate_render_state();
		$this->go_to( get_permalink( $post_id ) );

		global $wp_query;
		Content_Gate::restrict_post( get_post( $post_id ), $wp_query );

		return apply_filters( 'the_content', get_post( $post_id )->post_content );
	}

	/**
	 * Set up a published gate restricting all posts to registered readers, with an
	 * inline layout, and return a logged-out reader on a post with three paragraphs.
	 *
	 * @return int Post ID.
	 */
	private function set_up_restricted_post_for_content_filters() {
		$gate = Content_Gate::get_gate( $this->gate_ids[2] );
		update_post_meta( $gate['registration']['gate_layout_id'], 'style', 'inline' );
		update_post_meta( $gate['registration']['gate_layout_id'], 'visible_paragraphs', 2 );
		update_post_meta( $gate['registration']['gate_layout_id'], 'use_more_tag', false );

		Content_Rules::update_gate_content_rules(
			$this->gate_ids[2],
			[
				[
					'slug'  => 'post_types',
					'value' => [ 'post' ],
				],
			]
		);

		wp_set_current_user( 0 );

		$post_id = $this->factory->post->create(
			[
				'post_content' => '<p>Visible paragraph.</p><p>PARTNER_EMBED</p><p>Hidden paragraph.</p>',
			]
		);
		$this->post_ids[] = $post_id;

		return $post_id;
	}

	/**
	 * A third-party integration filtering 'the_content' must see the teaser, and its
	 * changes must survive into the rendered page.
	 *
	 * Partner plugins gate their own embeds this way — the Everlit audio player is
	 * the known case, restricting its iframe at priority 999999 after asking us
	 * whether the post is restricted. Woo Memberships substituted restricted content
	 * at priority 999, so those callbacks ran last and their output was rendered.
	 * Returning the full post to them and then discarding the filtered result would
	 * leave the partner's embed ungated on exactly the posts that are paywalled.
	 */
	public function test_third_party_content_filters_apply_to_restricted_teaser() {
		$post_id = $this->set_up_restricted_post_for_content_filters();

		// The literal priority the Everlit integration registers at, so that raising
		// RESTRICTION_PRIORITY past it fails this test instead of silently
		// reintroducing the bug.
		$partner_priority = 999999;
		$partner_filter   = function ( $content ) {
			return str_replace( 'PARTNER_EMBED', 'PARTNER_EMBED_GATED', $content );
		};
		add_filter( 'the_content', $partner_filter, $partner_priority );
		$rendered = $this->render_restricted_post( $post_id );
		remove_filter( 'the_content', $partner_filter, $partner_priority );

		$this->assertLessThan( $partner_priority, Content_Gate::RESTRICTION_PRIORITY, 'The teaser must be substituted before partner gating filters run' );
		$this->assertStringContainsString( 'PARTNER_EMBED_GATED', $rendered, "A later 'the_content' filter should see the teaser and its output should be rendered" );
		$this->assertStringNotContainsString( '<p>PARTNER_EMBED</p>', $rendered, 'The unfiltered embed should not survive into the page' );
		$this->assertStringContainsString( 'newspack-content-gate__inline-gate', $rendered, 'The gate should still be appended' );
		$this->assertStringNotContainsString( 'Hidden paragraph', $rendered, 'Content past the teaser should stay restricted' );
	}

	/**
	 * A later filter that runs 'the_content' itself must not consume the outer
	 * pass's state and leave the outer pass discarding everything downstream of it.
	 */
	public function test_nested_content_filtering_still_renders_partner_output() {
		$post_id = $this->set_up_restricted_post_for_content_filters();

		$nested         = false;
		$nested_output  = '';
		$nesting_filter = function ( $content ) use ( &$nested, &$nested_output ) {
			// A filter that renders some other content through the same chain, as
			// related-post and summary integrations do. Guarded so it nests once,
			// the way such a filter guards against re-entering itself.
			if ( ! $nested ) {
				$nested        = true;
				$nested_output = apply_filters( 'the_content', 'UNRELATED' );
			}
			return $content;
		};
		$partner_filter = function ( $content ) {
			return str_replace( 'PARTNER_EMBED', 'PARTNER_EMBED_GATED', $content );
		};
		add_filter( 'the_content', $nesting_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		add_filter( 'the_content', $partner_filter, 999999 );
		$rendered = $this->render_restricted_post( $post_id );
		remove_filter( 'the_content', $nesting_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		remove_filter( 'the_content', $partner_filter, 999999 );

		// Both callbacks key off the post being rendered, not the string in hand, so
		// a bare string run through 'the_content' while the global post is still the
		// restricted one comes back as that post's teaser and gate. Swallowing it is
		// the long-standing behavior, and the point of the assertions below is that
		// the inner pass resolves on its own terms rather than by borrowing — or
		// stranding — the outer one's.
		$this->assertStringNotContainsString( 'UNRELATED', $nested_output, "A nested pass on the restricted post's own render is answered with the teaser" );
		$this->assertSame( 1, substr_count( $nested_output, 'newspack-content-gate__inline-gate' ), 'The nested pass should close with its own gate' );

		$this->assertStringContainsString( 'PARTNER_EMBED_GATED', $rendered, 'Partner filtering should survive a nested content pass' );
		$this->assertSame( 1, substr_count( $rendered, 'newspack-content-gate__inline-gate' ), 'The gate should be appended exactly once' );
		$this->assertStringNotContainsString( 'Hidden paragraph', $rendered, 'Content past the teaser should stay restricted' );
	}

	/**
	 * A later filter that renders a *different*, unrestricted post through
	 * 'the_content' must not consume the restricted post's pending substitution.
	 *
	 * That inner pass never substitutes anything, so if it closed the outer one it
	 * would both stamp this post's gate onto unrelated content and leave the outer
	 * pass discarding the partner filtering.
	 */
	public function test_nested_render_of_another_post_does_not_consume_the_substitution() {
		$post_id = $this->set_up_restricted_post_for_content_filters();

		$other_id = $this->factory->post->create(
			[
				'post_content'  => '<p>Unrelated post body.</p>',
				'post_category' => [],
			]
		);
		$this->post_ids[] = $other_id;

		$nested_output  = '';
		$nested         = false;
		$nesting_filter = function ( $content ) use ( &$nested, &$nested_output, $other_id ) {
			if ( ! $nested ) {
				$nested = true;
				global $post;
				$outer = $post;
				$post  = get_post( $other_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				setup_postdata( $post );
				$nested_output = apply_filters( 'the_content', get_post( $other_id )->post_content );
				wp_reset_postdata();
				$post = $outer; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			return $content;
		};
		$partner_filter = function ( $content ) {
			return str_replace( 'PARTNER_EMBED', 'PARTNER_EMBED_GATED', $content );
		};
		add_filter( 'the_content', $nesting_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		add_filter( 'the_content', $partner_filter, 999999 );
		$rendered = $this->render_restricted_post( $post_id );
		remove_filter( 'the_content', $nesting_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		remove_filter( 'the_content', $partner_filter, 999999 );

		$this->assertStringNotContainsString( 'newspack-content-gate__inline-gate', $nested_output, "The unrestricted post's render should not receive the restricted post's gate" );
		$this->assertStringContainsString( 'PARTNER_EMBED_GATED', $rendered, 'Partner filtering should survive a nested render of another post' );
		$this->assertSame( 1, substr_count( $rendered, 'newspack-content-gate__inline-gate' ), 'The gate should be appended exactly once' );
	}

	/**
	 * Rendering the same restricted post twice in one request must not accumulate
	 * gates or leave state behind that changes the second result.
	 */
	public function test_repeated_content_filtering_appends_gate_once_each_pass() {
		$post_id = $this->set_up_restricted_post_for_content_filters();

		$first  = $this->render_restricted_post( $post_id );
		$second = apply_filters( 'the_content', get_post( $post_id )->post_content );

		$this->assertSame( 1, substr_count( $first, 'newspack-content-gate__inline-gate' ), 'The first pass should append exactly one gate' );
		$this->assertSame( 1, substr_count( $second, 'newspack-content-gate__inline-gate' ), 'The second pass should append exactly one gate' );
		$this->assertStringNotContainsString( 'Hidden paragraph', $second, 'Content past the teaser should stay restricted on repeat passes' );
	}

	/**
	 * The gate HTML is appended after every other content filter has run, so a
	 * third-party callback cannot rewrite the gate markup itself.
	 */
	public function test_gate_html_is_not_exposed_to_third_party_content_filters() {
		$post_id = $this->set_up_restricted_post_for_content_filters();

		$seen = '';
		$spy  = function ( $content ) use ( &$seen ) {
			$seen = $content;
			return $content;
		};
		add_filter( 'the_content', $spy, Content_Gate::RESTRICTION_PRIORITY + 1 );
		$rendered = $this->render_restricted_post( $post_id );
		remove_filter( 'the_content', $spy, Content_Gate::RESTRICTION_PRIORITY + 1 );

		$this->assertStringContainsString( 'Visible paragraph', $seen, 'The teaser should be handed to later content filters' );
		$this->assertStringNotContainsString( 'newspack-content-gate__inline-gate', $seen, 'The gate markup should not be handed to later content filters' );
		$this->assertStringContainsString( 'newspack-content-gate__inline-gate', $rendered, 'The gate should still be present in the rendered output' );
	}

	/**
	 * If the teaser substitution does not run — another plugin removing the filter
	 * is the realistic case — the restricted post must not be published anyway.
	 */
	public function test_restricted_content_falls_back_when_teaser_substitution_is_removed() {
		$post_id = $this->set_up_restricted_post_for_content_filters();

		// Stand in for a filter that hands back content of its own once the
		// substitution is gone. It must not reach the page with a gate stuck on it.
		$leak_filter = function () {
			return '<p>MUST_NOT_LEAK Hidden paragraph.</p>';
		};
		remove_filter( 'the_content', [ Content_Gate::class, 'replace_restricted_content' ], Content_Gate::RESTRICTION_PRIORITY );
		add_filter( 'the_content', $leak_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		$rendered = $this->render_restricted_post( $post_id );
		remove_filter( 'the_content', $leak_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		add_filter( 'the_content', [ Content_Gate::class, 'replace_restricted_content' ], Content_Gate::RESTRICTION_PRIORITY );

		$this->assertStringNotContainsString( 'MUST_NOT_LEAK', $rendered, 'Content in hand must not be published when the substitution did not run' );
		$this->assertStringNotContainsString( 'Hidden paragraph', $rendered, 'The restricted content must not be rendered' );
		$this->assertStringContainsString( 'Visible paragraph', $rendered, 'The teaser should still be rendered' );
		$this->assertSame( 1, substr_count( $rendered, 'newspack-content-gate__inline-gate' ), 'The gate should be rendered exactly once' );
	}

	/**
	 * Drive a restricted render that a 'the_content' callback aborts by throwing,
	 * leaving the substitution's bookkeeping open the way a partner filter blowing
	 * up mid-pass, with the exception caught upstream, would.
	 *
	 * @param int $post_id Post ID.
	 */
	private function abort_restricted_render( $post_id ) {
		// DomainException rather than a RuntimeException: PHPUnit's own failure
		// exceptions extend RuntimeException, and catching those here would swallow
		// a failing assertion.
		$throwing_filter = function () {
			throw new \DomainException( 'A partner filter blew up mid-render.' );
		};

		// Core pops the hook off $wp_current_filter only on the way out, so the
		// exception leaves the stack a level deep. Restore it, both to keep the
		// dirty stack out of what follows and because the harder case is the one
		// where later passes run at the same nesting depth the aborted pass did,
		// and so can actually reach what it left behind.
		$filter_stack = $GLOBALS['wp_current_filter'];
		$caught       = null;
		add_filter( 'the_content', $throwing_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		try {
			$this->render_restricted_post( $post_id );
		} catch ( \DomainException $e ) {
			$caught = $e;
		}
		remove_filter( 'the_content', $throwing_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		$GLOBALS['wp_current_filter'] = $filter_stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertNotNull( $caught, 'The throwing filter should have aborted the pass' );
	}

	/**
	 * A 'the_content' callback that throws between the teaser substitution and the
	 * gate append leaves the substitution's bookkeeping open — core unwinds the
	 * filter without running the rest of the chain. Nothing left behind may reach a
	 * later pass, since an entry read by a pass that did not substitute would put
	 * the gate on the unrestricted body in hand.
	 */
	public function test_content_filter_exception_leaves_nothing_that_corrupts_later_renders() {
		$post_id = $this->set_up_restricted_post_for_content_filters();
		$this->abort_restricted_render( $post_id );

		// A pass where the substitution did not run holds a body of someone else's
		// making. Taking the aborted pass's entry for its own would stamp the gate
		// onto that body and publish it.
		$leak_filter = function () {
			return '<p>MUST_NOT_LEAK Hidden paragraph.</p>';
		};
		remove_filter( 'the_content', [ Content_Gate::class, 'replace_restricted_content' ], Content_Gate::RESTRICTION_PRIORITY );
		add_filter( 'the_content', $leak_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		$without_substitution = apply_filters( 'the_content', get_post( $post_id )->post_content );
		remove_filter( 'the_content', $leak_filter, Content_Gate::RESTRICTION_PRIORITY + 1 );
		add_filter( 'the_content', [ Content_Gate::class, 'replace_restricted_content' ], Content_Gate::RESTRICTION_PRIORITY );

		$this->assertStringNotContainsString( 'MUST_NOT_LEAK', $without_substitution, 'A pass that did not substitute must not be gated as if it had' );
		$this->assertStringNotContainsString( 'Hidden paragraph', $without_substitution, 'The restricted content must not be published after an aborted pass' );
		$this->assertSame( 1, substr_count( $without_substitution, 'newspack-content-gate__inline-gate' ), 'The gate should be rendered exactly once' );

		$rendered = apply_filters( 'the_content', get_post( $post_id )->post_content );

		$this->assertStringContainsString( 'Visible paragraph', $rendered, 'A later render should still produce the teaser' );
		$this->assertStringNotContainsString( 'Hidden paragraph', $rendered, 'A later render should still restrict the content' );
		$this->assertSame( 1, substr_count( $rendered, 'newspack-content-gate__inline-gate' ), 'A later render should append exactly one gate' );
		$this->assertSame( [], $this->get_content_gate_property( 'pending_gates' ), 'A completed pass should leave no substitution open' );
	}

	/**
	 * What an aborted pass leaves behind must not reach a post that is not
	 * restricted at all: the next pass at that nesting depth claims the bookkeeping
	 * on its way in, before anything can be read as its own.
	 */
	public function test_aborted_pass_does_not_gate_a_later_unrestricted_render() {
		$post_id = $this->set_up_restricted_post_for_content_filters();
		$this->abort_restricted_render( $post_id );

		$unrestricted_id  = $this->factory->post->create(
			[
				'post_content'  => '<p>Unrelated post body.</p>',
				'post_category' => [],
			]
		);
		$this->post_ids[] = $unrestricted_id;

		global $post;
		$post = get_post( $unrestricted_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );
		$rendered = apply_filters( 'the_content', get_post( $unrestricted_id )->post_content );
		wp_reset_postdata();

		$this->assertStringContainsString( 'Unrelated post body', $rendered, 'An unrestricted post should render its own content' );
		$this->assertStringNotContainsString( 'newspack-content-gate__inline-gate', $rendered, 'An unrestricted post must not be gated by what an aborted pass left behind' );
	}

	/**
	 * A premium newsletter gate that has never had its list settings saved follows the
	 * site's own sign-up setting and keeps the lists visible, which is how every gate
	 * behaved before the settings existed.
	 */
	public function test_newsletter_gate_defaults_to_following_site_auto_signup() {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'N' ], Content_Gate::GATE_CPT, true );
		$this->assertNotWPError( $gate_id );

		$gate = Content_Gate::get_gate( $gate_id );

		$this->assertSame( 'default', $gate['auto_signup'] );
		$this->assertFalse( $gate['hide_lists'] );
	}

	/**
	 * Creating a newsletter gate with list settings stores them.
	 */
	public function test_create_newsletter_gate_persists_list_settings() {
		$gate_id = Content_Gate::create_gate(
			[
				'title'       => 'N',
				'auto_signup' => 'on',
				'hide_lists'  => true,
			],
			Content_Gate::GATE_CPT,
			true
		);
		$this->assertNotWPError( $gate_id );

		$gate = Content_Gate::get_gate( $gate_id );

		$this->assertSame( 'on', $gate['auto_signup'] );
		$this->assertTrue( $gate['hide_lists'] );
	}

	/**
	 * A save that does not name the list settings leaves them as they were, so renaming a
	 * gate cannot quietly switch its sign-up behavior back to the default.
	 */
	public function test_update_newsletter_gate_without_list_settings_preserves_them() {
		$gate_id = Content_Gate::create_gate(
			[
				'title'       => 'N',
				'auto_signup' => 'on',
				'hide_lists'  => true,
			],
			Content_Gate::GATE_CPT,
			true
		);

		Content_Gate::update_gate_settings( $gate_id, [ 'title' => 'X' ] );
		$gate = Content_Gate::get_gate( $gate_id );

		$this->assertSame( 'X', $gate['title'] );
		$this->assertSame( 'on', $gate['auto_signup'] );
		$this->assertTrue( $gate['hide_lists'] );
	}

	/**
	 * A value outside the three modes is ignored rather than stored, so a bad payload
	 * cannot leave a gate in a mode nothing knows how to read.
	 */
	public function test_update_newsletter_gate_ignores_an_invalid_auto_signup() {
		$gate_id = Content_Gate::create_gate(
			[
				'title'       => 'N',
				'auto_signup' => 'off',
			],
			Content_Gate::GATE_CPT,
			true
		);

		Content_Gate::update_gate_settings( $gate_id, [ 'auto_signup' => 'yes' ] );

		$this->assertSame( 'off', Content_Gate::get_gate( $gate_id )['auto_signup'] );
	}

	/**
	 * The list settings belong to premium newsletter gates only. A content gate neither
	 * reports them nor stores them, even when a payload carries them.
	 */
	public function test_content_gate_ignores_list_settings() {
		$gate_id = Content_Gate::create_gate(
			[
				'title'       => 'C',
				'auto_signup' => 'on',
				'hide_lists'  => true,
			]
		);
		$this->assertNotWPError( $gate_id );

		$gate = Content_Gate::get_gate( $gate_id );

		$this->assertArrayNotHasKey( 'auto_signup', $gate );
		$this->assertArrayNotHasKey( 'hide_lists', $gate );
		$this->assertSame( '', get_post_meta( $gate_id, 'auto_signup', true ) );
		$this->assertSame( '', get_post_meta( $gate_id, 'hide_lists', true ) );

		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'auto_signup' => 'off',
				'hide_lists'  => true,
			]
		);

		$this->assertSame( '', get_post_meta( $gate_id, 'auto_signup', true ), 'An update does not store the settings on a content gate either' );
		$this->assertSame( '', get_post_meta( $gate_id, 'hide_lists', true ) );
	}

	/**
	 * A duplicated newsletter gate behaves like its source for sign-up and list visibility.
	 */
	public function test_duplicate_newsletter_gate_copies_list_settings() {
		$source_id = Content_Gate::create_gate(
			[
				'title'       => 'N',
				'auto_signup' => 'off',
				'hide_lists'  => true,
			],
			Content_Gate::GATE_CPT,
			true
		);
		$this->assertNotWPError( $source_id );

		$copy_id = Content_Gate::duplicate_gate( $source_id );
		$this->assertNotWPError( $copy_id );
		$copy = Content_Gate::get_gate( $copy_id );

		$this->assertSame( 'off', $copy['auto_signup'] );
		$this->assertTrue( $copy['hide_lists'] );
	}

	/**
	 * A gate has no archive rules until some are saved.
	 */
	public function test_get_gate_includes_empty_archive_rules_by_default() {
		$gate = Content_Gate::get_gate( $this->gate_ids[0] );
		$this->assertArrayHasKey( 'archive_rules', $gate );
		$this->assertSame( [], $gate['archive_rules'] );
	}

	/**
	 * Archive rules survive a save and a read.
	 */
	public function test_update_gate_settings_persists_archive_rules() {
		$rules = [
			[
				'slug'  => 'post_type_archives',
				'value' => [ 'newspack_collection' ],
			],
		];
		Content_Gate::update_gate_settings( $this->gate_ids[0], [ 'archive_rules' => $rules ] );
		$this->assertSame( $rules, Content_Gate::get_gate( $this->gate_ids[0] )['archive_rules'] );

		$created = Content_Gate::create_gate(
			[
				'title'         => 'Archive Gate',
				'archive_rules' => $rules,
			]
		);
		$this->gate_ids[] = $created;
		$this->assertSame( $rules, Content_Gate::get_gate( $created )['archive_rules'] );
	}

	/**
	 * An unknown archive rule slug fails the save.
	 */
	public function test_sanitize_archive_rules_rejects_unknown_slug() {
		$result = Content_Gate_API::sanitize_archive_rules(
			[
				[
					'slug'  => 'category',
					'value' => [ 'news' ],
				],
			]
		);
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_archive_rule_slug', $result->get_error_code() );

		$result = Content_Gate_API::sanitize_archive_rules( 'nope' );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_archive_rule', $result->get_error_code() );
	}

	/**
	 * A post type that isn't offered right now is still kept.
	 */
	public function test_sanitize_archive_rules_keeps_values_not_offered() {
		$result = Content_Gate_API::sanitize_archive_rules(
			[
				[
					'slug'  => 'post_type_archives',
					'value' => [ 'newspack_collection', '' ],
				],
			]
		);
		$this->assertSame(
			[
				[
					'slug'  => 'post_type_archives',
					'value' => [ 'newspack_collection' ],
				],
			],
			$result
		);
	}

	/**
	 * A caller who can't manage gates gets no archive rule error from sanitizing.
	 */
	public function test_sanitize_gate_hides_archive_rule_errors_from_non_managers() {
		$gate = [
			'archive_rules' => [
				[
					'slug'  => 'bogus',
					'value' => [ 'x' ],
				],
			],
		];

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'subscriber' ] ) );
		$sanitized = Content_Gate_API::sanitize_gate( $gate );
		$this->assertNotWPError( $sanitized );
		$this->assertArrayNotHasKey( 'archive_rules', $sanitized );

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertWPError( Content_Gate_API::sanitize_gate( $gate ) );
	}

	/**
	 * Only registered post types with an archive page are offered.
	 */
	public function test_available_archive_post_types_requires_has_archive() {
		register_post_type(
			'np_archive_cpt',
			[
				'public'      => true,
				'has_archive' => true,
				'labels'      => [ 'name' => 'Archive CPT' ],
			]
		);
		$filter = function () {
			return [ 'post', 'np_archive_cpt', 'np_unregistered' ];
		};
		add_filter( 'newspack_content_gate_supported_archive_post_types', $filter );

		$this->assertSame(
			[
				[
					'value' => 'np_archive_cpt',
					'label' => 'Archive CPT',
				],
			],
			Content_Restriction_Control::get_available_archive_post_types()
		);

		remove_filter( 'newspack_content_gate_supported_archive_post_types', $filter );
		unregister_post_type( 'np_archive_cpt' );
	}

	/**
	 * A gate covers an archive only when its rule names a post type that is offered right now.
	 */
	public function test_gate_matches_archive_only_for_offered_post_types() {
		register_post_type(
			'np_archive_cpt',
			[
				'public'      => true,
				'has_archive' => true,
				'labels'      => [ 'name' => 'Archive CPT' ],
			]
		);
		$filter = function () {
			return [ 'post', 'np_archive_cpt' ];
		};
		add_filter( 'newspack_content_gate_supported_archive_post_types', $filter );

		$this->assertTrue(
			Content_Rules::gate_matches_archive(
				[
					[
						'slug'  => 'post_type_archives',
						'value' => [ 'np_archive_cpt' ],
					],
				],
				[ 'np_archive_cpt' ]
			)
		);
		// "post" has no archive page of its own, so it isn't offered and doesn't match.
		$this->assertFalse(
			Content_Rules::gate_matches_archive(
				[
					[
						'slug'  => 'post_type_archives',
						'value' => [ 'post' ],
					],
				],
				[ 'post' ]
			)
		);

		remove_filter( 'newspack_content_gate_supported_archive_post_types', $filter );
		unregister_post_type( 'np_archive_cpt' );
	}

	/**
	 * A gate with archive rules and no content rules restricts no posts, not even those
	 * of the post type its archive rule names. The editor saves archive-only gates, so archive
	 * values must never feed post matching.
	 */
	public function test_gate_with_only_archive_rules_matches_no_posts() {
		register_post_type(
			'np_archive_cpt',
			[
				'public'       => true,
				'show_in_rest' => true,
				'has_archive'  => true,
				'labels'       => [ 'name' => 'Archive CPT' ],
			]
		);
		$filter = function () {
			return [ 'np_archive_cpt' ];
		};
		add_filter( 'newspack_content_gate_supported_archive_post_types', $filter );
		$archive_post_id = $this->factory->post->create( [ 'post_type' => 'np_archive_cpt' ] );

		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Archive Only' ] );
		$this->gate_ids[] = $gate_id;
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'         => 'Archive Only',
				'status'        => 'publish',
				'content_rules' => [],
				'archive_rules' => [
					[
						'slug'  => 'post_type_archives',
						'value' => [ 'np_archive_cpt' ],
					],
				],
				'registration'  => [
					'active'               => true,
					'require_verification' => false,
				],
			]
		);
		$this->reset_restriction_cache();
		foreach ( [ $this->post_ids[0], $archive_post_id ] as $post_id ) {
			$ids = wp_list_pluck( Content_Restriction_Control::get_post_gates( $post_id ), 'id' );
			$this->assertNotContains( $gate_id, $ids );
		}

		remove_filter( 'newspack_content_gate_supported_archive_post_types', $filter );
		unregister_post_type( 'np_archive_cpt' );
	}
}
