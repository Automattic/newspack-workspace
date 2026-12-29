<?php
/**
 * Dark colors of single blocks tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Block_Dark_Colors;
use Newspack_Block_Theme\Dark_Mode;
use Newspack_Block_Theme\Dark_Palette;

/**
 * Tests the newspackDark attribute and its render_block filter.
 */
class Test_Block_Dark_Colors extends WP_UnitTestCase {
	const BUTTON_BLOCK = 'newspack-test/button';

	const BUTTON_HTML = '<div class="wp-block-button"><a class="wp-block-button__link has-background wp-element-button">Donate</a></div>';

	/**
	 * Remove the test block.
	 */
	public function tear_down() {
		if ( WP_Block_Type_Registry::get_instance()->is_registered( self::BUTTON_BLOCK ) ) {
			unregister_block_type( self::BUTTON_BLOCK );
		}
		parent::tear_down();
	}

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
			'palette with fallback' => [ [ 'style' => [ 'color' => [ 'background' => 'var(--wp--preset--color--base-2, var(--other-theme-light, #f7f7f7))' ] ] ] ],
			'missing, palette next' => [ [ 'style' => [ 'color' => [ 'background' => 'var(--wp--preset--color--missing, var(--wp--preset--color--base-2, #f7f7f7))' ] ] ] ],
			'missing, see-through'  => [ [ 'style' => [ 'color' => [ 'background' => 'var(--wp--preset--color--missing, transparent)' ] ] ] ],
			'accent contrast'       => [ [ 'style' => [ 'color' => [ 'background' => 'var(--wp--preset--color--accent-contrast, #ffffff)' ] ] ] ],
			'see-through fallback'  => [ [ 'style' => [ 'color' => [ 'background' => 'var(--plugin-tint, transparent)' ] ] ] ],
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
			'property, solid fallback' => [ [ 'style' => [ 'color' => [ 'background' => 'var(--plugin-fill, #fff3c4)' ] ] ] ],
			'property, no fallback'    => [ [ 'style' => [ 'color' => [ 'background' => 'var(--plugin-fill)' ] ] ] ],
			'missing, solid fallback'  => [ [ 'style' => [ 'color' => [ 'background' => 'var(--wp--preset--color--missing, #f7f7f7)' ] ] ] ],
			'fixed color, fallback'    => [ [ 'style' => [ 'color' => [ 'background' => 'var(--wp--preset--color--pale-pink, var(--wp--preset--color--base-2))' ] ] ] ],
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
	 * A footer on a dark palette color keeps the light palette, so it stays dark on the dark page.
	 *
	 * @dataProvider data_footers
	 *
	 * @param array $attrs  The block attributes.
	 * @param bool  $pinned Whether the footer is pinned.
	 */
	public function test_footer_surface( $attrs, $pinned ) {
		$html = $this->render( 'core/group', $attrs );

		$this->assertSame( $pinned, str_contains( $html, 'newspack-keep-light' ) );
	}

	/**
	 * Footers and blocks like them.
	 *
	 * @return array[]
	 */
	public function data_footers() {
		$footer = [ 'className' => 'is-footer' ];
		$picked = [ 'newspackDark' => [ 'background' => 'var:preset|color|base-2' ] ];

		return [
			'dark palette color'       => [ $footer + [ 'backgroundColor' => 'contrast' ], true ],
			'dark palette reference'   => [ $footer + [ 'style' => [ 'color' => [ 'background' => 'var:preset|color|contrast-2' ] ] ], true ],
			'dark color with fallback' => [ $footer + [ 'style' => [ 'color' => [ 'background' => 'var(--wp--preset--color--contrast, #111)' ] ] ], true ],
			'among other classes'      => [ [ 'className' => 'alignfull is-footer' ] + [ 'backgroundColor' => 'accent' ], true ],
			'light palette color'      => [ $footer + [ 'backgroundColor' => 'base-2' ], false ],
			'no background'            => [ $footer, false ],
			'dark background picked'   => [ $footer + $picked + [ 'backgroundColor' => 'contrast' ], false ],
			'not a footer'             => [ [ 'backgroundColor' => 'contrast' ], false ],
			'class that only contains' => [ [ 'className' => 'is-footer-note' ] + [ 'backgroundColor' => 'contrast' ], false ],
		];
	}

	/**
	 * Only a block pinned as a dark surface gets the class that draws its edge.
	 */
	public function test_dark_surface_class() {
		$surface = $this->render(
			'core/group',
			[
				'className'       => 'is-footer',
				'backgroundColor' => 'contrast',
			]
		);
		$custom  = $this->render(
			'core/group',
			[
				'className' => 'is-footer',
				'style'     => [ 'color' => [ 'background' => '#123456' ] ],
			]
		);
		$kept    = $this->render(
			'core/group',
			[
				'backgroundColor' => 'contrast',
				'newspackDark'    => [ 'keepLight' => true ],
			]
		);

		$this->assertStringContainsString( 'class="wp-block-group newspack-keep-light newspack-dark-surface"', $surface );
		$this->assertStringContainsString( 'class="wp-block-group newspack-keep-light"', $custom );
		$this->assertStringContainsString( 'class="wp-block-group newspack-keep-light"', $kept );
		$gradient = $this->render(
			'core/group',
			[
				'className'       => 'is-footer',
				'backgroundColor' => 'contrast',
				'style'           => [ 'background' => [ 'gradient' => 'linear-gradient(90deg,#000,#333)' ] ],
			]
		);
		$this->assertStringContainsString( 'class="wp-block-group newspack-keep-light"', $gradient );
		$this->assertStringNotContainsString( 'newspack-dark-surface', $gradient );
	}

	/**
	 * The edge is drawn only on a dark surface, and only when it has no border of its own.
	 */
	public function test_dark_surface_edge_rule() {
		$css = Dark_Mode::get_css( Dark_Palette::LIGHT, Dark_Palette::DARK );

		$this->assertSame( 1, preg_match( '/ \.newspack-dark-surface\.newspack-keep-light(:not\([^{]*\)) \{ border-top: 1px solid/', $css, $matches ) );
		$exclusions = $matches[1];
		foreach ( [ '.has-border-color', '[style*="border:"]', '[style*="border-width"]', '[style*="border-style"]', '[style*="border-color"]', '[style*="border-top:"]', '[style*="border-top-width"]', '[style*="border-top-style"]', '[style*="border-top-color"]' ] as $exclusion ) {
			$this->assertStringContainsString( $exclusion, $exclusions );
		}
		$this->assertStringNotContainsString( 'radius', $exclusions );
		$this->assertStringNotContainsString( '[style*="border"]', $exclusions );
		$this->assertStringNotContainsString( '.is-footer.newspack-keep-light', $css );
	}

	/**
	 * The dark slugs of the theme's palette.
	 */
	public function test_dark_slugs() {
		$this->assertSame( [ 'accent', 'accent-2', 'base-5', 'contrast', 'contrast-2', 'contrast-3' ], Block_Dark_Colors::get_dark_slugs( Dark_Palette::LIGHT ) );
	}

	/**
	 * A palette color that points at another one is measured as that palette's color, not the site's.
	 */
	public function test_dark_slugs_follow_references() {
		$palette = [
			'base'   => '#111111',
			'footer' => 'var(--wp--preset--color--base)',
		];

		$this->assertSame( [ 'base', 'footer' ], Block_Dark_Colors::get_dark_slugs( $palette ) );
	}

	/**
	 * Nothing is marked when the page has no dark version.
	 */
	public function test_untouched_without_dark_mode() {
		add_filter( 'newspack_dark_mode_enabled', '__return_false' );
		$html = '<div class="wp-block-group"><p>Text</p></div>';
		$out  = $this->render(
			'core/group',
			[
				'className'       => 'is-footer',
				'backgroundColor' => 'contrast',
			],
			$html
		);
		remove_filter( 'newspack_dark_mode_enabled', '__return_false' );

		$this->assertSame( $html, $out );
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
	 * Register a block that renders a core button with its own attributes.
	 *
	 * @param array $args Block type arguments that replace the defaults.
	 * @return string The block name.
	 */
	private function register_button_block( $args = [] ) {
		register_block_type(
			self::BUTTON_BLOCK,
			array_merge(
				[
					'supports'        => [
						'color'              => [
							'gradients' => true,
							'__experimentalSkipSerialization' => true,
						],
						'newspackDarkColors' => 'button',
					],
					'render_callback' => fn( $attrs ) => render_block(
						[
							'blockName'    => 'core/button',
							'attrs'        => $attrs,
							'innerBlocks'  => [],
							'innerHTML'    => self::BUTTON_HTML,
							'innerContent' => [ self::BUTTON_HTML ],
						]
					),
				],
				$args
			)
		);

		return self::BUTTON_BLOCK;
	}

	/**
	 * A block that opts in as a button gets the attribute, and one that only skips color serialization does not.
	 */
	public function test_button_block_attribute() {
		$registry = WP_Block_Type_Registry::get_instance();
		$name     = $this->register_button_block();
		$this->assertSame( [ 'type' => 'object' ], $registry->get_registered( $name )->attributes['newspackDark'] ?? null );
		unregister_block_type( $name );

		$this->register_button_block( [ 'supports' => [ 'color' => [ '__experimentalSkipSerialization' => true ] ] ] );
		$this->assertArrayNotHasKey( 'newspackDark', $registry->get_registered( $name )->attributes );
	}

	/**
	 * Only the documented value opts a block in, and only along with color support.
	 */
	public function test_button_block_support_values() {
		$skip = [ '__experimentalSkipSerialization' => true ];

		$this->assertTrue(
			Block_Dark_Colors::takes_dark_colors(
				self::BUTTON_BLOCK,
				[
					'color'              => $skip,
					'newspackDarkColors' => 'button',
				]
			)
		);
		$this->assertFalse(
			Block_Dark_Colors::takes_dark_colors(
				self::BUTTON_BLOCK,
				[
					'color'              => $skip,
					'newspackDarkColors' => true,
				]
			)
		);
		$this->assertFalse( Block_Dark_Colors::takes_dark_colors( self::BUTTON_BLOCK, [ 'newspackDarkColors' => 'button' ] ) );
	}

	/**
	 * A block that registers the attribute itself keeps its definition.
	 */
	public function test_button_block_keeps_its_own_attribute() {
		$definition = [
			'type'    => 'object',
			'default' => [ 'text' => '#ffffff' ],
		];
		$name       = $this->register_button_block(
			[
				'attributes' => [ 'newspackDark' => $definition ],
				'supports'   => [
					'color'              => true,
					'newspackDarkColors' => 'button',
				],
			]
		);

		$this->assertSame( $definition, WP_Block_Type_Registry::get_instance()->get_registered( $name )->attributes['newspackDark'] );
	}

	/**
	 * A block that opts in as a button renders exactly what the core button inside it renders, wrapper or not.
	 *
	 * @dataProvider data_button_block_render
	 *
	 * @param array  $attrs    The block attributes.
	 * @param string $expected A class the button has to have.
	 * @param bool   $pinned   Whether the button keeps its light colors.
	 */
	public function test_button_block_render( $attrs, $expected, $pinned ) {
		$button = render_block(
			[
				'blockName'    => 'core/button',
				'attrs'        => $attrs,
				'innerBlocks'  => [],
				'innerHTML'    => self::BUTTON_HTML,
				'innerContent' => [ self::BUTTON_HTML ],
			]
		);
		$this->assertStringContainsString( $expected, $button );
		$this->assertSame( $pinned, str_contains( $button, 'newspack-keep-light' ) );

		$comment = sprintf( '<!-- wp:%s %s /-->', self::BUTTON_BLOCK, wp_json_encode( $attrs ) );
		$this->register_button_block();
		$this->assertSame( $button, do_blocks( $comment ) );
		unregister_block_type( self::BUTTON_BLOCK );

		$this->register_button_block( [ 'render_callback' => fn() => '<div class="wrapper has-background">' . $button . '</div>' ] );
		$this->assertSame( '<div class="wrapper has-background">' . $button . '</div>', do_blocks( $comment ) );
	}

	/**
	 * Button colors.
	 *
	 * @return array[]
	 */
	public function data_button_block_render() {
		$light = [ 'color' => [ 'background' => '#b3261e' ] ];

		return [
			'custom background with dark colors' => [
				[
					'style'        => $light,
					'newspackDark' => [
						'background' => '#ffa496',
						'text'       => '#1e1e1e',
					],
				],
				'has-newspack-dark-background',
				false,
			],
			'dark colors only'                   => [ [ 'newspackDark' => [ 'background' => '#ffa496' ] ], 'has-newspack-dark-background', false ],
			'custom background only'             => [ [ 'style' => $light ], 'newspack-keep-light', true ],
			'palette background kept light'      => [
				[
					'backgroundColor' => 'accent',
					'newspackDark'    => [ 'keepLight' => true ],
				],
				'newspack-keep-light',
				true,
			],
		];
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
