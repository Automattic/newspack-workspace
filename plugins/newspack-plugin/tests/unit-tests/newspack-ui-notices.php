<?php
/**
 * Tests for newspack-ui snackbar notices.
 *
 * @package Newspack\Tests
 */

use Newspack\Newspack_UI;

/**
 * Test how snackbar notices print.
 *
 * @group Newspack_UI_Notices
 */
class Newspack_Test_UI_Notices extends WP_UnitTestCase {

	/**
	 * Empty the notice queue.
	 */
	public function tear_down(): void {
		$queue = new ReflectionProperty( Newspack_UI::class, 'notices' );
		$queue->setValue( null, [] );
		parent::tear_down();
	}

	/**
	 * Print the queued notices.
	 *
	 * @return string The printed markup.
	 */
	private function print_notices(): string {
		ob_start();
		Newspack_UI::print_notices();
		return ob_get_clean();
	}

	/**
	 * The printed notices without the CSS for pages without JavaScript.
	 *
	 * @param string $html Printed notices.
	 * @return string
	 */
	private function without_noscript( string $html ): string {
		return preg_replace( '#<noscript>.*?</noscript>#s', '', $html );
	}

	/**
	 * An error stays until the reader closes it, even when a caller asks for it to hide.
	 */
	public function test_errors_stay_until_closed(): void {
		Newspack_UI::add_notice(
			'We couldn\'t update your newsletter preferences.',
			[
				'type'     => 'error',
				'autohide' => true,
			]
		);
		Newspack_UI::add_notice( 'Something went wrong.', 'error' );

		$html = $this->without_noscript( $this->print_notices() );

		$this->assertSame( 2, substr_count( $html, 'data-autohide="false"' ) );
		$this->assertSame( 2, substr_count( $html, 'newspack-ui__snackbar__close' ) );
	}

	/**
	 * The CSS the page applies only when JavaScript is off.
	 *
	 * @param string $html Printed notices.
	 * @return string
	 */
	private function noscript_css( string $html ): string {
		return preg_match( '#<noscript><style>(.*?)</style></noscript>#s', $html, $matches ) ? $matches[1] : '';
	}

	/**
	 * Without JavaScript, nothing adds `active`, so CSS that applies only with scripting
	 * off shows the notices that open on load, and hides the close button that needs it.
	 */
	public function test_notices_open_on_load_show_without_javascript(): void {
		Newspack_UI::add_notice( 'You signed up for The Docket.' );

		$css = $this->noscript_css( $this->print_notices() );

		$this->assertStringContainsString( '.newspack-ui__snackbar__item[data-active-on-load="true"]{', $css );
		$this->assertMatchesRegularExpression( '#\[data-active-on-load="true"\]\{[^}]*opacity:1#', $css );
		$this->assertMatchesRegularExpression( '#\[data-active-on-load="true"\] \.newspack-ui__snackbar__close\{[^}]*display:none#', $css );
	}

	/**
	 * Without JavaScript, a notice that hides on its own fades out after the same delay,
	 * ending hidden; one that waits for the reader has no such rule.
	 */
	public function test_notices_that_hide_on_their_own_fade_out_without_javascript(): void {
		Newspack_UI::add_notice( 'You signed up for The Docket.' );
		Newspack_UI::add_notice( 'Something went wrong.', 'error' );

		$html = $this->print_notices();
		$css  = $this->noscript_css( $html );

		$this->assertSame( 1, substr_count( $this->without_noscript( $html ), 'data-autohide="true"' ) );
		$this->assertMatchesRegularExpression( '#\[data-autohide="true"\]\{[^}]*animation:[^}]*' . Newspack_UI::SNACKBAR_AUTOHIDE_DELAY . 'ms[^}]*forwards#', $css );
		$this->assertMatchesRegularExpression( '#@keyframes [\w-]+\{to\{[^}]*visibility:hidden#', $css );
		$this->assertMatchesRegularExpression( '#prefers-reduced-motion:reduce\)\{[^{]*\[data-autohide="true"\]\{animation-duration:0s#', $css );
		$this->assertStringNotContainsString( '[data-autohide="false"]', $css );
	}
}
