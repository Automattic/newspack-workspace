<?php
/**
 * Tests for the Metering class.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Metering;
use Newspack\Reader_Activation;
use Newspack\Site_Meter;

/**
 * Tests for the Metering class.
 */
class Test_Metering extends \WP_UnitTestCase {

	/**
	 * Gate IDs for cleanup.
	 *
	 * @var int[]
	 */
	protected $gate_ids = [];

	/**
	 * Post IDs for cleanup.
	 *
	 * @var int[]
	 */
	protected $post_ids = [];

	/**
	 * User IDs for cleanup.
	 *
	 * @var int[]
	 */
	protected $user_ids = [];

	/**
	 * Test reader email.
	 *
	 * @var string
	 */
	private static $reader_email = 'reader@metering-test.com';

	/**
	 * Turn the gating feature on, so the restriction path these tests wire up is
	 * reachable when this class runs on its own. The constant is process-wide and
	 * other content-gate suites define it too, so this only fixes the ordering.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Teardown after tests.
	 */
	public function tear_down() {
		remove_action( 'the_post', [ Content_Gate::class, 'restrict_post' ], 10 );
		remove_filter( 'newspack_content_gate_restrict_post', [ Metering::class, 'restrict_post' ] );
		$this->reset_gate_render_state();
		foreach ( $this->gate_ids as $gate_id ) {
			wp_delete_post( $gate_id, true );
		}
		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		foreach ( $this->user_ids as $user_id ) {
			wp_delete_user( $user_id );
		}
		wp_set_current_user( 0 );
		\Newspack\Content_Gate_Advanced_Settings::reset_cache();
		parent::tear_down();
	}

	/**
	 * Helper to create a gate with metering and verification settings.
	 *
	 * @param array $args {
	 *     Optional. Gate configuration.
	 *
	 *     @type bool   $require_verification Whether verification is required.
	 *     @type bool   $metering_enabled     Whether metering is enabled.
	 *     @type int    $metering_count       Number of metered views allowed.
	 *     @type string $metering_period      Metering period (day, week, month).
	 *     @type string $metering_scope       Whether the allowance comes from the site
	 *                                        meter ('site') or the gate ('gate').
	 * }
	 * @return int Gate ID.
	 */
	private function create_gate_with_settings( $args = [] ) {
		$defaults = [
			'require_verification' => false,
			'metering_enabled'     => true,
			'metering_count'       => 3,
			'metering_period'      => 'month',
			// These assert on each gate's own count, so they opt out. The shared path has
			// its own test class.
			'metering_scope'       => Site_Meter::SCOPE_GATE,
		];
		$args = wp_parse_args( $args, $defaults );

		$gate_id = Content_Gate::create_gate( [ 'title' => 'Test Gate' ] );
		$this->gate_ids[] = $gate_id;

		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'         => 'Test Gate',
				'status'        => 'publish',
				'priority'      => 0,
				'content_rules' => [
					[
						'slug'  => 'post_types',
						'value' => [ 'post' ],
					],
				],
				'registration'  => isset( $args['registration'] )
					? $this->with_metering_scope( $args['registration'], $args['metering_scope'] )
					: [
						'active'               => true,
						'metering'             => [
							'enabled' => $args['metering_enabled'],
							'count'   => $args['metering_count'],
							'period'  => $args['metering_period'],
							'scope'   => $args['metering_scope'],
						],
						'require_verification' => $args['require_verification'],
						'gate_id'              => 0,
					],
				'custom_access' => isset( $args['custom_access'] )
					? $this->with_metering_scope( $args['custom_access'], $args['metering_scope'] )
					: [
						'active'       => true,
						'metering'     => [
							'enabled' => $args['metering_enabled'],
							'count'   => $args['metering_count'],
							'period'  => $args['metering_period'],
							'scope'   => $args['metering_scope'],
						],
						'gate_id'      => 0,
						'access_rules' => [],
					],
			]
		);

		return $gate_id;
	}

	/**
	 * Stamp a metering scope onto an audience path that does not name one.
	 *
	 * Tests that hand-build a path assert on the count they wrote there, so they need
	 * that count to be the one in force. Without a scope the gate would fall through
	 * to the site meter and every such assertion would read the site's default.
	 *
	 * @param array  $section Registration or custom access settings.
	 * @param string $scope   Scope to apply when the section does not set one.
	 *
	 * @return array The settings, with a metering scope.
	 */
	private function with_metering_scope( $section, $scope ) {
		if ( isset( $section['metering'] ) && is_array( $section['metering'] ) && ! isset( $section['metering']['scope'] ) ) {
			$section['metering']['scope'] = $scope;
		}
		return $section;
	}

	/**
	 * Helper to register a reader user.
	 *
	 * @param string $email Reader email.
	 * @return int User ID.
	 */
	private function register_reader( $email = null ) {
		if ( ! $email ) {
			$email = self::$reader_email;
		}
		$user_id = Reader_Activation::register_reader( $email, 'Test Reader' );
		if ( $user_id && ! is_wp_error( $user_id ) ) {
			$this->user_ids[] = $user_id;
		}
		return $user_id;
	}

	/**
	 * Helper to create an admin user.
	 *
	 * @return int User ID.
	 */
	private function create_admin_user() {
		$user_id = wp_insert_user(
			[
				'user_login' => 'test-admin-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'admin-' . wp_generate_password( 6, false ) . '@test.com',
				'role'       => 'administrator',
			]
		);
		$this->user_ids[] = $user_id;
		return $user_id;
	}

	/**
	 * Helper to create an editor user.
	 *
	 * @return int User ID.
	 */
	private function create_editor_user() {
		$user_id = wp_insert_user(
			[
				'user_login' => 'test-editor-' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'editor-' . wp_generate_password( 6, false ) . '@test.com',
				'role'       => 'editor',
			]
		);
		$this->user_ids[] = $user_id;
		return $user_id;
	}

	/**
	 * Test that metering is blocked when gate requires verification and user is not verified.
	 */
	public function test_metering_blocked_when_unverified() {
		// Create a gate that requires verification.
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => true,
				'metering_enabled'     => true,
				'metering_count'       => 5,
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Register a reader but don't verify them.
		$user_id = $this->register_reader();
		wp_set_current_user( $user_id );

		$user = wp_get_current_user();

		// Verify the user is a reader and not verified.
		$this->assertTrue( Reader_Activation::is_user_reader( $user ), 'User should be a reader' );
		$this->assertFalse( Reader_Activation::is_reader_verified( $user ), 'Reader should not be verified' );

		// Verify the gate requires verification.
		$this->assertTrue( Content_Gate::requires_account_verification( $gate_id ), 'Gate should require verification' );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Metering should be blocked (return false).
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertFalse( $result, 'Metering should be blocked when gate requires verification and user is not verified' );
	}

	/**
	 * Test that metering works correctly when user is verified.
	 */
	public function test_metering_allowed_when_verified() {
		// Create a gate that requires verification.
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => true,
				'metering_enabled'     => true,
				'metering_count'       => 5,
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Register and verify the reader.
		$user_id = $this->register_reader( 'verified-reader@test.com' );
		wp_set_current_user( $user_id );

		$user = wp_get_current_user();
		Reader_Activation::set_reader_verified( $user );

		// Verify the user is verified.
		$this->assertTrue( Reader_Activation::is_reader_verified( $user ), 'Reader should be verified' );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Metering should be allowed.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertTrue( $result, 'Metering should be allowed when user is verified' );
	}

	/**
	 * Test that metering works when verification is not required.
	 */
	public function test_metering_allowed_when_verification_not_required() {
		// Create a gate that does NOT require verification.
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => false,
				'metering_enabled'     => true,
				'metering_count'       => 5,
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Register a reader but don't verify them.
		$user_id = $this->register_reader( 'unverified-no-req@test.com' );
		wp_set_current_user( $user_id );

		$user = wp_get_current_user();

		// Verify the user is not verified.
		$this->assertFalse( Reader_Activation::is_reader_verified( $user ), 'Reader should not be verified' );

		// Verify the gate does not require verification.
		$this->assertFalse( Content_Gate::requires_account_verification( $gate_id ), 'Gate should not require verification' );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Metering should be allowed since verification is not required.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertTrue( $result, 'Metering should be allowed when verification is not required' );
	}

	/**
	 * Test that non-reader users (administrators) are exempt from verification requirement.
	 *
	 * Following the pattern in WooCommerce_My_Account::is_user_verified(), non-reader users
	 * should be allowed through without verification since they have full access through
	 * other mechanisms.
	 */
	public function test_metering_allowed_for_admin_users() {
		// Create a gate that requires verification.
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => true,
				'metering_enabled'     => true,
				'metering_count'       => 5,
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Create an admin user.
		$admin_id = $this->create_admin_user();
		wp_set_current_user( $admin_id );

		$user = wp_get_current_user();

		// Verify the user is NOT a reader.
		$this->assertFalse( Reader_Activation::is_user_reader( $user ), 'Admin should not be a reader' );

		// is_reader_verified returns null for non-readers.
		$this->assertNull( Reader_Activation::is_reader_verified( $user ), 'is_reader_verified should return null for non-readers' );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Non-reader users are exempt from verification requirement.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertTrue( $result, 'Metering should be allowed for non-reader users (exempt from verification)' );
	}

	/**
	 * Test that non-reader users (editors) are exempt from verification requirement.
	 */
	public function test_metering_allowed_for_editor_users() {
		// Create a gate that requires verification.
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => true,
				'metering_enabled'     => true,
				'metering_count'       => 5,
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Create an editor user.
		$editor_id = $this->create_editor_user();
		wp_set_current_user( $editor_id );

		$user = wp_get_current_user();

		// Verify the user is NOT a reader.
		$this->assertFalse( Reader_Activation::is_user_reader( $user ), 'Editor should not be a reader' );

		// is_reader_verified returns null for non-readers.
		$this->assertNull( Reader_Activation::is_reader_verified( $user ), 'is_reader_verified should return null for non-readers' );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Non-reader users are exempt from verification requirement.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertTrue( $result, 'Metering should be allowed for editor users (exempt from verification)' );
	}

	/**
	 * Test metering behavior when gate_id is invalid (non-existent).
	 */
	public function test_metering_with_invalid_gate_id() {
		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Register a reader.
		$user_id = $this->register_reader( 'reader-invalid-gate@test.com' );
		wp_set_current_user( $user_id );

		// Use a non-existent gate ID.
		$invalid_gate_id = 999999;

		// Apply the filter with invalid gate ID.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $invalid_gate_id ) {
				return $invalid_gate_id;
			}
		);

		// With invalid gate, requires_account_verification should return false (default).
		$this->assertFalse( Content_Gate::requires_account_verification( $invalid_gate_id ), 'Invalid gate should not require verification' );

		// Metering settings should have default/empty values for invalid gate.
		$settings = Metering::get_registered_settings( $invalid_gate_id );
		$this->assertFalse( $settings['enabled'], 'Metering should be disabled for invalid gate' );

		// Metering should be blocked because settings show it's not enabled.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertFalse( $result, 'Metering should be blocked when gate does not exist' );
	}

	/**
	 * Test metering when metering is disabled.
	 */
	public function test_metering_disabled() {
		// Create a gate with metering disabled.
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => false,
				'metering_enabled'     => false,
				'metering_count'       => 0,
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Register a reader.
		$user_id = $this->register_reader( 'reader-disabled@test.com' );
		wp_set_current_user( $user_id );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Metering should be blocked because it's disabled.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertFalse( $result, 'Metering should be blocked when disabled' );
	}

	/**
	 * Test metering with zero count.
	 */
	public function test_metering_with_zero_count() {
		// Create a gate with metering enabled but count is 0.
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => false,
				'metering_enabled'     => true,
				'metering_count'       => 0,
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Register a reader.
		$user_id = $this->register_reader( 'reader-zero-count@test.com' );
		wp_set_current_user( $user_id );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Metering should be blocked because count is 0.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertFalse( $result, 'Metering should be blocked when count is zero' );
	}

	/**
	 * Test that metering respects the short-circuit filter.
	 */
	public function test_metering_short_circuit_filter() {
		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Register a reader.
		$user_id = $this->register_reader( 'reader-short-circuit@test.com' );
		wp_set_current_user( $user_id );

		// Apply the short-circuit filter to bypass metering.
		// The short-circuit runs before any gate checks, so no gate setup needed.
		add_filter(
			'newspack_content_gate_metering_short_circuit',
			function() {
				return true; // Any non-null value short-circuits.
			}
		);

		// Metering should be bypassed (return false) due to short-circuit.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertFalse( $result, 'Metering should be bypassed when short-circuit filter returns non-null' );

		// Clean up the filter.
		remove_all_filters( 'newspack_content_gate_metering_short_circuit' );
	}

	/**
	 * A callback can switch metering off for one post without switching it off for
	 * another, because the filter names the post being checked.
	 */
	public function test_metering_short_circuit_filter_receives_the_checked_post() {
		$gate_id       = $this->create_gate_with_settings();
		$article_id    = $this->factory->post->create();
		$other_post_id = $this->factory->post->create();
		array_push( $this->post_ids, $article_id, $other_post_id );

		wp_set_current_user( $this->register_reader() );
		add_filter( 'newspack_content_gate_post_id', fn() => $gate_id );
		add_filter(
			'newspack_content_gate_metering_short_circuit',
			fn( $short_circuit, $post_id ) => $post_id === $article_id ? true : $short_circuit,
			10,
			2
		);

		$this->assertFalse( Metering::is_logged_in_metering_allowed( $article_id ), 'Metering is off for the article.' );
		$this->assertTrue( Metering::is_logged_in_metering_allowed( $other_post_id ), 'A check for another post is not affected.' );
	}

	/**
	 * Every metering check names its post to the short-circuit filter. The front-end
	 * check is about the page, so it names the article even when a loop has moved the
	 * current post.
	 */
	public function test_every_metering_check_names_its_post_to_the_short_circuit_filter() {
		$article_id = $this->factory->post->create();
		$listed_id  = $this->factory->post->create();
		array_push( $this->post_ids, $article_id, $listed_id );

		$this->go_to( get_permalink( $article_id ) );
		$GLOBALS['post'] = get_post( $listed_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for a secondary loop.

		$checked_post_ids = [];
		add_filter(
			'newspack_content_gate_metering_short_circuit',
			function ( $short_circuit, $post_id ) use ( &$checked_post_ids ) {
				$checked_post_ids[] = $post_id;
				return true;
			},
			10,
			2
		);

		Metering::is_metering( $article_id );
		Metering::is_metering();
		Metering::is_logged_in_metering_allowed();
		Metering::is_frontend_metering();

		$this->assertSame( [ $article_id, $listed_id, $listed_id, $article_id ], $checked_post_ids );
	}

	/**
	 * On an archive the queried object is a term, whose ID can match an unrelated post,
	 * so the front-end check must not hand it to the filter.
	 */
	public function test_frontend_metering_does_not_ask_the_short_circuit_filter_on_archives() {
		$category_id = $this->factory->category->create();
		$this->post_ids[] = $this->factory->post->create( [ 'post_category' => [ $category_id ] ] );
		$this->go_to( get_category_link( $category_id ) );
		$this->assertTrue( is_category(), 'Precondition: the page is an archive.' );

		$filter_calls = did_filter( 'newspack_content_gate_metering_short_circuit' );

		$this->assertFalse( Metering::is_frontend_metering() );
		$this->assertSame( $filter_calls, did_filter( 'newspack_content_gate_metering_short_circuit' ) );
	}

	/**
	 * A secondary loop that leaves an open post as the current one doesn't change
	 * whether the article itself is metered.
	 */
	public function test_frontend_metering_checks_the_article_when_a_loop_has_moved_the_current_post() {
		$gate_id    = $this->create_gate_with_settings();
		$article_id = $this->factory->post->create();
		$open_id    = $this->factory->post->create();
		array_push( $this->post_ids, $article_id, $open_id );

		$this->go_to( get_permalink( $article_id ) );
		$GLOBALS['post'] = get_post( $open_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for a secondary loop.
		add_filter( 'newspack_content_gate_post_id', fn() => $gate_id );
		add_filter( 'newspack_is_post_restricted', fn( $restricted, $post_id ) => $post_id === $article_id, 10, 2 );

		$this->assertTrue( Metering::is_frontend_metering() );
	}

	/**
	 * Test that anonymous users are not allowed logged-in metering.
	 */
	public function test_metering_blocked_for_anonymous_users() {
		// Create a gate with metering enabled.
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => false,
				'metering_enabled'     => true,
				'metering_count'       => 5,
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Logged-in metering should be blocked for anonymous users.
		$result = Metering::is_logged_in_metering_allowed( $post_id );
		$this->assertFalse( $result, 'Logged-in metering should be blocked for anonymous users' );
	}

	/**
	 * Test that front-end metering settings fall back to registered settings if anonymous settings are not enabled.
	 */
	public function test_metering_settings_fall_back_to_registered_settings() {
		// Create a gate with metering enabled.
		$gate_id = $this->create_gate_with_settings(
			[
				'registration'  => [
					'active'   => false,
					'metering' => [
						'enabled' => false,
						'count'   => 0,
						'period'  => 'month',
					],
				],
				'custom_access' => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 5,
						'period'  => 'month',
					],
				],
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Set query to current post.
		global $wp_query;
		$wp_query = new \WP_Query( [ 'p' => $post_id ] );
		add_filter( 'newspack_is_post_restricted', '__return_true' );

		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Anonymous metering is not enabled.
		$anonymous_settings = Metering::get_anonymous_settings( $gate_id );
		$this->assertFalse( $anonymous_settings['enabled'], 'Anonymous settings should not be enabled' );

		// Registered metering is enabled.
		$registered_settings = Metering::get_registered_settings( $gate_id );
		$this->assertTrue( $registered_settings['enabled'], 'Registered settings should be enabled' );

		// Front-end metering should fall back to registered settings if anonymous settings are not enabled.
		$this->assertTrue( Metering::is_frontend_metering(), 'Front-end metering should fall back to registered settings if anonymous settings are not enabled' );
		$this->assertEquals( $registered_settings['count'], Metering::get_total_metered_views(), 'Total metered views should be the same as registered settings' );
	}

	/**
	 * Test that front-end metering does not fall back to registered settings when
	 * registered access is active but has metering disabled.
	 */
	public function test_metering_settings_do_not_fall_back_when_registration_is_active() {
		// Registered access active with metering OFF, paid access active with metering ON.
		$gate_id = $this->create_gate_with_settings(
			[
				'registration'  => [
					'active'   => true,
					'metering' => [
						// Metering is off, but a stale count remains stored from when it was on.
						'enabled' => false,
						'count'   => 2,
						'period'  => 'month',
					],
				],
				// Load-bearing: paid access must stay active with metering ON, since it is
				// the allowance the pre-fix code wrongly handed to anonymous readers.
				// Disabling either would make this test pass with the bug present.
				'custom_access' => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
					],
				],
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Set query to current post.
		global $wp_query;
		$wp_query = new \WP_Query( [ 'p' => $post_id ] );
		add_filter( 'newspack_is_post_restricted', '__return_true' );

		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Anonymous metering is not enabled, because registered access has metering off.
		$anonymous_settings = Metering::get_anonymous_settings( $gate_id );
		$this->assertFalse( $anonymous_settings['enabled'], 'Anonymous settings should not be enabled' );

		// Anonymous readers should hit the registered access gate immediately, without
		// borrowing the paid access metering allowance.
		$this->assertFalse( Metering::is_frontend_metering(), 'Front-end metering should not fall back to registered settings while registered access is active' );
		$this->assertFalse( Metering::get_total_metered_views(), 'Anonymous readers should have no metered views' );
	}

	/**
	 * Test that anonymous readers are still metered by registered access settings when
	 * registered access is active and its metering is enabled.
	 */
	public function test_anonymous_metering_uses_registration_settings_when_enabled() {
		// Both access rules active, each metering with a distinct count and period.
		$gate_id = $this->create_gate_with_settings(
			[
				'registration'  => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 1,
						'period'  => 'week',
					],
				],
				'custom_access' => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
					],
				],
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Set query to current post.
		global $wp_query;
		$wp_query = new \WP_Query( [ 'p' => $post_id ] );
		add_filter( 'newspack_is_post_restricted', '__return_true' );

		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Anonymous readers get the registered access allowance, not the paid access one.
		$this->assertTrue( Metering::is_frontend_metering(), 'Front-end metering should be enabled' );
		$this->assertEquals( 1, Metering::get_total_metered_views(), 'Anonymous readers should get the registered access count' );
		$this->assertEquals( 'week', Metering::get_metering_period( $post_id ), 'Anonymous readers should get the registered access period' );
	}

	/**
	 * Test that the metering period for logged-in readers comes from the paid access
	 * settings, which are what governs their metered views.
	 */
	public function test_metering_period_for_logged_in_readers_uses_paid_settings() {
		// Both access rules active, each metering with a distinct period.
		$gate_id = $this->create_gate_with_settings(
			[
				'registration'  => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 1,
						'period'  => 'week',
					],
				],
				'custom_access' => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
					],
				],
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Set query to current post.
		global $wp_query;
		$wp_query = new \WP_Query( [ 'p' => $post_id ] );
		add_filter( 'newspack_is_post_restricted', '__return_true' );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Log in a reader.
		$user_id = $this->register_reader();
		wp_set_current_user( $user_id );

		// The period must match the one the logged-in metering expiration is computed from.
		$this->assertEquals( 'month', Metering::get_metering_period( $post_id ), 'Logged-in readers should get the paid access period' );
		$this->assertEquals( 3, Metering::get_total_metered_views( true ), 'Logged-in readers should get the paid access count' );
	}

	/**
	 * Test that a logged-in reader who has not verified their email is governed by the
	 * registered access settings, not the paid access ones.
	 *
	 * Such a reader is shown the registered access gate layout, so the paid access
	 * allowance must not leak into the metering surfaces they see.
	 */
	public function test_unverified_reader_uses_registration_settings() {
		// Registered access active, verification required, metering OFF. Paid access
		// active with metering ON — the allowance that must not be borrowed.
		$gate_id = $this->create_gate_with_settings(
			[
				'registration'  => [
					'active'               => true,
					'require_verification' => true,
					'metering'             => [
						'enabled' => false,
						'count'   => 2,
						'period'  => 'week',
					],
				],
				'custom_access' => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
					],
				],
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Set query to current post.
		global $wp_query;
		$wp_query = new \WP_Query( [ 'p' => $post_id ] );
		add_filter( 'newspack_is_post_restricted', '__return_true' );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Register a reader but leave them unverified.
		$user_id = $this->register_reader( 'unverified-reader@metering-test.com' );
		wp_set_current_user( $user_id );
		$user = wp_get_current_user();
		$this->assertTrue( Reader_Activation::is_user_reader( $user ), 'User should be a reader' );
		$this->assertFalse( Reader_Activation::is_reader_verified( $user ), 'Reader should not be verified' );

		// The reader sees the registered access gate immediately - no metered views.
		$this->assertFalse( Metering::is_logged_in_metering_allowed( $post_id ), 'Unverified readers should not be metered' );

		// The metering surfaces must report the registered access settings, not the paid ones.
		$this->assertFalse( Metering::get_total_metered_views( true ), 'Unverified readers should not be offered the paid access allowance' );
		$this->assertEquals( 'week', Metering::get_metering_period( $post_id ), 'Unverified readers should get the registered access period' );
	}

	/**
	 * Test that a logged-in reader who HAS verified their email is still governed by the
	 * paid access settings on a gate that requires verification.
	 */
	public function test_verified_reader_uses_paid_settings() {
		$gate_id = $this->create_gate_with_settings(
			[
				'registration'  => [
					'active'               => true,
					'require_verification' => true,
					'metering'             => [
						'enabled' => false,
						'count'   => 2,
						'period'  => 'week',
					],
				],
				'custom_access' => [
					'active'   => true,
					'metering' => [
						'enabled' => true,
						'count'   => 3,
						'period'  => 'month',
					],
				],
			]
		);

		// Create a post.
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// Set query to current post.
		global $wp_query;
		$wp_query = new \WP_Query( [ 'p' => $post_id ] );
		add_filter( 'newspack_is_post_restricted', '__return_true' );

		// Apply the filter to control the gate context for testing.
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);

		// Register and verify the reader.
		$user_id = $this->register_reader( 'verified-reader@metering-test.com' );
		Reader_Activation::set_reader_verified( $user_id );
		wp_set_current_user( $user_id );
		$this->assertTrue( Reader_Activation::is_reader_verified( wp_get_current_user() ), 'Reader should be verified' );

		// Past the registration wall, so the paid access settings govern.
		$this->assertEquals( 3, Metering::get_total_metered_views( true ), 'Verified readers should get the paid access count' );
		$this->assertEquals( 'month', Metering::get_metering_period( $post_id ), 'Verified readers should get the paid access period' );
	}

	/**
	 * Metering switched on with 0 free views gates every reader on their first view, so
	 * it is metering in name only - the countdown banner has nothing to count down (NPPD-2056).
	 */
	public function test_a_gate_granting_no_free_views_does_not_meter() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 0 ] );

		$this->assertFalse( Metering::offers_metering( $gate_id, false ), 'Metering enabled with 0 free views does not meter' );
	}

	/**
	 * A count belonging to a section whose metering is switched off must not rescue
	 * another section that meters 0 views.
	 */
	public function test_a_disabled_sections_count_does_not_rescue_another() {
		$gate_id = $this->create_gate_with_settings(
			[
				// Anonymous readers: a leftover count, but metering switched off.
				'registration'  => [
					'active'               => true,
					'metering'             => [
						'enabled' => false,
						'count'   => 3,
						'period'  => 'month',
					],
					'require_verification' => false,
					'gate_id'              => 0,
				],
				// Registered readers: metering on, but no free views to give.
				'custom_access' => [
					'active'       => true,
					'metering'     => [
						'enabled' => true,
						'count'   => 0,
						'period'  => 'month',
					],
					'gate_id'      => 0,
					'access_rules' => [],
				],
			]
		);

		$this->assertFalse( Metering::offers_metering( $gate_id, false ), 'Signed-out readers are not metered' );
		$this->assertFalse( Metering::offers_metering( $gate_id, true ), 'Signed-in readers are not metered' );
	}

	/**
	 * The default layout a new gate generates has to match what the gate actually grants.
	 * A paid tier that is active but meters 0 free views gates every reader immediately, so
	 * its registration layout must not advertise "free articles" it never delivers - a
	 * metering paid tier still gets the metering layout (NPPD-2056).
	 */
	public function test_zero_view_paid_tier_generates_a_non_metering_layout() {
		$metered_gate_id = $this->create_gate_generating_layouts( 3 );
		$gated_gate_id   = $this->create_gate_generating_layouts( 0 );

		$this->assertStringContainsString(
			'free article',
			$this->get_registration_layout_content( $metered_gate_id ),
			'A metering paid tier advertises its free articles'
		);
		$this->assertStringNotContainsString(
			'free article',
			$this->get_registration_layout_content( $gated_gate_id ),
			'A paid tier granting 0 free views must not advertise free articles it never delivers'
		);
	}

	/**
	 * The excerpt printed for the frontend metering script leaves the gate content
	 * pipeline already rendered. Running that pipeline over it again re-renders blocks and
	 * re-expands shortcodes, and — do_blocks() suppresses wpautop only while block
	 * delimiters are still there — reflows markup the first pass deliberately spared.
	 */
	public function test_metering_excerpt_applies_the_gate_content_filter_once() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 3 ] );

		$post_id = $this->factory->post->create(
			[
				'post_content' => "<!-- wp:paragraph -->\n<p>First paragraph.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Second paragraph.</p>\n<!-- /wp:paragraph -->",
			]
		);
		$this->post_ids[] = $post_id;

		$layout_id = $this->factory->post->create( [ 'post_type' => Content_Gate::GATE_LAYOUT_CPT ] );
		$this->post_ids[] = $layout_id;
		update_post_meta( $layout_id, 'style', 'inline' );
		update_post_meta( $layout_id, 'use_more_tag', false );
		update_post_meta( $layout_id, 'visible_paragraphs', 2 );

		$this->go_to( get_permalink( $post_id ) );
		wp_set_current_user( 0 );
		add_filter( 'newspack_is_post_restricted', '__return_true' );
		add_filter(
			'newspack_content_gate_post_id',
			function() use ( $gate_id ) {
				return $gate_id;
			}
		);
		add_filter(
			'newspack_content_gate_layout_id',
			function() use ( $layout_id ) {
				return $layout_id;
			}
		);

		$applications        = 0;
		$count_applications  = function( $content ) use ( &$applications ) {
			++$applications;
			return $content;
		};
		add_filter( 'newspack_gate_content', $count_applications, 1 );

		// The settings travel as a printed JSON element, so capture what enqueue_scripts() echoes.
		ob_start();
		try {
			Metering::enqueue_scripts();
		} finally {
			$printed_settings = ob_get_clean();
			remove_filter( 'newspack_gate_content', $count_applications, 1 );
		}

		$this->assertStringContainsString( 'First paragraph.', $printed_settings, 'The metering settings element should carry the restricted post excerpt' );
		$this->assertSame( 1, $applications, 'The metering excerpt should pass through the newspack_gate_content pipeline exactly once' );
	}

	/**
	 * The allowance has to reach the browser as data, not as a script. An executable tag is
	 * one a performance optimizer may hold back or reorder, and the meter is the only thing
	 * withholding the article: metering makes the server send it in full (NPPD-2281).
	 */
	public function test_metering_allowance_is_printed_as_parseable_non_executable_data() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 2 ] );

		$post_id = $this->factory->post->create(
			[
				'post_content' => "<!-- wp:paragraph -->\n<p>First paragraph.</p>\n<!-- /wp:paragraph -->",
			]
		);
		$this->post_ids[] = $post_id;

		$this->go_to( get_permalink( $post_id ) );
		wp_set_current_user( 0 );
		add_filter( 'newspack_is_post_restricted', '__return_true' );
		add_filter(
			'newspack_content_gate_post_id',
			function () use ( $gate_id ) {
				return $gate_id;
			}
		);

		ob_start();
		Metering::enqueue_scripts();
		$printed_settings = ob_get_clean();

		$this->assertStringContainsString( 'type="application/json"', $printed_settings, 'The allowance must be printed as data an optimizer will not execute' );

		// The literal, not the constant: the element ID is a DOM contract the frontend and a
		// site's optimizer allowlist both key on, so a rename has to fail here.
		$this->assertStringContainsString( 'id="newspack-content-gate-metering-settings"', $printed_settings, 'The allowance element ID is a DOM contract and must not change silently' );

		preg_match( '#<script[^>]*id="' . Metering::SETTINGS_ELEMENT_ID . '"[^>]*>(.*?)</script>#s', $printed_settings, $matches );
		$this->assertNotEmpty( $matches, 'The allowance element should be printed under the shared element ID' );

		$decoded_allowance = json_decode( $matches[1], true );
		$this->assertIsArray( $decoded_allowance, 'The printed allowance should survive as parseable JSON' );
		$this->assertSame( 2, $decoded_allowance['count'], 'The printed allowance should carry the gate\'s free-view count' );
		$this->assertSame( $post_id, $decoded_allowance['post_id'], 'The printed allowance should carry the post being metered' );
		$this->assertSame( Metering::get_expiration_time( 'month' ), $decoded_allowance['expiration'], 'The printed allowance should carry the reset the signed-in meter uses' );
		$this->assertSame( Metering::get_expiration_time( 'month', $decoded_allowance['expiration'] ), $decoded_allowance['next_expiration'], 'The printed allowance should carry the reset after it, for a page served from cache' );
	}

	/**
	 * Anyone can read the page source of a metered article, so the publisher's own settings,
	 * which name audiences in their email provider, stay out of it.
	 */
	public function test_metering_data_does_not_expose_newsletter_audiences() {
		$gate_id          = $this->create_gate_with_settings( [ 'metering_count' => 2 ] );
		$post_id          = $this->factory->post->create();
		$this->post_ids[] = $post_id;
		\Newspack\Content_Gate_Advanced_Settings::update_settings(
			[
				'newsletter_link_paid_audiences' => [
					[
						'provider'   => 'mailchimp',
						'list_id'    => 'main',
						'sublist_id' => '7',
						'label'      => 'Lapsed donors',
					],
				],
			]
		);

		$this->go_to( get_permalink( $post_id ) );
		wp_set_current_user( 0 );
		add_filter( 'newspack_is_post_restricted', '__return_true' );
		add_filter( 'newspack_content_gate_post_id', fn() => $gate_id );

		ob_start();
		Metering::enqueue_scripts();
		$printed_settings = ob_get_clean();

		$this->assertStringContainsString( Metering::SETTINGS_ELEMENT_ID, $printed_settings, 'The page should carry the metering data' );
		$this->assertStringNotContainsString( 'Lapsed donors', $printed_settings, 'The page should not name the audiences' );
	}

	/**
	 * Every meter resets at midnight in the site's time zone, and a weekly meter on the day
	 * the site's week starts (Settings > General), so signed-in and signed-out readers share
	 * one boundary a publisher can predict (NPPD-2484).
	 */
	public function test_meters_reset_at_midnight_on_the_sites_calendar() {
		update_option( 'timezone_string', 'America/New_York' );
		$site_time = function ( $datetime ) {
			return ( new \DateTimeImmutable( $datetime, wp_timezone() ) )->getTimestamp();
		};
		$wednesday_noon = $site_time( '2026-10-21 12:00' );

		update_option( 'start_of_week', 0 );
		$this->assertSame( $site_time( '2026-10-25 00:00' ), Metering::get_expiration_time( 'week', $wednesday_noon ), 'A week that starts on Sunday should reset at midnight on Sunday' );

		update_option( 'start_of_week', 1 );
		$this->assertSame( $site_time( '2026-10-26 00:00' ), Metering::get_expiration_time( 'week', $wednesday_noon ), 'A week that starts on Monday should reset at midnight on Monday' );
		$this->assertSame( $site_time( '2026-11-02 00:00' ), Metering::get_expiration_time( 'week', $site_time( '2026-10-26 00:00' ) ), 'A meter starting on the first day of the week should run to the next one' );

		// Already November 1 in UTC, still October 31 on the site.
		$halloween_late = $site_time( '2026-10-31 23:30' );
		$this->assertSame( $site_time( '2026-11-01 00:00' ), Metering::get_expiration_time( 'day', $halloween_late ), 'A daily meter should reset at the site\'s midnight' );
		$this->assertSame( $site_time( '2026-11-01 00:00' ), Metering::get_expiration_time( 'month', $halloween_late ), 'A monthly meter should reset at the site\'s midnight on the 1st' );

		// Havana's clock skips from 00:00 to 01:00 on 2026-03-08, the day the reset is computed on.
		update_option( 'timezone_string', 'America/Havana' );
		$this->assertSame( $site_time( '2026-03-09 00:00' ), Metering::get_expiration_time( 'day', $site_time( '2026-03-08 10:00' ) ), 'A reset computed on a day with no midnight should still land at midnight' );
	}

	/**
	 * A signed-in reader's views are cleared only once the reset stored with them has
	 * passed. A stored reset later than the site's, such as after a change to the week
	 * start, moves to the site's without clearing the views.
	 */
	public function test_logged_in_meter_keeps_views_until_its_stored_reset_passes() {
		$gate_id = $this->create_gate_with_settings(
			[
				'require_verification' => false,
				'metering_count'       => 2,
			]
		);
		add_filter(
			'newspack_content_gate_post_id',
			function () use ( $gate_id ) {
				return $gate_id;
			}
		);
		$user_id = $this->register_reader( 'reset-boundary@example.test' );
		wp_set_current_user( $user_id );
		$user_meta_key = Metering::METERING_META_KEY . '_' . Metering::get_meter_key( $gate_id, true );

		$unread_post_id   = $this->factory->post->create();
		$this->post_ids[] = $unread_post_id;
		update_user_meta(
			$user_id,
			$user_meta_key,
			[
				'content'    => [ 101, 102 ],
				'expiration' => time() + YEAR_IN_SECONDS,
			]
		);
		$this->assertFalse( Metering::is_logged_in_metering_allowed( $unread_post_id ), 'Views counted before a reset that has not passed should still use up the allowance' );
		$this->assertSame( Metering::get_expiration_time( 'month' ), get_user_meta( $user_id, $user_meta_key, true )['expiration'], 'A stored reset later than the site\'s should move to the site\'s' );

		$next_unread_post_id = $this->factory->post->create();
		$this->post_ids[]    = $next_unread_post_id;
		update_user_meta(
			$user_id,
			$user_meta_key,
			[
				'content'    => [ 101, 102 ],
				'expiration' => time() - MINUTE_IN_SECONDS,
			]
		);
		$this->assertTrue( Metering::is_logged_in_metering_allowed( $next_unread_post_id ), 'Views counted before a reset that has passed should be cleared' );
		$this->assertSame( Metering::get_expiration_time( 'month' ), get_user_meta( $user_id, $user_meta_key, true )['expiration'], 'The meter should move to the site\'s next reset' );
	}

	/**
	 * Create a gate the way the wizard does - passing full settings to create_gate() so the
	 * default layouts are generated against the gate's real metering, not empty defaults.
	 *
	 * @param int $custom_access_count Free views the paid tier grants.
	 *
	 * @return int Gate ID.
	 */
	private function create_gate_generating_layouts( $custom_access_count ) {
		$metering = [
			'enabled' => true,
			'count'   => $custom_access_count,
			'period'  => 'month',
		];
		$gate_id  = Content_Gate::create_gate(
			[
				'title'         => 'Test Gate',
				'registration'  => [
					'active'   => true,
					'metering' => $metering,
					'gate_id'  => 0,
				],
				'custom_access' => [
					'active'       => true,
					'metering'     => $metering,
					'gate_id'      => 0,
					'access_rules' => [],
				],
			]
		);
		$this->gate_ids[] = $gate_id;
		return $gate_id;
	}

	/**
	 * An integration that gates its own embed — an audio player, a video — hooks
	 * 'the_content' above Content_Gate::RESTRICTION_PRIORITY and asks
	 * Metering::is_metering() whether this reader may have it. The server-side
	 * teaser reaches such a callback as the locked view (NPPD-2096); the excerpt
	 * the frontend strategy swaps in once the meter is spent has to as well, or
	 * the embed plays on past the paywall.
	 *
	 * Both halves ride on the one substitution: the callback has to run over the
	 * excerpt at all, and it has to see metering answering false while it does.
	 */
	public function test_metered_excerpt_reaches_third_party_gating_as_the_locked_view() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 1 ] );
		$post_id = $this->factory->post->create(
			[
				'post_content' => '<p>[PLAYER] Opening paragraph.</p><p>Second paragraph.</p><p>Third paragraph.</p>',
			]
		);
		$this->post_ids[] = $post_id;

		$this->go_to_metered_post( $post_id, $gate_id );

		add_filter(
			'the_content',
			function ( $content ) {
				return str_replace( '[PLAYER]', Metering::is_metering() ? '[PLAYER]' : '[CTA]', $content );
			},
			999999
		);

		$excerpt = Metering::get_metered_excerpt( get_post( $post_id ) );

		$this->assertStringContainsString( '[CTA]', $excerpt, 'The metered excerpt should reach the integration with metering off, so it swaps its embed for the CTA.' );
		$this->assertStringNotContainsString( '[PLAYER]', $excerpt, 'The metered excerpt should not carry the ungated embed.' );
	}

	/**
	 * The excerpt is handed only the callbacks that would have run after the
	 * server-side teaser was substituted in. Anything at or below the substitution
	 * priority — ad inserters, prompt injectors — never sees a teaser today and
	 * must not start seeing this one.
	 */
	public function test_metered_excerpt_skips_filters_below_the_restriction_priority() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 1 ] );
		$post_id = $this->factory->post->create( [ 'post_content' => '<p>Opening paragraph.</p>' ] );
		$this->post_ids[] = $post_id;

		$this->go_to_metered_post( $post_id, $gate_id );

		$append = function ( $marker ) {
			return function ( $content ) use ( $marker ) {
				return $content . $marker;
			};
		};
		add_filter( 'the_content', $append( '[EARLY]' ), Content_Gate::RESTRICTION_PRIORITY );
		add_filter( 'the_content', $append( '[LATE]' ), Content_Gate::RESTRICTION_PRIORITY + 1 );

		$excerpt = Metering::get_metered_excerpt( get_post( $post_id ) );

		$this->assertStringContainsString( '[LATE]', $excerpt, 'Filters above the substitution priority process the excerpt.' );
		$this->assertStringNotContainsString( '[EARLY]', $excerpt, 'Filters at or below the substitution priority do not.' );
	}

	/**
	 * The short-circuit is scoped to the excerpt build. A late callback that throws
	 * must not leave it behind: metering would then report itself off for the rest of
	 * the request, and the gate would stop metering anyone.
	 */
	public function test_metered_excerpt_removes_its_metering_short_circuit_when_a_filter_throws() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 1 ] );
		$post_id = $this->factory->post->create( [ 'post_content' => '<p>Opening paragraph.</p>' ] );
		$this->post_ids[] = $post_id;

		$this->go_to_metered_post( $post_id, $gate_id );

		add_filter(
			'the_content',
			// phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn -- Throwing is what this test is about.
			function () {
				throw new \RuntimeException( 'third-party filter blew up' );
			},
			Content_Gate::RESTRICTION_PRIORITY + 1
		);

		try {
			Metering::get_metered_excerpt( get_post( $post_id ) );
			$this->fail( 'The exception should propagate rather than be swallowed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertTrue( Metering::is_frontend_metering(), 'Metering should answer for the request again once the excerpt build has unwound.' );
		}
	}

	/**
	 * A per-post integration decides whether to lock its embed by asking which post
	 * it is on. Server-side it reads that inside a real 'the_content' pass, where
	 * the article is the current post; the excerpt is built at wp_footer, where the
	 * global may be on whatever a widget's secondary loop left behind. It has to see
	 * the metered post there too, or it skips an excerpt it believes belongs to
	 * someone else — and the caller's own loop state has to survive the build.
	 */
	public function test_metered_excerpt_runs_late_filters_with_the_metered_post_current() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 1 ] );
		$post_id = $this->factory->post->create( [ 'post_content' => '<p>[PLAYER] Opening paragraph.</p>' ] );
		$other_id = $this->factory->post->create( [ 'post_content' => '<p>A sidebar post.</p>' ] );
		$this->post_ids[] = $post_id;
		$this->post_ids[] = $other_id;

		$this->go_to_metered_post( $post_id, $gate_id );

		add_filter(
			'the_content',
			function ( $content ) use ( $post_id ) {
				return get_the_ID() === $post_id ? str_replace( '[PLAYER]', '[CTA]', $content ) : $content;
			},
			Content_Gate::RESTRICTION_PRIORITY + 1
		);

		$GLOBALS['post'] = get_post( $other_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The drifted global this defends against.

		$excerpt = Metering::get_metered_excerpt( get_post( $post_id ) );

		$this->assertStringContainsString( '[CTA]', $excerpt, 'The integration should see the metered post as the current one and lock its embed.' );
		$this->assertSame( $other_id, get_the_ID(), 'The global post the build displaced should be put back.' );
	}

	/**
	 * A late callback that builds the excerpt again must not take the outer build's
	 * metering short-circuit with it when it unwinds: the outer excerpt — the one
	 * actually served — would then be composed with metering answering true, which
	 * is an ungated embed for a reader who is out of views.
	 */
	public function test_metered_excerpt_keeps_its_short_circuit_through_a_reentrant_filter() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 1 ] );
		$post_id = $this->factory->post->create( [ 'post_content' => '<p>[PLAYER] Opening paragraph.</p>' ] );
		$this->post_ids[] = $post_id;

		$this->go_to_metered_post( $post_id, $gate_id );

		add_filter(
			'the_content',
			function ( $content ) use ( $post_id ) {
				static $reentered = false;
				if ( ! $reentered ) {
					$reentered = true;
					Metering::get_metered_excerpt( get_post( $post_id ) );
				}
				return str_replace( '[PLAYER]', Metering::is_metering() ? '[PLAYER]' : '[CTA]', $content );
			},
			Content_Gate::RESTRICTION_PRIORITY + 1
		);

		$excerpt = Metering::get_metered_excerpt( get_post( $post_id ) );

		$this->assertStringContainsString( '[CTA]', $excerpt, 'The nested build should leave the outer short-circuit in place.' );
	}

	/**
	 * The excerpt is the teaser alone. Content_Gate's closing 'the_content' callback
	 * is what would append the gate: it runs at PHP_INT_MAX — above the priority
	 * apply_late_content_filters() dispatches from — and appends whatever restriction
	 * the request has recorded for the current post. Skipping that callback is what
	 * keeps the gate out of the string the browser swaps in, whatever the request
	 * happens to be carrying by the time the excerpt is built.
	 */
	public function test_metered_excerpt_excludes_the_gate_markup() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 1 ] );
		$post_id = $this->factory->post->create( [ 'post_content' => '<p>Opening paragraph.</p>' ] );
		$this->post_ids[] = $post_id;

		$this->go_to_metered_post( $post_id, $gate_id );

		$restricted_content = new \ReflectionProperty( Content_Gate::class, 'restricted_content' );
		$restricted_content->setAccessible( true );
		$restricted_content->setValue(
			null,
			[
				$post_id => [
					'teaser' => '<p>Opening paragraph.</p>',
					'gate'   => '<div>[GATE]</div>',
				],
			]
		);

		try {
			$excerpt = Metering::get_metered_excerpt( get_post( $post_id ) );
		} finally {
			$restricted_content->setValue( null, [] );
		}

		$this->assertStringContainsString( 'Opening paragraph.', $excerpt, 'The metered excerpt is the teaser.' );
		$this->assertStringNotContainsString( '[GATE]', $excerpt, 'The metered excerpt must not carry the gate markup.' );
	}

	/**
	 * Building the excerpt must not restrict the post it describes.
	 *
	 * Content_Gate::restrict_post() listens on 'the_post', and at wp_footer on a
	 * frontend-metered post none of its guards bail: no gate render has been
	 * claimed (the frontend strategy renders none server-side), the metered post
	 * is the main query's post, and the build's own metering short-circuit makes
	 * should_restrict_post() answer true. Restricting there rewrites the post
	 * object, leaves Content_Gate::$is_content_locked set for the rest of the
	 * request — the flag the comment filters key on, whose contract is that a
	 * still-readable metered post is left alone — and folds the gate into the very
	 * string the browser swaps in, doubling the gate on a short post whose teaser
	 * is its whole body.
	 *
	 * Wired here the way production wires it, which the other tests in this class
	 * do not need: 'the_post' carries no listener and metering answers no
	 * restriction filter unless a test says so.
	 */
	public function test_metered_excerpt_does_not_restrict_the_post_it_describes() {
		$gate_id = $this->create_gate_with_settings( [ 'metering_count' => 1 ] );
		// One paragraph, fewer than the layout's visible_paragraphs, so the teaser is
		// the whole post and anything the gate adds to it is unambiguous.
		$post_id          = $this->factory->post->create( [ 'post_content' => '<p>The only paragraph.</p>' ] );
		$this->post_ids[] = $post_id;

		$this->go_to_metered_post( $post_id, $gate_id );
		$this->wire_production_restriction();

		$the_post_dispatches = 0;
		add_action(
			'the_post',
			function () use ( &$the_post_dispatches ) {
				$the_post_dispatches++;
			}
		);

		$excerpt = Metering::get_metered_excerpt( get_post( $post_id ) );

		$this->assertSame( 0, $the_post_dispatches, 'Building the excerpt must not announce a post to the loop — setup_postdata() dispatches this action.' );
		$this->assertStringNotContainsString( 'newspack-content-gate__inline-gate', $excerpt, 'The metered excerpt must not carry the gate markup.' );
		$this->assertFalse( $this->get_gate_property( 'is_content_locked' ), 'Building the excerpt must leave the request unlocked — the comment filters read that flag.' );
	}

	/**
	 * The same restriction has a second way in, and closing the first does not
	 * close it: a late 'the_content' callback that runs a secondary loop — a
	 * related-posts list, an ad inserter — ends it with wp_reset_postdata(), which
	 * re-fires 'the_post' for the main post. Metering is short-circuited off for
	 * the build, so the restriction that would normally decline runs instead. The
	 * excerpt string is already composed by then, so what leaks is the request
	 * state: Content_Gate's content-locked flag, which the comment filters read, is
	 * left set for a reader the gate has not actually locked out.
	 */
	public function test_metered_excerpt_survives_a_secondary_loop_in_a_late_filter() {
		$gate_id          = $this->create_gate_with_settings( [ 'metering_count' => 1 ] );
		$post_id          = $this->factory->post->create( [ 'post_content' => '<p>The only paragraph.</p>' ] );
		$this->post_ids[] = $post_id;

		$this->go_to_metered_post( $post_id, $gate_id );
		$this->wire_production_restriction();

		add_filter(
			'the_content',
			function ( $content ) {
				$related = new \WP_Query( [ 'posts_per_page' => 1 ] );
				while ( $related->have_posts() ) {
					$related->the_post();
				}
				wp_reset_postdata();
				return $content;
			},
			Content_Gate::RESTRICTION_PRIORITY + 1
		);

		Metering::get_metered_excerpt( get_post( $post_id ) );

		$this->assertFalse( $this->get_gate_property( 'is_content_locked' ), 'A secondary loop inside the excerpt build must not lock the request.' );
	}

	/**
	 * Register the restriction path the way production does — Content_Gate on
	 * 'the_post', metering answering the restriction filter. The test bootstrap
	 * runs neither class's init(), so nothing here is wired unless a test asks
	 * for it. Removed again in tear_down().
	 */
	private function wire_production_restriction() {
		$this->reset_gate_render_state();
		add_action( 'the_post', [ Content_Gate::class, 'restrict_post' ], 10, 2 );
		add_filter( 'newspack_content_gate_restrict_post', [ Metering::class, 'restrict_post' ] );
	}

	/**
	 * Read one of Content_Gate's private render-time statics.
	 *
	 * @param string $property Property name.
	 *
	 * @return mixed
	 */
	private function get_gate_property( $property ) {
		$reflection = new \ReflectionProperty( Content_Gate::class, $property );
		$reflection->setAccessible( true );
		return $reflection->getValue();
	}

	/**
	 * Clear the render-time statics Content_Gate carries across a request, so a
	 * gate another test claimed cannot stand in for the guard under test here.
	 */
	private function reset_gate_render_state() {
		foreach ( [ 'gate_rendered', 'is_gated', 'is_content_locked' ] as $property ) {
			$reflection = new \ReflectionProperty( Content_Gate::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, false );
		}
		$reflection = new \ReflectionProperty( Content_Gate::class, 'restricted_content' );
		$reflection->setAccessible( true );
		$reflection->setValue( null, [] );
	}

	/**
	 * Put an anonymous reader on a post the given gate meters, the only state the
	 * frontend metering strategy — and so the excerpt it carries — exists in.
	 *
	 * @param int $post_id Post ID.
	 * @param int $gate_id Gate ID.
	 */
	private function go_to_metered_post( $post_id, $gate_id ) {
		// go_to() rather than a hand-built WP_Query: it assigns $wp_the_query as
		// well, so is_main_query() answers true. Everything Content_Gate does on
		// the front end is behind that guard, so a query that is not the main one
		// leaves the code under test unreachable.
		$this->go_to( get_permalink( $post_id ) );
		$GLOBALS['wp_query']->the_post();
		wp_set_current_user( 0 );

		// The layout carries the excerpt's own settings — how many paragraphs survive
		// the cut — and is normally resolved by the restriction evaluation this class
		// stands in for, so it has to be named alongside the gate.
		$registration_layout_id = Content_Gate::get_registration_settings( $gate_id )['gate_layout_id'] ?? 0;

		add_filter( 'newspack_is_post_restricted', '__return_true' );
		add_filter(
			'newspack_content_gate_post_id',
			function () use ( $gate_id ) {
				return $gate_id;
			}
		);
		add_filter(
			'newspack_content_gate_layout_id',
			function () use ( $registration_layout_id ) {
				return $registration_layout_id;
			}
		);
		$this->assertTrue( Metering::is_frontend_metering(), 'The reader should be on the frontend metering strategy.' );
	}

	/**
	 * The post content of the registration-mode layout a gate generated on save.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return string
	 */
	private function get_registration_layout_content( $gate_id ) {
		$layout_id = Content_Gate::get_registration_settings( $gate_id )['gate_layout_id'] ?? 0;
		return $layout_id ? (string) get_post_field( 'post_content', $layout_id ) : '';
	}
}
