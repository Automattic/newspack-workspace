<?php
/**
 * Tests for the countdown banner's sign-in modal button action.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Metering_Countdown;
use Newspack\Site_Meter;

/**
 * Tests for the countdown banner's sign-in modal button action.
 */
class Test_Metering_Countdown_Signin extends \WP_UnitTestCase {

	/**
	 * Start every test as a signed-out reader with the sign-in action saved.
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( 0 );
		Metering_Countdown::update_settings(
			Site_Meter::AUDIENCE_ANONYMOUS,
			[
				'cta_type'     => 'signin',
				'button_label' => 'Create a free account',
			]
		);
	}

	/**
	 * Drop what a test added.
	 */
	public function tear_down(): void {
		remove_all_filters( 'newspack_reader_activation_enabled' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Print the subscribe button and return its markup.
	 *
	 * @return string
	 */
	private function get_button_markup(): string {
		ob_start();
		Metering_Countdown::print_subscribe_button();
		return trim( ob_get_clean() );
	}

	/**
	 * The sign-in action saves, and an unknown action still falls back to the product checkout.
	 */
	public function test_signin_action_saves(): void {
		$this->assertSame( 'signin', Metering_Countdown::get_settings( Site_Meter::AUDIENCE_ANONYMOUS, 'cta_type' ) );

		Metering_Countdown::update_settings( Site_Meter::AUDIENCE_ANONYMOUS, [ 'cta_type' => 'popup' ] );
		$this->assertSame( 'product', Metering_Countdown::get_settings( Site_Meter::AUDIENCE_ANONYMOUS, 'cta_type' ) );
	}

	/**
	 * A signed-out reader gets a button that opens the sign-in modal, with the saved label.
	 */
	public function test_signed_out_reader_gets_a_button_that_opens_the_modal(): void {
		$markup = $this->get_button_markup();

		$this->assertStringContainsString( 'href="#register_modal"', $markup );
		$this->assertStringContainsString( 'class="newspack-ui__button', $markup );
		$this->assertStringContainsString( '>Create a free account</a>', $markup );
	}

	/**
	 * A signed-in reader has no use for the modal, so gets no button. Sites that saved the
	 * action for both audiences still hold it here.
	 */
	public function test_signed_in_reader_gets_no_button(): void {
		wp_set_current_user( self::factory()->user->create() );
		Metering_Countdown::update_settings( Site_Meter::AUDIENCE_REGISTERED, [ 'cta_type' => 'signin' ] );

		$this->assertSame( '', $this->get_button_markup() );
	}

	/**
	 * Without Audience Management the modal is not on the page, so no button prints.
	 */
	public function test_no_button_without_audience_management(): void {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );

		$this->assertSame( '', $this->get_button_markup() );
	}
}
