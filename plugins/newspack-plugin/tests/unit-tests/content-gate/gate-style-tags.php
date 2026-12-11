<?php
/**
 * Tests the stylesheets the gate carries to a render that calls no `wp_head`.
 *
 * NPPD-2150: the WooCommerce email editor's front-end canvas builds a whole
 * document without firing `wp_enqueue_scripts`, so the gate reached the reader
 * as unstyled markup. `Editor_Bootstrap::add_gate_styles()` in
 * newspack-newsletters splices what this returns into that document's head.
 *
 * @package Newspack\Tests\Content_Gate
 */

namespace Newspack\Tests\Content_Gate;

use Newspack\Content_Gate;

/**
 * The gate's stylesheets, as the tags that load them.
 *
 * @group content-gate
 */
class Test_Gate_Style_Tags extends \WP_UnitTestCase {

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
		$this->assertStringContainsString( "id='wp-block-library-css'", $tags );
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
	 * Gating off: the page renders no gate, so it needs none of this.
	 */
	public function test_style_tags_are_empty_when_gating_enforces_nothing() {
		// Audience Management, which the suite leaves on. Everything a gate hands
		// the reader off to needs it, so a gate without it goes inert.
		add_filter( 'newspack_reader_activation_enabled', '__return_false' );
		try {
			$this->assertSame( '', Content_Gate::get_gate_style_tags() );
		} finally {
			remove_filter( 'newspack_reader_activation_enabled', '__return_false' );
		}
	}
}
