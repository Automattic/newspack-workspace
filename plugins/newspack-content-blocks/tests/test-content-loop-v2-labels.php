<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2LabelsTest
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Content_Loop;
use Newspack_Content_Blocks\Content_Loop_Labels;

/**
 * Sponsor, category and tag label blocks inside Content Loop v2 items.
 */
class ContentLoopV2LabelsTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		\Newspack_Content_Blocks\Blocks::reset_deduplication();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors   = null;
		\Newspack_Sponsors\Sponsors_Stub::$show_categories = false;
		\Newspack\Tag_Labels::$stub_labels                 = null;
		WPSEO_Primary_Term::$stub_term_id                  = false;
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors   = null;
		\Newspack_Sponsors\Sponsors_Stub::$show_categories = false;
		\Newspack\Tag_Labels::$stub_labels                 = null;
		WPSEO_Primary_Term::$stub_term_id                  = false;
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		wp_reset_postdata();
		parent::tear_down();
	}

	/**
	 * Make v2 available, as Newspack Block Theme does.
	 */
	private static function enable_v2() {
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
	}

	/**
	 * Render one label block with a post as its context.
	 *
	 * @param string $block_name Block name.
	 * @param int    $post_id    Post ID.
	 * @return string
	 */
	private static function render_label( $block_name, $post_id ) {
		$parsed = [
			'blockName'    => $block_name,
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
	 * @return array
	 */
	private static function sponsor() {
		return [
			[
				'sponsor_flag'   => 'Paid Content',
				'sponsor_name'   => 'Example Sponsor',
				'sponsor_url'    => 'https://example.test/sponsor',
				'sponsor_byline' => 'Sponsored by',
				'sponsor_id'     => 1001,
				'sponsor_scope'  => 'native',
				'sponsor_logo'   => [],
			],
		];
	}

	/**
	 * The label blocks are registered whether or not v2 is available.
	 */
	public function test_label_blocks_registered() {
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( Content_Loop_Labels::BLOCKS as $name ) {
			$this->assertTrue( $registry->is_registered( $name ), $name );
			$this->assertContains( 'postId', $registry->get_registered( $name )->uses_context, $name );
		}
	}

	/**
	 * Where v2 is not available, the blocks still render.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_labels_render_when_not_available() {
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = self::sponsor();
		$post_id = self::factory()->post->create();
		$this->assertStringContainsString( '<span class="flag">Paid Content</span>', self::render_label( Content_Loop_Labels::SPONSOR_BLOCK, $post_id ) );
	}

	/**
	 * The sponsor label prints the first sponsor's flag, with v1's classes.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sponsor_label_renders_flag() {
		self::enable_v2();
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = self::sponsor();
		$post_id = self::factory()->post->create();

		$output = self::render_label( Content_Loop_Labels::SPONSOR_BLOCK, $post_id );

		$this->assertStringContainsString( '<span class="flag">Paid Content</span>', $output );
		$this->assertMatchesRegularExpression( '/class="[^"]*\bcat-links\b[^"]*\bsponsor-label\b/', $output );
		$this->assertStringContainsString( 'wp-block-newspack-blocks-content-loop-sponsor', $output );
	}

	/**
	 * No sponsor, or no newspack-sponsors: nothing at all, not an empty wrapper.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sponsor_label_empty_without_sponsor() {
		self::enable_v2();
		$post_id = self::factory()->post->create();

		$this->assertSame( '', self::render_label( Content_Loop_Labels::SPONSOR_BLOCK, $post_id ) );

		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = [];
		$this->assertSame( '', self::render_label( Content_Loop_Labels::SPONSOR_BLOCK, $post_id ) );
	}

	/**
	 * The category label prints the post's first category, linked.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_category_label_renders_first_category() {
		self::enable_v2();
		$first   = self::factory()->category->create( [ 'name' => 'Alpha' ] );
		$second  = self::factory()->category->create( [ 'name' => 'Zulu' ] );
		$post_id = self::factory()->post->create( [ 'post_category' => [ $first, $second ] ] );

		$output = self::render_label( Content_Loop_Labels::CATEGORY_BLOCK, $post_id );

		$this->assertStringContainsString( '>Alpha</a>', $output );
		$this->assertStringNotContainsString( 'Zulu', $output );
		$this->assertStringContainsString( 'href="' . esc_url( get_category_link( $first ) ) . '"', $output );
		$this->assertMatchesRegularExpression( '/class="[^"]*\bcat-links\b/', $output );
	}

	/**
	 * The Yoast primary category wins over the first category, as in v1.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_category_label_prefers_primary_category() {
		self::enable_v2();
		$first   = self::factory()->category->create( [ 'name' => 'Alpha' ] );
		$primary = self::factory()->category->create( [ 'name' => 'Zulu' ] );
		$post_id = self::factory()->post->create( [ 'post_category' => [ $first, $primary ] ] );
		WPSEO_Primary_Term::$stub_term_id = $primary;

		$output = self::render_label( Content_Loop_Labels::CATEGORY_BLOCK, $post_id );

		$this->assertStringContainsString( '>Zulu</a>', $output );
		$this->assertStringNotContainsString( 'Alpha', $output );
	}

	/**
	 * A sponsored post hides its category unless its sponsor shows categories, as in v1.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_category_label_hidden_on_sponsored_post() {
		self::enable_v2();
		$category = self::factory()->category->create( [ 'name' => 'Alpha' ] );
		$post_id  = self::factory()->post->create( [ 'post_category' => [ $category ] ] );
		\Newspack_Sponsors\Sponsors_Stub::$stub_sponsors = self::sponsor();

		$this->assertSame( '', self::render_label( Content_Loop_Labels::CATEGORY_BLOCK, $post_id ) );

		\Newspack_Sponsors\Sponsors_Stub::$show_categories = true;
		$this->assertStringContainsString( '>Alpha</a>', self::render_label( Content_Loop_Labels::CATEGORY_BLOCK, $post_id ) );
	}

	/**
	 * A post with no category prints nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_category_label_empty_without_category() {
		self::enable_v2();
		$post_id = self::factory()->post->create();
		wp_set_post_categories( $post_id, [] );
		wp_delete_term( (int) get_option( 'default_category' ), 'category' );
		wp_set_object_terms( $post_id, [], 'category' );

		$this->assertSame( '', self::render_label( Content_Loop_Labels::CATEGORY_BLOCK, $post_id ) );
	}

	/**
	 * Tag labels print each label, linked, with v1's classes.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tag_labels_render() {
		self::enable_v2();
		\Newspack\Tag_Labels::$stub_labels = [
			[
				'flag' => 'Opinion',
				'link' => 'https://example.test/tag/opinion/',
			],
			[ 'flag' => 'Exclusive' ],
		];
		$post_id = self::factory()->post->create();

		$output = self::render_label( Content_Loop_Labels::TAG_LABELS_BLOCK, $post_id );

		$this->assertStringContainsString( '<a class="newspack-tag-label tag-label flag" href="https://example.test/tag/opinion/" rel="tag">Opinion</a>', $output );
		$this->assertStringContainsString( '<span class="newspack-tag-label tag-label flag">Exclusive</span>', $output );
		$this->assertMatchesRegularExpression( '/class="[^"]*\bnewspack-tag-labels\b[^"]*\btag-labels\b/', $output );
		$this->assertStringNotContainsString( 'cat-links', $output );
	}

	/**
	 * A post without tag labels prints nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tag_labels_empty_without_labels() {
		self::enable_v2();
		$post_id = self::factory()->post->create();

		$this->assertSame( '', self::render_label( Content_Loop_Labels::TAG_LABELS_BLOCK, $post_id ) );
	}

	/**
	 * Inside a loop, each item shows its own post's labels.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_labels_follow_each_loop_post() {
		self::enable_v2();
		$alpha = self::factory()->category->create( [ 'name' => 'Alpha' ] );
		$zulu  = self::factory()->category->create( [ 'name' => 'Zulu' ] );
		self::factory()->post->create(
			[
				'post_title'    => 'Older',
				'post_category' => [ $alpha ],
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			]
		);
		self::factory()->post->create(
			[
				'post_title'    => 'Newer',
				'post_category' => [ $zulu ],
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			]
		);
		$markup = '<!-- wp:newspack-blocks/content-loop {"postsToShow":2} --><!-- wp:newspack-blocks/content-loop-item -->'
			. '<!-- wp:newspack-blocks/content-loop-category /--><!-- wp:post-title /-->'
			. '<!-- /wp:newspack-blocks/content-loop-item --><!-- /wp:newspack-blocks/content-loop -->';

		$output = do_blocks( $markup );

		$this->assertMatchesRegularExpression( '/>Zulu<\/a>.*Newer.*>Alpha<\/a>.*Older/s', $output );
	}

	/**
	 * The label blocks are offered in items when what they show can exist.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_label_blocks_allowed_in_items() {
		self::enable_v2();
		$allowed = Content_Loop::get_allowed_child_blocks();

		$this->assertContains( Content_Loop_Labels::CATEGORY_BLOCK, $allowed );
		$this->assertContains( Content_Loop_Labels::SPONSOR_BLOCK, $allowed, 'The sponsors stub stands in for newspack-sponsors.' );
		$this->assertContains( Content_Loop_Labels::TAG_LABELS_BLOCK, $allowed, 'The tag labels stub stands in for newspack-plugin.' );
	}

	/**
	 * Patterns keep their labels when the labels are available.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_patterns_show_sponsor_and_category_labels() {
		self::enable_v2();
		Content_Loop::register_patterns();
		$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( 'newspack/content-loop-v2-ruled-columns' );

		$this->assertNotNull( $pattern );
		$this->assertStringContainsString( '<!-- wp:' . Content_Loop_Labels::SPONSOR_BLOCK, $pattern['content'] );
		$this->assertStringContainsString( '<!-- wp:' . Content_Loop_Labels::CATEGORY_BLOCK, $pattern['content'] );
	}

	/**
	 * A label whose source is missing is taken out of a pattern, and the rest kept.
	 */
	public function test_unavailable_labels_are_stripped_from_pattern_content() {
		$content = '<!-- wp:group --><div class="wp-block-group"><!-- wp:newspack-blocks/content-loop-sponsor /-->'
			. "\n\n" . '<!-- wp:post-title /--></div><!-- /wp:group -->';

		$stripped = Content_Loop_Labels::strip_blocks( $content, [ Content_Loop_Labels::SPONSOR_BLOCK ] );

		$this->assertStringNotContainsString( 'content-loop-sponsor', $stripped );
		$this->assertStringContainsString( '<!-- wp:post-title /-->', $stripped );
		$this->assertStringContainsString( '<div class="wp-block-group">', $stripped );
		$this->assertCount( 1, parse_blocks( $stripped )[0]['innerBlocks'] );
	}
}
