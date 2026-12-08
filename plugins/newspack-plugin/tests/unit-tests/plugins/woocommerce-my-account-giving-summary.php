<?php
/**
 * Tests for the giving summary at the top of the My Account Donations page.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Donations;
use Newspack\My_Account_Invoices;
use Newspack\Reader_Activation\Integrations;
use Newspack\WooCommerce_Products;

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Test file mixes WooCommerce stubs with the test class.

require_once __DIR__ . '/../../mocks/wc-mocks.php';
require_once __DIR__ . '/../../mocks/wc-my-account.php';
require_once __DIR__ . '/../integrations/class-sample-integration.php';

if ( ! function_exists( 'is_account_page' ) ) {
	/**
	 * Stub for WooCommerce is_account_page().
	 *
	 * @return bool
	 */
	function is_account_page() {
		return $GLOBALS['newspack_test_is_account_page'] ?? false;
	}
}

if ( ! function_exists( 'wc_get_order_status_name' ) ) {
	/**
	 * Stub for WooCommerce wc_get_order_status_name().
	 *
	 * @param string $status Status, without the `wc-` prefix.
	 * @return string
	 */
	function wc_get_order_status_name( $status ) {
		$name = ucfirst( str_replace( 'wc-', '', $status ) );
		return 'Cancelled' === $name ? _x( 'Cancelled', 'Order status', 'woocommerce' ) : $name;
	}
}

/**
 * The giving summary: what it counts, when it shows, and the publisher's setting.
 *
 * Runs in separate processes so the WooCommerce stubs stay out of other suites.
 *
 * @group My_Account_Giving_Summary
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Newspack_Test_My_Account_Giving_Summary extends WP_UnitTestCase {
	/**
	 * Reader whose donations are under test.
	 *
	 * @var int
	 */
	private $reader_id;

	/**
	 * One-time donation product.
	 *
	 * @var int
	 */
	private $once_product_id;

	/**
	 * Monthly donation product.
	 *
	 * @var int
	 */
	private $monthly_product_id;

	/**
	 * Product that isn't a donation.
	 *
	 * @var int
	 */
	private $other_product_id;

	/**
	 * This year, in the site's timezone.
	 *
	 * @var int
	 */
	private $year;

	/**
	 * Set up a signed-in reader and the products.
	 */
	public function set_up() {
		parent::set_up();
		global $orders_database, $subscriptions_database, $products_database;
		$orders_database        = [];
		$subscriptions_database = [];
		$products_database      = [];

		$this->year      = (int) wp_date( 'Y' );
		$this->reader_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->reader_id );

		$this->once_product_id    = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$this->monthly_product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$this->other_product_id   = self::factory()->post->create( [ 'post_type' => 'product' ] );
		update_post_meta( $this->once_product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_post_meta( $this->monthly_product_id, WooCommerce_Products::DONATION_FLAG_META_KEY, 'yes' );
		update_option( 'date_format', 'F j, Y' );
		My_Account_Donations::reset_cache();
	}

	/**
	 * Create an order.
	 *
	 * @param array $data Order data: product, total, status, date and more.
	 * @return WC_Order
	 */
	private function create_order( array $data ): WC_Order {
		$data = array_merge(
			[
				'product_id' => $this->once_product_id,
				'total'      => 10,
				'status'     => 'completed',
				'date'       => ( $this->year - 1 ) . '-06-01 12:00:00',
				'currency'   => 'USD',
			],
			$data
		);
		return new WC_Order(
			[
				'customer_id'    => $this->reader_id,
				'status'         => $data['status'],
				'total'          => $data['total'],
				'currency'       => $data['currency'],
				'date_paid'      => 'failed' === $data['status'] ? '' : $data['date'],
				'date_created'   => $data['date'],
				'total_refunded' => $data['total_refunded'] ?? 0,
				'items'          => $data['items'] ?? [ new WC_Order_Item_Product( [ 'product_id' => $data['product_id'] ] ) ],
			]
		);
	}

	/**
	 * An order line.
	 *
	 * @param int   $id         Item ID.
	 * @param int   $product_id Product ID.
	 * @param float $total      Total before tax.
	 * @param float $tax        Tax on the item.
	 * @return WC_Order_Item_Product
	 */
	private static function item( int $id, int $product_id, float $total, float $tax = 0 ): WC_Order_Item_Product {
		return new WC_Order_Item_Product(
			[
				'id'         => $id,
				'product_id' => $product_id,
				'total'      => $total,
				'taxes'      => [
					'total'    => $tax ? [ 1 => $tax ] : [],
					'subtotal' => $tax ? [ 1 => $tax ] : [],
				],
			]
		);
	}

	/**
	 * A monthly donor across two years: a first payment and renewals last year, renewals
	 * this year, a one-time gift refunded in part and one refunded in full, a failed
	 * renewal, and a donation bought alongside another product.
	 */
	private function create_two_years_of_donations(): void {
		$last = $this->year - 1;
		$this->create_order(
			[
				'product_id' => $this->monthly_product_id,
				'date'       => $last . '-03-01 12:00:00',
			]
		);
		foreach ( [ '04', '05' ] as $month ) {
			$this->create_order(
				[
					'product_id' => $this->monthly_product_id,
					'date'       => $last . '-' . $month . '-01 12:00:00',
				]
			);
		}
		$this->create_order(
			[
				'total'          => 40,
				'total_refunded' => 15,
				'date'           => $last . '-07-01 12:00:00',
			]
		);
		$this->create_order(
			[
				'total'          => 30,
				'total_refunded' => 30,
				'status'         => 'refunded',
				'date'           => $last . '-08-01 12:00:00',
			]
		);
		foreach ( [ '01', '02' ] as $month ) {
			$this->create_order(
				[
					'product_id' => $this->monthly_product_id,
					'status'     => '02' === $month ? 'processing' : 'completed',
					'date'       => $this->year . '-' . $month . '-02 12:00:00',
				]
			);
		}
		$this->create_order(
			[
				'product_id' => $this->monthly_product_id,
				'status'     => 'failed',
				'date'       => $this->year . '-01-03 12:00:00',
			]
		);
		$this->create_order(
			[
				'total' => 50,
				'date'  => $this->year . '-01-04 12:00:00',
				'items' => [ self::item( 101, $this->other_product_id, 25, 3 ), self::item( 102, $this->once_product_id, 20, 2 ) ],
			]
		);
	}

	/**
	 * Render the reader's Donations page.
	 *
	 * @param string $page Page number, from the endpoint's value.
	 * @return string Markup with whitespace collapsed.
	 */
	private static function render_page( string $page = '' ): string {
		ob_start();
		My_Account_Donations::render_endpoint( $page );
		return preg_replace( '/\s+/', ' ', (string) ob_get_clean() );
	}

	/**
	 * Text of markup, as a reader reads it.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	private static function text( string $html ): string {
		return trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	/**
	 * The totals match the statements: renewals count, refunds come off, an order refunded
	 * in full and a failed renewal are left out, and only the donation line of a mixed
	 * order counts. The summary starts at the first payment and splits out this year.
	 */
	public function test_totals_follow_the_statements_across_two_years() {
		$this->create_two_years_of_donations();

		$summary = My_Account_Invoices::get_giving_summary( $this->reader_id );

		$this->assertSame( [ 'USD' => 97.0 ], $summary['all'] );
		$this->assertSame( [ 'USD' => 42.0 ], $summary['this_year'] );
		$this->assertSame( strtotime( ( $this->year - 1 ) . '-03-01 12:00:00 UTC' ), $summary['since'] );
		$this->assertSame( $this->year, $summary['statement_year'] );
	}

	/**
	 * The page opens with the total, the date it started, this year's total and a link to
	 * this year's statement, which opens in a new tab.
	 */
	public function test_summary_opens_the_donations_page() {
		$this->create_two_years_of_donations();

		$html = self::render_page();
		$text = self::text( $html );

		$this->assertStringContainsString( 'newspack-my-account__donations--summary', $html );
		$this->assertLessThan( strpos( $html, 'newspack-my-account__donations--previous' ), strpos( $html, 'newspack-my-account__donations--summary' ) );
		$this->assertStringContainsString( 'You’ve given $97.00 since March 1, ' . ( $this->year - 1 ), $text );
		$this->assertStringContainsString( 'This year: $42.00 · View your ' . $this->year . ' statement (opens in a new tab)', $text );
		$this->assertStringContainsString( 'href="' . esc_url( My_Account_Invoices::get_statement_url( (string) $this->year ) ) . '"', $html );
		$this->assertStringContainsString( 'target="_blank" rel="noopener"', $html );
		$this->assertStringContainsString( '<span aria-hidden="true">&middot;</span>', $html );
		$this->assertSame( 2, substr_count( $html, '<bdi>' ), 'Amounts keep their bidi isolation.' );
	}

	/**
	 * Later pages of previous donations leave the summary out, as they leave out
	 * recurring donations.
	 */
	public function test_summary_only_on_the_first_page() {
		update_option( 'posts_per_page', 1 );
		$this->create_order( [ 'date' => $this->year . '-01-02 12:00:00' ] );
		$this->create_order( [ 'date' => $this->year . '-01-03 12:00:00' ] );

		$this->assertStringContainsString( 'newspack-my-account__donations--summary', self::render_page( '1' ) );
		$this->assertStringNotContainsString( 'newspack-my-account__donations--summary', self::render_page( '2' ) );
	}

	/**
	 * A donor whose every gift was this year sees no separate total for the year.
	 */
	public function test_this_year_left_out_when_it_is_the_whole_total() {
		$this->create_order( [ 'date' => $this->year . '-01-02 12:00:00' ] );

		$summary = My_Account_Invoices::get_giving_summary( $this->reader_id );
		$this->assertSame( [], $summary['this_year'] );
		$this->assertSame( $this->year, $summary['statement_year'] );

		$text = self::text( self::render_page() );
		$this->assertStringNotContainsString( 'This year', $text );
		$this->assertStringContainsString( 'View your ' . $this->year . ' statement', $text );
	}

	/**
	 * A donor who has not given yet this year gets last year's statement, the latest
	 * one with a donation on it.
	 */
	public function test_links_the_latest_year_with_a_donation() {
		$this->create_order( [ 'date' => ( $this->year - 2 ) . '-05-01 12:00:00' ] );
		$this->create_order( [ 'date' => ( $this->year - 1 ) . '-05-01 12:00:00' ] );

		$summary = My_Account_Invoices::get_giving_summary( $this->reader_id );
		$this->assertSame( [], $summary['this_year'] );
		$this->assertSame( $this->year - 1, $summary['statement_year'] );

		$text = self::text( self::render_page() );
		$this->assertStringNotContainsString( 'This year', $text );
		$this->assertStringContainsString( 'You’ve given $20.00 since May 1, ' . ( $this->year - 2 ), $text );
		$this->assertStringContainsString( 'View your ' . ( $this->year - 1 ) . ' statement', $text );
	}

	/**
	 * Amounts in different currencies are never added together: one total per currency.
	 */
	public function test_one_total_per_currency() {
		$this->create_order(
			[
				'total'    => 20,
				'currency' => 'EUR',
				'date'     => ( $this->year - 1 ) . '-02-01 12:00:00',
			]
		);
		$this->create_order( [ 'date' => $this->year . '-01-02 12:00:00' ] );
		$this->create_order(
			[
				'product_id' => $this->monthly_product_id,
				'total'      => 5.5,
				'date'       => $this->year . '-01-03 12:00:00',
			]
		);

		$summary = My_Account_Invoices::get_giving_summary( $this->reader_id );
		$this->assertSame(
			[
				'USD' => 15.5,
				'EUR' => 20.0,
			],
			$summary['all']
		);
		$this->assertSame( [ 'USD' => 15.5 ], $summary['this_year'] );
		$this->assertStringContainsString( 'You’ve given $15.50 and $20.00 since February 1, ' . ( $this->year - 1 ), self::text( self::render_page() ) );
	}

	/**
	 * No paid donation, no summary: a reader with no orders, one whose donations never
	 * went through or were refunded in full, and one who only bought other products.
	 */
	public function test_hidden_without_a_paid_donation() {
		$this->assertNull( My_Account_Invoices::get_giving_summary( $this->reader_id ) );
		$this->assertStringNotContainsString( 'newspack-my-account__donations--summary', self::render_page() );

		$this->create_order( [ 'status' => 'failed' ] );
		$this->create_order( [ 'status' => 'pending' ] );
		$this->create_order(
			[
				'total'          => 30,
				'total_refunded' => 30,
				'status'         => 'refunded',
			]
		);
		$this->create_order( [ 'product_id' => $this->other_product_id ] );
		My_Account_Donations::reset_cache();
		My_Account_Invoices::reset_request_cache();
		wp_cache_flush();

		$this->assertNull( My_Account_Invoices::get_giving_summary( $this->reader_id ) );
		$html = self::render_page();
		$this->assertStringContainsString( 'newspack-my-account__donations--previous', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__donations--summary', $html );
	}

	/**
	 * When an integration's page hosts donations, Newspack doesn't know the donations made
	 * there, so the summary is left out rather than showing part of the total.
	 */
	public function test_hidden_on_a_page_an_integration_hosts() {
		$this->create_two_years_of_donations();
		$integration                       = new Sample_Integration( 'donations-host', 'Donations host' );
		$integration->my_account_menu_item = [
			'slug'    => 'partner-donations',
			'label'   => 'Donations',
			'section' => 'donations',
		];
		Integrations::register( $integration );
		Integrations::enable( 'donations-host' );
		Integrations::register_my_account_endpoints();
		$this->assertTrue( My_Account_Donations::is_hosted_by_integration() );

		$this->assertNull( My_Account_Invoices::get_giving_summary( $this->reader_id ) );
		ob_start();
		My_Account_Donations::render_host_endpoint( '' );
		$host_page = (string) ob_get_clean();
		$this->assertStringContainsString( 'newspack-my-account__donations--hosted', $host_page );
		$this->assertStringNotContainsString( 'newspack-my-account__donations--summary', $host_page );
		$this->assertStringNotContainsString( 'newspack-my-account__donations--summary', self::render_page() );
	}

	/**
	 * The publisher's setting turns the summary off and back on.
	 */
	public function test_setting_turns_the_summary_off_and_on() {
		$this->create_two_years_of_donations();
		$this->assertTrue( My_Account_Invoices::get_settings()['giving_summary'] );

		My_Account_Invoices::update_settings( [ 'giving_summary' => false ] );
		$this->assertFalse( My_Account_Invoices::shows_giving_summary() );
		$this->assertNull( My_Account_Invoices::get_giving_summary( $this->reader_id ) );
		$html = self::render_page();
		$this->assertStringContainsString( 'newspack-my-account__donations--previous', $html );
		$this->assertStringNotContainsString( 'newspack-my-account__donations--summary', $html );

		My_Account_Invoices::update_settings( [ 'giving_summary' => true ] );
		$this->assertTrue( My_Account_Invoices::shows_giving_summary() );
		$this->assertStringContainsString( 'newspack-my-account__donations--summary', self::render_page() );
	}

	/**
	 * While the publisher offers no statements, the summary keeps its totals but drops
	 * the statement link.
	 */
	public function test_summary_drops_the_statement_link_without_statements() {
		$this->create_two_years_of_donations();
		My_Account_Invoices::update_settings( [ 'statements' => false ] );

		$page = self::render_page();
		$html = substr( $page, 0, strpos( $page, 'newspack-my-account__donations--previous' ) );
		$text = self::text( $html );
		$this->assertStringContainsString( 'You’ve given $97.00 since March 1, ' . ( $this->year - 1 ), $text );
		$this->assertStringContainsString( 'This year: $42.00', $text );
		$this->assertStringNotContainsString( 'statement', $text );
		$this->assertStringNotContainsString( 'newspack-my-account__giving-summary-link', $html );
		$this->assertStringNotContainsString( '&middot;', $html );
	}

	/**
	 * Without statements, a donor whose every gift was this year sees the total alone.
	 */
	public function test_summary_without_statements_or_a_separate_year() {
		$this->create_order( [ 'date' => $this->year . '-01-02 12:00:00' ] );
		My_Account_Invoices::update_settings( [ 'statements' => false ] );

		$html = self::render_page();
		$this->assertStringContainsString( 'newspack-my-account__donations--summary', $html );
		$this->assertStringNotContainsString( 'newspack-ui__font--xs newspack-ui__color-text-gray', $html );
		$this->assertStringNotContainsString( 'statement', self::text( $html ) );
	}

	/**
	 * A value such as "false" written to the setting outside the wizard, as from the
	 * command line, turns the summary off rather than reading as a truthy string.
	 */
	public function test_setting_written_as_text_reads_as_a_boolean() {
		$this->create_order( [] );

		update_option( My_Account_Invoices::GIVING_SUMMARY_OPTION, 'false' );
		$this->assertSame( '0', (string) get_option( My_Account_Invoices::GIVING_SUMMARY_OPTION ) );
		$this->assertFalse( My_Account_Invoices::shows_giving_summary() );
		$this->assertNull( My_Account_Invoices::get_giving_summary( $this->reader_id ) );

		update_option( My_Account_Invoices::GIVING_SUMMARY_OPTION, 'yes' );
		$this->assertTrue( My_Account_Invoices::shows_giving_summary() );

		$stored_text = function() {
			return 'false';
		};
		add_filter( 'pre_option_' . My_Account_Invoices::GIVING_SUMMARY_OPTION, $stored_text );
		$this->assertFalse( My_Account_Invoices::shows_giving_summary() );
		remove_filter( 'pre_option_' . My_Account_Invoices::GIVING_SUMMARY_OPTION, $stored_text );
	}

	/**
	 * Statement periods cached before the summary existed carry no first payment, so
	 * they are worked out again rather than dating the summary to nothing.
	 */
	public function test_periods_cached_without_a_first_payment_are_worked_out_again() {
		$this->create_order( [ 'date' => ( $this->year - 1 ) . '-03-01 12:00:00' ] );
		$periods = My_Account_Invoices::get_statement_periods( $this->reader_id );
		$key     = ( new ReflectionMethod( My_Account_Invoices::class, 'get_periods_cache_key' ) );
		$key->setAccessible( true );
		wp_cache_set(
			$key->invoke( null, $this->reader_id ),
			[
				'timezone' => wp_timezone_string(),
				'periods'  => $periods,
			],
			My_Account_Invoices::CACHE_GROUP
		);

		$this->assertSame( strtotime( ( $this->year - 1 ) . '-03-01 12:00:00 UTC' ), My_Account_Invoices::get_giving_summary( $this->reader_id )['since'] );
	}
}
