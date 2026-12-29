<?php
/**
 * Tests for Group_Subscription_Settings.
 *
 * @package Newspack\Tests
 * @group WooCommerce_Subscriptions_Integration
 */

use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Invite;
use Newspack\Group_Subscription_Seats;
use Newspack\Group_Subscription_Settings;

/**
 * Test Group_Subscription_Settings.
 *
 * @group WooCommerce_Subscriptions_Integration
 */
class Test_Group_Subscription_Settings extends WP_UnitTestCase {

	/**
	 * Set up test fixtures.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		// Include WC mocks.
		require_once dirname( __DIR__, 4 ) . '/mocks/wc-mocks.php';
	}

	/**
	 * Set up: reset subscriptions and products databases.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		wc_mocks_reset_meta_box_errors();
		Group_Subscription::reset_cache();
	}

	/**
	 * Tear down: reset subscriptions and products databases.
	 */
	public function tear_down() {
		global $subscriptions_database, $products_database;
		$subscriptions_database = [];
		$products_database      = [];
		wc_mocks_reset_meta_box_errors();
		Group_Subscription::reset_cache();
		parent::tear_down();
	}

	/**
	 * Build a subscription linked to a product, optionally setting group subscription
	 * meta on either side and arbitrary subscription data.
	 *
	 * Meta keys are passed without the GROUP_SUBSCRIPTION_META_PREFIX; the helper
	 * applies the prefix.
	 *
	 * @param array $product_meta      Map of meta key => value to set on the product.
	 * @param array $subscription_meta Map of meta key => value to set on the subscription.
	 * @param array $subscription_args Extra arguments merged into the subscription data
	 *                                 (e.g. billing_first_name, billing_last_name).
	 * @param array $product_args      Extra arguments merged into the mock product data
	 *                                 (e.g. name).
	 *
	 * @return WC_Subscription
	 */
	private function make_subscription_with_product( $product_meta = [], $subscription_meta = [], $subscription_args = [], $product_args = [] ) {
		$product_id            = 123;
		$prefixed_product_meta = [];
		foreach ( $product_meta as $key => $value ) {
			$prefixed_product_meta[ Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . $key ] = $value;
		}
		wc_create_mock_product(
			array_merge(
				[
					'id'   => $product_id,
					'meta' => $prefixed_product_meta,
				],
				$product_args
			)
		);

		$subscription = wcs_create_subscription(
			array_merge(
				[
					'customer_id'    => 1,
					'status'         => 'active',
					'billing_period' => 'month',
					'items'          => [
						new WC_Order_Item_Product( [ 'product_id' => $product_id ] ),
					],
				],
				$subscription_args
			)
		);

		foreach ( $subscription_meta as $key => $value ) {
			$subscription->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . $key, $value );
		}

		return $subscription;
	}

	/*
	 * --- Turning groups on or off ---
	 */

	/**
	 * Settings saves, as [ group on before, settings saved, whether its members are announced ].
	 *
	 * @return array[]
	 */
	public function data_group_setting_saves() {
		return [
			'turned off'    => [ 'yes', [ 'enabled' => false ], true ],
			'turned on'     => [ 'no', [ 'enabled' => true ], true ],
			'limit changed' => [ 'yes', [ 'limit' => 5 ], false ],
		];
	}

	/**
	 * Turning a group on or off announces its members, read from the group itself
	 * since a group that is off lists none, and says it was a toggle. Other settings
	 * announce no one.
	 *
	 * @dataProvider data_group_setting_saves
	 *
	 * @param string $enabled   The group's setting before the save.
	 * @param array  $settings  Settings saved.
	 * @param bool   $announced Whether the members are announced.
	 */
	public function test_group_toggle_announces_its_members( $enabled, $settings, $announced ) {
		$subscription = $this->make_subscription_with_product( [], [ 'enabled' => $enabled ] );
		$member_id    = self::factory()->user->create();
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
		$calls = [];
		add_action(
			'newspack_subscription_readers_changed',
			function ( $user_ids, $announced_subscription, $is_group_toggle = null ) use ( &$calls ) {
				$calls[] = [ $user_ids, $is_group_toggle ];
			},
			10,
			3
		);

		Group_Subscription_Settings::update_subscription_settings( $subscription, $settings );

		$this->assertSame( $announced ? [ [ [ $member_id ], true ] ] : [], $calls );
	}

	/**
	 * Post meta writes, as [ post type, meta key suffix, write, whether recorded ].
	 *
	 * @return array[]
	 */
	public function data_product_meta_writes() {
		return [
			'toggle added on variation'   => [ 'product_variation', 'enabled', 'add', true ],
			'toggle changed'              => [ 'product', 'enabled', 'update', true ],
			'toggle removed'              => [ 'product', 'enabled', 'delete', true ],
			'toggle saved unchanged'      => [ 'product', 'enabled', 'same', false ],
			'other product meta'          => [ 'product', 'limit', 'update', false ],
			'subscription stored as post' => [ 'shop_subscription', 'enabled', 'add', false ],
		];
	}

	/**
	 * A write to a product's group toggle is recorded site-wide, because the groups
	 * that inherit it turn on or off with no event naming them. Other writes are not.
	 *
	 * @dataProvider data_product_meta_writes
	 *
	 * @param string $post_type Post type written to.
	 * @param string $key       Meta key, without the group prefix.
	 * @param string $write     How the meta is written.
	 * @param bool   $recorded  Whether the write is recorded.
	 */
	public function test_product_toggle_write_is_recorded( $post_type, $key, $write, $recorded ) {
		$post_id  = self::factory()->post->create( [ 'post_type' => $post_type ] );
		$meta_key = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . $key;
		if ( 'add' !== $write ) {
			add_post_meta( $post_id, $meta_key, 'yes' );
		}
		update_option( Group_Subscription_Settings::PRODUCTS_CHANGED_AT_OPTION, 0 );

		match ( $write ) {
			'add'    => add_post_meta( $post_id, $meta_key, 'yes' ),
			'update' => update_post_meta( $post_id, $meta_key, 'no' ),
			'same'   => update_post_meta( $post_id, $meta_key, 'yes' ),
			'delete' => delete_post_meta( $post_id, $meta_key ),
		};

		$this->assertSame( $recorded, Group_Subscription_Settings::get_products_changed_at() > 0 );
	}

	/*
	 * --- 'limit' setting ---
	 */

	/**
	 * When a subscription has no limit override, the inherited product limit applies.
	 */
	public function test_inherits_product_limit_when_subscription_override_unset() {
		$subscription = $this->make_subscription_with_product(
			[
				'enabled' => 'yes',
				'limit'   => '10',
			]
		);

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertSame( 10, $settings['limit'], 'Limit should be inherited from the product when no subscription override is set.' );
	}

	/**
	 * A subscription limit override of 0 takes precedence over a non-zero product limit.
	 */
	public function test_zero_subscription_limit_overrides_product_limit() {
		$subscription = $this->make_subscription_with_product(
			[
				'enabled' => 'yes',
				'limit'   => '10',
			],
			[ 'limit' => '0' ] // String, as stored by WooCommerce meta.
		);

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertSame( 0, $settings['limit'], 'A subscription limit of 0 should override the product limit of 10.' );
	}

	/**
	 * A non-zero subscription limit override takes precedence over the product limit.
	 */
	public function test_nonzero_subscription_limit_overrides_product_limit() {
		$subscription = $this->make_subscription_with_product(
			[
				'enabled' => 'yes',
				'limit'   => '10',
			],
			[ 'limit' => '5' ]
		);

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertSame( 5, $settings['limit'], 'A subscription limit of 5 should override the product limit of 10.' );
	}

	/*
	 * --- 'enabled' setting ---
	 */

	/**
	 * When a subscription has no enabled override, the inherited product value applies.
	 */
	public function test_inherits_product_enabled_when_subscription_override_unset() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertTrue( $settings['enabled'], 'Enabled should be inherited from the product when no subscription override is set.' );
	}

	/**
	 * A subscription enabled override of 'no' takes precedence over a product 'yes'.
	 */
	public function test_no_subscription_enabled_overrides_product_yes() {
		$subscription = $this->make_subscription_with_product(
			[ 'enabled' => 'yes' ],
			[ 'enabled' => 'no' ]
		);

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertFalse( $settings['enabled'], 'A subscription enabled value of "no" should override the product value of "yes".' );
	}

	/**
	 * A subscription enabled override of 'yes' takes effect when the product has no value set.
	 */
	public function test_yes_subscription_enabled_overrides_product_unset() {
		$subscription = $this->make_subscription_with_product(
			[],
			[ 'enabled' => 'yes' ]
		);

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertTrue( $settings['enabled'], 'A subscription enabled value of "yes" should take effect when the product has no value set.' );
	}

	/*
	 * --- 'name' setting ---
	 */

	/**
	 * An explicit subscription name meta value is used as the group name.
	 */
	public function test_explicit_subscription_name_meta_wins() {
		$subscription = $this->make_subscription_with_product(
			[ 'enabled' => 'yes' ],
			[ 'name' => 'My Custom Group' ],
			[
				'billing_first_name' => 'Jane',
				'billing_last_name'  => 'Doe',
			]
		);

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertSame( 'My Custom Group', $settings['name'], 'Explicit subscription name meta should be used as the group name even when an owner name is available.' );
	}

	/**
	 * Without an explicit name, the group name falls back to the product name.
	 */
	public function test_name_falls_back_to_product_name() {
		$subscription = $this->make_subscription_with_product(
			[ 'enabled' => 'yes' ],
			[],
			[],
			[ 'name' => 'Daily Reader' ]
		);

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertSame( 'Daily Reader', $settings['name'], 'When no name meta is set, the group name should fall back to the product name.' );
	}

	/**
	 * Without an explicit name or a product name, the group name falls back to the publisher singular group label.
	 */
	public function test_name_falls_back_to_singular_group_label() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertSame( Group_Subscription::get_label( 'singular' ), $settings['name'], 'When neither name meta nor a product name is set, the group name should fall back to the publisher singular group label.' );
	}

	/*
	 * --- metabox registration (HPOS vs legacy CPT) ---
	 */

	/**
	 * Register the metabox via the handler and report whether it landed.
	 *
	 * @param mixed $hook_arg The second `add_meta_boxes` argument (WP_Post on the classic
	 *                        editor, WC_Subscription under HPOS).
	 * @return bool Whether the group subscription metabox was registered.
	 */
	private function register_metabox_returns_registered( $hook_arg ) {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		global $wp_meta_boxes;
		$original_meta_boxes = $wp_meta_boxes;
		$wp_meta_boxes       = [];
		Group_Subscription_Settings::add_group_subscription_meta_box( 'shop_subscription', $hook_arg );
		$registered    = isset( $wp_meta_boxes['shop_subscription']['normal']['high']['newspack-group-subscription'] );
		$wp_meta_boxes = $original_meta_boxes;
		return $registered;
	}

	/**
	 * On the legacy (non-HPOS) order editor WP core passes a WP_Post as the second
	 * `add_meta_boxes` argument. The metabox must still register for subscriptions.
	 */
	public function test_metabox_registers_on_legacy_cpt_editor() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );
		$post         = new WP_Post(
			(object) [
				'ID'        => $subscription->get_id(),
				'post_type' => 'shop_subscription',
			]
		);

		$this->assertTrue(
			$this->register_metabox_returns_registered( $post ),
			'Group subscription metabox should register on the legacy CPT editor (WP_Post hook argument).'
		);
	}

	/**
	 * Under HPOS the second `add_meta_boxes` argument is the WC_Subscription object.
	 */
	public function test_metabox_registers_on_hpos_editor() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );

		$this->assertTrue(
			$this->register_metabox_returns_registered( $subscription ),
			'Group subscription metabox should register under HPOS (WC_Subscription hook argument).'
		);
	}

	/**
	 * A post that is not a subscription must never get the metabox, in either mode.
	 */
	public function test_metabox_not_registered_for_non_subscription_post() {
		$this->make_subscription_with_product( [ 'enabled' => 'yes' ] );
		$not_a_subscription = new WP_Post(
			(object) [
				'ID'        => 999999,
				'post_type' => 'shop_order',
			]
		);

		$this->assertFalse(
			$this->register_metabox_returns_registered( $not_a_subscription ),
			'Metabox must not register for a post that is not a subscription.'
		);
	}

	/**
	 * Under HPOS a subscription's ID lives in a separate space from wp_posts and can coincide
	 * with an ordinary post/product ID. Editing that unrelated post must NOT resolve to the
	 * subscription or register the metabox on the wrong screen.
	 */
	public function test_metabox_not_registered_for_non_subscription_post_with_colliding_id() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );
		// A product whose ID happens to match the subscription's ID (the HPOS collision case).
		$colliding_product = new WP_Post(
			(object) [
				'ID'        => $subscription->get_id(),
				'post_type' => 'product',
			]
		);

		$this->assertFalse(
			$this->register_metabox_returns_registered( $colliding_product ),
			'Metabox must not register on a non-subscription post even when its ID collides with a subscription ID.'
		);
	}

	/**
	 * Run the meta-box save handler with a simulated $_POST payload.
	 *
	 * @param WC_Subscription $subscription The subscription being saved.
	 * @param array           $post         POST fields (the save nonce is added automatically).
	 */
	private function run_meta_box_save( $subscription, array $post ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Test helper seeds $_POST to exercise the save handlers, which verify the nonce themselves.
		$prev_post = $_POST;
		$_POST     = array_merge(
			[ 'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ) ],
			$post
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		// Fire the hook rather than calling one handler, because the save is split
		// across three priorities and the split is the point (see
		// save_group_subscription_seats() and save_seat_taken_for_owner()). Anything a test registers on the hook to
		// stand in for WooCommerce then runs in its real relative order.
		do_action( 'woocommerce_process_shop_order_meta', $subscription->get_id(), $subscription );
		$_POST = $prev_post;
	}

	/**
	 * A manually-created subscription whose product enables
	 * groups must keep inheriting when the meta box was rendered unchecked (no product
	 * linked yet) and the admin never touched the control. Saving must not write a
	 * spurious `enabled = 'no'` override.
	 */
	public function test_save_keeps_inheritance_when_unchecked_box_matches_baseline() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );
		$prefix       = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		// Meta box rendered unchecked (baseline 'no'); admin submits without toggling it.
		$this->run_meta_box_save(
			$subscription,
			[ $prefix . 'enabled_baseline' => 'no' ]
		);

		$this->assertSame( '', $subscription->get_meta( $prefix . 'enabled', true ), 'No own enabled override should be written when the unchecked box matches its rendered baseline.' );
		$this->assertTrue( Group_Subscription_Settings::get_subscription_settings( $subscription )['enabled'], 'The subscription should still inherit enabled=true from the product.' );
	}

	/**
	 * Intentional opt-out is preserved: unchecking a box that was rendered checked
	 * writes the explicit `enabled = 'no'` override.
	 */
	public function test_save_writes_override_when_unchecking_rendered_checked_box() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );
		$prefix       = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		// Meta box rendered checked (baseline 'yes'); admin unchecks it (no 'enabled' key posted).
		$this->run_meta_box_save(
			$subscription,
			[ $prefix . 'enabled_baseline' => 'yes' ]
		);

		$this->assertSame( 'no', $subscription->get_meta( $prefix . 'enabled', true ), 'An explicit no override should be written when the admin unchecks a rendered-checked box.' );
		$this->assertFalse( Group_Subscription_Settings::get_subscription_settings( $subscription )['enabled'], 'The subscription should be disabled by the explicit override.' );
	}

	/**
	 * An unchanged limit (submitted value equals the rendered baseline) writes no override.
	 */
	public function test_save_does_not_override_limit_when_unchanged_from_baseline() {
		$subscription = $this->make_subscription_with_product(
			[
				'enabled' => 'yes',
				'limit'   => '10',
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'limit'            => '10',
				$prefix . 'limit_baseline'   => '10',
			]
		);

		$this->assertSame( '', $subscription->get_meta( $prefix . 'limit', true ), 'No own limit override should be written when the submitted limit matches its baseline.' );
		$this->assertSame( 10, Group_Subscription_Settings::get_subscription_settings( $subscription )['limit'], 'The subscription should still inherit the product limit.' );
	}

	/**
	 * A changed limit (submitted value differs from the rendered baseline) writes the override.
	 */
	public function test_save_writes_limit_override_when_changed_from_baseline() {
		$subscription = $this->make_subscription_with_product(
			[
				'enabled' => 'yes',
				'limit'   => '10',
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'limit'            => '5',
				$prefix . 'limit_baseline'   => '10',
			]
		);

		$this->assertSame( 5, Group_Subscription_Settings::get_subscription_settings( $subscription )['limit'], 'A changed limit should override the inherited product limit.' );
	}

	/**
	 * An unchanged name (submitted value equals the rendered baseline) writes no override.
	 */
	public function test_save_does_not_override_name_when_unchanged_from_baseline() {
		$subscription = $this->make_subscription_with_product(
			[ 'enabled' => 'yes' ],
			[],
			[],
			[ 'name' => 'Daily Reader' ]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'name'             => 'Daily Reader',
				$prefix . 'name_baseline'    => 'Daily Reader',
			]
		);

		$this->assertSame( '', $subscription->get_meta( $prefix . 'name', true ), 'No own name override should be written when the submitted name matches its baseline.' );
		$this->assertSame( 'Daily Reader', Group_Subscription_Settings::get_subscription_settings( $subscription )['name'], 'The subscription should still inherit the product name.' );
	}

	/**
	 * A changed name (submitted value differs from the rendered baseline) writes the override.
	 */
	public function test_save_writes_name_override_when_changed_from_baseline() {
		$subscription = $this->make_subscription_with_product(
			[ 'enabled' => 'yes' ],
			[],
			[],
			[ 'name' => 'Daily Reader' ]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'name'             => 'My Custom Group',
				$prefix . 'name_baseline'    => 'Daily Reader',
			]
		);

		$this->assertSame( 'My Custom Group', Group_Subscription_Settings::get_subscription_settings( $subscription )['name'], 'A changed name should override the inherited product name.' );
	}

	/**
	 * A no-op save on a subscription that inherits group-enabled status from its
	 * product still refreshes the cached group-subscription ID set, so the new
	 * subscription appears in the admin group filters without waiting for expiry.
	 */
	public function test_save_clears_group_ids_cache_when_subscription_inherits_enabled() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );
		$prefix       = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		set_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT, [ 999 ], MINUTE_IN_SECONDS );

		$this->run_meta_box_save( $subscription, [ $prefix . 'enabled_baseline' => 'no' ] );

		$this->assertFalse( get_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT ), 'The cached group-subscription ID set should be cleared so the inheriting subscription is discoverable.' );
	}

	/**
	 * A no-op save on a non-group subscription leaves the cached group-subscription
	 * ID set intact, so unrelated subscription saves do not churn the cache.
	 */
	public function test_save_keeps_group_ids_cache_for_non_group_subscription() {
		$subscription = $this->make_subscription_with_product();
		$prefix       = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		set_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT, [ 999 ], MINUTE_IN_SECONDS );

		$this->run_meta_box_save( $subscription, [ $prefix . 'enabled_baseline' => 'no' ] );

		$this->assertSame( [ 999 ], get_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT ), 'A non-group subscription save should not bust the cache.' );
	}

	/**
	 * Checking the box on a create form whose product already makes the effective
	 * status enabled produces no meta write (the value already matches inheritance),
	 * so the cached group-subscription ID set must still be refreshed.
	 */
	public function test_save_clears_group_ids_cache_when_checked_enabled_matches_inherited() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );
		$prefix       = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		set_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT, [ 999 ], MINUTE_IN_SECONDS );

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'no',
			]
		);

		$this->assertFalse( get_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT ), 'The cache must be refreshed even when the checked value already matches the inherited state.' );
	}

	/**
	 * When a subscription that was a group subscription loses that status through its
	 * product (effective enabled goes from true to false) with the checkbox untouched,
	 * the cached group-subscription ID set must be refreshed so it drops out of filters.
	 */
	public function test_save_clears_group_ids_cache_when_inherited_status_turns_off() {
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ] );
		$prefix       = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		set_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT, [ 999 ], MINUTE_IN_SECONDS );

		// The product is no longer group-enabled at save time; the box rendered checked (baseline 'yes') and was left untouched.
		wc_create_mock_product(
			[
				'id'   => 123,
				'meta' => [ $prefix . 'enabled' => 'no' ],
			]
		);

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
			]
		);

		$this->assertFalse( get_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT ), 'The cache must be refreshed when inherited group status turns off.' );
	}

	/*
	 * --- pricing mode and seat bounds ---
	 */

	/**
	 * Pricing meta is read into the product settings, and a product carrying none
	 * of it is flat (per-team) with a one-seat minimum and no maximum -- which is
	 * what keeps every product that predates per-seat pricing priced as it was.
	 */
	public function test_product_settings_read_pricing_meta_and_default_to_per_team() {
		$prefix   = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$bare     = wc_create_mock_product(
			[
				'id'   => 901,
				'type' => 'subscription',
			]
		);
		$per_seat = wc_create_mock_product(
			[
				'id'   => 902,
				'type' => 'subscription',
				'meta' => [
					$prefix . 'enabled'      => 'yes',
					$prefix . 'pricing_mode' => 'per_seat',
					$prefix . 'min_seats'    => '3',
					$prefix . 'max_seats'    => '10',
				],
			]
		);

		$defaults = Group_Subscription_Settings::get_product_settings( $bare );
		$this->assertSame( Group_Subscription_Settings::PRICING_MODE_PER_TEAM, $defaults['pricing_mode'] );
		$this->assertSame( 1, $defaults['min_seats'] );
		$this->assertSame( 0, $defaults['max_seats'] );

		$settings = Group_Subscription_Settings::get_product_settings( $per_seat );
		$this->assertSame( 'per_seat', $settings['pricing_mode'] );
		$this->assertSame( 3, $settings['min_seats'] );
		$this->assertSame( 10, $settings['max_seats'] );
		$this->assertTrue( Group_Subscription_Settings::is_per_seat( $per_seat ) );
	}

	/**
	 * A per-seat subscription's capacity is the purchased seat count -- the line
	 * item quantity -- and neither the product's limit meta nor a subscription-level
	 * override displaces it.
	 */
	public function test_per_seat_subscription_capacity_is_line_item_quantity() {
		$subscription = $this->make_subscription_with_product(
			[
				'enabled'      => 'yes',
				'pricing_mode' => 'per_seat',
				'limit'        => '50', // Ignored in per-seat mode.
			],
			[ 'limit' => 9 ], // The subscription-level override is ignored too.
			[
				'items' => [
					new WC_Order_Item_Product(
						[
							'id'         => 9031,
							'product_id' => 123,
							'quantity'   => 6,
						]
					),
				],
			]
		);

		$settings = Group_Subscription_Settings::get_subscription_settings( $subscription );

		$this->assertSame( 6, $settings['limit'], 'Per-seat limit should equal the purchased seat count (the line item quantity).' );
		$this->assertSame( 6, Group_Subscription::get_member_capacity( $subscription ), 'Per-seat member capacity should equal the line item quantity.' );
		$this->assertSame( 'per_seat', $settings['pricing_mode'] );
	}

	/*
	 * --- product editor pricing options ---
	 */

	/**
	 * The product editor's pricing options include the mode select (with a
	 * per-seat choice) and the seat-bound number fields, and the existing
	 * member-limit field is scoped to per-team mode.
	 */
	public function test_pricing_options_include_mode_and_seat_bounds() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}

		$options = Group_Subscription_Settings::add_custom_product_pricing_options( [] );

		$this->assertSame( 'select', $options['newspack_group_subscription_pricing_mode']['type'] );
		$this->assertArrayHasKey( 'per_seat', $options['newspack_group_subscription_pricing_mode']['options'] );
		$this->assertSame( 'number', $options['newspack_group_subscription_min_seats']['type'] );
		$this->assertStringContainsString( 'show_if_newspack_group_subscription_per_seat', $options['newspack_group_subscription_max_seats']['wrapper_class'] );
		$this->assertStringContainsString( 'show_if_newspack_group_subscription_per_team', $options['newspack_group_subscription_limit']['wrapper_class'] );
	}

	/**
	 * A per-seat group saved before groups needed two seats keeps the seat minimum it sells
	 * at. The editor shows a stored 1 as 1, and a stored 0, which has always sold from one
	 * seat, as 1, with the field's minimum lowered to match so the form still submits.
	 */
	public function test_existing_seat_minimum_below_two_renders_as_stored() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		$meta_key = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'min_seats';

		$product_id = self::factory()->post->create();
		update_post_meta( $product_id, $meta_key, 1 );
		wc_create_mock_product(
			[
				'id'   => $product_id,
				'type' => 'subscription',
				'meta' => $this->per_seat_group_meta( [ $meta_key => 1 ] ),
			]
		);
		$GLOBALS['post'] = get_post( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		ob_start();
		\Newspack\WooCommerce_Products::show_custom_product_pricing_options( [] );
		$product_form = ob_get_clean();

		$variation_id = 9001;
		wc_create_mock_product(
			[
				'id'   => $variation_id,
				'type' => 'subscription_variation',
				'meta' => $this->per_seat_group_meta( [ $meta_key => 0 ] ),
			]
		);
		ob_start();
		\Newspack\WooCommerce_Products::show_custom_variation_pricing_options( 2, [ $meta_key => [ '0' ] ], (object) [ 'ID' => $variation_id ] );
		$variation_form = ob_get_clean();
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertStringContainsString( 'name="' . $meta_key . '" value="1" step="1" min="1"', $product_form, 'A per-seat group with a stored 1 should keep showing a seat minimum of 1.' );
		$this->assertStringContainsString( 'name="' . $meta_key . '[2]" value="1" step="1" min="1"', $variation_form, 'A per-seat variation with a stored 0 should show the one seat it sells from.' );
	}

	/**
	 * A subscription product that isn't a per-seat group also stores a seat minimum of 1,
	 * from every save before groups needed two seats. It sells no seats, so nothing holds it:
	 * the editor shows 2, and turning groups and per-seat pricing on saves 2.
	 */
	public function test_seat_minimum_of_one_on_a_product_without_seats_moves_to_two() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		$prefix   = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$meta_key = $prefix . 'min_seats';

		$product_id = self::factory()->post->create();
		update_post_meta( $product_id, $meta_key, 1 );
		$product = wc_create_mock_product(
			[
				'id'   => $product_id,
				'type' => 'subscription',
				'meta' => [ $meta_key => 1 ],
			]
		);
		$GLOBALS['post'] = get_post( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		ob_start();
		\Newspack\WooCommerce_Products::show_custom_product_pricing_options( [] );
		$product_form = ob_get_clean();
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$variation = wc_create_mock_product(
			[
				'id'   => 9007,
				'type' => 'subscription_variation',
				'meta' => [ $meta_key => 1 ],
			]
		);
		ob_start();
		\Newspack\WooCommerce_Products::show_custom_variation_pricing_options( 3, [ $meta_key => [ '1' ] ], (object) [ 'ID' => 9007 ] );
		$variation_form = ob_get_clean();

		$this->assertStringContainsString( 'name="' . $meta_key . '" value="2" step="1" min="2"', $product_form );
		$this->assertStringContainsString( 'name="' . $meta_key . '[3]" value="2" step="1" min="2"', $variation_form );

		$_POST = [
			'product-type'           => 'subscription',
			$prefix . 'enabled'      => 'yes',
			$prefix . 'pricing_mode' => Group_Subscription_Settings::PRICING_MODE_PER_SEAT,
			$meta_key                => '1',
		];
		\Newspack\WooCommerce_Products::save_custom_product_options( $product->get_id() );
		$_POST = [
			$prefix . 'enabled'      => [ 3 => 'yes' ],
			$prefix . 'pricing_mode' => [ 3 => Group_Subscription_Settings::PRICING_MODE_PER_SEAT ],
			$meta_key                => [ 3 => '1' ],
		];
		\Newspack\WooCommerce_Products::save_custom_variation_options( $variation, 3 );
		$_POST = [];

		$this->assertSame( 2, $product->get_meta( $meta_key ), 'Turning groups on saves the minimum of 2.' );
		$this->assertSame( 2, $variation->get_meta( $meta_key ), 'Turning groups on for a variation saves the minimum of 2.' );
	}

	/**
	 * One save can change the seat count and the owner's seat together, in either
	 * direction: a seat added is free for the owner, and the owner's freed seat lets the
	 * count go down.
	 */
	public function test_owner_seat_and_seat_count_change_in_one_save() {
		$prefix       = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$subscription = $this->make_per_seat_subscription(
			9900,
			[
				'quantity' => 3,
				'subtotal' => 30,
				'total'    => 30,
				'members'  => 2,
			]
		);
		$owner_id     = (int) $subscription->get_user_id();

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'             => 'yes',
				$prefix . 'enabled_baseline'    => 'yes',
				$prefix . 'seats'               => '2',
				$prefix . 'seats_baseline'      => '3',
				$prefix . 'owner_seat_baseline' => 'yes',
			]
		);
		$this->assertTrue( Group_Subscription::is_seatless_owner( $owner_id, $subscription ) );
		$this->assertSame( 2, Group_Subscription::get_member_capacity( $subscription ) );

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'             => 'yes',
				$prefix . 'enabled_baseline'    => 'yes',
				$prefix . 'seats'               => '3',
				$prefix . 'seats_baseline'      => '2',
				$prefix . 'owner_seat'          => 'yes',
				$prefix . 'owner_seat_baseline' => 'no',
			]
		);
		$this->assertFalse( Group_Subscription::is_seatless_owner( $owner_id, $subscription ) );
		$this->assertSame( 3, Group_Subscription::get_member_count( $subscription ) );
	}

	/**
	 * Turning the group off leaves no seat to set, so a seat box changed in the same save
	 * is ignored rather than reported as an error.
	 */
	public function test_owner_seat_change_is_ignored_when_the_same_save_turns_the_group_off() {
		$prefix       = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$subscription = $this->make_per_seat_subscription( 9901, [ 'quantity' => 3 ] );
		wc_mocks_reset_meta_box_errors();

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled_baseline'    => 'yes',
				$prefix . 'owner_seat_baseline' => 'yes',
			]
		);

		$this->assertFalse( Group_Subscription::is_group( $subscription ) );
		$this->assertSame( [], $GLOBALS['wc_mock_meta_box_errors'] );
	}

	/**
	 * Meta for a product stored as a per-seat group, plus any extra meta.
	 *
	 * @param array $meta Extra meta.
	 *
	 * @return array
	 */
	private function per_seat_group_meta( array $meta = [] ): array {
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		return array_merge(
			[
				$prefix . 'enabled'      => 'yes',
				$prefix . 'pricing_mode' => Group_Subscription_Settings::PRICING_MODE_PER_SEAT,
			],
			$meta
		);
	}

	/**
	 * Saving an existing product with its seat minimum of 1 left as it is keeps 1, so an
	 * unrelated edit never changes what buyers can purchase. A new value has to meet the
	 * current minimum of 2.
	 */
	public function test_existing_seat_minimum_of_one_survives_a_save() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		$meta_key = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'min_seats';

		$legacy    = wc_create_mock_product(
			[
				'id'   => 9004,
				'type' => 'subscription',
				'meta' => $this->per_seat_group_meta( [ $meta_key => 1 ] ),
			]
		);
		$variation = wc_create_mock_product(
			[
				'id'   => 9005,
				'type' => 'subscription_variation',
				'meta' => $this->per_seat_group_meta( [ $meta_key => 1 ] ),
			]
		);
		$raised    = wc_create_mock_product(
			[
				'id'   => 9006,
				'type' => 'subscription',
				'meta' => $this->per_seat_group_meta( [ $meta_key => 3 ] ),
			]
		);

		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$_POST  = [
			'product-type'           => 'subscription',
			$prefix . 'enabled'      => 'yes',
			$prefix . 'pricing_mode' => Group_Subscription_Settings::PRICING_MODE_PER_SEAT,
			$meta_key                => '1',
		];
		\Newspack\WooCommerce_Products::save_custom_product_options( $legacy->get_id() );
		\Newspack\WooCommerce_Products::save_custom_product_options( $raised->get_id() );
		$_POST = [
			$prefix . 'enabled'      => [ 2 => 'yes' ],
			$prefix . 'pricing_mode' => [ 2 => Group_Subscription_Settings::PRICING_MODE_PER_SEAT ],
			$meta_key                => [ 2 => '1' ],
		];
		\Newspack\WooCommerce_Products::save_custom_variation_options( $variation, 2 );
		$_POST = [];

		$this->assertSame( 1, $legacy->get_meta( $meta_key ), 'A product left at its stored minimum of 1 should keep it.' );
		$this->assertSame( 1, $variation->get_meta( $meta_key ), 'A variation left at its stored minimum of 1 should keep it.' );
		$this->assertSame( 2, $raised->get_meta( $meta_key ), 'A product can not be lowered below the minimum of 2.' );
		$this->assertSame( 1, Group_Subscription_Settings::get_product_settings( $legacy )['min_seats'], 'The product still sells from one seat.' );
	}

	/**
	 * A new product's seat minimum defaults to 2, the fewest seats a group can have, so a blank
	 * field saves 2.
	 */
	public function test_blank_seat_minimum_saves_at_floor() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		$meta_key = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'min_seats';

		$product   = wc_create_mock_product(
			[
				'id'   => 9002,
				'type' => 'subscription',
			]
		);
		$variation = wc_create_mock_product(
			[
				'id'   => 9003,
				'type' => 'subscription_variation',
			]
		);

		$_POST = [
			'product-type' => 'subscription',
			$meta_key      => '',
		];
		\Newspack\WooCommerce_Products::save_custom_product_options( $product->get_id() );
		$_POST = [ $meta_key => [ 2 => '' ] ];
		\Newspack\WooCommerce_Products::save_custom_variation_options( $variation, 2 );
		$_POST = [];

		$this->assertSame( 2, $product->get_meta( $meta_key ), 'A product saved with a blank seat minimum should store 2.' );
		$this->assertSame( 2, $variation->get_meta( $meta_key ), 'A variation saved with a blank seat minimum should store 2.' );
	}

	/**
	 * A seat minimum above the floor shows and saves unchanged. The floor exists to keep the
	 * form submittable; it must never replace a minimum a publisher chose for per-seat pricing.
	 */
	public function test_seat_minimum_above_floor_is_kept() {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		$meta_key = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'min_seats';

		$product_id = self::factory()->post->create();
		$product    = wc_create_mock_product(
			[
				'id'   => $product_id,
				'type' => 'subscription',
				'meta' => [ $meta_key => 3 ],
			]
		);
		$GLOBALS['post'] = get_post( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		ob_start();
		\Newspack\WooCommerce_Products::show_custom_product_pricing_options( [] );
		$product_form    = ob_get_clean();
		$GLOBALS['post'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$variation = wc_create_mock_product(
			[
				'id'   => 9004,
				'type' => 'subscription_variation',
			]
		);
		ob_start();
		\Newspack\WooCommerce_Products::show_custom_variation_pricing_options( 0, [ $meta_key => [ '3' ] ], (object) [ 'ID' => $variation->get_id() ] );
		$variation_form = ob_get_clean();

		$_POST = [
			'product-type' => 'subscription',
			$meta_key      => '3',
		];
		\Newspack\WooCommerce_Products::save_custom_product_options( $product_id );
		$_POST = [ $meta_key => [ 0 => '3' ] ];
		\Newspack\WooCommerce_Products::save_custom_variation_options( $variation, 0 );
		$_POST = [];

		$this->assertStringContainsString( 'name="' . $meta_key . '" value="3"', $product_form, 'A product with a seat minimum of 3 should show 3.' );
		$this->assertStringContainsString( 'name="' . $meta_key . '[0]" value="3"', $variation_form, 'A variation with a seat minimum of 3 should show 3.' );
		$this->assertSame( 3, $product->get_meta( $meta_key ), 'A product saved with a seat minimum of 3 should store 3.' );
		$this->assertSame( 3, $variation->get_meta( $meta_key ), 'A variation saved with a seat minimum of 3 should store 3.' );
	}

	/*
	 * --- admin seat override ---
	 */

	/**
	 * Build a per-seat group subscription with a priced seat line item, and
	 * optionally seed the group with members and pending invitations.
	 *
	 * Mirrors the shape the seats test class uses, kept local so the two files
	 * stay independent.
	 *
	 * @param int   $id   Subscription ID. The product and line item IDs are derived from it.
	 * @param array $args quantity, subtotal, total, members (count), pending_invites (count),
	 *                    per_seat (bool), items (raw override, e.g. [] for no line item).
	 *
	 * @return WC_Subscription
	 */
	private function make_per_seat_subscription( $id, $args = [] ) {
		$args = array_merge(
			[
				'quantity'        => 1,
				'subtotal'        => 0,
				'total'           => 0,
				'members'         => 0,
				'pending_invites' => 0,
				'per_seat'        => true,
			],
			$args
		);

		$prefix     = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$product_id = $id + 1000;
		wc_create_mock_product(
			[
				'id'   => $product_id,
				'type' => 'subscription',
				'meta' => [
					$prefix . 'enabled'      => 'yes',
					$prefix . 'pricing_mode' => $args['per_seat']
						? Group_Subscription_Settings::PRICING_MODE_PER_SEAT
						: Group_Subscription_Settings::PRICING_MODE_PER_TEAM,
					$prefix . 'limit'        => '10',
				],
			]
		);

		$invites = [];
		for ( $i = 0; $i < $args['pending_invites']; $i++ ) {
			$invites[ 'pending-' . $i ] = [
				'email'      => 'pending-' . $i . '@example.com',
				'expiration' => time() + HOUR_IN_SECONDS,
			];
		}

		$items = isset( $args['items'] ) ? $args['items'] : [
			new WC_Order_Item_Product(
				[
					'id'         => $id + 5000,
					'product_id' => $product_id,
					'quantity'   => $args['quantity'],
					'subtotal'   => $args['subtotal'],
					'total'      => $args['total'],
				]
			),
		];

		$subscription = wcs_create_subscription(
			[
				'id'          => $id,
				'customer_id' => self::factory()->user->create(),
				'status'      => 'active',
				'meta'        => [ Group_Subscription_Invite::META => $invites ],
				'items'       => $items,
			]
		);

		for ( $i = 0; $i < $args['members']; $i++ ) {
			add_user_meta( self::factory()->user->create(), Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $id );
		}
		Group_Subscription::reset_cache();

		return $subscription;
	}

	/**
	 * Render the metabox for a subscription and return its markup.
	 *
	 * @param WC_Subscription $subscription The subscription to render.
	 *
	 * @return string The rendered markup.
	 */
	private function render_metabox( $subscription ) {
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
		ob_start();
		Group_Subscription_Settings::add_group_subscription_options( $subscription );
		return ob_get_clean();
	}

	/**
	 * Raising the seat count rescales the line item in place: the quantity, the
	 * subtotal and the total all move together, on the same subscription, and the
	 * new quantity is the group's new capacity.
	 */
	public function test_set_seat_quantity_rescales_line_item() {
		$subscription = $this->make_per_seat_subscription(
			941,
			[
				'quantity' => 4,
				'subtotal' => 40,
				'total'    => 40,
			]
		);

		$this->assertTrue( Group_Subscription_Settings::set_seat_quantity( $subscription, 6 ) );

		$item = Group_Subscription_Settings::get_seat_line_item( $subscription );
		$this->assertSame( 6, $item->get_quantity(), 'The line item quantity is the purchased seat count.' );
		$this->assertSame( 60.0, (float) $item->get_subtotal(), 'The subtotal rescales at the same unit price.' );
		$this->assertSame( 60.0, (float) $item->get_total(), 'The total rescales at the same unit price.' );
		$this->assertSame( 6, Group_Subscription::get_member_capacity( $subscription ), 'Capacity follows the seat count.' );
	}

	/**
	 * Seats cannot be cut below the people already sitting in them: the owner,
	 * every member, and every invitation still waiting to be accepted.
	 */
	public function test_set_seat_quantity_rejects_below_occupancy() {
		$subscription = $this->make_per_seat_subscription(
			942,
			[
				'quantity' => 4,
				'subtotal' => 40,
				'total'    => 40,
				'members'  => 3,
			]
		);

		// Owner + 3 members = 4 seats in use.
		$this->assertWPError( Group_Subscription_Settings::set_seat_quantity( $subscription, 3 ) );
		$this->assertSame( 4, Group_Subscription_Settings::get_seat_line_item( $subscription )->get_quantity(), 'A rejected change leaves the line item alone.' );
	}

	/**
	 * A group holds at least two seats, so a smaller count is refused rather than
	 * quietly rounded up, which would bill the customer for a seat nobody asked for.
	 */
	public function test_set_seat_quantity_refuses_fewer_than_two_seats() {
		$subscription = $this->make_per_seat_subscription(
			943,
			[
				'quantity' => 4,
				'subtotal' => 40,
				'total'    => 40,
			]
		);

		foreach ( [ 0, 1 ] as $seats ) {
			$result = Group_Subscription_Settings::set_seat_quantity( $subscription, $seats );
			$this->assertWPError( $result );
			$this->assertSame( 'A group needs at least 2 seats, including the owner.', $result->get_error_message() );
		}
		$this->assertSame( 4, Group_Subscription_Settings::get_seat_line_item( $subscription )->get_quantity(), 'A refused change leaves the line item alone.' );

		$this->assertTrue( Group_Subscription_Settings::set_seat_quantity( $subscription, 2 ) );
		$this->assertSame( 2, Group_Subscription_Settings::get_seat_line_item( $subscription )->get_quantity() );
		$this->assertSame( 20.0, (float) Group_Subscription_Settings::get_seat_line_item( $subscription )->get_subtotal() );
	}

	/**
	 * There is nothing to rescale on a subscription with no line item, so the
	 * caller gets an error rather than a silent no-op.
	 */
	public function test_set_seat_quantity_errors_without_a_line_item() {
		$subscription = $this->make_per_seat_subscription( 944, [ 'items' => [] ] );

		$result = Group_Subscription_Settings::set_seat_quantity( $subscription, 5 );

		$this->assertWPError( $result );
		$this->assertSame( Group_Subscription_Seats::ERROR_CODE, $result->get_error_code() );
	}

	/**
	 * A per-seat group's metabox offers the seat count, not the member limit:
	 * capacity is what was bought, so there is no limit to override.
	 */
	public function test_metabox_renders_seats_field_for_per_seat_subscription() {
		$subscription = $this->make_per_seat_subscription(
			945,
			[
				'quantity' => 5,
				'members'  => 2,
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$markup = $this->render_metabox( $subscription );

		$this->assertStringContainsString( 'name="' . $prefix . 'seats"', $markup, 'The seats field is rendered.' );
		$this->assertStringContainsString( 'name="' . $prefix . 'seats_baseline" value="5"', $markup, 'The baseline carries the seat count the field was rendered with.' );
		$this->assertStringNotContainsString( 'name="' . $prefix . 'limit"', $markup, 'The limit field has no meaning in per-seat mode.' );
		$this->assertStringNotContainsString( 'name="' . $prefix . 'limit_baseline"', $markup, 'An unposted limit baseline would read as a change to 0 on save.' );
	}

	/**
	 * A flat group's metabox is unchanged: the member limit stays, and no seat
	 * field appears.
	 */
	public function test_metabox_keeps_limit_field_for_flat_subscription() {
		$subscription = $this->make_per_seat_subscription(
			946,
			[
				'quantity' => 1,
				'per_seat' => false,
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$markup = $this->render_metabox( $subscription );

		$this->assertStringContainsString( 'name="' . $prefix . 'limit"', $markup, 'The limit field still drives a flat group.' );
		$this->assertStringContainsString( 'name="' . $prefix . 'limit_baseline"', $markup, 'The limit baseline still ships with it.' );
		$this->assertStringNotContainsString( 'name="' . $prefix . 'seats"', $markup, 'A flat group buys one price, not seats.' );
	}

	/**
	 * The render loop has no eligibility check left: any member holding group-subscription
	 * meta renders as a row, regardless of role. An editor is the strongest fixture for
	 * that, since editors are not eligible group members — if an eligibility gate crept
	 * back into the render loop, this is the case that would regress, silently dropping
	 * the row (and its Remove control) and stranding the still-occupied seat.
	 */
	public function test_metabox_renders_existing_member_who_became_ineligible() {
		$owner_id     = self::factory()->user->create();
		$subscription = $this->make_subscription_with_product( [ 'enabled' => 'yes' ], [], [ 'customer_id' => $owner_id ] );
		$member_id    = self::factory()->user->create( [ 'role' => 'editor' ] );
		add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $subscription->get_id() );
		Group_Subscription::reset_cache();

		$markup = $this->render_metabox( $subscription );

		$this->assertStringContainsString(
			'data-user-id="' . $member_id . '"',
			$markup,
			'An existing member who becomes ineligible must still render as a row so the seat can be removed.'
		);
	}

	/**
	 * Saving a changed seat count rescales the subscription. No charge is raised:
	 * readers buy seats through the switch, and this is the support-side correction.
	 */
	public function test_save_rescales_seats_when_changed_from_baseline() {
		$subscription = $this->make_per_seat_subscription(
			947,
			[
				'quantity' => 4,
				'subtotal' => 40,
				'total'    => 40,
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'seats'            => '7',
				$prefix . 'seats_baseline'   => '4',
			]
		);

		$item = Group_Subscription_Settings::get_seat_line_item( $subscription );
		$this->assertSame( 7, $item->get_quantity(), 'The submitted seat count is applied.' );
		$this->assertSame( 70.0, (float) $item->get_subtotal(), 'The price rescales with the seats.' );
		$this->assertSame( 7, Group_Subscription::get_member_capacity( $subscription ) );
	}

	/**
	 * An untouched seats field must not rescale anything, even when the rendered
	 * baseline has drifted from the line item: only a real edit is a change.
	 */
	public function test_save_ignores_seats_when_unchanged_from_baseline() {
		$subscription = $this->make_per_seat_subscription(
			948,
			[
				'quantity' => 4,
				'subtotal' => 40,
				'total'    => 40,
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'seats'            => '6',
				$prefix . 'seats_baseline'   => '6',
			]
		);

		$this->assertSame( 4, Group_Subscription_Settings::get_seat_line_item( $subscription )->get_quantity(), 'A field the admin never touched leaves the line item alone.' );
	}

	/**
	 * `sanitize_text_field()` answers '' for an array, which would set the line
	 * quantity to zero and make the rescale read the whole line as one seat's price.
	 * WooCommerce's own items table posts scalars, so an array is a malformed
	 * request and the posted line values are left alone.
	 */
	public function test_seat_save_ignores_an_array_posted_for_a_line_value() {
		$subscription = $this->make_per_seat_subscription(
			953,
			[
				'quantity' => 4,
				'subtotal' => 40,
				'total'    => 40,
			]
		);
		$item   = Group_Subscription_Settings::get_seat_line_item( $subscription );
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'seats'            => '8',
				$prefix . 'seats_baseline'   => '4',
				'order_item_qty'             => [ $item->get_id() => [ 'nonsense' ] ],
			]
		);

		$this->assertSame( 8, $item->get_quantity(), 'The seat count the admin submitted is still applied.' );
		$this->assertSame( 80.0, (float) $item->get_subtotal(), 'The unit price comes from the line, not from a zeroed quantity.' );
	}

	/**
	 * A subscription assembled by hand can carry more than one line, and the seat
	 * count belongs to the per-seat product's line -- not to whichever line the
	 * items happen to be stored in first. Rescaling the wrong one would move money
	 * on a product that sells no seats.
	 */
	public function test_seat_line_item_is_the_per_seat_product_line() {
		$other_product = wc_create_mock_product(
			[
				'id'   => 9600,
				'type' => 'subscription',
			]
		);
		$other_line    = new WC_Order_Item_Product(
			[
				'id'         => 9601,
				'product_id' => $other_product->get_id(),
				'quantity'   => 1,
				'subtotal'   => 15,
				'total'      => 15,
			]
		);
		$seat_line     = new WC_Order_Item_Product(
			[
				'id'         => 9602,
				'product_id' => 1952, // make_per_seat_subscription() derives the product ID as $id + 1000.
				'quantity'   => 3,
				'subtotal'   => 30,
				'total'      => 30,
			]
		);
		// The non-seat line first, so "the first item" and "the seat item" differ.
		$subscription = $this->make_per_seat_subscription( 952, [ 'items' => [ $other_line, $seat_line ] ] );

		$this->assertSame( 9602, Group_Subscription_Settings::get_seat_line_item( $subscription )->get_id() );

		$this->assertTrue( Group_Subscription_Settings::set_seat_quantity( $subscription, 6 ) );
		$this->assertSame( 6, $seat_line->get_quantity() );
		$this->assertSame( 60.0, (float) $seat_line->get_subtotal() );
		$this->assertSame( 1, $other_line->get_quantity(), 'The line that sells no seats is untouched.' );
	}

	/**
	 * The seats field is only rendered for a per-seat group, so seat fields posted
	 * against anything else did not come from this meta box. Acting on them would
	 * resize a line item nobody asked to resize.
	 */
	public function test_save_ignores_seats_for_a_flat_subscription() {
		$subscription = $this->make_per_seat_subscription(
			951,
			[
				'per_seat' => false,
				'quantity' => 1,
				'subtotal' => 40,
				'total'    => 40,
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'seats'            => '9',
				$prefix . 'seats_baseline'   => '1',
			]
		);

		$item = Group_Subscription_Settings::get_seat_line_item( $subscription );
		$this->assertSame( 1, $item->get_quantity(), 'A flat group sells no seats, so nothing rescales.' );
		$this->assertSame( 40.0, (float) $item->get_subtotal() );
	}

	/**
	 * A seat cut the group cannot absorb is refused, and the admin is told why
	 * rather than being left to wonder why the number sprang back.
	 */
	public function test_save_surfaces_error_when_seats_below_occupancy() {
		$subscription = $this->make_per_seat_subscription(
			949,
			[
				'quantity'        => 5,
				'subtotal'        => 50,
				'total'           => 50,
				'members'         => 2,
				'pending_invites' => 1,
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		// Owner + 2 members + 1 pending invitation = 4 seats in use.
		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'seats'            => '3',
				$prefix . 'seats_baseline'   => '5',
			]
		);

		$this->assertSame( 5, Group_Subscription_Settings::get_seat_line_item( $subscription )->get_quantity(), 'The rejected change leaves the line item alone.' );
		global $wc_mock_meta_box_errors;
		$this->assertCount( 1, $wc_mock_meta_box_errors, 'The admin is shown one error.' );
		$this->assertStringContainsString( '4', $wc_mock_meta_box_errors[0], 'The error names the seats in use.' );
	}

	/**
	 * End-to-end guard for the ordering: with a stand-in for WooCommerce's own
	 * line-items save hooked at priority 10, a seat change still sticks. Fail this
	 * and an admin's edit reverts on screen with no error shown.
	 */
	public function test_seat_save_survives_the_woocommerce_line_items_save() {
		$subscription = $this->make_per_seat_subscription(
			950,
			[
				'quantity' => 4,
				'subtotal' => 40,
				'total'    => 40,
			]
		);
		$prefix = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;

		// What wc_save_order_items() does: reload the item and set quantity, subtotal
		// and total from the POST the edit screen always carries, whether or not the
		// admin opened the line items panel.
		$restore_posted_line_item = function () use ( $subscription ) {
			$item = Group_Subscription_Settings::get_seat_line_item( $subscription );
			$item->set_quantity( 4 );
			$item->set_subtotal( 40 );
			$item->set_total( 40 );
			$item->save();
		};
		add_action( 'woocommerce_process_shop_order_meta', $restore_posted_line_item, 10 );

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'seats'            => '7',
				$prefix . 'seats_baseline'   => '4',
			]
		);

		remove_action( 'woocommerce_process_shop_order_meta', $restore_posted_line_item, 10 );

		$item = Group_Subscription_Settings::get_seat_line_item( $subscription );
		$this->assertSame( 7, $item->get_quantity(), 'The seat change must outlive WooCommerce line-items save.' );
		$this->assertSame( 70.0, (float) $item->get_subtotal(), 'The rescaled price must outlive it too.' );
	}

	/**
	 * When the admin edits the line items table and the seats field in one submit,
	 * the rescale must start from what WooCommerce just wrote, not from the copy of
	 * the item this callback happens to hold.
	 *
	 * The fixture makes the two disagree on purpose: the in-memory item says 2 seats
	 * at 30 (unit 15) while the POST says 4 at 40 (unit 10). Seven seats is 70 off the
	 * posted base and 105 off the stale one, so the assertion can only pass one way.
	 */
	public function test_seat_save_rebases_on_the_posted_line_item() {
		$subscription = $this->make_per_seat_subscription(
			952,
			[
				'quantity' => 2,
				'subtotal' => 30,
				'total'    => 30,
			]
		);
		$prefix  = Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX;
		$item_id = Group_Subscription_Settings::get_seat_line_item( $subscription )->get_id();

		$this->run_meta_box_save(
			$subscription,
			[
				$prefix . 'enabled'          => 'yes',
				$prefix . 'enabled_baseline' => 'yes',
				$prefix . 'seats'            => '7',
				$prefix . 'seats_baseline'   => '4',
				// The keys wc_save_order_items() reads, as the items table submits them.
				'order_item_qty'             => [ $item_id => '4' ],
				'line_subtotal'              => [ $item_id => '40' ],
				'line_total'                 => [ $item_id => '40' ],
			]
		);

		$item = Group_Subscription_Settings::get_seat_line_item( $subscription );
		$this->assertSame( 7, $item->get_quantity() );
		$this->assertSame( 70.0, (float) $item->get_subtotal(), 'The unit price must come from the POST (10), not the stale object (15).' );
		$this->assertSame( 70.0, (float) $item->get_total(), 'The unit price must come from the POST (10), not the stale object (15).' );
	}

	/**
	 * A price that does not divide evenly across the old seat count is stored at the
	 * store's own precision, not at PHP float precision.
	 */
	public function test_set_seat_quantity_rounds_to_store_precision() {
		$subscription = $this->make_per_seat_subscription(
			951,
			[
				'quantity' => 3,
				'subtotal' => 40,
				'total'    => 40,
			]
		);

		$this->assertTrue( Group_Subscription_Settings::set_seat_quantity( $subscription, 4 ) );

		$item = Group_Subscription_Settings::get_seat_line_item( $subscription );
		$this->assertSame( 53.33, (float) $item->get_subtotal(), 'Rescaled money is rounded, not left at 53.333333333333336.' );
		$this->assertSame( 53.33, (float) $item->get_total() );
	}
}
