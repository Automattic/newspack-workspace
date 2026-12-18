<?php
/**
 * Dark colors of single blocks tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Block_Dark_Colors;
use Newspack_Block_Theme\Dark_Mode;

/**
 * Tests the newspackDark attribute and its render_block filter.
 */
class Test_Block_Dark_Colors extends WP_UnitTestCase {
	/**
	 * Run the filter on a block.
	 *
	 * @param string $name  The block name.
	 * @param array  $attrs The block attributes.
	 * @param string $html  The rendered markup.
	 * @return string
	 */
	private function render( $name, $attrs, $html = '<div class="wp-block-group"><p>Text</p></div>' ) {
		return Block_Dark_Colors::render_block(
			$html,
			[
				'blockName' => $name,
				'attrs'     => $attrs,
			]
		);
	}

	/**
	 * Blocks with color support get the attribute, and blocks that serialize color themselves do not.
	 */
	public function test_attribute_registration() {
		$registry = WP_Block_Type_Registry::get_instance();

		foreach ( [ 'core/group', 'core/paragraph', 'core/button' ] as $name ) {
			$this->assertArrayHasKey( 'newspackDark', $registry->get_registered( $name )->attributes, $name );
		}
		foreach ( [ 'core/cover', 'core/search', 'core/table', 'core/spacer' ] as $name ) {
			$this->assertArrayNotHasKey( 'newspackDark', $registry->get_registered( $name )->attributes, $name );
		}
	}

	/**
	 * Blocks that follow the dark palette are left as they are.
	 *
	 * @dataProvider data_untouched
	 *
	 * @param array $attrs The block attributes.
	 */
	public function test_untouched( $attrs ) {
		$html = '<div class="wp-block-group"><p>Text</p></div>';

		$this->assertSame( $html, $this->render( 'core/group', $attrs, $html ) );
	}

	/**
	 * Attributes that change nothing.
	 *
	 * @return array[]
	 */
	public function data_untouched() {
		return [
			'no colors'             => [ [] ],
			'palette background'    => [ [ 'backgroundColor' => 'contrast' ] ],
			'palette reference'     => [ [ 'style' => [ 'color' => [ 'background' => 'var:preset|color|base-2' ] ] ] ],
			'classic theme slug'    => [ [ 'backgroundColor' => 'dark-gray' ] ],
			'palette text'          => [ [ 'textColor' => 'contrast' ] ],
			'custom text'           => [ [ 'style' => [ 'color' => [ 'text' => '#8a1f1f' ] ] ] ],
			'gradient on the text'  => [
				[
					'style' => [
						'background' => [
							'gradient'       => 'linear-gradient(90deg,#000,#333)',
							'backgroundClip' => 'text',
						],
					],
				],
			],
			'see-through hex'       => [ [ 'style' => [ 'color' => [ 'background' => '#ffffff1a' ] ] ] ],
			'see-through rgba'      => [ [ 'style' => [ 'color' => [ 'background' => 'rgba(255, 255, 255, 0.1)' ] ] ] ],
			'see-through percent'   => [ [ 'style' => [ 'color' => [ 'background' => 'rgb(255 255 255 / 10%)' ] ] ] ],
			'kept light, no fill'   => [ [ 'newspackDark' => [ 'keepLight' => true ] ] ],
			'malformed attribute'   => [ [ 'newspackDark' => 'yes' ] ],
			'nothing but bad input' => [ [ 'newspackDark' => [ 'text' => 'red;} body { display: none' ] ] ],
		];
	}

	/**
	 * Blocks whose own background stays keep the whole light palette.
	 *
	 * @dataProvider data_pinned
	 *
	 * @param array $attrs The block attributes.
	 */
	public function test_pinned( $attrs ) {
		$this->assertSame( '<div class="wp-block-group newspack-keep-light"><p>Text</p></div>', $this->render( 'core/group', $attrs ) );
	}

	/**
	 * Attributes that pin a block.
	 *
	 * @return array[]
	 */
	public function data_pinned() {
		$custom = [ 'color' => [ 'background' => '#fff3c4' ] ];

		return [
			'custom background'        => [ [ 'style' => $custom ] ],
			'custom opaque rgba'       => [ [ 'style' => [ 'color' => [ 'background' => 'rgba(255, 243, 196, 0.9)' ] ] ] ],
			'custom gradient'          => [ [ 'style' => [ 'color' => [ 'gradient' => 'linear-gradient(90deg,#fff,#eee)' ] ] ] ],
			'background gradient'      => [ [ 'style' => [ 'background' => [ 'gradient' => 'linear-gradient(90deg,#fff,#eee)' ] ] ] ],
			'background preset'        => [ [ 'style' => [ 'background' => [ 'gradient' => 'var:preset|gradient|sunrise' ] ] ] ],
			'preset gradient'          => [ [ 'gradient' => 'sunrise' ] ],
			'background image'         => [ [ 'style' => [ 'background' => [ 'backgroundImage' => [ 'url' => 'https://example.com/a.jpg' ] ] ] ] ],
			'core default palette'     => [ [ 'backgroundColor' => 'pale-pink' ] ],
			'palette kept light'       => [
				[
					'backgroundColor' => 'base-2',
					'newspackDark'    => [ 'keepLight' => true ],
				],
			],
			'dark text alone'          => [
				[
					'style'        => $custom,
					'newspackDark' => [ 'text' => '#ffffff' ],
				],
			],
			'dark background rejected' => [
				[
					'style'        => $custom,
					'newspackDark' => [ 'background' => 'url(https://example.com/a.png)' ],
				],
			],
		];
	}

	/**
	 * A cover is always pinned, dark colors or not.
	 */
	public function test_cover_is_pinned() {
		$html = $this->render( 'core/cover', [ 'newspackDark' => [ 'text' => '#ffffff' ] ], '<div class="wp-block-cover"></div>' );

		$this->assertSame( '<div class="wp-block-cover newspack-keep-light"></div>', $html );
	}

	/**
	 * A table with a background is pinned on the table and not on the caption around it.
	 */
	public function test_inner_background_is_pinned_inside() {
		$html = $this->render(
			'core/table',
			[ 'style' => [ 'color' => [ 'background' => '#e7f5fe' ] ] ],
			'<figure class="wp-block-table"><table class="has-background"></table><figcaption>Votes</figcaption></figure>'
		);

		$this->assertSame( '<figure class="wp-block-table"><table class="has-background newspack-keep-light"></table><figcaption>Votes</figcaption></figure>', $html );
	}

	/**
	 * Navigation has no color support but still needs its light text on a custom background.
	 */
	public function test_navigation_background_is_pinned() {
		$html = $this->render( 'core/navigation', [ 'customBackgroundColor' => '#fff3c4' ], '<nav class="wp-block-navigation"></nav>' );

		$this->assertStringContainsString( 'newspack-keep-light', $html );
	}

	/**
	 * Dark colors become classes and custom properties after the block's own style.
	 */
	public function test_dark_colors() {
		$html = $this->render(
			'core/group',
			[
				'style'        => [ 'color' => [ 'background' => '#fff3c4' ] ],
				'newspackDark' => [
					'background' => '#3a2f00',
					'text'       => 'var:preset|color|base',
				],
			],
			'<div class="wp-block-group" style="background-color:#fff3c4"></div>'
		);

		$this->assertStringContainsString( 'class="wp-block-group has-newspack-dark-text has-newspack-dark-background"', $html );
		$this->assertStringContainsString( 'style="background-color:#fff3c4;--newspack--dark--text:var(--newspack--light--base,var(--wp--preset--color--base));--newspack--dark--background:#3a2f00"', $html );
		$this->assertStringNotContainsString( 'newspack-keep-light', $html );
	}

	/**
	 * Gradients the filter accepts and refuses.
	 *
	 * @dataProvider data_gradients
	 *
	 * @param string      $gradient The attribute value.
	 * @param string|null $expected The CSS value, or null when it is refused.
	 */
	public function test_dark_gradient( $gradient, $expected ) {
		$html = $this->render( 'core/group', [ 'newspackDark' => [ 'gradient' => $gradient ] ], '<div></div>' );

		$this->assertSame( null === $expected ? '<div></div>' : '<div class="has-newspack-dark-gradient" style="--newspack--dark--gradient:' . $expected . '"></div>', $html );
	}

	/**
	 * Gradients.
	 *
	 * @return array[]
	 */
	public function data_gradients() {
		return [
			'hex stops'     => [ 'linear-gradient(90deg,#4a1f1f 0%,#1f2f4a 100%)', 'linear-gradient(90deg,#4a1f1f 0%,#1f2f4a 100%)' ],
			'rgb stops'     => [ 'radial-gradient(rgb(0,0,0) 0%,rgba(10,10,10,0.5) 100%)', 'radial-gradient(rgb(0,0,0) 0%,rgba(10,10,10,0.5) 100%)' ],
			'palette stop'  => [ 'linear-gradient(#000,var(--wp--preset--color--accent))', 'linear-gradient(#000,var(--newspack--light--accent,var(--wp--preset--color--accent)))' ],
			'preset'        => [ 'var:preset|gradient|sunrise', 'var(--wp--preset--gradient--sunrise)' ],
			'image'         => [ 'url(https://example.com/a.png)', null ],
			'image inside'  => [ 'linear-gradient(url(https://example.com/a.png),#000)', null ],
			'second value'  => [ 'linear-gradient(#000,#111);color:red', null ],
			'closing brace' => [ 'linear-gradient(#000,#111)}', null ],
		];
	}

	/**
	 * A button with a dark background gets hover and press fills made from it.
	 */
	public function test_button_states() {
		$html = $this->render(
			'core/button',
			[
				'style'        => [ 'color' => [ 'background' => '#b3261e' ] ],
				'newspackDark' => [ 'background' => '#ffa496' ],
			],
			'<div class="wp-block-button"><a class="wp-block-button__link">Donate</a></div>'
		);

		$this->assertStringContainsString( 'wp-block-button has-newspack-dark-background', $html );
		$this->assertMatchesRegularExpression( '/--newspack--dark--background-hover:#[0-9a-f]{6};--newspack--dark--background-pressed:#[0-9a-f]{6}"/', $html );
	}

	/**
	 * A dark background covers every light gradient core can write, and spares one clipped to the text.
	 */
	public function test_dark_background_removes_light_gradient() {
		$selector = array_search( 'background-image: none !important;', Block_Dark_Colors::get_rules(), true );

		$this->assertStringContainsString( '[style*="gradient("]', $selector );
		$this->assertStringContainsString( '[style*="background-image:var(--wp--preset--gradient--"]', $selector );
		$this->assertStringContainsString( '[style*="background-clip:text"]', $selector );

		$html = do_blocks( '<!-- wp:group {"style":{"background":{"gradient":"var:preset|gradient|sunrise"}},"newspackDark":{"background":"#222222"}} --><div class="wp-block-group"></div><!-- /wp:group -->' );
		$this->assertStringContainsString( 'background-image:var(--wp--preset--gradient--sunrise)', $html );
		$this->assertStringContainsString( 'has-newspack-dark-background', $html );
	}

	/**
	 * With dark mode off the markup never changes.
	 */
	public function test_off() {
		update_option( Dark_Mode::OPTION, '0' );
		$html  = '<div class="wp-block-group"></div>';
		$attrs = [
			'style'        => [ 'color' => [ 'background' => '#fff3c4' ] ],
			'newspackDark' => [ 'background' => '#3a2f00' ],
		];

		$this->assertSame( $html, $this->render( 'core/group', $attrs, $html ) );
		$this->assertSame( $html, $this->render( 'core/cover', [], $html ) );
	}
}
