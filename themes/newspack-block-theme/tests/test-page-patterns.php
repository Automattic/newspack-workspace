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
	 * IDs of the posts the lists in some markup show.
	 *
	 * @param string $html Rendered blocks.
	 * @return int[]
	 */
	private function get_listed( $html ) {
		preg_match_all( '/<li class=\"[^\"]*\bpost-(\d+)\b/', $html, $matches );
		return array_map( 'intval', $matches[1] );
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
			'front-page'       => [ 'front-page', [ 1, 4, 1, 2, 3, 2, 2 ] ],
			'long-reads'       => [ 'long-reads', [ 1, 2, 1, 4 ] ],
			'one-beat'         => [ 'one-beat', [ 1, 10 ] ],
			'weekend-magazine' => [ 'weekend-magazine', [ 1, 3, 3, 1 ] ],
			'what-changed'     => [ 'what-changed', [ 1, 19 ] ],
			'year-in-stories'  => [ 'year-in-stories', [ 1, 4, 2, 2, 1 ] ],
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
	 * and names a block of a plugin only when the theme has a stand-in for it. The shop page can use WooCommerce's.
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

		$is_shop = 'woocommerce/product-collection' === Patterns::PAGE_PATTERN_BLOCKS[ $headers['slug'] ];
		foreach ( $blocks as $block ) {
			$name = $block['blockName'];
			$this->assertTrue( 0 === strpos( $name, 'core/' ) || in_array( $name, Block_Fallbacks::get_names(), true ) || ( $is_shop && 0 === strpos( $name, 'woocommerce/' ) ), $name );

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
	 * The lists of a page show the stories they promise and never repeat one, also without the plugin.
	 *
	 * @dataProvider story_lists
	 *
	 * @param string $name  File name, without the extension.
	 * @param int[]  $posts Stories per list.
	 */
	public function test_lists_never_repeat_a_story( $name, $posts ) {
		$loops = array_column( $this->get_loops( $this->get_blocks( $name ) ), 'attrs' );
		$this->assertSame( $posts, array_column( $loops, 'postsToShow' ) );
		$this->assertCount( count( $loops ), array_filter( array_column( array_column( $loops, 'metadata' ), 'name' ) ) );

		self::factory()->post->create_many( 25 );
		$this->go_to( home_url( '/' ) );
		$listed = $this->get_listed( do_blocks( $this->get_content( $this->get_file( $name ) ) ) );

		$this->assertCount( array_sum( $posts ), $listed );
		$this->assertSame( array_unique( $listed ), $listed );
	}

	/**
	 * A story picked by hand in one list stays out of the lists above it, and content rendered
	 * again outside a page view lists the same stories.
	 */
	public function test_lists_leave_out_stories_picked_below() {
		$ids     = self::factory()->post->create_many( 4 );
		$loop    = '<!-- wp:newspack-blocks/content-loop %s --><!-- wp:newspack-blocks/content-loop-item --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop -->';
		$content = sprintf( $loop, '{"postsToShow":3}' ) . sprintf( $loop, '{"specificMode":true,"specificPosts":[' . $ids[1] . ']}' );
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => $content,
			]
		);
		$this->go_to( get_permalink( $page_id ) );

		$listed = $this->get_listed( apply_filters( 'the_content', $content ) );
		$this->assertEqualSets( $ids, $listed );
		$this->assertSame( $ids[1], end( $listed ) );

		set_current_screen( 'edit-post' );
		$this->assertSame( $listed, $this->get_listed( apply_filters( 'the_content', $content ) ) );
		$this->assertSame( $listed, $this->get_listed( apply_filters( 'the_content', $content ) ) );
		set_current_screen( 'front' );
	}

	/**
	 * Outside a page view, a list whose stories have automatic excerpts, which render their content,
	 * still tells the next list what it showed.
	 */
	public function test_automatic_excerpts_do_not_bring_stories_back() {
		self::factory()->post->create_many(
			4,
			[
				'post_excerpt' => '',
				'post_content' => 'A story without an excerpt.',
			]
		);
		$loop = '<!-- wp:newspack-blocks/content-loop {"postsToShow":2} --><!-- wp:newspack-blocks/content-loop-item --><!-- wp:post-title /--><!-- wp:post-excerpt /--><!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop -->';

		set_current_screen( 'edit-post' );
		$output = apply_filters( 'the_content', $loop . $loop );
		$again  = apply_filters( 'the_content', $loop . $loop );
		set_current_screen( 'front' );

		$this->assertStringContainsString( 'A story without an excerpt.', $output );
		$this->assertCount( 4, $this->get_listed( $output ) );
		$this->assertCount( 4, array_unique( $this->get_listed( $output ) ) );
		$this->assertSame( $this->get_listed( $output ), $this->get_listed( $again ) );
	}

	/**
	 * Without Newspack Plugin, One beat shows the reporter's avatar, name and biography once each.
	 */
	public function test_reporter_shows_once_without_the_plugin() {
		$author_id = self::factory()->user->create(
			[
				'display_name' => 'Sam Columnist',
				'description'  => 'Writes about city hall.',
			]
		);
		$content   = $this->get_content( $this->get_file( 'one-beat' ) );
		$page_id   = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_author'  => $author_id,
				'post_content' => $content,
			]
		);
		$this->go_to( get_permalink( $page_id ) );
		the_post();
		$output = do_blocks( $content );

		$this->assertTrue( Block_Fallbacks::is_stand_in( 'newspack-blocks/author-profile' ) );
		$this->assertSame( 1, substr_count( $output, 'class="wp-block-avatar"' ) );
		$this->assertSame( 1, substr_count( $output, 'Sam Columnist' ) );
		$this->assertSame( 1, substr_count( $output, 'Writes about city hall.' ) );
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
	 * The results page asks for a category in the editor only.
	 */
	public function test_results_prompt_shows_in_the_editor_only() {
		$prompt = $this->get_blocks( 'what-changed' )[1]['attrs']['placeholder'];

		$this->assertNotEmpty( $prompt );
		$this->assertStringNotContainsString( $prompt, do_blocks( $this->get_content( $this->get_file( 'what-changed' ) ) ) );
	}

	/**
	 * The button on the results page goes to the donation page once that is published, and prints nothing before.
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
		$button = array_values( wp_list_filter( $this->get_blocks( 'what-changed' ), [ 'blockName' => 'core/button' ] ) )[0];
		$this->assertNotEmpty( $button['attrs']['placeholder'] );
		$this->assertSame( '', trim( render_block( $button ) ) );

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
		$this->assertFalse( $patterns->is_registered( 'newspack-block-theme/page-weekend-magazine' ) );
		$this->assertTrue( $patterns->is_registered( 'newspack-block-theme/page-magazine-shop' ) );

		unregister_block_type( array_pop( $this->registered ) );
		Patterns::remove_unavailable_page_patterns();
		$this->assertFalse( $patterns->is_registered( 'newspack-block-theme/page-magazine-shop' ) );
	}
}
