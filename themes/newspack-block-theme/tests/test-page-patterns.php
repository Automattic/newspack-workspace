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
	 * All blocks of a page pattern, inner blocks included.
	 *
	 * @param string $name File name, without the extension.
	 * @return array[] Flat list of blocks.
	 */
	private function get_blocks( $name ) {
		return $this->flatten( parse_blocks( $this->get_content( $this->get_file( $name ) ) ) );
	}

	/**
	 * The path of a page pattern.
	 *
	 * @param string $name File name, without the extension.
	 * @return string Path to the pattern.
	 */
	private function get_file( $name ) {
		return dirname( __DIR__ ) . '/patterns/pages/' . $name . '.php';
	}

	/**
	 * The Content Loops among some blocks.
	 *
	 * @param array[] $blocks Flat list of blocks.
	 * @return array[] The loops, in order.
	 */
	private function get_loops( $blocks ) {
		return array_values( wp_list_filter( $blocks, [ 'blockName' => 'newspack-blocks/content-loop' ] ) );
	}

	/**
	 * The full pages listed here are all of them, and each is hidden without its plugin.
	 */
	public function test_every_page_pattern_names_its_plugin() {
		$this->assertSame( array_keys( Patterns::PAGE_PATTERN_BLOCKS ), array_keys( $this->page_patterns() ) );
	}

	/**
	 * Each page of stories, with the number of stories each of its lists shows.
	 *
	 * @return array[] Test arguments, keyed by file name.
	 */
	public function story_lists() {
		return [
			'front-page'      => [ 'front-page', [ 1, 4, 1, 2, 3, 2, 2 ] ],
			'long-reads'      => [ 'long-reads', [ 1, 2, 1, 4 ] ],
			'magazine-news'   => [ 'magazine-news', [ 1, 3, 3, 1 ] ],
			'one-beat'        => [ 'one-beat', [ 1, 10 ] ],
			'what-changed'    => [ 'what-changed', [ 1, 19 ] ],
			'year-in-stories' => [ 'year-in-stories', [ 1, 4, 2, 2, 1 ] ],
		];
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
			foreach ( array_filter( explode( ' ', $block['attrs']['className'] ?? '' ) ) as $class ) {
				$this->assertStringStartsWith( 'is-style-', $class, $name );
			}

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
	 * The lists of a page show the stories they promise, never repeat one, and say in List View what they are.
	 *
	 * @dataProvider story_lists
	 *
	 * @param string $name  File name, without the extension.
	 * @param int[]  $posts Stories per list.
	 */
	public function test_lists_never_repeat_a_story( $name, $posts ) {
		$loops = array_column( $this->get_loops( $this->get_blocks( $name ) ), 'attrs' );

		$this->assertSame( $posts, array_column( $loops, 'postsToShow' ) );
		foreach ( $loops as $loop ) {
			$this->assertNotFalse( $loop['deduplicate'] ?? true );
			$this->assertNotEmpty( $loop['metadata']['name'] ?? '' );
		}
	}

	/**
	 * A heading that names a list is part of that list, so both go when the list has no stories.
	 *
	 * @dataProvider story_lists
	 *
	 * @param string $name File name, without the extension.
	 */
	public function test_section_headings_go_with_their_list( $name ) {
		foreach ( $this->get_loops( $this->get_blocks( $name ) ) as $loop ) {
			$has_heading  = in_array( 'core/heading', array_column( $loop['innerBlocks'], 'blockName' ), true );
			$title_levels = array_map(
				fn( $block ) => $block['attrs']['level'] ?? 2,
				wp_list_filter( $this->flatten( $loop['innerBlocks'] ), [ 'blockName' => 'core/post-title' ] )
			);
			$this->assertSame( [ $has_heading ? 3 : 2 ], array_values( array_unique( $title_levels ) ), $loop['attrs']['metadata']['name'] );
		}
	}

	/**
	 * The tip button prints nothing until the publisher gives it a label.
	 */
	public function test_tip_button_is_hidden_until_it_is_filled_in() {
		$buttons = array_values( wp_list_filter( $this->get_blocks( 'one-beat' ), [ 'blockName' => 'core/button' ] ) );

		$this->assertNotEmpty( $buttons[0]['attrs']['placeholder'] );
		$this->assertSame( '', trim( render_block( $buttons[0] ) ) );
	}

	/**
	 * The lists of the shop page start where another one ends, so no product shows twice or is left out.
	 */
	public function test_shop_lists_leave_out_repeated_products() {
		$blocks  = $this->get_blocks( 'magazine-shop' );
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
	 * The lists of the year page open on the field to pick stories by hand and list the latest stories
	 * until some are picked. The donation request sits between the lists.
	 */
	public function test_year_lists_are_ready_to_pick_from() {
		$blocks = $this->get_blocks( 'year-in-stories' );
		$names  = array_column( $blocks, 'blockName' );

		foreach ( $this->get_loops( $blocks ) as $loop ) {
			$this->assertTrue( $loop['attrs']['specificMode'] );
		}

		$loop_positions = array_keys( $names, 'newspack-blocks/content-loop', true );
		$donate         = array_search( 'newspack-blocks/donate', $names, true );
		$this->assertGreaterThan( $loop_positions[2], $donate );
		$this->assertLessThan( $loop_positions[3], $donate );
	}

	/**
	 * The results page prints no story until its lists are shown, and tells the publisher how in the editor only.
	 */
	public function test_results_stay_hidden_until_set_up() {
		$content = $this->get_content( $this->get_file( 'what-changed' ) );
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
		$this->assertCount( 2, $this->get_loops( $this->flatten( $hidden ) ) );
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
		$file    = $this->get_file( 'what-changed' );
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
