<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2RestTest
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Contextual_Query;

/**
 * Load More of Content Loop v2, with v2 available.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ContentLoopV2RestTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	const ROUTE = '/newspack-content-blocks/v1/content-loop';

	public function set_up() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		parent::set_up();
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
		$GLOBALS['coauthors_plus'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		self::reset_state();
	}

	public function tear_down() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		self::reset_state();
		unset( $GLOBALS['_wp_current_template_content'], $GLOBALS['_wp_current_template_id'] );
		wp_reset_postdata();
		parent::tear_down();
	}

	/**
	 * Clear request-scoped state.
	 */
	private static function reset_state() {
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		Contextual_Query::reset();
		// A seam: locations are read once per request, and a test can run several.
		$locations = new ReflectionProperty( \Newspack_Content_Blocks\REST\Content_Loop_Controller::class, 'locations' );
		$locations->setAccessible( true );
		$locations->setValue( null, [] );
	}

	/**
	 * Published posts, newest first.
	 *
	 * @param int   $count Number of posts.
	 * @param array $args  Extra post arguments.
	 * @return int[]
	 */
	private static function create_posts( $count, $args = [] ) {
		$ids = [];
		for ( $i = 1; $i <= $count; $i++ ) {
			$ids[] = self::factory()->post->create(
				array_merge(
					[
						'post_status' => 'publish',
						'post_title'  => "Loop post $i",
						'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01' ) - $i * HOUR_IN_SECONDS ),
					],
					$args
				)
			);
		}
		return $ids;
	}

	/**
	 * Markup of a v2 block.
	 *
	 * @param array  $attrs      Attributes.
	 * @param string $item_inner Inner markup of the item template.
	 * @return string
	 */
	private static function loop_markup( $attrs = [], $item_inner = '<!-- wp:post-title /--><!-- wp:post-date /-->' ) {
		$attrs = array_merge(
			[
				'loopId'      => 'zz-loop-a',
				'postsToShow' => 3,
				'moreButton'  => true,
			],
			$attrs
		);
		$json      = wp_json_encode( $attrs );
		$load_more = empty( $attrs['moreButton'] ) ? '' : self::LOAD_MORE_MARKUP;
		return "<!-- wp:newspack-blocks/content-loop $json --><!-- wp:newspack-blocks/content-loop-item -->$item_inner<!-- /wp:newspack-blocks/content-loop-item -->$load_more<!-- /wp:newspack-blocks/content-loop -->";
	}

	/**
	 * A published page holding the given content.
	 *
	 * @param string $content Page content.
	 * @param string $status  Post status.
	 * @return int
	 */
	private static function create_page( $content, $status = 'publish' ) {
		return self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => $status,
				'post_title'   => 'ZZ page',
				'post_content' => $content,
			]
		);
	}

	/**
	 * Ask the route for more posts.
	 *
	 * @param array $params Query parameters.
	 * @return WP_REST_Response
	 */
	private static function load_more( $params ) {
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params( array_merge( [ 'loop_id' => 'zz-loop-a', 'source' => 'post' ], $params ) );
		return rest_do_request( $request );
	}

	/**
	 * Post IDs in the order the markup lists them.
	 *
	 * @param string $html Markup.
	 * @return int[]
	 */
	private static function article_ids( $html ) {
		preg_match_all( '/<article[^>]*data-post-id="(\d+)"/', $html, $matches );
		return array_map( 'intval', $matches[1] );
	}

	/**
	 * Each article element of the markup.
	 *
	 * @param string $html Markup.
	 * @return string[]
	 */
	private static function articles( $html ) {
		preg_match_all( '#<article.*?</article>#s', $html, $matches );
		return $matches[0];
	}

	/**
	 * The page renders its v2 block with a Load more button that names the block,
	 * not its settings.
	 */
	public function test_front_end_renders_load_more_button() {
		self::create_posts( 5 );
		$page_id = self::create_page( self::loop_markup() );
		$this->go_to( get_permalink( $page_id ) );

		$html = do_blocks( get_post( $page_id )->post_content );

		$this->assertMatchesRegularExpression( '#<button[^>]*data-next="[^"]*content-loop[^"]*loop_id=zz-loop-a#', $html );
		$this->assertStringContainsString( 'post_id=' . $page_id, $html );
		$this->assertStringNotContainsString( 'postsToShow', $html );
		$this->assertStringContainsString( 'has-more-button', $html );
	}

	/**
	 * The Load more block prints its Button block, with the block's own styles,
	 * as a button element after the posts, wired for the Load more script.
	 */
	public function test_load_more_block_prints_its_button_block() {
		self::create_posts( 5 );
		$styled  = str_replace(
			[ '<!-- wp:buttons -->', '{"tagName":"button"}', 'wp-element-button"' ],
			[ '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->', '{"tagName":"button","backgroundColor":"accent","style":{"dimensions":{"width":"100%"}}}', 'wp-element-button has-accent-background-color has-background"' ],
			self::LOAD_MORE_MARKUP
		);
		$markup  = str_replace( self::LOAD_MORE_MARKUP, $styled, self::loop_markup( [ 'infiniteScroll' => true ] ) );
		$page_id = self::create_page( $markup );
		$this->go_to( get_permalink( $page_id ) );

		$html = do_blocks( get_post( $page_id )->post_content );

		$this->assertMatchesRegularExpression( '#</article></div></div><div class="wp-block-newspack-blocks-content-loop-load-more[^"]*"><div class="wp-block-buttons is-content-justification-center#', $html );
		$this->assertMatchesRegularExpression( '~<div [^>]*class="wp-block-button [^"]*wp-block-button__width-100[^"]*"><button [^>]+><span class="label">More stories</span><span class="loading"></span></button></div></div><p class="error" role="alert" data-message="Couldn&\#039;t load more\. Try again\."></p>~', $html );
		$this->assertMatchesRegularExpression( '#<p class="status" role="status" aria-live="polite" data-loading="Loading more posts" data-loaded="More posts loaded" data-end="No more posts" data-loaded-end="More posts loaded\. No more posts\."></p></div>#', $html );
		$processor = new WP_HTML_Tag_Processor( $html );
		$processor->next_tag( 'button' );
		$this->assertSame( 'button', $processor->get_attribute( 'type' ) );
		$this->assertSame( 'wp-block-button__link wp-element-button has-accent-background-color has-background', $processor->get_attribute( 'class' ) );
		$this->assertStringContainsString( 'loop_id=zz-loop-a', $processor->get_attribute( 'data-next' ) );
		$this->assertSame( 'true', $processor->get_attribute( 'data-infinite-scroll' ) );
		$this->assertSame( 1, substr_count( $html, '<button' ), 'The button prints once, not once per post.' );
	}

	/**
	 * Without a Load more block, a loop set to Load more shows no button.
	 */
	public function test_no_load_more_button_without_the_load_more_block() {
		self::create_posts( 5 );
		$page_id = self::create_page( str_replace( self::LOAD_MORE_MARKUP, '', self::loop_markup() ) );
		$this->go_to( get_permalink( $page_id ) );

		$html = do_blocks( get_post( $page_id )->post_content );

		$this->assertStringContainsString( '<article', $html );
		$this->assertStringNotContainsString( 'data-next', $html );
		$this->assertStringNotContainsString( 'has-more-button', $html );
	}

	/**
	 * A Load more button without a label, or saved as a link, prints no button
	 * and leaves the loop without the Load more state.
	 */
	public function test_load_more_block_without_a_usable_button_prints_nothing() {
		self::create_posts( 5 );
		$variants = [
			'empty label' => str_replace( 'More stories</button>', '</button>', self::LOAD_MORE_MARKUP ),
			'link'        => str_replace(
				[ '{"tagName":"button"}', '<button type="button" class="wp-block-button__link wp-element-button">More stories</button>' ],
				[ '{"tagName":"a"}', '<a class="wp-block-button__link wp-element-button">More stories</a>' ],
				self::LOAD_MORE_MARKUP
			),
		];
		foreach ( $variants as $name => $load_more ) {
			$page_id = self::create_page( str_replace( self::LOAD_MORE_MARKUP, $load_more, self::loop_markup() ) );
			$this->go_to( get_permalink( $page_id ) );

			$html = do_blocks( get_post( $page_id )->post_content );

			$this->assertStringContainsString( '<article', $html, $name );
			$this->assertStringNotContainsString( 'data-next', $html, $name );
			$this->assertStringNotContainsString( 'has-more-button', $html, $name );
		}
	}

	/**
	 * The Load more block prints nothing when there are no more posts, or when
	 * the loop isn't set to Load more.
	 */
	public function test_load_more_block_hidden_without_more_posts() {
		self::create_posts( 3 );
		$page_id = self::create_page( self::loop_markup() );
		$this->go_to( get_permalink( $page_id ) );
		$this->assertStringNotContainsString( 'content-loop-load-more', do_blocks( get_post( $page_id )->post_content ) );

		self::create_posts( 3 );
		$markup = str_replace( '"moreButton":true', '"moreButton":false', self::loop_markup() );
		$this->assertStringContainsString( self::LOAD_MORE_MARKUP, $markup );
		$this->assertStringNotContainsString( 'content-loop-load-more', do_blocks( $markup ) );
	}

	/**
	 * A block saved before it had a loop ID has no Load more button.
	 */
	public function test_no_load_more_button_without_loop_id() {
		self::create_posts( 5 );
		$page_id = self::create_page( self::loop_markup( [ 'loopId' => '' ] ) );
		$this->go_to( get_permalink( $page_id ) );

		$this->assertStringNotContainsString( 'data-next', do_blocks( get_post( $page_id )->post_content ) );
	}

	/**
	 * A block the route can't find where the page says it lives, such as one in
	 * a widget area, gets no Load more button.
	 */
	public function test_no_load_more_button_when_the_route_cannot_find_the_block() {
		self::create_posts( 5 );
		$page_id = self::create_page( '<!-- wp:paragraph --><p>No loop here.</p><!-- /wp:paragraph -->' );
		$this->go_to( get_permalink( $page_id ) );

		$html = do_blocks( self::loop_markup() );

		$this->assertStringContainsString( '<article', $html );
		$this->assertStringNotContainsString( 'data-next', $html );
		$this->assertStringNotContainsString( 'has-more-button', $html );
	}

	/**
	 * A block in the block template being rendered gets a Load more button that
	 * names the template; without a known template it gets none.
	 */
	public function test_load_more_button_for_a_block_in_the_rendered_template() {
		switch_theme( 'twentytwentyfive' );
		add_theme_support( 'block-templates' );
		self::create_posts( 5 );
		$template_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'home',
				'post_title'   => 'Home',
				'post_status'  => 'publish',
				'post_content' => self::loop_markup(),
			]
		);
		wp_set_object_terms( $template_id, 'twentytwentyfive', 'wp_theme' );
		$this->go_to( home_url( '/' ) );

		$without_template = do_blocks( self::loop_markup() );
		self::reset_state();
		$GLOBALS['_wp_current_template_id'] = 'twentytwentyfive//home'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$with_template                      = do_blocks( self::loop_markup() );

		$this->assertStringNotContainsString( 'data-next', $without_template );
		$this->assertMatchesRegularExpression( '#data-next="[^"]*template=twentytwentyfive%2F%2Fhome#', $with_template );
	}

	/**
	 * A published home template for the default block theme, holding the content.
	 *
	 * @param string $content Template content.
	 */
	private static function create_home_template( $content ) {
		switch_theme( 'twentytwentyfive' );
		add_theme_support( 'block-templates' );
		$template_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'home',
				'post_title'   => 'Home',
				'post_status'  => 'publish',
				'post_content' => $content,
			]
		);
		wp_set_object_terms( $template_id, 'twentytwentyfive', 'wp_theme' );
	}

	/**
	 * Count the block template lookups made from now on.
	 *
	 * @return object Holds the count in `calls`.
	 */
	private static function count_template_lookups() {
		$counter = (object) [ 'calls' => 0 ];
		add_filter(
			'pre_get_block_template',
			function ( $template ) use ( $counter ) {
				++$counter->calls;
				return $template;
			}
		);
		return $counter;
	}

	/**
	 * A block found in the page's content gets its button without the block
	 * template being loaded.
	 */
	public function test_load_more_button_for_a_block_in_post_content_skips_the_template() {
		self::create_posts( 5 );
		self::create_home_template( '<!-- wp:post-content /-->' );
		$page_id = self::create_page( self::loop_markup() );
		$this->go_to( get_permalink( $page_id ) );
		$GLOBALS['_wp_current_template_id'] = 'twentytwentyfive//home'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$template_lookups                   = self::count_template_lookups();

		$html = do_blocks( '<!-- wp:post-content /-->' );

		$this->assertStringContainsString( 'data-next', $html );
		$this->assertSame( 0, $template_lookups->calls );
	}

	/**
	 * A block in the template and one copied into the page's content share a
	 * loop ID; each Load more button loads its own block's posts.
	 */
	public function test_load_more_finds_the_block_where_it_lives() {
		$posts    = self::create_posts( 8 );
		$template = self::loop_markup( [], '<!-- wp:post-date /-->' ) . '<!-- wp:post-content /-->';
		self::create_home_template( $template );
		$page_id = self::create_page( self::loop_markup( [], '<!-- wp:post-title /-->' ) );
		$this->go_to( get_permalink( $page_id ) );
		$GLOBALS['_wp_current_template_id'] = 'twentytwentyfive//home'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		preg_match_all( '/data-next="([^"]+)"/', do_blocks( $template ), $urls );
		$this->assertCount( 2, $urls[1] );
		self::reset_state();
		$loaded = [];
		foreach ( $urls[1] as $url ) {
			wp_parse_str( (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY ), $params );
			$loaded[] = self::load_more(
				array_merge(
					$params,
					[
						'shown_count'   => 3,
						'last_shown_id' => $posts[2],
					]
				)
			)->get_data()['items'][0]['html'];
		}

		$this->assertStringContainsString( 'wp-block-post-date', $loaded[0] );
		$this->assertStringNotContainsString( 'wp-block-post-title', $loaded[0] );
		$this->assertStringContainsString( 'wp-block-post-title', $loaded[1] );
		$this->assertStringNotContainsString( 'wp-block-post-date', $loaded[1] );
	}

	/**
	 * Several blocks in one template load it once between them.
	 */
	public function test_load_more_buttons_for_blocks_in_one_template_load_it_once() {
		self::create_posts( 8 );
		$template = self::loop_markup( [ 'postsToShow' => 2 ] ) . self::loop_markup(
			[
				'loopId'      => 'zz-loop-b',
				'postsToShow' => 2,
			]
		);
		self::create_home_template( $template );
		$this->go_to( home_url( '/' ) );
		$GLOBALS['_wp_current_template_id'] = 'twentytwentyfive//home'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$template_lookups                   = self::count_template_lookups();

		$html = do_blocks( $template );

		$this->assertSame( 2, substr_count( $html, 'data-next=' ) );
		$this->assertSame( 1, $template_lookups->calls );
	}

	/**
	 * Items the route renders match the items of the page.
	 */
	public function test_load_more_html_matches_front_end_item_markup() {
		$posts   = self::create_posts( 5 );
		$page_id = self::create_page( self::loop_markup( [ 'postsToShow' => 2 ] ) );
		$this->go_to( get_permalink( $page_id ) );
		$front_end = self::articles( do_blocks( get_post( $page_id )->post_content ) );
		self::reset_state();

		$response = self::load_more(
			[
				'post_id'     => $page_id,
				'shown_count' => 0,
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ $posts[0], $posts[1] ], $response->get_data()['ids'] );
		$this->assertSame( $front_end, wp_list_pluck( $response->get_data()['items'], 'html' ) );
	}

	/**
	 * With the Borders style, each loaded post starts with a separator, since it
	 * always follows a post the page already shows.
	 */
	public function test_loaded_posts_with_borders_follow_a_separator() {
		self::create_posts( 5 );
		$markup  = str_replace( '<!-- wp:newspack-blocks/content-loop-item -->', '<!-- wp:newspack-blocks/content-loop-item {"className":"is-style-borders"} -->', self::loop_markup( [ 'postsToShow' => 2 ] ) );
		$page_id = self::create_page( $markup );

		$response = self::load_more(
			[
				'post_id'     => $page_id,
				'shown_count' => 2,
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$loaded_items = wp_list_pluck( $response->get_data()['items'], 'html' );
		$this->assertCount( 2, $loaded_items );
		foreach ( $loaded_items as $html ) {
			$this->assertMatchesRegularExpression( '#^<hr class="wp-block-separator has-alpha-channel-opacity is-style-wide"\s*/?>\s*<article#', $html );
		}
	}

	/**
	 * A loop ID the location doesn't hold is not found.
	 */
	public function test_unknown_loop_id_returns_404() {
		self::create_posts( 2 );
		$page_id = self::create_page( self::loop_markup() );

		$response = self::load_more(
			[
				'loop_id'     => 'zz-loop-missing',
				'post_id'     => $page_id,
				'shown_count' => 3,
			]
		);

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * A block in a post the visitor can't read is not found.
	 */
	public function test_block_in_unreadable_post_returns_404() {
		self::create_posts( 2 );
		$page_id = self::create_page( self::loop_markup(), 'draft' );

		$response = self::load_more(
			[
				'post_id'     => $page_id,
				'shown_count' => 3,
			]
		);

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * Load more continues after the posts the block shows, and stops at the end.
	 */
	public function test_load_more_continues_by_shown_count() {
		$posts   = self::create_posts( 7 );
		$page_id = self::create_page( self::loop_markup() );

		$second = self::load_more(
			[
				'post_id'       => $page_id,
				'shown_count'   => 3,
				'last_shown_id' => $posts[2],
			]
		)->get_data();
		$third  = self::load_more(
			[
				'post_id'       => $page_id,
				'shown_count'   => 6,
				'last_shown_id' => $posts[5],
			]
		)->get_data();

		$this->assertSame( array_slice( $posts, 3, 3 ), $second['ids'] );
		$this->assertStringContainsString( 'loop_id=zz-loop-a', $second['next'] );
		$this->assertSame( [ $posts[6] ], $third['ids'] );
		$this->assertSame( '', $third['next'] );
	}

	/**
	 * Load more for a block saved above the cap loads the cap's worth of posts,
	 * as the first render shows.
	 */
	public function test_load_more_for_a_block_above_the_cap_loads_the_cap() {
		$posts   = self::create_posts( 205 );
		$page_id = self::create_page( self::loop_markup( [ 'postsToShow' => 150 ] ) );

		$data = self::load_more(
			[
				'post_id'       => $page_id,
				'shown_count'   => 100,
				'last_shown_id' => $posts[99],
			]
		)->get_data();

		$this->assertSame( array_slice( $posts, 100, 100 ), $data['ids'] );
	}

	/**
	 * A post published after the page loaded doesn't make Load more repeat one.
	 */
	public function test_load_more_does_not_repeat_after_a_new_post_is_published() {
		$posts   = self::create_posts( 7 );
		$page_id = self::create_page( self::loop_markup() );
		self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_date'   => '2026-01-01 00:30:00',
			]
		);

		$ids = self::load_more(
			[
				'post_id'       => $page_id,
				'shown_count'   => 3,
				'last_shown_id' => $posts[2],
			]
		)->get_data()['ids'];

		$this->assertSame( array_slice( $posts, 3, 3 ), $ids );
	}

	/**
	 * Posts shown by other blocks are left out.
	 */
	public function test_load_more_leaves_out_posts_shown_elsewhere() {
		$posts   = self::create_posts( 7 );
		$page_id = self::create_page( self::loop_markup() );

		$ids = self::load_more(
			[
				'post_id'       => $page_id,
				'shown_count'   => 3,
				'last_shown_id' => $posts[2],
				'exclude_ids'   => [ $posts[3] ],
			]
		)->get_data()['ids'];

		$this->assertSame( array_slice( $posts, 4, 3 ), $ids );
	}

	/**
	 * A shown count past the cap is refused.
	 */
	public function test_shown_count_above_cap_is_rejected() {
		$page_id = self::create_page( self::loop_markup() );

		$response = self::load_more(
			[
				'post_id'     => $page_id,
				'shown_count' => 1001,
			]
		);

		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * A request whose shown posts reach past every post the block matches gets
	 * nothing back, and no further URL.
	 */
	public function test_shown_count_past_the_end_returns_nothing() {
		$posts   = self::create_posts( 4 );
		$page_id = self::create_page( self::loop_markup() );

		$data = self::load_more(
			[
				'post_id'       => $page_id,
				'shown_count'   => 500,
				'last_shown_id' => $posts[3],
			]
		)->get_data();

		$this->assertSame( [], $data['ids'] );
		$this->assertSame( [], $data['items'] );
		$this->assertSame( '', $data['next'] );
	}

	/**
	 * A load that brings the posts shown to the cap names no further URL, so
	 * the button ends rather than failing.
	 */
	public function test_load_more_ends_at_the_shown_count_cap() {
		$posts   = self::create_posts( 6 );
		$page_id = self::create_page( self::loop_markup() );
		$filter  = function ( $result, $query ) use ( $posts ) {
			if ( ! in_array( (int) $query->get( 'offset' ), [ 997, 998 ], true ) ) {
				return $result;
			}
			$query->found_posts = 5000;
			return array_map( 'get_post', array_slice( $posts, 0, 3 ) );
		};
		add_filter( 'posts_pre_query', $filter, 10, 2 );

		$at_cap    = self::load_more(
			[
				'post_id'     => $page_id,
				'shown_count' => 998,
			]
		)->get_data();
		$below_cap = self::load_more(
			[
				'post_id'     => $page_id,
				'shown_count' => 997,
			]
		)->get_data();
		remove_filter( 'posts_pre_query', $filter, 10 );

		$this->assertCount( 3, $at_cap['ids'] );
		$this->assertSame( '', $at_cap['next'] );
		$this->assertNotSame( '', $below_cap['next'] );
	}

	/**
	 * A contextual block whose Load more would start past the cap shows no
	 * button.
	 */
	public function test_no_load_more_button_past_the_contextual_offset_cap() {
		self::create_posts( 4 );
		self::create_home_template( self::loop_markup( [ 'contextualMode' => true ] ) );
		$this->go_to( home_url( '/' ) );
		$GLOBALS['_wp_current_template_id'] = 'twentytwentyfive//home'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$method                             = new ReflectionMethod( Newspack_Content_Blocks\Content_Loop::class, 'get_load_more_url' );
		$method->setAccessible( true );
		$query              = new WP_Query();
		$query->found_posts = 50000;
		$query->post_count  = 3;
		$attributes         = [
			'moreButton'     => true,
			'loopId'         => 'zz-loop-a',
			'contextualMode' => true,
		];
		$url                = function ( $start ) use ( $method, $attributes, $query ) {
			return $method->invoke(
				null,
				$attributes,
				$query,
				[ 'offset' => $start ],
				[
					'page_start' => $start,
					'page_end'   => $start + 3,
				]
			);
		};

		$this->assertStringContainsString( 'contextualOffset=10000', $url( 10000 ) );
		$this->assertSame( '', $url( 10001 ) );
	}

	/**
	 * A request that doesn't say where its block lives is refused.
	 */
	public function test_request_without_source_is_rejected() {
		self::create_posts( 4 );
		$page_id = self::create_page( self::loop_markup() );
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params(
			[
				'loop_id' => 'zz-loop-a',
				'post_id' => $page_id,
			]
		);

		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}

	/**
	 * A contextual offset past the cap is refused.
	 */
	public function test_contextual_offset_above_cap_is_rejected() {
		$page_id = self::create_page( self::loop_markup() );

		$response = self::load_more(
			[
				'post_id'          => $page_id,
				'contextualOffset' => 10001,
			]
		);

		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * A contextual v2 block in a template continues in the order of its stack,
	 * even when only a block below it puts sticky posts first.
	 */
	public function test_contextual_load_more_keeps_stack_order() {
		switch_theme( 'twentytwentyfive' );
		add_theme_support( 'block-templates' );
		$category_id = self::factory()->category->create();
		$posts       = self::create_posts( 4, [ 'post_category' => [ $category_id ] ] );
		stick_post( $posts[3] );
		$template_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_template',
				'post_name'    => 'category',
				'post_title'   => 'Category',
				'post_status'  => 'publish',
				'post_content' => self::loop_markup(
					[
						'contextualMode' => true,
						'postsToShow'    => 1,
					]
				) . '<!-- wp:newspack-blocks/homepage-articles {"contextualMode":true,"postsToShow":1,"stickyFirst":true} /-->',
			]
		);
		wp_set_object_terms( $template_id, 'twentytwentyfive', 'wp_theme' );

		$ids = self::load_more(
			[
				'template'         => 'twentytwentyfive//category',
				'source'           => 'template',
				'shown_count'      => 1,
				'last_shown_id'    => $posts[3],
				'contextualOffset' => 0,
				'contextualQuery'  => [
					'taxonomy' => 'category',
					'terms'    => [ $category_id ],
				],
			]
		)->get_data()['ids'];
		unstick_post( $posts[3] );

		$this->assertSame( [ $posts[0] ], $ids );
	}

	/**
	 * A post with no featured image or excerpt still gets its item.
	 */
	public function test_empty_post_with_no_image_renders_item() {
		$post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_title'   => 'Bare post',
				'post_content' => '',
				'post_excerpt' => '',
			]
		);
		$page_id = self::create_page( self::loop_markup( [], '<!-- wp:post-featured-image /--><!-- wp:post-title /--><!-- wp:post-excerpt /-->' ) );

		$items = self::load_more(
			[
				'post_id'     => $page_id,
				'shown_count' => 0,
			]
		)->get_data()['items'];

		$this->assertSame( [ $post_id ], self::article_ids( $items[0]['html'] ) );
		$this->assertStringContainsString( 'Bare post', $items[0]['html'] );
	}
}
