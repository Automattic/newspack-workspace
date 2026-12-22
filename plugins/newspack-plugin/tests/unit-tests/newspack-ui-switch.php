<?php
/**
 * Tests for the Newspack UI switch.
 *
 * @package Newspack\Tests
 */

use Newspack\Newspack_UI;

/**
 * Test the switch markup.
 *
 * @group newspack-ui-switch
 */
class Newspack_Test_UI_Switch extends WP_UnitTestCase {

	/**
	 * Without icons the switch is a labeled checkbox with the switch role and a track screen readers skip.
	 */
	public function test_plain_switch() {
		$output = Newspack_UI::get_switch( [ 'label' => 'Weekly digest' ] );

		$this->assertSame( 1, substr_count( $output, '<label class="newspack-ui__switch">' ) );
		$this->assertStringContainsString( '<span class="newspack-ui__switch__label">Weekly digest</span>', $output );
		$this->assertStringContainsString( '<input type="checkbox" role="switch" class="newspack-ui__switch__input" autocomplete="off">', $output );
		$this->assertStringContainsString( '<span class="newspack-ui__switch__track" aria-hidden="true">', $output );
		$this->assertStringNotContainsString( 'newspack-ui__switch--icons', $output );
		$this->assertStringNotContainsString( 'style=', $output );
	}

	/**
	 * Two icons become two images of the same kind, one for each state.
	 */
	public function test_switch_with_two_icons() {
		$output = Newspack_UI::get_switch(
			[
				'label'    => 'Dark mode',
				'icon_off' => 'shadow',
				'icon_on'  => 'moon',
			]
		);

		$this->assertStringContainsString( 'class="newspack-ui__switch newspack-ui__switch--icons"', $output );
		$this->assertMatchesRegularExpression( '/icon-off: url\(&quot;data:image\/svg\+xml,[^;]*svg-icon--shadow[^;]*&quot;\); --newspack-ui-switch-icon-on: url\(&quot;data:image\/svg\+xml,[^;]*svg-icon--moon/', $output );
		$this->assertStringNotContainsString( '<svg', $output );
		$this->assertSame( 2, substr_count( $output, rawurlencode( 'stroke-width="1.75"' ) ) );
	}

	/**
	 * An icon whose paths set no fill of their own still paints as a mask.
	 */
	public function test_icons_without_their_own_fill_are_visible() {
		$output = Newspack_UI::get_switch(
			[
				'label'    => 'Notify by email',
				'icon_off' => 'globe',
				'icon_on'  => 'email',
			]
		);

		$this->assertStringContainsString( 'newspack-ui__switch--icons', $output );
		$this->assertStringNotContainsString( rawurlencode( 'fill="none"' ), $output );
	}

	/**
	 * One icon alone, or a name that isn't an icon, is refused and the switch stays plain.
	 *
	 * @dataProvider data_incomplete_icons
	 *
	 * @param array $icons Icon arguments.
	 */
	public function test_incomplete_icons_are_refused( array $icons ) {
		$this->setExpectedIncorrectUsage( 'Newspack\Newspack_UI::get_switch' );
		$output = Newspack_UI::get_switch( array_merge( [ 'label' => 'Dark mode' ], $icons ) );

		$this->assertStringContainsString( 'role="switch"', $output );
		$this->assertStringNotContainsString( 'newspack-ui__switch--icons', $output );
		$this->assertStringNotContainsString( 'style=', $output );
	}

	/**
	 * Icon arguments that don't make a pair.
	 *
	 * @return array
	 */
	public function data_incomplete_icons(): array {
		return [
			'off only'     => [ [ 'icon_off' => 'shadow' ] ],
			'on only'      => [ [ 'icon_on' => 'moon' ] ],
			'unknown icon' => [
				[
					'icon_off' => 'shadow',
					'icon_on'  => 'not-an-icon',
				],
			],
		];
	}

	/**
	 * A switch always has a name.
	 */
	public function test_label_is_required() {
		$this->setExpectedIncorrectUsage( 'Newspack\Newspack_UI::get_switch' );
		$this->assertSame( '', Newspack_UI::get_switch( [] ) );
	}

	/**
	 * A hidden label stays inside the label element, for screen readers.
	 */
	public function test_hidden_label() {
		$output = Newspack_UI::get_switch(
			[
				'label'      => 'Dark mode',
				'hide_label' => true,
			]
		);

		$this->assertStringContainsString( '<span class="newspack-ui__switch__label screen-reader-text">Dark mode</span>', $output );
		$this->assertStringNotContainsString( 'aria-label', $output );
	}

	/**
	 * Form attributes, state and extra classes reach the markup, escaped.
	 */
	public function test_attributes_are_printed_and_escaped() {
		$output = Newspack_UI::get_switch(
			[
				'label'    => '<b>News</b>',
				'class'    => 'my-switch',
				'id'       => 'digest',
				'name'     => 'digest',
				'value'    => '"1"',
				'checked'  => true,
				'disabled' => true,
			]
		);

		$this->assertStringContainsString( 'class="newspack-ui__switch my-switch"', $output );
		$this->assertStringContainsString( ' id="digest" name="digest" value="&quot;1&quot;" checked disabled>', $output );
		$this->assertStringContainsString( '&lt;b&gt;News&lt;/b&gt;', $output );
	}
}
