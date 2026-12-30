<?php
/**
 * Page pattern tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Block_Fallbacks;
use Newspack_Block_Theme\Patterns;

/**
 * Tests the full-page patterns WordPress offers for a new page.
 */
class Test_Page_Patterns extends WP_UnitTestCase {
	/**
	 * Names of the plugin blocks a test registered.
	 *
	 * @var string[]
	 */
	private $registered = [];

	/**
	 * Removes the blocks and patterns the test left.
	 */
	public function tear_down() {
		array_map( 'unregister_block_type', $this->registered );
		$this->registered = [];
		foreach ( array_keys( Patterns::PAGE_PATTERN_BLOCKS ) as $name ) {
			if ( WP_Block_Patterns_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_pattern( $name );
			}
		}
		parent::tear_down();
	}

	/**
	 * Every page pattern file, with its headers and markup.
	 *
	 * @return array[] Test arguments, keyed by pattern name.
	 */
	public function page_patterns() {
		$patterns = [];
		foreach ( glob( dirname( __DIR__ ) . '/patterns/pages/*.php' ) as $file ) {
			$headers = get_file_data(
				$file,
				[
					'title'       => 'Title',
					'slug'        => 'Slug',
					'categories'  => 'Categories',
					'blockTypes'  => 'Block Types',
					'postTypes'   => 'Post Types',
					'description' => 'Description',
				]
			);
			$patterns[ $headers['slug'] ] = [ $headers, $file ];
		}
		return $patterns;
	}

	/**
	 * Renders a pattern file.
	 *
	 * @param string $file Path to the pattern.
	 * @return string Block markup.
	 */
	private function get_content( $file ) {
		ob_start();
		require $file;
		return ob_get_clean();
	}

	/**
	 * All blocks of a pattern, inner blocks included.
	 *
	 * @param array[] $blocks Parsed blocks.
	 * @return array[] Flat list of blocks.
	 */
	private function flatten( $blocks ) {
		$flat = [];
		foreach ( $blocks as $block ) {
			if ( $block['blockName'] ) {
				$flat = array_merge( $flat, [ $block ], $this->flatten( $block['innerBlocks'] ) );
			}
		}
		return $flat;
	}

	/**
	 * A page pattern is offered for new pages only, so new posts keep the theme's template picker.
	 *
	 * @dataProvider page_patterns
	 *
	 * @param array $headers Pattern headers.
	 */
	public function test_is_a_starter_pattern_for_pages_only( $headers ) {
		$this->assertSame( 'core/post-content', $headers['blockTypes'] );
		$this->assertSame( 'page', $headers['postTypes'] );
		$this->assertSame( 'newspack-block-theme-pages', $headers['categories'] );
		$this->assertTrue( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( $headers['categories'] ) );
		$this->assertNotEmpty( $headers['title'] );
		$this->assertNotEmpty( $headers['description'] );
	}

	/**
	 * A page pattern leaves the title to the template, follows the site's own typography and content,
	 * and names a block of another plugin only when the pattern depends on it or the theme has a stand-in for it.
	 *
	 * @dataProvider page_patterns
	 *
	 * @param array  $headers Pattern headers.
	 * @param string $file    Path to the pattern.
	 */
	public function test_works_on_any_site( $headers, $file ) {
		$content = $this->get_content( $file );
		$blocks  = $this->flatten( parse_blocks( $content ) );
		$this->assertNotEmpty( $blocks );

		$this->assertStringNotContainsString( '<h1', $content );
		$this->assertStringNotContainsStringIgnoringCase( 'fontFamily', $content );
		$this->assertStringNotContainsStringIgnoringCase( 'font-family', $content );
		foreach ( [ 'fontWeight', 'letterSpacing', 'lineHeight' ] as $override ) {
			$this->assertStringNotContainsString( $override, $content );
		}

		$plugin = strtok( Patterns::PAGE_PATTERN_BLOCKS[ $headers['slug'] ], '/' );
		foreach ( $blocks as $block ) {
			$name = $block['blockName'];
			$this->assertTrue( 0 === strpos( $name, 'core/' ) || strtok( $name, '/' ) === $plugin || in_array( $name, Block_Fallbacks::get_names(), true ), $name );

			$this->assertArrayNotHasKey( 'css', $block['attrs']['style'] ?? [], $name );

			foreach ( [ 'categories', 'tags', 'authors', 'specificPosts', 'lists' ] as $attribute ) {
				$this->assertArrayNotHasKey( $attribute, $block['attrs'], $name );
			}
			$query = $block['attrs']['query'] ?? [];
			$this->assertEmpty( $query['taxQuery'] ?? [], $name );
			$this->assertEmpty( $query['woocommerceHandPickedProducts'] ?? [], $name );
		}
	}

	/**
	 * A page pattern has several outer blocks. WordPress locks a pattern with a single one to its
	 * text, which hides the settings of the lists inside it.
	 *
	 * @dataProvider page_patterns
	 *
	 * @param array  $headers Pattern headers.
	 * @param string $file    Path to the pattern.
	 */
	public function test_settings_are_not_locked_on_insert( $headers, $file ) {
		$outer = array_filter( array_column( parse_blocks( $this->get_content( $file ) ), 'blockName' ) );
		$this->assertGreaterThan( 1, count( $outer ), $headers['slug'] );
	}

	/**
	 * The lists of the news page show eight stories between them and never repeat one.
	 */
	public function test_news_lists_leave_out_repeated_stories() {
		$blocks = $this->flatten( parse_blocks( $this->get_content( dirname( __DIR__ ) . '/patterns/pages/magazine-news.php' ) ) );
		$loops  = array_column( wp_list_filter( $blocks, [ 'blockName' => 'newspack-blocks/content-loop' ] ), 'attrs' );

		$this->assertSame( 8, array_sum( array_column( $loops, 'postsToShow' ) ) );
		foreach ( $loops as $loop ) {
			$this->assertNotFalse( $loop['deduplicate'] ?? true );
		}
	}

	/**
	 * The lists of the shop page start where another one ends, so no product shows twice or is left out.
	 */
	public function test_shop_lists_leave_out_repeated_products() {
		$blocks  = $this->flatten( parse_blocks( $this->get_content( dirname( __DIR__ ) . '/patterns/pages/magazine-shop.php' ) ) );
		$queries = array_column( array_column( wp_list_filter( $blocks, [ 'blockName' => 'woocommerce/product-collection' ] ), 'attrs' ), 'query' );

		$places = [];
		foreach ( $queries as $query ) {
			$this->assertSame( [ 'desc', 'date' ], [ $query['order'], $query['orderBy'] ] );
			$places = array_merge( $places, range( $query['offset'], $query['offset'] + $query['perPage'] - 1 ) );
		}
		sort( $places );
		$this->assertSame( range( 0, 7 ), $places );
	}

	/**
	 * The lists of the year page open on the field to pick stories by hand, list the latest stories
	 * until some are picked, and never repeat one.
	 */
	public function test_year_lists_are_ready_to_pick_from() {
		$blocks = $this->flatten( parse_blocks( $this->get_content( dirname( __DIR__ ) . '/patterns/pages/year-in-stories.php' ) ) );
		$names  = array_column( $blocks, 'blockName' );
		$loops  = array_values( wp_list_filter( $blocks, [ 'blockName' => 'newspack-blocks/content-loop' ] ) );

		$this->assertSame( [ 1, 4, 2, 2, 1 ], array_column( array_column( $loops, 'attrs' ), 'postsToShow' ) );
		foreach ( $loops as $loop ) {
			$this->assertTrue( $loop['attrs']['specificMode'] );
			$this->assertNotFalse( $loop['attrs']['deduplicate'] ?? true );
		}

		$loop_positions = array_keys( $names, 'newspack-blocks/content-loop', true );
		$donate         = array_search( 'newspack-blocks/donate', $names, true );
		$this->assertGreaterThan( $loop_positions[2], $donate );
		$this->assertLessThan( $loop_positions[3], $donate );
	}

	/**
	 * The results page lists the newest result and then the earlier ones, none twice, each with its date and no picture.
	 */
	public function test_results_lists_continue_each_other() {
		$blocks = $this->flatten( parse_blocks( $this->get_content( dirname( __DIR__ ) . '/patterns/pages/what-changed.php' ) ) );
		$names  = array_count_values( array_column( $blocks, 'blockName' ) );
		$loops  = array_values( wp_list_filter( $blocks, [ 'blockName' => 'newspack-blocks/content-loop' ] ) );

		$this->assertSame( [ 1, 19 ], array_column( array_column( $loops, 'attrs' ), 'postsToShow' ) );
		foreach ( $loops as $loop ) {
			$this->assertEmpty( $loop['attrs']['specificMode'] ?? false );
			$this->assertNotFalse( $loop['attrs']['deduplicate'] ?? true );
		}
		$this->assertSame( 2, $names['core/post-date'] );
		$this->assertArrayNotHasKey( 'core/post-featured-image', $names );
	}

	/**
	 * The results page prints no story until its lists are shown, and tells the publisher how in the editor only.
	 */
	public function test_results_stay_hidden_until_set_up() {
		$content = $this->get_content( dirname( __DIR__ ) . '/patterns/pages/what-changed.php' );
		$parsed  = parse_blocks( $content );
		$hidden  = array_values(
			array_filter(
				$parsed,
				function ( $block ) {
					return false === ( $block['attrs']['metadata']['blockVisibility'] ?? null );
				}
			)
		);
		$this->assertCount( 1, $hidden );
		$this->assertCount( 2, wp_list_filter( $this->flatten( $hidden ), [ 'blockName' => 'newspack-blocks/content-loop' ] ) );
		$this->assertCount( 2, wp_list_filter( $this->flatten( $parsed ), [ 'blockName' => 'newspack-blocks/content-loop' ] ) );
		$this->assertNotEmpty( $parsed[0]['attrs']['placeholder'] );

		self::factory()->post->create( [ 'post_title' => 'Ordinary news' ] );
		$output = do_blocks( $content );
		$this->assertStringNotContainsString( 'Ordinary news', $output );
		$this->assertStringNotContainsString( $parsed[0]['attrs']['placeholder'], $output );
	}

	/**
	 * The button on the results page goes to the donation page once that is published, and has no link before.
	 */
	public function test_results_button_links_to_donation_page() {
		$file    = dirname( __DIR__ ) . '/patterns/pages/what-changed.php';
		$page_id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		update_option( 'newspack_donation_page_id', $page_id );
		$this->assertStringNotContainsString( 'href=', $this->get_content( $file ) );

		wp_publish_post( $page_id );
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $page_id ) ) . '"', $this->get_content( $file ) );
	}

	/**
	 * The story pages use block settings and existing block styles only. They have several outer blocks,
	 * because WordPress locks a pattern with a single one to its content and hides the settings of its lists.
	 */
	public function test_story_pages_need_no_styles_and_stay_editable() {
		foreach ( [ 'year-in-stories', 'what-changed' ] as $name ) {
			$parsed = parse_blocks( $this->get_content( dirname( __DIR__ ) . "/patterns/pages/$name.php" ) );
			$this->assertGreaterThan( 1, count( array_filter( array_column( $parsed, 'blockName' ) ) ), $name );

			foreach ( $this->flatten( $parsed ) as $block ) {
				foreach ( array_filter( explode( ' ', $block['attrs']['className'] ?? '' ) ) as $class ) {
					$this->assertStringStartsWith( 'is-style-', $class, $name );
				}
				$this->assertArrayNotHasKey( 'css', $block['attrs']['style'] ?? [], $name );
			}
		}
	}

	/**
	 * A page pattern stays with its plugin's block, and goes when the block is missing or a stand-in.
	 */
	public function test_removes_page_patterns_without_their_plugin() {
		$patterns = WP_Block_Patterns_Registry::get_instance();
		$types    = WP_Block_Type_Registry::get_instance();
		foreach ( Patterns::PAGE_PATTERN_BLOCKS as $name => $block ) {
			if ( ! $patterns->is_registered( $name ) ) {
				register_block_pattern(
					$name,
					[
						'title'   => $name,
						'content' => '',
					]
				);
			}
		}
		$this->assertTrue( Block_Fallbacks::is_stand_in( 'newspack-blocks/content-loop' ) );
		$this->assertFalse( $types->is_registered( 'woocommerce/product-collection' ) );
		register_block_type( 'woocommerce/product-collection' );
		$this->registered[] = 'woocommerce/product-collection';

		Patterns::remove_unavailable_page_patterns();
		$this->assertFalse( $patterns->is_registered( 'newspack-block-theme/page-magazine-news' ) );
		$this->assertTrue( $patterns->is_registered( 'newspack-block-theme/page-magazine-shop' ) );

		unregister_block_type( array_pop( $this->registered ) );
		Patterns::remove_unavailable_page_patterns();
		$this->assertFalse( $patterns->is_registered( 'newspack-block-theme/page-magazine-shop' ) );
	}
}
