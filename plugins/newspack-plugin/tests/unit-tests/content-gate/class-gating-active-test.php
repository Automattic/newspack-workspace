<?php
/**
 * Tests for whether Access Control is available and enforcing.
 *
 * @package Newspack\Tests
 */

use Newspack\Content_Gate;

/**
 * Access Control runs on every site, and enforcement follows Audience Management
 * unless a site switches it off.
 *
 * @group Content_Gate
 */
class Gating_Active_Test extends WP_UnitTestCase {

	/**
	 * Access Control is available without the retired `NEWSPACK_CONTENT_GATES`
	 * constant. Isolated because other test classes still define the constant,
	 * and a definition can't be undone within a process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_access_control_is_available_without_the_constant() {
		$this->assertFalse( defined( 'NEWSPACK_CONTENT_GATES' ), 'Precondition: the constant is undefined.' );
		$this->assertTrue( Content_Gate::is_newspack_feature_enabled() );
		$this->assertTrue( Content_Gate::is_gating_active(), 'With Audience Management on, gating is active.' );
	}

	/**
	 * The filter is a per-site switch that stands gating down.
	 */
	public function test_filter_stands_gating_down() {
		add_filter( 'newspack_content_gate_is_gating_active', '__return_false' );
		$this->assertFalse( Content_Gate::is_gating_active() );
	}

	/**
	 * The filter cannot turn gating on without Audience Management: a gate enforced
	 * without it locks readers out with no way in.
	 */
	public function test_filter_cannot_enable_gating_without_audience_management() {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		add_filter( 'newspack_content_gate_is_gating_active', '__return_true' );
		$this->assertFalse( Content_Gate::is_gating_active() );
	}
}
