<?php
/**
 * Tests for the Subscribers wizard read endpoints (subscribers, avatars, plans).
 *
 * @package Newspack\Tests
 */

use Newspack\Complimentary_Access;
use Newspack\Donations;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Settings;
use Newspack\Subscribers_Index;
use Newspack\Subscribers_Wizard;
use Newspack\WooCommerce_Products;

/**
 * GET /wizard/newspack-subscribers/subscribers.
 *
 * @group WooCommerce_Subscriptions_Integration
 * @group subscribers-wizard
 */
class Test_Subscribers_Wizard_Subscribers_Endpoint extends WP_UnitTestCase {

	const ROUTE = '/newspack/v1/wizard/newspack-subscribers/subscribers';

	const GROUP_META = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled';

	/**
	 * A token shared by every reader this test creates, so list queries can be
	 * scoped to just them regardless of other users in the fixture database.
	 *
	 * @var string
	 */
	private $scope_token;

	/**
	 * Track created user IDs for cleanup.
	 *
	 * @var int[]
	 */
	private $user_ids = [];

	/**
	 * Group-product IDs by product name, so every group sold on one product shares
	 * it — the shape the product exclusion exists for.
	 *
	 * @var int[]
	 */
	private $group_product_ids = [];

	/**
	 * Callbacks this test attached to the network filters, as [ hook, callback ]
	 * pairs, so tear_down() detaches exactly what the test added.
	 *
	 * @var array[]
	 */
	private $network_callbacks = [];

	/**
	 * Callbacks hooked to wcs_get_users_subscriptions by create_gifted_subscription().
	 *
	 * @var callable[]
	 */
	private $gift_filters = [];

	/**
	 * Include the WC mocks before the class boots.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/mocks/wc-mocks.php';
		require_once dirname( __DIR__, 3 ) . '/mocks/wcs-gifting-mock.php';
		// Stands in for the Newsletters plugin's list registry, which the endpoint
		// resolves subscribed list IDs against for the Newsletters column.
		require_once dirname( __DIR__, 3 ) . '/mocks/newsletters-namespaced-mocks.php';
		if ( ! post_type_exists( \Newspack\Newsletters\Subscription_Lists::CPT ) ) {
			register_post_type( \Newspack\Newsletters\Subscription_Lists::CPT );
		}
		// The wizard rides the Access Control feature flag; enable it so its routes register.
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Reset the mock databases and register REST routes.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database, $orders_database, $wcs_mock_hpos_enabled;
		// The group index reads the mock subscriptions through the mirrored HPOS tables.
		$wcs_mock_hpos_enabled = true;
		$subscriptions_database = [];
		$products_database      = [];
		$orders_database        = [];
		$this->user_ids         = [];
		$this->group_product_ids = [];
		$this->network_callbacks = [];
		$this->gift_filters     = [];
		// The gifting stub's recipient map is static and shared with other test files.
		\WCS_Gifting::$recipients = [];
		$this->scope_token      = 'scope' . wp_generate_password( 8, false );
		Group_Subscription::reset_cache();
		Group_Subscription_Settings::clear_group_subscription_ids_cache();
		do_action( 'rest_api_init' );
	}

	/**
	 * Tear down: reset databases and delete users.
	 */
	public function tear_down() {
		global $subscriptions_database, $products_database, $orders_database, $wcs_mock_hpos_enabled;
		$wcs_mock_hpos_enabled = false;
		$subscriptions_database = [];
		$products_database      = [];
		$orders_database        = [];
		foreach ( $this->gift_filters as $gift_filter ) {
			remove_filter( 'wcs_get_users_subscriptions', $gift_filter, 10 );
		}
		$this->gift_filters       = [];
		\WCS_Gifting::$recipients = [];
		foreach ( $this->user_ids as $user_id ) {
			wp_delete_user( $user_id );
		}
		$this->user_ids = [];
		foreach ( $this->network_callbacks as list( $hook, $callback ) ) {
			remove_filter( $hook, $callback );
		}
		$this->network_callbacks = [];
		Group_Subscription_Settings::clear_group_subscription_ids_cache();
		parent::tear_down();
	}

	/**
	 * Create a reader user (display name carries the scope token) and track it.
	 *
	 * @param string $name       Human name, prefixed with the scope token in display_name.
	 * @param string $role       Optional role.
	 * @param string $registered Optional 'Y-m-d H:i:s' registration date. Fixture users
	 *                           otherwise all register in the same second, which makes
	 *                           member-since ordering unobservable.
	 *
	 * @return int The new user ID.
	 */
	private function create_reader( string $name = 'Reader', string $role = 'subscriber', string $registered = '' ): int {
		$suffix = wp_generate_password( 6, false );
		$args   = [
			'user_login'   => 'reader-' . $suffix,
			'user_pass'    => wp_generate_password(),
			'user_email'   => 'reader-' . $suffix . '@test.com',
			'display_name' => $this->scope_token . ' ' . $name,
			'role'         => $role,
		];
		// Set only when given, key by key rather than with a blanket array_filter():
		// that would equally drop a deliberately-empty `role`, which is the
		// documented way to create a role-less user.
		if ( $registered ) {
			$args['user_registered'] = $registered;
		}
		$user_id = wp_insert_user( $args );
		update_user_meta( $user_id, '_newspack_reader', true );
		$this->user_ids[] = $user_id;
		return $user_id;
	}

	/**
	 * Create an admin and make it the current user.
	 *
	 * @return int The admin user ID.
	 */
	private function login_admin(): int {
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->user_ids[] = $admin_id;
		wp_set_current_user( $admin_id );
		return $admin_id;
	}

	/**
	 * Create a group subscription owned by $owner_id, on a group-enabled product.
	 *
	 * Shaped the way production is: a publisher sells one group product, and each
	 * buyer names their own group, so a group's own name ("Acme Team") is not its
	 * product's name ("Team Plan"). Members see the product's name in the
	 * Subscription column; a fixture whose group kept the product's name would let
	 * a filter that matched on the group's name pass by accident.
	 *
	 * @param int    $owner_id     The owner user ID.
	 * @param int    $limit        Seat limit.
	 * @param string $status       Subscription status.
	 * @param string $product_name The backing group product's name.
	 *
	 * @return WC_Subscription
	 */
	private function create_group_subscription( int $owner_id, int $limit = 5, string $status = 'active', string $product_name = 'Team Plan' ): WC_Subscription {
		// One product per name across the whole fixture, because that is the shape
		// production has: many groups sold on a single product. Creating one per
		// call would give each group its own same-named product and let a per-product
		// bug pass.
		if ( ! isset( $this->group_product_ids[ $product_name ] ) ) {
			$this->group_product_ids[ $product_name ] = $this->create_subscription_product( $product_name, 'subscription', 0, true );
		}
		$product_id = $this->group_product_ids[ $product_name ];
		$sub        = wcs_create_subscription(
			[
				'customer_id'    => $owner_id,
				'status'         => $status,
				'billing_period' => 'month',
				'products'       => [ $product_id ],
				'items'          => self::line_items_for( $product_id ),
			]
		);
		$sub->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$sub->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'limit', (string) $limit );
		$sub->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'Acme Team' );
		return $sub;
	}

	/**
	 * Create a plain (non-group) individual subscription owned by $owner_id.
	 *
	 * @param int    $owner_id   The owner user ID.
	 * @param string $status     Subscription status.
	 * @param int    $product_id Optional product ID to link (so the plan filter can
	 *                           match it via wcs_get_subscriptions_for_product).
	 * @param array  $data       Optional further subscription data.
	 *
	 * @return WC_Subscription
	 */
	private function create_individual_subscription( int $owner_id, string $status = 'active', int $product_id = 0, array $data = [] ): WC_Subscription {
		$data += [
			'customer_id'      => $owner_id,
			'status'           => $status,
			'billing_period'   => 'month',
			'billing_interval' => 1,
		];
		if ( $product_id ) {
			$data['products'] = [ $product_id ];
			$data['items']    = self::line_items_for( $product_id );
		}
		return wcs_create_subscription( $data );
	}

	/**
	 * Create an active subscription bought by one reader as a gift for another.
	 *
	 * Mirrors WCS Gifting in production: the subscription stays owned by the
	 * purchaser, and the recipient sees it in wcs_get_users_subscriptions().
	 *
	 * @param int    $purchaser_id Purchaser user ID.
	 * @param int    $recipient_id Recipient user ID.
	 * @param string $status       Subscription status.
	 * @param int    $product_id   Optional product ID to link.
	 * @param array  $dates        Optional subscription dates, keyed by WCS date type.
	 *
	 * @return WC_Subscription
	 */
	private function create_gifted_subscription( int $purchaser_id, int $recipient_id, string $status = 'active', int $product_id = 0, array $dates = [] ): WC_Subscription {
		$data = [
			'customer_id'    => $purchaser_id,
			'status'         => $status,
			'billing_period' => 'month',
			'dates'          => $dates,
		];
		if ( $product_id ) {
			$data['products'] = [ $product_id ];
			$data['items']    = self::line_items_for( $product_id );
		}
		$subscription = wcs_create_subscription( $data );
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
	 * The line items a subscription on $product_id carries.
	 *
	 * The mock's `products` array only answers has_product(); the plan *name* a
	 * subscription displays is resolved from its line items
	 * (WooCommerce_Subscriptions::get_subscription_product_id), so a fixture
	 * without them shows a blank plan and can't tell one plan from another.
	 *
	 * @param int $product_id The subscribed product ID.
	 *
	 * @return WC_Order_Item_Product[]
	 */
	private static function line_items_for( int $product_id ): array {
		return [ new WC_Order_Item_Product( [ 'product_id' => $product_id ] ) ];
	}

	/**
	 * Create a subscription product as both a published WP post and a mock
	 * WC_Product under the same ID.
	 *
	 * Both halves are needed because the two sides of the plan filter read
	 * different sources: the plans endpoint enumerates products through
	 * wc_get_products(), while the subscribers endpoint resolves a plan name back
	 * to product IDs with a WP_Query on the post title.
	 *
	 * @param string $name          The product name (its post title).
	 * @param string $type          WooCommerce product type.
	 * @param int    $parent_id     Parent product ID, for a variation.
	 * @param bool   $group_enabled Whether the product is sold as a group subscription.
	 * @param string $status        Post status, so an unpublished product can be exercised.
	 *
	 * @return int The product ID.
	 */
	private function create_subscription_product( string $name, string $type = 'subscription', int $parent_id = 0, bool $group_enabled = false, string $status = 'publish' ): int {
		$product_id = self::factory()->post->create(
			[
				'post_type'   => 'subscription_variation' === $type ? 'product_variation' : 'product',
				'post_title'  => $name,
				'post_status' => $status,
				'post_parent' => $parent_id,
			]
		);
		$group_meta_key = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled';
		if ( $group_enabled ) {
			// On the post for the site-wide group-subscription lookup, and on the
			// mock product for get_product_settings() — production writes both.
			update_post_meta( $product_id, $group_meta_key, 'yes' );
		}
		wc_create_mock_product(
			[
				'id'        => $product_id,
				'name'      => $name,
				'type'      => $type,
				'parent_id' => $parent_id,
				'status'    => $status,
				'meta'      => $group_enabled ? [ $group_meta_key => 'yes' ] : [],
			]
		);
		if ( $parent_id ) {
			// The mock product is immutable, so adding a child means re-registering
			// the parent. Carry its status and group setting across or the rewrite
			// silently resets them.
			$parent         = wc_get_product( $parent_id );
			$parent_enabled = $parent->get_meta( $group_meta_key );
			wc_create_mock_product(
				[
					'id'       => $parent_id,
					'name'     => $parent->get_name(),
					'type'     => $parent->get_type(),
					'status'   => $parent->get_status(),
					'meta'     => $parent_enabled ? [ $group_meta_key => $parent_enabled ] : [],
					'children' => array_merge( $parent->get_children(), [ $product_id ] ),
				]
			);
		}
		return $product_id;
	}

	/**
	 * Dispatch the plans endpoint.
	 *
	 * @return WP_REST_Response
	 */
	private function dispatch_plans(): WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/newspack/v1/wizard/newspack-subscribers/plans' ) );
	}

	/**
	 * Stand in for newspack-network's subscription index, which this suite does not
	 * load. The callback is detached in tear_down().
	 *
	 * @param array[] $rows Index rows, as network_index_row() shapes them.
	 *
	 * @return void
	 */
	private function stub_network_index( array $rows ) {
		$callback = fn( $existing ) => array_merge( is_array( $existing ) ? $existing : [], $rows );
		add_filter( 'newspack_subscribers_network_subscription_index', $callback );
		$this->network_callbacks[] = [ 'newspack_subscribers_network_subscription_index', $callback ];
	}

	/**
	 * One row of the network subscription index: a subscription record plus the ID of
	 * the reader it belongs to.
	 *
	 * @param int    $user_id   The reader's user ID.
	 * @param string $status    The raw WooCommerce Subscriptions status.
	 * @param string $plan      The plan name on the site that manages the subscription.
	 * @param string $site_name The name of that site.
	 *
	 * @return array
	 */
	private function network_index_row( int $user_id, string $status, string $plan, string $site_name = 'Node Daily' ): array {
		static $next_id = 9000;
		return [
			'user_id'   => $user_id,
			'id'        => ++$next_id,
			'site_url'  => 'https://node-b.example.test',
			'site_name' => $site_name,
			'status'    => $status,
			'plan'      => $plan,
			'edit_url'  => 'https://node-b.example.test/wp-admin/post.php?action=edit',
		];
	}

	/**
	 * The reader IDs a subscribers request returns, sorted.
	 *
	 * @param array $params Query params for the request.
	 *
	 * @return int[]
	 */
	private function filtered_ids( array $params ): array {
		$ids = array_column( $this->dispatch( $params )->get_data()['items'], 'id' );
		sort( $ids );
		return $ids;
	}

	/**
	 * Create a newsletter subscription list the site knows the title of.
	 *
	 * @param string $title The list's display title.
	 *
	 * @return string The list's public ID, as stored on a subscribed reader.
	 */
	private function create_newsletter_list( string $title ): string {
		$post_id = self::factory()->post->create(
			[
				'post_type'  => \Newspack\Newsletters\Subscription_Lists::CPT,
				'post_title' => $title,
			]
		);
		return ( new \Newspack\Newsletters\Subscription_List( $post_id ) )->get_public_id();
	}

	/**
	 * Create a reader carrying every field this slice hydrates — tags, a newsletter
	 * subscription and an activity record — so a query-count measurement exercises
	 * all three lookups.
	 *
	 * @param string $name    Human name.
	 * @param string $list_id Public ID of the list to subscribe them to.
	 *
	 * @return int The new user ID.
	 */
	private function create_hydrated_reader( string $name, string $list_id ): int {
		$user_id = $this->create_reader( $name );
		update_user_meta( $user_id, \Newspack\Subscribers_Wizard::READER_TAGS_META, [ 'vip' ] );
		\Newspack\Reader_Data::update_item( $user_id, 'last_active', (string) ( strtotime( '2025-11-20 17:30:00' ) * 1000 ) );
		\Newspack\Reader_Data::update_item( $user_id, 'newsletter_subscribed_lists', wp_json_encode( [ $list_id ] ) );
		return $user_id;
	}

	/**
	 * The number of database queries one dispatch of the subscribers endpoint costs.
	 *
	 * Measured from a flushed object cache, because that is the state a real
	 * request starts in: without a persistent object cache every page load pays
	 * for its own lookups, so a per-row lookup that a warm in-process cache would
	 * hide is exactly what needs to show up here.
	 *
	 * @param array $params Query params to dispatch with.
	 *
	 * @return int Queries issued by the dispatch.
	 */
	private function measure_query_cost( array $params ): int {
		global $wpdb;
		// A throwaway run first, so any PHP-level static a first-ever request fills
		// isn't charged to whichever measurement happens to go first.
		wp_cache_flush();
		$this->dispatch( $params );
		wp_cache_flush();
		$queries_before = $wpdb->num_queries;
		$this->dispatch( $params );
		return $wpdb->num_queries - $queries_before;
	}

	/**
	 * Dispatch the subscribers endpoint, scoped to this test's readers via search.
	 *
	 * @param array $params Extra query params (page, per_page, orderby, order, status, plan, search).
	 *
	 * @return WP_REST_Response
	 */
	private function dispatch( array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		if ( ! array_key_exists( 'search', $params ) ) {
			$params['search'] = $this->scope_token;
		}
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * An admin gets the paginated envelope with each reader hydrated with the L0 fields.
	 */
	public function test_returns_hydrated_subscribers_for_admin() {
		$this->login_admin();
		$this->create_reader( 'Alice' );

		$response = $this->dispatch();
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'items', $data );
		$this->assertArrayHasKey( 'total', $data );
		$this->assertArrayHasKey( 'pages', $data );
		$this->assertSame( 1, $data['total'] );

		$item = $data['items'][0];
		foreach ( [ 'id', 'name', 'email', 'editUrl', 'status', 'memberSince', 'lastPayment', 'lastSeen', 'subscriptions', 'groups', 'tags', 'newsletters' ] as $key ) {
			$this->assertArrayHasKey( $key, $item, "Missing key: $key" );
		}
		$this->assertStringContainsString( 'Alice', $item['name'] );
		// The interim click-through target resolves to a native edit URL for an admin.
		$this->assertStringContainsString( 'user_id=' . $item['id'], $item['editUrl'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}$/', $item['memberSince'] );
	}

	/**
	 * The list paginates: total counts the whole scoped set; items are one page.
	 */
	public function test_paginates() {
		$this->login_admin();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->create_reader( 'R' . $i );
		}

		$page1 = $this->dispatch(
			[
				'per_page' => 2,
				'page'     => 1,
			] 
		)->get_data();
		$this->assertSame( 5, $page1['total'] );
		$this->assertSame( 3, $page1['pages'] );
		$this->assertCount( 2, $page1['items'] );

		$page3 = $this->dispatch(
			[
				'per_page' => 2,
				'page'     => 3,
			] 
		)->get_data();
		$this->assertCount( 1, $page3['items'] );
	}

	/**
	 * Sorting by name is honoured server-side.
	 */
	public function test_sorts_by_name() {
		$this->login_admin();
		$this->create_reader( 'Charlie' );
		$this->create_reader( 'Alice' );
		$this->create_reader( 'Bob' );

		$names = array_map(
			fn( $item ) => $item['name'],
			$this->dispatch(
				[
					'orderby' => 'name',
					'order'   => 'asc',
				] 
			)->get_data()['items']
		);
		$sorted = $names;
		sort( $sorted );
		$this->assertSame( $sorted, $names );
	}

	/**
	 * A reader with a blank display name goes by their email, else their username,
	 * and the name sort orders them by that same name.
	 */
	public function test_reader_without_display_name_goes_by_email_then_username() {
		global $wpdb;
		$this->login_admin();
		$named  = $this->create_reader();
		$spaced = $this->create_reader();
		$bare   = $this->create_reader();
		// Written straight to the table: wp_insert_user() fills a blank display name from the login.
		$stored = [
			$named  => [ 'display_name' => 'Mike Named' ],
			// Sorts last by its email; as a raw display name, ' ' would sort first.
			$spaced => [
				'display_name' => ' ',
				'user_email'   => 'zoe@example.test',
			],
			$bare   => [
				'display_name' => '',
				'user_email'   => '',
			],
		];
		foreach ( $stored as $user_id => $fields ) {
			$wpdb->update( $wpdb->users, $fields, [ 'ID' => $user_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
			clean_user_cache( $user_id );
		}

		$items = $this->dispatch(
			[
				'orderby'  => 'name',
				'order'    => 'asc',
				'per_page' => 100,
				// Blank names don't carry the scope token, so drop the default search.
				'search'   => '',
			]
		)->get_data()['items'];
		$mine  = array_values( array_filter( $items, fn( $item ) => isset( $stored[ $item['id'] ] ) ) );

		// The bare reader goes by their `reader-…` login, between the two.
		$this->assertSame( [ $named, $bare, $spaced ], array_column( $mine, 'id' ) );
		$this->assertSame( [ 'Mike Named', get_userdata( $bare )->user_login, 'zoe@example.test' ], array_column( $mine, 'name' ) );
	}

	/**
	 * Sorting by member-since is honoured server-side — and it is the endpoint's
	 * default order, so the list's out-of-the-box ordering rides on it.
	 */
	public function test_sorts_by_member_since_by_default() {
		$this->login_admin();
		$oldest_id = $this->create_reader( 'Oldest', 'subscriber', '2020-01-01 00:00:00' );
		$middle_id = $this->create_reader( 'Middle', 'subscriber', '2022-06-15 00:00:00' );
		$newest_id = $this->create_reader( 'Newest', 'subscriber', '2024-11-30 00:00:00' );

		// No orderby/order params: the registered defaults are memberSince / desc.
		$descending = array_column( $this->dispatch()->get_data()['items'], 'id' );
		$this->assertSame( [ $newest_id, $middle_id, $oldest_id ], $descending );

		$ascending = array_column( $this->dispatch( [ 'order' => 'asc' ] )->get_data()['items'], 'id' );
		$this->assertSame( [ $oldest_id, $middle_id, $newest_id ], $ascending );

		// memberSince is hydrated from the same column.
		$this->assertSame( '2024-11-30', $this->dispatch()->get_data()['items'][0]['memberSince'] );
	}

	/**
	 * Search narrows the result set to matching readers.
	 */
	public function test_search_narrows_results() {
		$this->login_admin();
		$needle_id = $this->create_reader( 'Zephyr' );
		$this->create_reader( 'Someone' );

		$data = $this->dispatch( [ 'search' => 'Zephyr' ] )->get_data();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( $needle_id, $data['items'][0]['id'] );
	}

	/**
	 * Each row's groups carry role, plan and status. The owner reads as owner, a
	 * plain member as member, and a reader holding only the manager meta as manager.
	 * Group subs do not leak into the individual `subscriptions` array.
	 */
	public function test_hydrates_group_roles() {
		$this->login_admin();
		$owner_id  = $this->create_reader( 'Owner' );
		$member_id  = $this->create_reader( 'Member' );
		$manager_id = $this->create_reader( 'Manager' );
		$sub        = $this->create_group_subscription( $owner_id );
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $sub->get_id() );
		add_user_meta( $manager_id, Group_Subscription::GROUP_SUBSCRIPTION_MANAGER_USER_META_KEY, $sub->get_id() );

		$items = $this->dispatch()->get_data()['items'];
		$by_id = [];
		foreach ( $items as $item ) {
			$by_id[ $item['id'] ] = $item;
		}

		$this->assertCount( 1, $by_id[ $owner_id ]['groups'] );
		$this->assertSame( 'owner', $by_id[ $owner_id ]['groups'][0]['role'] );
		$this->assertSame( 'Acme Team', $by_id[ $owner_id ]['groups'][0]['plan'] );
		$this->assertSame( 'active', $by_id[ $owner_id ]['groups'][0]['status'] );
		$this->assertArrayHasKey( 'editUrl', $by_id[ $owner_id ]['groups'][0], 'A group membership carries the subscription click target.' );
		$this->assertEmpty( $by_id[ $owner_id ]['subscriptions'], 'A group sub is not an individual subscription.' );

		$this->assertCount( 1, $by_id[ $member_id ]['groups'] );
		$this->assertSame( 'member', $by_id[ $member_id ]['groups'][0]['role'] );

		$this->assertCount( 1, $by_id[ $manager_id ]['groups'] );
		$this->assertSame( 'manager', $by_id[ $manager_id ]['groups'][0]['role'] );
	}

	/**
	 * A trashed group keeps its members' meta, but the Teams tab and the filters
	 * treat it as no group, so the member's row must not list it either.
	 */
	public function test_a_trashed_group_is_not_on_its_members_rows() {
		$this->login_admin();
		$owner_id  = $this->create_reader( 'TrashOwner' );
		$member_id = $this->create_reader( 'TrashMember' );
		$sub       = $this->create_group_subscription( $owner_id, 5, 'trash' );
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $sub->get_id() );

		$items = array_column( $this->dispatch()->get_data()['items'], null, 'id' );
		$this->assertSame( [], $items[ $member_id ]['groups'] );
	}

	/**
	 * A failed checkout trashes its pending subscription, and
	 * wcs_get_users_subscriptions() still returns it. The row, the profile and the
	 * status filter must all leave it out, or it shows as an extra On hold plan
	 * whose edit link WordPress refuses. A trashed group the reader owns is left
	 * out the same way.
	 */
	public function test_a_trashed_subscription_is_not_on_its_readers_row_or_profile() {
		$this->login_admin();
		$reader_id = $this->create_reader( 'FailedCheckout' );
		$pending   = $this->create_individual_subscription( $reader_id, 'pending' );
		$this->create_individual_subscription( $reader_id, 'trash' );
		$this->create_group_subscription( $reader_id, 5, 'trash' );

		$row = $this->dispatch()->get_data()['items'][0];
		$this->assertSame( [ $pending->get_id() ], array_column( $row['subscriptions'], 'id' ) );
		$this->assertSame( [], $row['groups'] );
		$this->assertSame( 'pending', $row['status'] );

		$profile = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE . '/' . $reader_id ) )->get_data();
		$this->assertSame( [ $pending->get_id() ], array_column( $profile['subscriptions'], 'id' ) );
		$this->assertSame( [], $profile['groups'] );
		$this->assertSame( 'pending', $profile['status'] );

		$this->assertSame( [], $this->filtered_ids( [ 'status' => [ 'on-hold' ] ] ), 'A trashed subscription must not match the On hold filter.' );
	}

	/**
	 * A plain individual subscription is hydrated into `subscriptions` with its
	 * mapped status, and does not appear as a group.
	 */
	public function test_hydrates_individual_subscription() {
		$this->login_admin();
		$reader_id = $this->create_reader( 'Solo' );
		wcs_create_subscription(
			[
				'customer_id'    => $reader_id,
				'status'         => 'on-hold',
				'billing_period' => 'month',
			]
		);

		$data  = $this->dispatch( [ 'search' => $this->scope_token . ' Solo' ] )->get_data();
		$item  = $data['items'][0];
		$this->assertCount( 1, $item['subscriptions'] );
		$this->assertSame( 'on-hold', $item['subscriptions'][0]['status'] );
		$this->assertArrayHasKey( 'plan', $item['subscriptions'][0] );
		// The plan name is its own click target, distinct from the row's person
		// target; always present, empty when no edit URL resolves (as under the mock).
		$this->assertArrayHasKey( 'editUrl', $item['subscriptions'][0] );
		$this->assertIsString( $item['subscriptions'][0]['editUrl'] );
		$this->assertEmpty( $item['groups'] );
	}

	/**
	 * A reader's list row and profile.
	 *
	 * @param int $reader_id The test's only reader.
	 *
	 * @return array[]
	 */
	private function row_and_profile( int $reader_id ): array {
		$profile = rest_get_server()->dispatch( new WP_REST_Request( 'GET', self::ROUTE . '/' . $reader_id ) );
		return [ $this->dispatch()->get_data()['items'][0], $profile->get_data() ];
	}

	/**
	 * Cases for test_support_and_donation().
	 *
	 * @return array[]
	 */
	public static function support_cases(): array {
		$recent = gmdate( 'Y-m-d', strtotime( '-1 month' ) );
		$older  = gmdate( 'Y-m-d', strtotime( '-13 months' ) );
		return [
			'no records'                  => [ '', '', 'never', null ],
			'expired plan'                => [ 'expired', '', 'lapsed', null ],
			'cancelled plan'              => [ 'cancelled', '', 'cancelled', null ],
			'plan elsewhere that expired' => [ 'cancelled', '', 'cancelled', null, 'expired' ],
			'live plan elsewhere'         => [ 'cancelled', '', 'active', null, 'pending-cancel' ],
			'recurring donation'          => [ 'active', '', 'active', [ null, 'recurring', false ] ],
			'recurring donation on hold'  => [ 'on-hold', '', 'active', [ null, 'recurring', true ] ],
			'former donation'             => [ 'expired', '', 'lapsed', [ '2026-06-01', 'former', false ] ],
			'recent gift'                 => [ '', $recent, 'active', [ $recent, 'one-time', false ] ],
			'older gift'                  => [ '', $older, 'lapsed', [ $older, 'one-time', false ] ],
		];
	}

	/**
	 * A reader's row and profile carry one Support value and at most one donation, linked to its own record.
	 *
	 * @dataProvider support_cases
	 *
	 * @param string     $status    Subscription status, or '' for no subscription.
	 * @param string     $gift      Gift date, or '' for no gift.
	 * @param string     $support   Expected Support value.
	 * @param array|null $donation  Expected donation: date, kind and whether it's on hold.
	 * @param string     $elsewhere Raw status of a subscription on another site, ending later. Switched counts for nothing.
	 */
	public function test_support_and_donation( string $status, string $gift, string $support, ?array $donation, string $elsewhere = 'switched' ) {
		$this->login_admin();
		$reader_id  = $this->create_reader();
		$product_id = $this->create_subscription_product( 'Donation' );
		update_post_meta( $product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );
		$id      = 1000;
		$dates   = [ 'end' => '2026-06-01 09:00:00' ];
		$billing = [ 'end_date' => '2026-07-01 09:00:00' ];
		$record  = $status ? $this->create_individual_subscription( $reader_id, $status, $donation ? $product_id : 0, compact( 'id', 'dates' ) ) : null;
		if ( $gift ) {
			$record = wc_create_order(
				[
					'customer_id'  => $reader_id,
					'status'       => 'completed',
					'date_created' => $gift . ' 09:00:00',
					'items'        => self::line_items_for( $product_id ),
				]
			);
		}
		$network  = compact( 'id', 'billing' ) + $this->network_index_row( $reader_id, $elsewhere, 'Fan Membership' );
		$callback = fn() => [ $network ];
		add_filter( 'newspack_subscribers_network_subscriptions', $callback );
		$this->network_callbacks[] = [ 'newspack_subscribers_network_subscriptions', $callback ];

		if ( $donation ) {
			[ $date, $kind, $on_hold ] = $donation;
			$donation = array_combine( [ 'date', 'id', 'kind', 'onHold', 'editUrl' ], [ $date, $record->get_id(), $kind, $on_hold, $record->get_edit_order_url() ] );
		}
		foreach ( $this->row_and_profile( $reader_id ) as $item ) {
			$this->assertSame( [ $support, $donation ], [ $item['support'], $item['donation'] ] );
		}
	}

	/**
	 * A plan or group that ended says why and when, on the row and the profile.
	 *
	 * @testWith ["expired", "2026-06-01 09:00:00", "2026-05-01 09:00:00", "lapsed", "2026-06-01"]
	 *           ["cancelled", 0, "2026-05-01 09:00:00", "cancelled", "2026-05-01"]
	 *           ["cancelled", 0, 0, "cancelled", null]
	 *           ["pending-cancel", "2027-06-01 09:00:00", 0, null, null]
	 *
	 * @param string      $status    Raw status.
	 * @param string|int  $end       End date, or 0.
	 * @param string|int  $cancelled Cancelled date, or 0.
	 * @param string|null $reason    Expected reason, or null for a live subscription.
	 * @param string|null $date      Expected date.
	 */
	public function test_ended( string $status, $end, $cancelled, ?string $reason, ?string $date ) {
		$this->login_admin();
		$reader_id = $this->create_reader();
		$dates     = compact( 'end', 'cancelled' );
		$this->create_individual_subscription( $reader_id, $status, 0, compact( 'dates' ) );
		$this->create_individual_subscription( $reader_id, $status, 0, compact( 'dates' ) + [ 'meta' => [ self::GROUP_META => 'yes' ] ] );
		foreach ( $this->row_and_profile( $reader_id ) as $item ) {
			foreach ( [ $item['subscriptions'][0], $item['groups'][0] ] as $entry ) {
				$this->assertSame( $reason ? compact( 'reason', 'date' ) : null, $entry['ended'] );
				$this->assertSame( $reason ? 'cancelled' : 'active', $entry['status'] );
			}
		}
	}

	/**
	 * A row leaves out a plan or group that ended unpaid, and the profile keeps it.
	 *
	 * @testWith ["cancelled", "failed", false]
	 *           ["expired", "pending", false]
	 *           ["on-hold", "failed", true]
	 *           ["cancelled", "completed", true]
	 *
	 * @param string $status Subscription status.
	 * @param string $parent Parent order status.
	 * @param bool   $listed Whether the row lists it.
	 */
	public function test_row_leaves_out_what_ended_unpaid( string $status, string $parent, bool $listed ) {
		$this->login_admin();
		$reader_id = $this->create_reader();
		$order     = wc_create_order( [ 'status' => $parent ] );
		$data      = [
			'parent_id'    => $order->get_id(),
			'parent_order' => $order,
		];
		$this->create_individual_subscription( $reader_id, $status, 0, [ 'id' => 1000 ] + $data );
		$this->create_individual_subscription( $reader_id, $status, 0, [ 'id' => 1001 ] + $data + [ 'meta' => [ self::GROUP_META => 'yes' ] ] );

		[ $row, $profile ] = $this->row_and_profile( $reader_id );
		$this->assertSame( [ $listed, $listed, $listed ], [ (bool) $row['subscriptions'], (bool) $row['groups'], 'never' !== $row['support'] ] );
		$this->assertSame( [ 1, 1 ], [ count( $profile['subscriptions'] ), count( $profile['groups'] ) ] );
	}

	/**
	 * A site has plans when it has one that isn't a donation, even in the trash, or a group or a network site.
	 *
	 * @testWith ["", "wc", false]
	 *           ["donation", "wc", false]
	 *           ["donation", "nrh", true]
	 *           ["plan", "wc", true]
	 *           ["group", "wc", true]
	 *           ["network", "wc", true]
	 *
	 * @param string $fixture   What the site has.
	 * @param string $platform  Donation platform.
	 * @param bool   $has_plans Expected hasPlans.
	 */
	public function test_site_switches( string $fixture, string $platform, bool $has_plans ) {
		update_option( Donations::NEWSPACK_READER_REVENUE_PLATFORM, $platform );
		$reader_id = $this->create_reader();
		$this->create_subscription_product( 'Tote bag', 'simple' );
		match ( $fixture ) {
			'donation' => update_post_meta( $this->create_subscription_product( 'Donation', 'variable-subscription' ), WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) ),
			'plan'     => $this->create_subscription_product( 'Plan', 'subscription', 0, false, 'trash' ),
			'group'    => $this->create_individual_subscription( $reader_id, 'cancelled', 0, [ 'meta' => [ self::GROUP_META => 'yes' ] ] ),
			'network'  => $this->stub_network_index( [ $this->network_index_row( $reader_id, 'expired', 'Fan Membership' ) ] ),
			default    => null,
		};

		// The page check reads the real request, which a test can't set.
		$wizard = $this->createPartialMock( \Newspack\Subscribers_Wizard::class, [ 'is_wizard_page' ] );
		$wizard->method( 'is_wizard_page' )->willReturn( true );
		$wizard->enqueue_scripts_and_styles();
		$config = implode( ' ', wp_scripts()->get_data( 'newspack-subscribers', 'before' ) );
		wp_deregister_script( 'newspack-subscribers' );
		$this->assertStringContainsString( '"tracksDonations":' . wp_json_encode( 'wc' === $platform ), $config );
		$this->assertStringContainsString( '"hasPlans":' . wp_json_encode( $has_plans ), $config );
	}

	/**
	 * A trashed donation product still counts, as the row reads the flag whatever the product's status.
	 */
	public function test_donation_product_ids_include_a_trashed_product() {
		$product_id = $this->create_subscription_product( 'Retired Donation', 'subscription', 0, false, 'trash' );
		update_post_meta( $product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );

		$this->assertContains( $product_id, Subscribers_Index::donation_product_ids() );
	}

	/**
	 * A subscription managed on another network site reaches the list row too: it
	 * sets the row's status and shows under the plan name with its site in
	 * brackets, so a reader with nothing local still shows as a subscriber.
	 */
	public function test_list_row_includes_a_subscription_managed_on_another_network_site() {
		$this->login_admin();
		$reader_id = $this->create_reader( 'Across' );
		// Stands in for newspack-network, which this suite does not load.
		$records  = [
			[
				'id'        => 500,
				'site_url'  => 'https://node-b.example.test',
				'site_name' => 'Node Daily',
				'status'    => 'active',
				'plan'      => 'Fan Membership',
				'edit_url'  => 'https://node-b.example.test/wp-admin/post.php?post=500&action=edit',
			],
		];
		$for_user = fn( $existing, $user_id ) => (int) $user_id === $reader_id ? $records : $existing;
		add_filter( 'newspack_subscribers_network_subscriptions', $for_user, 10, 2 );
		$this->network_callbacks[] = [ 'newspack_subscribers_network_subscriptions', $for_user ];

		$items = $this->dispatch()->get_data()['items'];

		$this->assertCount( 1, $items );
		$this->assertSame( $reader_id, $items[0]['id'] );
		$this->assertSame( 'active', $items[0]['status'] );
		$this->assertCount( 1, $items[0]['subscriptions'] );
		$this->assertSame( 'Fan Membership (Node Daily)', $items[0]['subscriptions'][0]['plan'] );
		$this->assertSame( 'Fan Membership', $items[0]['subscriptions'][0]['planName'], 'The bare plan name travels too, so the row can name the site outside the plan link.' );
		$this->assertSame( 'Node Daily', $items[0]['subscriptions'][0]['managedOn']['name'] );
	}

	/**
	 * A failed checkout on another network site trashes that site's subscription, and
	 * the hub records the trash status. The row and the On hold filter leave it out,
	 * as they do a trashed subscription on this site.
	 */
	public function test_a_subscription_trashed_on_another_network_site_is_left_out() {
		$this->login_admin();
		$reader_id = $this->create_reader( 'TrashedElsewhere' );
		$trashed   = $this->network_index_row( $reader_id, 'trash', 'Fan Membership' );
		$for_user  = fn( $existing, $user_id ) => (int) $user_id === $reader_id ? [ $trashed ] : $existing;
		add_filter( 'newspack_subscribers_network_subscriptions', $for_user, 10, 2 );
		$this->network_callbacks[] = [ 'newspack_subscribers_network_subscriptions', $for_user ];
		$this->stub_network_index( [ $trashed ] );

		$row = $this->dispatch()->get_data()['items'][0];
		$this->assertSame( [], $row['subscriptions'] );
		$this->assertSame( '', $row['status'] );
		$this->assertSame( [], $this->filtered_ids( [ 'status' => [ 'on-hold' ] ] ) );
	}

	/**
	 * The Active filter counts a subscription managed on another network site: a
	 * reader whose only subscription lives elsewhere shows an Active badge in the
	 * list, so filtering on Active has to return them, and `total` has to count them.
	 * The raw status is mapped like any other (pending-cancel is still entitled).
	 */
	public function test_status_filter_counts_a_subscription_managed_on_another_network_site() {
		$this->login_admin();
		$remote_only    = $this->create_reader( 'RemoteOnly' );
		$pending_cancel = $this->create_reader( 'RemotePendingCancel' );
		$remote_wait    = $this->create_reader( 'RemotePending' );
		$local_only     = $this->create_reader( 'LocalOnly' );
		$this->create_reader( 'NoSubscription' );
		$this->create_individual_subscription( $local_only, 'active' );
		$this->stub_network_index(
			[
				$this->network_index_row( $remote_only, 'active', 'Fan Membership' ),
				$this->network_index_row( $pending_cancel, 'pending-cancel', 'Fan Membership' ),
				$this->network_index_row( $remote_wait, 'pending', 'Fan Membership' ),
			]
		);

		$data     = $this->dispatch( [ 'status' => [ 'active' ] ] )->get_data();
		$ids      = array_column( $data['items'], 'id' );
		$expected = [ $remote_only, $pending_cancel, $local_only ];
		sort( $ids );
		sort( $expected );
		$this->assertSame( $expected, $ids, 'Readers whose only live subscription is on another site are in the Active filter.' );
		$this->assertSame( 3, $data['total'], 'The total counts the readers holding a subscription elsewhere.' );

		$this->assertSame( [ $remote_wait ], $this->filtered_ids( [ 'status' => [ 'pending' ] ] ), 'A pending subscription elsewhere matches the Pending filter, and only that one.' );
	}

	/**
	 * The Cancelled filter keeps the badge's reduction across sites: a cancelled plan
	 * qualifies a reader only when nothing live remains, wherever the live plan sits.
	 */
	public function test_cancelled_filter_reduces_across_local_and_network_subscriptions() {
		$this->login_admin();
		$remote_cancelled_local_live = $this->create_reader( 'RemoteCancelledLocalLive' );
		$remote_cancelled_only       = $this->create_reader( 'RemoteCancelledOnly' );
		$local_cancelled_remote_live = $this->create_reader( 'LocalCancelledRemoteLive' );
		$remote_expired_only         = $this->create_reader( 'RemoteExpiredOnly' );
		$this->create_individual_subscription( $remote_cancelled_local_live, 'active' );
		$this->create_individual_subscription( $local_cancelled_remote_live, 'cancelled' );
		$this->stub_network_index(
			[
				$this->network_index_row( $remote_cancelled_local_live, 'cancelled', 'Fan Membership' ),
				$this->network_index_row( $remote_cancelled_only, 'cancelled', 'Fan Membership' ),
				$this->network_index_row( $local_cancelled_remote_live, 'active', 'Fan Membership' ),
				$this->network_index_row( $remote_expired_only, 'expired', 'Fan Membership' ),
			]
		);

		$expected = [ $remote_cancelled_only, $remote_expired_only ];
		sort( $expected );
		$this->assertSame( $expected, $this->filtered_ids( [ 'status' => [ 'cancelled' ] ] ), 'Only readers with nothing live left, on any site, are cancelled; an expired subscription elsewhere counts as cancelled.' );

		$expected = [ $remote_cancelled_local_live, $local_cancelled_remote_live ];
		sort( $expected );
		$this->assertSame( $expected, $this->filtered_ids( [ 'status' => [ 'active' ] ] ), 'A live subscription on either side keeps the reader in Active.' );
	}

	/**
	 * A plan on another site goes by "Plan (Site)", so it never collides with a local
	 * product of the same name: each filter returns only its own holders.
	 */
	public function test_plan_filter_tells_a_network_plan_from_a_local_plan_of_the_same_name() {
		$this->login_admin();
		$product_id    = $this->create_subscription_product( 'Fan Membership' );
		$local_holder  = $this->create_reader( 'LocalHolder' );
		$remote_holder = $this->create_reader( 'RemoteHolder' );
		$this->create_individual_subscription( $local_holder, 'active', $product_id );
		$this->stub_network_index( [ $this->network_index_row( $remote_holder, 'active', 'Fan Membership' ) ] );

		$this->assertSame( [ $remote_holder ], $this->filtered_ids( [ 'plan' => [ 'Fan Membership (Node Daily)' ] ] ), 'The network label returns only the reader holding it elsewhere.' );
		$this->assertSame( [ $local_holder ], $this->filtered_ids( [ 'plan' => [ 'Fan Membership' ] ] ), 'The bare name returns only the reader holding the local product.' );
	}

	/**
	 * A cancelled network plan qualifies its holder only when nothing live remains,
	 * the rule customer_ids_for_plans() applies to local plans. A live subscription
	 * counts wherever it sits: on the same site, another one, or this one.
	 */
	public function test_a_cancelled_network_plan_matches_only_a_fully_churned_reader() {
		$this->login_admin();
		$churned         = $this->create_reader( 'Churned' );
		$moved_elsewhere = $this->create_reader( 'MovedElsewhere' );
		$moved_here      = $this->create_reader( 'MovedHere' );
		$this->create_individual_subscription( $moved_here, 'active' );
		$this->stub_network_index(
			[
				$this->network_index_row( $churned, 'cancelled', 'Fan Membership' ),
				$this->network_index_row( $moved_elsewhere, 'cancelled', 'Fan Membership' ),
				$this->network_index_row( $moved_elsewhere, 'active', 'Fan Membership Plus', 'Hub Gazette' ),
				$this->network_index_row( $moved_here, 'cancelled', 'Fan Membership' ),
			]
		);

		$this->assertSame( [ $churned ], $this->filtered_ids( [ 'plan' => [ 'Fan Membership (Node Daily)' ] ] ) );
		$this->assertSame( [ $moved_elsewhere ], $this->filtered_ids( [ 'plan' => [ 'Fan Membership Plus (Hub Gazette)' ] ] ) );
	}

	/**
	 * The plans endpoint offers each network plan once however many readers hold it,
	 * and every option filters back to its holders: the round trip /plans exists to
	 * guarantee holds for plans on other sites too.
	 */
	public function test_plans_endpoint_lists_a_network_plan_once_and_it_filters_to_its_holders() {
		$this->login_admin();
		$this->create_subscription_product( 'Digital Monthly' );
		$first  = $this->create_reader( 'NetworkHolderOne' );
		$second = $this->create_reader( 'NetworkHolderTwo' );
		$third  = $this->create_reader( 'NetworkHolderThree' );
		$this->stub_network_index(
			[
				$this->network_index_row( $first, 'active', 'Fan Membership' ),
				$this->network_index_row( $second, 'cancelled', 'Fan Membership' ),
				$this->network_index_row( $third, 'active', 'Fan Membership', 'Hub Gazette' ),
			]
		);

		$plans = $this->dispatch_plans()->get_data();

		$this->assertSame(
			[ 'Digital Monthly', 'Fan Membership (Hub Gazette)', 'Fan Membership (Node Daily)' ],
			$plans['items'],
			'Local plans and network plans, each once, in the one natural order.'
		);
		$this->assertSame( 3, $plans['total'] );

		$expected = [ $first, $second ];
		sort( $expected );
		$this->assertSame( $expected, $this->filtered_ids( [ 'plan' => [ 'Fan Membership (Node Daily)' ] ] ), 'Both holders of the Node Daily plan, whatever their status, are in its filter.' );
		$this->assertSame( [ $third ], $this->filtered_ids( [ 'plan' => [ 'Fan Membership (Hub Gazette)' ] ] ) );
	}

	/**
	 * A network plan whose site name holds a "<" still filters back to its holders.
	 *
	 * The filter sanitizes the submitted plan names, which rewrites a "<", so the option
	 * /plans offers has to be compared in the same sanitized form.
	 */
	public function test_a_network_plan_with_markup_in_its_site_name_filters_to_its_holders() {
		$this->login_admin();
		$holder = $this->create_reader( 'MarkupSiteHolder' );
		$this->stub_network_index( [ $this->network_index_row( $holder, 'active', 'Fan Membership', 'I <3 News' ) ] );

		$plans = $this->dispatch_plans()->get_data()['items'];

		$this->assertSame( [ 'Fan Membership (I <3 News)' ], $plans, '/plans offers the label as the row shows it.' );
		$this->assertSame( [ $holder ], $this->filtered_ids( [ 'plan' => [ $plans[0] ] ] ), 'The option returned by /plans filters to its holder.' );

		$sites = $this->dispatch_plans()->get_data()['sites'];
		$this->assertSame( [ 'I <3 News' ], $sites );
		$this->assertSame( [ $holder ], $this->filtered_ids( [ 'managed_on' => $sites ] ), 'The Managed on option returned by /plans filters to its holder.' );
	}

	/**
	 * The Managed on filter returns readers by where their subscriptions are managed:
	 * this site, or other network sites by name. /plans lists each network site once
	 * as an option, and any mix of options returns every reader matching one of them.
	 */
	public function test_managed_on_filter_matches_readers_by_where_their_subscriptions_are_managed() {
		$this->login_admin();
		$local_only = $this->create_reader( 'ManagedLocalOnly' );
		$node_only  = $this->create_reader( 'ManagedNodeOnly' );
		$hub_only   = $this->create_reader( 'ManagedHubOnly' );
		$both       = $this->create_reader( 'ManagedBoth' );
		$this->create_reader( 'ManagedNowhere' );
		$this->create_individual_subscription( $local_only, 'active' );
		$this->create_individual_subscription( $both, 'active' );
		$this->stub_network_index(
			[
				$this->network_index_row( $node_only, 'active', 'Fan Membership' ),
				$this->network_index_row( $hub_only, 'on-hold', 'Fan Membership', 'Hub Gazette' ),
				$this->network_index_row( $both, 'active', 'Fan Membership', 'Hub Gazette' ),
			]
		);

		$this->assertSame( [ 'Hub Gazette', 'Node Daily' ], $this->dispatch_plans()->get_data()['sites'], 'Each network site is offered once, in natural order.' );

		$expected = [ $local_only, $both ];
		sort( $expected );
		$this->assertSame( $expected, $this->filtered_ids( [ 'managed_on' => [ 'this-site' ] ] ), 'This site returns readers holding a local subscription, whatever they hold elsewhere.' );

		$this->assertSame( [ $node_only ], $this->filtered_ids( [ 'managed_on' => [ 'Node Daily' ] ] ) );

		$expected = [ $node_only, $hub_only, $both ];
		sort( $expected );
		$this->assertSame( $expected, $this->filtered_ids( [ 'managed_on' => [ 'Node Daily', 'Hub Gazette' ] ] ), 'Several sites return readers managed on any of them.' );
	}

	/**
	 * A cancelled subscription counts towards Managed on only when nothing live
	 * remains, as in the Subscription column, which hides it otherwise.
	 */
	public function test_managed_on_filter_skips_a_cancelled_subscription_while_a_live_one_remains() {
		$this->login_admin();
		$moved_here  = $this->create_reader( 'MovedHere' );
		$moved_there = $this->create_reader( 'MovedThere' );
		$churned     = $this->create_reader( 'ChurnedThere' );
		$this->create_individual_subscription( $moved_here, 'active' );
		$this->create_individual_subscription( $moved_there, 'cancelled' );
		$this->stub_network_index(
			[
				$this->network_index_row( $moved_here, 'cancelled', 'Fan Membership' ),
				$this->network_index_row( $moved_there, 'active', 'Fan Membership' ),
				$this->network_index_row( $churned, 'cancelled', 'Fan Membership' ),
			]
		);

		$expected = [ $moved_there, $churned ];
		sort( $expected );
		$this->assertSame( $expected, $this->filtered_ids( [ 'managed_on' => [ 'Node Daily' ] ] ), 'A reader who moved here no longer counts as managed on Node Daily.' );
		$this->assertSame( [ $moved_here ], $this->filtered_ids( [ 'managed_on' => [ 'this-site' ] ] ), 'A reader who moved away no longer counts as managed here.' );
	}

	/**
	 * The index is read by the same rules as the list row's network subscriptions, so
	 * a plan label can never read one way in the Subscription column and another in
	 * the filter: a padded site name is trimmed and a subscription with a blank plan falls
	 * back to its ID, in both. Whatever the row would drop, the index drops too.
	 *
	 * /plans leaves that ID label out of its options: it names one subscription, not a plan.
	 */
	public function test_network_index_follows_the_same_record_rules_as_the_list_row() {
		$this->login_admin();
		$reader_id = $this->create_reader( 'Labelled' );
		$ghost_id  = $this->create_reader( 'Ghost' );

		$record = [
			'id'        => 42,
			'site_url'  => 'https://node-b.example.test',
			'site_name' => '  Node Daily  ',
			'status'    => 'active',
			'plan'      => '  ',
			'edit_url'  => 'https://node-b.example.test/wp-admin/post.php?action=edit',
		];
		// The same record answers both filters, the way newspack-network does.
		$for_user = fn( $existing, $user_id ) => (int) $user_id === $reader_id ? [ $record ] : $existing;
		add_filter( 'newspack_subscribers_network_subscriptions', $for_user, 10, 2 );
		$this->network_callbacks[] = [ 'newspack_subscribers_network_subscriptions', $for_user ];

		$valid     = array_merge( $record, [ 'user_id' => $reader_id ] );
		$ghost     = [
			'user_id'   => $ghost_id,
			'id'        => 77,
			'site_url'  => 'https://node-b.example.test',
			'site_name' => 'Node Daily',
			'status'    => 'active',
			'plan'      => 'Ghost',
			'edit_url'  => '',
		];
		$malformed = [
			'not an array',
			array_merge( $ghost, [ 'id' => 0 ] ),
			array_merge( $ghost, [ 'id' => 'abc' ] ),
			array_merge( $ghost, [ 'site_name' => '   ' ] ),
			array_merge( $ghost, [ 'site_name' => [ 'Node Daily' ] ] ),
			array_merge( $ghost, [ 'status' => '' ] ),
			array_merge( $ghost, [ 'status' => [ 'active' ] ] ),
			array_merge( $ghost, [ 'user_id' => 0 ] ),
			array_merge( $ghost, [ 'user_id' => 'abc' ] ),
			array_diff_key( $ghost, [ 'user_id' => true ] ),
		];
		$this->stub_network_index( array_merge( [ $valid ], $malformed ) );

		$row_plan = $this->dispatch( [ 'search' => $this->scope_token . ' Labelled' ] )->get_data()['items'][0]['subscriptions'][0]['plan'];
		$this->assertSame( 'Subscription #42 (Node Daily)', $row_plan );

		$plans = $this->dispatch_plans()->get_data();
		$this->assertSame( [], $plans['items'], 'A subscription known only by its ID is not offered as a plan, and nothing from a malformed row leaks in.' );
		$this->assertSame( [ 'Node Daily' ], $plans['sites'], 'Its site is still a Managed on option.' );
		$this->assertSame( [ $reader_id ], $this->filtered_ids( [ 'plan' => [ $row_plan ] ] ), 'The label on the row filters back to the reader.' );
		$this->assertSame( [ $reader_id ], $this->filtered_ids( [ 'status' => [ 'active' ] ] ), 'A malformed row puts nobody in a status filter.' );
	}

	/**
	 * An index that is not a list is ignored rather than fatal.
	 */
	public function test_a_network_index_that_is_not_a_list_is_ignored() {
		$this->login_admin();
		$this->create_subscription_product( 'Digital Monthly' );
		$callback = fn() => 'not a list';
		add_filter( 'newspack_subscribers_network_subscription_index', $callback );
		$this->network_callbacks[] = [ 'newspack_subscribers_network_subscription_index', $callback ];

		$this->assertSame( [ 'Digital Monthly' ], $this->dispatch_plans()->get_data()['items'] );
		$this->assertSame( [], $this->filtered_ids( [ 'status' => [ 'active' ] ] ) );
	}

	/**
	 * The index is bounded by the filter cap and read once per request, however many
	 * filters ask for it, and again on the next one: a new request must not reuse a
	 * stale memo.
	 */
	public function test_network_index_is_read_once_per_request_with_the_filter_cap() {
		$this->login_admin();
		$reader_id = $this->create_reader( 'Counted' );
		$calls     = [];
		$callback  = function ( $existing, $max_users ) use ( &$calls, $reader_id ) {
			$calls[] = $max_users;
			return array_merge( $existing, [ $this->network_index_row( $reader_id, 'active', 'Fan Membership' ) ] );
		};
		add_filter( 'newspack_subscribers_network_subscription_index', $callback, 10, 2 );
		$this->network_callbacks[] = [ 'newspack_subscribers_network_subscription_index', $callback ];

		$this->dispatch(
			[
				'status' => [ 'active', 'cancelled' ],
				'plan'   => [ 'Fan Membership (Node Daily)' ],
			]
		);
		$this->assertSame( [ \Newspack\Subscribers_Wizard::FILTER_INCLUDE_CAP ], $calls, 'One read, bounded by the filter cap, for a request with status and plan filters.' );

		$this->dispatch( [ 'status' => [ 'active' ] ] );
		$this->assertCount( 2, $calls, 'The next request reads the index afresh.' );
		$this->dispatch_plans();
		$this->assertCount( 3, $calls, 'So does the plans endpoint.' );
	}

	/**
	 * An index with no rows changes nothing, down to the byte: a site on the network
	 * with nobody subscribed elsewhere answers the plans and the filters exactly as a
	 * site that is not on it.
	 */
	public function test_an_empty_network_index_changes_no_response() {
		$this->login_admin();
		$product_id = $this->create_subscription_product( 'Digital Monthly' );
		$active     = $this->create_reader( 'Active' );
		$cancelled  = $this->create_reader( 'Cancelled' );
		$this->create_individual_subscription( $active, 'active', $product_id );
		$this->create_individual_subscription( $cancelled, 'cancelled', $product_id );
		$this->create_group_subscription( $this->create_reader( 'GroupOwner' ) );

		$requests = [
			[ 'status' => [ 'active' ] ],
			[ 'status' => [ 'cancelled' ] ],
			[ 'plan' => [ 'Digital Monthly' ] ],
			[
				'status' => [ 'active', 'cancelled' ],
				'plan'   => [ 'Team Plan' ],
			],
		];

		$without_plans    = $this->dispatch_plans()->get_data();
		$without_requests = array_map( fn( $params ) => $this->dispatch( $params )->get_data(), $requests );
		$this->assertNotEmpty( $without_plans['items'], 'The fixture really offers plans.' );
		$this->assertSame( 2, $without_requests[0]['total'], 'The fixture really filters: the individual and the group owner are active, the cancelled reader is not.' );

		$this->stub_network_index( [] );

		$this->assertSame( $without_plans, $this->dispatch_plans()->get_data() );
		foreach ( $requests as $i => $params ) {
			$this->assertSame( $without_requests[ $i ], $this->dispatch( $params )->get_data() );
		}
	}

	/**
	 * A status filter inverts to just the readers holding an individual
	 * subscription in a matching status; others are excluded via the include set.
	 */
	public function test_status_filter_inverts_to_matching_readers() {
		$this->login_admin();
		$active_id    = $this->create_reader( 'Active' );
		$cancelled_id = $this->create_reader( 'Cancelled' );
		$this->create_individual_subscription( $active_id, 'active' );
		$this->create_individual_subscription( $cancelled_id, 'cancelled' );

		$data = $this->dispatch( [ 'status' => [ 'cancelled' ] ] )->get_data();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( $cancelled_id, $data['items'][0]['id'] );
	}

	/**
	 * A status filter also matches readers who only inherit that status through a
	 * group they belong to (owner and members alike).
	 */
	public function test_status_filter_matches_group_members_via_inheritance() {
		$this->login_admin();
		$owner_id  = $this->create_reader( 'GroupOwner' );
		$member_id = $this->create_reader( 'GroupMember' );
		$outsider  = $this->create_reader( 'Outsider' );
		$sub       = $this->create_group_subscription( $owner_id, 5, 'on-hold' );
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $sub->get_id() );
		$this->create_individual_subscription( $outsider, 'active' );

		$ids = array_column( $this->dispatch( [ 'status' => [ 'on-hold' ] ] )->get_data()['items'], 'id' );
		sort( $ids );
		$expected = [ $owner_id, $member_id ];
		sort( $expected );
		$this->assertSame( $expected, $ids, 'Owner and member inherit the on-hold group status; the active outsider is excluded.' );
	}

	/**
	 * A plan filter inverts to the members of every group sold on that plan.
	 */
	public function test_plan_filter_inverts_to_group_members() {
		$this->login_admin();
		$owner_id  = $this->create_reader( 'PlanOwner' );
		$member_id = $this->create_reader( 'PlanMember' );
		$other_id  = $this->create_reader( 'OtherPlan' );
		$sub       = $this->create_group_subscription( $owner_id, 5 ); // "Acme Team" on "Team Plan".
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $sub->get_id() );
		$this->create_individual_subscription( $other_id, 'active' );

		$ids = array_column( $this->dispatch( [ 'plan' => [ 'Team Plan' ] ] )->get_data()['items'], 'id' );
		sort( $ids );
		$expected = [ $owner_id, $member_id ];
		sort( $expected );
		$this->assertSame( $expected, $ids );
	}

	/**
	 * A plan filter also inverts to the holders of a matching individual
	 * subscription: the plan name resolves to its product, and every reader with a
	 * subscription on that product is included (the product-name branch, distinct
	 * from the group-plan branch above).
	 */
	public function test_plan_filter_matches_individual_product_subscribers() {
		$this->login_admin();
		$product_id = self::factory()->post->create(
			[
				'post_type'   => 'product',
				'post_title'  => 'Digital Monthly',
				'post_status' => 'publish',
			]
		);
		$digital_id = $this->create_reader( 'DigitalReader' );
		$this->create_individual_subscription( $digital_id, 'active', $product_id );

		// A reader on a different, unnamed product must not match.
		$other_id = $this->create_reader( 'OtherReader' );
		$this->create_individual_subscription( $other_id, 'active' );

		$ids = array_column( $this->dispatch( [ 'plan' => [ 'Digital Monthly' ] ] )->get_data()['items'], 'id' );
		$this->assertSame( [ $digital_id ], $ids, 'Only the reader on the named product matches the plan filter.' );
	}

	/**
	 * A gifted subscription belongs to the recipient: it shows on their row with its
	 * status, and the purchaser — who holds nothing else — has no subscription and
	 * no status.
	 */
	public function test_gift_lists_under_recipient_not_purchaser() {
		$this->login_admin();
		$purchaser_id = $this->create_reader( 'Purchaser' );
		$recipient_id = $this->create_reader( 'Recipient' );
		$gift         = $this->create_gifted_subscription( $purchaser_id, $recipient_id );

		$by_id = array_column( $this->dispatch()->get_data()['items'], null, 'id' );

		$this->assertSame( [ $gift->get_id() ], array_column( $by_id[ $recipient_id ]['subscriptions'], 'id' ) );
		$this->assertSame( 'active', $by_id[ $recipient_id ]['status'] );
		$this->assertSame( [], $by_id[ $purchaser_id ]['subscriptions'], 'A purchaser does not hold the gift they bought.' );
		$this->assertSame( '', $by_id[ $purchaser_id ]['status'], 'A purchaser with nothing else is not Active.' );
	}

	/**
	 * A purchaser with their own subscription keeps it, and stays Active on the
	 * strength of it — the gift they bought neither joins nor replaces it.
	 */
	public function test_purchaser_with_own_subscription_stays_active() {
		$this->login_admin();
		$purchaser_id = $this->create_reader( 'Purchaser' );
		$recipient_id = $this->create_reader( 'Recipient' );
		$own          = $this->create_individual_subscription( $purchaser_id, 'active' );
		$this->create_gifted_subscription( $purchaser_id, $recipient_id );

		$by_id = array_column( $this->dispatch()->get_data()['items'], null, 'id' );

		$this->assertSame( [ $own->get_id() ], array_column( $by_id[ $purchaser_id ]['subscriptions'], 'id' ) );
		$this->assertSame( 'active', $by_id[ $purchaser_id ]['status'] );
	}

	/**
	 * The status and plan filters follow the recipient, matching the row the
	 * recipient sees: they include the recipient and leave out a purchaser who has
	 * nothing else.
	 */
	public function test_status_and_plan_filters_follow_recipient() {
		$this->login_admin();
		$product_id   = self::factory()->post->create(
			[
				'post_type'   => 'product',
				'post_title'  => 'Gift Digital',
				'post_status' => 'publish',
			]
		);
		$purchaser_id = $this->create_reader( 'Purchaser' );
		$recipient_id = $this->create_reader( 'Recipient' );
		$this->create_gifted_subscription( $purchaser_id, $recipient_id, 'active', $product_id );

		$status_ids = array_column( $this->dispatch( [ 'status' => [ 'active' ] ] )->get_data()['items'], 'id' );
		$this->assertSame( [ $recipient_id ], $status_ids, 'The status filter matches the recipient, not the purchaser.' );

		$plan_ids = array_column( $this->dispatch( [ 'plan' => [ 'Gift Digital' ] ] )->get_data()['items'], 'id' );
		$this->assertSame( [ $recipient_id ], $plan_ids, 'The plan filter matches the recipient, not the purchaser.' );
	}

	/**
	 * A given group still belongs to its own people, so the status filter leaves its recipient out.
	 */
	public function test_status_filter_leaves_out_a_given_groups_recipient() {
		$this->login_admin();
		$owner_id = $this->create_reader( 'Owner' );
		$group    = $this->create_individual_subscription( $owner_id, 'active', 0, [ 'meta' => [ self::GROUP_META => 'yes' ] ] );
		\WCS_Gifting::$recipients[ $group->get_id() ] = $this->create_reader( 'Recipient' );

		$this->assertSame( [ $owner_id ], array_column( $this->dispatch( [ 'status' => [ 'active' ] ] )->get_data()['items'], 'id' ) );
	}

	/**
	 * A recipient's last payment includes the gift's last paid order, since the
	 * gift is theirs but the order sits on the purchaser's account.
	 */
	public function test_recipient_last_payment_reflects_gift() {
		$this->login_admin();
		$purchaser_id = $this->create_reader( 'Purchaser' );
		$recipient_id = $this->create_reader( 'Recipient' );
		$this->create_gifted_subscription( $purchaser_id, $recipient_id, 'active', 0, [ 'last_order_date_paid' => '2026-07-01 09:00:00' ] );

		$by_id = array_column( $this->dispatch()->get_data()['items'], null, 'id' );

		$this->assertSame( '2026-07-01', $by_id[ $recipient_id ]['lastPayment'] );
		$this->assertNull( $by_id[ $purchaser_id ]['lastPayment'], 'The purchaser has no paid order of their own here.' );
	}

	/**
	 * Which of a recipient's two payments is more recent: the gift's or their own.
	 *
	 * @return array[] Each row: the gift's last paid date, the recipient's own
	 *                 order's paid date, and the date the list should show.
	 */
	public function data_recipient_last_payment_orders() {
		return [
			'gift is later'      => [ '2026-08-15 09:00:00', '2026-07-01 09:00:00', '2026-08-15' ],
			'own order is later' => [ '2026-06-10 09:00:00', '2026-07-01 09:00:00', '2026-07-01' ],
		];
	}

	/**
	 * A recipient who also paid for something themselves shows whichever payment is
	 * more recent. Both orders are covered: a reading of the recipient's own orders
	 * alone gets the first wrong, and letting the gift replace their own order gets
	 * the second wrong.
	 *
	 * @dataProvider data_recipient_last_payment_orders
	 *
	 * @param string $gift_paid      When the gift's last order was paid.
	 * @param string $own_order_paid When the recipient's own order was paid.
	 * @param string $expected       The date the list should show.
	 */
	public function test_recipient_last_payment_is_the_latest_of_own_order_and_gift( $gift_paid, $own_order_paid, $expected ) {
		$this->login_admin();
		$purchaser_id = $this->create_reader( 'Purchaser' );
		$recipient_id = $this->create_reader( 'Recipient' );
		$this->create_gifted_subscription( $purchaser_id, $recipient_id, 'active', 0, [ 'last_order_date_paid' => $gift_paid ] );
		wc_create_order(
			[
				'customer_id' => $recipient_id,
				'status'      => 'completed',
				'total'       => 12.5,
				'date_paid'   => $own_order_paid,
			]
		);

		$by_id = array_column( $this->dispatch()->get_data()['items'], null, 'id' );

		$this->assertSame( $expected, $by_id[ $recipient_id ]['lastPayment'] );
	}

	/**
	 * Combining status and plan filters narrows (AND): only readers matching both.
	 */
	public function test_combined_filters_narrow_with_and_semantics() {
		$this->login_admin();
		$acme_owner  = $this->create_reader( 'AcmeOwner' );
		$acme_member = $this->create_reader( 'AcmeMember' );
		$beta_member = $this->create_reader( 'BetaMember' );

		$acme = $this->create_group_subscription( $acme_owner, 5, 'active' ); // On "Team Plan".
		add_user_meta( $acme_member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $acme->get_id() );

		// A second active group on a different plan — matches the status axis but not the plan axis.
		$beta = $this->create_group_subscription( $this->create_reader( 'BetaOwner' ), 5, 'active', 'Beta Plan' );
		add_user_meta( $beta_member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $beta->get_id() );

		// A cancelled group on the SAME plan — matches the plan axis but not the status axis.
		$cancelled_acme        = $this->create_group_subscription( $this->create_reader( 'CancelledAcmeOwner' ), 5, 'cancelled' );
		$cancelled_acme_member = $this->create_reader( 'CancelledAcmeMember' );
		add_user_meta( $cancelled_acme_member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $cancelled_acme->get_id() );

		$ids = array_column(
			$this->dispatch(
				[
					'status' => [ 'active' ],
					'plan'   => [ 'Team Plan' ],
				]
			)->get_data()['items'],
			'id'
		);
		$this->assertContains( $acme_owner, $ids );
		$this->assertContains( $acme_member, $ids );
		$this->assertNotContains( $beta_member, $ids, 'A Beta Plan member is active but not on Team Plan, so the AND filter excludes them (plan axis narrows).' );
		$this->assertNotContains( $cancelled_acme_member, $ids, 'A cancelled Team Plan member is on the plan but not active, so the AND filter excludes them (status axis narrows).' );
	}

	/**
	 * A filter that matches nobody short-circuits to an empty envelope (total 0,
	 * pages 0) rather than falling through to an unfiltered query.
	 */
	public function test_filter_matching_nobody_returns_empty_envelope() {
		$this->login_admin();
		$this->create_individual_subscription( $this->create_reader( 'Active' ), 'active' );

		$data = $this->dispatch( [ 'status' => [ 'pending' ] ] )->get_data();
		$this->assertSame( [], $data['items'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( 0, $data['pages'] );
	}

	/**
	 * The subscriber-level status reduces across all a reader's subscriptions:
	 * a live status wins over a cancelled one, cancelled-only reads cancelled,
	 * and a reader with no subscription has no status.
	 */
	public function test_reduced_status_prefers_live_over_cancelled() {
		$this->login_admin();

		$mixed_id = $this->create_reader( 'Mixed' );
		$this->create_individual_subscription( $mixed_id, 'active' );
		$this->create_individual_subscription( $mixed_id, 'cancelled' );

		$churned_id = $this->create_reader( 'Churned' );
		$this->create_individual_subscription( $churned_id, 'cancelled' );

		$on_hold_id = $this->create_reader( 'OnHold' );
		$this->create_individual_subscription( $on_hold_id, 'pending' );
		$this->create_individual_subscription( $on_hold_id, 'on-hold' );

		$free_id = $this->create_reader( 'Free' );

		$by_id = [];
		foreach ( $this->dispatch()->get_data()['items'] as $item ) {
			$by_id[ $item['id'] ] = $item;
		}

		$this->assertSame( 'on-hold', $by_id[ $on_hold_id ]['status'], 'On hold outranks pending.' );
		$this->assertSame( 'active', $by_id[ $mixed_id ]['status'], 'A live plan wins over a cancelled one.' );
		$this->assertSame( 'cancelled', $by_id[ $churned_id ]['status'], 'A fully churned reader reads cancelled.' );
		$this->assertSame( '', $by_id[ $free_id ]['status'], 'A reader with no subscription has no status.' );
	}

	/**
	 * The avatars endpoint short-circuits when avatars are disabled and otherwise
	 * returns a per-email URL map, ignoring blank/invalid addresses.
	 */
	public function test_avatars_endpoint() {
		$this->login_admin();

		update_option( 'show_avatars', false );
		$off_request = new WP_REST_Request( 'POST', '/newspack/v1/wizard/newspack-subscribers/avatars' );
		$off_request->set_param( 'emails', [ 'reader@test.com' ] );
		$this->assertFalse( rest_get_server()->dispatch( $off_request )->get_data()['show'] );

		update_option( 'show_avatars', true );
		$on_request = new WP_REST_Request( 'POST', '/newspack/v1/wizard/newspack-subscribers/avatars' );
		$on_request->set_param( 'emails', [ 'reader@test.com', '' ] );
		$data = rest_get_server()->dispatch( $on_request )->get_data();
		$this->assertTrue( $data['show'] );
		$this->assertArrayHasKey( 'reader@test.com', $data['avatars'] );
		$this->assertArrayNotHasKey( '', $data['avatars'], 'Blank emails are dropped.' );
	}

	/**
	 * The avatars endpoint bounds its inputs: `size` is enumerated to 16–512 (so a
	 * caller can't ask core for an arbitrarily large render) and the email batch is
	 * capped, so an oversized payload can't fan out into unbounded avatar lookups.
	 */
	public function test_avatars_endpoint_bounds_its_inputs() {
		$this->login_admin();
		update_option( 'show_avatars', true );

		foreach ( [ 8, 1024 ] as $out_of_range_size ) {
			$request = new WP_REST_Request( 'POST', '/newspack/v1/wizard/newspack-subscribers/avatars' );
			$request->set_param( 'emails', [ 'reader@test.com' ] );
			$request->set_param( 'size', $out_of_range_size );
			$this->assertSame(
				400,
				rest_get_server()->dispatch( $request )->get_status(),
				"A size of $out_of_range_size is outside the 16-512 range the endpoint accepts."
			);
		}

		$in_range = new WP_REST_Request( 'POST', '/newspack/v1/wizard/newspack-subscribers/avatars' );
		$in_range->set_param( 'emails', [ 'reader@test.com' ] );
		$in_range->set_param( 'size', 128 );
		$this->assertSame( 200, rest_get_server()->dispatch( $in_range )->get_status() );

		// One over the cap: the overflow is dropped rather than resolved. The
		// client batches larger sets, so nothing is lost end to end.
		$cap      = \Newspack\Subscribers_Wizard::AVATAR_BATCH_CAP;
		$oversize = new WP_REST_Request( 'POST', '/newspack/v1/wizard/newspack-subscribers/avatars' );
		$oversize->set_param( 'emails', array_map( fn( $i ) => "reader$i@test.com", range( 0, $cap ) ) );
		$avatars = rest_get_server()->dispatch( $oversize )->get_data()['avatars'];
		$this->assertCount( $cap, $avatars );
		$this->assertArrayHasKey( 'reader0@test.com', $avatars );
		$this->assertArrayNotHasKey( "reader$cap@test.com", $avatars, 'Emails past the cap are dropped.' );
	}

	/**
	 * The Cancelled filter matches only fully-churned readers: a reader who holds
	 * both a cancelled and a live subscription reads as live (the badge hides
	 * cancelled), so the filter must not surface them — otherwise the results
	 * contradict the displayed status.
	 */
	public function test_cancelled_filter_excludes_readers_with_a_live_plan() {
		$this->login_admin();

		$mixed_id = $this->create_reader( 'MixedChurn' );
		$this->create_individual_subscription( $mixed_id, 'active' );
		$this->create_individual_subscription( $mixed_id, 'cancelled' );

		$churned_id = $this->create_reader( 'FullyChurned' );
		$this->create_individual_subscription( $churned_id, 'cancelled' );

		$cancelled_ids = array_column( $this->dispatch( [ 'status' => [ 'cancelled' ] ] )->get_data()['items'], 'id' );
		$this->assertContains( $churned_id, $cancelled_ids, 'A fully-churned reader matches the Cancelled filter.' );
		$this->assertNotContains( $mixed_id, $cancelled_ids, 'A reader with a live plan is excluded from Cancelled, matching the badge display.' );

		// The same reader still matches the Active filter (the live axis is unaffected).
		$active_ids = array_column( $this->dispatch( [ 'status' => [ 'active' ] ] )->get_data()['items'], 'id' );
		$this->assertContains( $mixed_id, $active_ids );
	}

	/**
	 * The filter-side status map is the inverse of the display-side one, and both
	 * have to stay in step or a filter contradicts the badge it filters on. The
	 * display direction is pinned in test_reduced_status_prefers_live_over_cancelled;
	 * this pins the inverse, positively — deleting an entry from wcs_statuses_for()'s
	 * map must fail a test, not just narrow the results silently.
	 */
	public function test_status_filter_maps_wcs_statuses_positively() {
		$this->login_admin();

		// 'pending' => [ 'pending' ], via an individual subscription and via group
		// inheritance (a member holds no subscription of their own).
		$pending_individual = $this->create_reader( 'PendingIndividual' );
		$this->create_individual_subscription( $pending_individual, 'pending' );

		$pending_group  = $this->create_group_subscription( $this->create_reader( 'PendingGroupOwner' ), 5, 'pending' );
		$pending_member = $this->create_reader( 'PendingGroupMember' );
		add_user_meta( $pending_member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $pending_group->get_id() );

		// 'on-hold' => [ 'on-hold', 'switched' ]: a mid-switch subscription displays
		// as on-hold, so the On hold filter has to reach it too.
		$switched = $this->create_reader( 'Switched' );
		$this->create_individual_subscription( $switched, 'switched' );

		// Active also covers pending-cancel, and Cancelled also covers expired.
		$pending_cancel = $this->create_reader( 'PendingCancel' );
		$this->create_individual_subscription( $pending_cancel, 'pending-cancel' );

		$expired = $this->create_reader( 'Expired' );
		$this->create_individual_subscription( $expired, 'expired' );

		$pending_ids = array_column( $this->dispatch( [ 'status' => [ 'pending' ] ] )->get_data()['items'], 'id' );
		$this->assertContains( $pending_individual, $pending_ids );
		$this->assertContains( $pending_member, $pending_ids, 'A member of a pending group inherits its status on the filter axis too.' );

		$on_hold_ids = array_column( $this->dispatch( [ 'status' => [ 'on-hold' ] ] )->get_data()['items'], 'id' );
		$this->assertContains( $switched, $on_hold_ids, 'A switched subscription displays as on-hold, so On hold must match it.' );

		$active_ids = array_column( $this->dispatch( [ 'status' => [ 'active' ] ] )->get_data()['items'], 'id' );
		$this->assertContains( $pending_cancel, $active_ids, 'A pending-cancel subscription is still live until it lapses.' );

		$cancelled_ids = array_column( $this->dispatch( [ 'status' => [ 'cancelled' ] ] )->get_data()['items'], 'id' );
		$this->assertContains( $expired, $cancelled_ids, 'An expired subscription displays as cancelled, so Cancelled must match it.' );
	}

	/**
	 * The plans endpoint lists the site's plan names: the product every group is
	 * sold on, plus the name of every published subscription product. For a
	 * variable subscription that means its variations only, never the parent —
	 * individual_plan_name() resolves a subscription through
	 * wcs_get_canonical_product_id() to the variation, so a row displays
	 * "Digital Bundle - Annual" and never "Digital Bundle". Offering the parent
	 * would match those same subscriptions (WooCommerce matches a variation line
	 * item's parent _product_id) and return rows whose Subscription column reads
	 * something else, breaking the round trip this endpoint exists to guarantee.
	 *
	 * Names are deduplicated and alphabetised; non-subscription products are not
	 * plans, and a group's own name is not one either.
	 */
	public function test_plans_endpoint_lists_group_and_product_plans() {
		$this->login_admin();

		// Two groups on one product plus a group on a second product: the dropdown
		// must list a plan once however many groups are sold on it.
		$this->create_group_subscription( $this->create_reader( 'AcmeOwnerOne' ) ); // "Acme Team" on "Team Plan".
		$this->create_group_subscription( $this->create_reader( 'AcmeOwnerTwo' ) ); // Again.
		$this->create_group_subscription( $this->create_reader( 'BetaOwner' ), 5, 'active', 'Beta Plan' );

		$this->create_subscription_product( 'Digital Monthly' );
		$variable_parent_id = $this->create_subscription_product( 'Digital Bundle', 'variable-subscription' );
		$this->create_subscription_product( 'Digital Bundle - Annual', 'subscription_variation', $variable_parent_id );
		$this->create_subscription_product( 'Tote Bag', 'simple' );

		$plans = $this->dispatch_plans()->get_data();

		$this->assertSame(
			[ 'Beta Plan', 'Digital Bundle - Annual', 'Digital Monthly', 'Team Plan' ],
			$plans['items'],
			'Group and individual subscription product/variation names, deduplicated and alphabetised.'
		);
		$this->assertNotContains(
			'Digital Bundle',
			$plans['items'],
			'A variable subscription parent is not an option: no row ever displays it, so filtering on it would return rows showing a variation name instead.'
		);
		$this->assertNotContains( 'Tote Bag', $plans['items'], 'A non-subscription product is not a plan.' );
		$this->assertNotContains(
			'Acme Team',
			$plans['items'],
			'A group\'s own name is not an option: its members display the product the group is sold on.'
		);
		$this->assertSame( 4, $plans['total'] );
	}

	/**
	 * A group-enabled variation is an option like any other: a group sold on it
	 * displays the variation's name. The variable parent is not, because no row
	 * ever displays it.
	 */
	public function test_plans_endpoint_lists_group_variations() {
		$this->login_admin();

		$bundle_id = $this->create_subscription_product( 'Campus Bundle', 'variable-subscription' );
		$this->create_subscription_product( 'Campus Bundle - Individual', 'subscription_variation', $bundle_id );
		$this->create_subscription_product( 'Campus Bundle - Site Licence', 'subscription_variation', $bundle_id, true );

		$items = $this->dispatch_plans()->get_data()['items'];

		$this->assertContains( 'Campus Bundle - Individual', $items );
		$this->assertContains( 'Campus Bundle - Site Licence', $items, 'A group-enabled variation is an option.' );
		$this->assertNotContains( 'Campus Bundle', $items, 'The variable parent is not an option either — no row displays it.' );
	}

	/**
	 * A retired variation is not offered as a filter option.
	 *
	 * WooCommerce stores a variation with "Enabled" unchecked as `private`, and
	 * get_children() returns those alongside published ones — so a publisher
	 * retiring one tier while its existing subscribers keep it would otherwise get a
	 * dropdown entry that can never match: the filter's other half resolves names
	 * through a `publish`-only query. The admin picks a plan they can see in the
	 * Subscription column of the rows below, and is told nobody holds it.
	 *
	 * The sibling test above covers the same rule for a whole product; this is the
	 * variation level, which get_children() reaches by a different path.
	 */
	public function test_plans_endpoint_omits_a_retired_variation() {
		$this->login_admin();

		$bundle_id = $this->create_subscription_product( 'Campus Bundle', 'variable-subscription' );
		$this->create_subscription_product( 'Campus Bundle - Current', 'subscription_variation', $bundle_id );
		$this->create_subscription_product( 'Campus Bundle - Retired', 'subscription_variation', $bundle_id, false, 'private' );

		$items = $this->dispatch_plans()->get_data()['items'];

		$this->assertContains( 'Campus Bundle - Current', $items );
		$this->assertNotContains( 'Campus Bundle - Retired', $items, 'A disabled variation cannot be matched by the filter, so it must not be offered by it.' );
	}

	/**
	 * Only published products are offered. The filter's other half resolves a plan
	 * name through a `publish`-only WP_Query, so listing a draft product's name
	 * would put an option in the dropdown that can never match a reader — and
	 * nothing else in this suite would notice, since a dead option looks exactly
	 * like a plan nobody holds.
	 */
	public function test_plans_endpoint_omits_unpublished_products() {
		$this->login_admin();

		$this->create_subscription_product( 'Published Monthly' );
		$this->create_subscription_product( 'Draft Monthly', 'subscription', 0, false, 'draft' );

		$items = $this->dispatch_plans()->get_data()['items'];

		$this->assertContains( 'Published Monthly', $items );
		$this->assertNotContains( 'Draft Monthly', $items );
	}

	/**
	 * The contract that makes the filter work end to end: every name the plans
	 * endpoint hands the UI filters to exactly the readers whose Subscription column
	 * shows that name. If the two ever drift — a differently-shaped label here, a
	 * product status the filter's title lookup won't match there — the dropdown
	 * silently offers options that mislead, so this walks the whole list rather than
	 * spot-checking one entry, and asserts the *displayed* plan of every row it gets
	 * back rather than trusting the ids.
	 *
	 * The group here is production-shaped: sold on a "Team Plan" product and renamed
	 * to "Acme Team" by its buyer. Its members display "Team Plan", so that is the
	 * option, and it has to return every member, not only the owner who holds the
	 * subscription on the product.
	 */
	public function test_plan_names_round_trip_through_the_subscriber_filter() {
		$this->login_admin();

		$group_owner  = $this->create_reader( 'RoundTripOwner' );
		$group_member = $this->create_reader( 'RoundTripMember' );
		$group        = $this->create_group_subscription( $group_owner ); // "Acme Team" on "Team Plan".
		add_user_meta( $group_member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );

		$product_id     = $this->create_subscription_product( 'Digital Monthly' );
		$product_reader = $this->create_reader( 'RoundTripDigital' );
		$this->create_individual_subscription( $product_reader, 'active', $product_id );

		// A variation-backed subscriber, because offering and matching a variation run
		// through different code — get_children() offers it, and a product_variation
		// clause in product_ids_for_names() matches it. Asserted in separate tests,
		// either half could break while the other stayed green.
		$bundle_id        = $this->create_subscription_product( 'Digital Bundle', 'variable-subscription' );
		$variation_id     = $this->create_subscription_product( 'Digital Bundle - Annual', 'subscription_variation', $bundle_id );
		$variation_reader = $this->create_reader( 'RoundTripVariation' );
		$this->create_individual_subscription( $variation_reader, 'active', $variation_id );

		$expected_holders = [
			'Digital Bundle - Annual' => [ $variation_reader ],
			'Digital Monthly'         => [ $product_reader ],
			'Team Plan'               => [ $group_owner, $group_member ],
		];

		$plan_names = $this->dispatch_plans()->get_data()['items'];
		$this->assertSame( array_keys( $expected_holders ), $plan_names, 'The group\'s product "Team Plan" is offered, not the group\'s own name.' );

		foreach ( $plan_names as $plan_name ) {
			$items   = $this->dispatch( [ 'plan' => [ $plan_name ] ] )->get_data()['items'];
			$matched = array_column( $items, 'id' );
			sort( $matched );
			$expected = $expected_holders[ $plan_name ];
			sort( $expected );
			$this->assertSame( $expected, $matched, "The '$plan_name' option returned by /plans filters to its holders." );

			foreach ( $items as $item ) {
				$displayed = array_merge( array_column( $item['groups'], 'planName' ), array_column( $item['subscriptions'], 'plan' ) );
				$this->assertContains( $plan_name, $displayed, "A row returned for '$plan_name' displays that plan, rather than some other name." );
			}
		}
	}

	/**
	 * A group whose product has been deleted falls back to its own name, on the
	 * plans endpoint and the filter alike, so its members stay filterable.
	 */
	public function test_a_group_without_its_product_round_trips_under_its_own_name() {
		$this->login_admin();

		$owner  = $this->create_reader( 'OrphanOwner' );
		$member = $this->create_reader( 'OrphanMember' );
		$group  = $this->create_group_subscription( $owner ); // "Acme Team" on "Team Plan".
		add_user_meta( $member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );
		// Without the product, only the subscription's own setting keeps it a group.
		$group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$group->save();
		global $products_database;
		unset( $products_database[ $this->group_product_ids['Team Plan'] ] );
		wp_delete_post( $this->group_product_ids['Team Plan'], true );

		$plan_names = $this->dispatch_plans()->get_data()['items'];
		$this->assertContains( 'Acme Team', $plan_names );
		$this->assertNotContains( 'Team Plan', $plan_names );

		$matched = array_column( $this->dispatch( [ 'plan' => [ 'Acme Team' ] ] )->get_data()['items'], 'id' );
		sort( $matched );
		$expected = [ $owner, $member ];
		sort( $expected );
		$this->assertSame( $expected, $matched );
	}

	/**
	 * The plan filter sanitizes the names it receives, and /plans lists raw ones.
	 * A product name that sanitizing changes (here, a run of spaces) must still
	 * filter back to its Team.
	 */
	public function test_a_plan_name_that_sanitizing_changes_round_trips() {
		$this->login_admin();
		$owner  = $this->create_reader( 'SpacedOwner' );
		$member = $this->create_reader( 'SpacedMember' );
		$group  = $this->create_group_subscription( $owner, 5, 'active', 'Night  Desk' );
		add_user_meta( $member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );

		$this->assertContains( 'Night  Desk', $this->dispatch_plans()->get_data()['items'] );
		$expected = [ $owner, $member ];
		sort( $expected );
		$this->assertSame( $expected, $this->filtered_ids( [ 'plan' => [ 'Night  Desk' ] ] ) );
	}

	/**
	 * A cancelled plan filters to the readers who still show it, and only them.
	 *
	 * The Subscription column hides a cancelled plan for anyone who also holds a live
	 * one (visiblePlanEntries in SubscriberList.jsx), so a reader who churned off one
	 * plan and onto another must not come back under the plan they left: their row
	 * would read as the plan they moved to. A fully churned reader still shows the
	 * cancelled plan, so they must. customer_ids_for_statuses() applies the same rule
	 * on the status axis; this pins it on the plan axis, where an all-active fixture
	 * cannot see it.
	 */
	public function test_a_cancelled_plan_matches_only_a_fully_churned_reader() {
		$this->login_admin();

		$monthly_id = $this->create_subscription_product( 'Digital Monthly' );
		$annual_id  = $this->create_subscription_product( 'Digital Annual' );

		$switcher = $this->create_reader( 'Switcher' );
		$this->create_individual_subscription( $switcher, 'cancelled', $monthly_id );
		$this->create_individual_subscription( $switcher, 'active', $annual_id );

		$churned = $this->create_reader( 'Churned' );
		$this->create_individual_subscription( $churned, 'cancelled', $monthly_id );

		$matched = array_column( $this->dispatch( [ 'plan' => [ 'Digital Monthly' ] ] )->get_data()['items'], 'id' );

		$this->assertSame( [ $churned ], $matched, 'Only the reader whose row still shows the cancelled plan is returned.' );
		$this->assertNotContains( $switcher, $matched, 'A reader who moved to a live plan is not returned under the plan they left.' );
	}

	/**
	 * The Complimentary filter keeps comp readers listed and finds them by the stamp,
	 * reduced like the plan filter: a reader who moved from a comp to a paid plan is
	 * not returned, one whose only, cancelled, subscription was a comp is. A comp
	 * group's members inherit its stamp. Each row marks which of its subscriptions is
	 * the comp, so the Access column agrees with the filter.
	 */
	public function test_complimentary_filter_matches_stamped_subscriptions() {
		$this->login_admin();
		$stamp = function ( WC_Subscription $subscription ) {
			$subscription->update_meta_data( \Newspack\Complimentary_Access::META_KEY, 'yes' );
			return $subscription;
		};

		$comp = $this->create_reader( 'Comp' );
		$stamp( $this->create_individual_subscription( $comp ) );
		$this->create_individual_subscription( $comp );

		$moved_on = $this->create_reader( 'Moved' );
		$stamp( $this->create_individual_subscription( $moved_on, 'cancelled' ) );
		$this->create_individual_subscription( $moved_on );

		$churned = $this->create_reader( 'Churned' );
		$stamp( $this->create_individual_subscription( $churned, 'cancelled' ) );

		$paying = $this->create_reader( 'Paying' );
		$this->create_individual_subscription( $paying );

		$group_owner  = $this->create_reader( 'CompGroupOwner' );
		$group_member = $this->create_reader( 'CompGroupMember' );
		$group        = $stamp( $this->create_group_subscription( $group_owner ) );
		add_user_meta( $group_member, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );

		$items = $this->dispatch( [ 'access' => [ 'complimentary' ] ] )->get_data()['items'];
		$this->assertEqualsCanonicalizing( [ $comp, $churned, $group_owner, $group_member ], array_column( $items, 'id' ) );

		$comp_row = current( wp_list_filter( $items, [ 'id' => $comp ] ) );
		$this->assertEqualsCanonicalizing( [ true, false ], array_column( $comp_row['subscriptions'], 'isComplimentary' ) );
		$member_row = current( wp_list_filter( $items, [ 'id' => $group_member ] ) );
		$this->assertTrue( $member_row['groups'][0]['isComplimentary'] );
	}

	/**
	 * A plan name that matches nothing on the site fails closed — an empty page,
	 * not the unfiltered list. A stale option in a long-open tab (or a hand-typed
	 * param) must never widen the result set. The guard predates the plan filter's
	 * options; it is here so a change to the filter cannot quietly make an unmatched
	 * name mean "no filter".
	 */
	public function test_unknown_plan_filter_returns_an_empty_page() {
		$this->login_admin();
		$this->create_individual_subscription( $this->create_reader( 'Subscribed' ), 'active' );

		$data = $this->dispatch( [ 'plan' => [ 'No Such Plan' ] ] )->get_data();
		$this->assertSame( [], $data['items'] );
		$this->assertSame( 0, $data['total'] );
		$this->assertSame( 0, $data['pages'] );
	}

	/**
	 * Create readers who support the site, or don't, in every way the filters tell apart.
	 */
	private function create_supporters() {
		$this->login_admin();
		// The donation goes by the plan's name, so a filter on that name has to tell them apart.
		[ $plan, $donation ] = [ $this->create_subscription_product( 'Digital' ), $this->create_subscription_product( 'Digital' ) ];
		update_post_meta( $donation, WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );
		$print  = $this->create_subscription_product( 'Print' );
		$failed = wc_create_order( [ 'status' => 'failed' ] );
		$unpaid = [
			'parent_id'    => $failed->get_id(),
			'parent_order' => $failed,
		];
		$comp   = [ Complimentary_Access::META_KEY => 'yes' ];
		$people = [
			'Nobody'             => [],
			'Comp'               => [ [ 'active', $plan, [ 'meta' => $comp ] ] ],
			'Unpaid, on hold'    => [ [ 'on-hold', $plan, $unpaid ] ],
			'Pending'            => [ [ 'pending', $plan ] ],
			'Cancelled'          => [ [ 'cancelled', $plan ] ],
			'Expired'            => [ [ 'expired', $plan ] ],
			'Moved'              => [ [ 'cancelled', $plan, [ 'meta' => $comp ] ], [ 'active', $print ] ],
			'Abandoned checkout' => [ [ 'cancelled', $plan, $unpaid + [ 'meta' => $comp ] ] ],
			'Abandoned group'    => [ [ 'expired', $plan, $unpaid + [ 'meta' => $comp + [ self::GROUP_META => 'yes' ] ] ] ],
			'Donor'              => [ [ 'active', $donation, [ 'meta' => $comp ] ] ],
			'Donor on hold'      => [ [ 'on-hold', $donation ] ],
			'Former donor'       => [ [ 'expired', $donation ] ],
			'Gave again'         => [ [ 'cancelled', $donation ] ],
			'Lost plan, gives'   => [ [ 'cancelled', $plan, [ 'meta' => $comp ] ], [ 'active', $donation ] ],
			'Lost away, gives'   => [ [ 'active', $donation ] ],
			'Gave'               => [],
			'Gave long ago'      => [],
			'Elsewhere'          => [],
			'Lapsed elsewhere'   => [],
			'Owner'              => [],
			'Member'             => [],
			'Purchaser'          => [],
			'Recipient'          => [],
		];
		$ids    = [];
		foreach ( $people as $name => $subscriptions ) {
			$ids[ $name ] = $this->create_reader( $name );
			foreach ( $subscriptions as $args ) {
				// Numbered apart from the mock orders.
				$this->create_individual_subscription( $ids[ $name ], $args[0], $args[1], ( $args[2] ?? [] ) + [ 'id' => 1000 + count( $GLOBALS['subscriptions_database'] ) ] );
			}
		}
		$group = $this->create_group_subscription( $ids['Owner'] );
		add_user_meta( $ids['Member'], Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );
		$this->create_gifted_subscription( $ids['Purchaser'], $ids['Recipient'], 'active', $plan );

		$status = 'completed';
		$items  = self::line_items_for( $donation );
		foreach ( [ 'Gave again', 'Gave', 'Gave long ago' ] as $name ) {
			$customer_id  = $ids[ $name ];
			$date_created = 'Gave long ago' === $name ? '2020-01-02 09:00:00' : gmdate( 'Y-m-d H:i:s', strtotime( '-1 month' ) );
			wc_create_order( compact( 'customer_id', 'status', 'date_created', 'items' ) );
		}
		$statuses = array_combine( [ 'Elsewhere', 'Lapsed elsewhere', 'Lost away, gives' ], [ 'pending-cancel', 'expired', 'cancelled' ] );
		$records  = array_map( fn( $name ) => $this->network_index_row( $ids[ $name ], $statuses[ $name ], 'Fan' ), array_keys( $statuses ) );
		$callback = fn( $existing, $user_id ) => array_merge( $existing, wp_list_filter( $records, compact( 'user_id' ) ) );
		add_filter( 'newspack_subscribers_network_subscriptions', $callback, 10, 2 );
		$this->network_callbacks[] = [ 'newspack_subscribers_network_subscriptions', $callback ];
		$this->stub_network_index( $records );
	}

	/**
	 * Every value a row shows, by filter.
	 *
	 * @param array $row A list row.
	 *
	 * @return array[]
	 */
	private static function shown( array $row ): array {
		$entries = array_merge( $row['subscriptions'], $row['groups'] );
		// A cancelled entry shows only when none is live.
		$visible = fn( $all ) => array_filter( $all, fn( $entry ) => 'cancelled' !== $entry['status'] || ! array_diff( array_column( $all, 'status' ), [ 'cancelled' ] ) );
		$plans   = $visible( array_filter( $entries, fn( $entry ) => empty( $entry['isDonation'] ) ) );
		return [
			'support'    => [ $row['support'] ],
			'donation'   => [ $row['donation']['kind'] ?? 'never' ],
			'plan'       => $plans ? array_map( fn( $entry ) => isset( $entry['role'] ) ? $entry['planName'] : $entry['plan'], $plans ) : [ 'newspack-never-subscribed' ],
			'status'     => array_column( $visible( $entries ), 'status' ),
			'access'     => array_map( fn( $entry ) => $entry['isComplimentary'] ? 'complimentary' : '', $plans ),
			'managed_on' => array_map( fn( $entry ) => $entry['managedOn']['name'] ?? 'this-site', $plans ),
		];
	}

	/**
	 * The names of all the readers a request lists.
	 *
	 * @param array $params Query params.
	 *
	 * @return string[]
	 */
	private function names( array $params ): array {
		return array_column( $this->dispatch( $params + [ 'per_page' => 100 ] )->get_data()['items'], 'name' );
	}

	/**
	 * A filter lists exactly the readers whose own row shows one of its values, and its exclusion lists the rest.
	 *
	 * @testWith ["support", ["active"]]
	 *           ["support", ["cancelled"]]
	 *           ["support", ["lapsed"]]
	 *           ["support", ["never"]]
	 *           ["donation", ["one-time"]]
	 *           ["donation", ["recurring"]]
	 *           ["donation", ["former"]]
	 *           ["donation", ["never"]]
	 *           ["plan", ["Digital"]]
	 *           ["plan", ["Fan (Node Daily)", "Team Plan"]]
	 *           ["plan", ["newspack-never-subscribed"]]
	 *           ["plan", ["newspack-never-subscribed", "Digital"]]
	 *           ["status", ["cancelled"]]
	 *           ["status", ["on-hold"]]
	 *           ["access", ["complimentary"]]
	 *           ["managed_on", ["this-site"]]
	 *           ["managed_on", ["Node Daily"]]
	 *
	 * @param string   $filter Filter.
	 * @param string[] $values Values.
	 */
	public function test_filters_agree_with_rows( string $filter, array $values ) {
		$this->create_supporters();
		$rows   = $this->dispatch( [ 'per_page' => 100 ] )->get_data()['items'];
		$listed = array_column( array_filter( $rows, fn( $row ) => array_intersect( self::shown( $row )[ $filter ], $values ) ), 'name' );
		$this->assertNotEmpty( $listed );
		$this->assertEqualsCanonicalizing( $listed, $this->names( [ $filter => $values ] ) );
		if ( in_array( $filter, [ 'support', 'donation', 'plan' ], true ) ) {
			$this->assertEqualsCanonicalizing( array_diff( array_column( $rows, 'name' ), $listed ), $this->names( [ $filter . '_exclude' => $values ] ) );
		}
	}

	/**
	 * Two filters list the readers each of them lists alone.
	 */
	public function test_filters_combine() {
		$this->create_supporters();
		$filters = [
			'support'          => [ 'active', 'never' ],
			'support_exclude'  => [ 'lapsed' ],
			'donation'         => [ 'recurring', 'one-time' ],
			'donation_exclude' => [ 'one-time' ],
			'plan'             => [ 'Digital', 'newspack-never-subscribed' ],
			'plan_exclude'     => [ 'Print' ],
			'status'           => [ 'active', 'cancelled' ],
			'access'           => [ 'complimentary' ],
			'managed_on'       => [ 'this-site' ],
		];
		$alone   = [];
		foreach ( $filters as $filter => $values ) {
			$alone[ $filter ] = $this->names( [ $filter => $values ] );
			foreach ( array_diff_key( $alone, [ $filter => true ] ) as $other => $names ) {
				$both = $this->names( array_intersect_key( $filters, array_flip( [ $filter, $other ] ) ) );
				$this->assertEqualsCanonicalizing( array_intersect( $alone[ $filter ], $names ), $both, "$other and $filter" );
			}
		}
	}

	/**
	 * A filter that leaves readers out leaves out all of them, however many the list can include.
	 *
	 * @testWith [{"support": ["never"]}]
	 *           [{"plan": ["newspack-never-subscribed", "Digital"]}]
	 *           [{"plan_exclude": ["Digital"]}]
	 *
	 * @param array $params Query params.
	 */
	public function test_exclusion_ignores_the_cap( array $params ) {
		$this->create_supporters();
		$listed = $this->names( $params );
		$wizard = new class() extends Subscribers_Wizard {
			const FILTER_INCLUDE_CAP = 1;
		};
		add_filter( 'rest_dispatch_request', fn( $result, $request ) => $wizard->api_get_subscribers( $request ), 10, 2 );
		$this->assertCount( 1, $this->names( [ 'support' => [ 'active' ] ] + [ 'plan_exclude' => [ 'Team Plan' ] ] ) );
		$this->assertEqualsCanonicalizing( $listed, $this->names( $params ) );
	}

	/**
	 * A value the list doesn't know is an error.
	 *
	 * @testWith ["support"]
	 *           ["donation_exclude"]
	 *
	 * @param string $param Query param.
	 */
	public function test_unknown_filter_value( string $param ) {
		$this->login_admin();
		$this->assertSame( 400, $this->dispatch( [ $param => [ 'unknown' ] ] )->get_status() );
	}

	/**
	 * The facts are read for the page's rows, and once more when a filter needs everyone's.
	 *
	 * @testWith [{"plan": ["Digital"], "plan_exclude": ["Print"], "status": ["active"]}, 1]
	 *           [{"support": ["never"], "donation_exclude": ["former"], "plan": ["newspack-never-subscribed"]}, 2]
	 *
	 * @param array $params Query params.
	 * @param int   $reads  Expected reads.
	 */
	public function test_facts_reads( array $params, int $reads ) {
		$this->create_supporters();
		$queries = new ArrayObject();
		add_filter( 'query', fn( $query ) => $queries->append( $query ) ?? $query );
		$this->assertNotEmpty( $this->names( $params ) );
		$this->assertCount( $reads, preg_grep( '/^SELECT p\.user_id/', (array) $queries ) );
		$this->assertCount( 2 * $reads - 2, preg_grep( '/(p\.|HAVING )user_id > 0/', (array) $queries ), 'Everyone\'s subscriptions and gifts.' );
		$this->names( $params );
		$this->assertCount( 2, preg_grep( '/^SELECT id FROM \S+ WHERE customer_id/', (array) $queries ), 'The order IDs of the page\'s readers, once per request.' );
	}

	/**
	 * A donation product is a plan, and the Donation filter does nothing, when another platform takes the donations.
	 *
	 * @testWith ["wc", ["Print"], 0, 1]
	 *           ["nrh", ["Donation", "Print"], 1, 2]
	 *
	 * @param string   $platform Donation platform.
	 * @param string[] $plans    Expected plans.
	 * @param int      $holders  How many of two readers the plan filter lists.
	 * @param int      $donors   How many of them the Donation filter lists.
	 */
	public function test_plans_and_donations_by_platform( string $platform, array $plans, int $holders, int $donors ) {
		update_option( Donations::NEWSPACK_READER_REVENUE_PLATFORM, $platform );
		$this->login_admin();
		$this->create_reader();
		$this->create_subscription_product( 'Print' );
		$product_id = $this->create_subscription_product( 'Donation' );
		update_post_meta( $product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, wc_bool_to_string( true ) );
		$donor_id = $this->create_reader();
		$this->create_individual_subscription( $donor_id, 'active', $product_id );
		$row = array_column( $this->dispatch()->get_data()['items'], null, 'id' )[ $donor_id ];
		$this->assertSame( 'wc' === $platform, $row['subscriptions'][0]['isDonation'] );
		$this->assertSame( 'wc' === $platform, array_key_exists( 'donation', $row ) );
		$this->assertSame( $plans, $this->dispatch_plans()->get_data()['items'] );
		$this->assertCount( $holders, $this->names( [ 'plan' => [ 'Donation' ] ] ) );
		$this->assertCount( $donors, $this->names( [ 'donation' => [ 'recurring' ] ] ) );
	}

	/**
	 * The plans endpoint enforces the same manage_options gate as the list endpoints.
	 */
	public function test_plans_forbidden_for_non_admin() {
		wp_set_current_user( $this->create_reader( 'NopePlans', 'subscriber' ) );
		$this->assertSame( 403, $this->dispatch_plans()->get_status() );
	}

	/**
	 * Tags come from the reader's own record, not from the connected ESP. A stored
	 * array and a JSON-encoded list both read back as a list of tags — the second
	 * is what a value written via WP-CLI or the REST meta API looks like on disk,
	 * and reading it naively yields one tag literally named `["vip","npr"]`.
	 */
	public function test_tags_hydrate_from_local_reader_meta() {
		$this->login_admin();
		$array_reader = $this->create_reader( 'ArrayTags' );
		$json_reader  = $this->create_reader( 'JsonTags' );
		$bare_reader  = $this->create_reader( 'NoTags' );
		update_user_meta( $array_reader, \Newspack\Subscribers_Wizard::READER_TAGS_META, [ 'vip', 'met-in-person', '0' ] );
		update_user_meta( $json_reader, \Newspack\Subscribers_Wizard::READER_TAGS_META, wp_json_encode( [ 'vip', 'vip', 'lapsed' ] ) );

		$tags_by_id = array_column( $this->dispatch()->get_data()['items'], 'tags', 'id' );

		$this->assertSame(
			[ 'vip', 'met-in-person', '0' ],
			$tags_by_id[ $array_reader ],
			'Empty tags are dropped, and only those — a tag named "0" is a tag.'
		);
		$this->assertSame( [ 'vip', 'lapsed' ], $tags_by_id[ $json_reader ], 'A JSON-encoded value is decoded, and duplicates collapse.' );
		$this->assertSame( [], $tags_by_id[ $bare_reader ] );
	}

	/**
	 * The Institution filter lists the readers an institution covers, and each
	 * row names the institution and the rule that covers the reader.
	 */
	public function test_institution_filter_lists_covered_readers_with_the_covering_rule() {
		$this->login_admin();
		$verified_reader   = $this->create_reader( 'Verified' );
		$unverified_reader = $this->create_reader( 'Unverified' );
		update_user_meta( $verified_reader, \Newspack\Reader_Activation::EMAIL_VERIFIED, true );
		// The fixture readers all have an address on test.com.
		$institution_id = \Newspack\Institution::create( 'Example University', '', [ 'email_domain' => 'test.com' ] );
		\Newspack\Institution_Readers::queue( $institution_id );
		\Newspack\Institution_Readers::run();

		$this->assertSame( [ $verified_reader ], $this->filtered_ids( [ 'institution' => [ $institution_id ] ] ) );

		$institutions_by_id = array_column( $this->dispatch()->get_data()['items'], 'institutions', 'id' );
		$this->assertSame(
			[
				[
					'id'    => $institution_id,
					'title' => 'Example University',
					'rule'  => 'email_domain',
				],
			],
			$institutions_by_id[ $verified_reader ]
		);
		$this->assertSame( [], $institutions_by_id[ $unverified_reader ] );
	}

	/**
	 * The Newsletters column reports the site's own record of what a reader is
	 * subscribed to (the `newsletter_subscribed_lists` reader-data item), resolved
	 * to the titles the site shows for those lists. A list the site has no
	 * definition for reports a null title and keeps its ID, rather than vanishing
	 * from the column or being flattened into prose the client cannot match on.
	 */
	public function test_newsletters_hydrate_from_local_subscription_state() {
		$this->login_admin();
		$daily_list_id  = $this->create_newsletter_list( 'Daily Brief' );
		$weekly_list_id = $this->create_newsletter_list( 'Weekend Read' );

		$subscribed_reader   = $this->create_reader( 'Subscribed' );
		$unsubscribed_reader = $this->create_reader( 'Unsubscribed' );
		// Written through the same path the newsletter data events use.
		\Newspack\Reader_Data::update_item(
			$subscribed_reader,
			'newsletter_subscribed_lists',
			wp_json_encode( [ $daily_list_id, $weekly_list_id, 'esp-only-list' ] )
		);

		$newsletters_by_id = array_column( $this->dispatch()->get_data()['items'], 'newsletters', 'id' );

		$this->assertSame(
			[
				[
					'id'    => (string) $daily_list_id,
					'title' => 'Daily Brief',
				],
				[
					'id'    => (string) $weekly_list_id,
					'title' => 'Weekend Read',
				],
				[
					'id'    => 'esp-only-list',
					'title' => null,
				],
			],
			$newsletters_by_id[ $subscribed_reader ],
			'Known lists resolve to their titles; a list the site has no record of keeps its ID with a null title, so the client can tell the two apart and a filter has something to match on.'
		);
		$this->assertSame( [], $newsletters_by_id[ $unsubscribed_reader ] );
	}

	/**
	 * Subscriptions are deduplicated by list ID, before the ID is resolved to a
	 * title. Two lists can share a title — collapsing on the title would report one
	 * subscription where the reader has two — and a list titled "0" is a list.
	 */
	public function test_newsletters_dedupe_by_list_id_not_by_resolved_title() {
		$this->login_admin();
		$morning_brief = $this->create_newsletter_list( 'Daily Brief' );
		$evening_brief = $this->create_newsletter_list( 'Daily Brief' );
		$zero_titled   = $this->create_newsletter_list( '0' );

		$reader = $this->create_reader( 'Duplicated' );
		\Newspack\Reader_Data::update_item(
			$reader,
			'newsletter_subscribed_lists',
			wp_json_encode( [ $morning_brief, $evening_brief, $morning_brief, $zero_titled ] )
		);

		$newsletters_by_id = array_column( $this->dispatch()->get_data()['items'], 'newsletters', 'id' );

		$this->assertSame(
			[
				[
					'id'    => (string) $morning_brief,
					'title' => 'Daily Brief',
				],
				[
					'id'    => (string) $evening_brief,
					'title' => 'Daily Brief',
				],
				[
					'id'    => (string) $zero_titled,
					'title' => '0',
				],
			],
			$newsletters_by_id[ $reader ],
			'The repeated list ID collapses; two same-titled lists and a list titled "0" all survive.'
		);
	}

	/**
	 * Create a reader with the given stored newsletter signups.
	 *
	 * @param string     $name     Human name.
	 * @param array|null $list_ids The stored list IDs, or null to store nothing.
	 *
	 * @return int The new user ID.
	 */
	private function create_newsletter_reader( string $name, ?array $list_ids ): int {
		$user_id = $this->create_reader( $name );
		if ( null !== $list_ids ) {
			\Newspack\Reader_Data::update_item( $user_id, 'newsletter_subscribed_lists', wp_json_encode( $list_ids ) );
		}
		return $user_id;
	}

	/**
	 * The Newsletters filter lists the readers signed up to any selected list, and
	 * "No newsletters" lists those with no stored signups. Chosen together, the two
	 * widen like any other pair of options.
	 */
	public function test_newsletter_filter_matches_any_selected_list_or_no_list() {
		$this->login_admin();
		$daily  = $this->create_newsletter_list( 'Daily Brief' );
		$weekly = $this->create_newsletter_list( 'Weekend Read' );

		$on_daily      = $this->create_newsletter_reader( 'OnDaily', [ $daily ] );
		$on_weekly     = $this->create_newsletter_reader( 'OnWeekly', [ $weekly ] );
		$on_both       = $this->create_newsletter_reader( 'OnBoth', [ $weekly, $daily ] );
		$unsubscribed  = $this->create_newsletter_reader( 'Unsubscribed', [] );
		$never_stored  = $this->create_newsletter_reader( 'NeverStored', null );
		$no_newsletter = Subscribers_Wizard::NO_NEWSLETTERS;

		$this->assertSame( [ $on_daily, $on_both ], $this->filtered_ids( [ 'newsletter' => [ $daily ] ] ) );
		$this->assertSame( [ $on_daily, $on_weekly, $on_both ], $this->filtered_ids( [ 'newsletter' => [ $daily, $weekly ] ] ) );
		$this->assertSame( [ $unsubscribed, $never_stored ], $this->filtered_ids( [ 'newsletter' => [ $no_newsletter ] ] ) );
		$this->assertSame( [ $on_weekly, $on_both, $unsubscribed, $never_stored ], $this->filtered_ids( [ 'newsletter' => [ $no_newsletter, $weekly ] ] ) );
	}

	/**
	 * A list ID matches whole, however it was stored. An email service's numeric
	 * ID must not match a longer ID that starts with it, and a writer that stored
	 * the ID as a number, or left the list as a JSON object, still matches. That
	 * object's keys are not list IDs.
	 */
	public function test_newsletter_filter_matches_a_whole_list_id() {
		$this->login_admin();
		$on_12_string = $this->create_newsletter_reader( 'OnTwelveString', [ '12', 'abc' ] );
		$on_12_number = $this->create_newsletter_reader( 'OnTwelveNumber', [ 7, 12 ] );
		$on_12_keyed  = $this->create_newsletter_reader(
			'OnTwelveKeyed',
			[
				1 => '12',
				2 => 'abc',
			]
		);
		$this->create_newsletter_reader( 'OnLongerIds', [ '123', 312, 'x12' ] );

		$this->assertSame( [ $on_12_string, $on_12_number, $on_12_keyed ], $this->filtered_ids( [ 'newsletter' => [ '12' ] ] ) );
		$this->assertSame( [], $this->filtered_ids( [ 'newsletter' => [ '2' ] ] ) );

		// An ID is matched as text, in the form the meta is saved in.
		$on_tag = $this->create_newsletter_reader( 'OnTag', [ 'tag-12-a.b/c' ] );
		$this->create_newsletter_reader( 'OnNearMissTag', [ 'tag-12-aXb/c' ] );
		$this->assertSame( [ $on_tag ], $this->filtered_ids( [ 'newsletter' => [ 'tag-12-a.b/c' ] ] ) );
	}

	/**
	 * The Newsletters filter narrows with the others: a reader must match it and
	 * the Plan status filter.
	 */
	public function test_newsletter_filter_narrows_with_the_status_filter() {
		$this->login_admin();
		$daily = $this->create_newsletter_list( 'Daily Brief' );

		$active_on_daily = $this->create_newsletter_reader( 'ActiveOnDaily', [ $daily ] );
		$active_on_none  = $this->create_newsletter_reader( 'ActiveOnNone', [] );
		$this->create_newsletter_reader( 'FreeOnDaily', [ $daily ] );
		$this->create_individual_subscription( $active_on_daily );
		$this->create_individual_subscription( $active_on_none );

		$this->assertSame(
			[ $active_on_daily ],
			$this->filtered_ids(
				[
					'status'     => [ 'active' ],
					'newsletter' => [ $daily ],
				]
			)
		);
		$this->assertSame(
			[ $active_on_none ],
			$this->filtered_ids(
				[
					'status'     => [ 'active' ],
					'newsletter' => [ Subscribers_Wizard::NO_NEWSLETTERS ],
				]
			)
		);
	}

	/**
	 * The screen's filter options are the site's subscription lists by title.
	 */
	public function test_script_data_lists_the_newsletter_filter_options() {
		$this->login_admin();
		$daily  = $this->create_newsletter_list( 'Daily Brief' );
		$weekly = $this->create_newsletter_list( 'Weekend Read' );

		$options = ( new Subscribers_Wizard() )->get_script_data()['newsletterLists'];

		$this->assertEqualsCanonicalizing(
			[
				[
					'id'    => $daily,
					'title' => 'Daily Brief',
				],
				[
					'id'    => $weekly,
					'title' => 'Weekend Read',
				],
			],
			$options
		);
	}

	/**
	 * Last seen reports the reader's `last_active` record — the value reader
	 * activation stamps on every page view, and the same one the ESP sync publishes
	 * as `Last_Active`, so this column and the publisher's ESP agree about a reader.
	 *
	 * Reader-data timestamps are JavaScript **milliseconds**. Reading one as a Unix
	 * timestamp doesn't fail loudly — it silently dates every active reader to the
	 * year 57000 — so the conversion is the thing worth pinning here.
	 */
	public function test_last_seen_reads_the_readers_last_active_record() {
		$this->login_admin();
		$active_reader  = $this->create_reader( 'Active' );
		$dormant_reader = $this->create_reader( 'Dormant' );
		$garbled_reader = $this->create_reader( 'Garbled' );
		\Newspack\Reader_Data::update_item( $active_reader, 'last_active', (string) ( strtotime( '2025-11-20 17:30:00' ) * 1000 ) );
		// last_active is client-written (it is not a read-only key), so a junk value
		// has to read as unknown rather than as 1970.
		\Newspack\Reader_Data::update_item( $garbled_reader, 'last_active', 'not-a-timestamp' );

		$last_seen_by_id = array_column( $this->dispatch()->get_data()['items'], 'lastSeen', 'id' );

		$this->assertSame( '2025-11-20', $last_seen_by_id[ $active_reader ] );
		$this->assertNull( $last_seen_by_id[ $dormant_reader ], 'A reader the site holds no activity record for reads as unknown, not as a guessed date.' );
		$this->assertNull( $last_seen_by_id[ $garbled_reader ] );
	}

	/**
	 * A last-seen record ahead of the site's own clock is not taken at face value.
	 *
	 * The browser writes this value from its own clock and the client store keeps
	 * the larger of the stored and local values, so a device running fast writes a
	 * timestamp nothing can lower again: without a server-side line, one visit from
	 * a misconfigured device parks the reader in the future for good. Ordinary skew
	 * still reads as now, so a clock a minute fast doesn't blank the column.
	 */
	public function test_last_seen_does_not_trust_a_clock_ahead_of_the_site() {
		$this->login_admin();
		$skewed_reader = $this->create_reader( 'Skewed' );
		$future_reader = $this->create_reader( 'Future' );
		\Newspack\Reader_Data::update_item( $skewed_reader, 'last_active', (string) ( ( time() + MINUTE_IN_SECONDS ) * 1000 ) );
		\Newspack\Reader_Data::update_item( $future_reader, 'last_active', (string) ( strtotime( '+3 years' ) * 1000 ) );

		$last_seen_by_id = array_column( $this->dispatch()->get_data()['items'], 'lastSeen', 'id' );

		$this->assertSame( wp_date( 'Y-m-d' ), $last_seen_by_id[ $skewed_reader ], 'A slightly fast clock reads as now, not as tomorrow.' );
		$this->assertNull( $last_seen_by_id[ $future_reader ], 'A record years ahead describes the device clock, not the reader, so it reads as unknown.' );
	}

	/**
	 * Last seen is the calendar day in the PUBLISHER'S timezone, not UTC.
	 *
	 * It sits in the same row as Member since and Last payment, which are localized,
	 * so formatting this one in UTC puts an evening visit on a negative-offset site
	 * a day ahead of the others — the admin looking at the screen that evening reads
	 * tomorrow's date, and the relative subtitle the list renders from it says the
	 * reader was last seen "in 4 hours".
	 *
	 * The default-timezone test above cannot see this: with the site on UTC both
	 * formattings agree, so it passes either way.
	 */
	public function test_last_seen_is_the_publishers_calendar_day_not_utc() {
		update_option( 'timezone_string', 'America/New_York' );
		$this->login_admin();
		$reader = $this->create_reader( 'Evening' );
		// 20:00 on Nov 20 in New York is already Nov 21 in UTC.
		\Newspack\Reader_Data::update_item( $reader, 'last_active', (string) ( strtotime( '2025-11-21 01:00:00 UTC' ) * 1000 ) );

		$last_seen_by_id = array_column( $this->dispatch()->get_data()['items'], 'lastSeen', 'id' );

		$this->assertSame(
			'2025-11-20',
			$last_seen_by_id[ $reader ],
			'An 8pm visit in the site timezone is reported as that day, not as the next day in UTC.'
		);
	}

	/**
	 * Hydrating a full page costs the same number of database queries as hydrating
	 * a single row, and resolves the shared newsletter-list registry once for the
	 * whole page rather than once per reader.
	 *
	 * This is the guard that keeps the list usable on a real reader base, and it
	 * takes both assertions to hold the line. The query count catches a lookup
	 * that genuinely re-queries per row; the registry-call count catches a per-row
	 * lookup that an in-request cache happens to absorb today but that still
	 * rebuilds the whole index 50 times, and would go back to being a query per
	 * row the moment that caching changed.
	 *
	 * The fixture gives every reader newsletters, tags and a session, so all three
	 * of the lookups this slice added are exercised.
	 */
	public function test_a_full_page_costs_no_more_queries_than_a_single_row() {
		global $newsletter_lists_query_count;
		$this->login_admin();
		$list_id = $this->create_newsletter_list( 'Daily Brief' );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->create_hydrated_reader( 'Crowd' . $i, $list_id );
		}

		// Patches::prevent_accidental_page_deletion() runs on every meta capability
		// check and looks its first argument up as a post, so each row's
		// get_edit_user_link() spends a post query on a user ID. That per-row cost
		// is the guard's own and predates this endpoint; #964 restores its early
		// bail. Detach it for the measurement so this test keeps measuring the
		// hydration it is about.
		remove_filter( 'map_meta_cap', [ \Newspack\Patches::class, 'prevent_accidental_page_deletion' ], 10 );

		// One fixture, two page sizes, so the only thing that differs between the
		// measurements is how many rows get hydrated.
		$single_row_cost = $this->measure_query_cost( [ 'per_page' => 1 ] );
		$full_page_cost  = $this->measure_query_cost( [ 'per_page' => 50 ] );

		$newsletter_lists_query_count = 0;
		$full_page                    = $this->dispatch( [ 'per_page' => 50 ] )->get_data();

		$this->assertCount( 50, $full_page['items'], 'The measured page really is 50 rows.' );
		$this->assertSame( [ 'Daily Brief' ], array_column( $full_page['items'][0]['newsletters'], 'title' ), 'The page really is hydrating the batched columns.' );
		$this->assertSame(
			$single_row_cost,
			$full_page_cost,
			'Hydrating 50 rows must not cost more queries than hydrating 1 for the columns this measures — a per-row lookup crept in. Subscription hydration is an in-memory mock here and contributes nothing to either side.'
		);
		$this->assertSame(
			1,
			$newsletter_lists_query_count,
			'The newsletter list registry must be resolved once per request, not once per row.'
		);
	}

	/**
	 * A non-admin reader is refused.
	 */
	public function test_forbidden_for_non_admin() {
		wp_set_current_user( $this->create_reader( 'Nope', 'subscriber' ) );
		$response = $this->dispatch();
		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * The avatars endpoint enforces the same manage_options gate as the list
	 * endpoints.
	 */
	public function test_avatars_forbidden_for_non_admin() {
		wp_set_current_user( $this->create_reader( 'NopeAvatar', 'subscriber' ) );
		$request = new WP_REST_Request( 'POST', '/newspack/v1/wizard/newspack-subscribers/avatars' );
		$request->set_param( 'emails', [ 'reader@test.com' ] );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}
}
