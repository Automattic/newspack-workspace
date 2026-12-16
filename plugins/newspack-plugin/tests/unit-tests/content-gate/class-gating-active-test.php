<?php
/**
 * Tests for whether Access Control is available and enforcing.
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
}
