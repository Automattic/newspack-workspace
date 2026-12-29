<?php
/**
 * Tests for the data the Readers screen receives as window.newspackSubscribers.
 *
 * @package Newspack\Tests
 */

use Newspack\Capabilities;
use Newspack\CSV_Exports;
use Newspack\Subscribers_Wizard;

require_once dirname( __DIR__, 3 ) . '/mocks/wc-mocks.php';

/**
 * The script data says whether the current user may export, and carries the
 * export settings only to a user who may.
 *
 * @group subscribers-wizard
 */
class Test_Subscribers_Wizard_Script_Data extends WP_UnitTestCase {

	/**
	 * Supply what the Readers export needs and the test env lacks. Neither can
	 * be undone in this process, so only tests in a separate process call this.
	 */
	private function stub_readers_export_requirements() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test-only stub, isolated to a separate process.
		}
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * An admin with both capabilities gets the export settings. Without
	 * manage_woocommerce the screen gets canExport false and no export key.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_subscribers_script_data_can_export() {
		$this->stub_readers_export_requirements();
		// The payload's plan check reads the WooCommerce mock stores.
		global $subscriptions_database, $products_database, $orders_database;
		$subscriptions_database = [];
		$products_database      = [];
		$orders_database        = [];
		$wizard = new Subscribers_Wizard();

		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );
		wp_get_current_user()->add_cap( 'manage_woocommerce' );
		$this->assertTrue( current_user_can( Capabilities::MANAGE_ACCESS_CONTROL ) );

		$data = $wizard->get_script_data();
		$this->assertTrue( $data['canExport'] );
		$this->assertSame( CSV_Exports::AJAX_ACTION, $data['export']['action'] );
		$this->assertSame( CSV_Exports::STOP_AJAX_ACTION, $data['export']['stopAction'] );
		$this->assertNotFalse( wp_verify_nonce( $data['export']['nonce'], CSV_Exports::AJAX_NONCE_ACTION ), 'The nonce is the one the export handler checks.' );
		$this->assertSame( admin_url( 'admin-ajax.php' ), $data['export']['ajaxUrl'] );
		$this->assertSame( CSV_Exports::MAX_CUSTOM_DATE_FORMAT_LENGTH, $data['export']['maxCustomDateFormatLength'] );
		$this->assertSame( CSV_Exports::get_modal_options()['delimiters'], $data['export']['delimiters'] );
		$this->assertSame( CSV_Exports::get_modal_options()['dateFormats'], $data['export']['dateFormats'] );
		// No product is print here, so the dialog gets the notice's data.
		$this->assertFalse( $data['export']['printProducts']['hasAny'] );
		$this->assertSame( CSV_Exports::get_modal_options()['printProducts'], $data['export']['printProducts'] );

		wp_get_current_user()->remove_cap( 'manage_woocommerce' );
		$data = $wizard->get_script_data();
		$this->assertFalse( $data['canExport'] );
		$this->assertArrayNotHasKey( 'export', $data );
	}
}
