<?php
/**
 * Tests the redirect from the address of the removed Components Demo page.
 *
 * @package Newspack\Tests
 */

use Newspack\Wizards;

/**
 * Components Demo redirect test case.
 *
 * @group wizards
 * @covers \Newspack\Wizards::redirect_components_demo
 */
class Components_Demo_Redirect_Test extends WP_UnitTestCase {

	/**
	 * Clean up the requested page.
	 */
	public function tear_down() {
		unset( $GLOBALS['plugin_page'] );
		parent::tear_down();
	}

	/**
	 * Request an admin page WordPress rejects and return where it redirects to.
	 *
	 * @param string $page Requested page slug.
	 * @param string $role Role of the current user.
	 * @param string $hook Hook WordPress fires before showing the error.
	 * @return string|null Redirect location, or null if there was no redirect.
	 */
	private function get_redirect_location( $page, $role, $hook = 'wp_admin_page_not_found' ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		$GLOBALS['plugin_page'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$redirect_location = null;
		add_filter(
			'wp_redirect',
			function ( $location ) use ( &$redirect_location ) { // phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn
				$redirect_location = $location;
				throw new \Exception( 'Redirected.' );
			}
		);
		try {
			do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		} catch ( \Exception $exception ) {
			$this->assertSame( 'Redirected.', $exception->getMessage() );
		}
		return $redirect_location;
	}

	/**
	 * An administrator with an old bookmark reaches the design system site,
	 * whichever error their WordPress version would show.
	 *
	 * @testWith ["wp_admin_page_not_found"]
	 *           ["admin_page_access_denied"]
	 *
	 * @param string $hook Hook WordPress fires before showing the error.
	 */
	public function test_administrator_is_sent_to_the_design_system_site( $hook ) {
		$this->assertSame(
			'https://npds.space.fast/',
			$this->get_redirect_location( 'newspack-components-demo', 'administrator', $hook )
		);
	}

	/**
	 * Users who could not open the demo page still get the error.
	 */
	public function test_other_roles_are_not_redirected() {
		$this->assertNull( $this->get_redirect_location( 'newspack-components-demo', 'editor' ) );
	}

	/**
	 * Other rejected pages keep their error.
	 */
	public function test_other_rejected_pages_are_not_redirected() {
		$this->assertNull( $this->get_redirect_location( 'some-other-page', 'administrator' ) );
	}
}
