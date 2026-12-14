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
	 * The handles staging owns, dropped between tests.
	 *
	 * A register lives for the whole process, and a handle keeps the dependencies
	 * and the localized data it was registered with. Dropping these gives each
	 * test the register a real request starts from, so staging reads that test's
	 * settings and leaves one copy of each payload behind.
	 */
	private const STAGED_HANDLES = [
		'newspack-ui',
		'newspack-content-gate',
		'newspack_commons',
		'newspack-reader-activation',
		'newspack-reader-registration-block',
		'newspack-recaptcha',
		'newspack-recaptcha-api',
	];

	/**
	 * Give each test registers that hold none of the gate's handles.
	 *
	 * The staging flag and Modal_Checkout's footer state are reset for every test in
	 * the suite by Newspack_Request_Memo_Reset, which is where a per-request memo
	 * belongs: a class that resets its own leaves the flag set for every class that
	 * runs after it.
	 */
	public function set_up() {
		parent::set_up();

		foreach ( self::STAGED_HANDLES as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
			wp_dequeue_style( $handle );
			wp_deregister_style( $handle );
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
		// set_up() has already given this test an unstaged register, so the chain
		// is registered from here, after these settings are in place.
		try {
			$callback();
		} finally {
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
	 * Whatever the layout's own blocks asked for, on top of what the gate stages.
	 *
	 * A gate layout is block content a publisher composes, and a block enqueues
	 * its assets as it renders, which on this render has already happened. A
	 * block theme loads core's blocks one stylesheet at a time, so a layout built
	 * from columns and buttons reaches the reader laid out only if what the
	 * render asked for is printed; and a paywall layout's checkout button brings
	 * the modal checkout's script, without which the button does nothing at all.
	 */
	public function test_asset_tags_carry_what_the_layouts_blocks_asked_for() {
		// What a layout built from columns asks for as it renders on a block theme,
		// and a stand-in for the modal checkout the paywall patterns' button
		// brings with it.
		wp_enqueue_style( 'wp-block-columns' );
		wp_enqueue_script( 'newspack-blocks-modal', 'https://example.org/modal.js', [], '1.0', true );

		// Core's own per-block stylesheet, which holds the `display: flex` that
		// lays a columns block out. The handle core prints for `wp-block-library`
		// on a block theme is the common styles alone and has no such rule.
		$this->assertStringContainsString( 'blocks/columns/style', Content_Gate::get_gate_style_tags() );
		$this->assertStringContainsString( 'modal.js', Content_Gate::get_gate_script_tags() );
	}

	/**
	 * The gate's own script, with the payload it reads as it evaluates.
	 *
	 * It stamps the gate's post ID into the layout's forms, wires the email
	 * verification prompt, and reloads the page once a reader registers, which is
	 * what puts the article they signed up for in front of them. The payload is
	 * not optional: the script reads `newspack_content_gate` while the module
	 * evaluates, so without it nothing else in the file runs either.
	 */
	public function test_script_tags_carry_the_gates_own_script() {
		$tags = Content_Gate::get_gate_script_tags();

		$this->assertStringContainsString( 'content-gate.js', $tags );
		$this->assertStringContainsString( 'newspack_content_gate', $tags );
	}

	/**
	 * The newspack-ui script, which the same staging asks for.
	 *
	 * Its stylesheet reaches the document, and the icons the registration form's
	 * notices draw are localized onto the script, so leaving the script behind
	 * renders a refused sign-up's error with no icon in it.
	 */
	public function test_script_tags_carry_the_newspack_ui_script() {
		$tags = Content_Gate::get_gate_script_tags();

		$this->assertStringContainsString( 'newspack-ui.js', $tags );
		$this->assertStringContainsString( 'newspackUIData', $tags );
	}

	/**
	 * Asking for the tags leaves both registers as they were.
	 *
	 * Printing a handle marks it done, and a handle already done prints nothing,
	 * so these getters empty the done list to get every handle and put it back
	 * afterwards. Without that, asking for the tags would decide what the rest of
	 * the request prints, which on a page that does reach `wp_head` would mean
	 * printing everything twice or not at all.
	 */
	public function test_asking_for_the_tags_leaves_the_registers_alone() {
		wp_enqueue_style( 'wp-block-library' );
		ob_start();
		wp_print_styles( 'wp-block-library' );
		ob_end_clean();

		$styles_done  = wp_styles()->done;
		$scripts_done = wp_scripts()->done;

		Content_Gate::get_gate_style_tags();
		Content_Gate::get_gate_script_tags();

		$this->assertSame( $styles_done, wp_styles()->done );
		$this->assertSame( $scripts_done, wp_scripts()->done );
		$this->assertContains( 'wp-block-library', wp_styles()->done, 'A handle printed before should still read as done.' );
	}

	/**
	 * One copy of each payload, however many times the tags are asked for.
	 *
	 * Both getters stage, and `WP_Scripts::localize()` puts another copy in front
	 * of whatever the handle already carries, so staging twice would ship the
	 * reader activation config twice in a document whose whole script payload is
	 * a couple of kilobytes.
	 */
	public function test_each_payload_arrives_once() {
		$first = Content_Gate::get_gate_script_tags();

		$this->assertSame( 1, substr_count( $first, 'var newspack_ras_config' ) );
		$this->assertSame( 1, substr_count( $first, 'var newspack_content_gate' ) );
		// Asked twice, answered the same: neither call consumes the other's tags.
		$this->assertSame( $first, Content_Gate::get_gate_script_tags() );
		$this->assertNotSame( '', trim( $first ) );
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
			$this->assertSame( '', Content_Gate::get_gate_footer_markup() );
		} finally {
			remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		}
	}

	/**
	 * The padding, gaps and flex direction core writes per container while a
	 * layout's blocks render. Core collects those in the style engine's store and
	 * flushes them into a handle from `wp_head` and `wp_footer`, neither of which a
	 * canvas document fires, so without the flush in staging the gate's markup
	 * arrives carrying a `wp-container-*` class that nothing defines and a columns
	 * layout stacks.
	 */
	public function test_style_tags_carry_the_layouts_block_support_css() {
		wp_style_engine_get_styles(
			[ 'spacing' => [ 'padding' => [ 'top' => '37px' ] ] ],
			[
				'context'  => 'block-supports',
				'selector' => '.wp-container-gate-asset-tags-test',
			]
		);

		$tags = Content_Gate::get_gate_style_tags();

		$this->assertStringContainsString( '.wp-container-gate-asset-tags-test', $tags );
		$this->assertStringContainsString( '37px', $tags );
	}

	/**
	 * A gate layout holding no checkout has nothing for the footer, so the
	 * document the canvas assembles is left as it was.
	 *
	 * What this pins is `render_modal_markup()`'s own guard: it emits nothing until
	 * a checkout button's render sets the flag. The other renderer this getter
	 * calls, `render_variation_selection()`, returns at `function_exists( 'WC' )`,
	 * and WooCommerce is mocked only in the separate process this suite runs the
	 * cart mock in. So its half is unexercised here, and an empty string alone
	 * would pass whether or not the guard it is named for works.
	 */
	public function test_footer_markup_is_empty_without_a_checkout() {
		$this->assertFalse( function_exists( 'WC' ), 'WooCommerce in this process would make the assertion below prove nothing.' );
		$this->assertSame( '', Content_Gate::get_gate_footer_markup() );
	}

	/**
	 * The dialog the modal checkout is built around, with every selector the
	 * script reads as it initializes. `modal.js` returns where the dialog is
	 * missing, and reads the content element and the spinner inside it on the
	 * next lines, so markup without those leaves a checkout button whose press
	 * submits a form that has no action.
	 */
	public function test_footer_markup_carries_the_modal_checkout_dialog() {
		$this->with_a_modal_checkout();

		$markup = Content_Gate::get_gate_footer_markup();

		$this->assertStringContainsString( 'id="newspack_modal_checkout"', $markup );
		$this->assertStringContainsString( 'newspack-ui__modal__content', $markup );
		$this->assertStringContainsString( 'newspack-ui__spinner', $markup );
		$this->assertStringContainsString( 'newspack-ui__modal__close', $markup );
	}

	/**
	 * Stand in for a checkout button's render, which is what asks the modal
	 * checkout for its markup. `Modal_Checkout::enqueue_modal()` sets this flag
	 * and needs WooCommerce loaded to reach it; the flag is what the renderer
	 * reads. Newspack_Request_Memo_Reset puts it back before every test in the
	 * suite, this class's and every other's.
	 */
	private function with_a_modal_checkout() {
		$flag = new \ReflectionProperty( \Newspack_Blocks\Modal_Checkout::class, 'has_modal' );
		$flag->setAccessible( true );
		$flag->setValue( null, true );
	}
}
