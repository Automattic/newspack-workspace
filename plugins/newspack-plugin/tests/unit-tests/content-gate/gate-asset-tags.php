<?php
/**
 * Tests the assets the gate hands to a page that never calls `wp_head`.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;
use Newspack\Recaptcha;

/**
 * Tests Content_Gate::get_gate_document_assets().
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
	 * The gate's own handles, dropped before each test so it starts clean.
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
	 * Start each test without the gate's handles.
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
	 * The head carries the stylesheets the gate's markup needs.
	 *
	 * The registration block's matters most: it hides the honeypot field and the
	 * success message.
	 */
	public function test_head_carries_the_gates_stylesheets() {
		$head = Content_Gate::get_gate_document_assets()['head'];

		$this->assertMatchesRegularExpression( "/<link rel='stylesheet'[^>]*reader-registration-block\.css/", $head );
		$this->assertStringContainsString( 'content-gate.css', $head );
		$this->assertStringContainsString( 'newspack-ui.css', $head );
		$this->assertStringContainsString( 'content-gate-block-patterns.css', $head );
		// By handle, because core sometimes inlines this one.
		$this->assertStringContainsString( 'wp-block-library', $head );
	}

	/**
	 * The body carries the scripts the gate's form needs, each payload once.
	 */
	public function test_body_carries_the_gates_scripts() {
		$body = Content_Gate::get_gate_document_assets()['body'];

		foreach ( [ 'reader-registration-block.js', 'reader-activation.js', 'commons.js', 'content-gate.js', 'newspack-ui.js' ] as $script ) {
			$this->assertStringContainsString( $script, $body );
		}
		// Without newspack_reader_data this page uses the wrong localStorage prefix.
		foreach ( [ 'newspack_ras_config', 'newspack_content_gate', 'newspack_reader_data', 'newspackUIData' ] as $payload ) {
			$this->assertSame( 1, substr_count( $body, "var $payload" ), "$payload should print once." );
		}
	}

	/**
	 * With a captcha configured, the page carries it. Sign-up is refused without its token.
	 */
	public function test_captcha_is_carried_when_configured() {
		$this->with_a_captcha(
			function () {
				$this->assertTrue( Recaptcha::can_use_captcha(), 'The fixture should configure a usable captcha.' );

				$assets = Content_Gate::get_gate_document_assets();
				$this->assertStringContainsString( 'recaptcha/api.js', $assets['body'], "Google's own script." );
				$this->assertStringContainsString( 'recaptcha.js', $assets['body'], 'The client that writes the token into the form.' );
				$this->assertStringContainsString( 'newspack_recaptcha_data', $assets['body'], 'The site key the client reads.' );
				$this->assertStringContainsString( 'recaptcha.css', $assets['head'] );
			}
		);
	}

	/**
	 * Without a captcha, nothing of Google's loads.
	 */
	public function test_captcha_is_left_out_when_not_configured() {
		$this->assertFalse( Recaptcha::can_use_captcha(), 'The suite should start without a captcha.' );

		$this->assertDoesNotMatchRegularExpression( '/<script[^>]*recaptcha/', Content_Gate::get_gate_document_assets()['body'] );
	}

	/**
	 * Assets the layout's own blocks enqueued are carried too, even if one was already
	 * printed into output that was thrown away.
	 */
	public function test_assets_from_the_layouts_blocks_are_carried() {
		wp_enqueue_style( 'wp-block-columns' );
		wp_enqueue_script( 'newspack-blocks-modal', 'https://example.org/modal.js', [], '1.0', true );
		ob_start();
		wp_print_styles( 'wp-block-columns' );
		ob_end_clean();

		$assets = Content_Gate::get_gate_document_assets();

		$this->assertStringContainsString( 'blocks/columns/style', $assets['head'] );
		$this->assertStringContainsString( 'modal.js', $assets['body'] );
	}

	/**
	 * With gating off, there is nothing to carry.
	 */
	public function test_assets_are_empty_when_gating_is_off() {
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		try {
			$this->assertSame(
				[
					'head' => '',
					'body' => '',
				],
				Content_Gate::get_gate_document_assets()
			);
		} finally {
			remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		}
	}

	/**
	 * The head carries the layout's own spacing rules. Without them its columns stack.
	 */
	public function test_head_carries_the_layouts_block_support_css() {
		wp_style_engine_get_styles(
			[ 'spacing' => [ 'padding' => [ 'top' => '37px' ] ] ],
			[
				'context'  => 'block-supports',
				'selector' => '.wp-container-gate-asset-tags-test',
			]
		);

		$head = Content_Gate::get_gate_document_assets()['head'];

		$this->assertStringContainsString( '.wp-container-gate-asset-tags-test', $head );
		$this->assertStringContainsString( '37px', $head );
	}

	/**
	 * The body carries the reader-auth dialogs, so an existing reader can sign in.
	 *
	 * One setting picks between the verification and confirmation dialogs, so this reads
	 * the markup twice. The newsletters dialog isn't covered: it needs an ESP with lists.
	 */
	public function test_body_carries_the_reader_auth_dialogs() {
		add_filter( 'newspack_reader_activation_enabled', '__return_true' );

		add_filter( 'newspack_show_post_registration_verification', '__return_true' );
		$verifying = Content_Gate::get_gate_document_assets()['body'];
		remove_filter( 'newspack_show_post_registration_verification', '__return_true' );

		add_filter( 'newspack_show_post_registration_verification', '__return_false' );
		$confirming = Content_Gate::get_gate_document_assets()['body'];
		remove_filter( 'newspack_show_post_registration_verification', '__return_false' );

		remove_filter( 'newspack_reader_activation_enabled', '__return_true' );

		$this->assertStringContainsString( 'newspack-reader-auth-modal', $verifying, 'the sign-in dialog' );
		$this->assertStringContainsString( 'data-send-otp', $verifying, 'the verification dialog' );
		$this->assertStringContainsString( 'data-confirm-register', $confirming, 'the confirmation dialog' );
	}

	/**
	 * The body carries the checkout dialog, with every element modal.js looks for.
	 */
	public function test_body_carries_the_checkout_dialog() {
		// What a checkout button sets as it renders. Newspack_Request_Memo_Reset clears it.
		$flag = new \ReflectionProperty( \Newspack_Blocks\Modal_Checkout::class, 'has_modal' );
		$flag->setValue( null, true );

		$body = Content_Gate::get_gate_document_assets()['body'];

		foreach ( [ 'id="newspack_modal_checkout"', 'newspack-ui__modal__content', 'newspack-ui__spinner', 'newspack-ui__modal__close' ] as $element ) {
			$this->assertStringContainsString( $element, $body );
		}
	}
}
