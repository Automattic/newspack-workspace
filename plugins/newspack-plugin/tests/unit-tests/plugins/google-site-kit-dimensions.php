<?php
/**
 * Tests conditional GA4 custom dimension provisioning.
 *
 * @package Newspack\Tests
 */

use Newspack\GA4_Custom_Dimensions;

/**
 * GA4 caps event-scoped custom dimensions at 50 and at least one publisher has
 * hit it, so a dimension that never fires must not spend a slot.
 *
 * @group GoogleSiteKit_Dimensions
 */
class Newspack_Test_GoogleSiteKit_Dimensions extends WP_UnitTestCase {

	/**
	 * The always-on dimensions are unaffected by the feature flag. `is_reader` and
	 * `logged_in` ride gtag's `config` call on every event, whatever the site runs.
	 */
	public function test_core_dimensions_are_always_provisioned() {
		$dimensions = GA4_Custom_Dimensions::get_dimensions();
		$this->assertArrayHasKey( 'is_reader', $dimensions );
		$this->assertArrayHasKey( 'logged_in', $dimensions );
	}

	/**
	 * `access_source` only fires on sites running Access Control, so that is
	 * where it registers.
	 */
	public function test_access_source_is_provisioned_with_access_control_on() {
		$dimensions = GA4_Custom_Dimensions::get_dimensions();

		$this->assertArrayHasKey( 'access_source', $dimensions );
		$this->assertSame( 'Access Source', $dimensions['access_source'] );
	}
}
