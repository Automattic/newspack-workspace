<?php
/**
 * Tests the Receipt and Welcome transactional emails on non-donation orders (NPPM-3213).
 *
 * @package Newspack\Tests
 */

use Newspack\Donations;
use Newspack\Emails;
use Newspack\My_Account_Invoices;
use Newspack\Reader_Revenue_Emails;
use Newspack\WooCommerce_Connection;

require_once __DIR__ . '/../../mocks/wc-mocks.php';

/**
 * Both reader-revenue transactional emails used to share a single gate: the
 * order had to contain a Newspack donation product. A membership or
 * subscription purchase matched neither, so the reader fell through to
 * WooCommerce's own Completed Order email and the publisher saw no signal.
 *
 * @group transactional_emails
 */
class Newspack_Test_WooCommerce_Connection_Transactional_Emails extends WP_UnitTestCase {
	/**
	 * Clear the cancellation email's per-request state, which outlives a test.
	 */
	public function tear_down() {
		foreach ( [ 'cancellation_emails_sent', 'subscriptions_being_erased' ] as $property ) {
			$reflection = new ReflectionProperty( WooCommerce_Connection::class, $property );
			$reflection->setAccessible( true );
			$reflection->setValue( null, [] );
		}
		parent::tear_down();
	}

	/**
	 * Reset the mock registries before each test.
	 */
	public function set_up() {
		parent::set_up();
		global $orders_database, $products_database, $subscriptions_database;
		$orders_database        = [];
		$products_database      = [];
		$subscriptions_database = [];
		reset_phpmailer_instance();
		Emails::reset_email_configs_cache();
		Donations::reset_flagged_donation_product_ids_cache();
	}

	/**
	 * Register the reader-revenue email configs the sender reads, so
	 * Emails::can_send_email() resolves to a published email post.
	 */
	private function enable_reader_revenue_emails() {
		add_filter(
			'newspack_email_configs',
			function ( $configs ) {
				$configs[ Reader_Revenue_Emails::EMAIL_TYPES['RECEIPT'] ] = [
					'name'        => Reader_Revenue_Emails::EMAIL_TYPES['RECEIPT'],
					'label'       => 'Receipt',
					'description' => 'Test receipt email.',
					'template'    => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/receipt.php',
					'category'    => 'reader-revenue',
				];
				$configs[ Reader_Revenue_Emails::EMAIL_TYPES['WELCOME'] ] = [
					'name'        => Reader_Revenue_Emails::EMAIL_TYPES['WELCOME'],
					'label'       => 'Welcome',
					'description' => 'Test welcome email.',
					'template'    => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/welcome.php',
					'category'    => 'reader-revenue',
				];
				return $configs;
			}
		);
		Emails::reset_email_configs_cache();
	}

	/**
	 * Remove both reader-revenue configs, so can_send_email() is false for
	 * each — the publisher's "email disabled" state, as far as the sender
	 * can observe it.
	 */
	private function disable_reader_revenue_emails() {
		add_filter(
			'newspack_email_configs',
			function ( $configs ) {
				unset( $configs[ Reader_Revenue_Emails::EMAIL_TYPES['RECEIPT'] ] );
				unset( $configs[ Reader_Revenue_Emails::EMAIL_TYPES['WELCOME'] ] );
				return $configs;
			},
			99
		);
		Emails::reset_email_configs_cache();
	}

	/**
	 * *BILLING_FREQUENCY* is an available placeholder rather than part of the
	 * stock template, so a publisher who wants it puts it in their own copy.
	 * Reduce the receipt body to just that placeholder, which is both what the
	 * assertion needs and how the merge field is really used.
	 */
	private function use_billing_frequency_only_receipt_body() {
		// The first send of a request runs the one-time RAS-ACC template
		// migration, which trashes any email post whose modified date still
		// matches its publish date so it regenerates from the source template.
		// A staged body is exactly that shape, so it would be thrown away
		// before the send. Every real site has long since migrated.
		update_option( 'newspack_email_templates_migrated', 'v1' );

		$config = Emails::get_email_config_by_type( Reader_Revenue_Emails::EMAIL_TYPES['RECEIPT'] );
		update_post_meta( $config['post_id'], \Newspack_Newsletters::EMAIL_HTML_META, '<p>*BILLING_FREQUENCY*</p>' );
		Emails::reset_email_configs_cache();
	}

	/**
	 * Stage a product in the mock product registry.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $name       Product name.
	 * @param string $type       WC product type, e.g. 'simple' or 'subscription'.
	 * @param string $period     Subscription period meta ('month', 'year'), if any.
	 *
	 * @return WC_Product The staged product.
	 */
	private function stage_product( $product_id, $name, $type = 'simple', $period = '' ) {
		global $products_database;
		$data = [
			'id'   => $product_id,
			'name' => $name,
			'type' => $type,
		];
		if ( $period ) {
			$data['meta'] = [ '_subscription_period' => $period ];
		}
		$products_database[ $product_id ] = new WC_Product( $data );
		return $products_database[ $product_id ];
	}

	/**
	 * Build a completed order carrying a single line item for the given product.
	 *
	 * @param int    $product_id Product ID for the line item.
	 * @param string $name      Line item name.
	 * @param array  $extra     Extra order data, merged last.
	 *
	 * @return WC_Order The staged order.
	 */
	private function stage_order( $product_id, $name, $extra = [] ) {
		return new WC_Order(
			array_merge(
				[
					'status'        => 'completed',
					'customer_id'   => 1,
					'total'         => 120,
					'date_paid'     => '2026-08-26 12:00:00',
					// Not @example.com: the outbound-mail guard suppresses sends
					// to the placeholder domain while reporting success.
					'billing_email' => 'reader@tests.com',
					'items'         => [
						new WC_Order_Item_Product(
							[
								'name'       => $name,
								'product_id' => $product_id,
								'total'      => 120,
							]
						),
					],
				],
				$extra
			)
		);
	}

	/**
	 * The reported bug: a membership or subscription purchase on a site that
	 * also sells donations sent no Newspack receipt at all.
	 */
	public function test_receipt_sends_for_non_donation_subscription_order() {
		$this->enable_reader_revenue_emails();
		$this->stage_product( 810, 'Membership: Yearly', 'subscription', 'year' );
		$order = $this->stage_order( 810, 'Membership: Yearly' );

		self::assertTrue(
			WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() ),
			'A completed membership order should send the customizable receipt.'
		);
		self::assertTrue(
			$order->meta_exists( '_newspack_receipt_email_sent' ),
			'A successful send must write the sent marker.'
		);
	}

	/**
	 * The Welcome email's own editor notice promises it is sent "when they
	 * register an account during a transaction" — with no mention of donations.
	 */
	public function test_welcome_sends_for_non_donation_order_with_checkout_registration() {
		$this->enable_reader_revenue_emails();
		$this->stage_product( 811, 'Membership: Monthly', 'subscription', 'month' );
		$order = $this->stage_order(
			811,
			'Membership: Monthly',
			[ 'meta' => [ '_newspack_checkout_registration_meta' => [ 'email_address' => 'reader@tests.com' ] ] ]
		);

		self::assertTrue(
			WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() ),
			'A membership order that registered an account should send the welcome email.'
		);
		self::assertTrue(
			$order->meta_exists( '_newspack_welcome_email_sent' ),
			'The welcome email, not the receipt, must be the one recorded as sent.'
		);
		self::assertFalse(
			$order->meta_exists( '_newspack_receipt_email_sent' ),
			'Only one of the two emails should be sent for a given order.'
		);
	}

	/**
	 * The receipt link points to the order's printable invoice and reads "your invoice"
	 * in the default wording, which ends "…a copy of this receipt from %s"; an email
	 * saved with the older "…at %s" sentence keeps "My Account", so it never reads
	 * "at your invoice".
	 *
	 * @dataProvider receipt_link_text_cases
	 *
	 * @param bool   $older_wording Whether the saved email has the older sentence.
	 * @param string $expected      Expected link text.
	 */
	public function test_receipt_link_text_follows_the_saved_wording( bool $older_wording, string $expected ) {
		$this->enable_reader_revenue_emails();
		update_option( 'newspack_email_templates_migrated', 'v1' );
		$config = Emails::get_email_config_by_type( Reader_Revenue_Emails::EMAIL_TYPES['RECEIPT'] );
		if ( $older_wording ) {
			$html = get_post_meta( $config['post_id'], \Newspack_Newsletters::EMAIL_HTML_META, true );
			update_post_meta( $config['post_id'], \Newspack_Newsletters::EMAIL_HTML_META, str_replace( 'copy of this receipt from *RECEIPT_URL*', 'copy of this receipt at *RECEIPT_URL*', $html ) );
		}
		Emails::reset_email_configs_cache();
		$this->stage_product( 815, 'Donation', 'simple' );
		$order = $this->stage_order( 815, 'Donation' );

		WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() );

		$body = quoted_printable_decode( tests_retrieve_phpmailer_instance()->get_sent()->body );
		self::assertSame( 1, preg_match( '#this receipt (from|at) <a href="([^"]*)">' . preg_quote( $expected, '#' ) . '</a>#', $body, $link ) );
		self::assertSame( esc_url( My_Account_Invoices::get_invoice_url( $order ) ), $link[2] );
	}

	/**
	 * Cases for test_receipt_link_text_follows_the_saved_wording().
	 *
	 * @return array
	 */
	public function receipt_link_text_cases(): array {
		return [
			'default wording' => [ false, 'your invoice' ],
			'older wording'   => [ true, 'My Account' ],
		];
	}

	/**
	 * *DATE* follows the site's date format, as the cancellation email's dates
	 * do. It used to be fixed to Y-m-d whatever the site's setting (NPPM-4086).
	 *
	 * @dataProvider receipt_date_format_cases
	 *
	 * @param string $date_format Site date format.
	 * @param string $expected    Expected date in the receipt.
	 */
	public function test_receipt_date_follows_the_site_date_format( string $date_format, string $expected ) {
		update_option( 'date_format', $date_format );
		$this->enable_reader_revenue_emails();
		// Skip the template migration, which would discard the staged body.
		update_option( 'newspack_email_templates_migrated', 'v1' );
		$config = Emails::get_email_config_by_type( Reader_Revenue_Emails::EMAIL_TYPES['RECEIPT'] );
		update_post_meta( $config['post_id'], \Newspack_Newsletters::EMAIL_HTML_META, '<p>*DATE*</p>' );
		Emails::reset_email_configs_cache();
		$this->stage_product( 821, 'Donation' );
		$order = $this->stage_order( 821, 'Donation' );

		WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() );

		$body = quoted_printable_decode( tests_retrieve_phpmailer_instance()->get_sent()->body );
		self::assertStringContainsString( $expected, $body );
		self::assertStringNotContainsString( '2026-08-26', $body, 'The date must not fall back to Y-m-d.' );
	}

	/**
	 * Cases for test_receipt_date_follows_the_site_date_format(). The order is
	 * dated 2026-08-26.
	 *
	 * @return array
	 */
	public function receipt_date_format_cases(): array {
		return [
			'day first'         => [ 'd/m/Y', '26/08/2026' ],
			'WordPress default' => [ 'F j, Y', 'August 26, 2026' ],
		];
	}

	/**
	 * *BILLING_FREQUENCY* used to be resolved from a map of the Newspack
	 * donation product IDs alone, so any other recurring product fell through
	 * to the "One-time" default and a yearly membership was described wrongly.
	 */
	public function test_billing_frequency_reads_period_from_the_line_item() {
		$this->enable_reader_revenue_emails();
		$this->use_billing_frequency_only_receipt_body();
		$this->stage_product( 812, 'Membership: Yearly', 'subscription', 'year' );
		$order = $this->stage_order( 812, 'Membership: Yearly' );

		WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() );

		self::assertStringContainsString(
			'Yearly',
			tests_retrieve_phpmailer_instance()->get_sent()->body,
			'A yearly subscription line item should render its own billing frequency.'
		);
	}

	/**
	 * A one-off purchase has no subscription period to read, and must not
	 * inherit one from WooCommerce Subscriptions' month-shaped defaults.
	 */
	public function test_billing_frequency_is_one_time_for_a_non_subscription_product() {
		$this->enable_reader_revenue_emails();
		$this->use_billing_frequency_only_receipt_body();
		$this->stage_product( 813, 'Single issue' );
		$order = $this->stage_order( 813, 'Single issue' );

		WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() );

		self::assertStringContainsString(
			'One-time',
			tests_retrieve_phpmailer_instance()->get_sent()->body,
			'A simple product should be described as a one-time payment.'
		);
	}

	/**
	 * The sender describes the order's first line item, so an order with no
	 * items has nothing to describe — and dereferencing the missing item
	 * would be fatal.
	 */
	public function test_no_email_is_sent_for_an_order_with_no_items() {
		$this->enable_reader_revenue_emails();
		$order = new WC_Order(
			[
				'status'        => 'completed',
				'customer_id'   => 1,
				'total'         => 0,
				'billing_email' => 'reader@tests.com',
				'items'         => [],
			]
		);

		self::assertFalse(
			WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() ),
			'An order with no line items should send nothing.'
		);
		self::assertFalse(
			$order->meta_exists( '_newspack_receipt_email_sent' ),
			'No sent marker should be written when nothing was sent.'
		);
	}

	/**
	 * The sender's docblock has always claimed the Newspack email goes out
	 * "instead of WooCommerce's default receipt", but nothing suppressed the
	 * WooCommerce one, so the reader received both.
	 */
	public function test_wc_completed_order_email_is_suppressed_once_newspack_has_sent() {
		$this->enable_reader_revenue_emails();
		$this->stage_product( 814, 'Membership: Yearly', 'subscription', 'year' );
		$order = $this->stage_order( 814, 'Membership: Yearly' );

		self::assertTrue(
			WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() ),
			'Precondition: the Newspack email has to actually go out.'
		);
		self::assertFalse(
			WooCommerce_Connection::disable_duplicate_wc_completed_order_email( true, $order ),
			"WooCommerce's Completed Order email should stand down once Newspack has sent its own."
		);
	}

	/**
	 * WooCommerce hands this filter the order instance that carried the status
	 * transition — hydrated before the Newspack send wrote its marker, and never
	 * re-read afterwards. Reading the marker off that instance sees stale meta
	 * and lets the duplicate through, which is what a reader actually received:
	 * the Newspack email, then WooCommerce's Completed Order email a second later.
	 *
	 * The mock cannot show this on its own — wc_get_order() hands back the same
	 * instance the send mutated — so the stale hand-off is staged explicitly.
	 */
	public function test_wc_completed_order_email_is_suppressed_given_a_stale_order_instance() {
		$this->enable_reader_revenue_emails();
		$this->stage_product( 820, 'Membership: Yearly', 'subscription', 'year' );
		$order = $this->stage_order( 820, 'Membership: Yearly' );

		// The instance WooCommerce carries from the status transition into the
		// email trigger, snapshotted before the send the way a real one predates it.
		$in_flight = clone $order;

		self::assertTrue(
			WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() ),
			'Precondition: the Newspack email has to actually go out.'
		);
		self::assertFalse(
			$in_flight->meta_exists( '_newspack_receipt_email_sent' ),
			'Precondition: the in-flight instance must not have seen the marker write.'
		);
		self::assertFalse(
			WooCommerce_Connection::disable_duplicate_wc_completed_order_email( true, $in_flight ),
			"WooCommerce's Completed Order email should stand down on the persisted marker, not on the passed instance's stale meta."
		);
	}

	/**
	 * The reason the suppression reads the sent marker rather than recomputing
	 * whether an email applies: a send that fails leaves the reader with nothing
	 * at all if WooCommerce has already been waved off.
	 */
	public function test_wc_completed_order_email_survives_a_failed_newspack_send() {
		$this->enable_reader_revenue_emails();
		$this->stage_product( 818, 'Membership: Yearly', 'subscription', 'year' );
		$order = $this->stage_order( 818, 'Membership: Yearly' );

		// Fail delivery the way a broken mailer would, short of the send itself.
		add_filter( 'pre_wp_mail', '__return_false' );
		self::assertFalse(
			WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() ),
			'Precondition: the Newspack send has to fail for this to test anything.'
		);
		self::assertFalse(
			$order->meta_exists( '_newspack_receipt_email_sent' ),
			'A failed send must not leave a sent marker behind.'
		);
		self::assertTrue(
			WooCommerce_Connection::disable_duplicate_wc_completed_order_email( true, $order ),
			'A reader must not be left with no receipt at all.'
		);
	}

	/**
	 * Reading the marker only works because the Newspack send runs first. Both
	 * callbacks sit on the same WooCommerce action, so the ordering has to come
	 * from an explicit priority rather than from registration order.
	 */
	public function test_newspack_send_runs_before_the_woocommerce_completed_order_email() {
		$priority = has_filter(
			'woocommerce_order_status_completed_notification',
			[ WooCommerce_Connection::class, 'send_customizable_receipt_email' ]
		);

		self::assertNotFalse( $priority, 'The Newspack sender must be hooked to the completed-order notification.' );
		self::assertLessThan(
			10,
			$priority,
			'WooCommerce triggers its Completed Order email at priority 10; Newspack has to have sent, and written its marker, before then.'
		);
	}

	/**
	 * With the Newspack emails switched off, nothing sends and no marker is
	 * written, so WooCommerce's own email is the reader's only receipt.
	 */
	public function test_wc_completed_order_email_survives_when_newspack_emails_are_disabled() {
		$this->disable_reader_revenue_emails();
		$this->stage_product( 815, 'Membership: Yearly', 'subscription', 'year' );
		$order = $this->stage_order( 815, 'Membership: Yearly' );

		WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() );

		self::assertTrue(
			WooCommerce_Connection::disable_duplicate_wc_completed_order_email( true, $order ),
			'A reader must not be left with no receipt at all.'
		);
	}

	/**
	 * Another filter callback may already have disabled the email; this one
	 * only ever suppresses, never re-enables.
	 */
	public function test_wc_completed_order_email_suppression_does_not_re_enable() {
		$this->enable_reader_revenue_emails();
		$this->stage_product( 816, 'Membership: Yearly', 'subscription', 'year' );
		$order = $this->stage_order( 816, 'Membership: Yearly' );
		WooCommerce_Connection::send_customizable_receipt_email( $order->get_id() );

		self::assertFalse(
			WooCommerce_Connection::disable_duplicate_wc_completed_order_email( false, $order ),
			'An email already disabled upstream must stay disabled.'
		);
	}

	/**
	 * Passed something that is not an order — WooCommerce fires the enabled
	 * filter from contexts without one, such as the settings screen.
	 */
	public function test_wc_completed_order_email_suppression_ignores_a_missing_order() {
		$this->enable_reader_revenue_emails();

		self::assertTrue(
			WooCommerce_Connection::disable_duplicate_wc_completed_order_email( true, null ),
			'With no order to inspect, the filter should leave the setting alone.'
		);
	}

	/**
	 * The suppression is scoped to the reader's copy. The store owner's
	 * notifications are a different audience with a different purpose, and
	 * Newspack sends nothing that replaces them.
	 */
	public function test_store_owner_notifications_are_never_suppressed() {
		$callback = [ WooCommerce_Connection::class, 'disable_duplicate_wc_completed_order_email' ];

		self::assertNotFalse(
			has_filter( 'woocommerce_email_enabled_customer_completed_order', $callback ),
			"The reader's Completed Order email is the one Newspack replaces."
		);
		foreach ( [ 'new_order', 'recipient_completed_order', 'cancelled_order', 'failed_order' ] as $email_id ) {
			self::assertFalse(
				has_filter( 'woocommerce_email_enabled_' . $email_id, $callback ),
				sprintf( 'The %s email is not the reader\'s receipt and must be left alone.', $email_id )
			);
		}
	}

	/**
	 * The cancellation email carried its own copy of the donation-product
	 * frequency map, and it has never been donation-gated — so a cancelled
	 * yearly membership was already being described as one-time.
	 */
	public function test_cancellation_billing_frequency_reads_period_from_the_line_item() {
		add_filter(
			'newspack_email_configs',
			function ( $configs ) {
				$configs[ Reader_Revenue_Emails::EMAIL_TYPES['CANCELLATION'] ] = [
					'name'        => Reader_Revenue_Emails::EMAIL_TYPES['CANCELLATION'],
					'label'       => 'Cancellation',
					'description' => 'Test cancellation email.',
					'template'    => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/cancellation.php',
					'category'    => 'reader-revenue',
				];
				return $configs;
			}
		);
		Emails::reset_email_configs_cache();
		update_option( 'newspack_email_templates_migrated', 'v1' );
		$config = Emails::get_email_config_by_type( Reader_Revenue_Emails::EMAIL_TYPES['CANCELLATION'] );
		update_post_meta( $config['post_id'], \Newspack_Newsletters::EMAIL_HTML_META, '<p>*BILLING_FREQUENCY*</p>' );
		Emails::reset_email_configs_cache();

		$this->stage_product( 817, 'Membership: Yearly', 'subscription', 'year' );
		$subscription = new WC_Subscription(
			[
				'id'            => 9017,
				'status'        => 'cancelled',
				'customer_id'   => 1,
				'total'         => 120,
				'billing_email' => 'reader@tests.com',
				'items'         => [
					new WC_Order_Item_Product(
						[
							'name'       => 'Membership: Yearly',
							'product_id' => 817,
							'total'      => 120,
						]
					),
				],
			]
		);

		WooCommerce_Connection::send_customizable_cancellation_email( $subscription );

		self::assertStringContainsString(
			'Yearly',
			tests_retrieve_phpmailer_instance()->get_sent()->body,
			'A cancelled yearly subscription should be described as yearly.'
		);
	}

	/**
	 * Register the cancellation email config with the given body.
	 *
	 * @param string $body Email HTML.
	 */
	private function enable_cancellation_email( $body = '<p>Cancelled</p>' ) {
		add_filter(
			'newspack_email_configs',
			function ( $configs ) {
				$configs[ Reader_Revenue_Emails::EMAIL_TYPES['CANCELLATION'] ] = [
					'name'        => Reader_Revenue_Emails::EMAIL_TYPES['CANCELLATION'],
					'label'       => 'Cancellation',
					'description' => 'Test cancellation email.',
					'template'    => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/cancellation.php',
					'category'    => 'reader-revenue',
				];
				return $configs;
			}
		);
		Emails::reset_email_configs_cache();
		update_option( 'newspack_email_templates_migrated', 'v1' );
		$config = Emails::get_email_config_by_type( Reader_Revenue_Emails::EMAIL_TYPES['CANCELLATION'] );
		update_post_meta( $config['post_id'], \Newspack_Newsletters::EMAIL_HTML_META, $body );
		Emails::reset_email_configs_cache();
	}

	/**
	 * Stage a cancelled subscription in the mock subscriptions database.
	 *
	 * @param int   $id   Subscription ID.
	 * @param array $meta Subscription meta.
	 *
	 * @return WC_Subscription
	 */
	private function stage_cancelled_subscription( $id, $meta = [] ) {
		global $subscriptions_database;
		$this->stage_product( 818, 'Membership: Monthly', 'subscription', 'month' );
		$subscriptions_database[ $id ] = new WC_Subscription(
			[
				'id'            => $id,
				'status'        => 'cancelled',
				'customer_id'   => 1,
				'total'         => 10,
				'billing_email' => 'reader@tests.com',
				'meta'          => $meta,
				'items'         => [
					new WC_Order_Item_Product(
						[
							'name'       => 'Membership: Monthly',
							'product_id' => 818,
							'total'      => 10,
						]
					),
				],
			]
		);
		return $subscriptions_database[ $id ];
	}

	/**
	 * The status change has already saved the subscription when the email
	 * goes out, so the sent marker has to be saved on its own. Without it,
	 * a later status change sent the reader the email again.
	 */
	public function test_cancellation_email_marker_is_persisted() {
		$this->enable_cancellation_email();
		$subscription = $this->stage_cancelled_subscription( 9018 );

		self::assertTrue( WooCommerce_Connection::send_customizable_cancellation_email( $subscription ) );
		self::assertSame( 1, $subscription->save_meta_data_calls, 'The sent marker must be saved.' );

		// A later status change loads the subscription with its marker.
		reset_phpmailer_instance();
		$reloaded = $this->stage_cancelled_subscription( 9018, $subscription->meta );
		self::assertFalse( WooCommerce_Connection::send_customizable_cancellation_email( $reloaded ) );
		self::assertFalse( tests_retrieve_phpmailer_instance()->get_sent(), 'The reader gets one email per cancellation.' );
	}

	/**
	 * A reader who reactivates a pending cancellation and cancels again
	 * hears about the new cancellation too.
	 */
	public function test_cancellation_email_sends_again_after_reactivation() {
		$this->enable_cancellation_email();
		$subscription = $this->stage_cancelled_subscription( 9022 );
		WooCommerce_Connection::send_customizable_cancellation_email( $subscription );

		do_action( 'woocommerce_subscription_status_pending-cancel_to_active', $subscription ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- WooCommerce Subscriptions' hook.
		self::assertSame( 2, $subscription->save_meta_data_calls, 'The cleared marker must be saved.' );

		reset_phpmailer_instance();
		self::assertTrue( WooCommerce_Connection::send_customizable_cancellation_email( $subscription ) );
		self::assertNotFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * A subscription cancelled to erase the reader's personal data sends the
	 * reader no cancellation email.
	 */
	public function test_no_cancellation_email_when_erasing_personal_data() {
		$this->enable_cancellation_email();
		$subscription = $this->stage_cancelled_subscription( 9019 );

		do_action( 'woocommerce_privacy_before_remove_subscription_personal_data', $subscription );

		self::assertFalse( WooCommerce_Connection::send_customizable_cancellation_email( $subscription ) );
		self::assertFalse( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * WooCommerce Subscriptions 9.4's own reader email stands down for the
	 * cancellation the Newspack email just covered.
	 */
	public function test_wcs_customer_cancelled_email_stands_down_after_newspack_send() {
		$this->enable_cancellation_email();
		$subscription = $this->stage_cancelled_subscription( 9020 );
		WooCommerce_Connection::send_customizable_cancellation_email( $subscription );

		self::assertFalse( WooCommerce_Connection::disable_duplicate_wcs_cancelled_subscription_email( true, $subscription ) );

		// A later status change of the same subscription is WooCommerce's to email about.
		WooCommerce_Connection::forget_cancellation_email_sent( $subscription );
		self::assertTrue( WooCommerce_Connection::disable_duplicate_wcs_cancelled_subscription_email( true, $subscription ) );
	}

	/**
	 * Without a Newspack send for this status change, WooCommerce's email is
	 * the reader's only one: a failed send, or a pending cancellation that
	 * ends early after Newspack's email already went out. The filter never
	 * turns on an email someone else disabled.
	 */
	public function test_wcs_customer_cancelled_email_untouched_without_newspack_send() {
		$subscription = $this->stage_cancelled_subscription( 9021, [ WooCommerce_Connection::CANCELLATION_EMAIL_SENT_META => true ] );

		self::assertTrue( WooCommerce_Connection::disable_duplicate_wcs_cancelled_subscription_email( true, $subscription ) );
		self::assertFalse( WooCommerce_Connection::disable_duplicate_wcs_cancelled_subscription_email( false, $subscription ) );
		self::assertTrue( WooCommerce_Connection::disable_duplicate_wcs_cancelled_subscription_email( true, null ) );
	}

	/**
	 * WooCommerce Subscriptions' email triggers at 10. The Newspack send has
	 * to run before it, and the stand-down has to be cleared only after it.
	 */
	public function test_cancellation_email_hooks_around_wcs_email() {
		self::assertSame(
			5,
			has_action( 'cancelled_subscription_notification', [ WooCommerce_Connection::class, 'send_customizable_cancellation_email' ] )
		);
		self::assertSame(
			10,
			has_filter( 'woocommerce_email_enabled_customer_cancelled_subscription', [ WooCommerce_Connection::class, 'disable_duplicate_wcs_cancelled_subscription_email' ] )
		);
		self::assertGreaterThan(
			10,
			has_action( 'cancelled_subscription_notification', [ WooCommerce_Connection::class, 'forget_cancellation_email_sent' ] ),
			'The stand-down must last until WooCommerce Subscriptions\' email has read it.'
		);
	}
}
