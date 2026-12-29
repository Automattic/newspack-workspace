<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ContentLoopV2CacheInvalidationTest
 *
 * @package Newspack_Content_Blocks
 */

use Newspack_Content_Blocks\Blocks;
use Newspack_Content_Blocks\Cache_Generation;
use Newspack_Content_Blocks\Caching;
use Newspack_Content_Blocks\Contextual_Query;
use Newspack_Content_Blocks\REST\Content_Loop_Controller;

/**
 * Where Content Loop v2 is available, cached loops and Load more responses
 * follow content changes at once, and keep deduplicating.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ContentLoopV2CacheInvalidationTest extends WP_UnitTestCase_Blocks { // phpcs:ignore

	const ROUTE = '/newspack-content-blocks/v1/content-loop';

	/**
	 * Set up: v2 available, caching as for a signed-out visitor.
	 */
	public function set_up() {
		parent::set_up();
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_true' );
		wp_using_ext_object_cache( true );
		Cache_Generation::register_hooks();
		Caching::setup_block_caching();
		self::start_request();
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		self::start_request();
		wp_using_ext_object_cache( false );
		wp_reset_postdata();
		parent::tear_down();
	}

	/**
	 * Forget what this request rendered, as a new page load would, keeping the cache.
	 */
	private static function start_request() {
		unset( $GLOBALS['newspack_blocks_post_id'], $GLOBALS['newspack_blocks_all_specific_posts_ids'] );
		Blocks::reset_deduplication();
		Contextual_Query::reset();
		$state = [
			'occurrences' => [],
			'pending'     => [],
			'missed'      => null,
		];
		foreach ( $state as $name => $value ) {
			$property = new ReflectionProperty( Caching::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
		$locations = new ReflectionProperty( Content_Loop_Controller::class, 'locations' );
		$locations->setAccessible( true );
		$locations->setValue( null, [] );
		Cache_Generation::save();
		foreach ( [ 'generation', 'stored' ] as $name ) {
			$property = new ReflectionProperty( Cache_Generation::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, [] );
		}
	}

	/**
	 * Publish posts, newest first.
	 *
	 * @param int   $count How many.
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
						'post_title'  => "Cached post $i",
						'post_date'   => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - $i * HOUR_IN_SECONDS ),
					],
					$args
				)
			);
		}
		return $ids;
	}

	/**
	 * Publish a post newer than every other.
	 *
	 * @param array $args Extra post arguments.
	 * @return int
	 */
	private static function publish_newest_post( $args = [] ) {
		return self::factory()->post->create(
			array_merge(
				[
					'post_status' => 'publish',
					'post_title'  => 'Newest post',
					'post_date'   => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
				],
				$args
			)
		);
	}

	/**
	 * Saved markup of a v2 block.
	 *
	 * @param array  $attrs      Attributes.
	 * @param string $item_inner Item template content.
	 * @return string
	 */
	private static function v2_block( $attrs = [], $item_inner = '<!-- wp:post-title /-->' ) {
		return '<!-- wp:newspack-blocks/content-loop ' . wp_json_encode( array_merge( [ 'postsToShow' => 2 ], $attrs ) ) . ' -->'
			. '<!-- wp:newspack-blocks/content-loop-item -->' . $item_inner . '<!-- /wp:newspack-blocks/content-loop-item -->'
			. '<!-- /wp:newspack-blocks/content-loop -->';
	}

	/**
	 * Saved markup of a v1 block.
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	private static function v1_block( $attrs = [] ) {
		return '<!-- wp:newspack-blocks/homepage-articles ' . wp_json_encode( array_merge( [ 'postsToShow' => 2 ], $attrs ) ) . ' /-->';
	}

	/**
	 * Visit a new page holding the content and render it.
	 *
	 * @param string $content Page content.
	 * @return int Page ID.
	 */
	private function visit_page( $content ) {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $content,
			]
		);
		$this->go_to( get_permalink( $page_id ) );
		$GLOBALS['post'] = get_post( $page_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $GLOBALS['post'] );
		return $page_id;
	}

	/**
	 * Render content as a new request would.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	private static function render( $content ) {
		self::start_request();
		return do_blocks( $content );
	}

	/**
	 * Post IDs each top-level Content Loop shows, in order.
	 *
	 * @param string $html Rendered markup.
	 * @return int[][]
	 */
	private static function post_ids_per_block( $html ) {
		preg_match_all( '/<div[^>]*class="[^"]*wp-block-newspack-blocks-(?:homepage-articles|content-loop)[ "].*?(?=<div[^>]*class="[^"]*wp-block-newspack-blocks-(?:homepage-articles|content-loop)[ "]|$)/s', $html, $blocks );
		return array_map(
			function ( $block ) {
				preg_match_all( '/<article[^>]*data-post-id="(\d+)"/', $block, $matches );
				return array_map( 'intval', $matches[1] );
			},
			$blocks[0]
		);
	}

	/**
	 * Render the content twice, so the second render is served from the cache,
	 * and check it was.
	 *
	 * @param string $content Content.
	 * @return string The cached render.
	 */
	private function render_cached( $content ) {
		$first  = self::render( $content );
		$filter = function () {
			$this->fail( 'The loop was rendered rather than served from the cache.' );
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );
		$second = self::render( $content );
		remove_filter( 'newspack_blocks_build_articles_query', $filter );
		$this->assertSame( $first, $second );
		return $second;
	}

	/**
	 * A post published after a loop was cached shows on the next view.
	 */
	public function test_new_post_shows_at_once() {
		self::create_posts( 3 );
		$this->visit_page( '' );
		$this->render_cached( self::v2_block() );

		$newest = self::publish_newest_post();

		$this->assertContains( $newest, self::post_ids_per_block( self::render( self::v2_block() ) )[0] );
	}

	/**
	 * An edit to a shown post shows on the next view.
	 */
	public function test_edited_post_shows_at_once() {
		$ids = self::create_posts( 2 );
		$this->visit_page( '' );
		$this->render_cached( self::v2_block() );

		wp_update_post(
			[
				'ID'         => $ids[0],
				'post_title' => 'Edited title',
			]
		);

		$this->assertStringContainsString( 'Edited title', self::render( self::v2_block() ) );
	}

	/**
	 * A trashed post leaves the loop on the next view.
	 */
	public function test_trashed_post_leaves_at_once() {
		$ids = self::create_posts( 3 );
		$this->visit_page( '' );
		$this->render_cached( self::v2_block() );

		wp_trash_post( $ids[0] );

		$this->assertNotContains( $ids[0], self::post_ids_per_block( self::render( self::v2_block() ) )[0] );
	}

	/**
	 * A published post deleted without the trash leaves the loop on the next view.
	 */
	public function test_deleted_post_leaves_at_once() {
		$ids = self::create_posts( 3 );
		$this->visit_page( '' );
		$this->render_cached( self::v2_block() );

		wp_delete_post( $ids[0], true );

		$this->assertNotContains( $ids[0], self::post_ids_per_block( self::render( self::v2_block() ) )[0] );
	}

	/**
	 * A post unpublished back to draft leaves the loop on the next view.
	 */
	public function test_unpublished_post_leaves_at_once() {
		$ids = self::create_posts( 3 );
		$this->visit_page( '' );
		$this->render_cached( self::v2_block() );

		wp_update_post(
			[
				'ID'          => $ids[0],
				'post_status' => 'draft',
			]
		);

		$this->assertNotContains( $ids[0], self::post_ids_per_block( self::render( self::v2_block() ) )[0] );
	}

	/**
	 * A category added to a shown post shows in its item on the next view.
	 */
	public function test_term_assignment_shows_at_once() {
		$ids      = self::create_posts( 2 );
		$category = self::factory()->category->create( [ 'name' => 'Breaking' ] );
		$content  = self::v2_block( [], '<!-- wp:post-title /--><!-- wp:post-terms {"term":"category"} /-->' );
		$this->visit_page( '' );
		$this->assertStringNotContainsString( 'Breaking', $this->render_cached( $content ) );

		wp_set_object_terms( $ids[0], [ $category ], 'category' );

		$this->assertStringContainsString( 'Breaking', self::render( $content ) );
	}

	/**
	 * A renamed category shows in the items that print it on the next view.
	 */
	public function test_renamed_term_shows_at_once() {
		$category = self::factory()->category->create( [ 'name' => 'Old name' ] );
		self::create_posts( 2, [ 'post_category' => [ $category ] ] );
		$content = self::v2_block( [], '<!-- wp:post-title /--><!-- wp:post-terms {"term":"category"} /-->' );
		$this->visit_page( '' );
		$this->assertStringContainsString( 'Old name', $this->render_cached( $content ) );

		wp_update_term( $category, 'category', [ 'name' => 'New name' ] );

		$this->assertStringContainsString( 'New name', self::render( $content ) );
	}

	/**
	 * Changes that can't show in a loop keep the cache: drafts, revisions,
	 * edit locks, other meta and readers' profiles.
	 */
	public function test_unrelated_changes_keep_the_generation() {
		$ids        = self::create_posts( 1 );
		$generation = Cache_Generation::get();
		$reader     = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$draft = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		wp_update_post(
			[
				'ID'         => $draft,
				'post_title' => 'Still a draft',
			]
		);
		update_post_meta( $ids[0], '_edit_lock', time() . ':1' );
		update_post_meta( $ids[0], 'some_counter', 5 );
		wp_update_user(
			[
				'ID'           => $reader,
				'display_name' => 'Reader',
			]
		);

		$this->assertSame( $generation, Cache_Generation::get() );
	}

	/**
	 * Data items show that can change apart from the post replace the
	 * generation: its featured image, its caption and subtitle, sponsors, tag
	 * labels, its author's name, its terms, whether it is sticky, and the
	 * templates, template parts and synced patterns that lay loops out.
	 */
	public function test_item_data_changes_replace_the_generation() {
		$author   = self::factory()->user->create( [ 'role' => 'author' ] );
		$ids      = self::create_posts( 1, [ 'post_author' => $author ] );
		$tag      = self::factory()->tag->create();
		$category = self::factory()->category->create();
		wp_set_object_terms( $ids[0], [ $category ], 'category', true );

		$changes = [
			'featured image' => function () use ( $ids ) {
				update_post_meta( $ids[0], '_thumbnail_id', self::factory()->attachment->create() );
			},
			'subtitle'       => function () use ( $ids ) {
				update_post_meta( $ids[0], 'newspack_post_subtitle', 'A subtitle' );
			},
			'tag label'      => function () use ( $tag ) {
				update_term_meta( $tag, '_np_label_enabled', 1 );
			},
			'author name'    => function () use ( $author ) {
				wp_update_user(
					[
						'ID'           => $author,
						'display_name' => 'Renamed author',
					]
				);
			},
			'caption'        => function () use ( $ids ) {
				update_post_meta( $ids[0], 'newspack_post_featured_image_caption_enabled', 1 );
			},
			'term removal'   => function () use ( $ids, $category ) {
				wp_remove_object_terms( $ids[0], [ $category ], 'category' );
			},
			'sticky'         => function () use ( $ids ) {
				stick_post( $ids[0] );
			},
			'unsticky'       => function () use ( $ids ) {
				unstick_post( $ids[0] );
			},
			'image deletion' => function () use ( $ids ) {
				wp_delete_attachment( (int) get_post_thumbnail_id( $ids[0] ), true );
			},
			'template'       => function () {
				self::factory()->post->create(
					[
						'post_type'   => 'wp_template',
						'post_status' => 'publish',
					]
				);
			},
			'template part'  => function () {
				self::factory()->post->create(
					[
						'post_type'   => 'wp_template_part',
						'post_status' => 'publish',
					]
				);
			},
			'synced pattern' => function () {
				self::factory()->post->create(
					[
						'post_type'   => 'wp_block',
						'post_status' => 'publish',
					]
				);
			},
		];
		foreach ( $changes as $label => $change ) {
			$generation = Cache_Generation::get();
			$change();
			$this->assertNotSame( $generation, Cache_Generation::get(), "A $label change replaces the generation." );
		}
	}

	/**
	 * A sponsor published or edited replaces the generation, though sponsors
	 * aren't viewable posts.
	 */
	public function test_sponsor_change_replaces_the_generation() {
		register_post_type( 'newspack_spnsrs_cpt', [ 'public' => false ] );
		$generation = Cache_Generation::get();

		self::factory()->post->create(
			[
				'post_type'   => 'newspack_spnsrs_cpt',
				'post_status' => 'publish',
			]
		);

		$this->assertNotSame( $generation, Cache_Generation::get() );
	}

	/**
	 * After a new post replaces the generation, loops render afresh together
	 * and still never repeat a post, then are served from the cache again.
	 */
	public function test_loops_stay_deduplicated_across_a_new_generation() {
		self::create_posts( 6 );
		$content = self::v1_block() . self::v2_block() . self::v2_block( [], '<!-- wp:post-date /-->' );
		$this->visit_page( '' );
		self::render( $content );

		$newest = self::publish_newest_post();
		$fresh  = self::post_ids_per_block( self::render( $content ) );
		$cached = self::post_ids_per_block( $this->render_cached( $content ) );

		$this->assertContains( $newest, $fresh[0] );
		$this->assertSame( $fresh, $cached );
		$all = array_merge( ...$fresh );
		$this->assertSame( array_values( array_unique( $all ) ), $all, 'No post shows twice.' );
	}

	/**
	 * A loop a template part holds, on an archive, shows a new post at once.
	 */
	public function test_template_part_loop_shows_new_post_at_once() {
		self::create_posts( 4 );
		$theme = get_stylesheet();
		$part  = self::factory()->post->create(
			[
				'post_type'    => 'wp_template_part',
				'post_status'  => 'publish',
				'post_name'    => 'zz-loop-part',
				'post_content' => self::v2_block( [ 'postsToShow' => 3 ] ),
			]
		);
		wp_set_post_terms( $part, $theme, 'wp_theme' );
		$content = '<!-- wp:template-part ' . wp_json_encode(
			[
				'slug'  => 'zz-loop-part',
				'theme' => $theme,
			]
		) . ' /-->';
		$this->go_to( get_category_link( self::factory()->category->create() ) );

		$this->assertCount( 3, self::post_ids_per_block( $this->render_cached( $content ) )[0] );

		$newest = self::publish_newest_post();

		$this->assertContains( $newest, self::post_ids_per_block( self::render( $content ) )[0] );
	}

	/**
	 * A generation replaced while a loop renders, after its cache was checked,
	 * leaves the entry it stores stale: the render may predate the change.
	 */
	public function test_replacement_during_render_leaves_the_entry_stale() {
		self::create_posts( 3 );
		$this->visit_page( '' );
		$bumped = false;
		$bump   = function ( $args ) use ( &$bumped ) {
			if ( ! $bumped ) {
				$bumped = true;
				Cache_Generation::bump();
			}
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $bump );
		self::render( self::v2_block() );
		remove_filter( 'newspack_blocks_build_articles_query', $bump );

		$built   = 0;
		$counter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $counter );
		self::render( self::v2_block() );

		$this->assertSame( 1, $built );
	}

	/**
	 * The first replacement of a request is stored at once, later ones at
	 * shutdown, while the request itself reads the latest.
	 */
	public function test_later_replacements_are_stored_at_shutdown() {
		$stored = function () {
			return wp_cache_get( Cache_Generation::CACHE_KEY, Caching::CACHE_GROUP );
		};
		Cache_Generation::bump();
		$first = $stored();
		$this->assertSame( Cache_Generation::get(), $first );

		Cache_Generation::bump();
		Cache_Generation::bump();
		$latest = Cache_Generation::get();

		$this->assertNotSame( $first, $latest );
		$this->assertSame( $first, $stored() );
		$this->assertNotFalse( has_action( 'shutdown', [ Cache_Generation::class, 'save' ] ) );
		Cache_Generation::save();
		$this->assertSame( $latest, $stored() );
	}

	/**
	 * Where Content Loop v2 isn't available, nothing replaces the generation.
	 */
	public function test_unavailable_v2_keeps_the_generation() {
		foreach ( Cache_Generation::HOOKS as $hook => list( $method ) ) {
			remove_action( $hook, [ Cache_Generation::class, $method ] );
		}
		add_filter( 'newspack_content_blocks_content_loop_v2_available', '__return_false', 11 );
		Cache_Generation::register_hooks();
		$this->assertFalse( has_action( 'transition_post_status', [ Cache_Generation::class, 'on_transition_post_status' ] ) );

		$generation = Cache_Generation::get();
		Cache_Generation::bump();
		$this->assertSame( $generation, Cache_Generation::get() );
	}

	/**
	 * A change that names no post doesn't fall back to the global post.
	 */
	public function test_changes_without_a_post_ignore_the_global_post() {
		$ids             = self::create_posts( 1 );
		$GLOBALS['post'] = get_post( $ids[0] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$generation      = Cache_Generation::get();

		Cache_Generation::on_set_object_terms( 0, [], [ 1 ], 'category', false, [] );
		Cache_Generation::on_sticky_change( 0 );

		$this->assertSame( $generation, Cache_Generation::get() );
	}

	/**
	 * Without a persistent object cache, loops aren't cached, and nothing
	 * stores a generation: each would add option rows any visitor's page view
	 * could write.
	 */
	public function test_without_object_cache_loops_are_not_cached() {
		global $wpdb;
		wp_using_ext_object_cache( false );
		self::create_posts( 2 );
		$this->visit_page( '' );
		$count  = "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%'";
		$before = (int) $wpdb->get_var( $count ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$built  = 0;
		$filter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );

		self::render( self::v2_block() );
		self::publish_newest_post();
		self::render( self::v2_block() );

		$this->assertSame( 2, $built );
		$this->assertSame( $before, (int) $wpdb->get_var( $count ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$this->assertFalse( get_option( 'newspack_content_blocks_cache_generation' ) );
		$this->assertFalse( has_action( 'shutdown', [ Cache_Generation::class, 'save' ] ) );
	}

	/**
	 * With a persistent object cache, loops and the generation are kept there.
	 */
	public function test_with_object_cache_uses_the_object_cache() {
		self::create_posts( 2 );
		$this->visit_page( '' );

		$this->render_cached( self::v2_block() );

		$this->assertSame( Cache_Generation::get(), wp_cache_get( Cache_Generation::CACHE_KEY, Caching::CACHE_GROUP ) );
	}

	/**
	 * A cache time of zero turns loop caching off.
	 */
	public function test_zero_cache_time_turns_caching_off() {
		define( 'NEWSPACK_BLOCKS_CACHE_BLOCKS_TIME', 0 ); // phpcs:ignore phpcsSniffs.Constants.ConstantDocblock.Missing -- Documented in Caching::get_cache_time().
		self::create_posts( 2 );
		$this->visit_page( '' );
		$built  = 0;
		$filter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );

		self::render( self::v2_block() );
		self::render( self::v2_block() );

		$this->assertSame( 2, $built );
	}

	/**
	 * A page with a Load more loop, and the route's parameters for its next posts.
	 *
	 * @return array Request parameters.
	 */
	private function load_more_setup( $attrs = [] ) {
		self::create_posts( 6 );
		$content = str_replace(
			'<!-- /wp:newspack-blocks/content-loop -->',
			WP_UnitTestCase_Blocks::LOAD_MORE_MARKUP . '<!-- /wp:newspack-blocks/content-loop -->',
			self::v2_block(
				array_merge(
					[
						'loopId'     => 'zz-loop-a',
						'moreButton' => true,
					],
					$attrs
				)
			)
		);
		$page_id = $this->visit_page( $content );
		$shown   = self::post_ids_per_block( self::render( $content ) )[0];
		return [
			'loop_id'       => 'zz-loop-a',
			'post_id'       => $page_id,
			'shown_count'   => count( $shown ),
			'last_shown_id' => end( $shown ),
		];
	}

	/**
	 * A filter that fails the test when a Load more response is built.
	 *
	 * @return callable
	 */
	private function fail_when_built() {
		$filter = function () {
			$this->fail( 'The response was built rather than served from the cache.' );
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );
		return $filter;
	}

	/**
	 * Ask the route for more posts.
	 *
	 * @param array $params Query parameters.
	 * @return WP_REST_Response
	 */
	private static function load_more( $params ) {
		self::start_request();
		$request = new WP_REST_Request( 'GET', self::ROUTE );
		$request->set_query_params( array_merge( [ 'source' => 'post' ], $params ) );
		return rest_do_request( $request );
	}

	/**
	 * Load more responses are cached for signed-out visitors, and say so to
	 * browsers and proxies.
	 */
	public function test_load_more_is_cached_for_signed_out_visitors() {
		wp_using_ext_object_cache( true );
		$params = $this->load_more_setup();
		$first  = self::load_more( $params );

		$filter = $this->fail_when_built();
		$second = self::load_more( $params );
		remove_filter( 'newspack_blocks_build_articles_query', $filter );

		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( $first->get_data(), $second->get_data() );
		$this->assertNotEmpty( $second->get_data()['items'] );
		$this->assertMatchesRegularExpression( '/^public, max-age=\d+$/', $second->get_headers()['Cache-Control'] ?? '' );
	}

	/**
	 * A cached Load more response is replaced once content changes.
	 */
	public function test_load_more_follows_content_changes() {
		$params = $this->load_more_setup();
		$first  = self::load_more( $params )->get_data();

		wp_update_post(
			[
				'ID'         => $first['ids'][0],
				'post_title' => 'Edited in load more',
			]
		);

		$this->assertStringContainsString( 'Edited in load more', self::load_more( $params )->get_data()['items'][0]['html'] );
	}

	/**
	 * Signed-in requests are neither served from nor kept in the cache, and
	 * carry no public cache header.
	 */
	public function test_load_more_is_not_cached_when_signed_in() {
		$params = $this->load_more_setup();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$built  = 0;
		$filter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );
		self::load_more( $params );
		$response = self::load_more( $params );
		remove_filter( 'newspack_blocks_build_articles_query', $filter );

		$this->assertSame( 2, $built );
		$this->assertArrayNotHasKey( 'Cache-Control', $response->get_headers() );
	}

	/**
	 * The order of the posts a page excludes doesn't split the cache.
	 */
	public function test_load_more_cache_ignores_exclusion_order() {
		wp_using_ext_object_cache( true );
		$params = $this->load_more_setup();
		$others = self::create_posts( 2, [ 'post_date' => gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS ) ] );
		self::load_more( array_merge( $params, [ 'exclude_ids' => $others ] ) );

		$filter   = $this->fail_when_built();
		$response = self::load_more( array_merge( $params, [ 'exclude_ids' => array_reverse( $others ) ] ) );
		remove_filter( 'newspack_blocks_build_articles_query', $filter );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Without a persistent object cache, Load more responses aren't kept on
	 * the server, where each would add option rows, but browsers may keep them.
	 */
	public function test_load_more_without_object_cache_is_not_kept_on_the_server() {
		global $wpdb;
		wp_using_ext_object_cache( false );
		$params = $this->load_more_setup();
		$count  = "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_np\\_cb\\_%'";
		$before = (int) $wpdb->get_var( $count ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared

		$built  = 0;
		$filter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );
		self::load_more( $params );
		$response = self::load_more( $params );

		$this->assertSame( 2, $built );
		$this->assertSame( $before, (int) $wpdb->get_var( $count ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( 'public, max-age=' . Caching::get_cache_time(), $response->get_headers()['Cache-Control'] ?? null );
	}

	/**
	 * Posts excluded from a loop that doesn't deduplicate don't split the cache.
	 */
	public function test_load_more_cache_ignores_unused_parameters() {
		wp_using_ext_object_cache( true );
		$params = $this->load_more_setup( [ 'deduplicate' => false ] );
		self::load_more( array_merge( $params, [ 'exclude_ids' => [ 1 ] ] ) );

		$filter   = $this->fail_when_built();
		$response = self::load_more( array_merge( $params, [ 'exclude_ids' => [ 2 ] ] ) );
		remove_filter( 'newspack_blocks_build_articles_query', $filter );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A cached Load more response tells browsers how long it has left, not
	 * the full cache time.
	 */
	public function test_cached_load_more_advertises_its_remaining_lifetime() {
		wp_using_ext_object_cache( true );
		$params = $this->load_more_setup();
		$this->assertSame( 'public, max-age=' . Caching::get_cache_time(), self::load_more( $params )->get_headers()['Cache-Control'] ?? null );

		sleep( 2 );
		$filter   = $this->fail_when_built();
		$response = self::load_more( $params );
		remove_filter( 'newspack_blocks_build_articles_query', $filter );

		$this->assertMatchesRegularExpression( '/^public, max-age=\d+$/', $response->get_headers()['Cache-Control'] ?? '' );
		$this->assertLessThan( Caching::get_cache_time(), (int) substr( $response->get_headers()['Cache-Control'], strlen( 'public, max-age=' ) ) );
	}

	/**
	 * A Load more response for a password-protected post isn't cached, so a
	 * visitor with the password doesn't open it to visitors without.
	 */
	public function test_load_more_for_password_protected_post_is_not_cached() {
		wp_using_ext_object_cache( true );
		$params = $this->load_more_setup();
		wp_update_post(
			[
				'ID'            => $params['post_id'],
				'post_password' => 'zz-secret',
			]
		);

		add_filter( 'post_password_required', '__return_false' );
		$with_password = self::load_more( $params );
		remove_filter( 'post_password_required', '__return_false' );

		$this->assertSame( 200, $with_password->get_status() );
		$this->assertArrayNotHasKey( 'Cache-Control', $with_password->get_headers() );
		$this->assertSame( 404, self::load_more( $params )->get_status() );
	}

	/**
	 * A Load more response for a loop with a block restricted by Access Control
	 * in its item layout isn't kept, here or by browsers and proxies, since who
	 * is asking decides what it shows.
	 */
	public function test_load_more_with_restricted_block_is_not_cached() {
		wp_using_ext_object_cache( true );
		$params     = $this->load_more_setup();
		$restricted = '<!-- wp:group {"newspackAccessControlMode":"custom","newspackAccessControlRules":{"registration":{"active":true}}} --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->';
		wp_update_post(
			[
				'ID'           => $params['post_id'],
				'post_content' => wp_slash( str_replace( '<!-- wp:post-title /-->', $restricted, get_post( $params['post_id'] )->post_content ) ),
			]
		);

		$built  = 0;
		$filter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $filter );
		self::load_more( $params );
		$response = self::load_more( $params );
		remove_filter( 'newspack_blocks_build_articles_query', $filter );

		$this->assertSame( 2, $built );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] ?? null );
	}

	/**
	 * A generation replaced while a Load more response is built leaves the
	 * entry it stores stale.
	 */
	public function test_load_more_replacement_during_build_leaves_the_entry_stale() {
		wp_using_ext_object_cache( true );
		$params = $this->load_more_setup();
		$bumped = false;
		$bump   = function ( $args ) use ( &$bumped ) {
			if ( ! $bumped ) {
				$bumped = true;
				Cache_Generation::bump();
			}
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $bump );
		self::load_more( $params );
		remove_filter( 'newspack_blocks_build_articles_query', $bump );

		$built   = 0;
		$counter = function ( $args ) use ( &$built ) {
			++$built;
			return $args;
		};
		add_filter( 'newspack_blocks_build_articles_query', $counter );
		self::load_more( $params );

		$this->assertSame( 1, $built );
	}
}
