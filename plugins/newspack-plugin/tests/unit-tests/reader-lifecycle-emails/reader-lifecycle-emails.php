<?php
/**
 * Tests the plumbing shared by the reader lifecycle emails.
 *
 * @package Newspack\Tests
 */

use Newspack\Email_Template;
use Newspack\Emails;
use Newspack\Reader_Lifecycle_Emails;
use Newspack\Wizards\Newspack\Email_Preview;

require_once __DIR__ . '/../../mocks/newsletters-mocks.php';

/**
 * Tests subject placeholders, the send locale, the template builder and preview samples.
 *
 * @group reader-lifecycle-emails
 */
class Newspack_Test_Reader_Lifecycle_Emails extends WP_UnitTestCase {
	use Lifecycle_Email_Test_Helpers;

	const TYPE = 'lifecycle-test-email';

	/**
	 * Register a test email.
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
		$this->register_email_config(
			function ( $configs ) {
				$configs[ self::TYPE ] = [
					'name'     => self::TYPE,
					'category' => 'reader-revenue',
					'label'    => 'Lifecycle test',
					'template' => dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/payment-failed.php',
				];
				return $configs;
			}
		);
	}

	/**
	 * Remove the test email.
	 */
	public function tear_down() {
		$this->tear_down_lifecycle_emails();
		remove_all_filters( 'newspack_email_locale' );
		parent::tear_down();
	}

	/**
	 * Placeholders and entities in a subject come out as plain text.
	 */
	public function test_subject_placeholders_are_filled() {
		update_option( 'blogname', 'The Daily' );
		$subject = Emails::get_email_subject(
			'Your *RECURRING_TYPE* to *SITE_TITLE* didn&#8217;t renew &amp; *AMOUNT*',
			[
				[
					'template' => '*RECURRING_TYPE*',
					'value'    => 'donation',
				],
				[
					'template' => '*AMOUNT*',
					'value'    => '<span>&#36;</span>5.00',
				],
			]
		);
		$this->assertSame( "Your donation to The Daily didn\u{2019}t renew & $5.00", $subject );
	}

	/**
	 * A sent email's subject has its placeholders filled.
	 */
	public function test_sent_subject_is_filled() {
		$this->create_email_post( self::TYPE, 'Your *RECURRING_TYPE* will continue', '<p>*RECURRING_TYPE*</p>' );
		Emails::send_email(
			self::TYPE,
			'reader@example.com',
			[
				[
					'template' => '*RECURRING_TYPE*',
					'value'    => 'donation',
				],
			]
		);
		$this->assertSame( 'Your donation will continue', $this->last_sent()->subject );
		$this->assertStringContainsString( '<p>donation</p>', $this->last_sent()->body );
	}

	/**
	 * Lifecycle emails go out in the reader's locale, not the current user's.
	 */
	public function test_send_uses_the_readers_locale() {
		$this->create_email_post( self::TYPE, 'Subject', '<p>Body</p>' );
		$locales = [];
		add_filter(
			'newspack_email_locale',
			function ( $locale ) use ( &$locales ) {
				$locales[] = $locale;
				return $locale;
			},
			99
		);
		$sent = Reader_Lifecycle_Emails::send(
			self::TYPE,
			'reader@example.com',
			'fr_FR',
			function () {
				return [];
			}
		);
		$this->assertTrue( $sent );
		$this->assertSame( [ 'fr_FR' ], $locales );
		$this->assertSame( 'en_US', apply_filters( 'newspack_email_locale', 'en_US', self::TYPE, 'reader@example.com' ), 'The locale override is removed after sending.' );
	}

	/**
	 * Nothing is sent while the email is turned off.
	 */
	public function test_send_skips_an_email_that_is_off() {
		$this->create_email_post( self::TYPE, 'Subject', '<p>Body</p>', 'draft' );
		$called = false;
		$sent   = Reader_Lifecycle_Emails::send(
			self::TYPE,
			'reader@example.com',
			'en_US',
			function () use ( &$called ) {
				$called = true;
				return [];
			}
		);
		$this->assertFalse( $sent );
		$this->assertFalse( $called );
		$this->assertSame( 0, $this->sent_count() );
	}

	/**
	 * The template builder lays out the heading, body, button, note and footer.
	 */
	public function test_template_builder() {
		$template = Email_Template::build(
			[
				'title'      => 'Your <b>statement</b>',
				'paragraphs' => [ 'First line.', 'Second line.' ],
				'button'     => [
					'text' => 'View statement',
					'url'  => '*STATEMENT_URL*',
				],
				'note'       => 'Small print.',
				'footer'     => 'Because you donated to %s.',
			]
		);
		$this->assertSame( 'Your <b>statement</b>', $template['post_title'] );
		foreach ( [ 'post_content', 'email_html' ] as $part ) {
			$this->assertStringContainsString( 'First line.', $template[ $part ] );
			$this->assertStringContainsString( 'Second line.', $template[ $part ] );
			$this->assertStringContainsString( 'href="*STATEMENT_URL*"', $template[ $part ] );
			$this->assertStringContainsString( 'View statement', $template[ $part ] );
			$this->assertStringContainsString( 'Small print.', $template[ $part ] );
			$this->assertStringContainsString( '*CONTACT_EMAIL*', $template[ $part ] );
			$this->assertStringContainsString( 'Because you donated to <a ', $template[ $part ] );
		}
		$this->assertStringContainsString( 'Your &lt;b&gt;statement&lt;/b&gt;', $template['email_html'] );

		$without_contact = Email_Template::build(
			[
				'title'   => 'Deleted',
				'footer'  => '%s',
				'contact' => false,
			]
		);
		$this->assertStringNotContainsString( '*CONTACT_EMAIL*', $without_contact['post_content'] );
		$this->assertStringNotContainsString( '*CONTACT_EMAIL*', $without_contact['email_html'] );
		$this->assertStringNotContainsString( 'wp:button', $without_contact['post_content'] );
	}

	/**
	 * The preview fills the placeholders these emails add.
	 */
	public function test_preview_samples() {
		$substitutions = apply_filters( 'newspack_email_preview_substitutions', Email_Preview::get_sample_substitutions(), 0 );
		foreach ( [ '*RECURRING_TYPE*', '*END_DATE*', '*ENDING_DETAIL*', '*NEXT_PAYMENT_DATE*', '*STATEMENT_YEAR*' ] as $token ) {
			$this->assertNotEmpty( $substitutions['html'][ $token ] ?? '', $token );
		}
		foreach ( [ '*PAYMENT_URL*', '*STATEMENT_URL*' ] as $token ) {
			$this->assertArrayHasKey( $token, $substitutions['url'] );
		}
		$this->assertArrayHasKey( '*DONATION_TOTAL*', $substitutions['raw'] );
	}
}
