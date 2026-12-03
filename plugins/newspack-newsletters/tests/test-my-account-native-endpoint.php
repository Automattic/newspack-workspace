<?php
/**
 * Class Test My Account Native Endpoint
 *
 * @package Newspack_Newsletters
 */

// A provider with subscription management and no API behind it.
require_once __DIR__ . '/mocks/class-newspack-newsletters-test-esp.php';

/**
 * The Newsletters endpoint on the My Account page that newspack-plugin renders
 * when WooCommerce is not active.
 *
 * These tests cover the moment newspack-plugin collects the endpoint slugs to
 * build its rewrite rules: early on `init`, when the provider is selected in
 * the options but this plugin has not loaded it yet.
 */
class My_Account_Native_Endpoint_Test extends WP_UnitTestCase {
	/**
	 * Register the test provider.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_newsletters_registered_providers', [ 'Newspack_Newsletters_Test_ESP', 'register' ] );
	}

	/**
	 * Remove the provider.
	 */
	public function tear_down() {
		remove_filter( 'newspack_newsletters_registered_providers', [ 'Newspack_Newsletters_Test_ESP', 'register' ] );
		delete_option( 'newspack_newsletters_service_provider' );
		Newspack_Newsletters::memoize_service_provider();
		parent::tear_down();
	}

	/**
	 * Select a provider the way a request finds it before `init` priority 10:
	 * stored in the option, with no instance loaded yet.
	 *
	 * @param string $slug Provider slug.
	 */
	private function select_provider_without_loading_it( $slug ) {
		Newspack_Newsletters::set_service_provider( '' );
		update_option( 'newspack_newsletters_service_provider', $slug );
		$this->assertNull( Newspack_Newsletters::get_service_provider(), 'The provider should not be loaded yet.' );
	}

	/**
	 * The endpoints newspack-plugin would register.
	 *
	 * @return array
	 */
	private function endpoints() {
		return apply_filters( 'newspack_my_account_endpoints', [] );
	}

	/**
	 * Providers a site can have selected, and whether each gets the endpoint.
	 *
	 * @return array[]
	 */
	public function selected_providers() {
		return [
			'provider with subscription management' => [ 'test_esp', true ],
			'manual provider'                       => [ 'manual', false ],
			'no provider'                           => [ '', false ],
		];
	}

	/**
	 * The endpoint is decided before the provider is loaded, and only a
	 * provider with subscription management gets it.
	 *
	 * @param string $provider_slug   Selected provider slug.
	 * @param bool   $expect_endpoint Whether the endpoint should be added.
	 *
	 * @dataProvider selected_providers
	 */
	public function test_endpoint_is_decided_before_the_provider_is_loaded( $provider_slug, $expect_endpoint ) {
		$this->select_provider_without_loading_it( $provider_slug );

		$this->assertSame(
			$expect_endpoint,
			array_key_exists( Newspack_Newsletters_Subscription::WC_ENDPOINT, $this->endpoints() )
		);
	}

	/**
	 * A loaded provider keeps adding the endpoint, as it does later in the request.
	 */
	public function test_endpoint_is_added_once_the_provider_is_loaded() {
		Newspack_Newsletters::set_service_provider( 'test_esp' );

		$this->assertArrayHasKey( Newspack_Newsletters_Subscription::WC_ENDPOINT, $this->endpoints() );
	}
}
