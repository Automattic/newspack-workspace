<?php
/**
 * Class Test Subscription Email Verification
 *
 * @package Newspack_Newsletters
 */

/**
 * Which user a password reset marks as verified for subscription management.
 */
class Subscription_Email_Verification_Test extends WP_UnitTestCase {
	/**
	 * A password reset for the signed-in user verifies their email.
	 */
	public function test_reset_of_own_password_verifies_email() {
		$user = get_userdata( self::factory()->user->create() );
		wp_set_current_user( $user->ID );

		do_action( 'password_reset', $user, 'New&Password1' );

		$this->assertTrue( Newspack_Newsletters_Subscription::is_email_verified( $user->ID ) );
	}

	/**
	 * A password reset for another user doesn't verify the signed-in user's email.
	 */
	public function test_reset_of_another_users_password_does_not_verify_current_user() {
		$reset_user   = get_userdata( self::factory()->user->create() );
		$current_user = self::factory()->user->create();
		wp_set_current_user( $current_user );

		do_action( 'password_reset', $reset_user, 'New&Password1' );

		$this->assertFalse( Newspack_Newsletters_Subscription::is_email_verified( $current_user ) );
		$this->assertFalse( Newspack_Newsletters_Subscription::is_email_verified( $reset_user->ID ) );
	}
}
