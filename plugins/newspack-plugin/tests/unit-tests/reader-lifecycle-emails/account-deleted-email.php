<?php
/**
 * Tests the "Account Deleted" email.
 *
 * @package Newspack\Tests
 */

use Newspack\Account_Deleted_Email;

require_once __DIR__ . '/../../mocks/newsletters-mocks.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

/**
 * Tests that a reader deleting their own account gets a confirmation, and an admin deletion doesn't.
 *
 * @group account-deleted-email
 */
class Newspack_Test_Account_Deleted_Email extends WP_UnitTestCase {
	use Lifecycle_Email_Test_Helpers;

	/**
	 * Publish the email.
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
		Account_Deleted_Email::reset();
		$this->create_email_post( Account_Deleted_Email::EMAIL_TYPE, 'Your account has been deleted', '<p>Deleted from *SITE_TITLE*</p>' );
		Newspack\Emails::reset_email_configs_cache();
	}

	/**
	 * Clean up.
	 */
	public function tear_down() {
		$this->tear_down_lifecycle_emails();
		Account_Deleted_Email::reset();
		parent::tear_down();
	}

	/**
	 * A reader deleting their account from My Account gets one confirmation at the address they had.
	 */
	public function test_reader_deletion_sends_confirmation() {
		$reader = self::factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'leaving@example.com',
			]
		);
		wp_delete_user( $reader );
		do_action( 'newspack_after_delete_account', $reader );

		$this->assertSame( 1, $this->sent_count() );
		$this->assertSame( 'leaving@example.com', $this->last_sent()->to[0][0] );
		$this->assertSame( 'Your account has been deleted', $this->last_sent()->subject );

		do_action( 'newspack_after_delete_account', $reader );
		$this->assertSame( 1, $this->sent_count(), 'One email per deletion.' );
	}

	/**
	 * An admin deleting a user in wp-admin sends nothing.
	 */
	public function test_admin_deletion_sends_nothing() {
		$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_delete_user( $reader );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * A deletion that didn't go through sends nothing.
	 */
	public function test_failed_deletion_sends_nothing() {
		$reader = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		Account_Deleted_Email::remember_reader( $reader );
		$this->assertFalse( Account_Deleted_Email::send( $reader ) );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * The email goes out in the reader's language.
	 */
	public function test_uses_the_readers_locale() {
		$reader = self::factory()->user->create(
			[
				'role'   => 'subscriber',
				'locale' => 'de_DE',
			]
		);
		$locales = [];
		add_filter(
			'newspack_email_locale',
			function ( $locale ) use ( &$locales ) {
				$locales[] = $locale;
				return $locale;
			},
			99
		);
		wp_delete_user( $reader );
		do_action( 'newspack_after_delete_account', $reader );
		remove_all_filters( 'newspack_email_locale' );
		$this->assertSame( [ 'de_DE' ], $locales );
	}
}
