<?php
/**
 * Tests for the Premium_Newsletters class.
 *
 * @package Newspack\Tests\Content_Gate
 * @group premium-newsletters
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Content_Restriction_Control;
use Newspack\Content_Rules;
use Newspack\Data_Events;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Premium_Newsletters;
use Newspack\Reader_Activation;

/**
 * Tests for the Premium_Newsletters class.
 *
 * @group premium-newsletters
 */
class Newspack_Test_Premium_Newsletters extends \WP_UnitTestCase {

	use \Newspack\Tests\Content_Gate\Traits\Trait_Restriction_Cache_Test;

	/**
	 * Product ID the one-time purchase gates in Group I name.
	 */
	const ONE_TIME_PRODUCT_ID = 300;

	/**
	 * Gate IDs created during tests.
	 *
	 * @var int[]
	 */
	private $gate_ids = [];

	/**
	 * Post IDs created during tests.
	 *
	 * @var int[]
	 */
	private $post_ids = [];

	/**
	 * Callbacks hooked to wcs_get_users_subscriptions by create_gifted_subscription().
	 *
	 * @var callable[]
	 */
	private $gift_filters = [];

	/**
	 * Set up before all tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/newsletters-namespaced-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 2 ) . '/mocks/wcs-gifting-mock.php';
		if ( ! post_type_exists( \Newspack\Newsletters\Subscription_Lists::CPT ) ) {
			register_post_type( \Newspack\Newsletters\Subscription_Lists::CPT );
		}
	}

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();
		// Post IDs are reused across test cases (each case is rolled back), so a
		// gate lookup cached for the same ID by an earlier case would otherwise be
		// served here — reporting "no gates" for a post that has one.
		$this->reset_restriction_cache();
		// The gifting stub's recipient map is static and shared with other test files.
		\WCS_Gifting::$recipients = [];
		global $orders_database;
		$orders_database = [];
		\Newspack_Newsletters_Contacts::reset_calls();
		\Newspack_Newsletters_Subscription::reset_calls();
		// Readers here start with the seed done; Group L starts it over.
		update_option( Premium_Newsletters::SEED_OPTION, Premium_Newsletters::SEED_DONE );
		$this->set_seed_limits( null, null );
		$this->reset_gate_lookups();
		$refusal_prop = new \ReflectionProperty( Premium_Newsletters::class, 'sign_up_refusal' );
		$refusal_prop->setAccessible( true );
		$refusal_prop->setValue( null, '' );
		$refusal_email_prop = new \ReflectionProperty( Premium_Newsletters::class, 'sign_up_refusal_email' );
		$refusal_email_prop->setAccessible( true );
		$refusal_email_prop->setValue( null, '' );

		// Content_Restriction_Control memoizes per post for the life of the request.
		// PHPUnit shares one process across the suite, so without this the maps
		// carry entries keyed by post IDs that later tests reuse, and a test passes
		// or fails depending on where its fixtures land in the auto-increment
		// sequence. Five sibling test files in this directory reset the same four.
		foreach ( [ 'post_gate_id_map', 'post_gate_layout_id_map', 'post_gates_map', 'term_descendants_map' ] as $cache_property ) {
			$cache_property_reflection = new \ReflectionProperty( Content_Restriction_Control::class, $cache_property );
			$cache_property_reflection->setAccessible( true );
			$cache_property_reflection->setValue( null, [] );
		}
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down() {
		foreach ( $this->gate_ids as $id ) {
			wp_delete_post( $id, true );
		}
		$this->gate_ids = [];
		foreach ( $this->post_ids as $id ) {
			wp_delete_post( $id, true );
		}
		$this->post_ids = [];
		foreach ( $this->gift_filters as $gift_filter ) {
			remove_filter( 'wcs_get_users_subscriptions', $gift_filter, 10 );
		}
		$this->gift_filters       = [];
		\WCS_Gifting::$recipients = [];
		global $subscriptions_database, $orders_database;
		$subscriptions_database = [];
		$orders_database        = [];
		wp_clear_scheduled_hook( Premium_Newsletters::SCHEDULED_HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Premium_Newsletters::SCHEDULED_HOOK, [], 'newspack' );
		}
		// Clear alloptions cache after clearing scheduled events so that after the
		// DB transaction rolls back, Memcached does not retain the now-stale cron entry.
		wp_cache_delete( 'alloptions', 'options' );
		delete_option( Premium_Newsletters::QUEUE_OPTION );
		delete_option( Premium_Newsletters::ONE_TIME_PURCHASE_SWEEP_OPTION );
		$this->set_sweep_page_size( null );
		parent::tear_down();
	}

	// =========================================================================
	// Private test helpers
	// =========================================================================

	/**
	 * Return the user IDs stored in the queue option.
	 *
	 * Queue entries are arrays of [ 'user_id' => int, 'source' => string ] but
	 * the option may also contain bare ints written by older code (or by the
	 * set_queue() helper below). Normalize both shapes down to a flat int[].
	 *
	 * @return int[]
	 */
	private function get_queued_user_ids(): array {
		$queue = (array) get_option( Premium_Newsletters::QUEUE_OPTION, [] );
		return array_map(
			function ( $entry ) {
				return is_array( $entry ) ? (int) ( $entry['user_id'] ?? 0 ) : (int) $entry;
			},
			$queue
		);
	}

	/**
	 * Write a flat user-ID queue directly, bypassing add_user_to_queue().
	 *
	 * @param int[] $user_ids User IDs to place in the queue.
	 *
	 * @return void
	 */
	private function set_queue( array $user_ids ): void {
		update_option( Premium_Newsletters::QUEUE_OPTION, $user_ids, false );
	}

	/**
	 * Queue a check the way a concurrent request would: the database row changes,
	 * but the copy this request has cached does not.
	 *
	 * @param int $user_id User ID to add to the queue.
	 *
	 * @return void
	 */
	private function queue_from_another_request( int $user_id ): void {
		global $wpdb;
		$queue   = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", Premium_Newsletters::QUEUE_OPTION ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$queue[] = [
			'user_id' => $user_id,
			'source'  => Premium_Newsletters::SOURCE_SUBSCRIPTION_CHANGED,
		];
		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->options,
			[
				'option_name'  => Premium_Newsletters::QUEUE_OPTION,
				'option_value' => maybe_serialize( $queue ),
				'autoload'     => 'off',
			]
		);
	}

	/**
	 * Create a newsletter gate with the given product IDs and list IDs.
	 *
	 * @param array $product_ids Product IDs for the subscription access rule.
	 * @param array $list_ids    List post IDs for the newsletters content rule.
	 *
	 * @return int Gate post ID.
	 */
	private function create_newsletter_gate( array $product_ids, array $list_ids ): int {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Newsletter Gate' ], Content_Gate::GATE_CPT, true );
		$this->gate_ids[] = $gate_id;

		Content_Gate::update_custom_access_settings(
			$gate_id,
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'subscription',
							'value' => $product_ids,
						],
					],
				],
			]
		);

		Content_Rules::update_gate_content_rules(
			$gate_id,
			[
				[
					'slug'  => 'newsletters',
					'value' => $list_ids,
				],
			]
		);

		return $gate_id;
	}

	/**
	 * Store the list settings on a newsletter gate.
	 *
	 * @param int   $gate_id  Gate post ID.
	 * @param array $settings Settings to store, e.g. [ 'auto_signup' => 'on' ].
	 *
	 * @return void
	 */
	private function set_gate_list_settings( int $gate_id, array $settings ): void {
		Content_Gate::update_newsletter_gate_settings( $gate_id, $settings );
	}

	/**
	 * Create a reader, optionally with a subscription that satisfies the gates
	 * create_gated_list() makes.
	 *
	 * @param bool $with_access Whether the reader has access to gated lists.
	 *
	 * @return int User ID.
	 */
	private function create_reader( bool $with_access = false ): int {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		if ( $with_access ) {
			wcs_create_subscription(
				[
					'customer_id' => $user_id,
					'status'      => 'active',
					'products'    => [ 100 ],
				]
			);
		}
		return $user_id;
	}

	/**
	 * Create a list restricted by a premium newsletter gate.
	 *
	 * @return int List post ID.
	 */
	private function create_gated_list(): int {
		$list_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		return $list_id;
	}

	/**
	 * Run the sign-up filter for a list and an address.
	 *
	 * @param int    $list_id List post ID.
	 * @param string $email   Address being signed up.
	 *
	 * @return string[] The lists the filter kept.
	 */
	private function filter_sign_up( int $list_id, string $email ): array {
		return Premium_Newsletters::filter_subscribe_lists( [ 'newspack-' . $list_id ], [ 'email' => $email ] );
	}

	/**
	 * Ask for the reader-facing message after a sign-up produced the error that
	 * newsletters returns when every requested list was refused.
	 *
	 * The callback gets the details both real callers pass, so a callback that
	 * chose its words from the submitted address's account would be caught.
	 *
	 * @param int    $list_id List post ID that was requested.
	 * @param string $email   Address that was signed up.
	 *
	 * @return string The message.
	 */
	private function get_refusal_message( int $list_id, string $email ): string {
		return Premium_Newsletters::filter_sign_up_error_message(
			'Generic.',
			[
				'email' => $email,
				'lists' => [ 'newspack-' . $list_id ],
			],
			new \WP_Error( 'newspack_newsletters_lists_not_allowed', 'x' )
		);
	}

	// =========================================================================
	// filter_subscription_lists() — no-gates guard
	// =========================================================================

	/**
	 * With no premium newsletter gates, the filter returns every list untouched
	 * without evaluating per-list restriction.
	 */
	public function test_filter_subscription_lists_returns_all_when_no_gates() {
		$list_id          = self::factory()->post->create(
			[
				'post_type'   => \Newspack\Newsletters\Subscription_Lists::CPT,
				'post_status' => 'publish',
			]
		);
		$this->post_ids[] = $list_id;
		$list             = new \Newspack\Newsletters\Subscription_List( $list_id );

		$result = Premium_Newsletters::filter_subscription_lists( [ $list ] );

		$this->assertCount( 1, $result );
		$this->assertSame( $list_id, $result[0]->get_id() );
	}

	// =========================================================================
	// Group B — maybe_enqueue_access_check() — adding behaviour
	// =========================================================================

	/**
	 * Test that lists are added when user has an active subscription matching the gate's access rule.
	 */
	public function test_maybe_enqueue_access_check_adds_lists_when_user_has_access() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id' => $user_id,
				'email'   => $email,
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertEquals( $email, $calls[0]['email'] );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
		$this->assertEmpty( $calls[0]['lists_to_remove'] );
	}

	/**
	 * Test that no call is made when auto-signup is disabled, even when user has access.
	 */
	public function test_maybe_enqueue_access_check_does_not_add_when_auto_signup_disabled() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id' => $user_id,
				'email'   => $email,
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls );
	}

	/**
	 * Test that no call is made when user has access and auto-signup is on but is already subscribed.
	 */
	public function test_maybe_enqueue_access_check_skips_already_subscribed_lists() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		// Simulate user already subscribed to the list.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id' => $user_id,
				'email'   => $email,
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		// Production code calls get_contact_lists(), finds the list already present,
		// and exits early before calling add_and_remove_lists.
		$this->assertEmpty( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls );
	}

	// =========================================================================
	// Per-gate auto-signup — maybe_enqueue_access_check()
	// =========================================================================

	/**
	 * Queue and run an access check for a reader, as a subscription change would.
	 *
	 * @param int $user_id Reader to check.
	 *
	 * @return void
	 */
	private function run_access_check( int $user_id ): void {
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::process_access_check_queue();
	}

	/**
	 * A gate set to "on" signs the reader up even when the site setting is off.
	 */
	public function test_gate_set_to_on_adds_lists_when_site_auto_signup_is_off() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$list_id = $this->create_premium_list();
		$gate_id = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		$this->set_gate_list_settings( $gate_id, [ 'auto_signup' => 'on' ] );
		$user_id = $this->create_reader( true );

		$this->run_access_check( $user_id );

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * A gate set to "off" leaves the reader unsubscribed even when the site setting is on.
	 */
	public function test_gate_set_to_off_does_not_add_lists_when_site_auto_signup_is_on() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$list_id = $this->create_premium_list();
		$gate_id = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		$this->set_gate_list_settings( $gate_id, [ 'auto_signup' => 'off' ] );
		$user_id = $this->create_reader( true );

		$this->run_access_check( $user_id );

		$this->assertEmpty( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls );
	}

	/**
	 * When several gates cover a list, only a gate that admits the reader gets a say.
	 *
	 * Gate A admits any registered reader and is set to "off". Gate B admits paying
	 * readers and is set to "on". A reader who only registered got in through A, so
	 * the list stays unsubscribed. A reader who also pays gets in through B as well,
	 * so the list is added.
	 */
	public function test_reader_admitted_only_by_a_gate_set_to_off_is_not_auto_subscribed() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$list_id = $this->create_premium_list();

		// Created first, so it ranks above gate B and admits the reader before B is asked.
		$gate_a = Content_Gate::create_gate( [ 'title' => 'Registration Newsletter Gate' ], Content_Gate::GATE_CPT, true );
		$this->gate_ids[] = $gate_a;
		Content_Gate::update_registration_settings( $gate_a, [ 'active' => true ] );
		Content_Rules::update_gate_content_rules(
			$gate_a,
			[
				[
					'slug'  => 'newsletters',
					'value' => [ $list_id ],
				],
			]
		);
		$this->set_gate_list_settings( $gate_a, [ 'auto_signup' => 'off' ] );

		$gate_b = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		$this->set_gate_list_settings( $gate_b, [ 'auto_signup' => 'on' ] );

		$registered_only = $this->create_reader( false );
		$this->run_access_check( $registered_only );
		$this->assertEmpty( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls, 'A reader admitted only by the "off" gate must not be signed up.' );

		$paying = $this->create_reader( true );
		$this->run_access_check( $paying );
		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls, 'A reader the "on" gate also admits is signed up.' );
		$this->assertContains( 'newspack-' . $list_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * The renewal snapshot is taken, and honored, when only a gate turns auto-signup on.
	 */
	public function test_renewal_snapshot_is_taken_and_honored_when_only_a_gate_is_on() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$list_id = $this->create_premium_list();
		$gate_id = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		$this->set_gate_list_settings( $gate_id, [ 'auto_signup' => 'on' ] );
		$user_id = $this->create_reader( true );
		$email   = get_userdata( $user_id )->user_email;

		// The reader has left the list since they signed up.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [];

		Premium_Newsletters::set_subscribed_lists( time(), [ 'user_id' => $user_id ], null );

		$this->assertIsArray(
			get_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ),
			'A gate set to "on" needs the snapshot even though the site setting is off.'
		);

		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty(
			\Newspack_Newsletters_Contacts::$add_and_remove_lists_calls,
			'A reader who left the list must not be re-added on renewal.'
		);
	}

	/**
	 * A reader no gate admits by its own rules, yet who is not restricted, is judged
	 * by the gates that cover the list.
	 *
	 * An administrator skips every access check, so the gate's paid rule never admits
	 * them. The list's gate decides whether they are signed up.
	 */
	public function test_reader_no_gate_admits_falls_back_to_the_lists_gates() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$list_id = $this->create_premium_list();
		$gate_id = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		$this->set_gate_list_settings( $gate_id, [ 'auto_signup' => 'on' ] );
		$admin_id = $this->factory->user->create( [ 'role' => 'administrator' ] );

		$this->run_access_check( $admin_id );

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * With no gate setting its own auto-signup, every gate follows the site setting,
	 * so the lookup answers with that setting and judges the reader against no gate.
	 */
	public function test_auto_signup_lookup_judges_no_gate_when_every_gate_follows_the_site_setting() {
		$list_id     = $this->create_gated_list();
		$user_id     = $this->create_reader( true );
		$evaluations = 0;
		// The fixture gate's only rule is a subscription rule, so each call is one judgment against a gate.
		add_filter(
			'newspack_access_rules_has_active_subscription',
			function ( $has_subscription ) use ( &$evaluations ) {
				++$evaluations;
				return $has_subscription;
			}
		);

		update_option( 'newspack_premium_newsletters_auto_signup', 0 );
		$this->assertFalse( Premium_Newsletters::is_auto_signup_list( $list_id, $user_id ) );

		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$this->assertTrue( Premium_Newsletters::is_auto_signup_list( $list_id, $user_id ) );

		$this->assertSame( 0, $evaluations );
	}

	// =========================================================================
	// Group C — maybe_enqueue_access_check() — removing behaviour
	// =========================================================================

	/**
	 * Test that lists are removed when the user has no subscription matching the gate's access rule.
	 */
	public function test_maybe_enqueue_access_check_removes_lists_when_user_lacks_access() {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 200 ], [ $list_post_id ] );

		// No WC subscription created — user has no access.

		// Simulate the user currently subscribed to the list in the ESP so that the
		// dedup check inside add_and_remove_lists() allows the removal to proceed.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id' => $user_id,
				'email'   => $email,
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		// The remove path has no auto_signup guard — it fires regardless of that option.
		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
		$this->assertEmpty( $calls[0]['lists_to_add'] );
	}

	// =========================================================================
	// Group D — filter_subscription_lists()
	// =========================================================================

	/**
	 * Test that unrestricted lists pass through.
	 */
	public function test_filter_subscription_lists_passes_unrestricted_lists() {
		$post_id = $this->factory->post->create();
		$this->post_ids[] = $post_id;

		// No gate covering this post.
		$mock_list = new \Newspack\Newsletters\Subscription_List( $post_id );

		$result = Premium_Newsletters::filter_subscription_lists( [ $mock_list ] );
		$this->assertCount( 1, $result );
		$this->assertSame( $mock_list, $result[0] );
	}

	/**
	 * Test that restricted lists are removed.
	 */
	public function test_filter_subscription_lists_removes_restricted_lists() {
		// Register the CPT so posts of this type can be created.
		if ( ! post_type_exists( \Newspack\Newsletters\Subscription_Lists::CPT ) ) {
			register_post_type( \Newspack\Newsletters\Subscription_Lists::CPT );
		}

		$post_id = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $post_id;

		$this->create_newsletter_gate( [ 100 ], [ $post_id ] );

		$mock_list = new \Newspack\Newsletters\Subscription_List( $post_id );

		$result = Premium_Newsletters::filter_subscription_lists( [ $mock_list ] );
		$this->assertEmpty( $result );
	}

	/**
	 * Test that the result array is re-indexed after filtering.
	 */
	public function test_filter_subscription_lists_result_is_reindexed() {
		// Register the CPT.
		if ( ! post_type_exists( \Newspack\Newsletters\Subscription_Lists::CPT ) ) {
			register_post_type( \Newspack\Newsletters\Subscription_Lists::CPT );
		}

		// Restricted post.
		$restricted_post_id = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $restricted_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $restricted_post_id ] );

		// Unrestricted post.
		$unrestricted_post_id = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $unrestricted_post_id;

		$restricted_list   = new \Newspack\Newsletters\Subscription_List( $restricted_post_id );
		$unrestricted_list = new \Newspack\Newsletters\Subscription_List( $unrestricted_post_id );

		// Pass restricted first so index 0 would be missing without array_values.
		$result = Premium_Newsletters::filter_subscription_lists( [ $restricted_list, $unrestricted_list ] );
		$this->assertCount( 1, $result );
		$this->assertArrayHasKey( 0, $result, 'Result must be re-indexed (array_values applied).' );
		$this->assertSame( $unrestricted_list, $result[0] );
	}

	// =========================================================================
	// Group F — schedule_access_check() / process_access_check_queue() / clear_queue()
	// =========================================================================

	/**
	 * Test that calling maybe_enqueue_access_check appends the user ID to the queue option.
	 */
	public function test_schedule_adds_user_to_queue() {
		$user_id = $this->factory->user->create();

		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );

		$this->assertContains( $user_id, $this->get_queued_user_ids() );
	}

	/**
	 * Test that the same user ID is only stored once even when enqueued multiple times.
	 */
	public function test_schedule_deduplicates_user_ids() {
		$user_id = $this->factory->user->create();

		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );

		$this->assertCount( 1, $this->get_queued_user_ids() );
	}

	/**
	 * Test that register_access_check_event() schedules a recurring WP cron event when none exists.
	 */
	public function test_register_access_check_event_schedules_recurring_event() {
		wp_clear_scheduled_hook( Premium_Newsletters::SCHEDULED_HOOK );

		Premium_Newsletters::register_access_check_event();

		$this->assertNotFalse(
			wp_next_scheduled( Premium_Newsletters::SCHEDULED_HOOK ),
			'A recurring WP cron event should be scheduled for SCHEDULED_HOOK.'
		);
	}

	/**
	 * Test that process_access_check_queue() runs check_access for each queued user.
	 */
	public function test_process_queue_calls_check_access_for_each_user() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user1 = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$user2 = $this->factory->user->create( [ 'role' => 'subscriber' ] );

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		foreach ( [ $user1, $user2 ] as $uid ) {
			wcs_create_subscription(
				[
					'customer_id' => $uid,
					'status'      => 'active',
					'products'    => [ 100 ],
				]
			);
		}

		$this->set_queue( [ $user1, $user2 ] );

		Premium_Newsletters::process_access_check_queue();

		$this->assertCount( 2, \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls );
	}

	/**
	 * Test that process_access_check_queue() leaves the queue empty.
	 */
	public function test_process_queue_leaves_it_empty() {
		$user_id = $this->factory->user->create();
		$this->set_queue( [ $user_id ] );

		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( get_option( Premium_Newsletters::QUEUE_OPTION ) );
	}

	/**
	 * Create a reader with access to a premium list, and run a callback while they
	 * are being checked: the check records the lists it added right after the ESP call.
	 *
	 * @param callable $callback Receives the reader's user ID.
	 *
	 * @return int The reader's user ID.
	 */
	private function create_reader_with_callback_during_check( callable $callback ): int {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );
		$reader_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		wcs_create_subscription(
			[
				'customer_id' => $reader_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);
		add_action(
			'added_user_meta',
			function ( $meta_id, $user_id, $meta_key ) use ( $callback ) {
				if ( Premium_Newsletters::AUTO_ADDED_LISTS_META_KEY === $meta_key ) {
					$callback( $user_id );
				}
			},
			10,
			3
		);
		return $reader_id;
	}

	/**
	 * A check queued while the queue is being processed stays queued, whether this
	 * request or another one queued it, and even for a reader already checked.
	 */
	public function test_checks_queued_during_processing_stay_queued() {
		[ $waiting_reader, $early_buyer, $late_buyer ] = $this->factory->user->create_many( 3, [ 'role' => 'subscriber' ] );

		$checked_reader = $this->create_reader_with_callback_during_check(
			function ( $user_id ) use ( $early_buyer, $late_buyer ) {
				$this->queue_from_another_request( $early_buyer );
				Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
				$this->queue_from_another_request( $late_buyer );
			}
		);
		$this->set_queue( [ $checked_reader, $waiting_reader ] );

		// With no event scheduled, this goes through the queue exactly once.
		wp_clear_scheduled_hook( Premium_Newsletters::SCHEDULED_HOOK );
		Premium_Newsletters::register_access_check_event();

		$this->assertSame( [ $early_buyer, $checked_reader, $late_buyer ], $this->get_queued_user_ids() );
	}

	/**
	 * The scheduled run goes through the queue twice, but checks a reader only once:
	 * a second check in the same request would repeat a refusal from the first.
	 */
	public function test_reader_requeued_during_scheduled_run_waits_for_next_run() {
		$reader_id = $this->create_reader_with_callback_during_check(
			function ( $user_id ) {
				Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
			}
		);
		$this->set_queue( [ $reader_id ] );

		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( [ $reader_id ], $this->get_queued_user_ids() );
	}

	/**
	 * A request that saw no queue adds to the one another request has created since.
	 */
	public function test_enqueue_keeps_queue_created_by_another_request() {
		[ $first_buyer, $second_buyer ] = $this->factory->user->create_many( 2 );
		delete_option( Premium_Newsletters::QUEUE_OPTION );
		get_option( Premium_Newsletters::QUEUE_OPTION );
		$this->queue_from_another_request( $first_buyer );

		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $second_buyer ], null );

		$this->assertSame( [ $first_buyer, $second_buyer ], $this->get_queued_user_ids() );
	}

	/**
	 * Every change to the queue holds a database lock, so two requests that queue
	 * a reader at the same moment take turns instead of overwriting each other.
	 */
	public function test_queue_changes_hold_a_database_lock() {
		// No public path gives the lock's name, and the test has to ask the database
		// about the same lock the class takes.
		$lock_name = new \ReflectionMethod( Premium_Newsletters::class, 'get_queue_lock_name' );
		$lock_name->setAccessible( true );
		$lock_name          = $lock_name->invoke( null );
		$another_request    = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$locked_during_save = [];
		$record_lock        = function ( $queue ) use ( $another_request, $lock_name, &$locked_during_save ) {
			$locked_during_save[] = '0' === (string) $another_request->get_var( $another_request->prepare( 'SELECT IS_FREE_LOCK( %s )', $lock_name ) );
			return $queue;
		};
		add_filter( 'pre_update_option_' . Premium_Newsletters::QUEUE_OPTION, $record_lock );

		$reader_id = $this->factory->user->create();
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $reader_id ], null );
		Premium_Newsletters::process_access_check_queue();

		remove_filter( 'pre_update_option_' . Premium_Newsletters::QUEUE_OPTION, $record_lock );
		$is_free_after = (string) $another_request->get_var( $another_request->prepare( 'SELECT IS_FREE_LOCK( %s )', $lock_name ) );
		$another_request->close();

		$this->assertSame( [ true, true ], $locked_during_save, 'Queueing a check and taking it off the queue each hold the lock.' );
		$this->assertSame( '1', $is_free_after, 'The lock is released once the queue is saved.' );
	}

	/**
	 * Queue a check for a reader who has no access to a premium list they are on
	 * at the ESP.
	 *
	 * @return array{0:int,1:string,2:string} The reader's user ID and email, and the list's public ID.
	 */
	private function queue_reader_who_lost_access(): array {
		$reader_id        = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email            = get_userdata( $reader_id )->user_email;
		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 200 ], [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $reader_id ], null );
		return [ $reader_id, $email, 'newspack-' . $list_post_id ];
	}

	/**
	 * Collect the failures the access check reports to the Newspack log.
	 *
	 * @param array $messages Filled with each reported message.
	 *
	 * @return void
	 */
	private function collect_access_check_failures( array &$messages ): void {
		add_action(
			'newspack_log',
			function ( $code, $message ) use ( &$messages ) {
				if ( 'newspack_premium_newsletters_access_check' === $code ) {
					$messages[] = $message;
				}
			},
			10,
			2
		);
	}

	/**
	 * A removal the ESP rejects stays queued, is tried once per run, and goes
	 * through on the first run after the ESP recovers.
	 */
	public function test_failed_removal_is_retried_by_the_next_run() {
		[ $reader_id, , $list_public_id ] = $this->queue_reader_who_lost_access();
		$failures                         = [];
		$this->collect_access_check_failures( $failures );

		\Newspack_Newsletters_Contacts::$next_return = new \WP_Error( 'esp_failure', 'Service unavailable.' );
		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( [ $reader_id ], $this->get_queued_user_ids(), 'The failed check waits for the next run.' );
		$this->assertCount( 1, \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls, 'A run tries a failing check once.' );
		$this->assertCount( 1, $failures );
		$this->assertStringContainsString( 'Service unavailable.', $failures[0] );

		\Newspack_Newsletters_Contacts::$next_return = null;
		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( [ $list_public_id ], \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls[1]['lists_to_remove'] );
		$this->assertSame( [], $this->get_queued_user_ids() );
	}

	/**
	 * A failed lookup of the reader's lists is retried rather than read as "on no
	 * lists". A reader the ESP has no contact for has nothing to remove.
	 */
	public function test_failed_list_lookup_is_retried_and_a_missing_contact_is_not() {
		[ $reader_id, $email ] = $this->queue_reader_who_lost_access();
		// A second reader, whose contact lookup answers "not found".
		$this->queue_reader_who_lost_access();
		// Providers answer a failed lookup and a missing contact with the same empty list.
		\Newspack_Newsletters_Subscription::$contact_lists = [];
		\Newspack_Newsletters_Subscription::$contact_data  = [ $email => new \WP_Error( 'http_request_failed', 'Service unavailable.' ) ];
		$failures = [];
		$this->collect_access_check_failures( $failures );

		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( [ $reader_id ], $this->get_queued_user_ids() );
		$this->assertCount( 1, $failures );
		$this->assertEmpty( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls );
	}

	/**
	 * A check that fails on every run is dropped after its fifth attempt, and the
	 * log says the reader was given up on.
	 */
	public function test_check_that_keeps_failing_is_dropped_after_five_attempts() {
		[ $reader_id ] = $this->queue_reader_who_lost_access();
		$failures      = [];
		$this->collect_access_check_failures( $failures );
		\Newspack_Newsletters_Contacts::$next_return = new \WP_Error( 'esp_failure', 'Service unavailable.' );

		for ( $run = 1; $run <= 4; $run++ ) {
			Premium_Newsletters::process_access_check_queue();
		}
		$this->assertSame( [ $reader_id ], $this->get_queued_user_ids(), 'Four failures leave one attempt.' );

		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( [], $this->get_queued_user_ids() );
		$this->assertCount( 5, \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls );
		$this->assertCount( 5, $failures );
		$this->assertStringContainsString( 'will not run again', end( $failures ) );
	}

	/**
	 * A failed check that can add lists goes back on the queue even when a
	 * remove-only check was queued for the reader while it ran.
	 */
	public function test_failed_check_is_not_replaced_by_a_weaker_one_queued_meanwhile() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$this->create_gated_list();
		$reader_id = $this->create_reader( true );
		$this->set_queue(
			[
				[
					'user_id' => $reader_id,
					'source'  => Premium_Newsletters::SOURCE_SUBSCRIPTION_CHANGED,
				],
			]
		);
		// The check reads this meta before it calls the ESP.
		$queue_remove_only_check = function ( $value, $user_id, $meta_key ) use ( &$queue_remove_only_check ) {
			if ( Premium_Newsletters::AUTO_ADDED_LISTS_META_KEY === $meta_key ) {
				remove_filter( 'get_user_metadata', $queue_remove_only_check, 10 );
				Premium_Newsletters::handle_readers_changed( [ $user_id ], wcs_create_subscription( [ 'customer_id' => 0 ] ) );
			}
			return $value;
		};
		add_filter( 'get_user_metadata', $queue_remove_only_check, 10, 3 );
		\Newspack_Newsletters_Contacts::$next_return = new \WP_Error( 'esp_failure', 'Service unavailable.' );

		Premium_Newsletters::process_access_check_queue();

		$this->assertSame(
			[
				[
					'user_id' => $reader_id,
					'source'  => Premium_Newsletters::SOURCE_SUBSCRIPTION_CHANGED,
				],
			],
			get_option( Premium_Newsletters::QUEUE_OPTION ),
			'The newer event starts the count of attempts again.'
		);
	}

	/**
	 * The five attempts belong to one event. A new event for a reader whose check
	 * has been failing gets five of its own.
	 */
	public function test_new_event_restarts_the_attempts_of_a_failing_check() {
		[ $reader_id ] = $this->queue_reader_who_lost_access();
		\Newspack_Newsletters_Contacts::$next_return = new \WP_Error( 'esp_failure', 'Service unavailable.' );
		for ( $run = 1; $run <= 4; $run++ ) {
			Premium_Newsletters::process_access_check_queue();
		}

		Premium_Newsletters::handle_readers_changed( [ $reader_id ], wcs_create_subscription( [ 'customer_id' => 0 ] ) );
		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( [ $reader_id ], $this->get_queued_user_ids(), 'A fifth failure in a row would have dropped the check.' );
	}

	/**
	 * A check on its last attempt still passes what it could do to a weaker check
	 * queued for the reader meanwhile, instead of being dropped.
	 */
	public function test_last_failed_attempt_still_outranks_a_weaker_check_queued_meanwhile() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$this->create_gated_list();
		$reader_id = $this->create_reader( true );
		$this->set_queue(
			[
				[
					'user_id'  => $reader_id,
					'source'   => Premium_Newsletters::SOURCE_RENEWAL,
					'attempts' => 4,
				],
			]
		);
		// The check reads this meta before it calls the ESP.
		$queue_remove_only_check = function ( $value, $user_id, $meta_key ) use ( &$queue_remove_only_check ) {
			if ( Premium_Newsletters::AUTO_ADDED_LISTS_META_KEY === $meta_key ) {
				remove_filter( 'get_user_metadata', $queue_remove_only_check, 10 );
				Premium_Newsletters::handle_readers_changed( [ $user_id ], wcs_create_subscription( [ 'customer_id' => 0 ] ) );
				throw new \RuntimeException( 'The check fails.' );
			}
			return $value;
		};
		add_filter( 'get_user_metadata', $queue_remove_only_check, 10, 3 );

		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( Premium_Newsletters::SOURCE_RENEWAL, $this->get_queued_source( $reader_id ) );
	}

	/**
	 * A renewal check adds the lists its entry carries, which the renewal
	 * snapshot cannot name. A failed one keeps them for its retry, and hands them
	 * to a renewal queued for the reader meanwhile.
	 *
	 * @param bool  $is_renewal_queued_meanwhile Whether another renewal is queued during the check.
	 * @param array $expected_entry              The reader's queue entry after the failed check, less the user ID.
	 *
	 * @dataProvider data_failed_renewal_with_gained_lists
	 */
	public function test_failed_check_keeps_the_lists_its_entry_carried( bool $is_renewal_queued_meanwhile, array $expected_entry ) {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$this->create_gated_list();
		$reader_id = $this->create_reader( true );
		$this->set_queue(
			[
				[
					'user_id' => $reader_id,
					'source'  => Premium_Newsletters::SOURCE_RENEWAL,
					'lists'   => [ 77 ],
				],
			]
		);
		// The check reads this meta before it calls the ESP.
		$fail_the_check = function ( $value, $user_id, $meta_key ) use ( &$fail_the_check, $is_renewal_queued_meanwhile ) {
			if ( Premium_Newsletters::AUTO_ADDED_LISTS_META_KEY === $meta_key ) {
				remove_filter( 'get_user_metadata', $fail_the_check, 10 );
				if ( $is_renewal_queued_meanwhile ) {
					Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null, Premium_Newsletters::SOURCE_RENEWAL );
				}
				throw new \RuntimeException( 'The check fails.' );
			}
			return $value;
		};
		add_filter( 'get_user_metadata', $fail_the_check, 10, 3 );

		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( [ [ 'user_id' => $reader_id ] + $expected_entry ], get_option( Premium_Newsletters::QUEUE_OPTION ) );
	}

	/**
	 * A failed renewal check, alone and with another renewal queued during it.
	 *
	 * @return array[]
	 */
	public function data_failed_renewal_with_gained_lists(): array {
		return [
			'no other check queued'    => [
				false,
				[
					'source'   => Premium_Newsletters::SOURCE_RENEWAL,
					'lists'    => [ 77 ],
					'attempts' => 1,
				],
			],
			'renewal queued meanwhile' => [
				true,
				[
					'source' => Premium_Newsletters::SOURCE_RENEWAL,
					'lists'  => [ 77 ],
				],
			],
		];
	}

	/**
	 * With a provider that can't change a contact's lists, nothing reaches the
	 * ESP: the sign-up is not recorded as done, and the check is not retried.
	 */
	public function test_provider_without_list_management_records_no_sign_up_and_no_retry() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$this->create_gated_list();
		$reader_id = $this->create_reader( true );
		\Newspack_Newsletters_Subscription::$has_subscription_management = false;
		$failures = [];
		$this->collect_access_check_failures( $failures );
		$this->set_queue( [ $reader_id ] );

		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( get_user_meta( $reader_id, Premium_Newsletters::AUTO_ADDED_LISTS_META_KEY, true ), 'A sign-up that never happened must stay open for a provider that can do it.' );
		$this->assertSame( [], $this->get_queued_user_ids() );
		$this->assertSame( [], $failures );
	}

	/**
	 * Test that process_access_check_queue() is a no-op when the queue is empty.
	 */
	public function test_process_queue_is_noop_when_empty() {
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls );
	}

	/**
	 * Test that clear_queue() deletes the queue option entirely.
	 */
	public function test_clear_queue_deletes_option() {
		$this->set_queue( [ $this->factory->user->create() ] );

		Premium_Newsletters::clear_queue();

		$this->assertFalse( get_option( Premium_Newsletters::QUEUE_OPTION, false ), 'Queue option must not exist after clear_queue().' );
	}

	// =========================================================================
	// Group E — register_handlers()
	// =========================================================================

	/**
	 * Test that all handlers are wired to the correct actions.
	 *
	 * Each non-renewal event uses its own thin wrapper so the queue entry can be
	 * tagged with a source — that source-tagging is what scopes the renewal
	 * snapshot to renewal-triggered checks. Asserting the wrapper-per-event wiring
	 * keeps that contract under test.
	 */
	public function test_register_handlers_wires_all_handlers() {
		$expected = [
			'product_subscription_changed'  => 'handle_product_subscription_changed',
			'donation_subscription_changed' => 'handle_donation_subscription_changed',
			'reader_verified'               => 'handle_reader_verified',
			'woo_order_updated'             => 'handle_woo_order_updated',
		];

		foreach ( $expected as $action => $method ) {
			$handlers = Data_Events::get_action_handlers( $action );
			$this->assertContains(
				[ 'Newspack\Premium_Newsletters', $method ],
				$handlers,
				"{$method} should be registered for {$action}"
			);
		}

		$renewal_handlers = Data_Events::get_action_handlers( 'subscription_renewal_attempt' );
		$this->assertContains(
			[ 'Newspack\Premium_Newsletters', 'set_subscribed_lists' ],
			$renewal_handlers,
			'set_subscribed_lists should be registered for subscription_renewal_attempt'
		);
	}

	// =========================================================================
	// Group G — reader_verified / reader_data_updated event handlers
	// =========================================================================

	/**
	 * Test that the reader_data_updated data shape — which carries no 'email' key —
	 * is accepted by maybe_enqueue_access_check without error and queues the user.
	 */
	public function test_reader_data_updated_data_shape_queues_user() {
		$user_id = $this->factory->user->create();

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id' => $user_id,
				'key'     => 'article_views',
				'value'   => '10',
			],
			null
		);

		$this->assertContains( $user_id, $this->get_queued_user_ids() );
	}

	/**
	 * Test that after email verification, a user whose email domain is whitelisted
	 * is added to the restricted newsletter lists.
	 *
	 * This is the primary motivation for hooking reader_verified: a user who just
	 * verified their email should immediately be enrolled in any lists their domain
	 * entitles them to, without having to trigger a subscription event.
	 */
	public function test_reader_verified_grants_list_access_for_whitelisted_domain() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader@example.com',
			]
		);
		// Mark email as verified so the email_domain access rule passes.
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, true );

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		// Gate that restricts the list to readers with an @example.com address.
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Domain Gate' ], Content_Gate::GATE_CPT, true );
		$this->gate_ids[] = $gate_id;

		Content_Gate::update_custom_access_settings(
			$gate_id,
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

		Content_Rules::update_gate_content_rules(
			$gate_id,
			[
				[
					'slug'  => 'newsletters',
					'value' => [ $list_post_id ],
				],
			]
		);

		// Simulate the reader_verified Data Event firing for this user.
		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id' => $user_id,
				'email'   => 'reader@example.com',
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls, 'One add_and_remove_lists call expected.' );
		$this->assertEquals( 'reader@example.com', $calls[0]['email'] );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
		$this->assertEmpty( $calls[0]['lists_to_remove'] );
	}

	// =========================================================================
	// Group H — set_subscribed_lists() / renewal flow
	// =========================================================================

	/**
	 * Test that set_subscribed_lists stores the user's current ESP list IDs in user meta.
	 */
	public function test_set_subscribed_lists_stores_subscribed_lists() {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'list-100', 'list-200' ];

		Premium_Newsletters::set_subscribed_lists( time(), [ 'user_id' => $user_id ], null );

		$stored = get_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true );
		$this->assertSame( [ 'list-100', 'list-200' ], $stored );
	}

	/**
	 * Test that set_subscribed_lists returns early when user_id is absent.
	 */
	public function test_set_subscribed_lists_skips_missing_user_id() {
		Premium_Newsletters::set_subscribed_lists( time(), [], null );
		// No exception thrown and no meta written — an empty user_id should be silently ignored.
		$this->assertTrue( true );
	}

	/**
	 * Test that a contact who has unsubscribed from a premium newsletter list is NOT
	 * re-added when their subscription renews.
	 *
	 * Flow:
	 *  1. Renewal fires → set_subscribed_lists captures an empty contact list
	 *     (the user unsubscribed from the ESP list after their initial signup).
	 *  2. Access check runs → the empty snapshot signals that the user opted out;
	 *     the list is not added back despite the active subscription and auto-signup being on.
	 */
	public function test_renewal_does_not_readd_user_who_unsubscribed_from_list() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		// The user has no ESP subscriptions — they unsubscribed from the list.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [];

		// Simulate the subscription_renewal_attempt Data Event.
		Premium_Newsletters::set_subscribed_lists( time(), [ 'user_id' => $user_id ], null );

		// Trigger the access check.
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty(
			\Newspack_Newsletters_Contacts::$add_and_remove_lists_calls,
			'A contact who voluntarily unsubscribed from a list should not be re-added on renewal.'
		);
	}

	/**
	 * Test that a contact who is still subscribed to a premium newsletter list at the
	 * time of renewal but is dropped from the ESP list before the cron processes the
	 * access check IS re-added by the auto-signup branch. The reader joined the
	 * list themselves: a list automatic sign-up added is never added again.
	 *
	 * Flow:
	 *  1. Renewal fires → set_subscribed_lists captures the active ESP subscription.
	 *  2. ESP drops the user (simulated by zeroing out $contact_lists below).
	 *  3. Access check runs → the list appears in the renewal snapshot, so the user
	 *     is eligible for re-subscription and add_and_remove_lists is called.
	 */
	public function test_esp_drops_user_between_renewal_and_cron() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		// User is still subscribed to the list in the ESP.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];

		// Simulate the subscription_renewal_attempt Data Event.
		Premium_Newsletters::set_subscribed_lists( time(), [ 'user_id' => $user_id ], null );

		// Clear the contact list mock so the dedup check inside add_and_remove_lists()
		// does not suppress the add call (simulates the user being dropped from the ESP
		// between the renewal attempt and the access check running).
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [];

		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::process_access_check_queue();

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls, 'A contact who remained subscribed should be re-added on renewal.' );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
		$this->assertEmpty( $calls[0]['lists_to_remove'] );
	}

	/**
	 * Test that the SUBSCRIBED_LISTS_META_KEY user meta is deleted once the access check runs,
	 * so it cannot affect subsequent non-renewal access checks.
	 */
	public function test_subscribed_lists_meta_is_deleted_after_access_check() {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [];
		Premium_Newsletters::set_subscribed_lists( time(), [ 'user_id' => $user_id ], null );

		// Confirm the meta was written.
		$this->assertIsArray( get_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ) );

		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty(
			get_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ),
			'SUBSCRIBED_LISTS_META_KEY meta must be deleted after the access check runs.'
		);
	}

	/**
	 * Test that a non-renewal access check (no snapshot meta) still auto-subscribes the user,
	 * confirming the meta guard does not interfere with ordinary events.
	 */
	public function test_non_renewal_access_check_adds_user_without_snapshot() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		// No set_subscribed_lists call — no snapshot meta exists.
		// The access check should add the user as it always did.
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::process_access_check_queue();

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls, 'Without a renewal snapshot, users should be auto-subscribed normally.' );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * Test that the renewal snapshot meta survives when the ESP call fails, so the
	 * next cron tick retries with the same snapshot rather than silently re-adding
	 * lists the reader unsubscribed from.
	 */
	public function test_subscribed_lists_meta_survives_provider_failure() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		// Snapshot the user as still subscribed in the ESP at renewal time.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];
		Premium_Newsletters::set_subscribed_lists( time(), [ 'user_id' => $user_id ], null );

		// Confirm the snapshot was written.
		$this->assertIsArray( get_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ) );

		// Drop the user from the ESP so the dedup filter doesn't suppress the call,
		// then make the provider return a WP_Error to simulate a failed sync.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [];
		\Newspack_Newsletters_Contacts::$next_return                 = new \WP_Error( 'esp_failure', 'Simulated ESP failure.' );

		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::process_access_check_queue();

		$this->assertNotEmpty(
			get_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ),
			'Snapshot meta must survive provider failure so retries respect the unsubscribe.'
		);
	}

	/**
	 * Test that set_subscribed_lists writes nothing when the auto_signup option is off,
	 * since the snapshot is only consulted by the auto-signup branch.
	 */
	public function test_set_subscribed_lists_skips_when_auto_signup_disabled() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email   = get_userdata( $user_id )->user_email;

		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'list-100' ];

		Premium_Newsletters::set_subscribed_lists( time(), [ 'user_id' => $user_id ], null );

		$this->assertEmpty(
			get_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ),
			'No snapshot should be written when auto-signup is disabled.'
		);
	}

	/**
	 * Test that a non-renewal event (e.g. reader_verified) does NOT consult the
	 * renewal snapshot, so a stale snapshot from a prior renewal cannot silently
	 * suppress auto-signup for unrelated event flows.
	 */
	public function test_non_renewal_event_does_not_consult_snapshot() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		// Plant a stale snapshot that, if consulted, would suppress auto-signup
		// for the restricted list (the snapshot says the user wasn't subscribed).
		update_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, [] );

		// Enqueue via reader_verified (non-renewal source).
		Premium_Newsletters::handle_reader_verified( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::process_access_check_queue();

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls, 'A non-renewal event must auto-subscribe regardless of any snapshot.' );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );

		// The snapshot must remain intact for any subsequent renewal-source check.
		$this->assertIsArray(
			get_user_meta( $user_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ),
			'A non-renewal access check must not clear the renewal snapshot.'
		);
	}

	/**
	 * Test that a thrown exception from one user's access check does not abort the
	 * rest of the queue — each entry is processed in its own try/catch.
	 */
	public function test_process_queue_continues_after_per_user_exception() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_a = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$user_b = $this->factory->user->create( [ 'role' => 'subscriber' ] );

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		foreach ( [ $user_a, $user_b ] as $uid ) {
			wcs_create_subscription(
				[
					'customer_id' => $uid,
					'status'      => 'active',
					'products'    => [ 100 ],
				]
			);
		}

		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_a ], null );
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_b ], null );

		// First call into the contacts API throws; the second must still run.
		\Newspack_Newsletters_Contacts::$next_throw = new \RuntimeException( 'simulated provider explosion' );

		Premium_Newsletters::process_access_check_queue();

		$emails = array_column( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls, 'email' );
		$this->assertCount( 2, $emails, 'Both users should have been attempted.' );
		$this->assertContains( get_userdata( $user_a )->user_email, $emails );
		$this->assertContains( get_userdata( $user_b )->user_email, $emails );

		// The check that threw waits for a later run; its attempts are capped.
		$this->assertSame( [ $user_a ], $this->get_queued_user_ids() );
	}

	/**
	 * Test that a user whose email is NOT yet verified is not added to lists
	 * even when their domain is whitelisted — verification is a prerequisite.
	 */
	public function test_reader_verified_does_not_grant_access_when_email_unverified() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'reader@example.com',
			]
		);
		// Explicitly mark as unverified.
		update_user_meta( $user_id, Reader_Activation::EMAIL_VERIFIED, false );

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;

		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Domain Gate' ], Content_Gate::GATE_CPT, true );
		$this->gate_ids[] = $gate_id;

		Content_Gate::update_custom_access_settings(
			$gate_id,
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

		Content_Rules::update_gate_content_rules(
			$gate_id,
			[
				[
					'slug'  => 'newsletters',
					'value' => [ $list_post_id ],
				],
			]
		);

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id' => $user_id,
				'email'   => 'reader@example.com',
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty(
			\Newspack_Newsletters_Contacts::$add_and_remove_lists_calls,
			'Unverified user must not be added to lists even with a matching domain.'
		);
	}

	// =========================================================================
	// Group subscription members
	// =========================================================================

	/**
	 * Create an active group subscription covering the given products.
	 *
	 * @param int   $owner_id    Owner user ID.
	 * @param array $product_ids Product IDs the subscription covers.
	 *
	 * @return \WC_Subscription
	 */
	private function create_group_subscription( int $owner_id, array $product_ids ) {
		$subscription = wcs_create_subscription(
			[
				'customer_id'    => $owner_id,
				'status'         => 'active',
				'billing_period' => 'month',
				'products'       => $product_ids,
			]
		);
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		return $subscription;
	}

	/**
	 * Create a reader who is eligible to join a group subscription.
	 *
	 * @return int User ID.
	 */
	private function create_group_member(): int {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $user_id, '_newspack_reader', true );
		return $user_id;
	}

	/**
	 * Return the ESP calls made for one email address.
	 *
	 * @param string $email Email address.
	 *
	 * @return array[]
	 */
	private function get_list_calls_for( string $email ): array {
		return array_values(
			array_filter(
				\Newspack_Newsletters_Contacts::$add_and_remove_lists_calls,
				function ( $call ) use ( $email ) {
					return $call['email'] === $email;
				}
			)
		);
	}

	/**
	 * Return the queue source recorded for a user, or null when the user isn't queued.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string|null
	 */
	private function get_queued_source( int $user_id ) {
		foreach ( (array) get_option( Premium_Newsletters::QUEUE_OPTION, [] ) as $entry ) {
			if ( is_array( $entry ) && (int) ( $entry['user_id'] ?? 0 ) === $user_id ) {
				return (string) ( $entry['source'] ?? '' );
			}
		}
		return null;
	}

	/**
	 * Ways a group subscription lapses. On hold still grants access while a payment
	 * retry is pending, so moving from On hold to Expired or Cancelled ends access
	 * too. On hold to Expired is how a group lapses after its payment retries run
	 * out.
	 *
	 * @return array[]
	 */
	public function data_group_lapse_transitions() {
		return [
			'active to expired'    => [ 'active', 'expired' ],
			'on-hold to expired'   => [ 'on-hold', 'expired' ],
			'on-hold to cancelled' => [ 'on-hold', 'cancelled' ],
		];
	}

	/**
	 * When a group subscription lapses, its members lose the premium lists it paid for.
	 *
	 * @dataProvider data_group_lapse_transitions
	 *
	 * @param string $status_before Status before the lapse.
	 * @param string $status_after  Status after the lapse.
	 */
	public function test_lapsed_group_subscription_removes_member_lists( $status_before, $status_after ) {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		\Newspack_Newsletters_Subscription::$contact_lists[ $member_email ] = [ 'newspack-' . $list_post_id ];
		$subscription->set_status( $status_after );

		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $owner_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => $status_before,
				'status_after'    => $status_after,
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $member_email );
		$this->assertCount( 1, $calls, 'A member of a lapsed group must be removed from its premium lists.' );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
		$this->assertEmpty( $calls[0]['lists_to_add'] );
	}

	/**
	 * With auto-signup on, members of a group subscription that comes back to Active
	 * gain its premium lists.
	 */
	public function test_reactivated_group_subscription_adds_member_lists_with_auto_signup() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $owner_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'on-hold',
				'status_after'    => 'active',
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $member_email );
		$this->assertCount( 1, $calls, 'With auto-signup on, a member of an active group must be added to its premium lists.' );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
		$this->assertEmpty( $calls[0]['lists_to_remove'] );
	}

	/**
	 * With auto-signup off, a member check never adds lists, exactly as for any
	 * other reader: an entitled member who isn't on a premium list stays off it.
	 */
	public function test_reactivated_group_subscription_does_not_add_member_lists_without_auto_signup() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $owner_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'on-hold',
				'status_after'    => 'active',
			],
			null
		);
		$this->assertContains( $member_id, $this->get_queued_user_ids(), 'The member must still be checked, so a lapse can remove lists.' );
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( $this->get_list_calls_for( $member_email ), 'With auto-signup off, a member check must not add lists.' );
	}

	/**
	 * A status change that leaves the group's access as it was, like the owner
	 * cancelling at the end of the term (Active to Pending cancel), doesn't check
	 * the members. With auto-signup on, that check would re-add premium lists
	 * members had left.
	 */
	public function test_status_change_that_keeps_access_does_not_queue_members() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		// The member left the premium list on their own.
		\Newspack_Newsletters_Subscription::$contact_lists[ $member_email ] = [];
		$subscription->set_status( 'pending-cancel' );

		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $owner_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'active',
				'status_after'    => 'pending-cancel',
			],
			null
		);

		$this->assertNotContains( $member_id, $this->get_queued_user_ids(), 'A change that keeps access must not queue members.' );
		Premium_Newsletters::process_access_check_queue();
		$this->assertEmpty( $this->get_list_calls_for( $member_email ) );
	}

	/**
	 * Cancelling at the end of the term (Active to Pending cancel) keeps access, so
	 * the owner gets a remove-only check. A full check would let auto-signup re-add
	 * a premium list the owner had left.
	 */
	public function test_status_change_that_keeps_access_does_not_readd_lists_the_owner_left() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$owner_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$owner_email = get_userdata( $owner_id )->user_email;
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $owner_id,
				'status'      => 'pending-cancel',
				'products'    => [ 100 ],
			]
		);
		// The owner left the premium list on their own.
		\Newspack_Newsletters_Subscription::$contact_lists[ $owner_email ] = [];

		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $owner_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'active',
				'status_after'    => 'pending-cancel',
			],
			null
		);
		$this->assertSame( Premium_Newsletters::SOURCE_ACCESS_KEPT, $this->get_queued_source( $owner_id ), 'A change that keeps access queues the owner for a remove-only check.' );
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( $this->get_list_calls_for( $owner_email ), 'A list the owner left must not be re-added.' );
	}

	/**
	 * A plan switch, including a seat-count change, reports the same status before
	 * and after. Members get a remove-only check, so with auto-signup on, a switch
	 * doesn't re-add a premium list a member left.
	 */
	public function test_plan_switch_does_not_readd_member_who_unsubscribed() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		// The member left the premium list on their own.
		\Newspack_Newsletters_Subscription::$contact_lists[ $member_email ] = [];

		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $owner_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'active',
				'status_after'    => 'active',
			],
			null
		);

		$this->assertSame( Premium_Newsletters::SOURCE_PLAN_SWITCH, $this->get_queued_source( $member_id ), 'A plan switch must give members a remove-only check.' );
		Premium_Newsletters::process_access_check_queue();
		$this->assertEmpty( $this->get_list_calls_for( $member_email ), 'A plan switch must not re-add a list a member left.' );
	}

	/**
	 * A switch to a plan that no longer covers a premium list removes it from the
	 * members: their check is remove-only, not skipped.
	 */
	public function test_plan_switch_removes_member_lists_the_new_plan_does_not_cover() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		\Newspack_Newsletters_Subscription::$contact_lists[ $member_email ] = [ 'newspack-' . $list_post_id ];
		$subscription->products = [ 200 ];

		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $owner_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'active',
				'status_after'    => 'active',
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $member_email );
		$this->assertCount( 1, $calls, 'A downgrade must remove the list from the member.' );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
		$this->assertEmpty( $calls[0]['lists_to_add'] );
	}

	/**
	 * Giving up or taking the owner's seat changes what they can read, so their
	 * restricted lists are checked, and a check after taking a seat can add lists.
	 */
	public function test_owner_seat_change_queues_the_owner() {
		$owner_id         = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );
		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );

		foreach ( [ false, true ] as $holds_seat ) {
			delete_option( Premium_Newsletters::QUEUE_OPTION );
			$this->assertTrue( Group_Subscription::set_owner_seat( $subscription, $holds_seat ) );
			$this->assertSame( Premium_Newsletters::SOURCE_GROUP_MEMBERSHIP, $this->get_queued_source( $owner_id ) );
		}
	}

	/**
	 * A seat change soon after someone joins doesn't replace the new member's
	 * pending check, so auto-signup still adds the lists the group covers.
	 */
	public function test_plan_switch_keeps_a_pending_join_check() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		// The member joins, then the owner changes the seat count before the queue runs.
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $owner_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'active',
				'status_after'    => 'active',
			],
			null
		);

		$this->assertSame( Premium_Newsletters::SOURCE_GROUP_MEMBERSHIP, $this->get_queued_source( $member_id ), 'A plan switch must not replace a pending join check.' );
		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $member_email );
		$this->assertCount( 1, $calls, 'A new member must still be added to the group\'s premium lists.' );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * Joining a group queues a check, so the new member gains premium lists when
	 * auto-signup is on.
	 */
	public function test_member_added_to_group_gains_lists_with_auto_signup() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		Group_Subscription::update_members( $subscription, [ $member_id ] );
		$this->assertContains( $member_id, $this->get_queued_user_ids(), 'Joining a group must queue an access check for the new member.' );
		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $member_email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * Leaving a group queues a check, so the former member loses its premium lists.
	 */
	public function test_member_removed_from_group_loses_lists() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );
		\Newspack_Newsletters_Subscription::$contact_lists[ $member_email ] = [ 'newspack-' . $list_post_id ];

		Group_Subscription::update_members( $subscription, [], [ $member_id ] );
		$this->assertContains( $member_id, $this->get_queued_user_ids(), 'Leaving a group must queue an access check for the former member.' );
		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $member_email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
		$this->assertEmpty( $calls[0]['lists_to_add'] );
	}

	/**
	 * A renewal snapshots each member's lists as it does the owner's, so a member who
	 * unsubscribed from a premium list isn't re-added by auto-signup when the renewal
	 * moves the group through On hold and back to Active.
	 */
	public function test_renewal_does_not_readd_member_who_unsubscribed() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$member_email = get_userdata( $member_id )->user_email;

		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );

		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		// The member left the premium list on their own.
		\Newspack_Newsletters_Subscription::$contact_lists[ $member_email ] = [];

		$event_data = [
			'user_id'         => $owner_id,
			'subscription_id' => $subscription->get_id(),
		];
		Premium_Newsletters::set_subscribed_lists( time(), $event_data, null );
		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			array_merge(
				$event_data,
				[
					'status_before' => 'active',
					'status_after'  => 'on-hold',
				]
			),
			null
		);

		$this->assertSame( Premium_Newsletters::SOURCE_RENEWAL, $this->get_queued_source( $member_id ), 'A renewal must queue members with the renewal source, like the owner.' );
		$this->assertSame( [], get_user_meta( $member_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ), "A renewal must snapshot the member's lists." );

		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( $this->get_list_calls_for( $member_email ), 'A member who unsubscribed must not be re-added on renewal.' );
	}

	// =========================================================================
	// Gifted subscriptions
	// =========================================================================

	/**
	 * Create an active subscription bought by one reader as a gift for another.
	 *
	 * Mirrors WCS Gifting in production: the subscription stays owned by the
	 * purchaser, and the recipient sees it in wcs_get_users_subscriptions().
	 *
	 * @param int   $purchaser_id Purchaser user ID.
	 * @param int   $recipient_id Recipient user ID.
	 * @param array $product_ids  Product IDs the subscription covers.
	 *
	 * @return \WC_Subscription
	 */
	private function create_gifted_subscription( int $purchaser_id, int $recipient_id, array $product_ids ) {
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $purchaser_id,
				'status'      => 'active',
				'products'    => $product_ids,
			]
		);
		\WCS_Gifting::$recipients[ $subscription->get_id() ] = $recipient_id;

		$gift_filter = function ( $subscriptions, $user_id ) use ( $subscription, $recipient_id ) {
			if ( (int) $user_id === $recipient_id ) {
				$subscriptions[ $subscription->get_id() ] = $subscription;
			}
			return $subscriptions;
		};
		add_filter( 'wcs_get_users_subscriptions', $gift_filter, 10, 2 );
		$this->gift_filters[] = $gift_filter;

		return $subscription;
	}

	/**
	 * Hand a gifted subscription to a different recipient, as an admin does by
	 * editing the subscription. Updates the stub's recipient and the filter that
	 * lists the gift under its holder, then fires the hook WCS Gifting fires.
	 *
	 * Assumes the test's only gift is the one being reassigned: it removes every
	 * filter in $this->gift_filters, not just this subscription's.
	 *
	 * @param \WC_Subscription $subscription     The gifted subscription.
	 * @param int              $new_recipient_id The new recipient's user ID.
	 *
	 * @return void
	 */
	private function reassign_gifted_subscription( $subscription, int $new_recipient_id ): void {
		$old_recipient_id = (int) \WCS_Gifting::$recipients[ $subscription->get_id() ];
		foreach ( $this->gift_filters as $gift_filter ) {
			remove_filter( 'wcs_get_users_subscriptions', $gift_filter, 10 );
		}
		$this->gift_filters = [];
		\WCS_Gifting::$recipients[ $subscription->get_id() ] = $new_recipient_id;

		$gift_filter = function ( $subscriptions, $user_id ) use ( $subscription, $new_recipient_id ) {
			if ( (int) $user_id === $new_recipient_id ) {
				$subscriptions[ $subscription->get_id() ] = $subscription;
			}
			return $subscriptions;
		};
		add_filter( 'wcs_get_users_subscriptions', $gift_filter, 10, 2 );
		$this->gift_filters[] = $gift_filter;

		do_action( 'woocommerce_subscriptions_gifting_recipient_changed', $subscription, $new_recipient_id, $old_recipient_id );
	}

	/**
	 * Status changes for a gifted subscription, with the source both readers are
	 * queued with: one that grants access, and one between two statuses that both
	 * grant it, which may only remove lists.
	 *
	 * @return array[]
	 */
	public function data_gift_status_changes() {
		return [
			'access granted' => [ 'pending', 'active', Premium_Newsletters::SOURCE_SUBSCRIPTION_CHANGED ],
			'access kept'    => [ 'active', 'pending-cancel', Premium_Newsletters::SOURCE_ACCESS_KEPT ],
		];
	}

	/**
	 * A subscription event carries the purchaser of a gift, who doesn't hold the
	 * subscription. The recipient does, so they're queued too on every event,
	 * including a change that keeps access, which an owner's group members skip.
	 *
	 * @dataProvider data_gift_status_changes
	 *
	 * @param string $status_before   Status before the event.
	 * @param string $status_after    Status after the event.
	 * @param string $expected_source Source both readers are queued with.
	 */
	public function test_gift_subscription_change_queues_recipient( $status_before, $status_after, $expected_source ) {
		$purchaser_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id'         => $purchaser_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => $status_before,
				'status_after'    => $status_after,
			],
			0,
			Premium_Newsletters::SOURCE_SUBSCRIPTION_CHANGED
		);

		$queued = $this->get_queued_user_ids();
		$this->assertContains( $purchaser_id, $queued, 'The purchaser is still checked: they may lose lists.' );
		$this->assertContains( $recipient_id, $queued, 'The gift recipient must be checked.' );
		$this->assertSame( $expected_source, $this->get_queued_source( $purchaser_id ), 'The purchaser is queued with the source for this status change.' );
		$this->assertSame( $expected_source, $this->get_queued_source( $recipient_id ), 'The recipient is queued with the purchaser\'s source.' );
	}

	/**
	 * The recipient gets the premium lists a gifted subscription covers. The
	 * purchaser doesn't, because content gates grant a gift only to its recipient.
	 */
	public function test_gift_recipient_gets_lists_and_purchaser_does_not() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$purchaser_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$purchaser_email = get_userdata( $purchaser_id )->user_email;
		$recipient_email = get_userdata( $recipient_id )->user_email;

		$list_post_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id'         => $purchaser_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'pending',
				'status_after'    => 'active',
			],
			0,
			Premium_Newsletters::SOURCE_SUBSCRIPTION_CHANGED
		);
		Premium_Newsletters::process_access_check_queue();

		$recipient_calls = $this->get_list_calls_for( $recipient_email );
		$this->assertCount( 1, $recipient_calls, 'The recipient gets one list update.' );
		$this->assertContains( 'newspack-' . $list_post_id, $recipient_calls[0]['lists_to_add'] );

		foreach ( $this->get_list_calls_for( $purchaser_email ) as $call ) {
			$this->assertNotContains( 'newspack-' . $list_post_id, $call['lists_to_add'], 'The purchaser must not gain lists from a subscription they gave away.' );
		}
	}

	/**
	 * A purchaser who also holds a subscription of their own keeps its lists, and
	 * the recipient still gains the gift's.
	 */
	public function test_purchaser_with_own_subscription_keeps_lists() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$purchaser_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$purchaser_email = get_userdata( $purchaser_id )->user_email;
		$recipient_email = get_userdata( $recipient_id )->user_email;

		$list_post_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );
		wcs_create_subscription(
			[
				'customer_id' => $purchaser_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);
		$gift = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );

		Premium_Newsletters::maybe_enqueue_access_check(
			time(),
			[
				'user_id'         => $purchaser_id,
				'subscription_id' => $gift->get_id(),
				'status_before'   => 'pending',
				'status_after'    => 'active',
			],
			0,
			Premium_Newsletters::SOURCE_SUBSCRIPTION_CHANGED
		);
		Premium_Newsletters::process_access_check_queue();

		foreach ( [ $purchaser_email, $recipient_email ] as $email ) {
			$calls = $this->get_list_calls_for( $email );
			$this->assertCount( 1, $calls, 'Both readers get one list update.' );
			$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
			$this->assertEmpty( $calls[0]['lists_to_remove'] );
		}
	}

	/**
	 * A renewal snapshots the gift recipient's lists as it does the purchaser's, so
	 * a recipient who left a premium list isn't re-added by auto-signup.
	 */
	public function test_gift_renewal_attempt_snapshots_recipient() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$purchaser_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_email = get_userdata( $recipient_id )->user_email;

		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );

		\Newspack_Newsletters_Subscription::$contact_lists[ $recipient_email ] = [ 'public-list' ];

		Premium_Newsletters::set_subscribed_lists(
			time(),
			[
				'user_id'         => $purchaser_id,
				'subscription_id' => $subscription->get_id(),
			],
			0
		);

		$this->assertSame( [ 'public-list' ], get_user_meta( $recipient_id, Premium_Newsletters::SUBSCRIBED_LISTS_META_KEY, true ), "A renewal must snapshot the recipient's lists." );
		$this->assertSame( Premium_Newsletters::SOURCE_RENEWAL, $this->get_queued_source( $recipient_id ), 'A renewal must queue the recipient with the renewal source.' );
	}

	/**
	 * When a gift lapses, its recipient loses the premium lists it paid for. The
	 * event names the purchaser, but the recipient holds the access.
	 */
	public function test_lapsed_gift_removes_recipient_lists() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );

		$purchaser_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_email = get_userdata( $recipient_id )->user_email;

		$list_post_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );

		\Newspack_Newsletters_Subscription::$contact_lists[ $recipient_email ] = [ 'newspack-' . $list_post_id ];
		$subscription->set_status( 'cancelled' );

		Premium_Newsletters::handle_product_subscription_changed(
			time(),
			[
				'user_id'         => $purchaser_id,
				'subscription_id' => $subscription->get_id(),
				'status_before'   => 'active',
				'status_after'    => 'cancelled',
			],
			null
		);
		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $recipient_email );
		$this->assertCount( 1, $calls, 'The recipient of a lapsed gift must be removed from its premium lists.' );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
		$this->assertEmpty( $calls[0]['lists_to_add'] );
	}

	/**
	 * Reassigning a gift fires no subscription event, so the hook WCS Gifting fires
	 * queues both readers: the new recipient to gain the lists, the old one to lose them.
	 */
	public function test_gift_recipient_change_queues_both_recipients() {
		$purchaser_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$old_recipient_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$new_recipient_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $old_recipient_id, [ 100 ] );
		// WCS saves the new recipient before it fires the hook.
		\WCS_Gifting::$recipients[ $subscription->get_id() ] = $new_recipient_id;

		do_action( 'woocommerce_subscriptions_gifting_recipient_changed', $subscription, $new_recipient_id, $old_recipient_id );

		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_RECEIVED, $this->get_queued_source( $new_recipient_id ), 'The new recipient is checked for lists to add.' );
		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_REMOVED, $this->get_queued_source( $old_recipient_id ), 'The old recipient is checked for lists to remove only.' );
		$this->assertNotContains( $purchaser_id, $this->get_queued_user_ids(), 'The purchaser is not affected by a change of recipient.' );
	}

	/**
	 * A first recipient takes the subscription over from its buyer, so the buyer
	 * gets a remove-only check: when an admin gives a buyer's own subscription a
	 * recipient, no other event tells the buyer they lost access.
	 */
	public function test_first_gift_recipient_queues_the_buyer_for_removal_only() {
		$purchaser_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );

		do_action( 'woocommerce_subscriptions_gifting_recipient_changed', $subscription, $recipient_id, 0 );

		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_RECEIVED, $this->get_queued_source( $recipient_id ), 'The first recipient is checked for lists to add.' );
		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_REMOVED, $this->get_queued_source( $purchaser_id ), 'The buyer is checked for lists to remove only.' );
	}

	/**
	 * WCS saves the same recipient again when a parent or switch order moves from
	 * processing to completed, and a recheck then could re-add a list the reader
	 * left, so an unchanged recipient queues no one.
	 */
	public function test_unchanged_gift_recipient_queues_no_one() {
		$purchaser_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );

		do_action( 'woocommerce_subscriptions_gifting_recipient_changed', $subscription, $recipient_id, $recipient_id );

		$this->assertSame( [], $this->get_queued_user_ids(), 'An unchanged recipient queues no one.' );
	}

	/**
	 * End to end: after a gift is reassigned, the new recipient gains the gated
	 * list and the old one loses it, with auto-signup on.
	 */
	public function test_reassigned_gift_moves_lists_to_new_recipient() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$purchaser_id        = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$old_recipient_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$new_recipient_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$old_recipient_email = get_userdata( $old_recipient_id )->user_email;
		$new_recipient_email = get_userdata( $new_recipient_id )->user_email;

		$list_post_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $old_recipient_id, [ 100 ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $old_recipient_email ] = [ 'newspack-' . $list_post_id ];

		$this->reassign_gifted_subscription( $subscription, $new_recipient_id );
		Premium_Newsletters::process_access_check_queue();

		$new_calls = $this->get_list_calls_for( $new_recipient_email );
		$this->assertCount( 1, $new_calls, 'The new recipient gets one list update.' );
		$this->assertContains( 'newspack-' . $list_post_id, $new_calls[0]['lists_to_add'] );
		$this->assertEmpty( $new_calls[0]['lists_to_remove'] );

		$old_calls = $this->get_list_calls_for( $old_recipient_email );
		$this->assertCount( 1, $old_calls, 'The old recipient gets one list update.' );
		$this->assertContains( 'newspack-' . $list_post_id, $old_calls[0]['lists_to_remove'] );
		$this->assertEmpty( $old_calls[0]['lists_to_add'], 'Losing a gift must not add lists.' );
	}

	/**
	 * Losing a gift only takes lists away: a reader who still has access some other
	 * way, and who had left the list, isn't re-added by auto-signup.
	 */
	public function test_reassigned_gift_does_not_readd_lists_the_old_recipient_left() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$purchaser_id        = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$old_recipient_id    = $this->create_reader( true );
		$new_recipient_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$old_recipient_email = get_userdata( $old_recipient_id )->user_email;

		$list_post_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $old_recipient_id, [ 100 ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $old_recipient_email ] = [];

		$this->reassign_gifted_subscription( $subscription, $new_recipient_id );
		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_REMOVED, $this->get_queued_source( $old_recipient_id ), 'The handler must queue the old recipient for a remove-only check.' );
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( $this->get_list_calls_for( $old_recipient_email ), 'A reader who left the list must not be re-added when a gift moves away.' );
	}

	/**
	 * Clear a gift's recipient the way an admin does on the subscription edit
	 * screen: WCS removes the recipient while it saves the screen, at priority 50,
	 * and fires no hook. Also drops the filter that listed the gift under its
	 * recipient, so it assumes the test's only gift is the one being cleared.
	 *
	 * @param \WC_Subscription $subscription          The gifted subscription.
	 * @param bool             $keeps_recipient_email Whether the gift was bought at checkout, which leaves the
	 *                                                recipient's email address behind, so WCS still counts it as
	 *                                                a gift. The stub models that as a gift with recipient 0.
	 *
	 * @return void
	 */
	private function clear_gift_recipient_in_admin( $subscription, bool $keeps_recipient_email = false ): void {
		foreach ( $this->gift_filters as $gift_filter ) {
			remove_filter( 'wcs_get_users_subscriptions', $gift_filter, 10 );
		}
		$this->gift_filters = [];

		$clear_recipient = function () use ( $subscription, $keeps_recipient_email ) {
			if ( $keeps_recipient_email ) {
				\WCS_Gifting::$recipients[ $subscription->get_id() ] = 0;
			} else {
				unset( \WCS_Gifting::$recipients[ $subscription->get_id() ] );
			}
		};
		add_action( 'woocommerce_process_shop_order_meta', $clear_recipient, 50 );
		do_action( 'woocommerce_process_shop_order_meta', $subscription->get_id(), $subscription );
		remove_action( 'woocommerce_process_shop_order_meta', $clear_recipient, 50 );
	}

	/**
	 * Ways an admin's save leaves a checkout gift with no recipient.
	 *
	 * @return array[]
	 */
	public function data_checkout_gift_recipient_clears() {
		return [
			'recipient cleared'             => [ false ],
			'customer set to the recipient' => [ true ],
		];
	}

	/**
	 * A gift bought at checkout keeps its recipient's email address when its
	 * recipient is cleared, so it stays a gift that gives no one access. The former
	 * recipient is checked for lists to remove, and no one gets a check that could
	 * add them.
	 *
	 * @dataProvider data_checkout_gift_recipient_clears
	 *
	 * @param bool $customer_set_to_recipient Whether the admin also made the recipient the customer, which
	 *                                        WCS answers by clearing the recipient.
	 */
	public function test_cleared_recipient_of_a_checkout_gift_only_removes_lists( $customer_set_to_recipient ) {
		$purchaser_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );
		if ( $customer_set_to_recipient ) {
			// WCS saves the customer field at priority 10, before its priority-50 recipient save.
			$subscription->data['customer_id'] = $recipient_id;
		}

		$this->clear_gift_recipient_in_admin( $subscription, true );

		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_REMOVED, $this->get_queued_source( $recipient_id ), 'The former recipient is checked for lists to remove only.' );
		$this->assertNotContains( Premium_Newsletters::SOURCE_GIFT_RECEIVED, array_map( [ $this, 'get_queued_source' ], $this->get_queued_user_ids() ), 'No one gains access from a gift that still has a recipient address.' );
	}

	/**
	 * End to end: a gift an admin created on the edit screen has no recipient
	 * email address, so clearing its recipient hands the subscription back to its
	 * buyer. The former recipient loses the gated list and the buyer gains it.
	 */
	public function test_cleared_recipient_of_an_admin_created_gift_moves_lists_back_to_the_buyer() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$purchaser_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id    = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$purchaser_email = get_userdata( $purchaser_id )->user_email;
		$recipient_email = get_userdata( $recipient_id )->user_email;

		$list_post_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_post_id ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $recipient_email ] = [ 'newspack-' . $list_post_id ];

		$this->clear_gift_recipient_in_admin( $subscription );
		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_REMOVED, $this->get_queued_source( $recipient_id ), 'The former recipient is checked for lists to remove only.' );
		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_RECEIVED, $this->get_queued_source( $purchaser_id ), 'The buyer, who holds the subscription again, is checked for lists to add.' );
		Premium_Newsletters::process_access_check_queue();

		$recipient_calls = $this->get_list_calls_for( $recipient_email );
		$this->assertCount( 1, $recipient_calls, 'The former recipient gets one list update.' );
		$this->assertContains( 'newspack-' . $list_post_id, $recipient_calls[0]['lists_to_remove'] );
		$this->assertEmpty( $recipient_calls[0]['lists_to_add'], 'Losing a gift must not add lists.' );

		$purchaser_calls = $this->get_list_calls_for( $purchaser_email );
		$this->assertCount( 1, $purchaser_calls, 'The buyer gets one list update.' );
		$this->assertContains( 'newspack-' . $list_post_id, $purchaser_calls[0]['lists_to_add'] );
	}

	/**
	 * Saving a gift's edit screen without clearing its recipient queues no one: the
	 * recipient's access didn't change, and a check could re-add a list they left.
	 */
	public function test_saving_a_gift_with_its_recipient_unchanged_queues_no_one() {
		$purchaser_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$recipient_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $recipient_id, [ 100 ] );

		do_action( 'woocommerce_process_shop_order_meta', $subscription->get_id(), $subscription );

		$this->assertSame( [], $this->get_queued_user_ids(), 'A save that keeps the recipient queues no one.' );
	}

	/**
	 * A gift's former recipient who is also a member of its group keeps the access they
	 * had, so a check that could add lists would only re-add ones they left.
	 */
	public function test_former_recipient_in_the_group_gets_a_remove_only_check() {
		$purchaser_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$old_recipient_id = $this->create_group_member();
		$new_recipient_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_gifted_subscription( $purchaser_id, $old_recipient_id, [ 100 ] );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		Group_Subscription::update_members( $subscription, [ $old_recipient_id ] );
		delete_option( Premium_Newsletters::QUEUE_OPTION );
		\WCS_Gifting::$recipients[ $subscription->get_id() ] = $new_recipient_id;

		do_action( 'woocommerce_subscriptions_gifting_recipient_changed', $subscription, $new_recipient_id, $old_recipient_id );

		$this->assertSame( Premium_Newsletters::SOURCE_GIFT_REMOVED, $this->get_queued_source( $old_recipient_id ) );
	}

	/**
	 * Turning a group on gives its members a check that can add lists, as joining it
	 * does. Turning it off gives them one that can only take lists away, and so does
	 * turning it on for a gift's recipient, whose access it doesn't change.
	 *
	 * @dataProvider data_group_toggles
	 *
	 * @param string $enabled         The group's enabled setting after the toggle.
	 * @param string $expected_source The source the member is queued with.
	 * @param bool   $is_recipient    Whether the member is also the gift's recipient.
	 */
	public function test_group_toggle_queues_members_by_whether_the_group_is_on( $enabled, $expected_source, $is_recipient = false ) {
		$owner_id     = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$member_id    = $this->create_group_member();
		$this->create_newsletter_gate( [ 100 ], [ $this->create_premium_list() ] );
		$subscription = $this->create_group_subscription( $owner_id, [ 100 ] );
		Group_Subscription::update_members( $subscription, [ $member_id ] );
		$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', $enabled );
		if ( $is_recipient ) {
			\WCS_Gifting::$recipients[ $subscription->get_id() ] = $member_id;
		}
		delete_option( Premium_Newsletters::QUEUE_OPTION );

		do_action( 'newspack_subscription_readers_changed', [ $member_id ], $subscription, true );

		$this->assertSame( [ $member_id ], $this->get_queued_user_ids() );
		$this->assertSame( $expected_source, $this->get_queued_source( $member_id ) );
	}

	/**
	 * Data provider for test_group_toggle_queues_members_by_whether_the_group_is_on().
	 *
	 * @return array[]
	 */
	public function data_group_toggles() {
		return [
			'turned on'                    => [ 'yes', Premium_Newsletters::SOURCE_GROUP_MEMBERSHIP ],
			'turned off'                   => [ 'no', Premium_Newsletters::SOURCE_GIFT_REMOVED ],
			'turned on, for the recipient' => [ 'yes', Premium_Newsletters::SOURCE_GIFT_REMOVED, true ],
		];
	}

	// =========================================================================
	// Group I — one-time purchases
	// =========================================================================

	/**
	 * Create a premium newsletter list.
	 *
	 * @return int List post ID.
	 */
	private function create_premium_list(): int {
		$list_post_id     = $this->factory->post->create( [ 'post_type' => \Newspack\Newsletters\Subscription_Lists::CPT ] );
		$this->post_ids[] = $list_post_id;
		return $list_post_id;
	}

	/**
	 * Create a newsletter gate whose access rule is a one-time purchase.
	 *
	 * @param array $rule_value One-time purchase rule value.
	 * @param array $list_ids   List post IDs for the newsletters content rule.
	 *
	 * @return int Gate post ID.
	 */
	private function create_one_time_purchase_gate( array $rule_value, array $list_ids ): int {
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'One-time Purchase Newsletter Gate' ], Content_Gate::GATE_CPT, true );
		$this->gate_ids[] = $gate_id;

		Content_Gate::update_custom_access_settings(
			$gate_id,
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'one_time_purchase',
							'value' => $rule_value,
						],
					],
				],
			]
		);

		Content_Rules::update_gate_content_rules(
			$gate_id,
			[
				[
					'slug'  => 'newsletters',
					'value' => $list_ids,
				],
			]
		);

		return $gate_id;
	}

	/**
	 * A one-time purchase rule granting 30 days of access.
	 *
	 * @param int[] $product_ids Product IDs the rule names.
	 *
	 * @return array
	 */
	private function thirty_day_rule( array $product_ids = [ self::ONE_TIME_PRODUCT_ID ] ): array {
		return [
			'product_ids'    => $product_ids,
			'duration_value' => 30,
			'duration_unit'  => 'days',
		];
	}

	/**
	 * Create an order for the one-time product.
	 *
	 * @param int    $customer_id  Customer user ID; 0 for a guest order.
	 * @param string $status       Order status.
	 * @param int    $date_created Order creation time.
	 * @param array  $overrides    Order data overrides.
	 *
	 * @return \WC_Order
	 */
	private function create_order( int $customer_id, string $status, int $date_created, array $overrides = [] ) {
		return wc_create_order(
			array_merge(
				[
					'customer_id'   => $customer_id,
					'billing_email' => $customer_id ? get_userdata( $customer_id )->user_email : '',
					'status'        => $status,
					'total'         => 10,
					'date_created'  => gmdate( 'Y-m-d H:i:s', $date_created ),
					'date_paid'     => gmdate( 'Y-m-d H:i:s', $date_created ),
					'items'         => [ new \WC_Order_Item_Product( [ 'product_id' => self::ONE_TIME_PRODUCT_ID ] ) ],
				],
				$overrides
			)
		);
	}

	/**
	 * Move an order to a new status and hand the handler the `woo_order_updated`
	 * events the Data Events listener would build for it.
	 *
	 * @param \WC_Order $order     Order.
	 * @param string    $status_to New status.
	 */
	private function change_order_status( $order, string $status_to ): void {
		$status_from           = $order->get_status();
		$order->data['status'] = $status_to;
		foreach ( \Newspack\Data_Events\Utils::get_woo_order_updated_payloads( $order, $status_to, $status_from ) as $payload ) {
			Premium_Newsletters::handle_woo_order_updated( time(), $payload, null );
		}
	}

	/**
	 * Record that the lapse sweep for the 30-day rule has checked orders created
	 * up to the given time.
	 *
	 * @param int $created Order creation time, as a Unix timestamp.
	 */
	private function set_sweep_position( int $created ): void {
		update_option( Premium_Newsletters::ONE_TIME_PURCHASE_SWEEP_OPTION, [ '30 days' => $created ], false );
	}

	/**
	 * Set how many orders the lapse sweep reads per page.
	 *
	 * @param int|null $page_size Orders per page; null restores the class default.
	 */
	private function set_sweep_page_size( ?int $page_size ): void {
		$sweep_page_size = new \ReflectionProperty( Premium_Newsletters::class, 'sweep_page_size' );
		$sweep_page_size->setAccessible( true );
		$sweep_page_size->setValue( null, $page_size ?? $sweep_page_size->getDefaultValue() );
	}

	/**
	 * Paying for a product a premium newsletter gate's one-time purchase rule
	 * names adds the buyer to the gated lists.
	 */
	public function test_paid_one_time_purchase_adds_premium_lists() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );

		$order = $this->create_order( $user_id, 'pending', time() );
		$this->change_order_status( $order, 'processing' );

		$this->assertSame( Premium_Newsletters::SOURCE_ONE_TIME_PURCHASE, $this->get_queued_source( $user_id ), 'A paid order for a gated product must queue a check for the buyer.' );

		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * The rule counts a guest order toward the account whose email matches the
	 * billing email, so that account is the one checked.
	 */
	public function test_guest_one_time_purchase_queues_account_with_billing_email() {
		$user_id = $this->factory->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'guest-buyer@example.test',
			]
		);
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $this->create_premium_list() ] );

		$order = $this->create_order( 0, 'pending', time(), [ 'billing_email' => 'guest-buyer@example.test' ] );
		$this->change_order_status( $order, 'completed' );

		$this->assertContains( $user_id, $this->get_queued_user_ids() );
	}

	/**
	 * Variations of a product whose gate names one of them.
	 *
	 * @return array[]
	 */
	public function data_variation_purchases() {
		return [
			'the gated variation'    => [ true ],
			'an ungated sibling one' => [ false ],
		];
	}

	/**
	 * A gate can name one variation while the order event carries only the parent
	 * product's ID. Buying that variation queues a check; buying a sibling doesn't,
	 * since its check could re-add lists the reader had left.
	 *
	 * @dataProvider data_variation_purchases
	 *
	 * @param bool $buys_gated_variation Whether the order is for the variation the gate names.
	 */
	public function test_variation_purchase_queues_check_only_for_the_gated_variation( $buys_gated_variation ) {
		$user_id              = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$parent_id            = $this->factory->post->create( [ 'post_type' => 'product' ] );
		$gated_variation_id   = $this->factory->post->create(
			[
				'post_type'   => 'product_variation',
				'post_parent' => $parent_id,
			]
		);
		$sibling_variation_id = $this->factory->post->create(
			[
				'post_type'   => 'product_variation',
				'post_parent' => $parent_id,
			]
		);
		array_push( $this->post_ids, $parent_id, $gated_variation_id, $sibling_variation_id );
		$this->create_one_time_purchase_gate( $this->thirty_day_rule( [ $gated_variation_id ] ), [ $this->create_premium_list() ] );

		$variation_item = new \WC_Order_Item_Product(
			[
				'product_id'   => $parent_id,
				'variation_id' => $buys_gated_variation ? $gated_variation_id : $sibling_variation_id,
			]
		);
		$order          = $this->create_order( $user_id, 'pending', time(), [ 'items' => [ $variation_item ] ] );
		$this->change_order_status( $order, 'processing' );

		$this->assertSame( $buys_gated_variation, in_array( $user_id, $this->get_queued_user_ids(), true ) );
	}

	/**
	 * An order for a product no premium newsletter gate names queues nothing.
	 */
	public function test_order_for_ungated_product_does_not_queue_check() {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $this->create_premium_list() ] );

		$ungated_item = new \WC_Order_Item_Product( [ 'product_id' => self::ONE_TIME_PRODUCT_ID + 1 ] );
		$order        = $this->create_order( $user_id, 'pending', time(), [ 'items' => [ $ungated_item ] ] );
		$this->change_order_status( $order, 'completed' );

		$this->assertNotContains( $user_id, $this->get_queued_user_ids() );
	}

	/**
	 * Order transitions that neither start nor stop an order counting as paid.
	 *
	 * @return array[]
	 */
	public function data_order_transitions_that_leave_paid_status_unchanged() {
		return [
			'pending to failed'       => [ 'pending', 'failed' ],
			'pending to on-hold'      => [ 'pending', 'on-hold' ],
			'processing to completed' => [ 'processing', 'completed' ],
		];
	}

	/**
	 * Only a move into or out of a paid status changes what the order grants, so
	 * other transitions queue nothing.
	 *
	 * @dataProvider data_order_transitions_that_leave_paid_status_unchanged
	 *
	 * @param string $status_from Status before the transition.
	 * @param string $status_to   Status after the transition.
	 */
	public function test_order_transition_that_leaves_paid_status_unchanged_does_not_queue_check( $status_from, $status_to ) {
		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $this->create_premium_list() ] );

		$order = $this->create_order( $user_id, $status_from, time() );
		$this->change_order_status( $order, $status_to );

		$this->assertNotContains( $user_id, $this->get_queued_user_ids() );
	}

	/**
	 * A refund ends the access the purchase granted, so the buyer leaves the gated
	 * lists without waiting for the access window to close.
	 */
	public function test_refunded_one_time_purchase_removes_premium_lists() {
		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];

		$order = $this->create_order( $user_id, 'completed', time() );
		$this->change_order_status( $order, 'refunded' );

		$this->assertSame( Premium_Newsletters::SOURCE_ONE_TIME_PURCHASE_ENDED, $this->get_queued_source( $user_id ), 'A refund must queue a remove-only check.' );

		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
	}

	/**
	 * Once the access window closes, the next queue run finds the purchase that
	 * crossed the cutoff and removes the buyer from the gated lists.
	 */
	public function test_lapsed_one_time_purchase_removes_premium_lists() {
		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];

		// Bought 30 days and 30 minutes ago, so access ran out since the last run an hour ago.
		$this->create_order( $user_id, 'completed', strtotime( '-30 days -30 minutes' ) );
		$this->set_sweep_position( strtotime( '-30 days -1 hour' ) );

		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
	}

	/**
	 * The first sweep for a duration starts from that moment: it records its
	 * position and checks no earlier purchase.
	 */
	public function test_first_sweep_records_its_position_without_checking_earlier_lapses() {
		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];
		$this->create_order( $user_id, 'completed', strtotime( '-30 days -30 minutes' ) );
		$run_started = time();

		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( $this->get_list_calls_for( $email ) );
		$positions = get_option( Premium_Newsletters::ONE_TIME_PURCHASE_SWEEP_OPTION );
		$this->assertGreaterThanOrEqual( strtotime( '-30 days', $run_started ), $positions['30 days'] ?? 0 );
	}

	/**
	 * Orders between the cutoff and a position ahead of it grant access again, so the
	 * sweep goes back to the cutoff to check their readers when that access ends.
	 */
	public function test_sweep_position_ahead_of_the_cutoff_returns_to_it() {
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $this->create_premium_list() ] );
		$this->set_sweep_position( strtotime( '-28 days' ) );

		Premium_Newsletters::enqueue_lapsed_one_time_purchases();

		$this->assertLessThanOrEqual( strtotime( '-30 days' ), get_option( Premium_Newsletters::ONE_TIME_PURCHASE_SWEEP_OPTION )['30 days'] );
	}

	/**
	 * The rule grants only to orders created after the cutoff, so an order created
	 * one second after the last position is the first one the next sweep owes a
	 * check.
	 */
	public function test_sweep_reaches_an_order_created_one_second_after_its_last_position() {
		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];
		$last_position = strtotime( '-30 days -1 hour' );
		$this->create_order( $user_id, 'completed', $last_position + 1 );
		$this->set_sweep_position( $last_position );

		Premium_Newsletters::enqueue_lapsed_one_time_purchases();

		$this->assertContains( $user_id, $this->get_queued_user_ids() );
	}

	/**
	 * Default order queries return refunds too, and a line-item refund carries
	 * the gated product with no customer. The sweep has to step over it and reach
	 * the lapsed orders after it.
	 */
	public function test_sweep_steps_over_refunds_of_gated_purchases() {
		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];
		new \WC_Order_Refund(
			[
				'date_created' => gmdate( 'Y-m-d H:i:s', strtotime( '-30 days -40 minutes' ) ),
				'items'        => [ new \WC_Order_Item_Product( [ 'product_id' => self::ONE_TIME_PRODUCT_ID ] ) ],
			]
		);
		$this->create_order( $user_id, 'completed', strtotime( '-30 days -20 minutes' ) );
		$this->set_sweep_position( strtotime( '-30 days -1 hour' ) );

		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
	}

	/**
	 * A sweep that reaches its page cap picks up on the next run from the second
	 * of the last order it read, so an order created in that same second after
	 * the cap is still checked.
	 */
	public function test_capped_sweep_resumes_from_the_second_it_stopped_in() {
		$this->set_sweep_page_size( 1 );

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $this->create_premium_list() ] );
		$last_position = strtotime( '-30 days -2 hours' );
		$this->set_sweep_position( $last_position );

		// Other buyers' orders fill every page the first run reads. The last of them
		// shares its creation second with the reader's order, which comes after it.
		$cap_second = $last_position + Premium_Newsletters::SWEEP_MAX_PAGES * MINUTE_IN_SECONDS;
		for ( $i = 1; $i <= Premium_Newsletters::SWEEP_MAX_PAGES; $i++ ) {
			$this->create_order( 0, 'completed', $last_position + $i * MINUTE_IN_SECONDS, [ 'billing_email' => "other-buyer-$i@example.test" ] );
		}
		$this->create_order( $user_id, 'completed', $cap_second );

		Premium_Newsletters::enqueue_lapsed_one_time_purchases();
		$this->assertNotContains( $user_id, $this->get_queued_user_ids(), 'The first run stops at its cap before this order.' );

		Premium_Newsletters::enqueue_lapsed_one_time_purchases();
		$this->assertContains( $user_id, $this->get_queued_user_ids(), 'The next run must pick up within the second the first stopped in.' );
	}

	/**
	 * When a single second holds more orders than one run reads, the sweep moves
	 * past that second rather than re-reading the same orders on every run.
	 */
	public function test_capped_sweep_moves_on_when_one_second_fills_a_run() {
		$this->set_sweep_page_size( 1 );
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $this->create_premium_list() ] );
		$last_position = strtotime( '-30 days -2 hours' );
		$this->set_sweep_position( $last_position );
		for ( $i = 0; $i <= Premium_Newsletters::SWEEP_MAX_PAGES; $i++ ) {
			$this->create_order( 0, 'completed', $last_position + 1, [ 'billing_email' => "bulk-buyer-$i@example.test" ] );
		}

		Premium_Newsletters::enqueue_lapsed_one_time_purchases();

		$positions = get_option( Premium_Newsletters::ONE_TIME_PURCHASE_SWEEP_OPTION );
		$this->assertGreaterThan( $last_position, $positions['30 days'] ?? 0 );
	}

	/**
	 * A reader who bought again before the first purchase ran out keeps the lists
	 * when the first purchase lapses.
	 */
	public function test_repurchase_keeps_premium_lists_when_earlier_purchase_lapses() {
		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];
		$this->create_order( $user_id, 'completed', strtotime( '-30 days -30 minutes' ) );
		$this->create_order( $user_id, 'completed', strtotime( '-5 days' ) );
		$this->set_sweep_position( strtotime( '-30 days -1 hour' ) );

		Premium_Newsletters::enqueue_lapsed_one_time_purchases();
		$this->assertSame( Premium_Newsletters::SOURCE_ONE_TIME_PURCHASE_ENDED, $this->get_queued_source( $user_id ), 'The lapse of the first purchase must still queue a check.' );

		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( $this->get_list_calls_for( $email ), 'The newer purchase must keep the reader on the list.' );
	}

	/**
	 * A lapse only takes access away, so its check never re-adds a list the reader
	 * left, even one another gate still entitles them to.
	 */
	public function test_lapse_check_does_not_readd_list_reader_left() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id               = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email                 = get_userdata( $user_id )->user_email;
		$one_time_list_id      = $this->create_premium_list();
		$subscription_list_id  = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $one_time_list_id ] );
		$this->create_newsletter_gate( [ 100 ], [ $subscription_list_id ] );
		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		// Subscribed to the one-time list; left the subscription list on their own.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $one_time_list_id ];
		$this->create_order( $user_id, 'completed', strtotime( '-30 days -30 minutes' ) );
		$this->set_sweep_position( strtotime( '-30 days -1 hour' ) );

		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $one_time_list_id, $calls[0]['lists_to_remove'] );
		$this->assertEmpty( $calls[0]['lists_to_add'], 'A lapse must not re-add a list the reader left.' );
	}

	/**
	 * A reader who pays again in the same hour an older purchase lapses keeps the
	 * check the payment queued, so the lapse can't stop them gaining the lists.
	 */
	public function test_lapse_does_not_replace_a_pending_purchase_check() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );

		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		$this->create_order( $user_id, 'completed', strtotime( '-30 days -30 minutes' ) );
		$this->set_sweep_position( strtotime( '-30 days -1 hour' ) );

		$order = $this->create_order( $user_id, 'pending', time() );
		$this->change_order_status( $order, 'processing' );
		Premium_Newsletters::enqueue_lapsed_one_time_purchases();

		$this->assertSame( Premium_Newsletters::SOURCE_ONE_TIME_PURCHASE, $this->get_queued_source( $user_id ) );

		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_add'] );
	}

	/**
	 * Lapses come from order dates, not stored events, so the sweep keeps its
	 * position while access control stands down and catches up when it returns.
	 */
	public function test_sweep_catches_up_on_lapses_from_while_access_control_was_off() {
		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];
		$this->create_order( $user_id, 'completed', strtotime( '-30 days -2 days' ) );
		$this->set_sweep_position( strtotime( '-30 days -3 days' ) );
		Premium_Newsletters::register_access_check_event();

		// Access control stands down, and a sweep attempted meanwhile does nothing.
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		Premium_Newsletters::register_access_check_event();
		Premium_Newsletters::enqueue_lapsed_one_time_purchases();
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );

		Premium_Newsletters::process_access_check_queue();

		$calls = $this->get_list_calls_for( $email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
	}

	/**
	 * Re-arming the hourly event runs on `init`, so in a page load. The lapse
	 * sweep waits for the scheduled run instead, since after an off window its
	 * catch-up can cover days of orders.
	 */
	public function test_rearming_the_event_leaves_the_sweep_to_cron() {
		global $wc_mocks_get_orders_calls;
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $this->create_premium_list() ] );
		$this->set_sweep_position( strtotime( '-30 days -3 days' ) );
		wp_clear_scheduled_hook( Premium_Newsletters::SCHEDULED_HOOK );
		$wc_mocks_get_orders_calls = 0;

		Premium_Newsletters::register_access_check_event();

		$this->assertNotFalse( wp_next_scheduled( Premium_Newsletters::SCHEDULED_HOOK ) );
		$this->assertSame( 0, (int) $wc_mocks_get_orders_calls, 'Re-arming must not walk orders.' );
	}

	/**
	 * Checks already queued run before the sweep starts, so a sweep that dies,
	 * even on a fatal error no catch can stop, can't hold them up. A sweep that
	 * fails keeps its position so the next run retries the same orders.
	 */
	public function test_queued_checks_run_before_a_failing_sweep() {
		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$list_post_id = $this->create_premium_list();
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $list_post_id ] );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_post_id ];
		$last_position = strtotime( '-30 days -1 hour' );
		$this->set_sweep_position( $last_position );

		// An order in the sweep's window whose line items can't be read. It records
		// how many ESP calls had happened by the time the sweep reached it.
		$lapsed_at        = gmdate( 'Y-m-d H:i:s', strtotime( '-30 days -30 minutes' ) );
		$unreadable_order = new class(
			[
				'status'       => 'completed',
				'date_created' => $lapsed_at,
				'date_paid'    => $lapsed_at,
			]
		) extends \WC_Order {
			/**
			 * ESP calls made before the sweep read this order.
			 *
			 * @var int|null
			 */
			public static $esp_calls_before_sweep = null;

			/**
			 * Fail the way an unreadable order would.
			 *
			 * @param string|string[] $types Item types.
			 * @throws \RuntimeException Always.
			 */
			public function get_items( $types = 'line_item' ) {
				self::$esp_calls_before_sweep = count( \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls );
				throw new \RuntimeException( 'Unreadable order.' );
			}
		};
		Premium_Newsletters::maybe_enqueue_access_check( time(), [ 'user_id' => $user_id ], null );

		Premium_Newsletters::process_access_check_queue();

		$this->assertSame( 1, $unreadable_order::$esp_calls_before_sweep, 'The queued check must run before the sweep starts.' );
		$calls = $this->get_list_calls_for( $email );
		$this->assertCount( 1, $calls );
		$this->assertContains( 'newspack-' . $list_post_id, $calls[0]['lists_to_remove'] );
		$positions = get_option( Premium_Newsletters::ONE_TIME_PURCHASE_SWEEP_OPTION );
		$this->assertSame( $last_position, $positions['30 days'] ?? null, 'A failed sweep must keep its position.' );
	}

	/**
	 * While Woo Memberships is active it still owns list membership, so a purchase
	 * queues nothing and the lapse sweep doesn't look for orders.
	 *
	 * Runs isolated because WC_Memberships, once declared, would make
	 * Memberships::is_active() true for every later test in this process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_one_time_purchases_queue_nothing_while_memberships_is_active() {
		require dirname( __DIR__, 2 ) . '/mocks/wc-memberships-active-mock.php';
		global $wc_mocks_get_orders_calls;

		$user_id = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$this->create_one_time_purchase_gate( $this->thirty_day_rule(), [ $this->create_premium_list() ] );

		$order = $this->create_order( $user_id, 'pending', time() );
		$this->change_order_status( $order, 'completed' );
		$this->assertEmpty( get_option( Premium_Newsletters::QUEUE_OPTION, [] ), 'A purchase must not queue a check while Memberships is active.' );

		$this->create_order( $user_id, 'completed', strtotime( '-30 days -30 minutes' ) );
		$this->set_sweep_position( strtotime( '-30 days -1 hour' ) );
		$wc_mocks_get_orders_calls = 0;

		Premium_Newsletters::enqueue_lapsed_one_time_purchases();

		$this->assertSame( 0, (int) $wc_mocks_get_orders_calls, 'The sweep must not query orders while Memberships is active.' );
		$this->assertEmpty( get_option( Premium_Newsletters::QUEUE_OPTION, [] ) );
	}

	// =========================================================================
	// filter_list_gates() — gate names for the subscribe block
	// =========================================================================

	/**
	 * A gated list maps to its gate; an ungated list is absent.
	 */
	public function test_filter_list_gates_maps_gated_lists_to_their_gates() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		$list_id = $this->create_premium_list();
		$this->create_premium_list();
		$gate_id = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );

		$result = Premium_Newsletters::filter_list_gates( [] );

		$this->assertSame( [ 'newspack-' . $list_id ], array_keys( $result ) );
		$this->assertSame(
			[
				[
					'id'       => $gate_id,
					'title'    => 'Newsletter Gate',
					'edit_url' => admin_url( 'admin.php?page=newspack-premium-newsletters#/edit/' . $gate_id ),
				],
			],
			$result[ 'newspack-' . $list_id ]
		);
	}

	/**
	 * A user who can't open the wizard gets the gate's name without a link.
	 */
	public function test_filter_list_gates_omits_edit_url_without_capability() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'editor' ] ) );
		$list_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_id ] );

		$result = Premium_Newsletters::filter_list_gates( [] );

		$this->assertArrayNotHasKey( 'edit_url', $result[ 'newspack-' . $list_id ][0] );
		$this->assertSame( 'Newsletter Gate', $result[ 'newspack-' . $list_id ][0]['title'] );
	}

	/**
	 * A draft gate restricts nothing, so it marks nothing.
	 */
	public function test_filter_list_gates_excludes_draft_gates() {
		$list_id = $this->create_premium_list();
		$gate_id = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		wp_update_post(
			[
				'ID'          => $gate_id,
				'post_status' => 'draft',
			]
		);

		$this->assertSame( [], Premium_Newsletters::filter_list_gates( [] ) );
	}

	/**
	 * A published gate with neither registration nor paid access switched on
	 * restricts nothing either.
	 */
	public function test_filter_list_gates_excludes_gates_with_no_active_access() {
		$list_id = $this->create_premium_list();
		$gate_id = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		Content_Gate::update_custom_access_settings( $gate_id, [ 'active' => false ] );

		$this->assertSame( [], Premium_Newsletters::filter_list_gates( [] ) );
	}

	/**
	 * A list marked exempt is open to everyone, so the editor must not mark it as
	 * gated. The marker has to mean what the sign-up check means.
	 */
	public function test_filter_list_gates_skips_an_exempt_list() {
		$exempt_id = $this->create_gated_list();
		$gated_id  = $this->create_gated_list();
		update_post_meta( $exempt_id, Content_Restriction_Control::IS_EXEMPT_META_KEY, true );

		$result = Premium_Newsletters::filter_list_gates( [] );

		$this->assertSame( [ 'newspack-' . $gated_id ], array_keys( $result ) );
	}

	/**
	 * With Audience Management off, no list is reported as gated.
	 */
	public function test_filter_list_gates_is_empty_when_gating_is_inactive() {
		$list_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_id ] );

		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$result = Premium_Newsletters::filter_list_gates( [] );
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );

		$this->assertSame( [], $result );
	}

	/**
	 * While Woo Memberships is active it still decides who can join a list, so no
	 * list is reported as gated by Access Control.
	 *
	 * Runs isolated because WC_Memberships, once declared, would make
	 * Memberships::is_active() true for every later test in this process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_filter_list_gates_is_empty_while_memberships_is_active() {
		require dirname( __DIR__, 2 ) . '/mocks/wc-memberships-active-mock.php';

		$list_id = $this->create_premium_list();
		$this->create_newsletter_gate( [ 100 ], [ $list_id ] );

		$this->assertSame( [], Premium_Newsletters::filter_list_gates( [] ) );
	}

	/**
	 * With no premium newsletter gate, the input comes back unchanged and the
	 * lists are never read. Forms call this on every front-end render, so a site
	 * with no gate must not pay for a per-list check.
	 */
	public function test_filter_list_gates_passes_the_input_through_without_gates() {
		global $newsletter_lists_query_count;
		$this->create_premium_list();
		$input                        = [
			'x' => [
				[
					'id'    => 1,
					'title' => 't',
				],
			],
		];
		$newsletter_lists_query_count = 0;

		$this->assertSame( $input, Premium_Newsletters::filter_list_gates( $input ) );
		$this->assertSame( 0, $newsletter_lists_query_count, 'No gate means no list is read.' );
	}

	/**
	 * The callback is hooked.
	 */
	public function test_filter_list_gates_is_hooked() {
		$this->assertSame( 10, has_filter( 'newspack_newsletters_subscription_list_gates', [ Premium_Newsletters::class, 'filter_list_gates' ] ) );
	}

	/**
	 * My Account's subscribe link defaults to the primary subscription tier
	 * product, and keeps a product the publisher picked.
	 */
	public function test_my_account_cta_defaults_to_the_primary_subscription_product() {
		global $products_database;
		$this->assertSame( 10, has_filter( 'newspack_newsletters_my_account_premium_cta_default_product', [ Premium_Newsletters::class, 'filter_my_account_cta_default_product' ] ) );
		$this->assertSame( 10, has_filter( 'newspack_newsletters_my_account_premium_cta_products', [ Premium_Newsletters::class, 'filter_my_account_cta_products' ] ) );
		$this->assertSame( 10, has_filter( 'newspack_newsletters_my_account_premium_cta_product_button', [ Premium_Newsletters::class, 'filter_my_account_cta_product_button' ] ) );

		try {
			delete_option( 'newspack_subscriptions_primary_subscription_tier_product' );
			$this->assertSame( 0, Premium_Newsletters::filter_my_account_cta_default_product( 0 ), 'No primary subscription, no default.' );

			$products_database[501] = new \WC_Product(
				[
					'id'   => 501,
					'name' => 'Digital Subscription',
					'type' => 'subscription',
				]
			);
			update_option( 'newspack_subscriptions_primary_subscription_tier_product', 501 );

			$this->assertSame( 501, Premium_Newsletters::filter_my_account_cta_default_product( 0 ) );
			$this->assertSame( 77, Premium_Newsletters::filter_my_account_cta_default_product( 77 ), 'A product picked earlier is kept.' );
		} finally {
			unset( $products_database[501] );
			delete_option( 'newspack_subscriptions_primary_subscription_tier_product' );
		}
	}

	/**
	 * The subscribe link's product choices add the site's published subscription
	 * products to whatever another filter offered.
	 */
	public function test_my_account_cta_products_lists_subscription_products() {
		global $products_database;
		try {
			$products_database[511] = new \WC_Product(
				[
					'id'   => 511,
					'name' => 'Digital Subscription',
					'type' => 'subscription',
				]
			);
			$products_database[512] = new \WC_Product(
				[
					'id'   => 512,
					'name' => 'Tote Bag',
					'type' => 'simple',
				]
			);
			$products_database[513] = new \WC_Product(
				[
					'id'     => 513,
					'name'   => 'Draft Subscription',
					'type'   => 'subscription',
					'status' => 'draft',
				]
			);
			$offered = [
				[
					'label' => 'Offered',
					'value' => 1,
				],
			];
			$this->assertSame(
				[
					[
						'label' => 'Offered',
						'value' => 1,
					],
					[
						'label' => 'Digital Subscription',
						'value' => 511,
					],
				],
				Premium_Newsletters::filter_my_account_cta_products( $offered )
			);
			$this->assertSame( [ 511 ], wp_list_pluck( Premium_Newsletters::filter_my_account_cta_products( 'not a list' ), 'value' ), 'Unpublished products are left out.' );
		} finally {
			unset( $products_database[511], $products_database[512], $products_database[513] );
		}
	}

	/**
	 * The subscribe link renders nothing for a product readers can't buy, and
	 * keeps whatever another filter already rendered. The product is the primary
	 * subscription the reader holds, so the upgrade link would render for it
	 * without the published check.
	 */
	public function test_my_account_cta_product_button_needs_a_published_product() {
		global $products_database, $subscriptions_database;
		$user_id = self::factory()->user->create();
		try {
			$this->assertSame( '<a>Kept</a>', Premium_Newsletters::filter_my_account_cta_product_button( '<a>Kept</a>', 521, 'Subscribe', 'link' ) );
			$this->assertSame( '', Premium_Newsletters::filter_my_account_cta_product_button( '', 521, 'Subscribe', 'link' ), 'A missing product has no link.' );
			$products_database[521]      = new \WC_Product(
				[
					'id'   => 521,
					'name' => 'Digital Subscription',
					'type' => 'subscription',
				]
			);
			$subscriptions_database[521] = new \WC_Subscription(
				[
					'id'          => 521,
					'customer_id' => $user_id,
					'status'      => 'active',
					'products'    => [ 521 ],
				]
			);
			update_option( 'newspack_subscriptions_primary_subscription_tier_product', 521 );
			wp_set_current_user( $user_id );
			$this->assertStringContainsString( 'upgrade-subscription', Premium_Newsletters::filter_my_account_cta_product_button( '', 521, 'Subscribe', 'link' ), 'A published product the reader holds gets the upgrade link.' );

			$products_database[521]->set_status( 'draft' );
			$this->assertSame( '', Premium_Newsletters::filter_my_account_cta_product_button( '', 521, 'Subscribe', 'link' ), 'A draft product has no link.' );
			$products_database[521]->set_status( 'trash' );
			$this->assertSame( '', Premium_Newsletters::filter_my_account_cta_product_button( '', 521, 'Subscribe', 'link' ), 'A trashed product has no link.' );
		} finally {
			wp_set_current_user( 0 );
			unset( $products_database[521], $subscriptions_database[521] );
			delete_option( 'newspack_subscriptions_primary_subscription_tier_product' );
		}
	}

	/**
	 * A reader who already holds a tier of the primary subscription gets the
	 * upgrade flow on the Newsletters page instead of a checkout for a second
	 * subscription, whether the link names the primary product or one of its tiers.
	 * A group member, who sees the owner's subscription, gets the checkout.
	 */
	public function test_my_account_cta_sends_subscribers_to_the_upgrade_flow() {
		global $products_database, $subscriptions_database;
		$user_id  = self::factory()->user->create();
		$owner_id = self::factory()->user->create();
		$page_url = home_url( '/my-account/newsletters/' );
		$injected = function ( $subscriptions ) use ( $owner_id ) {
			return [
				new \WC_Subscription(
					[
						'id'          => 539,
						'customer_id' => $owner_id,
						'status'      => 'active',
						'products'    => [ 532 ],
					]
				),
			];
		};
		try {
			$products_database[531]      = new \WC_Product(
				[
					'id'       => 531,
					'name'     => 'Membership',
					'type'     => 'grouped',
					'children' => [ 532, 533 ],
				]
			);
			$products_database[532]      = new \WC_Product(
				[
					'id'   => 532,
					'name' => 'Basic',
					'type' => 'subscription',
				]
			);
			$products_database[533]      = new \WC_Product(
				[
					'id'   => 533,
					'name' => 'Premium',
					'type' => 'subscription',
				]
			);
			$products_database[534]      = new \WC_Product(
				[
					'id'   => 534,
					'name' => 'Print Edition',
					'type' => 'subscription',
				]
			);
			$subscriptions_database[538] = new \WC_Subscription(
				[
					'id'          => 538,
					'customer_id' => $user_id,
					'status'      => 'active',
					'products'    => [ 532 ],
				]
			);
			update_option( 'newspack_subscriptions_primary_subscription_tier_product', 531 );
			wp_set_current_user( $user_id );

			$link = Premium_Newsletters::filter_my_account_cta_product_button( '', 531, 'Subscribe now', 'newspack-ui__link', $page_url );
			$this->assertStringContainsString( 'href="' . esc_url( \Newspack\Subscriptions_Tiers::get_upgrade_subscription_url( null, $page_url ) ) . '"', $link );
			$this->assertStringContainsString( 'href="' . esc_url( $page_url ), $link, 'The upgrade opens on the Newsletters page.' );
			$this->assertStringContainsString( 'class="newspack-ui__link"', $link );
			$this->assertStringContainsString( 'Subscribe <span>now<svg', $link, 'The icon stays with the last word.' );
			$this->assertStringNotContainsString( 'newspack_modal_checkout_iframe', $link );

			$this->assertStringContainsString( 'href="' . esc_url( \Newspack\Subscriptions_Tiers::get_upgrade_subscription_url() ) . '"', Premium_Newsletters::filter_my_account_cta_product_button( '', 531, 'Subscribe now', 'newspack-ui__link' ), 'Without a page URL, the upgrade opens on the home page.' );
			$this->assertStringContainsString( 'upgrade-subscription', Premium_Newsletters::filter_my_account_cta_product_button( '', 533, 'Subscribe now', 'newspack-ui__link', $page_url ), 'A tier of the primary subscription also upgrades.' );
			$this->assertStringNotContainsString( 'upgrade-subscription', Premium_Newsletters::filter_my_account_cta_product_button( '', 534, 'Subscribe now', 'newspack-ui__link', $page_url ), 'A product outside the primary subscription is a checkout.' );

			unset( $subscriptions_database[538] );
			add_filter( 'wcs_get_users_subscriptions', $injected );
			$this->assertStringNotContainsString( 'upgrade-subscription', Premium_Newsletters::filter_my_account_cta_product_button( '', 531, 'Subscribe now', 'newspack-ui__link', $page_url ), "A group member can't upgrade the owner's subscription." );
			remove_filter( 'wcs_get_users_subscriptions', $injected );

			wp_set_current_user( 0 );
			$this->assertStringNotContainsString( 'upgrade-subscription', Premium_Newsletters::filter_my_account_cta_product_button( '', 531, 'Subscribe now', 'newspack-ui__link', $page_url ), 'A signed-out reader gets the checkout.' );
		} finally {
			remove_filter( 'wcs_get_users_subscriptions', $injected );
			wp_set_current_user( 0 );
			unset( $products_database[531], $products_database[532], $products_database[533], $products_database[534], $subscriptions_database[538] );
			delete_option( 'newspack_subscriptions_primary_subscription_tier_product' );
		}
	}

	/**
	 * A reader who owns a tier of the primary subscription gets the upgrade link even
	 * when they are also a member of someone else's group subscription to a tier that
	 * comes earlier in the primary subscription's children, and the upgrade modal
	 * switches the reader's own subscription, not the group owner's.
	 */
	public function test_my_account_cta_upgrades_a_group_member_who_owns_a_tier() {
		global $products_database, $subscriptions_database;
		$user_id  = self::factory()->user->create();
		$owner_id = self::factory()->user->create();
		$injected = function ( $subscriptions ) use ( $owner_id ) {
			$group_subscription = new \WC_Subscription(
				[
					'id'          => 549,
					'customer_id' => $owner_id,
					'status'      => 'active',
					'products'    => [ 542 ],
				]
			);
			return [ 549 => $group_subscription ] + $subscriptions;
		};
		try {
			$products_database[541]      = new \WC_Product(
				[
					'id'       => 541,
					'name'     => 'Membership',
					'type'     => 'grouped',
					'children' => [ 542, 543 ],
				]
			);
			$products_database[542]      = new \WC_Product(
				[
					'id'   => 542,
					'name' => 'Basic',
					'type' => 'subscription',
				]
			);
			$products_database[543]      = new \WC_Product(
				[
					'id'   => 543,
					'name' => 'Premium',
					'type' => 'subscription',
				]
			);
			$subscriptions_database[548] = new \WC_Subscription(
				[
					'id'          => 548,
					'customer_id' => $user_id,
					'status'      => 'active',
					'products'    => [ 543 ],
					'items'       => [
						new \WC_Order_Item_Product(
							[
								'id'           => 5481,
								'product_id'   => 543,
								'variation_id' => 0,
							]
						),
					],
				]
			);
			update_option( 'newspack_subscriptions_primary_subscription_tier_product', 541 );
			wp_set_current_user( $user_id );
			add_filter( 'wcs_get_users_subscriptions', $injected );

			$this->assertStringContainsString( 'upgrade-subscription', Premium_Newsletters::filter_my_account_cta_product_button( '', 541, 'Subscribe', 'newspack-ui__link' ) );
			$switch_data = \Newspack\Subscriptions_Tiers::get_product_switch_data( $products_database[541] );
			$this->assertSame( 548, $switch_data['subscription']->get_id() );
		} finally {
			remove_filter( 'wcs_get_users_subscriptions', $injected );
			wp_set_current_user( 0 );
			unset( $products_database[541], $products_database[542], $products_database[543], $subscriptions_database[548] );
			delete_option( 'newspack_subscriptions_primary_subscription_tier_product' );
		}
	}

	/**
	 * The modal checkout button the subscribe link and the countdown banner share
	 * posts the product to the modal checkout.
	 */
	public function test_modal_checkout_button_markup() {
		$html = Content_Gate::render_modal_checkout_button( 541, [ 'product_id' => 541 ], 'Become a member', 'newspack-ui__link', '<svg></svg>' );
		$this->assertStringContainsString( 'target="newspack_modal_checkout_iframe"', $html );
		$this->assertStringContainsString( '<input type="hidden" name="product_id" value="541" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="modal_checkout" value="1" />', $html );
		$this->assertStringContainsString( '<button type="submit" class="newspack-ui__link">Become a <span>member<svg></svg></span></button>', $html );
		$this->assertStringContainsString( 'data-checkout="' . esc_attr( wp_json_encode( [ 'product_id' => 541 ] ) ) . '"', $html );
		$this->assertStringContainsString( '>&lt;b&gt;Join&lt;/b&gt;</button>', Content_Gate::render_modal_checkout_button( 541, [], '<b>Join</b>', 'button' ), 'Without an icon, the label is escaped and left whole.' );
	}

	// =========================================================================
	// Per-gate list hiding — is_list_hidden()
	// =========================================================================

	/**
	 * Create a premium newsletter list behind a gate that hides its lists.
	 *
	 * @param bool $hide Whether the gate hides its lists from readers.
	 *
	 * @return int[] The list post ID, then the gate post ID.
	 */
	private function create_list_behind_gate( bool $hide ): array {
		$list_id = $this->create_premium_list();
		$gate_id = $this->create_newsletter_gate( [ 100 ], [ $list_id ] );
		$this->set_gate_list_settings( $gate_id, [ 'hide_lists' => $hide ] );
		return [ $list_id, $gate_id ];
	}

	/**
	 * A reader who has access still doesn't get a hidden list in the lists shown to
	 * them, while the lists of other gates stay.
	 */
	public function test_filter_subscription_lists_drops_a_hidden_list_the_reader_can_access() {
		list( $hidden_id )  = $this->create_list_behind_gate( true );
		list( $visible_id ) = $this->create_list_behind_gate( false );
		wp_set_current_user( $this->create_reader( true ) );

		$result = Premium_Newsletters::filter_subscription_lists(
			[
				new \Newspack\Newsletters\Subscription_List( $hidden_id ),
				new \Newspack\Newsletters\Subscription_List( $visible_id ),
			]
		);

		// Had the reader lacked access, the visible list would be gone too.
		$this->assertCount( 1, $result );
		$this->assertSame( $visible_id, $result[0]->get_id() );
	}

	/**
	 * An admin-ajax request isn't an admin screen. Background jobs run there as well
	 * as under WP-Cron, so it leaves a hidden list out as the front end does, and a
	 * job under either runner that rewrites a reader's lists from this set can't drop
	 * that list. It keeps a restricted list, as every admin request does.
	 */
	public function test_filter_subscription_lists_drops_hidden_lists_in_admin_ajax() {
		list( $hidden_id )     = $this->create_list_behind_gate( true );
		list( $restricted_id ) = $this->create_list_behind_gate( false );
		wp_set_current_user( $this->create_reader( false ) );
		set_current_screen( 'dashboard' );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$result = Premium_Newsletters::filter_subscription_lists(
			[
				new \Newspack\Newsletters\Subscription_List( $hidden_id ),
				new \Newspack\Newsletters\Subscription_List( $restricted_id ),
			]
		);

		$this->assertSame(
			[ $restricted_id ],
			array_map(
				function ( $list ) {
					return $list->get_id();
				},
				$result
			)
		);
	}

	/**
	 * One gate that hides a list is enough, even when another gate covering the
	 * same list shows it.
	 */
	public function test_list_is_hidden_when_any_gate_hides_it() {
		list( $list_id )  = $this->create_list_behind_gate( true );
		$shown_gate_id    = $this->create_newsletter_gate( [ 200 ], [ $list_id ] );
		$this->set_gate_list_settings( $shown_gate_id, [ 'hide_lists' => false ] );
		list( $other_id ) = $this->create_list_behind_gate( false );

		$this->assertTrue( Premium_Newsletters::is_list_hidden( $list_id ) );
		$this->assertFalse( Premium_Newsletters::is_list_hidden( $other_id ), 'A list no gate hides is shown.' );
	}

	/**
	 * A draft gate restricts nothing, so it hides nothing either.
	 */
	public function test_draft_gate_does_not_hide_its_lists() {
		list( $list_id, $gate_id ) = $this->create_list_behind_gate( true );
		wp_update_post(
			[
				'ID'          => $gate_id,
				'post_status' => 'draft',
			]
		);

		$this->assertFalse( Premium_Newsletters::is_list_hidden( $list_id ) );
	}

	/**
	 * A list marked exempt is open to everyone and Access Control does not govern it,
	 * so a gate that also covers it can't hide it.
	 */
	public function test_exempt_list_is_not_hidden() {
		list( $exempt_id )  = $this->create_list_behind_gate( true );
		list( $visible_id ) = $this->create_list_behind_gate( false );
		update_post_meta( $exempt_id, Content_Restriction_Control::IS_EXEMPT_META_KEY, true );
		wp_set_current_user( $this->create_reader( true ) );

		$this->assertFalse( Premium_Newsletters::is_list_hidden( $exempt_id ) );

		$result = Premium_Newsletters::filter_subscription_lists(
			[
				new \Newspack\Newsletters\Subscription_List( $exempt_id ),
				new \Newspack\Newsletters\Subscription_List( $visible_id ),
			]
		);
		$this->assertSame(
			[ $exempt_id, $visible_id ],
			array_map(
				function ( $list ) {
					return $list->get_id();
				},
				$result
			)
		);
	}

	/**
	 * A published gate with neither registration nor paid access on restricts
	 * nothing, so it hides nothing either.
	 */
	public function test_gate_without_an_access_mode_does_not_hide_its_lists() {
		list( $list_id, $gate_id ) = $this->create_list_behind_gate( true );
		Content_Gate::update_custom_access_settings( $gate_id, [ 'active' => false ] );

		$this->assertFalse( Premium_Newsletters::is_list_hidden( $list_id ) );
	}

	/**
	 * With Audience Management off, gates restrict nothing, so nothing is hidden.
	 */
	public function test_hidden_lists_are_not_hidden_when_gating_is_inactive() {
		list( $list_id ) = $this->create_list_behind_gate( true );

		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$hidden = Premium_Newsletters::is_list_hidden( $list_id );
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );

		$this->assertFalse( $hidden );
	}

	/**
	 * While Woo Memberships is active it still decides who can join a list, so no
	 * list is hidden by a gate.
	 *
	 * Runs isolated because WC_Memberships, once declared, would make
	 * Memberships::is_active() true for every later test in this process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_hidden_lists_are_not_hidden_while_memberships_is_active() {
		require dirname( __DIR__, 2 ) . '/mocks/wc-memberships-active-mock.php';

		list( $list_id ) = $this->create_list_behind_gate( true );

		$this->assertFalse( Premium_Newsletters::is_list_hidden( $list_id ) );
	}

	/**
	 * The Subscribe block's "show premium lists" mode renders every list that has a
	 * gate but is missing from the shown lists, so a hidden list must carry no gate
	 * on the front end.
	 */
	public function test_filter_list_gates_omits_hidden_lists_on_the_front_end() {
		list( $hidden_id )  = $this->create_list_behind_gate( true );
		list( $visible_id ) = $this->create_list_behind_gate( false );

		$result = Premium_Newsletters::filter_list_gates( [] );

		$this->assertSame( [ 'newspack-' . $visible_id ], array_keys( $result ) );
		$this->assertArrayNotHasKey( 'newspack-' . $hidden_id, $result );
	}

	/**
	 * The block editor reads the same map from an admin request, and keeps a hidden
	 * list's gate so the editor can still name it.
	 */
	public function test_filter_list_gates_keeps_hidden_lists_in_admin() {
		list( $hidden_id ) = $this->create_list_behind_gate( true );
		set_current_screen( 'dashboard' );

		$result = Premium_Newsletters::filter_list_gates( [] );

		$this->assertArrayHasKey( 'newspack-' . $hidden_id, $result );
	}

	/**
	 * An admin-ajax request isn't an admin screen, so a hidden list carries no gate
	 * there either, matching the lists filter_subscription_lists() leaves out.
	 */
	public function test_filter_list_gates_omits_hidden_lists_in_admin_ajax() {
		list( $hidden_id )  = $this->create_list_behind_gate( true );
		list( $visible_id ) = $this->create_list_behind_gate( false );
		set_current_screen( 'dashboard' );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$result = Premium_Newsletters::filter_list_gates( [] );

		$this->assertSame( [ 'newspack-' . $visible_id ], array_keys( $result ) );
		$this->assertArrayNotHasKey( 'newspack-' . $hidden_id, $result );
	}

	/**
	 * Hiding is only about what readers see. A hidden list still gains a reader who
	 * has access, and still loses one whose access ends.
	 */
	public function test_access_check_still_adds_and_removes_a_hidden_list() {
		list( $list_id, $gate_id ) = $this->create_list_behind_gate( true );
		$this->set_gate_list_settings( $gate_id, [ 'auto_signup' => 'on' ] );

		$user_id      = $this->factory->user->create( [ 'role' => 'subscriber' ] );
		$email        = get_userdata( $user_id )->user_email;
		$subscription = wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);

		$this->run_access_check( $user_id );

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls, 'A reader with access is added to a hidden list.' );
		$this->assertContains( 'newspack-' . $list_id, $calls[0]['lists_to_add'] );

		\Newspack_Newsletters_Contacts::reset_calls();
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_id ];
		$subscription->set_status( 'cancelled' );

		$this->run_access_check( $user_id );

		$calls = \Newspack_Newsletters_Contacts::$add_and_remove_lists_calls;
		$this->assertCount( 1, $calls, 'A reader whose subscription lapses is removed from a hidden list.' );
		$this->assertContains( 'newspack-' . $list_id, $calls[0]['lists_to_remove'] );
		$this->assertEmpty( $calls[0]['lists_to_add'] );
	}

	// =========================================================================
	// filter_subscribe_lists() — sign-up enforcement
	// =========================================================================

	/**
	 * A logged-in reader with access can sign their own address up for a gated list.
	 */
	public function test_filter_subscribe_lists_keeps_gated_list_for_own_address_with_access() {
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		wp_set_current_user( $user_id );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->filter_sign_up( $list_id, get_userdata( $user_id )->user_email ) );
	}

	/**
	 * A logged-in reader without access can't, even for their own address.
	 */
	public function test_filter_subscribe_lists_removes_gated_list_for_own_address_without_access() {
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader();
		wp_set_current_user( $user_id );

		$this->assertSame( [], $this->filter_sign_up( $list_id, get_userdata( $user_id )->user_email ) );
	}

	/**
	 * A signed-out request is refused whatever address it submits. The answer
	 * must not depend on whether that address belongs to someone with access, or
	 * a sign-up attempt would reveal who is a paying subscriber.
	 */
	public function test_filter_subscribe_lists_refuses_a_signed_out_request_whatever_the_address() {
		$list_id    = $this->create_gated_list();
		$entitled   = get_userdata( $this->create_reader( true ) )->user_email;
		$unentitled = get_userdata( $this->create_reader() )->user_email;
		wp_set_current_user( 0 );

		$this->assertSame( [], $this->filter_sign_up( $list_id, $entitled ) );
		$this->assertSame( [], $this->filter_sign_up( $list_id, $unentitled ) );
		$this->assertSame( [], $this->filter_sign_up( $list_id, 'nobody@example.com' ) );
	}

	/**
	 * A logged-in reader with access can't sign someone else's address up, and
	 * again the answer is the same whether or not that other person has access.
	 */
	public function test_filter_subscribe_lists_refuses_another_readers_address() {
		$list_id    = $this->create_gated_list();
		$entitled   = get_userdata( $this->create_reader( true ) )->user_email;
		$unentitled = get_userdata( $this->create_reader() )->user_email;
		wp_set_current_user( $this->create_reader( true ) );

		$this->assertSame( [], $this->filter_sign_up( $list_id, $entitled ) );
		$this->assertSame( [], $this->filter_sign_up( $list_id, $unentitled ) );
	}

	/**
	 * An administrator can edit every list, so judging by the session alone would
	 * let them subscribe anyone. They are refused for other people's addresses too.
	 */
	public function test_filter_subscribe_lists_refuses_an_administrator_signing_up_someone_else() {
		$list_id  = $this->create_gated_list();
		$entitled = get_userdata( $this->create_reader( true ) )->user_email;
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertSame( [], $this->filter_sign_up( $list_id, $entitled ) );
	}

	/**
	 * A form submits the ESP's own ID for a remote list, not the local `newspack-`
	 * ID. The refusal has to hold for that ID too, or anyone could join a gated
	 * list by naming it that way.
	 */
	public function test_filter_subscribe_lists_refuses_a_gated_remote_list_by_its_esp_id() {
		$list_id = $this->create_gated_list();
		update_post_meta( $list_id, '_remote_id', 'esp-list-1' );
		wp_set_current_user( 0 );

		$this->assertSame( [], Premium_Newsletters::filter_subscribe_lists( [ 'esp-list-1' ], [ 'email' => 'nobody@example.com' ] ) );
	}

	/**
	 * A list no gate restricts stays open to anyone, for any address.
	 */
	public function test_filter_subscribe_lists_keeps_ungated_lists_for_anyone() {
		$gated_id = $this->create_gated_list();
		$free_id  = $this->create_premium_list();
		wp_set_current_user( 0 );

		$this->assertSame( [ 'newspack-' . $free_id ], $this->filter_sign_up( $free_id, 'nobody@example.com' ) );
		$this->assertSame(
			[ 'newspack-' . $free_id ],
			Premium_Newsletters::filter_subscribe_lists(
				[ 'newspack-' . $gated_id, 'newspack-' . $free_id ],
				[ 'email' => 'nobody@example.com' ]
			),
			'A refused list is dropped and the rest are reindexed.'
		);
	}

	/**
	 * Only subscription lists are judged. A public list ID can name any post, and
	 * judging an ordinary gated article here would let a sign-up attempt reveal
	 * who can read it. The site keeps a gated list so the no-gates shortcut does
	 * not answer before the post type is read.
	 */
	public function test_filter_subscribe_lists_does_not_judge_other_posts_on_a_site_with_newsletter_gates() {
		$this->create_gated_list();
		$post_id          = $this->factory->post->create();
		$this->post_ids[] = $post_id;
		$gate_id          = Content_Gate::create_gate( [ 'title' => 'Paywall' ] );
		$this->gate_ids[] = $gate_id;
		Content_Gate::update_custom_access_settings(
			$gate_id,
			[
				'active'       => true,
				'access_rules' => [
					[
						[
							'slug'  => 'subscription',
							'value' => [ 100 ],
						],
					],
				],
			]
		);
		Content_Rules::update_gate_content_rules(
			$gate_id,
			[
				[
					'slug'  => 'specific_posts',
					'value' => [ $post_id ],
				],
			]
		);
		wp_set_current_user( 0 );

		$this->assertTrue( Content_Restriction_Control::post_has_restrictions( false, $post_id ), 'The article must be gated for this test to mean anything.' );
		$this->assertSame( [ 'newspack-' . $post_id ], $this->filter_sign_up( $post_id, 'nobody@example.com' ) );
	}

	/**
	 * An ID that resolves to nothing is left for upsert() to report.
	 */
	public function test_filter_subscribe_lists_leaves_unknown_ids_alone() {
		$this->create_gated_list();
		wp_set_current_user( 0 );

		$this->assertSame(
			[ 'not-a-list' ],
			Premium_Newsletters::filter_subscribe_lists( [ 'not-a-list' ], [ 'email' => 'nobody@example.com' ] )
		);
	}

	/**
	 * With Audience Management off, Access Control restricts nothing.
	 */
	public function test_filter_subscribe_lists_stands_down_when_gating_is_inactive() {
		$list_id = $this->create_gated_list();
		wp_set_current_user( 0 );

		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$result = $this->filter_sign_up( $list_id, 'nobody@example.com' );
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );

		$this->assertSame( [ 'newspack-' . $list_id ], $result );
	}

	/**
	 * The submitted address is compared with the session reader's own whatever its
	 * case. A reader who types their address in capitals is still signing up their
	 * own, and the comparison must not lean on the database's collation to say so.
	 */
	public function test_filter_subscribe_lists_matches_own_address_whatever_its_case() {
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		wp_set_current_user( $user_id );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->filter_sign_up( $list_id, strtoupper( get_userdata( $user_id )->user_email ) ) );
	}

	/**
	 * An address that isn't a string matches no one, and doesn't throw. Contact data
	 * can come from a request, where a caller can send an array.
	 */
	public function test_filter_subscribe_lists_ignores_a_non_string_address() {
		$list_id = $this->create_gated_list();
		wp_set_current_user( $this->create_reader( true ) );

		$result = Premium_Newsletters::filter_subscribe_lists( [ 'newspack-' . $list_id ], [ 'email' => [ 'x@example.com' ] ] );

		$this->assertSame( [], $result );
	}

	/**
	 * A list marked exempt is open to anyone, whatever address they submit.
	 */
	public function test_filter_subscribe_lists_keeps_an_exempt_list_for_anyone() {
		$list_id = $this->create_gated_list();
		update_post_meta( $list_id, Content_Restriction_Control::IS_EXEMPT_META_KEY, true );
		wp_set_current_user( 0 );

		$this->assertFalse( Content_Restriction_Control::post_has_restrictions( false, $list_id ), 'The exemption must open the list for this test to mean anything.' );
		$this->assertSame( [ 'newspack-' . $list_id ], $this->filter_sign_up( $list_id, 'nobody@example.com' ) );
	}

	/**
	 * While Woo Memberships is active it still decides who can join a list, so the
	 * sign-up check leaves every list alone.
	 *
	 * Runs isolated because WC_Memberships, once declared, would make
	 * Memberships::is_active() true for every later test in this process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_filter_subscribe_lists_stands_down_while_memberships_is_active() {
		require dirname( __DIR__, 2 ) . '/mocks/wc-memberships-active-mock.php';

		$list_id = $this->create_gated_list();
		wp_set_current_user( 0 );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->filter_sign_up( $list_id, 'nobody@example.com' ) );
	}

	/**
	 * With no premium newsletter gates, no list can be gated, so the sign-up passes
	 * through whatever the lists are. An ID that names no list at all is simply
	 * returned too.
	 */
	public function test_filter_subscribe_lists_does_nothing_without_gates() {
		$list_id = $this->create_premium_list();
		wp_set_current_user( 0 );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->filter_sign_up( $list_id, 'nobody@example.com' ) );
		$this->assertSame(
			[ 'newspack-999999' ],
			Premium_Newsletters::filter_subscribe_lists( [ 'newspack-999999' ], [ 'email' => 'nobody@example.com' ] )
		);
	}

	/**
	 * The callback is hooked where newsletters applies the filter.
	 */
	public function test_filter_subscribe_lists_is_hooked() {
		$this->assertSame( 10, has_filter( 'newspack_newsletters_subscribe_lists', [ Premium_Newsletters::class, 'filter_subscribe_lists' ] ) );

		$list_id = $this->create_gated_list();
		wp_set_current_user( 0 );
		$result = apply_filters( 'newspack_newsletters_subscribe_lists', [ 'newspack-' . $list_id ], [ 'email' => 'nobody@example.com' ], 'Test' );

		$this->assertSame( [], $result );
	}

	/**
	 * A gate published after the first sign-up check is seen by the next one. The
	 * no-gates shortcut must not trust a memo that nothing clears: in a process
	 * that lives across requests, a publisher who adds a premium gate would
	 * otherwise find their list still open to everyone.
	 *
	 * Within one test the Premium_Newsletters gate memo persists (set_up() resets
	 * it only between tests), which is what lets this catch the stale read.
	 */
	public function test_filter_subscribe_lists_sees_a_gate_published_after_the_first_check() {
		$list_id = $this->create_premium_list();
		wp_set_current_user( 0 );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->filter_sign_up( $list_id, 'nobody@example.com' ), 'With no gate, the list is open.' );

		$this->create_newsletter_gate( [ 100 ], [ $list_id ] );

		$this->assertSame( [], $this->filter_sign_up( $list_id, 'nobody@example.com' ), 'Once a gate names the list, the next check must refuse it.' );
	}

	// =========================================================================
	// filter_sign_up_error_message() — telling a refused reader what to do
	// =========================================================================

	/**
	 * The message must not depend on who the submitted address belongs to. If it
	 * did, a signed-out request could tell a paying subscriber's address from
	 * anyone else's, which is what the sign-up rule was built to prevent.
	 */
	public function test_sign_up_error_message_is_the_same_whoever_the_address_belongs_to() {
		$list_id    = $this->create_gated_list();
		$entitled   = get_userdata( $this->create_reader( true ) )->user_email;
		$unentitled = get_userdata( $this->create_reader() )->user_email;
		wp_set_current_user( 0 );

		$messages = [];
		foreach ( [ $entitled, $unentitled, 'nobody@example.com' ] as $email ) {
			$this->filter_sign_up( $list_id, $email );
			$messages[] = $this->get_refusal_message( $list_id, $email );
		}

		$sign_in = 'Sign in with this email address to subscribe to premium newsletters.';
		$this->assertSame( [ $sign_in, $sign_in, $sign_in ], $messages );
	}

	/**
	 * A signed-in reader signing up their own address, without access, is told
	 * their account lacks it. This is about their own account, so it reveals
	 * nothing about anyone else.
	 */
	public function test_sign_up_error_message_tells_a_reader_without_access_so() {
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader();
		$email   = get_userdata( $user_id )->user_email;
		wp_set_current_user( $user_id );

		$this->filter_sign_up( $list_id, $email );

		$this->assertSame( 'This account doesn\'t include access to premium newsletters.', $this->get_refusal_message( $list_id, $email ) );
	}

	/**
	 * A signed-in reader with access who submits someone else's address is told to
	 * sign in with that address, the same as a signed-out request. Their own
	 * access is not what was refused, and the answer is the same whether or not
	 * the other person has an account or access.
	 */
	public function test_sign_up_error_message_tells_a_reader_to_sign_in_for_another_address() {
		$list_id    = $this->create_gated_list();
		$entitled   = get_userdata( $this->create_reader( true ) )->user_email;
		$unentitled = get_userdata( $this->create_reader() )->user_email;
		wp_set_current_user( $this->create_reader( true ) );

		$messages = [];
		foreach ( [ $entitled, $unentitled, 'nobody@example.com' ] as $email ) {
			$this->filter_sign_up( $list_id, $email );
			$messages[] = $this->get_refusal_message( $list_id, $email );
		}

		$sign_in = 'Sign in with this email address to subscribe to premium newsletters.';
		$this->assertSame( [ $sign_in, $sign_in, $sign_in ], $messages );
	}

	/**
	 * An error this class did not cause keeps its message, and so does a value that
	 * is not an error at all.
	 */
	public function test_sign_up_error_message_leaves_other_errors_alone() {
		$list_id = $this->create_gated_list();
		wp_set_current_user( 0 );
		$this->filter_sign_up( $list_id, 'nobody@example.com' );

		$this->assertSame( 'Generic.', Premium_Newsletters::filter_sign_up_error_message( 'Generic.', [], new \WP_Error( 'some_other_error', 'x' ) ) );
		$this->assertSame( 'Generic.', Premium_Newsletters::filter_sign_up_error_message( 'Generic.', [], 'newspack_newsletters_lists_not_allowed' ) );
		$this->assertSame( 'Generic.', Premium_Newsletters::filter_sign_up_error_message( 'Generic.', [], null ) );
		$this->assertSame( 'Generic.', Premium_Newsletters::filter_sign_up_error_message( 'Generic.' ) );
	}

	/**
	 * The same error code is also returned when a sign-up names no usable list, or
	 * when something else refused it. Access Control claims only the refusals it
	 * made, and a later sign-up that refused nothing does not inherit an earlier
	 * one's reason.
	 */
	public function test_sign_up_error_message_only_claims_its_own_refusals() {
		$gated_id = $this->create_gated_list();
		$free_id  = $this->create_premium_list();
		wp_set_current_user( 0 );

		$this->filter_sign_up( $free_id, 'nobody@example.com' );
		$this->assertSame( 'Generic.', $this->get_refusal_message( $free_id, 'nobody@example.com' ), 'Nothing was refused, so the generic message stands.' );

		$this->filter_sign_up( $gated_id, 'nobody@example.com' );
		$this->assertNotSame( 'Generic.', $this->get_refusal_message( $gated_id, 'nobody@example.com' ), 'The refusal must be claimed for this test to mean anything.' );

		$this->filter_sign_up( $free_id, 'nobody@example.com' );
		$this->assertSame( 'Generic.', $this->get_refusal_message( $free_id, 'nobody@example.com' ), 'The earlier sign-up\'s reason must not be read for this one.' );
	}

	/**
	 * A reason speaks only for the address it was recorded for. A sign-up that
	 * never reaches the filter can still return the same error code, and it must
	 * not pick up a reason left by an earlier sign-up for someone else.
	 */
	public function test_sign_up_error_message_ignores_a_refusal_recorded_for_another_address() {
		$list_id = $this->create_gated_list();
		wp_set_current_user( 0 );

		$this->filter_sign_up( $list_id, 'First@example.com' );

		$this->assertNotSame( 'Generic.', $this->get_refusal_message( $list_id, 'First@example.com' ), 'The refusal must be claimed for this test to mean anything.' );
		$this->assertNotSame( 'Generic.', $this->get_refusal_message( $list_id, 'FIRST@EXAMPLE.COM' ), 'The same address in another case is the same address.' );
		$this->assertSame( 'Generic.', $this->get_refusal_message( $list_id, 'second@example.com' ) );
	}

	/**
	 * A sign-up that returns before judging any list also resets the reason, so a
	 * refusal is never read for a request that did not make one.
	 */
	public function test_sign_up_error_message_is_reset_by_a_sign_up_that_returns_early() {
		$list_id = $this->create_gated_list();
		wp_set_current_user( 0 );

		$this->filter_sign_up( $list_id, 'nobody@example.com' );
		$this->assertNotSame( 'Generic.', $this->get_refusal_message( $list_id, 'nobody@example.com' ), 'The refusal must be claimed for this test to mean anything.' );
		Premium_Newsletters::filter_subscribe_lists( [], [ 'email' => 'nobody@example.com' ] );
		$this->assertSame( 'Generic.', $this->get_refusal_message( $list_id, 'nobody@example.com' ), 'An empty sign-up refused nothing.' );

		$this->filter_sign_up( $list_id, 'nobody@example.com' );
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->filter_sign_up( $list_id, 'nobody@example.com' );
		remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		$this->assertSame( 'Generic.', $this->get_refusal_message( $list_id, 'nobody@example.com' ), 'A sign-up while gating is off refused nothing.' );
	}

	/**
	 * The callback runs after the provider's own, which hooks at 10, and is handed
	 * all three arguments the filter passes.
	 */
	public function test_sign_up_error_message_is_hooked() {
		$this->assertSame( 20, has_filter( 'newspack_newsletters_add_contact_reader_error_message', [ Premium_Newsletters::class, 'filter_sign_up_error_message' ] ) );

		$list_id = $this->create_gated_list();
		wp_set_current_user( 0 );
		$this->filter_sign_up( $list_id, 'nobody@example.com' );
		$result = apply_filters(
			'newspack_newsletters_add_contact_reader_error_message',
			'Generic.',
			[
				'email' => 'nobody@example.com',
				'lists' => [ 'newspack-' . $list_id ],
			],
			new \WP_Error( 'newspack_newsletters_lists_not_allowed', 'x' )
		);

		$this->assertSame( 'Sign in with this email address to subscribe to premium newsletters.', $result );
	}

	/*
	 * Group L: automatic sign-up adds a list to a reader at most once.
	 */

	/**
	 * Forget the gates and restricted lists Premium_Newsletters looked up, so a
	 * gate created since is seen.
	 */
	private function reset_gate_lookups(): void {
		$restricted_lists_reflection = new \ReflectionProperty( Premium_Newsletters::class, 'restricted_lists' );
		$restricted_lists_reflection->setAccessible( true );
		$restricted_lists_reflection->setValue( null, [] );
		$gates_reflection = new \ReflectionProperty( Premium_Newsletters::class, 'gates' );
		$gates_reflection->setAccessible( true );
		$gates_reflection->setValue( null, null );
	}

	/**
	 * Set the seed's batch size and time budget; null restores a default.
	 *
	 * @param int|null $batch_size  Readers per batch.
	 * @param int|null $time_budget Seconds per run.
	 */
	private function set_seed_limits( ?int $batch_size, ?int $time_budget ): void {
		$limits = [
			'seed_batch_size'  => $batch_size,
			'seed_time_budget' => $time_budget,
		];
		foreach ( $limits as $seed_property => $value ) {
			$seed_property_reflection = new \ReflectionProperty( Premium_Newsletters::class, $seed_property );
			$seed_property_reflection->setAccessible( true );
			$seed_property_reflection->setValue( null, $value ?? $seed_property_reflection->getDefaultValue() );
		}
	}

	/**
	 * Lists an access-check call asked the ESP to add for the reader.
	 *
	 * @param string $email Reader's address.
	 *
	 * @return string[] Public list IDs.
	 */
	private function get_lists_added_for( string $email ): array {
		$added = [];
		foreach ( $this->get_list_calls_for( $email ) as $call ) {
			$added = array_merge( $added, $call['lists_to_add'] );
		}
		return $added;
	}

	/**
	 * Start the seed over, as on a site where it has never run.
	 */
	private function reset_seed(): void {
		delete_option( Premium_Newsletters::SEED_OPTION );
		wp_clear_scheduled_hook( Premium_Newsletters::SEED_HOOK );
	}

	/**
	 * A reader who leaves a list the check added stays off it: no later check, from
	 * any source that can add lists, puts them back.
	 */
	public function test_reader_who_left_an_auto_added_list_is_not_added_again() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		$email   = get_userdata( $user_id )->user_email;

		$this->run_access_check( $user_id );
		$this->assertSame( [ 'newspack-' . $list_id ], $this->get_lists_added_for( $email ), 'The first check signs the reader up.' );

		// The reader leaves the list, in My Account or through the ESP.
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [];
		\Newspack_Newsletters_Contacts::reset_calls();

		$this->run_access_check( $user_id );
		Premium_Newsletters::handle_reader_verified( time(), [ 'user_id' => $user_id ], null );
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( $this->get_lists_added_for( $email ), 'A later check must not add the list again.' );
	}

	/**
	 * A renewal skips a list the check already added, even when the renewal
	 * snapshot says the reader was on it: the ESP dropping them in between is
	 * the reader leaving as far as the site can tell.
	 */
	public function test_renewal_does_not_add_a_list_again() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		$email   = get_userdata( $user_id )->user_email;
		$this->run_access_check( $user_id );

		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_id ];
		Premium_Newsletters::set_subscribed_lists( time(), [ 'user_id' => $user_id ], null );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [];
		\Newspack_Newsletters_Contacts::reset_calls();
		Premium_Newsletters::process_access_check_queue();

		$this->assertEmpty( $this->get_lists_added_for( $email ) );
	}

	/**
	 * A reader whose subscription ends is taken off the list, and is not signed up
	 * again when they subscribe later: the one sign-up was spent.
	 */
	public function test_reader_who_regains_access_is_not_signed_up_again() {
		global $subscriptions_database;
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		$email   = get_userdata( $user_id )->user_email;
		$this->run_access_check( $user_id );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_id ];

		reset( $subscriptions_database )->update_status( 'cancelled' );
		$this->reset_restriction_cache();
		\Newspack_Newsletters_Contacts::reset_calls();
		$this->run_access_check( $user_id );
		$this->assertSame( [ 'newspack-' . $list_id ], $this->get_list_calls_for( $email )[0]['lists_to_remove'], 'A cancelled subscription takes the reader off the list.' );

		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [];
		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);
		$this->reset_restriction_cache();
		\Newspack_Newsletters_Contacts::reset_calls();
		$this->run_access_check( $user_id );

		$this->assertEmpty( $this->get_lists_added_for( $email ) );
	}

	/**
	 * An on-hold subscription can still come back, so the reader keeps their lists
	 * until it ends.
	 */
	public function test_on_hold_subscription_keeps_reader_on_lists_until_it_ends() {
		global $subscriptions_database;
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		$email   = get_userdata( $user_id )->user_email;
		$this->run_access_check( $user_id );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_id ];
		$subscription = reset( $subscriptions_database );

		$subscription->update_status( 'on-hold' );
		$this->reset_restriction_cache();
		\Newspack_Newsletters_Contacts::reset_calls();
		$this->run_access_check( $user_id );
		$this->assertEmpty( $this->get_list_calls_for( $email ), 'On hold, the reader stays on the list.' );

		$subscription->update_status( 'expired' );
		$this->reset_restriction_cache();
		$this->run_access_check( $user_id );
		$this->assertSame( [ 'newspack-' . $list_id ], $this->get_list_calls_for( $email )[0]['lists_to_remove'], 'Expired, the reader is taken off.' );
	}

	/**
	 * Only an on-hold subscription that grants the list keeps the reader on it.
	 */
	public function test_on_hold_subscription_for_another_product_does_not_keep_lists() {
		global $subscriptions_database;
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		$email   = get_userdata( $user_id )->user_email;
		$this->run_access_check( $user_id );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_id ];
		$granting_subscription = reset( $subscriptions_database );
		wcs_create_subscription(
			[
				'customer_id' => $user_id,
				'status'      => 'on-hold',
				'products'    => [ 999 ],
			]
		);

		$granting_subscription->update_status( 'cancelled' );
		$this->reset_restriction_cache();
		\Newspack_Newsletters_Contacts::reset_calls();
		$this->run_access_check( $user_id );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->get_list_calls_for( $email )[0]['lists_to_remove'] );
	}

	/**
	 * A failed ESP call adds nothing, so the next check tries again.
	 */
	public function test_failed_sign_up_is_retried() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		$email   = get_userdata( $user_id )->user_email;

		\Newspack_Newsletters_Contacts::$next_return = new \WP_Error( 'esp_failure', 'Simulated ESP failure.' );
		$this->run_access_check( $user_id );
		\Newspack_Newsletters_Contacts::$next_return = null;
		\Newspack_Newsletters_Contacts::reset_calls();
		$this->run_access_check( $user_id );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->get_lists_added_for( $email ) );
	}

	/**
	 * The seed marks the lists each existing reader has access to as already
	 * added, so a reader who left one before the fix is not put back. A reader
	 * without access is marked with nothing, and gains the list once.
	 */
	public function test_seed_marks_existing_readers_lists_as_added() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$this->create_gated_list();
		$reader_with_access    = $this->create_reader( true );
		$reader_without_access = $this->create_reader( false );
		$this->reset_seed();

		Premium_Newsletters::register_access_check_event();
		$this->assertNotFalse( wp_next_scheduled( Premium_Newsletters::SEED_HOOK ), 'The seed starts on its own.' );
		Premium_Newsletters::seed_auto_added_lists();
		$this->assertSame( Premium_Newsletters::SEED_DONE, get_option( Premium_Newsletters::SEED_OPTION ) );

		$this->run_access_check( $reader_with_access );
		$this->assertEmpty( $this->get_lists_added_for( get_userdata( $reader_with_access )->user_email ) );

		wcs_create_subscription(
			[
				'customer_id' => $reader_without_access,
				'status'      => 'active',
				'products'    => [ 100 ],
			]
		);
		$this->reset_restriction_cache();
		$this->run_access_check( $reader_without_access );
		$this->assertCount( 1, $this->get_lists_added_for( get_userdata( $reader_without_access )->user_email ) );
	}

	/**
	 * The seed works in batches, and a check that runs before the seed reaches
	 * a reader seeds that reader first. A reader who registers after the seed
	 * started is new, and is signed up.
	 */
	public function test_check_before_the_seed_reaches_a_reader_seeds_them_first() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$this->create_gated_list();
		$unreached_reader = $this->create_reader( true );
		$this->reset_seed();
		$this->set_seed_limits( 1, 0 );

		// One batch of one reader stops at the install's admin, below the reader.
		Premium_Newsletters::seed_auto_added_lists();
		$this->assertNotSame( Premium_Newsletters::SEED_DONE, get_option( Premium_Newsletters::SEED_OPTION ), 'The first batch leaves the reader for a later run.' );
		$this->assertNotFalse( wp_next_scheduled( Premium_Newsletters::SEED_HOOK ), 'The next batch is scheduled.' );

		$new_reader = $this->create_reader( true );
		$this->run_access_check( $unreached_reader );
		$this->run_access_check( $new_reader );

		$this->assertEmpty( $this->get_lists_added_for( get_userdata( $unreached_reader )->user_email ) );
		$this->assertCount( 1, $this->get_lists_added_for( get_userdata( $new_reader )->user_email ) );
	}

	/**
	 * One seed run works through as many batches as its time budget allows.
	 */
	public function test_seed_run_moves_through_batches_until_done() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id = $this->create_gated_list();
		$user_id = $this->create_reader( true );
		$this->reset_seed();
		$this->set_seed_limits( 1, null );

		Premium_Newsletters::seed_auto_added_lists();

		$this->assertSame( Premium_Newsletters::SEED_DONE, get_option( Premium_Newsletters::SEED_OPTION ) );
		$this->assertSame( [ $list_id ], get_user_meta( $user_id, Premium_Newsletters::AUTO_ADDED_LISTS_META_KEY, true ) );
	}

	/**
	 * The verify command asks whether a sign-up is spent: true once the check added
	 * the list, and for a reader the seed has yet to reach, whom the check would
	 * seed before adding anything. A list gated after the seed started is not spent.
	 */
	public function test_auto_signup_is_spent_once_added_or_while_the_seed_is_pending() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id      = $this->create_gated_list();
		$added_reader = $this->create_reader( true );
		$fresh_reader = $this->create_reader( true );
		$this->assertFalse( Premium_Newsletters::is_auto_signup_spent( $list_id, $added_reader ) );

		$this->run_access_check( $added_reader );
		$this->assertTrue( Premium_Newsletters::is_auto_signup_spent( $list_id, $added_reader ) );
		$this->assertFalse( Premium_Newsletters::is_auto_signup_spent( $list_id, $fresh_reader ) );

		$this->reset_seed();
		$this->assertTrue( Premium_Newsletters::is_auto_signup_spent( $list_id, $fresh_reader ) );

		$this->reset_gate_lookups();
		$later_list_id = $this->create_gated_list();
		$this->assertFalse( Premium_Newsletters::is_auto_signup_spent( $later_list_id, $fresh_reader ) );
	}

	/**
	 * The seed marks only the lists gated when it started. A list gated while it
	 * runs is new to every reader, and signs up a reader the seed has not reached.
	 */
	public function test_list_gated_after_the_seed_started_is_signed_up() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$this->create_gated_list();
		$user_id = $this->create_reader( true );
		$this->reset_seed();
		Premium_Newsletters::register_access_check_event();

		$later_list_id = $this->create_gated_list();
		$this->reset_gate_lookups();
		$this->run_access_check( $user_id );

		$this->assertSame( [ 'newspack-' . $later_list_id ], $this->get_lists_added_for( get_userdata( $user_id )->user_email ) );
	}

	/*
	 * Group M: premium lists in the newsletter sign-up modal.
	 */

	/**
	 * Lists as the modal gets them: keyed by public ID, with the publisher's
	 * own pre-selection.
	 *
	 * @param bool[] $checked Publisher's pre-selection, keyed by list post ID.
	 *
	 * @return array[]
	 */
	private function get_modal_lists( array $checked ): array {
		$lists = [];
		foreach ( $checked as $list_id => $is_checked ) {
			$lists[ 'newspack-' . $list_id ] = [
				'id'      => 'newspack-' . $list_id,
				'db_id'   => $list_id,
				'title'   => 'List ' . $list_id,
				'checked' => $is_checked,
			];
		}
		return apply_filters( 'newspack_post_registration_newsletters_lists', $lists, '' );
	}

	/**
	 * The modal ticks the premium lists automatic sign-up would add and puts them
	 * first. A premium list it would not add keeps its place and the publisher's
	 * pre-selection. Both are marked premium.
	 */
	public function test_modal_preselects_lists_auto_signup_would_add() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$free_list_id   = $this->create_premium_list();
		$opt_in_list_id = $this->create_premium_list();
		$opt_in_gate_id = $this->create_newsletter_gate( [ 100 ], [ $opt_in_list_id ] );
		$this->set_gate_list_settings( $opt_in_gate_id, [ 'auto_signup' => 'off' ] );
		$auto_list_id = $this->create_gated_list();
		wp_set_current_user( $this->create_reader( true ) );

		$lists = $this->get_modal_lists(
			[
				$free_list_id   => true,
				$opt_in_list_id => true,
				$auto_list_id   => false,
			]
		);

		$this->assertSame( [ 'newspack-' . $auto_list_id, 'newspack-' . $free_list_id, 'newspack-' . $opt_in_list_id ], array_keys( $lists ) );
		$this->assertSame( [ true, true, true ], array_column( $lists, 'checked' ) );
		$this->assertSame( [ true, false, true ], array_column( $lists, 'premium' ) );
	}

	/**
	 * A list the reader left is offered again, but never pre-selected, even when
	 * the publisher pre-selects it for everyone.
	 */
	public function test_modal_does_not_preselect_a_list_the_reader_left() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id   = $this->create_gated_list();
		$reader_id = $this->create_reader( true );
		$this->run_access_check( $reader_id );
		wp_set_current_user( $reader_id );

		$lists = $this->get_modal_lists( [ $list_id => true ] );

		$this->assertFalse( $lists[ 'newspack-' . $list_id ]['checked'] );
		$this->assertTrue( $lists[ 'newspack-' . $list_id ]['premium'] );
	}

	/**
	 * Submit the modal as the current user with a pre-selected list unticked and
	 * nothing else ticked.
	 *
	 * @param int         $list_id List post ID.
	 * @param string      $email   Address the form is submitted for.
	 * @param string|null $nonce   Nonce to submit. Defaults to the one the form has.
	 */
	private function submit_modal_without( int $list_id, string $email, ?string $nonce = null ): void {
		require_once dirname( __DIR__, 2 ) . '/mocks/filter-input-mock.php';
		update_option( 'newspack_reader_activation_use_custom_lists', true );
		$_POST = [
			\Newspack\Reader_Activation::NEWSLETTERS_SIGNUP_FORM_ACTION => '1',
			'email_address'     => $email,
			'preselected_lists' => [ 'newspack-' . $list_id ],
			'preselected_nonce' => $nonce ?? wp_create_nonce( \Newspack\Reader_Activation::NEWSLETTERS_SIGNUP_FORM_ACTION ),
		];
		\Newspack\Reader_Activation::newsletters_signup();
		$_POST = [];
	}

	/**
	 * A reader who unticks a pre-selected list and continues is not signed up by the
	 * access check. A submission for somebody else's address, or one that did not
	 * come from the form, records nothing.
	 */
	public function test_list_declined_in_the_modal_is_not_added() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id         = $this->create_gated_list();
		$declined_reader = $this->create_reader( true );
		$other_reader    = $this->create_reader( true );
		$declined_email  = get_userdata( $declined_reader )->user_email;
		$other_email     = get_userdata( $other_reader )->user_email;
		wp_set_current_user( $declined_reader );

		$this->submit_modal_without( $list_id, $other_email );
		$this->submit_modal_without( $list_id, $declined_email, 'forged' );
		$this->assertFalse( Premium_Newsletters::is_auto_signup_spent( $list_id, $declined_reader ) );

		$this->submit_modal_without( $list_id, $declined_email );
		$this->run_access_check( $declined_reader );
		$this->run_access_check( $other_reader );

		$this->assertEmpty( $this->get_lists_added_for( $declined_email ) );
		$this->assertSame( [ 'newspack-' . $list_id ], $this->get_lists_added_for( $other_email ) );
	}

	/**
	 * The access check can run while the modal is open. Declining a list it has
	 * just added takes the reader off it.
	 */
	public function test_declining_a_list_the_check_just_added_removes_it() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$list_id   = $this->create_gated_list();
		$reader_id = $this->create_reader( true );
		$email     = get_userdata( $reader_id )->user_email;
		wp_set_current_user( $reader_id );
		$this->run_access_check( $reader_id );
		\Newspack_Newsletters_Subscription::$contact_lists[ $email ] = [ 'newspack-' . $list_id ];
		\Newspack_Newsletters_Contacts::reset_calls();

		$this->submit_modal_without( $list_id, $email );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->get_list_calls_for( $email )[0]['lists_to_remove'] );
	}

	/**
	 * Declining a list before the seed reaches the reader seeds them first, so a
	 * premium list they left earlier stays off too.
	 */
	public function test_declining_a_list_seeds_the_reader_first() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		$left_list_id     = $this->create_gated_list();
		$declined_list_id = $this->create_gated_list();
		$reader_id        = $this->create_reader( true );
		$this->reset_gate_lookups();
		$this->reset_seed();
		wp_set_current_user( $reader_id );

		$this->submit_modal_without( $declined_list_id, get_userdata( $reader_id )->user_email );

		$this->assertEqualSets( [ $left_list_id, $declined_list_id ], get_user_meta( $reader_id, Premium_Newsletters::AUTO_ADDED_LISTS_META_KEY, true ) );
	}

	/**
	 * However few lists the modal shows by default, "See all" hides no ticked premium
	 * list, and no list the publisher's initial size would have shown.
	 */
	public function test_modal_never_hides_a_ticked_premium_list() {
		$auto      = [
			'premium'     => true,
			'checked'     => true,
			'preselected' => true,
		];
		$publisher = [
			'premium' => true,
			'checked' => true,
		];
		$free      = [ 'checked' => true ];
		// A site's own callback can untick a list after it was pre-selected.
		$unticked = [ 'checked' => false ] + $auto;

		$html = $this->render_modal_form( [ $auto, $unticked, $free, [], [] ] );
		$this->assertSame( 2, substr_count( $html, ' inert' ), 'The lists moved to the front do not push the free one out of sight.' );
		$this->assertSame( 1, substr_count( $html, 'name="preselected_lists[]"' ), 'A list shown unticked cannot be declined.' );

		$html = $this->render_modal_form( [ $auto, $free, [], $publisher, [ 'premium' => true ] ] );
		$this->assertSame( 1, substr_count( $html, ' inert' ), 'The list the publisher ticked is in sight.' );
		$this->assertSame( 3, substr_count( $html, '>Subscriber-only</span>' ) );
	}

	/**
	 * Render the modal's form with an initial size of one list.
	 *
	 * The form is private, and the public modal reads its lists from Newspack Newsletters,
	 * which these tests mock without a list configuration.
	 *
	 * @param array[] $lists List settings. IDs and titles are filled in.
	 *
	 * @return string
	 */
	private function render_modal_form( array $lists ): string {
		foreach ( $lists as $index => $list ) {
			$lists[ $index ] = $list + [
				'id'    => 'list-' . $index,
				'title' => 'List ' . $index,
			];
		}
		$render_form = new \ReflectionMethod( \Newspack\Reader_Activation::class, 'render_newsletters_signup_form' );
		$render_form->setAccessible( true );
		ob_start();
		$render_form->invoke( null, 'reader@example.com', $lists, 1 );
		return ob_get_clean();
	}

	// =========================================================================
	// Group N — gates that restrict every list
	// =========================================================================

	/**
	 * Create a gate saved with "Restrict all lists", which stores no list IDs.
	 *
	 * @param int[] $product_ids Product IDs for the subscription access rule. 100 is
	 *                           the one create_reader() gives a subscription to.
	 *
	 * @return int Gate post ID.
	 */
	private function create_all_lists_gate( array $product_ids = [ 100 ] ): int {
		return $this->create_newsletter_gate( $product_ids, [] );
	}

	/**
	 * Create a list that belongs to an email provider, as lists read from one do.
	 *
	 * @param string $status   Post status. A published list is active.
	 * @param string $provider Provider slug.
	 *
	 * @return int List post ID.
	 */
	private function create_provider_list( string $status = 'publish', string $provider = 'mailchimp' ): int {
		$list_id = $this->create_premium_list();
		wp_update_post(
			[
				'ID'          => $list_id,
				'post_status' => $status,
			]
		);
		update_post_meta( $list_id, \Newspack\Newsletters\Subscription_List::PROVIDER_META, $provider );
		return $list_id;
	}

	/**
	 * Run an access check and return the lists it added the reader to and took them off.
	 *
	 * @param int $user_id Reader.
	 *
	 * @return array{added:string[],removed:string[]} Public list IDs.
	 */
	private function check_access_and_get_changes( int $user_id ): array {
		$this->reset_restriction_cache();
		\Newspack_Newsletters_Contacts::reset_calls();
		$this->run_access_check( $user_id );
		$calls = $this->get_list_calls_for( get_userdata( $user_id )->user_email );
		return [
			'added'   => $calls[0]['lists_to_add'] ?? [],
			'removed' => $calls[0]['lists_to_remove'] ?? [],
		];
	}

	/**
	 * A gate that restricts every list refuses a reader without access on any of them,
	 * whether or not the list is active, and on a list created after the gate was saved.
	 */
	public function test_all_lists_gate_restricts_every_list() {
		$list_id          = $this->create_premium_list();
		$inactive_list_id = $this->create_premium_list();
		wp_update_post(
			[
				'ID'          => $inactive_list_id,
				'post_status' => 'draft',
			]
		);
		$this->create_all_lists_gate();
		$later_list_id  = $this->create_premium_list();
		$reader_id      = $this->create_reader( true );
		$refused_reader = $this->create_reader();
		$refused_email  = get_userdata( $refused_reader )->user_email;

		wp_set_current_user( $refused_reader );
		$this->assertSame( [], $this->filter_sign_up( $list_id, $refused_email ) );
		$this->assertSame( [], $this->filter_sign_up( $inactive_list_id, $refused_email ), 'An inactive list needs access before it goes live.' );
		$this->assertSame( [], $this->filter_sign_up( $later_list_id, $refused_email ), 'A later list needs access without saving the gate again.' );

		wp_set_current_user( $reader_id );
		$this->assertSame( [ 'newspack-' . $list_id ], $this->filter_sign_up( $list_id, get_userdata( $reader_id )->user_email ), 'A reader the gate admits can join.' );
	}

	/**
	 * An all-lists gate signs readers up to, and takes them off, only the lists they
	 * could join: active, from the site's current email provider, and not exempt. A
	 * reader stays on any other list they happen to be on. The check runs from cron,
	 * so it finds the lists with nobody signed in.
	 */
	public function test_all_lists_gate_moves_readers_between_joinable_lists_only() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );
		$list_id = $this->create_provider_list();
		$others  = [
			'inactive'       => $this->create_provider_list( 'draft' ),
			'other provider' => $this->create_provider_list( 'publish', 'active_campaign' ),
			'exempt'         => $this->create_provider_list(),
		];
		update_post_meta( $others['exempt'], Content_Restriction_Control::IS_EXEMPT_META_KEY, true );
		$this->create_all_lists_gate();
		$reader_id      = $this->create_reader( true );
		$refused_reader = $this->create_reader();
		\Newspack_Newsletters_Subscription::$contact_lists[ get_userdata( $refused_reader )->user_email ] = array_map(
			fn( $id ) => 'newspack-' . $id,
			[ $list_id, ...array_values( $others ) ]
		);
		wp_set_current_user( 0 );

		$this->assertSame(
			[
				'added'   => [ 'newspack-' . $list_id ],
				'removed' => [],
			],
			$this->check_access_and_get_changes( $reader_id )
		);
		$this->assertSame(
			[
				'added'   => [],
				'removed' => [ 'newspack-' . $list_id ],
			],
			$this->check_access_and_get_changes( $refused_reader )
		);
	}

	/**
	 * A gate that asks nothing of readers restricts nothing, so it signs nobody up
	 * either. Without that, everyone would be added to every list.
	 */
	public function test_all_lists_gate_with_no_access_rule_signs_nobody_up() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );
		$list_id = $this->create_provider_list();
		$gate_id = $this->create_all_lists_gate();
		$this->assertSame(
			[ 'newspack-' . $list_id ],
			$this->check_access_and_get_changes( $this->create_reader( true ) )['added'],
			'The gate signs readers up while it has an access rule.'
		);

		Content_Gate::update_custom_access_settings( $gate_id, [ 'active' => false ] );
		$this->reset_gate_lookups();

		$this->assertSame( [], $this->check_access_and_get_changes( $this->create_reader() )['added'] );
	}

	/**
	 * A reader no gate admits by its own rules, such as an administrator, is judged by
	 * the gates that cover the list. An all-lists gate covers it without naming it.
	 */
	public function test_all_lists_gate_decides_auto_signup_for_a_reader_no_gate_admits() {
		update_option( 'newspack_premium_newsletters_auto_signup', 0 );
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );
		$list_id = $this->create_provider_list();
		$this->set_gate_list_settings( $this->create_all_lists_gate(), [ 'auto_signup' => 'on' ] );
		$admin_id = $this->factory->user->create( [ 'role' => 'administrator' ] );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->check_access_and_get_changes( $admin_id )['added'] );
	}

	/**
	 * The seed waits while an all-lists gate exists and none of its lists can be read,
	 * for example because no email provider is connected. Started then, it would record
	 * none of them, and readers who had left one would be signed up again later. No
	 * check signs a reader up while it waits, not even to a list another gate names.
	 */
	public function test_seed_waits_until_an_all_lists_gates_lists_can_be_read() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		delete_option( 'newspack_newsletters_service_provider' );
		$list_id = $this->create_provider_list();
		$this->create_all_lists_gate();
		$named_list_id = $this->create_gated_list();
		$reader_id     = $this->create_reader( true );
		$this->reset_seed();

		Premium_Newsletters::register_access_check_event();
		Premium_Newsletters::seed_auto_added_lists();
		$this->assertFalse( get_option( Premium_Newsletters::SEED_OPTION ), 'The seed has not fixed its lists.' );
		$this->assertFalse( wp_next_scheduled( Premium_Newsletters::SEED_HOOK ), 'No run is scheduled on every request meanwhile.' );
		$this->assertSame( [], $this->check_access_and_get_changes( $reader_id )['added'] );

		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );
		$this->reset_gate_lookups();
		$this->reset_restriction_cache();
		Premium_Newsletters::register_access_check_event();
		Premium_Newsletters::seed_auto_added_lists();
		$this->assertSame( Premium_Newsletters::SEED_DONE, get_option( Premium_Newsletters::SEED_OPTION ) );
		$this->assertEqualSets( [ $list_id, $named_list_id ], get_user_meta( $reader_id, Premium_Newsletters::AUTO_ADDED_LISTS_META_KEY, true ) );
		$this->assertSame( [], $this->check_access_and_get_changes( $reader_id )['added'], 'A reader from before the seed is not signed up.' );
	}

	/**
	 * The gates list switches a gate off and on by posting the whole gate back. The
	 * rule that restricts every list has to survive that, or the gate comes back on
	 * restricting nothing.
	 */
	public function test_all_lists_rule_survives_switching_the_gate_off_and_on() {
		$gate_id = $this->create_all_lists_gate();
		$stored  = get_post_meta( $gate_id, 'content_rules', true );

		foreach ( [ 'draft', 'publish' ] as $status ) {
			$posted = [ 'status' => $status ] + Content_Gate::get_gate( $gate_id );
			Content_Gate::update_gate_settings( $gate_id, \Newspack\Content_Gate_API::sanitize_gate( $posted ) );
		}

		$this->assertSame( 'publish', get_post_status( $gate_id ) );
		$this->assertSame( $stored, get_post_meta( $gate_id, 'content_rules', true ) );
	}

	/**
	 * When an all-lists gate outranks a gate for one list, it alone decides that list.
	 * This is the ranking every gate follows, so a reader who paid for the lower gate's
	 * product comes off the list. Ranked the other way around, both readers keep it.
	 */
	public function test_gate_ranked_first_decides_a_list_an_all_lists_gate_also_covers() {
		update_option( 'newspack_premium_newsletters_auto_signup', 1 );
		update_option( 'newspack_newsletters_service_provider', 'mailchimp' );
		$list_id        = $this->create_provider_list();
		$all_lists_gate = $this->create_all_lists_gate( [ 100 ] );
		$one_list_gate  = $this->create_newsletter_gate( [ 200 ], [ $list_id ] );
		$reader_id      = $this->create_reader();
		wcs_create_subscription(
			[
				'customer_id' => $reader_id,
				'status'      => 'active',
				'products'    => [ 200 ],
			]
		);
		\Newspack_Newsletters_Subscription::$contact_lists[ get_userdata( $reader_id )->user_email ] = [ 'newspack-' . $list_id ];

		update_post_meta( $all_lists_gate, 'gate_priority', 0 );
		update_post_meta( $one_list_gate, 'gate_priority', 1 );
		$this->assertSame( [ 'newspack-' . $list_id ], $this->check_access_and_get_changes( $reader_id )['removed'] );

		update_post_meta( $all_lists_gate, 'gate_priority', 1 );
		update_post_meta( $one_list_gate, 'gate_priority', 0 );
		$this->assertSame( [], $this->check_access_and_get_changes( $reader_id )['removed'] );
	}

	/**
	 * Only an empty value means every list. A gate with no newsletters rule, or with a
	 * value that names no real list, restricts nothing.
	 *
	 * @dataProvider data_rules_that_name_no_list
	 *
	 * @param array $content_rules Stored content rules.
	 */
	public function test_other_rules_that_name_no_list_restrict_nothing( array $content_rules ) {
		$list_id = $this->create_premium_list();
		$gate_id = $this->create_all_lists_gate();
		Content_Rules::update_gate_content_rules( $gate_id, $content_rules );

		$this->assertSame( [ 'newspack-' . $list_id ], $this->filter_sign_up( $list_id, 'visitor@example.com' ) );
		$this->assertSame( [], array_filter( Premium_Newsletters::get_restricted_lists() ) );
	}

	/**
	 * Stored content rules that name no list, yet don't mean every list.
	 *
	 * @return array[]
	 */
	public function data_rules_that_name_no_list(): array {
		$rule = fn( $value ) => [
			[
				'slug'  => 'newsletters',
				'value' => $value,
			],
		];
		return [
			'no rule'    => [ [] ],
			'a zero ID'  => [ $rule( [ 0 ] ) ],
			'a blank ID' => [ $rule( [ '' ] ) ],
		];
	}
}
