<?php
/**
 * Tests the campaign field RevEngine adds to the Donate block.
 *
 * @package Newspack\Tests
 */

use Newspack\NRH;

/**
 * Tests the campaign field RevEngine adds to the Donate block.
 */
class Newspack_Test_NRH_Campaign_Field extends WP_UnitTestCase {
	/**
	 * The field carries the campaign as its value.
	 */
	public function test_campaign_field_carries_the_campaign() {
		$this->assertSame(
			'<input type="hidden" name="campaign" value="spring-drive"/>',
			NRH::get_campaign_field( 'spring-drive' )
		);
	}

	/**
	 * A campaign with square brackets stays text after the content filters run,
	 * and the field still submits the same value.
	 */
	public function test_campaign_field_keeps_bracketed_text_as_text() {
		$calls = 0;
		add_shortcode(
			'newspack_test_probe',
			function () use ( &$calls ) {
				++$calls;
				return 'probe output';
			}
		);

		$campaign = '[newspack_test_probe x=1]';
		$markup   = '<form>' . NRH::get_campaign_field( $campaign ) . '</form>';
		$output   = do_shortcode( do_shortcode( $markup ) );
		remove_shortcode( 'newspack_test_probe' );

		$this->assertSame( 0, $calls );
		$this->assertSame( $markup, $output );
		$this->assertSame( 1, preg_match( '/value="([^"]*)"/', $markup, $matches ) );
		$this->assertStringNotContainsString( '[', $matches[1] );
		$this->assertStringNotContainsString( ']', $matches[1] );
		$this->assertSame( $campaign, html_entity_decode( $matches[1], ENT_QUOTES ) );
	}

	/**
	 * A missing campaign gives an empty value, not an error.
	 */
	public function test_campaign_field_accepts_a_null_campaign() {
		$this->assertSame( '<input type="hidden" name="campaign" value=""/>', NRH::get_campaign_field( null ) );
	}
}
