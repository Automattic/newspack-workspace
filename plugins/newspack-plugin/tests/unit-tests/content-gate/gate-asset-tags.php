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
		'newspack-content_gate-block-patterns',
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
	 *
	 * Two of the stylesheets staged beside these are not asserted, and removing
	 * either leaves this suite green. `Newspack_UI_Theme_Style::print_css()`, which
	 * carries a block theme's accent color onto the gate's buttons, answers only on
	 * a theme that declares support and with global styles behind it. The
	 * Responsive Container's visibility rules come from a class `Blocks::init()`
	 * loads behind `wp_is_block_theme()`, so it is absent here, and the staging
	 * call is guarded on that.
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
		// The gate patterns' own stylesheet. Hooked on `wp_enqueue_scripts`, which a
		// canvas document never fires, so it has to be staged by name.
		$this->assertStringContainsString( 'content-gate-block-patterns.css', $tags );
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
		// The reader-data payload decides the `localStorage` prefix this page reads and
		// writes under. Without it `store.ts` falls back to a shorter prefix that is also
		// a prefix of the real one, which a clear would take with it.
		$this->assertSame( 1, substr_count( $first, 'var newspack_reader_data' ) );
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
	 * A gate layout holding no checkout leaves the checkout dialog out of the footer.
	 *
	 * What this pins is `render_modal_markup()`'s own guard: it emits nothing until
	 * a checkout button's render sets the flag. The other renderer this getter
	 * calls, `render_variation_selection()`, returns at `function_exists( 'WC' )`,
	 * and WooCommerce is mocked only in the separate process this suite runs the
	 * cart mock in, so its half is unexercised here.
	 *
	 * The assertion names the dialog, because the getter also prints the reader-auth
	 * modals, which a registration gate needs with no checkout anywhere in sight. An
	 * empty string would say nothing about the guard this test is named for.
	 */
	public function test_footer_markup_leaves_the_checkout_dialog_out_without_a_checkout() {
		$this->assertFalse( function_exists( 'WC' ), 'WooCommerce in this process would make the assertion below prove nothing.' );
		$this->assertStringNotContainsString( 'id="newspack_modal_checkout"', Content_Gate::get_gate_footer_markup() );
	}

	/**
	 * The footer carries the four reader-auth modals the gate's scripts open.
	 *
	 * They print on `wp_footer`, which a canvas document never fires. Without them an
	 * existing reader who submits the gate's registration form gets no dialog, no
	 * message and no way to carry on with a password, and a `#signin_modal` link in the
	 * stock paywall patterns does nothing on the page, which has no site header to sign
	 * in from either.
	 *
	 * The verification and confirmation modals exclude each other on one setting, so the
	 * markup is read twice: `verify_new_reader_accounts` picks which of the two a reader
	 * meets. Dropping any of the three calls asserted below leaves this red.
	 *
	 * The fourth, `render_newsletters_signup_modal()`, is not pinned here. It returns at
	 * `use_custom_lists` and again on an empty list, so reaching its markup needs that
	 * setting on and an ESP with lists behind it, which is more than this suite stands up.
	 * Its absence from the footer would pass this test.
	 */
	public function test_footer_markup_carries_the_reader_auth_modals() {
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );

		add_filter( 'newspack_show_post_registration_verification', '__return_true' );
		$verifying = Content_Gate::get_gate_footer_markup();
		remove_filter( 'newspack_show_post_registration_verification', '__return_true' );

		add_filter( 'newspack_show_post_registration_verification', '__return_false' );
		$confirming = Content_Gate::get_gate_footer_markup();
		remove_filter( 'newspack_show_post_registration_verification', '__return_false' );

		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );

		$this->assertStringContainsString( 'newspack-reader-auth-modal', $verifying, 'the sign-in modal an existing reader is shown' );
		$this->assertStringContainsString( 'data-send-otp', $verifying, 'the verification modal a new account is verified in' );
		$this->assertStringContainsString( 'data-confirm-register', $confirming, 'the confirmation modal, which stands in where verification is off' );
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
