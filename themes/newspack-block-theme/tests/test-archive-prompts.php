<?php
/**
 * Archive prompts tests.
 *
 * @package Newspack_Block_Theme
 */

use Newspack_Block_Theme\Archive_Loop;
use Newspack_Block_Theme\Block_Fallbacks;

/**
 * Tests where Newspack Campaigns' prompts go in the contextual loops of an archive template.
 */
class Test_Archive_Prompts extends WP_UnitTestCase {
	const POSTS = 9;

	/**
	 * Category of the archive under test.
	 *
	 * @var int
	 */
	private $category_id;

	/**
	 * Posts shown so far by the contextual loops.
	 *
	 * @var int
	 */
	private $shown = 0;

	/**
	 * Create the archive, and register a loop that lists numbers, a contextual one going on
	 * from the one before.
	 */
	public function set_up() {
		parent::set_up();
		update_option( 'posts_per_page', 3 );
		$this->category_id = self::factory()->category->create();
		self::factory()->post->create_many( self::POSTS, [ 'post_category' => [ $this->category_id ] ] );
		require_once __DIR__ . '/mocks/class-contextual-query.php';
		require_once __DIR__ . '/mocks/class-content-loop.php';

		unregister_block_type( Archive_Loop::BLOCK );
		register_block_type(
			Archive_Loop::BLOCK,
			[
				'render_callback' => function ( $attributes ) {
					$goes_on = ! empty( $attributes['contextualMode'] ) && ! isset( $attributes['deduplicate'] );
					$start   = $goes_on ? $this->shown : 0;
					$numbers = array_slice( range( 1, self::POSTS ), $start, $attributes['postsToShow'] );
					if ( $goes_on ) {
						$this->shown += $attributes['postsToShow'];
					}
					$items = array_map( fn( $number ) => "<article data-post-id=\"$number\">$number</article>", $numbers );
					return $items ? '<div>' . implode( '', $items ) . '</div>' : '';
				},
			]
		);
	}

	/**
	 * Restore the stand-in and the mocks for the other tests.
	 */
	public function tear_down() {
		unregister_block_type( Archive_Loop::BLOCK );
		Block_Fallbacks::register_blocks();
		\Newspack_Content_Blocks\Contextual_Query::$blocks = [];
		\Newspack_Content_Blocks\Content_Loop::$source     = 'template';
		if ( class_exists( 'Newspack_Popups_Model' ) ) {
			Newspack_Popups_Inserter::$prompts     = [];
			Newspack_Popups_Inserter::$knows_total = true;
			Newspack_Popups_Model::$current_popup  = null;
		}
		parent::tear_down();
	}

	/**
	 * Markup of a contextual loop, without the theme's class.
	 *
	 * @param int   $posts      Number of posts to show.
	 * @param array $item       Attributes of the item.
	 * @param array $attributes More attributes of the loop.
	 * @return string
	 */
	private static function loop( $posts, $item = [], $attributes = [] ) {
		$attributes += [
			'postsToShow'    => $posts,
			'contextualMode' => true,
		];
		return '<!-- wp:newspack-blocks/content-loop ' . wp_json_encode( $attributes ) . ' --><!-- wp:newspack-blocks/content-loop-item ' . wp_json_encode( (object) $item ) . ' /--><!-- /wp:newspack-blocks/content-loop -->';
	}

	/**
	 * Attributes of an item that lays its posts out in a grid.
	 *
	 * @param int      $columns Number of columns.
	 * @param int|null $tablet  Number of columns on tablets.
	 * @param array    $layout  More of the layout.
	 * @return array
	 */
	private static function grid( $columns, $tablet = null, $layout = [] ) {
		return [
			'layout' => $layout + [
				'type'        => 'grid',
				'columnCount' => $columns,
			],
			'style'  => $tablet ? [ '@tablet' => [ 'layout' => [ 'columnCount' => $tablet ] ] ] : [],
		];
	}

	/**
	 * Markup of a Columns block.
	 *
	 * @param array ...$columns Each with a width and content.
	 * @return string
	 */
	private static function columns( ...$columns ) {
		$markup = '';
		foreach ( $columns as [ $width, $content ] ) {
			$markup .= '<!-- wp:column ' . wp_json_encode( (object) array_filter( [ 'width' => $width ] ) ) . ' --><div class="wp-block-column">' . $content . '</div><!-- /wp:column -->';
		}
		return '<!-- wp:columns --><div class="wp-block-columns">' . $markup . '</div><!-- /wp:columns -->';
	}

	/**
	 * A prompt for archives.
	 *
	 * @param int    $after   Its position.
	 * @param bool   $repeats Whether it repeats.
	 * @param string $title   Title.
	 * @param string $content Block markup.
	 * @return array
	 */
	private static function prompt( $after, $repeats = false, $title = 'P', $content = '' ) {
		return [
			'placement' => 'archives',
			'after'     => $after,
			'title'     => $title,
			'content'   => $content,
			'options'   => [ 'archive_insertion_is_repeating' => $repeats ],
		];
	}

	/**
	 * Turn Newspack Campaigns on.
	 *
	 * @param array ...$prompts Prompts.
	 */
	private function set_prompts( ...$prompts ) {
		require_once __DIR__ . '/mocks/class-newspack-popups-inserter.php';
		require_once __DIR__ . '/mocks/class-newspack-popups-model.php';
		Newspack_Popups_Inserter::$prompts = $prompts;
		Newspack_Popups_Inserter::$lookups = 0;
	}

	/**
	 * Visit a page.
	 *
	 * @param string $template Block markup.
	 * @param string $url      URL; the category archive by default.
	 * @return string What shows, in order: the number of each post and the titles of the prompts.
	 */
	private function visit( $template, $url = '' ) {
		$this->shown = 0;
		$this->go_to( $url ? $url : home_url( '/?cat=' . $this->category_id ) );
		\Newspack_Content_Blocks\Contextual_Query::$blocks = array_fill( 0, substr_count( $template, '"contextualMode":true' ), [] );
		return preg_replace( '/\s+/', '', wp_strip_all_tags( do_blocks( $template ) ) );
	}

	/**
	 * Templates, and where prompts go in them.
	 *
	 * @return array[] Prompts, template and what shows.
	 */
	public function data_templates() {
		$fits_columns = self::grid( 2, null, [ 'minimumColumnWidth' => '12rem' ] );

		return [
			'the count goes on from loop to loop'          => [ [ self::prompt( 3 ) ], self::loop( 1 ) . '|' . self::loop( 1 ) . '|' . self::loop( 3 ), '1|2|3P45' ],
			'a prompt due in the first loop shows once'    => [ [ self::prompt( 1 ) ], self::loop( 1 ) . '|' . self::loop( 2 ), '1P|23' ],
			'a repeating prompt goes on from loop to loop' => [ [ self::prompt( 2, true ) ], self::loop( 1 ) . '|' . self::loop( 4 ), '1|2P34P5' ],
			'two prompts'                                  => [ [ self::prompt( 2 ), self::prompt( 4, false, 'Q' ) ], self::loop( 1 ) . '|' . self::loop( 4 ), '1|2P34Q5' ],
			'a short page shows it at its end'             => [ [ self::prompt( 20 ) ], self::loop( 1 ) . '|' . self::loop( 2 ) . '|' . self::loop( 2 ), '1|23|45P' ],
			'a last loop without posts'                    => [ [ self::prompt( 20 ) ], self::loop( 9 ) . '|' . self::loop( 2 ), '123456789|P' ],
			'a prompt due as the posts run out shows once' => [ [ self::prompt( 9, true ) ], self::loop( 9 ) . '|' . self::loop( 2 ), '123456789P|' ],
			'a loop that is not contextual'                => [
				[ self::prompt( 3 ) ],
				self::loop( 3, [], [ 'contextualMode' => false ] ) . '|' . self::loop( 4 ),
				'123|123P4',
			],
			'a grid shows it after the row'                => [ [ self::prompt( 2, true ) ], self::loop( 1 ) . '|' . self::loop( 4, self::grid( 3 ) ), '1|234P5' ],
			'a grid with other columns on tablets'         => [ [ self::prompt( 1 ) ], self::loop( 7, self::grid( 3, 2 ) ), '123456P7' ],
			'a grid that fits its columns'                 => [ [ self::prompt( 1 ) ], self::loop( 4, $fits_columns ), '1234P' ],
			'a grid with a larger lead'                    => [ [ self::prompt( 1 ) ], self::loop( 4, self::grid( 2 ), [ 'className' => 'is-style-featured' ] ), '1234P' ],
			'a rail leaves it to the next loop'            => [
				[ self::prompt( 1 ) ],
				self::columns( [ '33.33%', self::loop( 2 ) ], [ '66.66%', self::loop( 2 ) ] ),
				'123P4',
			],
			'a rail before a loop below it'                => [
				[ self::prompt( 3 ) ],
				self::columns( [ '66.66%', self::loop( 2 ) ], [ '', self::loop( 2 ) ] ) . '|' . self::loop( 2 ),
				'1234P|56',
			],
			'a rail as the last loop'                      => [
				[ self::prompt( 4 ) ],
				self::columns( [ '66.66%', self::loop( 2 ) ], [ '33.33%', self::loop( 3 ) ] ) . '|',
				'12345P|',
			],
			'the end of a page whose last loop is a rail'  => [
				[ self::prompt( 20 ) ],
				self::columns( [ '', self::loop( 2 ) ], [ '30%', self::columns( [ '', self::loop( 2 ) ] ) . '|' ] ) . '|',
				'1234|P|',
			],
			'fixed widths'                                 => [ [ self::prompt( 1 ) ], self::columns( [ '720px', self::loop( 2 ) ], [ '300px', self::loop( 2 ) ] ), '1P234' ],
			'a fixed width beside the rest of the row'     => [ [ self::prompt( 3 ) ], self::columns( [ '900px', self::loop( 2 ) ], [ '', self::loop( 2 ) ] ) . '|', '1234P|' ],
			'a rail in another unit'                       => [ [ self::prompt( 1 ) ], self::columns( [ '20rem', self::loop( 2 ) ], [ '70%', self::loop( 2 ) ] ), '123P4' ],
			'three equal columns'                          => [ [ self::prompt( 1 ) ], self::columns( [ '', self::loop( 2 ) ], [ '', self::loop( 2 ) ], [ '', self::loop( 2 ) ] ), '1P23456' ],
		];
	}

	/**
	 * A prompt's position counts the page's stories, and the prompt gets a full row outside rails.
	 *
	 * @dataProvider data_templates
	 *
	 * @param array[] $prompts  Prompts.
	 * @param string  $template Block markup.
	 * @param string  $expected What shows.
	 */
	public function test_prompts_follow_the_stories_of_the_page( $prompts, $template, $expected ) {
		$this->set_prompts( ...$prompts );
		$this->assertSame( $expected, $this->visit( $template ) );
	}

	/**
	 * Search results, and a loop in the content of a post an archive lists, show no prompts.
	 */
	public function test_no_prompts_in_search_or_post_content() {
		$this->set_prompts( self::prompt( 1 ) );
		$this->assertSame( '12', $this->visit( self::loop( 2 ), home_url( '/?s=Harbor' ) ) );

		\Newspack_Content_Blocks\Content_Loop::$source = 'post';
		$this->assertSame( '12', $this->visit( self::loop( 2 ) ) );
	}

	/**
	 * A contextual loop in a prompt gets no prompts and doesn't count, whether the theme or
	 * Campaigns adds the prompt.
	 */
	public function test_loops_in_a_prompt_do_not_count() {
		$inner = self::columns( [ '20%', self::loop( 2, [], [ 'deduplicate' => false ] ) ], [ '', '' ] );
		$this->set_prompts( self::prompt( 2, true, 'P', $inner ) );
		$this->assertSame( '1|2P1234P125', $this->visit( self::loop( 1 ) . '|' . self::loop( 4 ) ) );

		$add_above = function ( $content ) use ( $inner ) {
			Newspack_Popups_Model::$current_popup = [ 'placement' => 'above_header' ];
			$prompt                               = do_blocks( $inner );
			Newspack_Popups_Model::$current_popup = null;
			return $prompt . $content;
		};
		$this->set_prompts( self::prompt( 2 ) );
		add_filter( 'render_block_core/separator', $add_above );
		$output = $this->visit( '<!-- wp:separator --><hr class="wp-block-separator"/><!-- /wp:separator -->|' . self::loop( 3 ) );
		remove_filter( 'render_block_core/separator', $add_above );
		$this->assertSame( '12|12P3', $output );
	}

	/**
	 * Stacked loops look the prompts up once, even when there are none.
	 */
	public function test_stacked_loops_look_prompts_up_once() {
		$this->set_prompts();
		$this->assertSame( '1|23|4', $this->visit( self::loop( 1 ) . '|' . self::loop( 2 ) . '|' . self::loop( 1 ) ) );
		$this->assertSame( 1, Newspack_Popups_Inserter::$lookups );
	}

	/**
	 * A Campaigns that only knows the main query's number of posts, 3 here, still shows a
	 * prompt once.
	 */
	public function test_prompt_shows_once_with_an_older_campaigns() {
		$this->set_prompts( self::prompt( 4 ) );
		Newspack_Popups_Inserter::$knows_total = false;
		$this->assertSame( '1|23P45', $this->visit( self::loop( 1 ) . '|' . self::loop( 4 ) ) );
	}

	/**
	 * Stacked loops only list their posts when Newspack Campaigns is off. In a process of its
	 * own, without the mocks other tests load.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stacked_loops_without_campaigns() {
		$this->assertFalse( class_exists( 'Newspack_Popups_Inserter' ) );
		$this->assertSame( '1|2345|', $this->visit( self::loop( 1 ) . '|' . self::columns( [ '20%', self::loop( 4 ) ], [ '', '' ] ) . '|' ) );
	}
}
