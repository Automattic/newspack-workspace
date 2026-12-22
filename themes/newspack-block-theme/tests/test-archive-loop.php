<?php
/**
 * Archive loop tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Archive_Loop;
use Newspack_Block_Theme\Block_Fallbacks;

/**
 * Tests the post lists in the theme's templates, with the Content Loop block and without it.
 */
class Test_Archive_Loop extends WP_UnitTestCase {
	const PER_PAGE = 3;

	/**
	 * Templates that list the page's main query.
	 */
	const LISTING_TEMPLATES = [ 'archive', 'author', 'home', 'search', 'archive-newspack_nl_cpt' ];

	/**
	 * Category of the archive under test.
	 *
	 * @var int
	 */
	private $category_id;

	/**
	 * Posts in the category, newest first.
	 *
	 * @var int[]
	 */
	private $post_ids = [];

	/**
	 * Attributes the registered first version of the block was last rendered with.
	 *
	 * @var array
	 */
	private $v1_attributes = [];

	/**
	 * Create an archive of five posts, with newer posts outside it.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'posts_per_page', self::PER_PAGE );
		$this->category_id = self::factory()->category->create( [ 'name' => 'Local' ] );
		$this->post_ids    = [];
		for ( $day = 1; $day <= 5; $day++ ) {
			array_unshift(
				$this->post_ids,
				self::factory()->post->create(
					[
						'post_title'    => "Harbor story $day",
						'post_category' => [ $this->category_id ],
						'post_date'     => "2026-01-0$day 10:00:00",
					]
				)
			);
		}
		self::factory()->post->create_many( 2, [ 'post_date' => '2026-02-01 10:00:00' ] );
		$this->reregister();
	}

	/**
	 * Restore the stand-ins for the other tests.
	 */
	public function tear_down() {
		$this->reregister();
		parent::tear_down();
	}

	/**
	 * Register every stand-in again.
	 */
	private function reregister() {
		foreach ( Block_Fallbacks::get_names() as $name ) {
			if ( WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
		Block_Fallbacks::register_blocks();
		WP_Block_Supports::init();
	}

	/**
	 * Register the block's first version as a plugin does, instead of its stand-in.
	 *
	 * @param bool $has_contextual_mode Whether this version has the Contextual mode.
	 */
	private function register_v1( $has_contextual_mode ) {
		$attributes = wp_json_file_decode( Block_Fallbacks::get_metadata_file( Archive_Loop::V1_BLOCK ), [ 'associative' => true ] )['attributes'];
		unset( $attributes['contextualMode'] );
		if ( $has_contextual_mode ) {
			$attributes['contextualMode'] = [
				'type'    => 'boolean',
				'default' => false,
			];
		}
		unregister_block_type( Archive_Loop::V1_BLOCK );
		register_block_type(
			Archive_Loop::V1_BLOCK,
			[
				'attributes'      => $attributes,
				'render_callback' => function ( $attributes ) {
					$this->v1_attributes = $attributes;
					return $this->render_plugin_loop( $attributes, Archive_Loop::V1_BLOCK, 'first-version' );
				},
			]
		);
	}

	/**
	 * Register the Content Loop as a plugin does, instead of its stand-in.
	 */
	private function register_v2() {
		unregister_block_type( Archive_Loop::BLOCK );
		register_block_type(
			Archive_Loop::BLOCK,
			[
				'attributes'      => wp_json_file_decode( Block_Fallbacks::get_metadata_file( Archive_Loop::BLOCK ), [ 'associative' => true ] )['attributes'],
				'render_callback' => function ( $attributes ) {
					return $this->render_plugin_loop( $attributes, Archive_Loop::BLOCK, 'second-version' );
				},
			]
		);
	}

	/**
	 * List posts as the plugin's blocks do: with a query of their own, which other code can filter.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $block_name Block name.
	 * @param string $class_name Class of the list.
	 * @return string
	 */
	private function render_plugin_loop( $attributes, $block_name, $class_name ) {
		$items = '';
		foreach ( ( new WP_Query( $this->get_plugin_query( $attributes, $block_name ) ) )->posts as $post ) {
			$items .= sprintf( '<article data-post-id="%1$d" class="post-%1$d%2$s">%3$s</article>', $post->ID, $GLOBALS['wp_query']->in_the_loop ? ' in-the-loop' : '', get_the_title( $post ) );
		}
		return '<div class="' . $class_name . '">' . $items . '</div>';
	}

	/**
	 * Query of a loop. A contextual one lists the page's own posts, paged by the block's number of posts.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $block_name Block name.
	 * @return array WP_Query arguments.
	 */
	private function get_plugin_query( $attributes, $block_name ) {
		$args = [
			'post_type'           => 'post',
			'posts_per_page'      => $attributes['postsToShow'],
			'ignore_sticky_posts' => true,
		];
		if ( ! empty( $attributes['contextualMode'] ) ) {
			$args['offset'] = ( max( 1, (int) get_query_var( 'paged' ) ) - 1 ) * $attributes['postsToShow'];
			$args['cat']    = get_query_var( 'cat' );
			$args['s']      = get_query_var( 's' );
		}
		return apply_filters( 'newspack_blocks_build_articles_query', $args, $attributes, $block_name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Number of pages a contextual loop's posts fill, counted as the plugin does.
	 *
	 * @param int $posts_to_show Number of posts the block shows.
	 * @return int
	 */
	private function count_plugin_pages( $posts_to_show ) {
		$attributes = [
			'postsToShow'    => $posts_to_show,
			'contextualMode' => true,
			'stickyFirst'    => is_home(),
			'className'      => Archive_Loop::CLASS_NAME,
		];
		$count      = new WP_Query(
			array_merge(
				$this->get_plugin_query( $attributes, Archive_Loop::BLOCK ),
				[
					'offset'         => 0,
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'no_found_rows'  => false,
				]
			)
		);
		return (int) ceil( $count->found_posts / $posts_to_show );
	}

	/**
	 * Render a saved copy of one of the theme's templates, whose loop shows two posts, for a
	 * URL whose page exists because the plugin says so.
	 *
	 * @param string $url  URL to visit.
	 * @param string $slug Template slug.
	 * @return string
	 */
	private function render_saved_template( $url, $slug ) {
		add_filter( 'pre_handle_404', '__return_true' );
		$this->go_to( $url );
		remove_filter( 'pre_handle_404', '__return_true' );
		$content = get_block_template( get_stylesheet() . '//' . $slug )->content;
		return do_blocks( preg_replace( '/"postsToShow":\d+,"contextualMode":true/', '"postsToShow":2,"contextualMode":true', $content ) );
	}

	/**
	 * Render one of the theme's templates for a URL.
	 *
	 * @param string $url  URL to visit.
	 * @param string $slug Template slug.
	 * @return string The main landmark.
	 */
	private function render( $url, $slug ) {
		$this->go_to( $url );
		$output = do_blocks( get_block_template( get_stylesheet() . '//' . $slug )->content );
		$this->assertSame( 1, preg_match_all( '#<main\b.*</main>#s', $output, $matches ) );
		return $matches[0][0];
	}

	/**
	 * IDs of the posts in a rendered list, in order.
	 *
	 * @param string $output Rendered markup.
	 * @return int[]
	 */
	private function listed_ids( $output ) {
		preg_match_all( '/<(?:li|article)\b[^>]*class="[^"]*\bpost-(\d+)\b/', $output, $matches );
		return array_map( 'intval', $matches[1] );
	}

	/**
	 * URL of the category archive.
	 *
	 * @param int $page Page number.
	 * @return string
	 */
	private function category_url( $page = 1 ) {
		return add_query_arg( 'paged', $page, home_url( '/?cat=' . $this->category_id ) );
	}

	/**
	 * Names of the blocks in some markup, with patterns resolved.
	 *
	 * @param string $markup Block markup.
	 * @return string[]
	 */
	private function block_names( $markup ) {
		$names = [];
		$queue = resolve_pattern_blocks( parse_blocks( $markup ) );
		while ( $queue ) {
			$block = array_shift( $queue );
			if ( $block['blockName'] ) {
				$names[] = $block['blockName'];
				$queue   = array_merge( $queue, $block['innerBlocks'] );
			}
		}
		return $names;
	}

	/**
	 * No template, part or theme pattern used in them lists posts with core's Query Loop or the block's first version.
	 */
	public function test_templates_use_the_content_loop() {
		$root = dirname( __DIR__ );
		foreach ( array_merge( glob( $root . '/templates/*.html' ), glob( $root . '/parts/*.html' ) ) as $file ) {
			$names = $this->block_names( file_get_contents( $file ) ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			$this->assertNotContains( 'core/query', $names, $file );
			$this->assertNotContains( 'core/post-template', $names, $file );
			$this->assertNotContains( Archive_Loop::V1_BLOCK, $names, $file );
			if ( in_array( basename( $file, '.html' ), array_merge( self::LISTING_TEMPLATES, [ '404' ] ), true ) ) {
				$this->assertContains( Archive_Loop::BLOCK, $names, $file );
			}
		}
	}

	/**
	 * The listing templates follow the Reading setting; a customized one keeps the number it was saved with.
	 */
	public function test_posts_per_page_follows_the_reading_setting() {
		foreach ( self::LISTING_TEMPLATES as $slug ) {
			$template = get_block_template( get_stylesheet() . '//' . $slug );
			$template = $template ?? get_block_file_template( get_stylesheet() . '//' . $slug );
			$this->assertStringContainsString( '"postsToShow":' . self::PER_PAGE . ',', $template->content, $slug );
		}

		$template         = new WP_Block_Template();
		$template->type   = 'wp_template';
		$template->source = 'custom';
		$content          = '<!-- wp:newspack-blocks/content-loop {"postsToShow":7,"contextualMode":true,"className":"newspack-archive-loop"} -->';

		$template->content = $content;
		$this->assertSame( $content, Archive_Loop::filter_template( $template )->content );
	}

	/**
	 * A loop on the same line as its item gets the site's number of posts too.
	 */
	public function test_sets_posts_per_page_in_one_line_markup() {
		$loop = '<!-- wp:newspack-blocks/content-loop {"postsToShow":%d,"contextualMode":true,"className":"newspack-archive-loop"} -->';
		$item = '<!-- wp:newspack-blocks/content-loop-item {"layout":{"type":"default"}} --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item -->';
		$this->assertSame(
			sprintf( $loop, self::PER_PAGE ) . $item,
			Archive_Loop::set_posts_per_page( sprintf( $loop, 7 ) . $item )
		);
	}

	/**
	 * Only a loop that carries the theme's class gets the site's number of posts.
	 */
	public function test_other_loops_keep_their_number_of_posts() {
		$content = '<!-- wp:newspack-blocks/content-loop {"postsToShow":7,"contextualMode":true} -->';
		$this->assertSame( $content, Archive_Loop::set_posts_per_page( $content ) );
	}

	/**
	 * Each step of the fallback: how to register the blocks, and what the list then is.
	 *
	 * @return array[]
	 */
	public function data_steps() {
		return [
			'Content Loop'                               => [ [ 'register_v2' ], 'second-version' ],
			'first version, with the Contextual mode'    => [ [ 'register_v1', true ], 'first-version' ],
			'first version, without the Contextual mode' => [ [ 'register_v1', false ], 'wp-block-post-template' ],
			'no plugin'                                  => [ null, 'wp-block-post-template' ],
		];
	}

	/**
	 * Register the blocks for a step.
	 *
	 * @param array|null $setup Method and arguments.
	 */
	private function register_step( $setup ) {
		if ( $setup ) {
			call_user_func_array( [ $this, $setup[0] ], array_slice( $setup, 1 ) );
		}
	}

	/**
	 * A category archive lists its own posts, page by page, with links to the other pages.
	 *
	 * @dataProvider data_steps
	 *
	 * @param array|null $setup Method and arguments that register the blocks.
	 * @param string     $list  Class of the list.
	 */
	public function test_category_pages( $setup, $list ) {
		$this->register_step( $setup );

		$first  = $this->render( $this->category_url(), 'archive' );
		$second = $this->render( $this->category_url( 2 ), 'archive' );

		$this->assertStringContainsString( $list, $first );
		$this->assertSame( array_slice( $this->post_ids, 0, 3 ), $this->listed_ids( $first ) );
		$this->assertSame( array_slice( $this->post_ids, 3 ), $this->listed_ids( $second ) );
		$this->assertStringContainsString( 'wp-block-query-pagination-next', $first );
		$this->assertStringNotContainsString( 'wp-block-query-pagination-previous', $first );
		$this->assertStringContainsString( 'wp-block-query-pagination-previous', $second );
		$this->assertStringNotContainsString( 'wp-block-query-pagination-next', $second );
		$this->assertFalse( $GLOBALS['wp_query']->in_the_loop );
	}

	/**
	 * A search lists its results, and with none shows one message and the latest posts.
	 *
	 * @dataProvider data_steps
	 *
	 * @param array|null $setup Method and arguments that register the blocks.
	 */
	public function test_search( $setup ) {
		$this->register_step( $setup );

		$results = $this->render( home_url( '/?s=Harbor&paged=2' ), 'search' );
		$this->assertSame( array_slice( $this->post_ids, 3 ), $this->listed_ids( $results ) );
		$this->assertStringNotContainsString( 'nothing matched your search', $results );

		$nothing = $this->render( home_url( '/?s=zzqqxx' ), 'search' );
		$this->assertSame( 1, substr_count( $nothing, 'nothing matched your search' ) );
		$this->assertStringNotContainsString( 'wp-block-query-pagination-next', $nothing );
		$this->assertCount( 4, $this->listed_ids( $nothing ) );
	}

	/**
	 * The blog page puts sticky posts first, as core does, on the first page only.
	 *
	 * @dataProvider data_steps
	 *
	 * @param array|null $setup Method and arguments that register the blocks.
	 */
	public function test_blog_page_shows_sticky_posts_first( $setup ) {
		$this->register_step( $setup );
		$sticky = end( $this->post_ids );
		stick_post( $sticky );

		$first  = $this->listed_ids( $this->render( home_url( '/' ), 'home' ) );
		$second = $this->listed_ids( $this->render( home_url( '/?paged=2' ), 'home' ) );

		$this->assertSame( $sticky, $first[0] );
		$this->assertCount( self::PER_PAGE + 1, $first );
		$this->assertSame( array_slice( $this->post_ids, 1, 3 ), $second );
	}

	/**
	 * The 404 page lists the latest posts whichever block is available.
	 *
	 * @dataProvider data_steps
	 *
	 * @param array|null $setup Method and arguments that register the blocks.
	 */
	public function test_404_lists_the_latest_posts( $setup ) {
		$this->register_step( $setup );
		$this->go_to( home_url( '/?p=999999' ) );
		$output = do_blocks( get_block_template( get_stylesheet() . '//404' )->content );

		$this->assertCount( 4, $this->listed_ids( $output ) );
	}

	/**
	 * What other code changes in the main query, such as its number of posts, shows in the list.
	 *
	 * @dataProvider data_steps
	 *
	 * @param array|null $setup Method and arguments that register the blocks.
	 */
	public function test_follows_changes_to_the_main_query( $setup ) {
		$this->register_step( $setup );
		$hidden = $this->post_ids[0];
		$change = function ( $query ) use ( $hidden ) {
			if ( $query->is_main_query() ) {
				$query->set( 'posts_per_page', 2 );
				$query->set( 'post__not_in', [ $hidden ] ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			}
		};
		add_action( 'pre_get_posts', $change );
		$output = $this->render( $this->category_url( 2 ), 'archive' );
		remove_action( 'pre_get_posts', $change );

		$this->assertSame( array_slice( $this->post_ids, 3 ), $this->listed_ids( $output ) );
	}

	/**
	 * A loop whose number of posts was changed runs its own query.
	 */
	public function test_changed_loop_runs_its_own_query() {
		$this->register_v2();
		$this->go_to( $this->category_url() );
		$attributes = [
			'postsToShow'    => self::PER_PAGE,
			'contextualMode' => true,
			'className'      => 'newspack-archive-loop',
		];
		$args       = [ 'post_type' => 'post' ];

		$this->assertArrayHasKey( Archive_Loop::QUERY_VAR, Archive_Loop::use_main_query( $args, $attributes, Archive_Loop::BLOCK ) );
		$this->assertSame( $args, Archive_Loop::use_main_query( $args, array_merge( $attributes, [ 'postsToShow' => 6 ] ), Archive_Loop::BLOCK ) );
		$this->assertSame( $args, Archive_Loop::use_main_query( $args, array_merge( $attributes, [ 'className' => '' ] ), Archive_Loop::BLOCK ) );
	}

	/**
	 * A loop that shows fewer posts than the Reading setting has pages the main query has no
	 * posts for. They list the loop's posts, and a search doesn't say it found nothing.
	 *
	 * @dataProvider data_plugin_steps
	 *
	 * @param array $setup Method and arguments that register the blocks.
	 */
	public function test_pages_past_the_main_query( $setup ) {
		$this->register_step( $setup );

		$archive = $this->render_saved_template( $this->category_url( 3 ), 'archive' );
		$this->assertSame( 0, $GLOBALS['wp_query']->post_count );
		$this->assertSame( [ end( $this->post_ids ) ], $this->listed_ids( $archive ) );
		$this->assertSame( 3, $this->count_plugin_pages( 2 ) );

		$search = $this->render_saved_template( home_url( '/?s=Harbor&paged=3' ), 'search' );
		$this->assertSame( 0, $GLOBALS['wp_query']->post_count );
		$this->assertSame( [ end( $this->post_ids ) ], $this->listed_ids( $search ) );
		$this->assertStringNotContainsString( 'nothing matched your search', $search );

		$nothing = $this->render_saved_template( home_url( '/?s=zzqqxx' ), 'search' );
		$this->assertSame( 1, substr_count( $nothing, 'nothing matched your search' ) );
	}

	/**
	 * Steps where a plugin provides a contextual loop.
	 *
	 * @return array[]
	 */
	public function data_plugin_steps() {
		return array_slice( $this->data_steps(), 0, 2, true );
	}

	/**
	 * The plugin counts the main query's posts when the loop lists them.
	 */
	public function test_page_count_follows_the_main_query() {
		$this->go_to( $this->category_url( 2 ) );
		$this->assertSame( 2, $this->count_plugin_pages( self::PER_PAGE ) );

		$skip_count = function ( $query ) {
			$query->set( 'no_found_rows', true );
		};
		add_action( 'pre_get_posts', $skip_count );
		$this->go_to( $this->category_url( 2 ) );
		remove_action( 'pre_get_posts', $skip_count );
		$this->assertSame( 0, $GLOBALS['wp_query']->found_posts );
		$this->assertSame( 2, $this->count_plugin_pages( self::PER_PAGE ) );
	}

	/**
	 * A sticky post the blog query leaves out shows on the first page without adding a page.
	 */
	public function test_sticky_posts_do_not_add_a_page() {
		$first_day = end( $this->post_ids );
		stick_post( $first_day );
		$narrow = function ( $query ) {
			if ( $query->is_main_query() ) {
				$query->set( 'post__in', array_slice( $this->post_ids, 0, self::PER_PAGE ) );
			}
		};
		add_action( 'pre_get_posts', $narrow );
		$this->go_to( home_url( '/' ) );
		remove_action( 'pre_get_posts', $narrow );

		$this->assertSame( self::PER_PAGE, $GLOBALS['wp_query']->found_posts );
		$this->assertSame( self::PER_PAGE + 1, $GLOBALS['wp_query']->post_count );
		$this->assertSame( 1, $this->count_plugin_pages( self::PER_PAGE ) );
	}

	/**
	 * A Reading setting above the plugin's limit still shows that many posts, on as many pages
	 * as the main query has.
	 */
	public function test_reading_setting_above_the_plugin_limit() {
		require_once __DIR__ . '/mocks/class-blocks.php';
		\Newspack_Content_Blocks\Blocks::$max = 2;
		$attributes                           = [
			'postsToShow'    => 2,
			'contextualMode' => true,
			'className'      => Archive_Loop::CLASS_NAME,
		];
		$ids                                  = [];
		$pages                                = [];
		foreach ( [ 1, 2 ] as $page ) {
			$this->go_to( $this->category_url( $page ) );
			$query   = new WP_Query( $this->get_plugin_query( $attributes, Archive_Loop::BLOCK ) );
			$ids[]   = wp_list_pluck( $query->posts, 'ID' );
			$pages[] = $this->count_plugin_pages( 2 );
		}
		\Newspack_Content_Blocks\Blocks::$max = 100;

		$this->assertSame( array_chunk( $this->post_ids, self::PER_PAGE ), $ids );
		$this->assertSame( [ 2, 2 ], $pages );
	}

	/**
	 * The lists with images are wide with a line between posts, and keep both with each block that can show them.
	 */
	public function test_lists_with_images_are_wide_with_separators() {
		foreach ( [ 'archive', 'author', 'home', 'search' ] as $slug ) {
			$content = file_get_contents( dirname( __DIR__ ) . "/templates/$slug.html" ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
			foreach ( parse_blocks( $content ) as $block ) {
				if ( 'main' === ( $block['attrs']['tagName'] ?? '' ) ) {
					$aligned = array_column( array_column( $block['innerBlocks'], 'attrs' ), 'align', 'className' );
					$this->assertSame( 'wide', $aligned[ Archive_Loop::CLASS_NAME ] ?? null, $slug );
					$this->assertSame( 'wide', $aligned['wp-block-query-pagination__container'] ?? null, $slug );
				}
			}
			$this->assertStringContainsString( '<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders"', $content, $slug );
		}

		$output = $this->render( $this->category_url(), 'archive' );
		$this->assertMatchesRegularExpression( '/<div class="[^"]*\balignwide\b[^"]*\bwp-block-query\b|<div class="[^"]*\bwp-block-query\b[^"]*\balignwide\b/', $output );
		$list = new WP_HTML_Tag_Processor( $output );
		$this->assertTrue( $list->next_tag( [ 'class_name' => 'wp-block-post-template' ] ) );
		$this->assertTrue( $list->has_class( 'is-style-borders' ) );
		$this->register_v1( true );
		$this->render( $this->category_url(), 'archive' );
		$this->assertSame( 'wide', $this->v1_attributes['align'] ?? null );
		$this->assertSame( 'newspack-archive-loop is-style-borders', $this->v1_attributes['className'] ?? null );
	}

	/**
	 * Both versions of the block run inside the main loop, as an inheriting Query Loop does.
	 */
	public function test_runs_in_the_main_loop() {
		$this->register_v1( true );
		$this->assertStringContainsString( 'in-the-loop', $this->render( $this->category_url(), 'archive' ) );
		$this->register_v2();
		$this->assertStringContainsString( 'in-the-loop', $this->render( $this->category_url(), 'archive' ) );
	}

	/**
	 * Render loops stacked in a template, the contextual ones without the theme's class, on the
	 * category archive or another URL. Each contextual loop goes on from the one before.
	 *
	 * @param array[]     $loops Each with `posts`, the number to show, and optionally `item`, the item's attributes, `columns`, the widths of the columns around the loop, which is in the last one, and `attributes`.
	 * @param string|null $url   URL to visit.
	 * @return string What shows, in order: the position of each post in the archive, "|" after a loop, and the titles of the prompts.
	 */
	private function render_stack( $loops, $url = null ) {
		require_once __DIR__ . '/mocks/class-contextual-query.php';
		require_once __DIR__ . '/mocks/class-content-loop.php';
		$offset = 0;
		unregister_block_type( Archive_Loop::BLOCK );
		register_block_type(
			Archive_Loop::BLOCK,
			[
				'render_callback' => function ( $attributes ) use ( &$offset ) {
					$is_contextual = ! empty( $attributes['contextualMode'] );
					$items         = '';
					foreach ( array_slice( $this->post_ids, $is_contextual ? $offset : 0, $attributes['postsToShow'], true ) as $index => $post_id ) {
						$items .= sprintf( '<article data-post-id="%d">%d</article>', $post_id, $index + 1 );
					}
					$offset += $is_contextual ? $attributes['postsToShow'] : 0;
					return $items ? "<div>$items</div>" : '';
				},
			]
		);

		$markup = '';
		$blocks = [];
		foreach ( $loops as $loop ) {
			$attributes = array_merge(
				[
					'postsToShow'    => $loop['posts'],
					'contextualMode' => true,
				],
				$loop['attributes'] ?? []
			);
			if ( $attributes['contextualMode'] ) {
				$blocks[] = $attributes;
			}
			$inner = '<!-- wp:newspack-blocks/content-loop ' . wp_json_encode( $attributes ) . ' --><!-- wp:newspack-blocks/content-loop-item ' . wp_json_encode( (object) ( $loop['item'] ?? [] ) ) . ' --><!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop -->';
			foreach ( array_reverse( $loop['columns'] ?? [] ) as $index => $width ) {
				$column = '<!-- wp:column ' . wp_json_encode( (object) array_filter( [ 'width' => $width ] ) ) . ' --><div class="wp-block-column">' . ( 0 === $index ? $inner : '' ) . '</div><!-- /wp:column -->';
				$row    = $column . ( $row ?? '' );
			}
			$markup .= isset( $row ) ? '<!-- wp:columns --><div class="wp-block-columns">' . $row . '</div><!-- /wp:columns -->' : $inner;
			$markup .= '|';
			unset( $row );
		}

		$this->go_to( $url ?? $this->category_url() );
		\Newspack_Content_Blocks\Contextual_Query::$blocks = $blocks;
		$output = do_blocks( $markup );
		\Newspack_Content_Blocks\Contextual_Query::$blocks = [];
		return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( [ '</article>', '</div>' ], ' ', $output ) ) ) );
	}

	/**
	 * Set the prompts of Newspack Campaigns.
	 *
	 * @param array ...$prompts Each with `after`, and optionally `title` and `repeats`.
	 */
	private function set_prompts( ...$prompts ) {
		require_once __DIR__ . '/mocks/class-newspack-popups-inserter.php';
		require_once __DIR__ . '/mocks/class-newspack-popups-model.php';
		Newspack_Popups_Inserter::$prompts = array_map(
			function ( $prompt ) {
				return $prompt + [
					'placement' => 'archives',
					'title'     => 'P',
				];
			},
			$prompts
		);
	}

	/**
	 * Stacked loops only list their posts when Newspack Campaigns is off. This runs before the
	 * tests that load its mocks.
	 */
	public function test_stacked_loops_without_campaigns() {
		$this->assertFalse( class_exists( 'Newspack_Popups_Model' ) );
		$this->assertSame( '1 |2 3 4 5 |', $this->render_stack( [ [ 'posts' => 1 ], [ 'posts' => 4 ] ] ) );
	}

	/**
	 * Where prompts go in loops stacked in a template.
	 *
	 * @return array[] Prompts, loops and what shows.
	 */
	public function data_stacks() {
		$once    = [ [ 'after' => 3 ] ];
		$repeats = [
			[
				'after'   => 2,
				'repeats' => true,
			],
		];
		$grid    = function ( $columns, $extra = [], $style = [] ) {
			return [
				'layout' => [
					'type'        => 'grid',
					'columnCount' => $columns,
				] + $extra,
				'style'  => $style,
			];
		};
		$tablet  = [ '@tablet' => [ 'layout' => [ 'columnCount' => 2 ] ] ];
		$picked  = [ 'contextualMode' => false ];

		return [
			'the count goes on from loop to loop'          => [ $once, [ [ 'posts' => 1 ], [ 'posts' => 1 ], [ 'posts' => 3 ] ], '1 |2 |3 P 4 5 |' ],
			'a prompt due in the first loop shows once'    => [ [ [ 'after' => 1 ] ], [ [ 'posts' => 1 ], [ 'posts' => 2 ], [ 'posts' => 2 ] ], '1 P |2 3 |4 5 |' ],
			'a repeating prompt goes on from loop to loop' => [ $repeats, [ [ 'posts' => 1 ], [ 'posts' => 4 ] ], '1 |2 P 3 4 P 5 |' ],
			'two prompts'                                  => [
				[
					[ 'after' => 2 ],
					[
						'after' => 4,
						'title' => 'Q',
					],
				],
				[ [ 'posts' => 1 ], [ 'posts' => 4 ] ],
				'1 |2 P 3 4 Q 5 |',
			],
			'a short page shows it at its end'             => [ [ [ 'after' => 9 ] ], [ [ 'posts' => 1 ], [ 'posts' => 2 ], [ 'posts' => 8 ] ], '1 |2 3 |4 5 P |' ],
			'a short page without posts for the last loop' => [ [ [ 'after' => 9 ] ], [ [ 'posts' => 1 ], [ 'posts' => 4 ], [ 'posts' => 8 ] ], '1 |2 3 4 5 |P |' ],
			'a prompt due as the posts run out shows once' => [ [ [ 'after' => 5 ] ], [ [ 'posts' => 1 ], [ 'posts' => 4 ], [ 'posts' => 8 ] ], '1 |2 3 4 5 P | |' ],
			'a loop that is not contextual'                => [
				$once,
				[
					[
						'posts'      => 3,
						'attributes' => $picked,
					],
					[ 'posts' => 5 ],
					[
						'posts'      => 4,
						'attributes' => $picked,
					],
				],
				'1 2 3 |1 2 3 P 4 5 |1 2 3 4 |',
			],
			'a grid shows it after the row'                => [
				$repeats,
				[
					[ 'posts' => 1 ],
					[
						'posts' => 4,
						'item'  => $grid( 3 ),
					],
				],
				'1 |2 3 4 P 5 |',
			],
			'a grid with other columns on tablets'         => [
				[ [ 'after' => 1 ] ],
				[
					[
						'posts' => 5,
						'item'  => $grid( 4, [], $tablet ),
					],
				],
				'1 2 3 4 P 5 |',
			],
			'a grid that fits its columns'                 => [
				[ [ 'after' => 1 ] ],
				[
					[
						'posts' => 4,
						'item'  => $grid( 2, [ 'minimumColumnWidth' => '12rem' ] ),
					],
				],
				'1 2 3 4 P |',
			],
			'a rail leaves it to the next loop'            => [
				[ [ 'after' => 2 ] ],
				[
					[ 'posts' => 1 ],
					[
						'posts'   => 2,
						'columns' => [ '66.66%', '' ],
					],
					[
						'posts'   => 2,
						'columns' => [ '', '' ],
					],
				],
				'1 |2 3 |4 P 5 |',
			],
		];
	}

	/**
	 * Prompts count the page's stories across the loops stacked in a template.
	 *
	 * @dataProvider data_stacks
	 *
	 * @param array[] $prompts  Prompts.
	 * @param array[] $loops    Loops.
	 * @param string  $expected What shows.
	 */
	public function test_prompts_in_stacked_loops( $prompts, $loops, $expected ) {
		$this->set_prompts( ...$prompts );
		$output = $this->render_stack( $loops );
		$this->set_prompts();
		$this->assertSame( str_replace( ' ', '', $expected ), str_replace( ' ', '', $output ) );
	}

	/**
	 * Search results, and a loop in the content of a post an archive lists, show no prompts.
	 */
	public function test_no_prompts_in_search_or_post_content() {
		$this->set_prompts( [ 'after' => 1 ] );
		$loops  = [ [ 'posts' => 2 ] ];
		$search = $this->render_stack( $loops, home_url( '/?s=Harbor' ) );
		\Newspack_Content_Blocks\Content_Loop::$source = 'post';
		$content = $this->render_stack( $loops );
		\Newspack_Content_Blocks\Content_Loop::$source = 'template';
		$template = $this->render_stack( $loops );
		$this->set_prompts();

		$this->assertSame( [ '1 2 |', '1 2 |', '1 P 2 |' ], [ $search, $content, $template ] );
	}

	/**
	 * Newspack Campaigns' archive prompts appear between the posts, as they do in a Query Loop,
	 * and are looked up once for the list, even when there are none.
	 */
	public function test_shows_archive_prompts_between_posts() {
		require_once __DIR__ . '/mocks/class-newspack-popups-inserter.php';
		$this->register_v2();
		$this->assertStringNotContainsString( 'prompt', $this->render( $this->category_url(), 'archive' ) );

		require_once __DIR__ . '/mocks/class-newspack-popups-model.php';
		foreach ( [ [ 'register_v1', true ], [ 'register_v2' ] ] as $setup ) {
			$this->reregister();
			$this->register_step( $setup );

			Newspack_Popups_Inserter::$lookups = 0;
			Newspack_Popups_Inserter::$prompts = [];
			$this->render( $this->category_url(), 'archive' );
			$this->assertSame( 1, Newspack_Popups_Inserter::$lookups );

			Newspack_Popups_Inserter::$prompts = [
				[
					'placement' => 'archives',
					'after'     => 2,
					'title'     => 'Archive prompt',
				],
				[
					'placement' => 'top',
					'after'     => 1,
					'title'     => 'Story prompt',
				],
			];
			$output                            = $this->render( $this->category_url(), 'archive' );
			Newspack_Popups_Inserter::$prompts = [];

			$this->assertStringNotContainsString( 'Story prompt', $output );
			$this->assertSame( 1, substr_count( $output, 'Archive prompt' ) );
			$this->assertMatchesRegularExpression( '#post-' . $this->post_ids[1] . '\b.*<div class="newspack-archive-loop__prompt">Archive prompt</div><article[^>]*post-' . $this->post_ids[2] . '\b#s', $output );
		}
	}

	/**
	 * The first version of the block gets the settings closest to the blocks in the item.
	 */
	public function test_first_version_gets_matching_settings() {
		$this->register_v1( true );
		$this->render( $this->category_url(), 'archive' );

		$expected = [
			'contextualMode' => true,
			'postsToShow'    => self::PER_PAGE,
			'showImage'      => true,
			'mediaPosition'  => 'right',
			'imageScale'     => 2,
			'imageShape'     => 'landscape',
			'showCaption'    => true,
			'showCategory'   => true,
			'showSubtitle'   => true,
			'showExcerpt'    => true,
			'showAuthor'     => true,
			'showDate'       => true,
			'typeScale'      => 4,
		];
		$this->assertEquals( $expected, array_intersect_key( $this->v1_attributes, $expected ) );
	}

	/**
	 * Without a plugin, a loop that isn't contextual keeps its query settings.
	 */
	public function test_query_loop_keeps_query_settings() {
		$item     = '<!-- wp:newspack-blocks/content-loop-item --><!-- wp:post-title /--><!-- /wp:newspack-blocks/content-loop-item -->';
		$render   = function ( $attributes ) use ( $item ) {
			return $this->listed_ids( do_blocks( '<!-- wp:newspack-blocks/content-loop ' . wp_json_encode( $attributes ) . ' -->' . $item . '<!-- /wp:newspack-blocks/content-loop -->' ) );
		};
		$specific = [ $this->post_ids[3], $this->post_ids[1] ];
		$this->go_to( home_url( '/' ) );

		$this->assertSame(
			array_slice( $this->post_ids, 0, 2 ),
			$render(
				[
					'categories'  => [ $this->category_id ],
					'postsToShow' => 2,
				]
			)
		);
		$this->assertSame(
			$specific,
			$render(
				[
					'specificMode'  => true,
					'specificPosts' => $specific,
				]
			)
		);
		$this->assertSame( [], array_intersect( $this->post_ids, $render( [ 'categoryExclusions' => [ $this->category_id ] ] ) ) );
	}
}
