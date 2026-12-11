<?php
/**
 * Tests the assets the gate carries to a render that calls no `wp_head`.
 *
 * NPPD-2150: the WooCommerce email editor's front-end canvas builds a whole
 * document without firing `wp_enqueue_scripts` or `wp_footer`, so the gate
 * reached the reader as unstyled markup with no scripts behind its form.
 * `Editor_Bootstrap::add_gate_assets()` in newspack-newsletters splices what
 * these return into that document.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Recaptcha;

/**
 * The gate's stylesheets and scripts, as the tags that load them.
 *
 * @group content-gate
 */
class Test_Gate_Asset_Tags extends \WP_UnitTestCase {

	/**
	 * The feature constant is process-wide once defined.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		if ( ! defined( 'NEWSPACK_CONTENT_GATES' ) ) {
			define( 'NEWSPACK_CONTENT_GATES', true );
		}
	}

	/**
	 * Configure a reCAPTCHA, run the callback, put the settings back.
	 *
	 * @param callable $callback What to run with a captcha configured.
	 *
	 * @return void
	 */
	private function with_a_captcha( callable $callback ) {
		$credentials = get_option( 'newspack_recaptcha_credentials' );
		update_option( 'newspack_recaptcha_use_captcha', 1 );
		update_option( 'newspack_recaptcha_version', 'v3' );
		update_option(
			'newspack_recaptcha_credentials',
			[
				'v3' => [
					'site_key'    => 'test-site-key',
					'site_secret' => 'test-site-secret',
				],
			]
		);
		// A handle keeps the dependencies it was registered with, and another test
		// in this class has already staged this chain with no captcha configured.
		// A real request stages it once, after reading these settings.
		wp_deregister_script( 'newspack-reader-activation' );
		wp_deregister_script( 'newspack-reader-registration-block' );
		try {
			$callback();
		} finally {
			wp_deregister_script( 'newspack-reader-activation' );
			wp_deregister_script( 'newspack-reader-registration-block' );
			update_option( 'newspack_recaptcha_use_captcha', 0 );
			if ( false === $credentials ) {
				delete_option( 'newspack_recaptcha_credentials' );
			} else {
				update_option( 'newspack_recaptcha_credentials', $credentials );
			}
		}
	}

	/**
	 * Every stylesheet the gate's markup reads, as a tag the browser can follow.
	 *
	 * The registration block's is the one with teeth: it holds the rules that
	 * keep the honeypot input and the response and success boxes out of sight.
	 * A reader who can see the honeypot fills in a second email field and has
	 * the submission refused as a bot; a reader who can see the success box is
	 * told about an account nobody created.
	 */
	public function test_style_tags_carry_the_stylesheets_the_gate_reads() {
		$tags = Content_Gate::get_gate_style_tags();

		$this->assertStringContainsString( 'reader-registration-block.css', $tags );
		$this->assertStringContainsString( 'content-gate.css', $tags );
		$this->assertStringContainsString( 'newspack-ui.css', $tags );
		// Core's block stylesheet, for the classes a gate layout's blocks carry.
		// By handle, because core prints this one as a link or inlines it into the
		// document depending on what else the request has asked for.
		$this->assertStringContainsString( 'wp-block-library', $tags );
	}

	/**
	 * Tags the browser follows, so the stylesheets stay files it can cache and
	 * read whole: the container query the registration form's layout turns on is
	 * the kind of rule an email CSS inliner drops.
	 */
	public function test_style_tags_are_links_the_browser_follows() {
		$tags = Content_Gate::get_gate_style_tags();

		$this->assertMatchesRegularExpression( "/<link rel='stylesheet'[^>]*reader-registration-block\.css/", $tags );
	}

	/**
	 * The registration form's script, and the reader activation library it is
	 * built on. A gate's call to action is a form, and the form is what the
	 * reader came to the page for.
	 */
	public function test_script_tags_carry_the_registration_chain() {
		$tags = Content_Gate::get_gate_script_tags();

		$this->assertStringContainsString( 'reader-registration-block.js', $tags );
		$this->assertStringContainsString( 'reader-activation.js', $tags );
		// The shared modules both read at runtime.
		$this->assertStringContainsString( 'commons.js', $tags );
	}

	/**
	 * A site with a captcha configured gets the captcha's scripts too, and the
	 * stylesheet that places the badge.
	 *
	 * This is the launch-blocking one. `process_form()` verifies the token before
	 * it reads the email address, and `Recaptcha::verify_captcha()` refuses the
	 * submission the moment the token is empty. Nothing but Google's script and
	 * the client that calls it puts that token in the form, so without these the
	 * gate's sign-up cannot be completed at all.
	 */
	public function test_script_tags_carry_the_captcha_when_one_is_configured() {
		$this->with_a_captcha(
			function () {
				$this->assertTrue( Recaptcha::can_use_captcha(), 'The fixture should configure a usable captcha.' );

				$scripts = Content_Gate::get_gate_script_tags();
				$this->assertStringContainsString( 'recaptcha/api.js', $scripts, "Google's own script." );
				$this->assertStringContainsString( 'recaptcha.js', $scripts, 'The client that writes the token into the form.' );
				$this->assertStringContainsString( 'newspack_recaptcha_data', $scripts, 'The site key the client reads.' );

				$this->assertStringContainsString( 'recaptcha.css', Content_Gate::get_gate_style_tags() );
			}
		);
	}

	/**
	 * No captcha configured: nothing of Google's is asked for.
	 */
	public function test_script_tags_leave_the_captcha_out_without_one() {
		$this->assertFalse( Recaptcha::can_use_captcha(), 'The suite should start without a captcha.' );

		$this->assertStringNotContainsString( 'recaptcha', Content_Gate::get_gate_script_tags() );
	}

	/**
	 * Gating off: the page renders no gate, so it needs none of this.
	 */
	public function test_asset_tags_are_empty_when_gating_enforces_nothing() {
		// Audience Management, which the suite leaves on. Everything a gate hands
		// the reader off to needs it, so a gate without it goes inert.
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		try {
			$this->assertSame( '', Content_Gate::get_gate_style_tags() );
			$this->assertSame( '', Content_Gate::get_gate_script_tags() );
		} finally {
			remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		}
	}
}
