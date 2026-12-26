<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class ABTestCompetitors Test
 *
 * @package Newspack_Popups
 */

/**
 * The overlays the A/B Tests tab names as able to show in place of a test.
 *
 * @group ab-tests
 */
class ABTestCompetitorsTest extends WP_UnitTestCase_PageWithPopups {

	/**
	 * Overlay options every prompt here starts from.
	 *
	 * @var array
	 */
	private static $overlay = [
		'frequency'    => 'always',
		'placement'    => 'center',
		'trigger_type' => 'time',
	];

	public function set_up() { // phpcs:ignore Squiz.Commenting.FunctionComment.Missing
		parent::set_up();
		Newspack_Popups_AB_Tests::reset_config_cache();
		Newspack_Segments_Model::delete_all_segments();
	}

	/**
	 * Create a prompt, optionally as a version of a test.
	 *
	 * @param string      $date     Publish date.
	 * @param array       $options  Options merged over the overlay defaults.
	 * @param int[]       $segments Segment term IDs.
	 * @param string|null $test_id  Test ID, for a version.
	 * @param string      $variant  Version letter.
	 * @param string      $status   Post status.
	 * @return int Prompt ID.
	 */
	private function prompt( $date, $options = [], $segments = [], $test_id = null, $variant = '', $status = 'publish' ) {
		$id = $this->createPopup(
			null,
			array_merge( self::$overlay, $options ),
			[
				'post_date'   => $date,
				'post_status' => $status,
			]
		);
		if ( $segments ) {
			wp_set_post_terms( $id, $segments, Newspack_Segments_Model::TAX_SLUG );
		}
		if ( $test_id ) {
			update_post_meta( $id, Newspack_Popups_AB_Tests::META_TEST_ID, $test_id );
			update_post_meta( $id, Newspack_Popups_AB_Tests::META_VARIANT, $variant );
		}
		return $id;
	}

	/**
	 * Create a running test from version A and B on 2026-01-01 and 2026-01-02.
	 *
	 * @param array $options  Options for both versions.
	 * @param int[] $segments Segments for both versions.
	 * @return string Test ID.
	 */
	private function running_test( $options = [], $segments = [] ) {
		$this->prompt( '2026-01-01 00:00:00', $options, $segments, 'test', 'a' );
		$this->prompt( '2026-01-02 00:00:00', $options, $segments, 'test', 'b' );
		return 'test';
	}

	/**
	 * Create a segment.
	 *
	 * @param string $name     Name.
	 * @param bool   $disabled Whether the segment is disabled.
	 * @return int Term ID.
	 */
	private function segment( $name, $disabled = false ) {
		Newspack_Popups_Segmentation::create_segment(
			[
				'name'          => $name,
				'configuration' => $disabled ? [ 'is_disabled' => true ] : [],
			]
		);
		foreach ( Newspack_Popups_Segmentation::get_segments() as $segment ) {
			if ( $name === $segment['name'] ) {
				return (int) $segment['id'];
			}
		}
		return 0;
	}

	/**
	 * A test's row in the tab's list.
	 *
	 * @param string $test_id Test ID.
	 * @return array
	 */
	private function listed( $test_id ) {
		return array_values( array_filter( Newspack_Popups_AB_Dashboard::get_list_data()['tests'], fn( $test ) => $test_id === $test['test_id'] ) )[0];
	}

	/**
	 * The test's competitors as the tab lists them, keyed by prompt ID, each its
	 * segment names.
	 *
	 * @return array
	 */
	private function competitors() {
		return array_column( $this->listed( 'test' )['competitors'], 'segments', 'id' );
	}

	/**
	 * Only the tab's list works competitors out; the other get_tests() callers,
	 * such as the stats route and ending a test, don't pay for them.
	 */
	public function test_only_the_list_works_out_competitors() {
		$this->running_test();
		$newer = $this->prompt( '2026-01-03 00:00:00' );
		self::assertSame( [ $newer => [] ], $this->competitors() );
		self::assertSame( [], Newspack_Popups_AB_Tests::get_tests()[0]['competitors'] );
	}

	/**
	 * A newer overlay with the same targeting takes every reader.
	 */
	public function test_newer_same_targeting_takes_all_readers() {
		$this->running_test();
		$newer = $this->prompt( '2026-01-03 00:00:00' );
		self::assertSame( [ $newer => [] ], $this->competitors() );
	}

	/**
	 * An older overlay with the same targeting ranks below the test.
	 */
	public function test_older_same_targeting_is_not_listed() {
		$this->prompt( '2025-12-01 00:00:00' );
		$this->running_test();
		self::assertSame( [], $this->competitors() );
	}

	/**
	 * The test sorts at its oldest version's date, so an overlay published
	 * between the versions ranks above both.
	 */
	public function test_overlay_between_versions_takes_all_readers() {
		$this->prompt( '2026-01-01 00:00:00', [], [], 'test', 'a' );
		$between = $this->prompt( '2026-01-01 12:00:00' );
		$this->prompt( '2026-01-02 00:00:00', [], [], 'test', 'b' );
		self::assertSame( [ $between => [] ], $this->competitors() );
	}

	/**
	 * An overlay aimed at a segment takes that segment's readers from an
	 * unsegmented test, whatever its age.
	 */
	public function test_segmented_overlay_takes_its_segment_whatever_its_age() {
		$members = $this->segment( 'Members' );
		$older   = $this->prompt( '2025-12-01 00:00:00', [], [ $members ] );
		$this->running_test();
		self::assertSame( [ $older => [ 'Members' ] ], $this->competitors() );
	}

	/**
	 * A disabled segment matches no reader, so an overlay aimed only at one
	 * takes nobody.
	 */
	public function test_overlay_on_disabled_segment_is_not_listed() {
		$off = $this->segment( 'Off', true );
		$this->prompt( '2026-01-03 00:00:00', [], [ $off ] );
		$this->running_test();
		self::assertSame( [], $this->competitors() );
	}

	/**
	 * An unsegmented overlay ranks below a segmented test in the same trigger
	 * group, however new.
	 */
	public function test_unsegmented_overlay_ranks_below_segmented_test() {
		$members = $this->segment( 'Members' );
		$this->running_test( [], [ $members ] );
		$this->prompt( '2026-01-03 00:00:00' );
		self::assertSame( [], $this->competitors() );
	}

	/**
	 * Two segmented overlays compete only for the segments they share.
	 */
	public function test_segmented_overlays_compete_for_shared_segments() {
		$members = $this->segment( 'Members' );
		$donors  = $this->segment( 'Donors' );
		$this->running_test( [], [ $members ] );
		$newer = $this->prompt( '2026-01-03 00:00:00', [], [ $donors ] );
		self::assertSame( [], $this->competitors(), 'No shared segment.' );
		wp_set_post_terms( $newer, [ $members ], Newspack_Segments_Model::TAX_SLUG );
		self::assertSame( [ $newer => [ 'Members' ] ], $this->competitors(), 'A shared segment.' );
	}

	/**
	 * A time-triggered overlay comes before scroll-triggered ones on the page,
	 * so it takes a scroll-triggered test's readers whatever their segments.
	 */
	public function test_time_trigger_takes_a_scroll_triggered_test() {
		$members = $this->segment( 'Members' );
		$this->running_test( [ 'trigger_type' => 'scroll' ], [ $members ] );
		$older = $this->prompt( '2025-12-01 00:00:00' );
		self::assertSame( [ $older => [] ], $this->competitors() );
	}

	/**
	 * The page order the time-trigger rule rests on: an unsegmented,
	 * time-triggered overlay renders ahead of a segmented, scroll-triggered one.
	 * This pins the inserter's behavior rather than this branch's code, so the
	 * ranking breaks loudly if that order ever changes.
	 */
	public function test_page_renders_time_trigger_first() {
		$members = $this->segment( 'Members' );
		$scroll  = $this->prompt( '2026-01-02 00:00:00', [ 'trigger_type' => 'scroll' ], [ $members ] );
		$time    = $this->prompt( '2025-12-01 00:00:00' );
		// renderPost() runs only the_content; a page opens the body, which places
		// the time-triggered overlays, before its content.
		$post_id = self::factory()->post->create( [ 'post_content' => self::$raw_post_content ] );
		self::go_to( get_permalink( $post_id ) );
		$GLOBALS['wp_query']->in_the_loop = true;
		setup_postdata( get_post( $post_id ) );
		Newspack_Popups_Inserter::$the_content_has_rendered = false;
		ob_start();
		do_action( 'wp_body_open' );
		apply_filters( 'the_content', get_post( $post_id )->post_content );
		Newspack_Popups_Inserter::print_queued_overlays();
		$page = ob_get_clean();

		$ids = [ Newspack_Popups_Model::canonize_popup_id( $time ), Newspack_Popups_Model::canonize_popup_id( $scroll ) ];
		preg_match_all( '/id="(' . implode( '|', $ids ) . ')"/', $page, $found );
		self::assertSame( $ids, $found[1] );
	}

	/**
	 * A scroll-triggered overlay never comes before a time-triggered test.
	 */
	public function test_scroll_trigger_never_takes_a_time_triggered_test() {
		$members = $this->segment( 'Members' );
		$this->running_test();
		$this->prompt( '2026-01-03 00:00:00', [ 'trigger_type' => 'scroll' ], [ $members ] );
		self::assertSame( [], $this->competitors() );
	}

	/**
	 * Overlays in different categories meet on a post filed under both, but
	 * not on one filed under a child of either; one with no categories shows
	 * wherever the test does.
	 */
	public function test_categories_decide_shared_pages() {
		$news   = self::factory()->category->create();
		$sports = self::factory()->category->create();
		$this->running_test();
		foreach ( Newspack_Popups_AB_Tests::get_test_prompts( 'test' ) as $version ) {
			wp_set_post_categories( $version['id'], [ $news ] );
		}
		$newer = $this->prompt( '2026-01-03 00:00:00' );
		wp_set_post_categories( $newer, [ $sports ] );
		self::assertSame( [], $this->competitors(), 'No post is filed under both.' );
		$local = self::factory()->category->create( [ 'parent' => $news ] );
		self::factory()->post->create( [ 'post_category' => [ $local, $sports ] ] );
		self::assertSame( [], $this->competitors(), 'A post is filed under a child of one.' );
		self::factory()->post->create( [ 'post_category' => [ $news, $sports ] ] );
		self::assertSame( [ $newer => [] ], $this->competitors(), 'A post is filed under both.' );
		wp_set_post_categories( $newer, [] );
		self::assertSame( [ $newer => [] ], $this->competitors(), 'No categories.' );
	}

	/**
	 * Overlays with different tags meet on a post tagged with both.
	 */
	public function test_tags_decide_shared_pages() {
		$this->running_test();
		foreach ( Newspack_Popups_AB_Tests::get_test_prompts( 'test' ) as $version ) {
			wp_set_post_tags( $version['id'], [ 'elections' ] );
		}
		$newer = $this->prompt( '2026-01-03 00:00:00' );
		wp_set_post_tags( $newer, [ 'weather' ] );
		self::assertSame( [], $this->competitors(), 'No post has both tags.' );
		self::factory()->post->create( [ 'tags_input' => [ 'elections', 'weather' ] ] );
		self::assertSame( [ $newer => [] ], $this->competitors(), 'A post has both tags.' );
	}

	/**
	 * Another running test's newer version keeps its own date on posts where
	 * that test's oldest version can't show, so it outranks this test there.
	 */
	public function test_other_running_test_ranks_by_versions_on_the_page() {
		$news   = self::factory()->category->create();
		$sports = self::factory()->category->create();
		self::factory()->post->create( [ 'post_category' => [ $sports ] ] );
		$this->running_test();
		$older = $this->prompt( '2025-12-01 00:00:00', [], [], 'other', 'a' );
		$newer = $this->prompt( '2026-01-03 00:00:00', [], [], 'other', 'b' );
		wp_set_post_categories( $older, [ $news ] );
		wp_set_post_categories( $newer, [ $sports ] );
		Newspack_Popups_AB_Tests::reset_config_cache();
		self::assertSame( [ $newer => [] ], $this->competitors() );
	}

	/**
	 * A version takes an older sibling's date when the sibling shows on every
	 * post it does, as one with no categories does.
	 */
	public function test_other_running_test_borrows_from_an_unfiltered_sibling() {
		$sports = self::factory()->category->create();
		self::factory()->post->create( [ 'post_category' => [ $sports ] ] );
		$this->running_test();
		$this->prompt( '2025-12-01 00:00:00', [], [], 'other', 'a' );
		$newer = $this->prompt( '2026-01-03 00:00:00', [], [], 'other', 'b' );
		wp_set_post_categories( $newer, [ $sports ] );
		Newspack_Popups_AB_Tests::reset_config_cache();
		self::assertSame( [], $this->competitors() );
	}

	/**
	 * A version with no categories keeps its own date when its older sibling
	 * shows only in some.
	 */
	public function test_other_running_test_unfiltered_version_keeps_its_date() {
		$news = self::factory()->category->create();
		$this->running_test();
		$older = $this->prompt( '2025-12-01 00:00:00', [], [], 'other', 'a' );
		$newer = $this->prompt( '2026-01-03 00:00:00', [], [], 'other', 'b' );
		wp_set_post_categories( $older, [ $news ] );
		Newspack_Popups_AB_Tests::reset_config_cache();
		self::assertSame( [ $newer => [] ], $this->competitors() );
	}

	/**
	 * Another running test's versions rank at that test's oldest version, as
	 * the inserter places them, not at their own dates.
	 */
	public function test_other_running_test_ranks_at_its_oldest_version() {
		$this->running_test();
		$this->prompt( '2025-12-01 00:00:00', [], [], 'other', 'a' );
		$this->prompt( '2026-01-03 00:00:00', [], [], 'other', 'b' );
		Newspack_Popups_AB_Tests::reset_config_cache();
		self::assertSame( [], $this->competitors(), 'The other test started first.' );

		$this->prompt( '2026-01-04 00:00:00', [], [], 'newer', 'a' );
		$newer_b = $this->prompt( '2026-01-05 00:00:00', [], [], 'newer', 'b' );
		Newspack_Popups_AB_Tests::reset_config_cache();
		self::assertArrayHasKey( $newer_b, $this->competitors(), 'The other test started later.' );
	}

	/**
	 * Inline prompts and Manual only overlays don't take the overlay slot.
	 */
	public function test_inline_and_manual_only_are_not_listed() {
		$this->running_test();
		$this->prompt( '2026-01-03 00:00:00', [ 'placement' => 'inline' ] );
		$this->prompt( '2026-01-03 00:00:00', [ 'manual_only' => true ] );
		self::assertSame( [], $this->competitors() );
	}

	/**
	 * Only a splitting overlay test gets competitors: not one waiting on a
	 * published B, and not an inline one.
	 */
	public function test_only_splitting_overlay_tests_are_checked() {
		$this->prompt( '2026-01-01 00:00:00', [], [], 'test', 'a' );
		$this->prompt( '2026-01-02 00:00:00', [], [], 'test', 'b', 'draft' );
		$this->prompt( '2026-01-03 00:00:00' );
		self::assertSame( [], $this->competitors(), 'B is a draft.' );

		$this->prompt( '2026-01-01 00:00:00', [ 'placement' => 'inline' ], [], 'inline-test', 'a' );
		$this->prompt( '2026-01-02 00:00:00', [ 'placement' => 'inline' ], [], 'inline-test', 'b' );
		self::assertSame( [], $this->listed( 'inline-test' )['competitors'], 'An inline test.' );
	}
}
