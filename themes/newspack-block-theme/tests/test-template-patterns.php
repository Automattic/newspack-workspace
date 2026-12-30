<?php
/**
 * Template pattern tests.
 *
 * @package Newspack_Block_Theme
 */

/**
 * Tests the patterns that offer the theme's templates when a template is created in the Site Editor.
 */
class Test_Template_Patterns extends WP_UnitTestCase {
	/**
	 * Templates deliberately left without a pattern, with the reason for each. Add Template
	 * never creates them, so a pattern would only show in the template sidebar's Design
	 * panel, offering a one-click swap of a template the site may have customized.
	 *
	 * - index: cannot be created.
	 * - archive-newspack_nl_cpt, single-newspack_nl_cpt: the newsletter archive and default newsletter template exist from the start.
	 * - 404, search, home, front-page: the theme ships them, so they exist from the start.
	 * - archive-product, product-search-results, single-product: the same, and WooCommerce uses the first for its taxonomies.
	 * - page-cart, page-checkout, order-confirmation: the same, and each only fits the one page WooCommerce shows it for.
	 *
	 * @var string[]
	 */
	const NOT_OFFERED = [ 'index', 'archive-newspack_nl_cpt', 'single-newspack_nl_cpt', '404', 'search', 'home', 'front-page', 'archive-product', 'product-search-results', 'single-product', 'page-cart', 'page-checkout', 'order-confirmation' ];

	/**
	 * Normalize block markup for comparison. WordPress adds the theme attribute to the
	 * template parts of a theme's patterns, so it is dropped, and parsing and serializing
	 * evens out how empty attributes are written.
	 *
	 * @param string $markup Block markup.
	 * @return string Markup.
	 */
	private function normalize( $markup ) {
		return trim( serialize_blocks( parse_blocks( preg_replace( '/,"theme":"[^"]*"/', '', $markup ) ) ) );
	}

	/**
	 * Get the markup of a template file.
	 *
	 * @param string $name Template name.
	 * @return string Normalized markup.
	 */
	private function get_template_markup( $name ) {
		return $this->normalize( file_get_contents( dirname( __DIR__ ) . '/templates/' . $name . '.html' ) ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
	}

	/**
	 * Get the registered template patterns.
	 *
	 * @return array[] Registered patterns.
	 */
	private function get_template_patterns() {
		return array_filter(
			\WP_Block_Patterns_Registry::get_instance()->get_all_registered(),
			function ( $pattern ) {
				return 0 === strpos( $pattern['name'], 'newspack-block-theme/template-' );
			}
		);
	}

	/**
	 * List the theme's template files, relative to templates/ and without extension.
	 *
	 * @return string[] Template names.
	 */
	private function get_template_names() {
		$root  = dirname( __DIR__ ) . '/templates/';
		$names = [];
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			if ( 'html' === $item->getExtension() ) {
				$names[] = substr( $item->getPathname(), strlen( $root ), -5 );
			}
		}
		return $names;
	}

	/**
	 * Each pattern's template file and the template types it is offered for.
	 *
	 * @return array[] Pattern name suffix => template file name and template types.
	 */
	public function pattern_map() {
		$page    = [ 'page', 'privacy-policy' ];
		$archive = [ 'archive', 'category', 'tag', 'taxonomy', 'date' ];
		$post    = [ 'single-post' ];
		return [
			'template-archive'                             => [ 'archive', $archive ],
			'template-author'                              => [ 'author', [ 'author' ] ],
			'template-page-default'                        => [ 'page', $page ],
			'template-page-wide'                           => [ 'page/wide', $page ],
			'template-page-blank'                          => [ 'page/blank', $page ],
			'template-page-blank-footer'                   => [ 'page/blank-footer', $page ],
			'template-page-no-title'                       => [ 'page/no-title', $page ],
			'template-page-no-title-wide'                  => [ 'page/no-title--wide', $page ],
			'template-single-default'                      => [ 'single', $post ],
			'template-single-no-featured-image'            => [ 'single/no-featured-image', $post ],
			'template-single-wide-image'                   => [ 'single/wide-image', $post ],
			'template-single-wide-image-no-featured-image' => [ 'single/wide-image--no-featured-image', $post ],
			'template-single-full-width-image'             => [ 'single/full-width-image', $post ],
			'template-single-full-width-image-no-featured-image' => [ 'single/full-width-image--no-featured-image', $post ],
			'template-single-50-50-image'                  => [ 'single/50-50-image', $post ],
			'template-single-50-50-image-no-featured-image' => [ 'single/50-50-image--no-featured-image', $post ],
			'template-single-sidebar-layout'               => [ 'single/sidebar-layout', $post ],
			'template-single-sidebar-layout-no-featured-image' => [ 'single/sidebar-layout--no-featured-image', $post ],
			'template-single-newsletter-no-featured-image' => [ 'single/newsletter--no-featured-image', [ 'single-newspack_nl_cpt' ] ],
		];
	}

	/**
	 * Every registered template pattern is in the map, and the other way round.
	 */
	public function test_pattern_map_covers_every_pattern() {
		$registered = array_map(
			function ( $pattern ) {
				return substr( $pattern['name'], strlen( 'newspack-block-theme/' ) );
			},
			$this->get_template_patterns()
		);
		$this->assertEqualSets( array_keys( $this->pattern_map() ), $registered );
	}

	/**
	 * Each pattern holds the markup of its own template file, is offered for the template
	 * types it fits, and keeps out of the block inserter.
	 *
	 * @dataProvider pattern_data
	 *
	 * @param string   $suffix Pattern name without the theme prefix.
	 * @param string   $file   Template file name.
	 * @param string[] $types  Expected template types.
	 */
	public function test_pattern_matches_its_template( $suffix, $file, $types ) {
		$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack-block-theme/' . $suffix );
		$this->assertNotNull( $pattern, $suffix . ' is not registered.' );
		$this->assertSame( $this->get_template_markup( $file ), $this->normalize( $pattern['content'] ) );
		$this->assertEqualSets( $types, $pattern['templateTypes'] );
		$this->assertFalse( $pattern['inserter'] );
	}

	/**
	 * Data provider for test_pattern_matches_its_template.
	 *
	 * @return array[] Data sets.
	 */
	public function pattern_data() {
		$sets = [];
		foreach ( $this->pattern_map() as $suffix => $entry ) {
			$sets[ $suffix ] = [ $suffix, $entry[0], $entry[1] ];
		}
		return $sets;
	}

	/**
	 * A pattern is titled like the custom template it offers, so the template picker and
	 * the Design panel use the names the template list already shows.
	 */
	public function test_pattern_titles_match_custom_template_titles() {
		$theme_json = json_decode( file_get_contents( dirname( __DIR__ ) . '/theme.json' ), true ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$titles     = wp_list_pluck( $theme_json['customTemplates'], 'title', 'name' );
		$checked    = 0;
		foreach ( $this->pattern_map() as $suffix => $entry ) {
			if ( ! isset( $titles[ $entry[0] ] ) ) {
				continue;
			}
			$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack-block-theme/' . $suffix );
			$this->assertSame( $titles[ $entry[0] ], $pattern['title'], $suffix );
			++$checked;
		}
		$this->assertGreaterThan( 10, $checked );
	}

	/**
	 * Every template file has a pattern, except the ones listed in NOT_OFFERED.
	 */
	public function test_every_template_has_a_pattern_or_a_reason_not_to() {
		$offered = wp_list_pluck( $this->pattern_map(), 0 );

		foreach ( $this->get_template_names() as $name ) {
			if ( in_array( $name, self::NOT_OFFERED, true ) ) {
				$this->assertNotContains( $name, $offered, $name . ' is listed as not offered but has a pattern.' );
			} else {
				$this->assertContains( $name, $offered, $name . ' has no template pattern.' );
			}
		}
	}

	/**
	 * The loader only reads template files by name.
	 */
	public function test_render_template_rejects_paths_outside_templates() {
		ob_start();
		\Newspack_Block_Theme\Patterns::render_template( '../parts/header' );
		\Newspack_Block_Theme\Patterns::render_template( 'missing' );
		$this->assertSame( '', ob_get_clean() );
	}
}
