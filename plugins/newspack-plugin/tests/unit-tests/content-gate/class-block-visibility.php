<?php
/**
 * Tests for Block_Visibility class.
 *
 * @package Newspack\Tests
 * @group Block_Visibility
 */

use Newspack\Block_Visibility;

/**
 * Block_Visibility test case.
 */
class Newspack_Test_Block_Visibility extends WP_UnitTestCase {

	/**
	 * Test user ID.
	 *
	 * @var int
	 */
	private $test_user_id;

	/**
	 * Set up test environment.
	 */
	public function set_up() {
		parent::set_up();
		$this->test_user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );

		// Register a simple test rule: passes only for our test user.
		// Guard against duplicate registration: Access_Rules::$rules is static and
		// persists across test methods within the same PHP process.
		$registered = \Newspack\Access_Rules::get_registered_rules();
		if ( ! isset( $registered['test_rule'] ) ) {
			\Newspack\Access_Rules::register_rule(
				[
					'id'       => 'test_rule',
					'name'     => 'Test Rule',
					'callback' => function( $user_id, $value ) {
						return intval( $user_id ) === intval( $value );
					},
				]
			);
		}
	}

	/**
	 * Tear down test environment.
	 */
	public function tear_down() {
		Block_Visibility::reset_cache_for_tests();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Test that the Block_Visibility class exists.
	 */
	public function test_class_exists() {
		$this->assertTrue( class_exists( 'Newspack\Block_Visibility' ) );
	}

	/**
	 * Test that the render_block filter is registered.
	 */
	public function test_render_block_filter_registered() {
		$this->assertNotFalse(
			has_filter( 'render_block', [ 'Newspack\Block_Visibility', 'filter_render_block' ] )
		);
	}

	/**
	 * Test that the enqueue_block_editor_assets action is registered.
	 */
	public function test_enqueue_block_editor_assets_action_registered() {
		$this->assertNotFalse(
			has_action( 'enqueue_block_editor_assets', [ 'Newspack\Block_Visibility', 'enqueue_block_editor_assets' ] )
		);
	}

	/**
	 * The enqueue gate checks Block_Visibility::CONFIGURE_CAPABILITY.
	 *
	 * The panel's institution picker is filled from the institution REST route, so a role shown the
	 * panel but refused the route gets an empty picker with nothing failing
	 * (NPPM-3128). The route's read gate is defined as this constant, so checking
	 * it here keeps the two on one capability. Records the capability the gate
	 * asks for rather than comparing values, so it fails on any change to what the
	 * gate checks, and it needs no built asset: the capability check runs before
	 * the asset lookup.
	 */
	public function test_enqueue_gate_checks_the_configure_capability() {
		// A user without the capability, so the gate returns before anything else
		// asks for one.
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'author' ] ) );

		$checked = [];
		$record  = function ( $allcaps, $caps, $args ) use ( &$checked ) {
			$checked[] = $args[0];
			return $allcaps;
		};
		add_filter( 'user_has_cap', $record, 10, 3 );
		try {
			Block_Visibility::enqueue_block_editor_assets();
		} finally {
			remove_filter( 'user_has_cap', $record, 10 );
		}

		$this->assertSame( [ Block_Visibility::CONFIGURE_CAPABILITY ], $checked );
	}

	/**
	 * The panel loads for exactly the roles the institution route lets read names.
	 *
	 * Runs the whole enqueue per built-in role, so it also catches a later guard
	 * that hides the panel from a role the route admits. Skips without a built
	 * asset, which is the case in CI; the test above covers the capability check
	 * there.
	 */
	public function test_panel_loads_for_exactly_the_institution_read_tier() {
		// The enqueue also bails when the built asset is absent, which would make the
		// negative assertions pass without proving anything.
		if ( ! file_exists( dirname( NEWSPACK_PLUGIN_FILE ) . '/dist/content-gate-block-visibility.asset.php' ) ) {
			$this->markTestSkipped( 'dist/content-gate-block-visibility.asset.php is not built; the enqueue gate cannot be exercised.' );
		}

		// The enqueue bails when no post is in context (Site Editor, widget screens).
		$GLOBALS['post'] = get_post( $this->factory->post->create() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$expected = [
			'administrator' => true,
			'editor'        => true,
			'author'        => false,
			'contributor'   => false,
			'subscriber'    => false,
		];
		try {
			foreach ( $expected as $role => $loads ) {
				$user_id = $this->factory->user->create( [ 'role' => $role ] );
				wp_set_current_user( $user_id );
				wp_dequeue_script( 'newspack-content-gate-block-visibility' );

				Block_Visibility::enqueue_block_editor_assets();

				$this->assertSame( $loads, wp_script_is( 'newspack-content-gate-block-visibility', 'enqueued' ), "Panel for the $role role." );
				$this->assertSame(
					user_can( $user_id, \Newspack\Institution_REST_Controller::READ_CAPABILITY ),
					$loads,
					"The $role role must be shown the panel exactly when it may read institution names."
				);
			}
		} finally {
			unset( $GLOBALS['post'] );
		}
	}

	/**
	 * Test that the register_block_type_args filter is registered.
	 */
	public function test_register_block_type_args_filter_registered() {
		$this->assertNotFalse(
			has_filter( 'register_block_type_args', [ 'Newspack\Block_Visibility', 'register_block_type_args' ] )
		);
	}

	/**
	 * Helper to build a mock block array.
	 *
	 * @param string $name  Block name.
	 * @param array  $attrs Block attributes.
	 * @return array
	 */
	private function make_block( $name, $attrs = [] ) {
		return [
			'blockName' => $name,
			'attrs'     => $attrs,
			'innerHTML' => '<div>content</div>',
		];
	}

	/**
	 * Test that non-target blocks pass through unchanged.
	 */
	public function test_non_target_block_passes_through() {
		$result = Block_Visibility::filter_render_block( '<p>hello</p>', $this->make_block( 'core/paragraph' ) );
		$this->assertSame( '<p>hello</p>', $result );
	}

	/**
	 * Test that a target block with no attrs passes through unchanged.
	 */
	public function test_target_block_with_no_rules_passes_through() {
		$result = Block_Visibility::filter_render_block( '<div>hi</div>', $this->make_block( 'core/group', [] ) );
		$this->assertSame( '<div>hi</div>', $result );
	}

	/**
	 * Test that a target block with an empty rules object passes through unchanged.
	 */
	public function test_target_block_with_empty_rules_object_passes_through() {
		$result = Block_Visibility::filter_render_block(
			'<div>hi</div>',
			$this->make_block( 'core/group', [ 'newspackAccessControlRules' => [] ] )
		);
		$this->assertSame( '<div>hi</div>', $result );
	}

	/**
	 * Test that a target block with only inactive rules passes through unchanged.
	 */
	public function test_target_block_with_inactive_rules_passes_through() {
		$result = Block_Visibility::filter_render_block(
			'<div>hi</div>',
			$this->make_block(
				'core/group',
				[
					'newspackAccessControlRules' => [
						'registration'  => [ 'active' => false ],
						'custom_access' => [
							'active'       => false,
							'access_rules' => [],
						],
					],
				]
			)
		);
		$this->assertSame( '<div>hi</div>', $result );
	}

	/**
	 * An admin-screen render shows a restricted block to someone who can author.
	 */
	public function test_target_block_with_rules_passes_through_in_admin() {
		$editor_id = $this->factory->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $editor_id );
		set_current_screen( 'dashboard' );
		$block  = $this->make_block(
			'core/group',
			[
				'newspackAccessControlRules' => [
					'registration' => [ 'active' => true ],
				],
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>admin view</div>', $block );
		$this->assertSame( '<div>admin view</div>', $result );
		unset( $GLOBALS['current_screen'] );
		wp_set_current_user( 0 );
	}

	/**
	 * The authoring bypass is for people who author. An admin-context request from
	 * a reader who cannot edit anything -- admin-ajax serving the front end -- is
	 * gated like any other read.
	 *
	 * This stands in for the REST half of the same condition, which shares the
	 * capability test: REST_REQUEST is a constant core defines per request, so an
	 * in-process test cannot set it for one case without setting it for the rest
	 * of the suite.
	 */
	public function test_admin_context_does_not_bypass_for_a_reader() {
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		set_current_screen( 'dashboard' );

		$rules  = [ 'registration' => [ 'active' => true ] ];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		$result = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );

		unset( $GLOBALS['current_screen'] );

		$this->assertSame( '', $result, 'An anonymous admin-context render must not bypass access control.' );
	}

	/**
	 * The bypass asks about the post in hand, not about authoring in general. A
	 * Contributor can edit_posts site-wide, so a site-wide test would hand them
	 * every restricted block on every post, including ones they cannot open.
	 */
	public function test_admin_context_does_not_bypass_for_a_post_the_author_cannot_edit() {
		$contributor_id = $this->factory->user->create( [ 'role' => 'contributor' ] );
		$someone_else   = $this->factory->user->create( [ 'role' => 'author' ] );
		$post_id        = $this->factory->post->create(
			[
				'post_author' => $someone_else,
				'post_status' => 'publish',
			]
		);
		wp_set_current_user( $contributor_id );
		Block_Visibility::reset_cache_for_tests();
		set_current_screen( 'dashboard' );
		$GLOBALS['post'] = get_post( $post_id );

		$this->assertTrue( current_user_can( 'edit_posts' ), 'A Contributor can author, which is the premise of this test.' );
		$this->assertFalse( current_user_can( 'edit_post', $post_id ), 'But not this post.' );

		// A rule the Contributor does not satisfy, so only the bypass could show
		// them the block.
		$rules  = [
			'custom_access' => [
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'test_rule',
							'value' => $this->test_user_id,
						],
					],
				],
			],
		];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		$result = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );

		unset( $GLOBALS['current_screen'], $GLOBALS['post'] );

		$this->assertSame( '', $result, 'The bypass does not extend to a post the requester cannot edit.' );
	}

	/**
	 * An account Access Control never restricts sees a restricted block on a
	 * post it cannot edit.
	 */
	public function test_accounts_that_skip_access_checks_see_restricted_blocks() {
		$author_id = $this->factory->user->create( [ 'role' => 'author' ] );
		$post_id   = $this->factory->post->create(
			[
				'post_author' => $this->factory->user->create( [ 'role' => 'editor' ] ),
				'post_status' => 'publish',
			]
		);
		// A rule the author does not satisfy, so only the helper could show them the block.
		$rules = [
			'custom_access' => [
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'test_rule',
							'value' => $this->test_user_id,
						],
					],
				],
			],
		];
		$block = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		$skip  = function ( $skips, $user_id ) use ( $author_id ) {
			return $user_id === $author_id ? true : $skips;
		};
		wp_set_current_user( $author_id );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		Block_Visibility::reset_cache_for_tests();
		$as_reader = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );

		add_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10, 2 );
		Block_Visibility::reset_cache_for_tests();
		$as_skipped = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );
		remove_filter( 'newspack_content_gate_should_skip_access_checks', $skip, 10 );
		unset( $GLOBALS['post'] );

		$this->assertSame( '', $as_reader, 'An author is treated as a reader on a colleague\'s post.' );
		$this->assertSame( '<div>restricted</div>', $as_skipped, 'An account filtered in sees the block.' );
	}

	/**
	 * With no post in scope, as in a REST render, staff still see a restricted
	 * block and an author is still treated as a reader.
	 */
	public function test_staff_see_restricted_blocks_with_no_post_in_scope() {
		$rules = [
			'custom_access' => [
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'test_rule',
							'value' => $this->test_user_id,
						],
					],
				],
			],
		];
		$block = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		unset( $GLOBALS['post'] );

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'author' ] ) );
		Block_Visibility::reset_cache_for_tests();
		$as_author = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'editor' ] ) );
		Block_Visibility::reset_cache_for_tests();
		$as_editor = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );

		$this->assertSame( '', $as_author, 'An author with no post in scope is a reader.' );
		$this->assertSame( '<div>restricted</div>', $as_editor, 'An editor is never restricted.' );
	}

	/**
	 * Registration: logged-out user does not match.
	 */
	public function test_registration_logged_out_does_not_match() {
		wp_set_current_user( 0 );
		$rules = [ 'registration' => [ 'active' => true ] ];
		$this->assertFalse( Block_Visibility::evaluate_rules_for_user_public( $rules, 0 ) );
	}

	/**
	 * Registration: logged-in user matches.
	 */
	public function test_registration_logged_in_matches() {
		$rules = [ 'registration' => [ 'active' => true ] ];
		$this->assertTrue( Block_Visibility::evaluate_rules_for_user_public( $rules, $this->test_user_id ) );
	}

	/**
	 * Registration + require_verification: unverified user does not match.
	 */
	public function test_registration_unverified_does_not_match() {
		$rules = [
			'registration' => [
				'active'               => true,
				'require_verification' => true,
			],
		];
		$this->assertFalse( Block_Visibility::evaluate_rules_for_user_public( $rules, $this->test_user_id ) );
	}

	/**
	 * Registration + require_verification: verified user matches.
	 */
	public function test_registration_verified_matches() {
		update_user_meta( $this->test_user_id, \Newspack\Reader_Activation::EMAIL_VERIFIED, true );
		$rules = [
			'registration' => [
				'active'               => true,
				'require_verification' => true,
			],
		];
		$this->assertTrue( Block_Visibility::evaluate_rules_for_user_public( $rules, $this->test_user_id ) );
	}

	/**
	 * Registration + require_verification: an account that cannot verify matches.
	 */
	public function test_registration_verification_is_not_required_of_non_readers() {
		$rules = [
			'registration' => [
				'active'               => true,
				'require_verification' => true,
			],
		];
		foreach ( [ 'author', 'contributor' ] as $role ) {
			$user_id = $this->factory->user->create( [ 'role' => $role ] );
			$this->assertTrue( Block_Visibility::evaluate_rules_for_user_public( $rules, $user_id ), "A $role cannot verify." );
		}
	}

	/**
	 * Custom access rule: matching user passes.
	 */
	public function test_access_rule_matching_user_passes() {
		$rules = [
			'custom_access' => [
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'test_rule',
							'value' => $this->test_user_id,
						],
					],
				],
			],
		];
		$this->assertTrue( Block_Visibility::evaluate_rules_for_user_public( $rules, $this->test_user_id ) );
	}

	/**
	 * Custom access rule: non-matching user fails.
	 */
	public function test_access_rule_non_matching_user_fails() {
		$other_user = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$rules      = [
			'custom_access' => [
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'test_rule',
							'value' => $this->test_user_id,
						],
					],
				],
			],
		];
		$this->assertFalse( Block_Visibility::evaluate_rules_for_user_public( $rules, $other_user ) );
	}

	/**
	 * AND logic: registration + access rules — both must pass.
	 */
	public function test_and_logic_both_must_pass() {
		$rules = [
			'registration'  => [ 'active' => true ],
			'custom_access' => [
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'test_rule',
							'value' => $this->test_user_id,
						],
					],
				],
			],
		];
		// Logged-in user who matches the access rule: passes.
		$this->assertTrue( Block_Visibility::evaluate_rules_for_user_public( $rules, $this->test_user_id ) );

		// Logged-out user: fails (registration not met).
		Block_Visibility::reset_cache_for_tests();
		$this->assertFalse( Block_Visibility::evaluate_rules_for_user_public( $rules, 0 ) );
	}

	/**
	 * Helper: build a block with both control attributes.
	 *
	 * @param string $block_name Block type name.
	 * @param array  $rules      newspackAccessControlRules value.
	 * @param string $visibility 'visible' or 'hidden'.
	 * @return array
	 */
	private function make_block_with_rules( $block_name, $rules, $visibility = 'visible' ) {
		return $this->make_block(
			$block_name,
			[
				'newspackAccessControlMode'       => 'custom',
				'newspackAccessControlRules'      => $rules,
				'newspackAccessControlVisibility' => $visibility,
			]
		);
	}

	/**
	 * "visible" mode: matching user sees the block.
	 */
	public function test_visible_mode_matching_user_sees_block() {
		wp_set_current_user( $this->test_user_id );
		Block_Visibility::reset_cache_for_tests();
		$rules  = [ 'registration' => [ 'active' => true ] ];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		$result = Block_Visibility::filter_render_block( '<div>secret</div>', $block );
		$this->assertSame( '<div>secret</div>', $result );
	}

	/**
	 * "visible" mode: non-matching user does not see the block.
	 */
	public function test_visible_mode_non_matching_user_hidden() {
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		$rules  = [ 'registration' => [ 'active' => true ] ];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		$result = Block_Visibility::filter_render_block( '<div>secret</div>', $block );
		$this->assertSame( '', $result );
	}

	/**
	 * "hidden" mode: matching user does not see the block.
	 */
	public function test_hidden_mode_matching_user_hidden() {
		wp_set_current_user( $this->test_user_id );
		Block_Visibility::reset_cache_for_tests();
		$rules  = [ 'registration' => [ 'active' => true ] ];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'hidden' );
		$result = Block_Visibility::filter_render_block( '<div>members only</div>', $block );
		$this->assertSame( '', $result );
	}

	/**
	 * "hidden" mode: non-matching user sees the block.
	 */
	public function test_hidden_mode_non_matching_user_sees_block() {
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		$rules  = [ 'registration' => [ 'active' => true ] ];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'hidden' );
		$result = Block_Visibility::filter_render_block( '<div>non-member content</div>', $block );
		$this->assertSame( '<div>non-member content</div>', $result );
	}

	/**
	 * A block hidden behind an institution rule naming nothing renders for
	 * everyone.
	 *
	 * The one direction in this change that opens content rather than closing it.
	 * "Hidden" shows the block to whoever fails the rules, and a rule naming no
	 * institution is now failed by every reader, so a block the publisher kept away
	 * from the public starts rendering — to signed-in readers and, through the
	 * excerpt path, into homepage and listing markup cached without a per-reader
	 * key. Block attributes never pass the gate save's refusal, so nothing upstream
	 * catches this shape.
	 */
	public function test_hidden_mode_publishes_a_block_whose_rule_matches_nobody() {
		$rules = [
			'custom_access' => [
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [],
						],
					],
				],
			],
		];
		$block = $this->make_block_with_rules( 'core/group', $rules, 'hidden' );

		foreach ( [
			'a logged-out visitor' => 0,
			'a signed-in reader'   => $this->test_user_id,
		] as $description => $user_id ) {
			Block_Visibility::reset_cache_for_tests();
			$this->assertFalse(
				Block_Visibility::is_hidden_for_user( $block, $user_id ),
				"The block is withheld from {$description} no longer."
			);
		}

		$markup = '<!-- wp:group ' . wp_json_encode(
			[
				'newspackAccessControlMode'       => 'custom',
				'newspackAccessControlRules'      => $rules,
				'newspackAccessControlVisibility' => 'hidden',
			]
		) . ' --><div class="wp-block-group"><!-- wp:paragraph --><p>WITHHELD</p><!-- /wp:paragraph --></div><!-- /wp:group -->';

		Block_Visibility::reset_cache_for_tests();
		$this->assertStringContainsString(
			'WITHHELD',
			Block_Visibility::strip_blocks_hidden_from_public( $markup ),
			'And survives the excerpt path, whose output is cached without a per-reader key.'
		);
	}

	/**
	 * All three target block types are evaluated.
	 */
	public function test_all_target_block_types_evaluated() {
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		$rules = [ 'registration' => [ 'active' => true ] ];
		foreach ( [ 'core/group', 'core/stack', 'core/row' ] as $block_name ) {
			Block_Visibility::reset_cache_for_tests();
			$block  = $this->make_block_with_rules( $block_name, $rules, 'visible' );
			$result = Block_Visibility::filter_render_block( '<div>x</div>', $block );
			$this->assertSame( '', $result, "Expected empty for $block_name" );
		}
	}

	/**
	 * Missing visibility attribute defaults to "visible".
	 */
	public function test_missing_visibility_attribute_defaults_to_visible() {
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		$block = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'  => 'custom',
				'newspackAccessControlRules' => [ 'registration' => [ 'active' => true ] ],
				// newspackAccessControlVisibility intentionally omitted.
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>x</div>', $block );
		// Logged-out user: rules don't match, so hidden under default "visible" mode.
		$this->assertSame( '', $result );
	}

	/**
	 * A user who can edit the post sees restricted blocks on the front end.
	 */
	public function test_editor_bypasses_access_rules_on_front_end() {
		$editor_id       = $this->factory->user->create( [ 'role' => 'editor' ] );
		$post_id         = $this->factory->post->create();
		$GLOBALS['post'] = get_post( $post_id );

		wp_set_current_user( $editor_id );
		Block_Visibility::reset_cache_for_tests();

		$rules  = [ 'registration' => [ 'active' => true ] ];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		$result = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );

		$this->assertSame( '<div>restricted</div>', $result );

		unset( $GLOBALS['post'] );
	}

	/**
	 * A user who cannot edit the post is still subject to access rules.
	 */
	public function test_non_editor_still_restricted_on_front_end() {
		$post_id         = $this->factory->post->create();
		$GLOBALS['post'] = get_post( $post_id );

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$rules  = [ 'registration' => [ 'active' => true ] ];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		$result = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );

		$this->assertSame( '', $result );

		unset( $GLOBALS['post'] );
	}

	/**
	 * A render that shows a gated block is marked as varying from anonymous.
	 *
	 * Once the REST exemption is gone the response depends on who asked for it, and
	 * batcache skips a request only when it carries an X-WP-Nonce header or a
	 * WordPress auth cookie. An application password sends neither, so a privileged
	 * render would be stored and served to the next anonymous caller. This pins the
	 * decision that cancels the store.
	 */
	public function test_privileged_render_varies_from_anonymous() {
		$editor_id = $this->factory->user->create( [ 'role' => 'editor' ] );
		$post_id   = $this->factory->post->create( [ 'post_author' => $editor_id ] );
		$rules     = [ 'registration' => [ 'active' => true ] ];
		$block     = $this->make_block_with_rules( 'core/group', $rules, 'visible' );

		Block_Visibility::reset_cache_for_tests();
		$this->assertTrue(
			Block_Visibility::render_varies_from_anonymous( $block, $editor_id, $post_id ),
			'An editor sees a block an anonymous reader does not, so the render must not be cached.'
		);

		Block_Visibility::reset_cache_for_tests();
		$this->assertFalse(
			Block_Visibility::render_varies_from_anonymous( $block, 0, $post_id ),
			'A withheld render is identical for everyone and stays cacheable.'
		);

		Block_Visibility::reset_cache_for_tests();
		$ungated = $this->make_block_with_rules( 'core/group', [], 'visible' );
		$this->assertFalse(
			Block_Visibility::render_varies_from_anonymous( $ungated, $editor_id, $post_id ),
			'A block with no active rules is the same for everyone, privileged or not.'
		);

		// The other direction of the visibility toggle. A reader who matches the
		// rules has a `hidden` block withheld while anonymous keeps it, so the
		// render varies per requester just as much -- a check written as "shows a
		// block anonymous would not see" returns false here and caches it.
		$reader_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$other_id  = $this->factory->post->create();
		$inverted  = $this->make_block_with_rules( 'core/group', $rules, 'hidden' );

		Block_Visibility::reset_cache_for_tests();
		$this->assertTrue(
			Block_Visibility::is_hidden_for_user( $inverted, $reader_id, $other_id ),
			'Precondition: a matching reader has the hidden-mode block withheld.'
		);
		Block_Visibility::reset_cache_for_tests();
		$this->assertFalse(
			Block_Visibility::is_hidden_for_user( $inverted, 0, $other_id ),
			'Precondition: an anonymous reader still sees it, so the two renders differ.'
		);

		Block_Visibility::reset_cache_for_tests();
		$this->assertTrue(
			Block_Visibility::render_varies_from_anonymous( $inverted, $reader_id, $other_id ),
			'A hidden-mode block withheld from a matching reader varies from the anonymous render too.'
		);
	}

	/**
	 * A REST request is not exempt from access control.
	 *
	 * Access rules are evaluated for REST reads on the same terms as the front end. The
	 * authoring case is served by the `edit_post` check below rather than by exempting REST
	 * as a whole, so this pins that the exemption is not reintroduced.
	 *
	 * `REST_REQUEST` is defined only for real HTTP REST requests (wp-includes/rest-api.php),
	 * so the constant is set explicitly here. Dispatching through `rest_do_request()` never
	 * defines it, and a test written that way would not exercise this path at all.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_rest_request_is_not_exempt_from_access_rules() {
		if ( ! defined( 'REST_REQUEST' ) ) {
			define( 'REST_REQUEST', true );
		}
		$post_id         = $this->factory->post->create();
		$GLOBALS['post'] = get_post( $post_id );

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$rules  = [ 'registration' => [ 'active' => true ] ];
		$block  = $this->make_block_with_rules( 'core/group', $rules, 'visible' );
		$result = Block_Visibility::filter_render_block( '<div>restricted</div>', $block );

		$this->assertSame( '', $result, 'A logged-out caller reading over REST is subject to the same access rules as on the front end.' );

		unset( $GLOBALS['post'] );
	}

	/**
	 * The real REST route withholds a gated block from anonymous and shows it to an editor.
	 *
	 * Dispatching the route rather than calling the filter directly exercises the
	 * controller's own post setup, which the edit-capability bypass depends on via
	 * get_the_ID(). It also covers excerpt.rendered, which reaches readers through a
	 * different path than content.rendered and needs its own assertion.
	 */
	public function test_rest_route_gates_content_and_excerpt_per_requester() {
		do_action( 'rest_api_init' );

		$editor_id = $this->factory->user->create( [ 'role' => 'editor' ] );
		$gate      = '{"newspackAccessControlMode":"custom","newspackAccessControlRules":{"registration":{"active":true}},"newspackAccessControlVisibility":"visible"}';
		$content   = '<!-- wp:paragraph --><p>PUBLICMARK</p><!-- /wp:paragraph -->'
			. '<!-- wp:group ' . $gate . ' --><div class="wp-block-group">'
			. '<!-- wp:paragraph --><p>RESTRICTEDMARK</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:group -->';
		$post_id = $this->factory->post->create(
			[
				'post_status'  => 'publish',
				'post_author'  => $editor_id,
				'post_content' => $content,
				'post_excerpt' => '',
			]
		);

		// Logged out: both fields withhold the gated text.
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		$anon = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id ) )->get_data();

		$this->assertStringNotContainsString( 'RESTRICTEDMARK', $anon['content']['rendered'], 'content.rendered must withhold the gated block from an anonymous caller.' );
		$this->assertStringNotContainsString( 'RESTRICTEDMARK', $anon['excerpt']['rendered'], 'excerpt.rendered must withhold it too; it reaches readers by a different path.' );
		$this->assertStringContainsString( 'PUBLICMARK', $anon['content']['rendered'], 'Ungated content is unaffected.' );

		// The post's editor: the authoring case the removed REST exemption existed for.
		wp_set_current_user( $editor_id );
		Block_Visibility::reset_cache_for_tests();
		$editor = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post_id ) )->get_data();

		$this->assertStringContainsString( 'RESTRICTEDMARK', $editor['content']['rendered'], 'Someone who can edit the post still sees its gated blocks while authoring over REST.' );
	}

	/**
	 * The hide-decision is callable directly with an explicit user, so the excerpt
	 * path can ask what an anonymous reader would see without changing the current user.
	 */
	public function test_is_hidden_for_user_is_callable_with_an_explicit_user() {
		$rules = [ 'registration' => [ 'active' => true ] ];
		$block = $this->make_block_with_rules( 'core/group', $rules, 'visible' );

		$this->assertTrue(
			Block_Visibility::is_hidden_for_user( $block, 0 ),
			'A registration-gated block is hidden from a logged-out reader.'
		);
		$this->assertFalse(
			Block_Visibility::is_hidden_for_user( $block, $this->test_user_id ),
			'The same block is visible to a reader who matches the rule.'
		);
	}

	/**
	 * The early-out's substring assumption holds for every gating shape.
	 *
	 * Sanitization returns early when the raw content does not contain the literal
	 * 'newspackAccessControl'. That is a performance guard sitting on a security
	 * boundary: if a gated block could ever serialize without the literal, the guard
	 * would skip sanitization rather than merely skip work. This pins the assumption
	 * instead of trusting it; removal itself is covered by the stripping tests above.
	 */
	public function test_gated_blocks_always_serialize_with_the_guard_literal() {
		$registration = [
			'registration' => [ 'active' => true ],
		];
		$custom_access = [
			'custom_access' => [
				'active'       => true,
				'access_rules' => [ 'registration' ],
			],
		];

		$shapes = [
			'custom / registration' => [
				'newspackAccessControlMode'       => 'custom',
				'newspackAccessControlRules'      => $registration,
				'newspackAccessControlVisibility' => 'visible',
			],
			'custom / access rules' => [
				'newspackAccessControlMode'       => 'custom',
				'newspackAccessControlRules'      => $custom_access,
				'newspackAccessControlVisibility' => 'visible',
			],
			'gate mode'             => [
				'newspackAccessControlMode'       => 'gate',
				'newspackAccessControlGateIds'    => [ 123 ],
				'newspackAccessControlVisibility' => 'visible',
			],
		];

		foreach ( $shapes as $label => $attrs ) {
			$block = [
				'blockName'    => 'core/group',
				'attrs'        => $attrs,
				'innerBlocks'  => [],
				'innerHTML'    => '<div class="wp-block-group">GUARDMARK</div>',
				'innerContent' => [ '<div class="wp-block-group">GUARDMARK</div>' ],
			];

			$serialized = serialize_block( $block );

			$this->assertStringContainsString(
				'newspackAccessControl',
				$serialized,
				sprintf( 'A gated block must serialize with the literal the early-out searches for: %s', $label )
			);
		}
	}

	/**
	 * Core/group block has both visibility attributes registered server-side.
	 */
	public function test_group_block_has_visibility_attribute_registered() {
		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/group' );
		$this->assertArrayHasKey( 'newspackAccessControlVisibility', $block_type->attributes );
		$this->assertArrayHasKey( 'newspackAccessControlRules', $block_type->attributes );
	}

	/**
	 * Caching: second call returns cached result without re-evaluation.
	 */
	public function test_result_is_cached() {
		$call_count      = 0;
		$counting_rule_id = 'counting_rule_' . uniqid();
		\Newspack\Access_Rules::register_rule(
			[
				'id'       => $counting_rule_id,
				'name'     => 'Counting Rule',
				'callback' => function( $user_id, $value ) use ( &$call_count ) {
					$call_count++;
					return true;
				},
			]
		);
		$rules = [
			'custom_access' => [
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => $counting_rule_id,
							'value' => null,
						],
					],
				],
			],
		];
		Block_Visibility::evaluate_rules_for_user_public( $rules, $this->test_user_id );
		Block_Visibility::evaluate_rules_for_user_public( $rules, $this->test_user_id );
		// Callback fired only once despite two calls with identical rules + user.
		$this->assertSame( 1, $call_count );
	}

	/**
	 * The stripped-content memo does not survive a cache reset.
	 *
	 * The memo itself saves a parse/walk/serialize on repeat calls, which this suite
	 * cannot observe: rules_match_cache already suppresses the rule callbacks a
	 * counting test would measure, so such a test would pass with or without it. What
	 * is observable, and what matters for test isolation, is that the memo clears.
	 */
	public function test_strip_memo_clears_on_reset() {
		$content = '<!-- wp:group {"newspackAccessControlMode":"custom","newspackAccessControlRules":{"registration":{"active":true}},"newspackAccessControlVisibility":"visible"} -->'
			. '<div class="wp-block-group"><!-- wp:paragraph --><p>MEMOMARK</p><!-- /wp:paragraph --></div>'
			. '<!-- /wp:group -->';

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		$first = Block_Visibility::strip_blocks_hidden_from_public( $content );

		Block_Visibility::reset_cache_for_tests();
		$second = Block_Visibility::strip_blocks_hidden_from_public( $content );

		$this->assertSame( $first, $second, 'A reset must not change what stripping produces.' );
		$this->assertStringNotContainsString( 'MEMOMARK', $first, 'The gated block is withheld from the anonymous reader.' );
	}

	// -----------------------------------------------------------------------
	// Gate mode tests
	// -----------------------------------------------------------------------

	/**
	 * Helper: create a published gate post and optionally set its registration meta.
	 *
	 * @param bool   $registration_active Whether to activate the registration rule.
	 * @param string $status            Post status. Default 'publish'.
	 * @return int Gate post ID.
	 */
	private function make_gate( $registration_active = true, $status = 'publish' ) {
		$gate_id = $this->factory->post->create(
			[
				'post_type'   => \Newspack\Content_Gate::GATE_CPT,
				'post_status' => $status,
			]
		);
		if ( $registration_active ) {
			update_post_meta( $gate_id, 'registration', [ 'active' => true ] );
		}
		return $gate_id;
	}

	/**
	 * Gate mode with no gates selected passes through regardless of user.
	 */
	public function test_gate_mode_no_gates_passes_through() {
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		$block  = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [],
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>x</div>', $block );
		$this->assertSame( '<div>x</div>', $result );
	}

	/**
	 * Gate mode: user matching an active gate's rules sees the block.
	 */
	public function test_gate_mode_matching_user_sees_block() {
		$gate_id = $this->make_gate();

		wp_set_current_user( $this->test_user_id );
		Block_Visibility::reset_cache_for_tests();

		$block  = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_id ],
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>members</div>', $block );
		$this->assertSame( '<div>members</div>', $result );
	}

	/**
	 * Gate mode: user not matching an active gate's rules does not see the block.
	 */
	public function test_gate_mode_non_matching_user_hidden() {
		$gate_id = $this->make_gate();

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$block  = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_id ],
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>members</div>', $block );
		$this->assertSame( '', $result );
	}

	/**
	 * Gate mode: an unpublished (draft) gate is skipped — results in pass-through.
	 */
	public function test_gate_mode_unpublished_gate_passes_through() {
		$gate_id = $this->make_gate( true, 'draft' );

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$block  = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_id ],
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>x</div>', $block );
		$this->assertSame( '<div>x</div>', $result );
	}

	/**
	 * Gate mode: a permanently deleted gate is skipped — results in pass-through.
	 */
	public function test_gate_mode_deleted_gate_passes_through_in_visible_mode() {
		$gate_id = $this->make_gate();
		wp_delete_post( $gate_id, true ); // Force-delete.

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$block  = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_id ],
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>x</div>', $block );
		$this->assertSame( '<div>x</div>', $result );
	}

	/**
	 * Gate mode: deleted gate in 'hidden' mode still passes through — no gate = no restriction.
	 *
	 * Regression: previously $user_matches = true (pass-through sentinel) combined with
	 * visibility = 'hidden' would hide the block from everyone instead of showing it.
	 */
	public function test_gate_mode_deleted_gate_passes_through_in_hidden_mode() {
		$gate_id = $this->make_gate();
		wp_delete_post( $gate_id, true ); // Force-delete.

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$block  = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'       => 'gate',
				'newspackAccessControlGateIds'    => [ $gate_id ],
				'newspackAccessControlVisibility' => 'hidden',
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>x</div>', $block );
		$this->assertSame( '<div>x</div>', $result );
	}

	/**
	 * Gate mode: a deleted gate alongside an active gate; only the active gate is evaluated.
	 */
	public function test_gate_mode_deleted_gate_does_not_affect_active_gate() {
		$active_gate_id  = $this->make_gate();
		$deleted_gate_id = $this->make_gate();
		wp_delete_post( $deleted_gate_id, true );

		// Logged-out user does not satisfy the active gate's registration rule.
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$block  = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $active_gate_id, $deleted_gate_id ],
			]
		);
		$result = Block_Visibility::filter_render_block( '<div>x</div>', $block );
		$this->assertSame( '', $result );
	}

	/**
	 * Gate mode: OR logic — user matching any one of multiple active gates sees the block.
	 */
	public function test_gate_mode_or_logic_any_matching_gate_passes() {
		// Gate A: requires custom access rule that only matches test_user_id.
		$gate_a = $this->make_gate( false ); // No registration rule.
		update_post_meta(
			$gate_a,
			'custom_access',
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'test_rule',
							'value' => $this->test_user_id,
						],
					],
				],
			]
		);

		// Gate B: requires registration (logged-in only).
		$gate_b = $this->make_gate( true );

		// A logged-out user matches neither gate.
		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		$block = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_a, $gate_b ],
			]
		);
		$this->assertSame( '', Block_Visibility::filter_render_block( '<div>x</div>', $block ) );

		// The test user matches Gate A (custom rule), so they see the block.
		wp_set_current_user( $this->test_user_id );
		Block_Visibility::reset_cache_for_tests();
		$this->assertSame( '<div>x</div>', Block_Visibility::filter_render_block( '<div>x</div>', $block ) );
	}

	// -----------------------------------------------------------------------
	// strip_blocks_hidden_from_public() tests
	// -----------------------------------------------------------------------

	/**
	 * Gated blocks are removed from content at any nesting depth, and ungated
	 * siblings survive.
	 */
	public function test_strip_removes_gated_blocks_at_any_depth() {
		$gate    = '{"newspackAccessControlMode":"custom","newspackAccessControlRules":{"registration":{"active":true}},"newspackAccessControlVisibility":"visible"}';
		$gated   = '<!-- wp:group ' . $gate . ' --><div class="wp-block-group"><!-- wp:paragraph --><p>GATED</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
		$ungated = '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>ORDINARY</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
		$plain   = '<!-- wp:paragraph --><p>PLAIN</p><!-- /wp:paragraph -->';

		$top    = Block_Visibility::strip_blocks_hidden_from_public( $plain . $ungated . $gated );
		$nested = Block_Visibility::strip_blocks_hidden_from_public(
			$plain . '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">'
			. $gated . '</div><!-- /wp:column --></div><!-- /wp:columns -->'
		);

		$this->assertStringNotContainsString( 'GATED', $top, 'A top-level gated block is removed.' );
		$this->assertStringContainsString( 'PLAIN', $top, 'Ungated content survives.' );
		$this->assertStringContainsString( 'ORDINARY', $top, 'An ungated group survives.' );
		$this->assertStringNotContainsString( 'GATED', $nested, 'A gated block nested in columns is removed.' );
		$this->assertStringContainsString( 'PLAIN', $nested, 'Ungated content survives the nested case.' );
	}

	/**
	 * Removing a nested block keeps innerContent's null markers in step with
	 * innerBlocks. serialize_block() consumes one innerBlocks entry per null, so a
	 * mismatch throws from inside core rather than returning wrong output.
	 */
	public function test_strip_keeps_inner_content_markers_in_step() {
		$gate  = '{"newspackAccessControlMode":"custom","newspackAccessControlRules":{"registration":{"active":true}},"newspackAccessControlVisibility":"visible"}';
		$mixed = '<!-- wp:columns --><div class="wp-block-columns">'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:paragraph --><p>KEEP</p><!-- /wp:paragraph --></div><!-- /wp:column -->'
			. '<!-- wp:column --><div class="wp-block-column"><!-- wp:group ' . $gate . ' --><div class="wp-block-group"><!-- wp:paragraph --><p>GATED</p><!-- /wp:paragraph --></div><!-- /wp:group --></div><!-- /wp:column -->'
			. '</div><!-- /wp:columns -->';

		$out = Block_Visibility::strip_blocks_hidden_from_public( $mixed );

		$this->assertStringNotContainsString( 'GATED', $out );
		$this->assertStringContainsString( 'KEEP', $out );
		$this->assertNotEmpty( parse_blocks( $out ), 'Output is re-parseable.' );
	}

	/**
	 * Gate mode: the active-gate check resolves a gate once per request, however
	 * many blocks render against it.
	 */
	public function test_gate_mode_active_gate_check_does_not_refetch_per_render() {
		$gate_id = $this->make_gate();
		$fetches = 0;

		// Content_Gate::get_gate() reads gate_priority exactly once per call, so this
		// counts gate reconstructions. get_post_metadata fires ahead of the meta cache,
		// so the count reflects calls rather than cache misses.
		$counter = function ( $value, $object_id, $meta_key ) use ( &$fetches, $gate_id ) {
			if ( 'gate_priority' === $meta_key && (int) $object_id === (int) $gate_id ) {
				++$fetches;
			}
			return $value;
		};
		add_filter( 'get_post_metadata', $counter, 10, 3 );

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$block = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_id ],
			]
		);

		Block_Visibility::filter_render_block( '<div>members</div>', $block );
		$after_first = $fetches;
		Block_Visibility::filter_render_block( '<div>members</div>', $block );
		Block_Visibility::filter_render_block( '<div>members</div>', $block );

		remove_filter( 'get_post_metadata', $counter, 10 );

		// Without this the invariant below is satisfied by a counter that never fired,
		// so a filter that stopped matching would leave the test green.
		$this->assertGreaterThan(
			0,
			$after_first,
			'The first render must reconstruct the gate, or this test measures nothing.'
		);
		$this->assertSame(
			$after_first,
			$fetches,
			'Gate reconstructions must not grow with the number of block renders.'
		);
	}

	/**
	 * Gate mode: the active-gate check keys on the gate set, not the order it is
	 * written in.
	 */
	public function test_gate_mode_active_gate_check_ignores_gate_id_order() {
		// Draft gates so has_active_gates() returns false and the rule evaluation
		// never runs, leaving the active-gate check as the only gate reader.
		$gate_a  = $this->make_gate( true, 'draft' );
		$gate_b  = $this->make_gate( true, 'draft' );
		$fetches = 0;

		$counter = function ( $value, $object_id, $meta_key ) use ( &$fetches, $gate_a, $gate_b ) {
			if ( 'gate_priority' === $meta_key && in_array( (int) $object_id, [ (int) $gate_a, (int) $gate_b ], true ) ) {
				++$fetches;
			}
			return $value;
		};
		add_filter( 'get_post_metadata', $counter, 10, 3 );

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();

		$forward = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_a, $gate_b ],
			]
		);
		$reverse = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_b, $gate_a ],
			]
		);

		Block_Visibility::filter_render_block( '<div>members</div>', $forward );
		$after_forward = $fetches;
		Block_Visibility::filter_render_block( '<div>members</div>', $reverse );

		remove_filter( 'get_post_metadata', $counter, 10 );

		$this->assertGreaterThan(
			0,
			$after_forward,
			'The first render must reconstruct the gates, or this test measures nothing.'
		);
		$this->assertSame(
			$after_forward,
			$fetches,
			'The same gate set in a different order must reuse the cached result.'
		);
	}

	/**
	 * A block set to a gate agrees with the gate's page: an on-campus visitor
	 * whom registered access counts as registered sees it without an account.
	 */
	public function test_gate_mode_registration_institutions_show_the_block_to_a_matching_visitor() {
		$institution_id = $this->make_campus_institution();
		$gate_id        = $this->make_gate( false );
		update_post_meta(
			$gate_id,
			'registration',
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $institution_id ],
						],
					],
				],
			]
		);
		$block = $this->make_block(
			'core/group',
			[
				'newspackAccessControlMode'    => 'gate',
				'newspackAccessControlGateIds' => [ $gate_id ],
			]
		);
		$this->assertSame( '<div>members</div>', $this->render_for_signed_out_visitor_at( $block, '10.1.2.3' ) );
	}

	/**
	 * Create an institution whose IP range is 10.0.0.0/8.
	 *
	 * @return int Institution ID.
	 */
	private function make_campus_institution() {
		$institution_id = \Newspack\Institution::create( 'Example University', '', [ 'ip_range' => '10.0.0.0/8' ] );
		\Newspack\Institution::invalidate_cache();
		return $institution_id;
	}

	/**
	 * Render a block for a signed-out visitor at an address.
	 *
	 * @param array  $block Parsed block.
	 * @param string $ip    The visitor's IP address.
	 * @return string Rendered block content.
	 */
	private function render_for_signed_out_visitor_at( $block, $ip ) {
		return $this->run_for_signed_out_visitor_at(
			$ip,
			function () use ( $block ) {
				return Block_Visibility::filter_render_block( '<div>members</div>', $block );
			}
		);
	}

	/**
	 * Run a callback as a signed-out visitor at an address, carrying the
	 * institutional-access cookie that lets their IP be checked.
	 *
	 * Later suites read the visitor's address, so it is put back as found even
	 * when the callback throws.
	 *
	 * @param string   $ip       The visitor's IP address.
	 * @param callable $callback Callback to run.
	 * @return mixed The callback's return value.
	 */
	private function run_for_signed_out_visitor_at( $ip, $callback ) {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
		$original_remote_addr = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR'] = $ip;
		$_COOKIE[ \Newspack\Content_Gate\IP_Access_Rule::COOKIE_NAME ] = '1';

		wp_set_current_user( 0 );
		Block_Visibility::reset_cache_for_tests();
		\Newspack\Institution::reset_matching_cache();
		try {
			return $callback();
		} finally {
			unset( $_COOKIE[ \Newspack\Content_Gate\IP_Access_Rule::COOKIE_NAME ] );
			if ( null === $original_remote_addr ) {
				unset( $_SERVER['REMOTE_ADDR'] );
			} else {
				$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
			}
		}
		// phpcs:enable
	}

	/**
	 * Registered access on, paid access granted to one institution.
	 *
	 * @param int  $institution_id     Institution ID.
	 * @param bool $paid_access_active Whether paid access is on. Switching it off in
	 *                                 the gate editor keeps its rules stored.
	 * @return array Rules in the shape a gate stores them.
	 */
	private function registration_and_institution_rules( $institution_id, $paid_access_active ) {
		return [
			'registration'  => [ 'active' => true ],
			'custom_access' => [
				'active'       => $paid_access_active,
				'access_rules' => [
					[
						[
							'slug'  => 'institution',
							'value' => [ $institution_id ],
						],
					],
				],
			],
		];
	}

	/**
	 * Cases for test_paid_institutions_let_a_signed_out_visitor_skip_registration().
	 *
	 * @return array[] Access mode, whether paid access is on, visitor IP, whether the visitor sees the block.
	 */
	public function paid_institution_cases() {
		return [
			'gate, on campus'                      => [ 'gate', true, '10.1.2.3', true ],
			'gate, off campus'                     => [ 'gate', true, '192.168.1.1', false ],
			'gate, paid access off, on campus'     => [ 'gate', false, '10.1.2.3', false ],
			'block rules, on campus'               => [ 'custom', true, '10.1.2.3', true ],
			'block rules, off campus'              => [ 'custom', true, '192.168.1.1', false ],
			'block rules, paid access off, campus' => [ 'custom', false, '10.1.2.3', false ],
		];
	}

	/**
	 * A block agrees with the gate's page: a signed-out visitor whom paid access
	 * lets in reads the post without registering, so they see the block too. Only
	 * paid access that is on can do that, and a block's own rules answer the same
	 * way as a gate holding them.
	 *
	 * @dataProvider paid_institution_cases
	 *
	 * @param string $mode               Access mode, 'gate' or 'custom'.
	 * @param bool   $paid_access_active Whether paid access is on.
	 * @param string $ip                 The visitor's IP address.
	 * @param bool   $sees_block         Whether the visitor sees the block.
	 */
	public function test_paid_institutions_let_a_signed_out_visitor_skip_registration( $mode, $paid_access_active, $ip, $sees_block ) {
		$rules = $this->registration_and_institution_rules( $this->make_campus_institution(), $paid_access_active );
		if ( 'gate' === $mode ) {
			$gate_id = $this->make_gate( false );
			update_post_meta( $gate_id, 'registration', $rules['registration'] );
			update_post_meta( $gate_id, 'custom_access', $rules['custom_access'] );
			$block = $this->make_block(
				'core/group',
				[
					'newspackAccessControlMode'    => 'gate',
					'newspackAccessControlGateIds' => [ $gate_id ],
				]
			);
		} else {
			$block = $this->make_block_with_rules( 'core/group', $rules );
		}

		$this->assertSame( $sees_block ? '<div>members</div>' : '', $this->render_for_signed_out_visitor_at( $block, $ip ) );
	}

	/**
	 * An excerpt holds no text from a block opened by the visitor's network. The
	 * markup around it is cached for every reader, so an on-campus visitor has to
	 * get the excerpt everyone else gets.
	 */
	public function test_excerpt_is_the_same_on_and_off_campus() {
		$rules   = $this->registration_and_institution_rules( $this->make_campus_institution(), true );
		$block   = $this->make_block_with_rules( 'core/group', $rules );
		$post_id = $this->factory->post->create(
			[
				'post_excerpt' => '',
				'post_content' => '<!-- wp:paragraph --><p>PUBLICTEXT</p><!-- /wp:paragraph -->'
					. '<!-- wp:group ' . wp_json_encode( $block['attrs'] ) . ' --><div class="wp-block-group">'
					. '<!-- wp:paragraph --><p>CAMPUSTEXT</p><!-- /wp:paragraph --></div><!-- /wp:group -->',
			]
		);
		// Block and excerpt in one request, so the excerpt can't reuse the access the
		// article page just worked out for this visitor.
		$visit = function () use ( $block, $post_id ) {
			return [
				Block_Visibility::filter_render_block( '<div>members</div>', $block ),
				get_the_excerpt( $post_id ),
			];
		};

		list( $block_on_campus, $on_campus )   = $this->run_for_signed_out_visitor_at( '10.1.2.3', $visit );
		list( $block_off_campus, $off_campus ) = $this->run_for_signed_out_visitor_at( '192.168.1.1', $visit );

		$this->assertSame( '<div>members</div>', $block_on_campus, 'The article page shows the block on campus.' );
		$this->assertSame( '', $block_off_campus );
		$this->assertStringContainsString( 'PUBLICTEXT', $on_campus );
		$this->assertStringNotContainsString( 'CAMPUSTEXT', $on_campus );
		$this->assertSame( $on_campus, $off_campus );
	}
}
