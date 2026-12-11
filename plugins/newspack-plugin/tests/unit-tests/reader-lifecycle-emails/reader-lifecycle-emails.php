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
 * Tests subject placeholders, sending, the template builder and preview samples.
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
	 * A subject fills the site URL as well as the site title.
	 */
	public function test_subject_fills_the_site_url() {
		$this->assertSame( 'News from ' . get_bloginfo( 'wpurl' ), Emails::get_email_subject( 'News from *SITE_URL*' ) );
	}

	/**
	 * A sent email's subject has its placeholders filled.
	 */
	public function test_sent_subject_is_filled() {
		$this->create_email_post( self::TYPE, 'Your *RECURRING_TYPE* will continue', '<p>*RECURRING_TYPE*</p>' );
		Emails::send_email(
			self::TYPE,
			'reader@example.test',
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
	 * Nothing is sent while the email is turned off.
	 */
	public function test_send_skips_an_email_that_is_off() {
		$this->create_email_post( self::TYPE, 'Subject', '<p>Body</p>', 'draft' );
		$called = false;
		$sent   = Reader_Lifecycle_Emails::send(
			self::TYPE,
			'reader@example.test',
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
	 * A change run as an admin action counts as one until it returns, even when it throws.
	 */
	public function test_run_as_admin_action() {
		$this->assertFalse( Reader_Lifecycle_Emails::is_admin_action() );
		$this->assertTrue(
			Reader_Lifecycle_Emails::run_as_admin_action(
				function () {
					return Reader_Lifecycle_Emails::is_admin_action();
				}
			)
		);
		$this->assertFalse( Reader_Lifecycle_Emails::is_admin_action() );

		try {
			Reader_Lifecycle_Emails::run_as_admin_action(
				function () {
					throw new RuntimeException( 'Declined' );
				}
			);
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Declined', $e->getMessage() );
		}
		$this->assertFalse( Reader_Lifecycle_Emails::is_admin_action() );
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

		$with_subject = Email_Template::build(
			[
				'title'   => 'Heading',
				'subject' => 'Subject line',
				'footer'  => '%s',
			]
		);
		$this->assertSame( 'Subject line', $with_subject['post_title'] );
		$this->assertStringContainsString( '>Heading</h2>', $with_subject['email_html'] );
	}

	/**
	 * The subscription emails' templates hold whole sentences per type rather than
	 * splicing in the word for a subscription or a donation.
	 */
	public function test_templates_use_whole_sentences() {
		foreach ( [ 'access-ending', 'payment-failed', 'subscription-restarted' ] as $name ) {
			$template = include dirname( NEWSPACK_PLUGIN_FILE ) . '/includes/templates/reader-revenue-emails/' . $name . '.php';
			foreach ( [ 'post_title', 'post_content', 'email_html' ] as $part ) {
				$this->assertStringNotContainsString( '*RECURRING_TYPE*', $template[ $part ], "$name $part" );
			}
			$this->assertStringContainsString( '*FOOTER_NOTE*', $template['post_content'], $name );
			$this->assertStringContainsString( '*FOOTER_NOTE*', $template['email_html'], $name );
		}
	}

	/**
	 * The preview fills the placeholders these emails add.
	 */
	public function test_preview_samples() {
		$substitutions = apply_filters( 'newspack_email_preview_substitutions', Email_Preview::get_sample_substitutions(), 0 );
		foreach ( [ '*RECURRING_TYPE*', '*END_DATE*', '*NEXT_PAYMENT_DATE*', '*STATEMENT_YEAR*', '*ENDING_TITLE*', '*RESTARTED_TITLE*', '*FAILED_NEXT_STEP*' ] as $token ) {
			$this->assertNotEmpty( $substitutions['html'][ $token ] ?? '', $token );
		}
		foreach ( [ '*DONATION_TOTAL*', '*ENDING_MESSAGE*', '*RESTARTED_MESSAGE*', '*FAILED_MESSAGE*', '*FOOTER_NOTE*' ] as $token ) {
			$this->assertNotEmpty( $substitutions['raw'][ $token ] ?? '', $token );
		}
		foreach ( [ '*PAYMENT_URL*', '*STATEMENT_URL*' ] as $token ) {
			$this->assertArrayHasKey( $token, $substitutions['url'] );
		}
		$this->assertStringContainsString( 'style="color:' . \Newspack\newspack_get_theme_colors()['primary_text_color'] . ' !important"', $substitutions['raw']['*FOOTER_NOTE*'] );
	}
}
