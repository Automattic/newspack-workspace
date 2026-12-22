<?php
/**
 * Tests for the countdown banner each audience of readers gets.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Metering;
use Newspack\Metering_Countdown;
use Newspack\Reader_Activation;
use Newspack\Site_Meter;

/**
 * Tests for the countdown banner each audience of readers gets.
 */
class Test_Metering_Countdown_Audiences extends \WP_UnitTestCase {

	/**
	 * Start every test as a signed-out reader.
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( 0 );
	}

	/**
	 * Drop what a test added.
	 */
	public function tear_down(): void {
		$this->set_banner_enabled( null );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Set the per-request answer to whether the banner shows.
	 *
	 * @param bool|null $is_enabled The answer, or null to have it worked out again.
	 */
	private function set_banner_enabled( ?bool $is_enabled ): void {
		$memo = new \ReflectionProperty( Metering_Countdown::class, 'is_enabled' );
		$memo->setAccessible( true );
		$memo->setValue( null, $is_enabled );
	}

	/**
	 * Put the reader in front of a gate giving signed-out readers 3 views a week and
	 * signed-in readers 10 a month.
	 *
	 * @param bool $require_verification Whether the registration wall holds unverified readers.
	 *
	 * @return int Gate ID.
	 */
	private function stand_at_gate( bool $require_verification = false ): int {
		$gate_id = Content_Gate::create_gate( [ 'title' => 'Banner gate' ] );
		Content_Gate::update_gate_settings(
			$gate_id,
			[
				'title'         => 'Banner gate',
				'status'        => 'publish',
				'priority'      => 0,
				'registration'  => [
					'active'               => true,
					'require_verification' => $require_verification,
					'metering'             => [ 'enabled' => true ],
				],
				'custom_access' => [
					'active'   => true,
					'metering' => [ 'enabled' => true ],
				],
			]
		);
		Site_Meter::update_settings(
			[
				'anonymous_count'   => 3,
				'registered_count'  => 10,
				'anonymous_period'  => 'week',
				'registered_period' => 'month',
			]
		);
		update_option( Site_Meter::ADOPTED_OPTION, 1 );
		add_filter(
			'newspack_content_gate_post_id',
			function () use ( $gate_id ) {
				return $gate_id;
			}
		);
		return $gate_id;
	}

	/**
	 * Print the banner for the current reader and return its text and markup.
	 *
	 * @return string
	 */
	private function get_banner_markup(): string {
		$this->set_banner_enabled( true );
		ob_start();
		Metering_Countdown::print_cta();
		return ob_get_clean();
	}

	/**
	 * Settings saved for both audiences apply to each, until one of them saves its own.
	 */
	public function test_settings_saved_for_both_audiences_apply_to_each(): void {
		update_option( Metering_Countdown::OPTION_PREFIX . 'enabled', 1 );
		update_option( Metering_Countdown::OPTION_PREFIX . 'cta_label', 'Support us.' );

		foreach ( Metering_Countdown::get_settings_by_audience() as $settings ) {
			$this->assertSame( 1, $settings['enabled'] );
			$this->assertSame( 'Support us.', $settings['cta_label'] );
		}

		Metering_Countdown::update_settings(
			Site_Meter::AUDIENCE_REGISTERED,
			[
				'enabled'   => false,
				'cta_label' => 'Thanks for registering.',
			]
		);

		$settings = Metering_Countdown::get_settings_by_audience();
		$this->assertSame( 0, $settings['registered']['enabled'] );
		$this->assertSame( 'Thanks for registering.', $settings['registered']['cta_label'] );
		$this->assertSame( 1, $settings['anonymous']['enabled'], 'The signed-out banner keeps the saved settings' );
		$this->assertSame( 'Support us.', $settings['anonymous']['cta_label'], 'The signed-out banner keeps the saved settings' );
	}

	/**
	 * Each reader gets their own audience's message, allowance and period, and only a
	 * signed-out reader gets a link to sign in.
	 */
	public function test_each_audience_gets_its_own_banner(): void {
		$this->stand_at_gate();
		Metering_Countdown::update_settings( Site_Meter::AUDIENCE_ANONYMOUS, [ 'cta_label' => 'Join us.' ] );
		Metering_Countdown::update_settings( Site_Meter::AUDIENCE_REGISTERED, [ 'cta_label' => 'Thanks for registering.' ] );
		$filtered_audiences = [];
		add_filter(
			'newspack_countdown_banner_countdown_message',
			function ( $message, $views, $total_views, $period, $audience ) use ( &$filtered_audiences ) {
				$filtered_audiences[] = $audience;
				return $message;
			},
			10,
			5
		);

		$signed_out = $this->get_banner_markup();
		$this->assertStringContainsString( 'Join us.', $signed_out );
		$this->assertStringContainsString( '3</span> free articles this week', $signed_out );
		$this->assertStringContainsString( '<a href="#signin_modal">Sign in or register</a>', $signed_out );

		wp_set_current_user( self::factory()->user->create() );
		$signed_in = $this->get_banner_markup();
		$this->assertStringContainsString( 'Thanks for registering.', $signed_in );
		$this->assertStringContainsString( '10</span> free articles this month', $signed_in );
		$this->assertStringNotContainsString( 'Sign in or register', $signed_in );

		$this->assertSame( [ 'anonymous', 'registered' ], $filtered_audiences );
	}

	/**
	 * A button that opens the sign-in modal replaces the link to the same form.
	 */
	public function test_the_sign_in_button_replaces_the_link(): void {
		$this->stand_at_gate();
		Metering_Countdown::update_settings(
			Site_Meter::AUDIENCE_ANONYMOUS,
			[
				'cta_type'     => 'signin',
				'button_label' => 'Create a free account',
			]
		);

		$markup = $this->get_banner_markup();

		$this->assertStringContainsString( 'Create a free account', $markup );
		$this->assertStringNotContainsString( 'Sign in or register', $markup );
	}

	/**
	 * A signed-in reader held at a registration wall is still at the signed-out
	 * allowance, so they belong to that audience until they verify.
	 */
	public function test_an_unverified_reader_at_the_wall_is_in_the_signed_out_audience(): void {
		$gate_id = $this->stand_at_gate( true );
		$reader  = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		update_user_meta( $reader, Reader_Activation::READER, true );
		wp_set_current_user( $reader );

		$this->assertSame( 'anonymous', Metering::get_current_audience( $gate_id ) );

		Reader_Activation::set_reader_verified( $reader );

		$this->assertSame( 'registered', Metering::get_current_audience( $gate_id ) );
	}

	/**
	 * Turning one audience's banner off leaves the other's on.
	 */
	public function test_a_banner_is_turned_off_for_one_audience(): void {
		$this->stand_at_gate();
		add_filter( 'newspack_is_post_restricted', '__return_true' );
		Metering_Countdown::update_settings( Site_Meter::AUDIENCE_ANONYMOUS, [ 'enabled' => true ] );
		$this->go_to( get_permalink( self::factory()->post->create() ) );

		$this->assertTrue( (bool) Metering_Countdown::is_enabled() );

		wp_set_current_user( self::factory()->user->create() );
		$this->set_banner_enabled( null );
		$this->assertFalse( (bool) Metering_Countdown::is_enabled() );
	}

	/**
	 * The Metering page saves the audiences a request carries and leaves the other alone.
	 */
	public function test_the_endpoint_saves_only_the_audience_it_was_sent(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new \WP_REST_Request( 'POST', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience-access-control/countdown-banner' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( [ 'registered' => [ 'button_label' => 'Upgrade' ] ] ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Upgrade', $response->get_data()['registered']['button_label'] );
		$this->assertSame( 'Subscribe now', $response->get_data()['anonymous']['button_label'] );
	}

	/**
	 * The Woo Memberships screen has one banner form, which applies to every reader.
	 */
	public function test_the_memberships_form_saves_both_banners(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$request = new \WP_REST_Request( 'POST', '/' . NEWSPACK_API_NAMESPACE . '/wizard/newspack-audience/content-gating' );
		$request->set_body_params( [ 'countdown_banner' => [ 'cta_label' => 'Members read more.' ] ] );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Members read more.', $response->get_data()['countdown_banner']['cta_label'] );
		foreach ( Metering_Countdown::get_settings_by_audience() as $settings ) {
			$this->assertSame( 'Members read more.', $settings['cta_label'] );
		}
	}
}
