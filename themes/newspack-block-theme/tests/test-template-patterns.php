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
	 *
	 * @var string[]
	 */
	const NOT_OFFERED = [ 'index', 'archive-newspack_nl_cpt', 'single-newspack_nl_cpt', '404', 'search', 'home', 'front-page' ];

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
	 * Every pattern is a template: it declares the template types it fits and holds the
	 * markup of one of the theme's template files.
	 */
	public function test_each_pattern_declares_template_types_and_matches_a_template() {
		$patterns = $this->get_template_patterns();
		$this->assertNotEmpty( $patterns );

		$names = $this->get_template_names();
		foreach ( $patterns as $pattern ) {
			$this->assertNotEmpty( $pattern['templateTypes'], $pattern['name'] . ' declares no template types.' );
			$this->assertFalse( $pattern['inserter'], $pattern['name'] . ' should stay out of the block inserter.' );

			$matches = array_filter(
				$names,
				function ( $name ) use ( $pattern ) {
					return $this->get_template_markup( $name ) === $this->normalize( $pattern['content'] );
				}
			);
			$this->assertNotEmpty( $matches, $pattern['name'] . ' does not hold the markup of a template file.' );
		}
	}

	/**
	 * Every template file has a pattern, except the ones listed in NOT_OFFERED.
	 */
	public function test_every_creatable_template_has_a_pattern() {
		$offered = [];
		foreach ( $this->get_template_patterns() as $pattern ) {
			$offered[] = $this->normalize( $pattern['content'] );
		}

		foreach ( $this->get_template_names() as $name ) {
			if ( in_array( $name, self::NOT_OFFERED, true ) ) {
				continue;
			}
			$this->assertContains( $this->get_template_markup( $name ), $offered, $name . ' has no template pattern.' );
		}
	}

	/**
	 * The loader only reads template files by name.
	 */
	public function test_render_template_rejects_paths_outside_templates() {
		ob_start();
		\Newspack_Block_Theme\Patterns::render_template( '../style' );
		\Newspack_Block_Theme\Patterns::render_template( 'missing' );
		$this->assertSame( '', ob_get_clean() );
	}
}
