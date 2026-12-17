<?php
/**
 * Tests the invoice and statement settings routes of the Audience Donations wizard.
 *
 * @package Newspack\Tests
 */

use Newspack\My_Account_Invoices;

/**
 * Tests the `/wizard/newspack-audience-donations/billing` routes.
 */
class Newspack_Test_Audience_Donations_Billing extends WP_UnitTestCase {
	const ROUTE = '/newspack/v1/wizard/newspack-audience-donations/billing';

	/**
	 * Register the REST routes and start each test as an administrator.
	 */
	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Clear the saved settings.
	 */
	public function tear_down() {
		delete_option( My_Account_Invoices::FOOTER_OPTION );
		delete_option( My_Account_Invoices::CANCEL_MESSAGE_OPTION );
		delete_option( My_Account_Invoices::GIVING_SUMMARY_OPTION );
		delete_option( My_Account_Invoices::STATEMENTS_OPTION );
		parent::tear_down();
	}

	/**
	 * Reading the settings returns only the invoice and statement settings, not the donations data.
	 */
	public function test_get_returns_only_the_billing_settings() {
		update_option( My_Account_Invoices::FOOTER_OPTION, 'Tax ID 12-3456789' );
		update_option( My_Account_Invoices::CANCEL_MESSAGE_OPTION, 'Thanks for your support.' );

		$response = rest_do_request( new WP_REST_Request( 'GET', self::ROUTE ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'footer'                 => 'Tax ID 12-3456789',
				'cancel_message'         => 'Thanks for your support.',
				'cancel_message_default' => My_Account_Invoices::get_default_cancel_message(),
				'giving_summary'         => true,
				'statements'             => true,
				'donations_for_everyone' => false,
			],
			$response->get_data()
		);
	}

	/**
	 * Saving updates only the fields sent and returns the same shape as reading.
	 */
	public function test_post_saves_the_fields_sent_and_returns_the_settings() {
		update_option( My_Account_Invoices::FOOTER_OPTION, 'Tax ID 12-3456789' );
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_body_params( [ 'cancel_message' => 'Sorry to see you go.' ] );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( My_Account_Invoices::get_settings(), $response->get_data() );
		$this->assertSame( 'Sorry to see you go.', $response->get_data()['cancel_message'] );
		$this->assertSame( 'Tax ID 12-3456789', $response->get_data()['footer'] );
	}

	/**
	 * The giving summary is on until the publisher turns it off, and saving it alone
	 * leaves the other settings as they were.
	 */
	public function test_post_turns_the_giving_summary_off() {
		update_option( My_Account_Invoices::FOOTER_OPTION, 'Tax ID 12-3456789' );
		$this->assertTrue( My_Account_Invoices::shows_giving_summary() );

		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_body_params( [ 'giving_summary' => false ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['giving_summary'] );
		$this->assertFalse( My_Account_Invoices::shows_giving_summary() );
		$this->assertSame( 'Tax ID 12-3456789', $response->get_data()['footer'] );
	}

	/**
	 * Donation statements are on until the publisher turns them off, and saving them
	 * alone leaves the other settings as they were.
	 */
	public function test_post_turns_donation_statements_off() {
		update_option( My_Account_Invoices::FOOTER_OPTION, 'Tax ID 12-3456789' );
		$this->assertTrue( My_Account_Invoices::offers_statements() );

		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_body_params( [ 'statements' => false ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['statements'] );
		$this->assertFalse( My_Account_Invoices::offers_statements() );
		$this->assertTrue( $response->get_data()['giving_summary'] );
		$this->assertSame( 'Tax ID 12-3456789', $response->get_data()['footer'] );

		update_option( My_Account_Invoices::STATEMENTS_OPTION, 'false' );
		$this->assertFalse( My_Account_Invoices::offers_statements(), 'Text saved from the command line reads as a boolean.' );
		$this->assertSame( '0', (string) get_option( My_Account_Invoices::STATEMENTS_OPTION ), 'The saved text is stored as 0.' );
	}

	/**
	 * Readers can neither read nor change the settings.
	 */
	public function test_routes_refuse_users_without_the_wizard_capability() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$post = new WP_REST_Request( 'POST', self::ROUTE );
		$post->set_body_params( [ 'footer' => 'Changed' ] );

		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', self::ROUTE ) )->get_status() );
		$this->assertSame( 403, rest_do_request( $post )->get_status() );
		$this->assertFalse( get_option( My_Account_Invoices::FOOTER_OPTION ) );
	}
}
