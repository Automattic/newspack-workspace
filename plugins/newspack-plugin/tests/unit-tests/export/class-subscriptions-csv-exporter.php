<?php
/**
 * Tests the Subscriptions_CSV_Exporter class.
 *
 * @package Newspack\Tests
 */

use Newspack\CSV_Exports;
use Newspack\Subscriptions_CSV_Exporter;
use Newspack\Group_Subscription;
use Newspack\Group_Subscription_Invite;
use Newspack\Group_Subscription_Settings;
use Newspack\Print_Products;
use Newspack\Readers_CSV_Exporter;

require_once dirname( __DIR__, 2 ) . '/mocks/wc-mocks.php';
require_once dirname( __DIR__, 2 ) . '/mocks/wcs-gifting-mock.php';
require_once dirname( __DIR__, 3 ) . '/includes/export/class-subscriptions-csv-exporter.php';
require_once dirname( __DIR__, 3 ) . '/includes/export/class-readers-csv-exporter.php';
require_once __DIR__ . '/traits/trait-readers-export-fixtures.php';

/**
 * Test the subscriptions CSV exporter: row building, list-param → query-arg
 * translation, extensibility filters, CSV-injection escaping, and paging.
 *
 * @group csv-export
 */
class Newspack_Test_Subscriptions_CSV_Exporter extends WP_UnitTestCase {

	use Readers_Export_Fixtures;

	/**
	 * Reset mock fixtures between tests.
	 */
	public function set_up() {
		parent::set_up();
		global $subscriptions_database, $products_database, $wcs_mock_subscription_search_results, $wcs_mock_hpos_enabled, $wcs_mock_orders_with_meta_query_args, $wcs_mock_orders_with_meta_query_result;
		$subscriptions_database                 = [];
		$products_database                      = [];
		$wcs_mock_subscription_search_results   = [];
		$wcs_mock_hpos_enabled                  = false;
		$wcs_mock_orders_with_meta_query_args   = null;
		unset( $GLOBALS['wcs_mock_orders_with_meta_query_result'] );
		WCS_Customer_Store::$mock_user_subscription_ids = [];
		delete_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT );
		WCS_Gifting::$recipients = [];
	}

	/**
	 * Remove the export files the paging tests stage under uploads.
	 */
	public function tear_down() {
		newspack_test_remove_export_files();
		WCS_Gifting::$recipients = [];
		Print_Products::reset_cache();
		parent::tear_down();
	}

	/**
	 * Build a fully-populated mock subscription.
	 *
	 * @param array $overrides Data overrides.
	 * @return WC_Subscription
	 */
	private function create_full_subscription( $overrides = [] ) {
		$line_item_digital = new WC_Order_Item_Product(
			[
				'name'       => 'Digital Monthly',
				'product_id' => 11,
				'quantity'   => 1,
			]
		);
		$line_item_print   = new WC_Order_Item_Product(
			[
				'name'       => 'Print, Deluxe Edition',
				'product_id' => 12,
				'quantity'   => 2,
			]
		);
		return wcs_create_subscription(
			array_merge(
				[
					'id'                   => 42,
					'status'               => 'active',
					'date_created'         => '2026-01-15 10:00:00',
					'billing_period'       => 'month',
					'billing_interval'     => 1,
					'total'                => '25.00',
					'currency'             => 'USD',
					'payment_method_title' => 'Credit card (Stripe)',
					'parent_id'            => 100,
					'items'                => [ $line_item_digital, $line_item_print ],
					'dates'                => [
						'start'                   => '2026-01-15 10:00:00',
						'trial_end'               => 0,
						'next_payment'            => '2026-08-15 10:00:00',
						'last_order_date_created' => '2026-07-15 10:00:00',
						'end'                     => 0,
					],
					'billing_first_name'   => 'Jane',
					'billing_last_name'    => 'Reader',
					'billing_company'      => 'Example Co',
					'billing_address_1'    => '1 Main St',
					'billing_address_2'    => 'Suite 2',
					'billing_city'         => 'Springfield',
					'billing_state'        => 'CO',
					'billing_postcode'     => '80001',
					'billing_country'      => 'US',
					'billing_email'        => 'jane@example.com',
					'billing_phone'        => '555-0100',
					'shipping_first_name'  => 'Jane',
					'shipping_last_name'   => 'Reader',
					'shipping_company'     => '',
					'shipping_address_1'   => '1 Main St',
					'shipping_address_2'   => '',
					'shipping_city'        => 'Springfield',
					'shipping_state'       => 'CO',
					'shipping_postcode'    => '80001',
					'shipping_country'     => 'US',
				],
				$overrides
			)
		);
	}

	/**
	 * Product Names shows each product's current name (a variation's own
	 * title for a variation), not the name saved on the order. A deleted
	 * variation keeps its product's name in front of the saved one, and only
	 * a product that no longer exists keeps the saved name alone.
	 */
	public function test_row_data_product_names_are_current_full_names() {
		wc_create_mock_product(
			[
				'id'   => 31,
				'name' => 'Newsroom Pro - Monthly',
			]
		);
		wc_create_mock_product(
			[
				'id'   => 33,
				'name' => 'Special Offers - Climate Campaign Annual Special Offer',
			]
		);
		$variation_saved_as_its_attribute = new WC_Order_Item_Product(
			[
				'name'         => 'Monthly',
				'product_id'   => 30,
				'variation_id' => 31,
				'quantity'     => 1,
			]
		);
		$product_renamed_since_purchase   = new WC_Order_Item_Product(
			[
				'name'       => 'Climate Campaign Annual Special Offer',
				'product_id' => 33,
				'quantity'   => 1,
			]
		);
		wc_create_mock_product(
			[
				'id'   => 40,
				'name' => 'Newsroom Pro',
				'type' => 'variable-subscription',
			]
		);
		// WooCommerce drops the variation ID of an item whose variation was deleted.
		$deleted_variation                = new WC_Order_Item_Product(
			[
				'name'       => 'Annual',
				'product_id' => 40,
				'quantity'   => 1,
			]
		);
		$deleted_variation_saved_in_full  = new WC_Order_Item_Product(
			[
				'name'       => 'Newsroom Pro - Monthly',
				'product_id' => 40,
				'quantity'   => 1,
			]
		);
		$deleted_product                  = new WC_Order_Item_Product(
			[
				'name'       => 'Retired Plan',
				'product_id' => 34,
				'quantity'   => 1,
			]
		);
		$subscription = $this->create_full_subscription( [ 'items' => [ $variation_saved_as_its_attribute, $product_renamed_since_purchase, $deleted_variation, $deleted_variation_saved_in_full, $deleted_product ] ] );

		$row = ( new Subscriptions_CSV_Exporter() )->get_row_data( $subscription );

		$this->assertSame( 'Newsroom Pro - Monthly, Special Offers - Climate Campaign Annual Special Offer, Newsroom Pro - Annual, Newsroom Pro - Monthly, Retired Plan', $row['product_names'] );
	}

	/**
	 * Row data maps all subscription fields; multi-line-item values are
	 * concatenated in item order; row keys exactly match the column ids.
	 */
	public function test_row_data_maps_subscription_fields() {
		$customer_id  = self::factory()->user->create(
			[
				'user_login' => 'jane_reader',
				'user_email' => 'jane@example.com',
				'first_name' => 'Jane',
				'last_name'  => 'Reader',
			]
		);
		$subscription = $this->create_full_subscription( [ 'customer_id' => $customer_id ] );
		$exporter     = new Subscriptions_CSV_Exporter();
		$row          = $exporter->get_row_data( $subscription );

		// Header/row key parity: every column id has a row key and vice versa.
		$this->assertSame( array_keys( $exporter->get_column_names() ), array_keys( $row ) );

		$this->assertSame( 42, $row['subscription_id'] );
		$this->assertSame( 'active', $row['status'] );
		$this->assertSame( '2026-01-15 10:00:00', $row['date_created'] );
		$this->assertSame( '2026-01-15 10:00:00', $row['start_date'] );
		$this->assertSame( '', $row['trial_end_date'], 'A 0 date must be normalized to an empty string.' );
		$this->assertSame( '2026-08-15 10:00:00', $row['next_payment_date'] );
		$this->assertSame( '2026-07-15 10:00:00', $row['last_payment_date'] );
		$this->assertSame( '', $row['end_date'] );
		$this->assertSame( 'month', $row['billing_period'] );
		$this->assertSame( 1, $row['billing_interval'] );

		// Multi-item concatenation, aligned across the three product columns.
		$this->assertSame( '11, 12', $row['product_ids'] );
		$this->assertSame( 'Digital Monthly, Print\\, Deluxe Edition', $row['product_names'], 'Commas inside product names must be escaped.' );
		$this->assertSame( '1, 2', $row['quantities'] );

		$this->assertSame( '25.00', $row['total'] );
		$this->assertSame( 'USD', $row['currency'] );
		$this->assertSame( 'Credit card (Stripe)', $row['payment_method'] );

		$this->assertSame( $customer_id, $row['customer_id'] );
		$this->assertSame( 'jane_reader', $row['customer_username'] );
		$this->assertSame( 'jane@example.com', $row['customer_email'] );
		$this->assertSame( 'Jane', $row['customer_first_name'] );
		$this->assertSame( 'Reader', $row['customer_last_name'] );

		$this->assertSame( 100, $row['parent_order_id'] );

		$this->assertSame( 'Jane', $row['billing_first_name'] );
		$this->assertSame( 'Example Co', $row['billing_company'] );
		$this->assertSame( 'jane@example.com', $row['billing_email'] );
		$this->assertSame( '555-0100', $row['billing_phone'] );
		$this->assertSame( 'Springfield', $row['shipping_city'] );
		$this->assertSame( 'US', $row['shipping_country'] );
	}

	/**
	 * A manual-renewal subscription with no payment method title reports
	 * "Manual renewal" in the payment method column.
	 */
	public function test_row_data_manual_renewal_payment_method() {
		$subscription = $this->create_full_subscription(
			[
				'customer_id'             => 0,
				'payment_method_title'    => '',
				'requires_manual_renewal' => true,
			]
		);
		$exporter     = new Subscriptions_CSV_Exporter();
		$row          = $exporter->get_row_data( $subscription );
		$this->assertSame( 'Manual renewal', $row['payment_method'] );
	}

	/**
	 * Deleted customer: customer_id column keeps the stale id (useful for
	 * joins), user-derived columns are blank, billing columns still populate
	 * from the subscription itself.
	 */
	public function test_row_data_deleted_customer() {
		$subscription = $this->create_full_subscription( [ 'customer_id' => 987654 ] );
		$exporter     = new Subscriptions_CSV_Exporter();
		$row          = $exporter->get_row_data( $subscription );

		$this->assertSame( 987654, $row['customer_id'] );
		$this->assertSame( '', $row['customer_username'] );
		$this->assertSame( '', $row['customer_email'] );
		$this->assertSame( '', $row['customer_first_name'] );
		$this->assertSame( '', $row['customer_last_name'] );
		$this->assertSame( 'jane@example.com', $row['billing_email'] );
		$this->assertSame( 'Jane', $row['billing_first_name'] );
	}

	/**
	 * Last Active is WooCommerce's last-active record for the customer, in the
	 * site's timezone and the export's date format, and empty for a customer
	 * with no record.
	 */
	public function test_row_data_last_active() {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$customer_id  = $this->create_reader( 'visitor' );
		$subscription = $this->create_full_subscription( [ 'customer_id' => $customer_id ] );
		$exporter     = new Subscriptions_CSV_Exporter();

		$this->assertSame( '', $exporter->get_row_data( $subscription )['last_active'] );

		// The evening of the 14th in UTC is the morning of the 15th in Auckland.
		update_user_meta( $customer_id, 'wc_last_active', (string) strtotime( '2026-07-14 21:30:00 UTC' ) );
		$this->assertSame( '2026-07-15 09:30:00', $exporter->get_row_data( $subscription )['last_active'] );

		$exporter->set_export_config( [ 'date_format' => 'd/m/Y' ] );
		$this->assertSame( '15/07/2026', $exporter->get_row_data( $subscription )['last_active'] );
	}

	/**
	 * With no list params, the query defaults to all subscription statuses
	 * (matching the admin list default), shop_subscription type, and a fixed
	 * insert-stable ID ASC order.
	 */
	public function test_build_query_args_defaults() {
		$args = Subscriptions_CSV_Exporter::build_query_args( [] );
		$this->assertSame( array_keys( wcs_get_subscription_statuses() ), $args['status'] );
		$this->assertSame( 'shop_subscription', $args['type'] );
		$this->assertSame( 'ID', $args['orderby'] );
		$this->assertSame( 'ASC', $args['order'] );
		$this->assertArrayNotHasKey( 'post__in', $args );
	}

	/**
	 * Status params normalize in both the CPT shape (post_status) and the
	 * HPOS shape (status), with and without the wc- prefix.
	 */
	public function test_build_query_args_status() {
		$cpt = Subscriptions_CSV_Exporter::build_query_args( [ 'post_status' => 'wc-active' ] );
		$this->assertSame( [ 'wc-active' ], $cpt['status'] );

		$hpos = Subscriptions_CSV_Exporter::build_query_args( [ 'status' => 'active' ] );
		$this->assertSame( [ 'wc-active' ], $hpos['status'] );

		$all = Subscriptions_CSV_Exporter::build_query_args( [ 'post_status' => 'all' ] );
		$this->assertSame( array_keys( wcs_get_subscription_statuses() ), $all['status'] );
	}

	/**
	 * Product and customer filters resolve to subscription ID sets and
	 * intersect; a disjoint intersection yields the [ 0 ] sentinel.
	 */
	public function test_build_query_args_product_and_customer_intersect() {
		foreach ( [ 1, 2, 3 ] as $subscription_id ) {
			wcs_create_subscription(
				[
					'id'       => $subscription_id,
					'products' => [ 5 ],
				]
			);
		}
		WCS_Customer_Store::$mock_user_subscription_ids = [ 7 => [ 2, 3, 4 ] ];

		$args = Subscriptions_CSV_Exporter::build_query_args(
			[
				'_wcs_product'   => '5',
				'_customer_user' => '7',
			]
		);
		$this->assertSame( [ 2, 3 ], array_values( $args['post__in'] ) );

		WCS_Customer_Store::$mock_user_subscription_ids = [ 7 => [ 8, 9 ] ];
		$disjoint = Subscriptions_CSV_Exporter::build_query_args(
			[
				'_wcs_product'   => '5',
				'_customer_user' => '7',
			]
		);
		$this->assertSame( [ 0 ], $disjoint['post__in'], 'Disjoint filters must short-circuit to the empty sentinel.' );
	}

	/**
	 * A product filter matching nothing yields the [ 0 ] sentinel.
	 */
	public function test_build_query_args_product_with_no_subscriptions() {
		$args = Subscriptions_CSV_Exporter::build_query_args( [ '_wcs_product' => '55' ] );
		$this->assertSame( [ 0 ], $args['post__in'] );
	}

	/**
	 * The payment method filter maps _manual_renewal to the manual-renewal
	 * meta query and gateway ids to the payment_method arg.
	 */
	public function test_build_query_args_payment_method() {
		$manual = Subscriptions_CSV_Exporter::build_query_args( [ '_payment_method' => '_manual_renewal' ] );
		$this->assertSame(
			[
				[
					'key'   => '_requires_manual_renewal',
					'value' => 'true',
				],
			],
			$manual['meta_query']
		);
		$this->assertArrayNotHasKey( 'payment_method', $manual );

		$stripe = Subscriptions_CSV_Exporter::build_query_args( [ '_payment_method' => 'stripe' ] );
		$this->assertSame( 'stripe', $stripe['payment_method'] );
	}

	/**
	 * The Newspack group filter applies the same post__in / post__not_in
	 * logic as the admin list, using the cached group id set.
	 */
	public function test_build_query_args_group_filter() {
		set_transient( Group_Subscription_Settings::GROUP_SUBSCRIPTION_IDS_TRANSIENT, [ 2, 9 ] );

		$group = Subscriptions_CSV_Exporter::build_query_args( [ '_newspack_group_subscription' => 'group' ] );
		$this->assertSame( [ 2, 9 ], $group['post__in'] );

		$non_group = Subscriptions_CSV_Exporter::build_query_args( [ '_newspack_group_subscription' => 'non-group' ] );
		$this->assertSame( [ 2, 9 ], $non_group['post__not_in'] );
		$this->assertArrayNotHasKey( 'post__in', $non_group );
	}

	/**
	 * Search: native 's' in HPOS mode; resolved to an ID set via
	 * wcs_subscription_search() in CPT mode.
	 */
	public function test_build_query_args_search() {
		global $wcs_mock_hpos_enabled, $wcs_mock_subscription_search_results;

		$wcs_mock_hpos_enabled = true;
		$hpos                  = Subscriptions_CSV_Exporter::build_query_args( [ 's' => 'jane' ] );
		$this->assertSame( 'jane', $hpos['s'] );
		$this->assertArrayNotHasKey( 'post__in', $hpos );

		$wcs_mock_hpos_enabled                = false;
		$wcs_mock_subscription_search_results = [ 'jane' => [ 3, 4 ] ];
		$cpt                                  = Subscriptions_CSV_Exporter::build_query_args( [ 's' => 'jane' ] );
		$this->assertArrayNotHasKey( 's', $cpt );
		$this->assertSame( [ 3, 4 ], $cpt['post__in'] );
	}

	/**
	 * The month filter (m=YYYYMM) becomes an inclusive date_created range.
	 */
	public function test_build_query_args_month() {
		$args = Subscriptions_CSV_Exporter::build_query_args( [ 'm' => '202605' ] );
		$this->assertSame( '2026-05-01...2026-05-31', $args['date_created'] );

		$feb = Subscriptions_CSV_Exporter::build_query_args( [ 'm' => '202402' ] );
		$this->assertSame( '2024-02-01...2024-02-29', $feb['date_created'], 'Leap-year February must end on the 29th.' );
	}

	/**
	 * List-table sorting params are intentionally not honored: the export
	 * order is always the insert-stable ID ASC.
	 */
	public function test_build_query_args_ignores_orderby() {
		$args = Subscriptions_CSV_Exporter::build_query_args(
			[
				'orderby' => 'status',
				'order'   => 'desc',
			]
		);
		$this->assertSame( 'ID', $args['orderby'] );
		$this->assertSame( 'ASC', $args['order'] );
	}

	/**
	 * Array-shaped params (a mangled ?m[]=... URL) are dropped instead of
	 * fataling in the string handling.
	 */
	public function test_build_query_args_drops_array_params() {
		$args = Subscriptions_CSV_Exporter::build_query_args(
			[
				'm'           => [ '202605' ],
				's'           => [ 'jane' ],
				'post_status' => 'wc-active',
			]
		);
		$this->assertArrayNotHasKey( 'date_created', $args );
		$this->assertArrayNotHasKey( 's', $args );
		$this->assertSame( [ 'wc-active' ], $args['status'] );
	}

	/**
	 * The WC batch exporter's exported-row counter accumulates per instance —
	 * the documented reason both the AJAX flow and the CLI loop use a fresh
	 * exporter instance per page. This pins that behavior so a future
	 * "simplification" back to a reused instance fails loudly.
	 */
	public function test_exported_row_counter_accumulates_per_instance() {
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->create_full_subscription(
				[
					'id'          => $i,
					'customer_id' => 0,
				]
			);
		}

		// A filename per exporter keeps each one its own "run" (the pinned
		// total is keyed by filename).
		$reused = new Subscriptions_CSV_Exporter();
		$reused->set_filename( 'newspack-subscriptions-export-reused.csv' );
		$reused->set_limit( 2 );
		$reused->set_page( 1 );
		$reused->generate_file();
		$reused->set_page( 2 );
		$reused->generate_file();
		// 4 rows written, but the counter double-counts on the reused
		// instance: (page-1)*limit + accumulated rows = 2 + 4.
		$this->assertSame( 6, $reused->get_total_exported() );

		$fresh = new Subscriptions_CSV_Exporter();
		$fresh->set_filename( 'newspack-subscriptions-export-fresh.csv' );
		$fresh->set_limit( 2 );
		$fresh->set_page( 2 );
		$fresh->generate_file();
		$this->assertSame( 4, $fresh->get_total_exported(), 'A fresh instance per page reports the true progress.' );
	}

	/**
	 * The headers + row filter pair supports adding a custom column
	 * (the NPPD-1719 group-columns contract), end to end.
	 */
	public function test_headers_and_row_filters_add_column() {
		$add_header = function ( $columns ) {
			$columns['group_name'] = 'Group Name';
			return $columns;
		};
		$add_cell   = function ( $row, $subscription ) {
			$row['group_name'] = 'Newsroom ' . $subscription->get_id();
			return $row;
		};
		add_filter( 'newspack_subscriptions_export_headers', $add_header );
		add_filter( 'newspack_subscriptions_export_row', $add_cell, 10, 2 );

		$subscription = $this->create_full_subscription( [ 'customer_id' => 0 ] );
		$exporter     = new Subscriptions_CSV_Exporter();

		$this->assertArrayHasKey( 'group_name', $exporter->get_column_names() );
		$row = $exporter->get_row_data( $subscription );
		$this->assertSame( 'Newsroom 42', $row['group_name'] );

		remove_filter( 'newspack_subscriptions_export_headers', $add_header );
		remove_filter( 'newspack_subscriptions_export_row', $add_cell );
	}

	/**
	 * The query-args filter can inject additional constraints.
	 */
	public function test_query_args_filter() {
		$inject = function ( $args, $list_params ) {
			$args['meta_query'][] = [
				'key'   => '_custom',
				'value' => 'yes',
			];
			return $args;
		};
		add_filter( 'newspack_subscriptions_export_query_args', $inject, 10, 2 );
		$args = Subscriptions_CSV_Exporter::build_query_args( [] );
		remove_filter( 'newspack_subscriptions_export_query_args', $inject );

		$this->assertSame( '_custom', $args['meta_query'][0]['key'] );
	}

	/**
	 * Row data stays raw; formula-triggering cells are escaped with a
	 * leading quote only at CSV write time (WC's format_data path).
	 */
	public function test_csv_injection_escaped_on_export() {
		$subscription = $this->create_full_subscription(
			[
				'customer_id'        => 0,
				'billing_first_name' => '=HYPERLINK("https://evil.example","click")',
			]
		);
		$exporter     = new Subscriptions_CSV_Exporter();
		$row          = $exporter->get_row_data( $subscription );

		// Raw in row data.
		$this->assertSame( '=HYPERLINK("https://evil.example","click")', $row['billing_first_name'] );

		// Escaped in CSV output.
		$exporter->test_set_row_data( [ $row ] );
		$csv = $exporter->mock_export_rows();
		$this->assertStringContainsString( "'=HYPERLINK", $csv );
	}

	/**
	 * Preparing data pages via limit/offset (never wcs_get_subscriptions'
	 * broken paged arg), requests a paginated ID query, and sets total_rows
	 * from the count — the percent-complete math follows.
	 */
	public function test_prepare_data_to_export_pages_with_offset() {
		global $wcs_mock_orders_with_meta_query_args;
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->create_full_subscription(
				[
					'id'          => $i,
					'customer_id' => 0,
				]
			);
		}

		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_filename( 'newspack-subscriptions-export-offset.csv' );
		$exporter->set_limit( 2 );
		$exporter->set_page( 2 );
		$exporter->prepare_data_to_export();

		$this->assertSame( 2, $wcs_mock_orders_with_meta_query_args['limit'] );
		$this->assertSame( 2, $wcs_mock_orders_with_meta_query_args['offset'] );
		$this->assertTrue( $wcs_mock_orders_with_meta_query_args['paginate'] );
		$this->assertSame( 'ids', $wcs_mock_orders_with_meta_query_args['return'] );

		$rows = $exporter->get_prepared_row_data();
		$this->assertCount( 2, $rows );
		$this->assertSame( 3, $rows[0]['subscription_id'] );
		$this->assertSame( 4, $rows[1]['subscription_id'] );
		$this->assertSame( 5, $exporter->get_mock_total_rows() );

		$exporter->mock_export_rows();
		$this->assertSame( 4, $exporter->get_total_exported() );
		$this->assertSame( 80, $exporter->get_percent_complete() );
	}

	/**
	 * A result set that shrinks mid-run (rows deleted, or a status change
	 * dropping them out of a status-filtered view) must not cut the export
	 * short: the total stays pinned to what page 1 counted, so the run ends on
	 * an empty page — which both the AJAX handler and the CLI report as a
	 * possibly-incomplete snapshot — instead of reporting a truthful-looking
	 * 100% over a half-written CSV.
	 */
	public function test_total_rows_pinned_across_a_shrinking_run() {
		global $subscriptions_database;
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->create_full_subscription(
				[
					'id'          => $i,
					'customer_id' => 0,
				]
			);
		}
		$filename = 'newspack-subscriptions-export-pinned.csv';

		// Page 1 exports 2 of 4 rows.
		$page_one = new Subscriptions_CSV_Exporter();
		$page_one->set_filename( $filename );
		$page_one->set_limit( 2 );
		$page_one->set_page( 1 );
		$page_one->generate_file();
		$this->assertSame( 4, $page_one->get_mock_total_rows() );
		$this->assertSame( 50, $page_one->get_percent_complete() );

		// The two unexported subscriptions leave the filtered set.
		unset( $subscriptions_database[3], $subscriptions_database[4] );

		$page_two = new Subscriptions_CSV_Exporter();
		$page_two->set_filename( $filename );
		$page_two->set_limit( 2 );
		$page_two->set_page( 2 );
		$page_two->generate_file();

		// Recounting live would give a total of 2 against 2 exported rows —
		// 100%, export "complete", half the rows missing.
		$this->assertSame( 4, $page_two->get_mock_total_rows() );
		$this->assertSame( 50, $page_two->get_percent_complete() );
		$this->assertTrue( $page_two->page_was_empty(), 'The offset walked past the shrunken set, so the run must end on an empty page.' );
		$this->assertTrue( $page_two->ended_short() );
	}

	/**
	 * The shrink above is exactly one page wide, which the percentage alone
	 * would also have caught. A *sub-page* shrink is the likelier case and the
	 * one it hides: the WC counter assumes every prior page was full, so on the
	 * terminal empty page it catches back up to the pinned total and reports
	 * exactly 100% over a file that is a row short. ended_short() is what both
	 * surfaces gate their incomplete-snapshot warning on for that reason.
	 */
	public function test_a_sub_page_shrink_still_ends_short() {
		global $subscriptions_database;
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->create_full_subscription(
				[
					'id'          => $i,
					'customer_id' => 0,
				]
			);
		}
		$filename = 'newspack-subscriptions-export-partial.csv';

		$page_one = new Subscriptions_CSV_Exporter();
		$page_one->set_filename( $filename );
		$page_one->set_limit( 2 );
		$page_one->set_page( 1 );
		$page_one->generate_file();
		$this->assertSame( 50, $page_one->get_percent_complete() );

		// A single already-exported row leaves the set, sliding the last two
		// rows back into offsets the run has already walked past.
		unset( $subscriptions_database[1] );

		// Page 2 (offset 2 over 3 remaining rows) writes one row instead of two.
		$page_two = new Subscriptions_CSV_Exporter();
		$page_two->set_filename( $filename );
		$page_two->set_limit( 2 );
		$page_two->set_page( 2 );
		$page_two->generate_file();
		$this->assertSame( 3, $page_two->get_total_exported() );
		$this->assertSame( 75, $page_two->get_percent_complete() );
		$this->assertFalse( $page_two->ended_short(), 'A short page still made progress; only an empty one ends the run.' );

		// Page 3 walks past the end. Three rows are in the file, one row that
		// still exists was never exported — and the percentage says 100.
		$page_three = new Subscriptions_CSV_Exporter();
		$page_three->set_filename( $filename );
		$page_three->set_limit( 2 );
		$page_three->set_page( 3 );
		$page_three->generate_file();
		$this->assertSame( 100, $page_three->get_percent_complete(), 'The counter assumes full pages, so it catches back up to the pinned total.' );
		$this->assertTrue( $page_three->ended_short(), 'Gating on the percentage here would report a short file as complete.' );
	}

	/**
	 * The pinned total survives a run longer than a single transient lifetime:
	 * every page slides the expiry forward, so a large export doesn't silently
	 * revert to the live recount the pin exists to prevent.
	 */
	public function test_pinned_total_expiry_slides_with_each_page() {
		if ( wp_using_ext_object_cache() ) {
			$this->markTestSkipped( 'Transient expiry is not readable from the options table under a persistent object cache.' );
		}
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->create_full_subscription(
				[
					'id'          => $i,
					'customer_id' => 0,
				]
			);
		}
		$filename  = 'newspack-subscriptions-export-sliding.csv';
		$transient = '_transient_timeout_newspack_export_total_' . md5( $filename );

		$page_one = new Subscriptions_CSV_Exporter();
		$page_one->set_filename( $filename );
		$page_one->set_limit( 2 );
		$page_one->set_page( 1 );
		$page_one->generate_file();

		// Wind the expiry back to a minute from now, as a long run would.
		update_option( $transient, time() + MINUTE_IN_SECONDS );

		$page_two = new Subscriptions_CSV_Exporter();
		$page_two->set_filename( $filename );
		$page_two->set_limit( 2 );
		$page_two->set_page( 2 );
		$page_two->generate_file();

		$this->assertGreaterThan( time() + HOUR_IN_SECONDS, (int) get_option( $transient ), 'Reading the pin must push its expiry back out.' );

		$page_two->clear_pinned_total();
		$this->assertFalse( get_transient( 'newspack_export_total_' . md5( $filename ) ) );
	}

	/**
	 * The dialog's status selection supersedes the list's status tab, which
	 * can only ever hold one status.
	 */
	public function test_build_query_args_statuses_supersede_the_status_tab() {
		$args = Subscriptions_CSV_Exporter::build_query_args(
			[ 'post_status' => 'wc-active' ],
			'',
			[ 'statuses' => [ 'wc-active', 'wc-on-hold' ] ]
		);

		$this->assertSame( [ 'wc-active', 'wc-on-hold' ], $args['status'] );
	}

	/**
	 * The dialog's date range covers whole days and supersedes the list's
	 * month filter, which is the same filter at coarser precision. Either
	 * bound can be left open.
	 */
	public function test_build_query_args_date_range_supersedes_month() {
		$args = Subscriptions_CSV_Exporter::build_query_args(
			[ 'm' => '202605' ],
			'',
			[
				'date_from' => '2026-01-01',
				'date_to'   => '2026-03-31',
			]
		);
		$this->assertSame( '2026-01-01...2026-03-31', $args['date_created'] );

		$from_only = Subscriptions_CSV_Exporter::build_query_args( [], '', [ 'date_from' => '2026-01-01' ] );
		$this->assertSame( '>=2026-01-01', $from_only['date_created'] );

		$to_only = Subscriptions_CSV_Exporter::build_query_args( [], '', [ 'date_to' => '2026-03-31' ] );
		$this->assertSame( '<=2026-03-31', $to_only['date_created'] );
	}

	/**
	 * Clearing the dialog's status and date controls means "everything", not
	 * "fall back to the status tab and month filter the list was showing".
	 */
	public function test_cleared_selection_beats_the_list_filters() {
		$cleared = Subscriptions_CSV_Exporter::build_query_args(
			[
				'post_status' => 'wc-active',
				'm'           => '202605',
			],
			'',
			[ 'selection_submitted' => true ]
		);

		$this->assertSame( array_keys( wcs_get_subscription_statuses() ), $cleared['status'] );
		$this->assertArrayNotHasKey( 'date_created', $cleared );
	}

	/**
	 * A status tab the dialog has no checkbox for — Trash — keeps its filter:
	 * nothing was shown for the admin to clear.
	 */
	public function test_cleared_selection_leaves_an_unrepresented_status_tab_alone() {
		$args = Subscriptions_CSV_Exporter::build_query_args(
			[ 'post_status' => 'trash' ],
			'',
			[ 'selection_submitted' => true ]
		);

		$this->assertSame( [ 'wc-trash' ], $args['status'] );
	}

	/**
	 * Create a reader user for the per-member tests.
	 *
	 * @param string $login User login, also the email local part.
	 * @return int User ID.
	 */
	private function create_reader( string $login ): int {
		return self::factory()->user->create(
			[
				'user_login' => $login,
				'user_email' => $login . '@example.test',
				'first_name' => ucfirst( $login ),
				'last_name'  => 'Reader',
			]
		);
	}

	/**
	 * Run one per-member export page and return the exporter.
	 *
	 * @param int $limit Subscriptions per page.
	 * @param int $page  Page number.
	 * @return Subscriptions_CSV_Exporter The exporter, after writing the page.
	 */
	private function export_per_member_page( int $limit = 50, int $page = 1 ): Subscriptions_CSV_Exporter {
		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_filename( 'newspack-subscriptions-export-per-member.csv' );
		$exporter->set_export_config( [ 'per_member' => true ] );
		$exporter->set_limit( $limit );
		$exporter->set_page( $page );
		$exporter->generate_file();
		return $exporter;
	}

	/**
	 * Per-member mode puts the reader columns first, Last Active among them,
	 * and keeps every other subscription column after them, unchanged and in
	 * order.
	 */
	public function test_per_member_columns_lead_with_the_reader() {
		$default_columns = array_keys( ( new Subscriptions_CSV_Exporter() )->get_column_names() );

		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_export_config( [ 'per_member' => true ] );

		$this->assertSame(
			array_merge(
				[ 'member_id', 'member_username', 'member_email', 'member_first_name', 'member_last_name', 'last_active', 'access_through', 'group_name', 'member_since' ],
				array_values( array_diff( $default_columns, [ 'last_active' ] ) )
			),
			array_keys( $exporter->get_column_names() )
		);
	}

	/**
	 * A non-group subscription is one owner row. A group subscription is its
	 * owner's row followed by one row per member, each naming the group. An
	 * invite nobody has accepted is not a member, so it gets no row.
	 */
	public function test_per_member_rows_expand_groups_into_their_members() {
		$solo_owner = $this->create_reader( 'solo' );
		$this->create_full_subscription(
			[
				'id'          => 1,
				'customer_id' => $solo_owner,
			]
		);

		$group_owner  = $this->create_reader( 'owner' );
		$group        = $this->create_full_subscription(
			[
				'id'          => 2,
				'customer_id' => $group_owner,
			]
		);
		$group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'name', 'Metro Desk' );
		$member_ids = [ $this->create_reader( 'amy' ), $this->create_reader( 'ben' ), $this->create_reader( 'cal' ) ];
		foreach ( $member_ids as $member_id ) {
			add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );
		}
		$this->assertNotWPError( Group_Subscription_Invite::generate_invite( $group, 'invitee@example.test', false ) );
		// An owner whose account is gone has no access, so no row.
		$deleted_owner = $this->create_reader( 'gone' );
		wp_delete_user( $deleted_owner );
		$this->create_full_subscription(
			[
				'id'          => 3,
				'customer_id' => $deleted_owner,
			]
		);

		$rows = $this->export_per_member_page()->get_prepared_row_data();

		$this->assertSame(
			[
				[ $solo_owner, 'owner', '', 1 ],
				[ $group_owner, 'owner', 'Metro Desk', 2 ],
				[ $member_ids[0], 'group member', 'Metro Desk', 2 ],
				[ $member_ids[1], 'group member', 'Metro Desk', 2 ],
				[ $member_ids[2], 'group member', 'Metro Desk', 2 ],
			],
			array_map( fn( $row ) => [ $row['member_id'], $row['access_through'], $row['group_name'], $row['subscription_id'] ], $rows )
		);
		$this->assertSame( 'amy@example.test', $rows[2]['member_email'] );
		$this->assertSame( 'amy', $rows[2]['member_username'] );
		$this->assertSame( 'Amy', $rows[2]['member_first_name'] );
		// The subscription's own columns still describe the subscription and its owner.
		$this->assertSame( 'owner@example.test', $rows[2]['customer_email'] );
		$this->assertNotContains( 'invitee@example.test', array_column( $rows, 'member_email' ) );
	}

	/**
	 * Group Name is the name the group was given. A group without one gets an
	 * empty cell, not the product name that other screens show in its place,
	 * so the column never mixes group names with product names.
	 */
	public function test_per_member_unnamed_group_has_no_group_name() {
		$unnamed_group_owner = $this->create_reader( 'unnamed' );
		$unnamed_group       = $this->create_full_subscription(
			[
				'id'          => 1,
				'customer_id' => $unnamed_group_owner,
			]
		);
		$unnamed_group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$this->assertNotSame( '', Group_Subscription_Settings::get_subscription_settings( $unnamed_group )['name'] );

		$rows = $this->export_per_member_page()->get_prepared_row_data();

		$this->assertSame( [ [ $unnamed_group_owner, 'owner', '' ] ], array_map( fn( $row ) => [ $row['member_id'], $row['access_through'], $row['group_name'] ], $rows ) );
	}

	/**
	 * Each per-member row carries its own reader's Last Active. A member with
	 * no record gets an empty cell, not the owner's date.
	 */
	public function test_per_member_last_active_is_the_rows_reader() {
		$owner = $this->create_reader( 'owner' );
		$group = $this->create_full_subscription(
			[
				'id'          => 1,
				'customer_id' => $owner,
			]
		);
		$group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$visited = $this->create_reader( 'amy' );
		$unseen  = $this->create_reader( 'ben' );
		foreach ( [ $visited, $unseen ] as $member_id ) {
			add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );
		}
		update_user_meta( $owner, 'wc_last_active', (string) strtotime( '2026-07-01 08:00:00 UTC' ) );
		update_user_meta( $visited, 'wc_last_active', (string) strtotime( '2026-07-02 08:00:00 UTC' ) );

		$rows = $this->export_per_member_page()->get_prepared_row_data();

		$this->assertSame(
			[
				$owner   => '2026-07-01 08:00:00',
				$visited => '2026-07-02 08:00:00',
				$unseen  => '',
			],
			array_column( $rows, 'last_active', 'member_id' )
		);
	}

	/**
	 * Member Since is when the row's reader got access through the
	 * subscription: when a group member joined the group, and the
	 * subscription's start for its owner or gift recipient, both in UTC
	 * whatever the site's time zone. A member with no recorded join date gets
	 * an empty cell, not the subscription's start.
	 */
	public function test_per_member_member_since_is_when_the_reader_got_access() {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$owner = $this->create_reader( 'owner' );
		$group = $this->create_full_subscription(
			[
				'id'          => 1,
				'customer_id' => $owner,
			]
		);
		$group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		$joined    = $this->create_reader( 'amy' );
		$no_record = $this->create_reader( 'ben' );
		foreach ( [ $joined, $no_record ] as $member_id ) {
			add_user_meta( $member_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );
		}
		update_user_meta( $joined, Group_Subscription::get_member_joined_meta_key( $group->get_id() ), strtotime( '2026-03-04 05:06:07 UTC' ) );
		$recipient = $this->create_reader( 'giftee' );
		$this->create_full_subscription(
			[
				'id'          => 2,
				'customer_id' => $this->create_reader( 'buyer' ),
			]
		);
		WCS_Gifting::$recipients[2] = $recipient;

		$rows = $this->export_per_member_page()->get_prepared_row_data();

		$this->assertSame(
			[
				$owner     => '2026-01-15 10:00:00',
				$joined    => '2026-03-04 05:06:07',
				$no_record => '',
				$recipient => '2026-01-15 10:00:00',
			],
			array_column( $rows, 'member_since', 'member_id' )
		);

		// The export's date format applies to Member Since like the other dates.
		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_filename( 'newspack-subscriptions-export-per-member-dmy.csv' );
		$exporter->set_export_config(
			[
				'per_member'  => true,
				'date_format' => 'd/m/Y',
			]
		);
		$exporter->generate_file();
		$this->assertSame(
			[ '15/01/2026', '04/03/2026' ],
			array_slice( array_column( $exporter->get_prepared_row_data(), 'member_since' ), 0, 2 )
		);
	}

	/**
	 * A gift's row goes to its recipient, since the buyer has no access through it.
	 * A gift with no recipient account (email only, or the account is gone) keeps
	 * the buyer's owner row.
	 */
	public function test_per_member_gift_row_goes_to_its_recipient() {
		$recipients = [
			1 => $this->create_reader( 'giftee' ),
			2 => 0,
			3 => $this->create_reader( 'gone' ),
		];
		wp_delete_user( $recipients[3] );
		foreach ( $recipients as $id => $recipient_id ) {
			$this->create_full_subscription(
				[
					'id'          => $id,
					'customer_id' => $this->create_reader( "buyer$id" ),
				]
			);
			WCS_Gifting::$recipients[ $id ] = $recipient_id;
		}

		$rows = $this->export_per_member_page()->get_prepared_row_data();

		$this->assertSame(
			[
				[ 'giftee@example.test', 'gift recipient', 'buyer1@example.test' ],
				[ 'buyer2@example.test', 'owner', 'buyer2@example.test' ],
				[ 'buyer3@example.test', 'owner', 'buyer3@example.test' ],
			],
			array_map( fn( $row ) => [ $row['member_email'], $row['access_through'], $row['customer_email'] ], $rows )
		);
	}

	/**
	 * A gift's recipient who is also a member of its group gets one row, as the recipient.
	 */
	public function test_per_member_gift_recipient_in_the_group_keeps_the_gift_row() {
		$recipient_id = $this->create_reader( 'giftee' );
		$group        = $this->create_full_subscription(
			[
				'id'          => 1,
				'customer_id' => $this->create_reader( 'buyer' ),
			]
		);
		$group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		add_user_meta( $recipient_id, Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );
		WCS_Gifting::$recipients[1] = $recipient_id;

		$rows = $this->export_per_member_page()->get_prepared_row_data();

		$this->assertSame( [ $recipient_id => 'gift recipient' ], array_column( $rows, 'access_through', 'member_id' ) );
	}

	/**
	 * The batch cursor walks subscriptions, not rows: a page whose groups add
	 * member rows must not count those rows as progress, or the run would
	 * stop with later subscriptions never exported.
	 */
	public function test_per_member_progress_counts_subscriptions_not_rows() {
		$group = $this->create_full_subscription(
			[
				'id'          => 1,
				'customer_id' => $this->create_reader( 'owner' ),
			]
		);
		$group->update_meta_data( Group_Subscription_Settings::GROUP_SUBSCRIPTION_META_PREFIX . 'enabled', 'yes' );
		foreach ( [ 'amy', 'ben', 'cal' ] as $login ) {
			add_user_meta( $this->create_reader( $login ), Group_Subscription::GROUP_SUBSCRIPTION_USER_META_KEY, $group->get_id() );
		}
		for ( $i = 2; $i <= 3; $i++ ) {
			$this->create_full_subscription(
				[
					'id'          => $i,
					'customer_id' => $this->create_reader( 'solo' . $i ),
				]
			);
		}

		$page_one = $this->export_per_member_page( 2, 1 );
		$this->assertCount( 5, $page_one->get_prepared_row_data(), 'The group owner, its three members and one more owner.' );
		$this->assertSame( 2, $page_one->get_total_exported() );
		$this->assertSame( 66, $page_one->get_percent_complete() );

		// Drive the run the way both surfaces do: until 100%. Counting rows
		// would report 100% after page 1 and leave subscription 3 out.
		$page = 1;
		do {
			$exporter = $this->export_per_member_page( 2, $page++ );
		} while ( $exporter->get_percent_complete() < 100 && $page <= 5 );
		$subscription_id_column    = array_search( 'subscription_id', array_keys( $exporter->get_column_names() ), true );
		$exported_subscription_ids = array_map(
			fn( $line ) => (int) str_getcsv( $line )[ $subscription_id_column ],
			array_filter( explode( "\n", file_get_contents( $exporter->get_export_file_path() ) ) ) // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		);
		$this->assertSame( [ 1, 1, 1, 1, 2, 3 ], $exported_subscription_ids );
	}

	/**
	 * A per-member run can match subscriptions that yield no reader at all.
	 * Its empty file is a correct result, not an unwritable uploads directory,
	 * which is what an empty file means when rows were expected.
	 */
	public function test_per_member_run_with_no_readers_expects_no_rows() {
		$deleted_owner = $this->create_reader( 'gone' );
		wp_delete_user( $deleted_owner );
		$this->create_full_subscription(
			[
				'id'          => 1,
				'customer_id' => $deleted_owner,
			]
		);

		$exporter = $this->export_per_member_page();

		$this->assertSame( 100, $exporter->get_percent_complete() );
		$this->assertFalse( $exporter->expects_written_rows() );
	}

	/**
	 * The Print column joins the core columns before the headers filter runs,
	 * so an extension sees it and can move or drop it, and the columns an
	 * extension appends come after it (C5).
	 */
	public function test_print_column_follows_extension_columns_order() {
		$this->seed_export_fixtures();
		$this->mark_export_fixture_print( 12 );
		$last_core_column = null;
		$add_header       = function ( $columns ) use ( &$last_core_column ) {
			$last_core_column         = array_key_last( $columns );
			$columns['extension_col'] = 'Extension';
			return $columns;
		};
		add_filter( 'newspack_subscriptions_export_headers', $add_header );

		$columns = ( new Subscriptions_CSV_Exporter() )->get_column_names();

		$this->assertSame( 'print', $last_core_column, 'The filter sees Print as the last core column.' );
		$this->assertSame( [ 'shipping_country', 'print', 'extension_col' ], array_slice( array_keys( $columns ), -3 ) );
		$this->assertSame( 'Print', $columns['print'] );
		remove_filter( 'newspack_subscriptions_export_headers', $add_header );
	}

	/**
	 * "Print only" restricts the query to the subscriptions holding a print
	 * product, and leaves it alone otherwise.
	 */
	public function test_subscriptions_print_only_limits_query() {
		$this->seed_export_fixtures();
		$this->mark_export_fixture_print( 12 );

		$print_only = Subscriptions_CSV_Exporter::build_query_args( [], '', [ 'print_only' => true ] );
		$this->assertSame( [ 202, 205, 206 ], array_values( $print_only['post__in'] ) );

		// A second print product adds its subscriptions to the same set.
		$this->mark_export_fixture_print( 13 );
		$two_print_products = Subscriptions_CSV_Exporter::build_query_args( [], '', [ 'print_only' => true ], [ 13, 12 ] );
		$this->assertSame( [ 202, 205, 206, 207 ], array_values( $two_print_products['post__in'] ) );

		$every = Subscriptions_CSV_Exporter::build_query_args( [], '', [ 'print_only' => false ] );
		$this->assertArrayNotHasKey( 'post__in', $every );
	}

	/**
	 * With no print product, "Print only" matches nothing: the run completes
	 * with no rows, and the empty file is a correct result rather than a
	 * write failure.
	 */
	public function test_subscriptions_print_only_with_no_print_products_exports_nothing() {
		$this->seed_export_fixtures();

		foreach ( [ [], [ 'per_member' => true ] ] as $mode ) {
			$exporter = new Subscriptions_CSV_Exporter();
			$exporter->set_filename( CSV_Exports::generate_export_filename( 'subscriptions' ) );
			$exporter->set_export_config( $mode + [ 'print_only' => true ] );
			$exporter->set_limit( 100 );
			$exporter->set_page( 1 );
			$exporter->generate_file();

			$this->assertSame( [], $exporter->get_prepared_row_data() );
			$this->assertSame( 100, $exporter->get_percent_complete() );
			$this->assertFalse( $exporter->expects_written_rows() );
			$this->assertFalse( $exporter->ended_short() );
		}
	}

	/**
	 * In per-member mode, "Print only" writes one row per print subscription,
	 * its holder's: the owner, or the gift recipient. A group's members get
	 * none, since the copies go to the holder (D11).
	 */
	public function test_per_member_print_only_keeps_holder_rows() {
		$users = $this->seed_export_fixtures()['users'];
		$this->mark_export_fixture_print( 12, 13 );

		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_filename( CSV_Exports::generate_export_filename( 'subscriptions' ) );
		$exporter->set_export_config(
			[
				'per_member' => true,
				'print_only' => true,
			]
		);
		$exporter->set_limit( 100 );
		$exporter->set_page( 1 );
		$exporter->generate_file();

		$logins = array_flip( $users );
		$this->assertSame(
			[
				[ 'bob', 202, 'owner', 'Yes' ],
				[ 'erin', 205, 'owner', 'Yes' ],
				[ 'grace', 206, 'gift recipient', 'Yes' ],
				[ 'heidi', 207, 'owner', 'Yes' ],
			],
			array_map(
				fn( $row ) => [ $logins[ $row['member_id'] ], $row['subscription_id'], $row['access_through'], $row['print'] ],
				$exporter->get_prepared_row_data()
			)
		);
	}

	/**
	 * Run one step of a subscriptions export the way the AJAX handler does: a
	 * new exporter, configured in the handler's order, in a request whose print
	 * lookups start cold.
	 *
	 * @param string $filename The run's filename.
	 * @param array  $config   The export options.
	 * @param int    $page     Step number.
	 * @param int    $limit    Subscriptions per step.
	 * @return Subscriptions_CSV_Exporter The exporter, after the step.
	 */
	private function run_subscriptions_step( string $filename, array $config, int $page, int $limit ): Subscriptions_CSV_Exporter {
		Print_Products::reset_cache();
		$exporter = new Subscriptions_CSV_Exporter();
		$exporter->set_filename( $filename );
		$exporter->set_list_params( [] );
		$exporter->set_export_config( $config );
		$exporter->set_limit( $limit );
		$exporter->set_page( $page );
		$exporter->generate_file();
		return $exporter;
	}

	/**
	 * Whether product 12 is print when a run starts; it flips before step 2.
	 *
	 * @return array[]
	 */
	public function print_mark_changes_mid_run() {
		return [
			'marked mid-run'   => [ false ],
			'unmarked mid-run' => [ true ],
		];
	}

	/**
	 * Step 1 decides whether the run has a Print column. Marking or unmarking a
	 * product mid-run changes neither the later steps' rows nor the header row,
	 * which WooCommerce writes on the last step, so every row lines up with it.
	 *
	 * @dataProvider print_mark_changes_mid_run
	 * @param bool $print_at_start Whether product 12 is print at step 1.
	 */
	public function test_print_column_is_fixed_for_the_whole_run( bool $print_at_start ) {
		$this->seed_export_fixtures();
		if ( $print_at_start ) {
			$this->mark_export_fixture_print( 12 );
		}
		$filename = CSV_Exports::generate_export_filename( 'subscriptions' );
		$this->run_subscriptions_step( $filename, [], 1, 4 );

		wc_get_product( 12 )->update_meta_data( Print_Products::META_KEY, $print_at_start ? 'no' : 'yes' );
		foreach ( [ 2, 3 ] as $page ) {
			$exporter = $this->run_subscriptions_step( $filename, [], $page, 4 );
			foreach ( $exporter->get_prepared_row_data() as $row ) {
				$this->assertSame( $print_at_start, array_key_exists( 'print', $row ), "Step $page's row for {$row['subscription_id']}." );
			}
		}
		$this->assertSame( 100, $exporter->get_percent_complete() );
		$exporter->ensure_headers_row_file();
		$headers = str_getcsv( trim( file_get_contents( $exporter->get_headers_row_file_path_public() ), "\xEF\xBB\xBF\n" ) ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$this->assertSame( $print_at_start, in_array( 'Print', $headers, true ), 'The header row.' );
	}

	/**
	 * Under "Print only", step 1 fixes which subscriptions the run pages over.
	 * A product marked print mid-run adds none of its subscriptions, so the
	 * offsets still walk the set step 1 counted and the run ends complete.
	 */
	public function test_print_only_set_is_fixed_for_the_whole_run() {
		$this->seed_export_fixtures();
		$this->mark_export_fixture_print( 12 );
		$filename = CSV_Exports::generate_export_filename( 'subscriptions' );
		$config   = [ 'print_only' => true ];
		$page     = 1;
		$this->run_subscriptions_step( $filename, $config, $page, 2 );

		$this->mark_export_fixture_print( 13 );
		do {
			$exporter = $this->run_subscriptions_step( $filename, $config, ++$page, 2 );
		} while ( $exporter->get_percent_complete() < 100 && ! $exporter->ended_short() && $page < 10 );

		$subscription_id_column = array_search( 'subscription_id', array_keys( $exporter->get_column_names() ), true );
		$exported_ids           = array_map(
			fn( $line ) => (int) str_getcsv( $line )[ $subscription_id_column ],
			array_filter( explode( "\n", file_get_contents( $exporter->get_export_file_path() ) ) ) // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		);
		$this->assertSame( [ 202, 205, 206 ], $exported_ids, 'Team Plan (207) was marked after step 1.' );
		$this->assertFalse( $exporter->ended_short() );
	}

	/**
	 * The print products are resolved once per run, on step 1, though each step
	 * is a new request with cold lookups: resolving them loads the store's
	 * whole catalog of subscription products and variations.
	 */
	public function test_print_ids_queried_once_per_run() {
		$this->seed_export_fixtures();
		$this->mark_export_fixture_print( 12 );
		// Each resolution runs every evaluated product through the filter once.
		$resolutions = 0;
		$count       = function ( $is_print, $product ) use ( &$resolutions ) {
			if ( 11 === $product->get_id() ) {
				++$resolutions;
			}
			return $is_print;
		};
		add_filter( 'newspack_is_print_product', $count, 10, 2 );

		$filename = CSV_Exports::generate_export_filename( 'subscriptions' );
		foreach ( [ 1, 2 ] as $page ) {
			$exporter = $this->run_subscriptions_step( $filename, [ 'print_only' => true ], $page, 2 );
		}
		remove_filter( 'newspack_is_print_product', $count, 10 );

		$this->assertSame( 100, $exporter->get_percent_complete(), 'The run took both steps.' );
		$this->assertSame( 1, $resolutions );
	}

	/**
	 * Both exporters drop the run's pinned print set with its pinned total,
	 * so a finished run doesn't leave a transient behind.
	 */
	public function test_print_pin_cleared_when_run_completes() {
		$this->seed_export_fixtures();
		$this->mark_export_fixture_print( 12 );

		foreach ( [
			'subscriptions' => Subscriptions_CSV_Exporter::class,
			'readers'       => Readers_CSV_Exporter::class,
		] as $type => $exporter_class ) {
			$exporter = new $exporter_class();
			$exporter->set_filename( CSV_Exports::generate_export_filename( $type ) );
			$exporter->set_export_config( [] );
			$transient = 'newspack_export_print_ids_' . md5( $exporter->get_filename() );
			$this->assertSame( [ 12 ], get_transient( $transient ), "The $type run pins its print set." );

			$exporter->clear_pinned_total();
			$this->assertFalse( get_transient( $transient ), "The $type run drops it when it ends." );
		}
	}

	/**
	 * The download reads the header row the run wrote. It builds no columns,
	 * so it neither looks the print products up again nor pins them again
	 * for a run that has ended.
	 */
	public function test_download_serves_the_run_header_row_without_repinning_print() {
		$this->seed_export_fixtures();
		$this->mark_export_fixture_print( 12 );

		foreach ( [ 'subscriptions', 'readers' ] as $type ) {
			$run = CSV_Exports::get_exporter( $type );
			$run->set_filename( CSV_Exports::generate_export_filename( $type ) );
			$run->set_export_config( [] );
			$run->ensure_headers_row_file();
			$run->clear_pinned_total();
			$header_row = file_get_contents( $run->get_headers_row_file_path_public() ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			$this->assertStringContainsString( 'Print', $header_row, "The $type run wrote a Print column." );

			$print_lookups = 0;
			$count         = function ( $is_print ) use ( &$print_lookups ) {
				++$print_lookups;
				return $is_print;
			};
			add_filter( 'newspack_is_print_product', $count );
			Print_Products::reset_cache();
			// What download_export_file() does before it streams.
			$download = CSV_Exports::get_exporter( $type );
			$download->set_filename( $run->get_filename() );
			$served = $download->get_headers_row_file();
			remove_filter( 'newspack_is_print_product', $count );

			$this->assertSame( $header_row, $served, "The $type download serves the run's header row." );
			$this->assertSame( 0, $print_lookups, "The $type download looks up no print products." );
			$this->assertFalse( get_transient( 'newspack_export_print_ids_' . md5( $run->get_filename() ) ), "The $type download pins no print set." );
		}
	}
}
