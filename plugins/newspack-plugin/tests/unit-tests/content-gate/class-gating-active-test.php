<?php
/**
 * Tests for whether Access Control is enforcing.
 *
 * @package Newspack\Tests
 */

use Newspack\Content_Gate;

/**
 * Access Control runs on every site, and enforcement follows Audience Management.
 *
 * @group Content_Gate
 */
class Gating_Active_Test extends WP_UnitTestCase {

	/**
	 * A filter callback that returns nothing reads as gating off rather than
	 * throwing: the check runs on every page render.
	 */
	public function test_a_null_audience_management_filter_reads_as_gating_off() {
		add_filter( 'newspack_reader_activation_enabled', '__return_null' );
		$this->assertFalse( Content_Gate::is_gating_active() );
	}
}
