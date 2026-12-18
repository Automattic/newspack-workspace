<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2SponsorBylineTest
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Content_Loop;
use Newspack_Content_Blocks\Content_Loop_Labels;
use Newspack_Content_Blocks\Content_Loop_Sponsor_Byline;

/**
 * The Sponsor Byline block, and the Byline and Avatar blocks it stands in for.
 */
class ContentLoopV2SponsorBylineTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		\Newspack_Content_Blocks\Blocks::reset_deduplication();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = null;
		// A seam: sponsors are looked up once per request, and the tests run several in one process.
		$sponsors = new ReflectionProperty( Content_Loop_Sponsor_Byline::class, 'sponsors' );
		$sponsors->setAccessible( true );
		$sponsors->setValue( null, [] );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = null;
		foreach ( [ 'newspack/byline', 'newspack/avatar' ] as $name ) {
			if ( WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				unregister_block_type( $name );
			}
		}
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( $registry->get_all_registered() as $pattern ) {
			if ( 0 === strpos( $pattern['name'], 'newspack/content-loop-v2-' ) ) {
				$registry->unregister( $pattern['name'] );
			}
		}
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		wp_reset_postdata();
		parent::tear_down();
	}

	/**
	 * Turn the flag on. Only call from a test that runs in its own process.
	 */
	private static function enable_v2() {
		define( 'NEWSPACK_CONTENT_LOOP_V2', true ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing
	}

	/**
	 * Titles of the posts the stand-in Byline and Avatar rendered for.
	 *
	 * @var string[]
	 */
	private static $people_rendered_for = [];

	/**
	 * Register stand-ins for newspack-plugin's Byline and Avatar blocks.
	 */
	private static function register_people_blocks() {
		self::$people_rendered_for = [];
		register_block_type(
			'newspack/byline',
			[
				'render_callback' => function () {
					self::$people_rendered_for[] = get_the_title();
					return '<p class="test-author-byline">By ' . esc_html( get_the_title() ) . '</p>';
				},
			]
		);
		register_block_type(
			'newspack/avatar',
			[
				'render_callback' => function () {
					self::$people_rendered_for[] = get_the_title();
					return '<p class="test-author-avatar"></p>';
				},
			]
		);
	}

	/**
	 * Render the Sponsor Byline block with a post as its context.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function render_sponsor_byline( $post_id ) {
		$parsed = [
			'blockName'    => Content_Loop_Labels::SPONSOR_BYLINE_BLOCK,
			'attrs'        => [],
			'innerBlocks'  => [],
			'innerHTML'    => '',
			'innerContent' => [],
		];
		return ( new WP_Block(
			$parsed,
			[
				'postId'   => $post_id,
				'postType' => 'post',
			]
		) )->render();
	}

	/**
	 * A sponsor as newspack-sponsors returns it.
	 *
	 * @param array $overrides Fields to change.
	 * @return array
	 */
	private static function sponsor( $overrides = [] ) {
		return array_merge(
			[
				'sponsor_flag'           => 'Paid Content',
				'sponsor_name'           => 'Riverbend Bank',
				'sponsor_url'            => 'https://example.test/riverbend',
				'sponsor_byline'         => 'Sponsored by',
				'sponsor_id'             => 1001,
				'sponsor_scope'          => 'native',
				'sponsor_byline_display' => 'sponsor',
				'sponsor_logo'           => [
					'src'        => 'https://example.test/logo.png',
					'img_width'  => 80,
					'img_height' => 20,
				],
			],
			$overrides
		);
	}

	/**
	 * A loop of every published post, whose item holds the given blocks.
	 *
	 * @param string $item_blocks Item template markup.
	 * @return string
	 */
	private static function loop( $item_blocks ) {
		return '<!-- wp:newspack-blocks/content-loop {"postsToShow":5} --><!-- wp:newspack-blocks/content-loop-item -->'
			. $item_blocks
			. '<!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop -->';
	}

	/**
	 * Item markup with the sponsor byline beside the author's Byline and Avatar.
	 */
	const ITEM_WITH_SPONSOR_BYLINE = '<!-- wp:post-title /--><!-- wp:newspack/avatar /--><!-- wp:newspack-blocks/content-loop-sponsor-byline /--><!-- wp:newspack/byline /-->';

	/**
	 * The block is registered with the flag off too, and reads the item's post.
	 */
	public function test_block_registered() {
		$block_type = WP_Block_Type_Registry::get_instance()->get_registered( Content_Loop_Labels::SPONSOR_BYLINE_BLOCK );

		$this->assertNotNull( $block_type );
		$this->assertContains( 'postId', $block_type->uses_context );
		$this->assertContains( Content_Loop_Labels::SPONSOR_BYLINE_BLOCK, Content_Loop_Labels::BLOCKS );
	}

	/**
	 * With the flag off, the block prints nothing.
	 */
	public function test_renders_nothing_when_flag_off() {
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		$post_id = self::factory()->post->create();

		$this->assertSame( '', self::render_sponsor_byline( $post_id ) );
	}

	/**
	 * A native sponsor that replaces the author gets v1's sponsor byline: logo,
	 * prefix and linked name, all as sponsored links.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_native_sponsor_replacing_author() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		$post_id = self::factory()->post->create();

		$output = self::render_sponsor_byline( $post_id );

		$this->assertMatchesRegularExpression( '/^<div class="[^"]*\bwp-block-newspack-blocks-content-loop-sponsor-byline\b/', $output );
		$this->assertMatchesRegularExpression( '/^<div class="[^"]*\bentry-sponsors\b/', $output );
		$this->assertStringNotContainsString( 'plus-author', $output );
		$this->assertStringContainsString(
			'<span class="sponsor-logos"><a href="https://example.test/riverbend" target="_blank" rel="sponsored nofollow"><img src="https://example.test/logo.png" alt="Riverbend Bank" width="80" height="20"></a></span>',
			$output
		);
		$this->assertStringContainsString(
			'<span class="byline sponsor-byline">Sponsored by <span class="author"><a target="_blank" rel="sponsored nofollow" href="https://example.test/riverbend">Riverbend Bank</a></span></span>',
			$output
		);
		$this->assertTrue( Content_Loop_Sponsor_Byline::replaces_authors( $post_id ) );
	}

	/**
	 * A sponsor set to show authors marks the byline as followed by the author.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_native_sponsor_with_authors() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor( [ 'sponsor_byline_display' => 'author' ] ) ];
		$post_id = self::factory()->post->create();

		$output = self::render_sponsor_byline( $post_id );

		$this->assertMatchesRegularExpression( '/class="[^"]*\bentry-sponsors plus-author\b/', $output );
		$this->assertStringContainsString( 'Sponsored by <span class="author">', $output );
		$this->assertFalse( Content_Loop_Sponsor_Byline::replaces_authors( $post_id ) );
	}

	/**
	 * Several sponsors are listed with the first one's prefix, and only those
	 * with a logo add one.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_several_sponsors() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [
			self::sponsor( [ 'sponsor_name' => 'Alpha' ] ),
			self::sponsor(
				[
					'sponsor_name'   => 'Bravo',
					'sponsor_byline' => 'Presented by',
					'sponsor_url'    => '',
					'sponsor_logo'   => [],
				]
			),
			self::sponsor( [ 'sponsor_name' => 'Charlie' ] ),
		];
		$post_id = self::factory()->post->create();

		$output = self::render_sponsor_byline( $post_id );
		$text   = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $output ) ) );

		$this->assertSame( 'Sponsored by Alpha, Bravo and Charlie', $text );
		$this->assertSame( 2, substr_count( $output, '<img ' ) );
		$this->assertStringContainsString( '<span class="author">Bravo</span>', $output );
	}

	/**
	 * An underwritten sponsor shows no sponsor byline, as in v1.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_underwritten_sponsor_shows_nothing() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor( [ 'sponsor_scope' => 'underwritten' ] ) ];
		$post_id = self::factory()->post->create();

		$this->assertSame( '', self::render_sponsor_byline( $post_id ) );
		$this->assertFalse( Content_Loop_Sponsor_Byline::replaces_authors( $post_id ) );
	}

	/**
	 * A post set to show as native-sponsored shows its underwritten sponsors.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_post_scope_override_to_native() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor( [ 'sponsor_scope' => 'underwritten' ] ) ];
		$post_id = self::factory()->post->create( [ 'meta_input' => [ 'newspack_sponsor_sponsorship_scope' => 'native' ] ] );

		$this->assertStringContainsString( 'Riverbend Bank', self::render_sponsor_byline( $post_id ) );
	}

	/**
	 * A post set to show as underwritten shows no sponsor byline.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_post_scope_override_to_underwritten() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		$post_id = self::factory()->post->create( [ 'meta_input' => [ 'newspack_sponsor_sponsorship_scope' => 'underwritten' ] ] );

		$this->assertSame( '', self::render_sponsor_byline( $post_id ) );
	}

	/**
	 * The post's own byline setting wins over its sponsors', both ways.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_post_byline_override() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		$shows_author = self::factory()->post->create( [ 'meta_input' => [ 'newspack_sponsor_native_byline_display' => 'author' ] ] );

		$this->assertStringContainsString( 'plus-author', self::render_sponsor_byline( $shows_author ) );
		$this->assertFalse( Content_Loop_Sponsor_Byline::replaces_authors( $shows_author ) );

		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor( [ 'sponsor_byline_display' => 'author' ] ) ];
		$hides_author = self::factory()->post->create( [ 'meta_input' => [ 'newspack_sponsor_native_byline_display' => 'sponsor' ] ] );

		$this->assertStringNotContainsString( 'plus-author', self::render_sponsor_byline( $hides_author ) );
		$this->assertTrue( Content_Loop_Sponsor_Byline::replaces_authors( $hides_author ) );
	}

	/**
	 * A post without sponsors shows nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_sponsors_shows_nothing() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [];
		$post_id = self::factory()->post->create();

		$this->assertSame( '', self::render_sponsor_byline( $post_id ) );
		$this->assertFalse( Content_Loop_Sponsor_Byline::replaces_authors( $post_id ) );
	}

	/**
	 * Without newspack-sponsors, the block shows nothing and hides nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sponsors_plugin_inactive_shows_nothing() {
		self::enable_v2();
		$post_id = self::factory()->post->create();

		$this->assertSame( '', self::render_sponsor_byline( $post_id ) );
		$this->assertFalse( Content_Loop_Sponsor_Byline::replaces_authors( $post_id ) );
		$this->assertNull( Content_Loop_Sponsor_Byline::get_editor_data( $post_id ) );
	}

	/**
	 * In an item with a Sponsor Byline, a sponsor that replaces the author
	 * hides that post's Byline and Avatar, and only that post's.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_item_hides_author_where_sponsor_replaces_it() {
		self::enable_v2();
		self::register_people_blocks();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		self::factory()->post->create(
			[
				'post_title' => 'Unsponsored',
				'post_date'  => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'meta_input' => [ 'newspack_sponsor_sponsorship_scope' => 'underwritten' ],
			]
		);
		self::factory()->post->create(
			[
				'post_title' => 'Sponsored',
				'post_date'  => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			]
		);

		$output   = do_blocks( self::loop( self::ITEM_WITH_SPONSOR_BYLINE ) );
		$articles = preg_split( '/<article /', $output );

		$this->assertCount( 3, $articles );
		$this->assertStringContainsString( 'Sponsored by', $articles[1] );
		$this->assertStringNotContainsString( 'test-author-byline', $articles[1] );
		$this->assertStringNotContainsString( 'test-author-avatar', $articles[1] );
		$this->assertStringNotContainsString( 'Sponsored by', $articles[2] );
		$this->assertStringContainsString( 'By Unsponsored', $articles[2] );
		$this->assertStringContainsString( 'test-author-avatar', $articles[2] );
	}

	/**
	 * A Byline or Avatar the sponsor replaces is skipped, not rendered and
	 * thrown away, so its author lookups never run.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_hidden_author_blocks_never_render() {
		self::enable_v2();
		self::register_people_blocks();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		self::factory()->post->create(
			[
				'post_title' => 'Unsponsored',
				'post_date'  => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'meta_input' => [ 'newspack_sponsor_sponsorship_scope' => 'underwritten' ],
			]
		);
		self::factory()->post->create( [ 'post_title' => 'Sponsored' ] );

		do_blocks( self::loop( self::ITEM_WITH_SPONSOR_BYLINE ) );

		$this->assertSame( [ 'Unsponsored', 'Unsponsored' ], self::$people_rendered_for );
	}

	/**
	 * An item looks its post's sponsors up once, though both the item and its
	 * Sponsor Byline need them.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_item_looks_sponsors_up_once_per_post() {
		self::enable_v2();
		self::register_people_blocks();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		self::factory()->post->create( [ 'post_title' => 'Sponsored' ] );
		\Newspack_Sponsors\Sponsors_Stub::$sponsors_for_post_calls = 0;

		$output = do_blocks( self::loop( self::ITEM_WITH_SPONSOR_BYLINE ) );

		$this->assertStringContainsString( 'Sponsored by', $output );
		$this->assertSame( 1, \Newspack_Sponsors\Sponsors_Stub::$sponsors_for_post_calls );
	}

	/**
	 * When the sponsor shows authors too, both bylines stay, as in v1.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_item_keeps_author_when_sponsor_shows_authors() {
		self::enable_v2();
		self::register_people_blocks();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor( [ 'sponsor_byline_display' => 'author' ] ) ];
		self::factory()->post->create( [ 'post_title' => 'Sponsored' ] );

		$output = do_blocks( self::loop( self::ITEM_WITH_SPONSOR_BYLINE ) );

		$this->assertStringContainsString( 'Sponsored by', $output );
		$this->assertStringContainsString( 'By Sponsored', $output );
		$this->assertStringContainsString( 'test-author-avatar', $output );
	}

	/**
	 * An item without a Sponsor Byline keeps showing the author.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_item_without_sponsor_byline_keeps_author() {
		self::enable_v2();
		self::register_people_blocks();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		self::factory()->post->create( [ 'post_title' => 'Sponsored' ] );

		$output = do_blocks( self::loop( '<!-- wp:post-title /--><!-- wp:newspack/avatar /--><!-- wp:newspack/byline /-->' ) );

		$this->assertStringContainsString( 'By Sponsored', $output );
		$this->assertStringContainsString( 'test-author-avatar', $output );
	}

	/**
	 * The hiding ends with the item: a Byline after the loop still renders.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_hiding_ends_with_the_item() {
		self::enable_v2();
		self::register_people_blocks();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		$post_id = self::factory()->post->create( [ 'post_title' => 'Sponsored' ] );

		do_blocks( self::loop( self::ITEM_WITH_SPONSOR_BYLINE ) );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );

		$this->assertStringContainsString( 'By Sponsored', do_blocks( '<!-- wp:newspack/byline /-->' ) );
	}

	/**
	 * An item whose render throws leaves no filter of its own behind.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_item_render_that_throws_removes_its_filters() {
		self::enable_v2();
		self::register_people_blocks();
		register_block_type(
			'newspack-test/throws',
			[
				'render_callback' => function () {
					throw new RuntimeException( 'Render failed.' );
				},
			]
		);
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		self::factory()->post->create( [ 'post_title' => 'Sponsored' ] );
		$callback_count = function ( $hook ) {
			return isset( $GLOBALS['wp_filter'][ $hook ] ) ? array_sum( array_map( 'count', $GLOBALS['wp_filter'][ $hook ]->callbacks ) ) : 0;
		};
		$pre_render_before = $callback_count( 'pre_render_block' );
		$context_before    = $callback_count( 'render_block_context' );

		try {
			do_blocks( self::loop( self::ITEM_WITH_SPONSOR_BYLINE . '<!-- wp:newspack-test/throws /-->' ) );
			$this->fail( 'The item render throws.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Render failed.', $e->getMessage() );
		} finally {
			unregister_block_type( 'newspack-test/throws' );
		}

		$this->assertSame( $pre_render_before, $callback_count( 'pre_render_block' ) );
		$this->assertSame( $context_before, $callback_count( 'render_block_context' ) );
	}

	/**
	 * The editor gets the same sponsor byline, as data.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_editor_data() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor(), self::sponsor( [ 'sponsor_name' => 'No Logo', 'sponsor_logo' => [] ] ) ];
		$post_id = self::factory()->post->create();

		$this->assertSame(
			[
				'show_authors' => false,
				'sponsors'     => [
					[
						'name'   => 'Riverbend Bank',
						'url'    => 'https://example.test/riverbend',
						'byline' => 'Sponsored by',
						'logo'   => [
							'src'    => 'https://example.test/logo.png',
							'width'  => 80,
							'height' => 20,
						],
					],
					[
						'name'   => 'No Logo',
						'url'    => 'https://example.test/riverbend',
						'byline' => 'Sponsored by',
						'logo'   => null,
					],
				],
			],
			Content_Loop_Sponsor_Byline::get_editor_data( $post_id )
		);

		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [];
		$this->assertNull( Content_Loop_Sponsor_Byline::get_editor_data( self::factory()->post->create() ) );
	}

	/**
	 * The editor's sponsor URL never carries an unsafe scheme: the preview
	 * renders it as an href, so it arrives empty instead.
	 */
	public function test_editor_data_strips_unsafe_sponsor_url() {
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor( [ 'sponsor_url' => 'javascript:alert(1)' ] ) ];
		$post_id = self::factory()->post->create();

		$this->assertSame( '', Content_Loop_Sponsor_Byline::get_editor_data( $post_id )['sponsors'][0]['url'] );
	}

	/**
	 * The editor posts endpoint's entry for a sponsored post.
	 *
	 * @return array
	 */
	private static function editor_posts_entry() {
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [ self::sponsor() ];
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request = new WP_REST_Request( 'GET', '/newspack-blocks/v1/newspack-blocks-posts' );
		$request->set_param( 'postsToShow', 10 );
		$posts_by_id = array_column( rest_do_request( $request )->get_data(), null, 'id' );
		return $posts_by_id[ $post_id ];
	}

	/**
	 * With the flag off, the v1 editor's posts skip the sponsor byline lookup.
	 */
	public function test_editor_posts_endpoint_omits_sponsor_byline_when_flag_off() {
		$this->assertArrayNotHasKey( 'newspack_sponsor_byline', self::editor_posts_entry() );
	}

	/**
	 * With the flag on, the editor's posts carry the sponsor byline.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_editor_posts_endpoint_carries_sponsor_byline_when_flag_on() {
		self::enable_v2();

		$sponsor_byline = self::editor_posts_entry()['newspack_sponsor_byline'];

		$this->assertSame( 'Riverbend Bank', $sponsor_byline['sponsors'][0]['name'] );
	}

	/**
	 * The block is offered in items when newspack-sponsors is active.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_allowed_in_items() {
		self::enable_v2();

		$this->assertContains( Content_Loop_Labels::SPONSOR_BYLINE_BLOCK, Content_Loop_Labels::get_available_blocks(), 'The sponsors stub stands in for newspack-sponsors.' );
		$this->assertContains( Content_Loop_Labels::SPONSOR_BYLINE_BLOCK, Content_Loop::get_allowed_child_blocks() );
	}

	/**
	 * Without newspack-sponsors, patterns lose the block and keep the rest.
	 */
	public function test_stripped_from_patterns_when_unavailable() {
		$content = '<!-- wp:group --><div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor-byline /-->'
			. "\n\n" . '<!-- wp:newspack/byline /--></div><!-- /wp:group -->';

		$stripped = Content_Loop_Labels::strip_blocks( $content, [ Content_Loop_Labels::SPONSOR_BYLINE_BLOCK ] );

		$this->assertStringNotContainsString( 'sponsor-byline', $stripped );
		$this->assertStringContainsString( '<!-- wp:newspack/byline /-->', $stripped );
	}

	/**
	 * Every Byline in a pattern has a Sponsor Byline right before it, and no
	 * Byline or Avatar carries a sponsor setting of its own. The list in the
	 * lead story with list shows sponsors without a Byline, as v1 does.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_patterns_carry_the_block() {
		self::enable_v2();
		self::register_people_blocks();
		Content_Loop::register_patterns();

		$bylines  = 0;
		$patterns = array_filter(
			WP_Block_Patterns_Registry::get_instance()->get_all_registered(),
			fn( $pattern ) => 0 === strpos( $pattern['name'], 'newspack/content-loop-v2-' )
		);
		$this->assertNotEmpty( $patterns );
		foreach ( $patterns as $pattern ) {
			$stack = parse_blocks( $pattern['content'] );
			while ( $stack ) {
				$block    = array_shift( $stack );
				$children = array_values( array_filter( $block['innerBlocks'], fn( $child ) => null !== $child['blockName'] ) );
				foreach ( $children as $index => $child ) {
					if ( in_array( $child['blockName'], [ 'newspack/byline', 'newspack/avatar' ], true ) ) {
						$this->assertArrayNotHasKey( 'showSponsors', $child['attrs'], $pattern['name'] );
						$this->assertArrayNotHasKey( 'hideOnSponsoredPosts', $child['attrs'], $pattern['name'] );
					}
					if ( 'newspack/byline' === $child['blockName'] ) {
						++$bylines;
						$this->assertSame( Content_Loop_Labels::SPONSOR_BYLINE_BLOCK, $children[ $index - 1 ]['blockName'] ?? null, $pattern['name'] );
					}
				}
				$stack = array_merge( $stack, $block['innerBlocks'] );
			}
		}
		$this->assertGreaterThan( 0, $bylines );

		$list_pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/content-loop-v2-lead-story-with-list' );
		$loops        = [];
		$stack        = parse_blocks( $list_pattern['content'] );
		while ( $stack ) {
			$block = array_shift( $stack );
			if ( Content_Loop::PARENT_BLOCK === $block['blockName'] ) {
				$loops[] = serialize_block( $block );
			}
			$stack = array_merge( $stack, $block['innerBlocks'] );
		}
		$this->assertCount( 2, $loops );
		$this->assertStringNotContainsString( 'wp:newspack/byline', $loops[1] );
		$this->assertStringContainsString( 'wp:' . Content_Loop_Labels::SPONSOR_BYLINE_BLOCK, $loops[1] );
	}
}
