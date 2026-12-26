<?php
/**
 * Tests for Post Date features.
 *
 * @package Newspack\Tests
 */

namespace Newspack\Tests;

use Newspack\Post_Date;

/**
 * Test class for Post_Date.
 *
 * @group post-date
 */
class Test_Post_Date extends \WP_UnitTestCase {

	/**
	 * Setup before class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once NEWSPACK_ABSPATH . 'includes/class-post-date.php';
	}

	/**
	 * Original global $post value, saved in set_up and restored in tear_down.
	 *
	 * @var \WP_Post|null
	 */
	private $original_post;

	/**
	 * Setup.
	 */
	public function set_up(): void {
		parent::set_up();
		global $post;
		$this->original_post = $post;
		// Reset theme mods for each test.
		remove_theme_mod( 'post_time_ago' );
		remove_theme_mod( 'post_time_ago_cut_off' );
		remove_theme_mod( 'post_updated_date' );
		remove_theme_mod( 'post_updated_date_threshold' );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		global $post;
		$post = $this->original_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		remove_theme_mod( 'post_time_ago' );
		remove_theme_mod( 'post_time_ago_cut_off' );
		remove_theme_mod( 'post_updated_date' );
		remove_theme_mod( 'post_updated_date_threshold' );
		parent::tear_down();
	}

	/**
	 * Helper: create a post and set its modified date via direct DB update.
	 *
	 * WordPress ignores `post_modified` in wp_insert_post, so we must update it
	 * directly in the database after creation.
	 *
	 * @param string $post_date     Post date in 'Y-m-d H:i:s' format.
	 * @param string $post_modified Post modified date in 'Y-m-d H:i:s' format.
	 * @return int Post ID.
	 */
	private function create_post_with_modified_date( $post_date, $post_modified ) {
		global $wpdb;
		$post_id = static::factory()->post->create(
			[
				'post_date'     => $post_date,
				'post_date_gmt' => $post_date,
			]
		);
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->posts,
			[
				'post_modified'     => $post_modified,
				'post_modified_gmt' => $post_modified,
			],
			[ 'ID' => $post_id ]
		);
		clean_post_cache( $post_id );
		return $post_id;
	}

	/**
	 * Helper: report a different modified date for a post through
	 * `get_the_modified_date`, as a plugin does when a post changes without
	 * being saved.
	 *
	 * @param int $post_id   Post ID.
	 * @param int $timestamp Modified date to report.
	 */
	private function filter_modified_date( $post_id, $timestamp ) {
		add_filter(
			'get_the_modified_date',
			function ( $the_time, $format, $post ) use ( $post_id, $timestamp ) {
				if ( ! $post instanceof \WP_Post || $post->ID !== $post_id ) {
					return $the_time;
				}
				return wp_date( '' === $format ? get_option( 'date_format' ) : $format, $timestamp );
			},
			10,
			3
		);
	}

	// ─── Time Ago: convert_to_time_ago() ───

	/**
	 * Test time-ago conversion for a recent post (within cutoff).
	 */
	public function test_time_ago_within_cutoff() {
		$two_hours_ago = gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS );
		$result = Post_Date::convert_to_time_ago( $two_hours_ago, 14 );
		$this->assertStringContainsString( 'ago', $result, 'Post 2 hours old should show relative date.' );
	}

	/**
	 * Test time-ago returns null for a post beyond the cutoff.
	 */
	public function test_time_ago_beyond_cutoff() {
		$twenty_days_ago = gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS );
		$result = Post_Date::convert_to_time_ago( $twenty_days_ago, 14 );
		$this->assertNull( $result, 'Post beyond cutoff should return null.' );
	}

	/**
	 * Test time-ago at exact cutoff boundary returns null (not within cutoff).
	 */
	public function test_time_ago_at_boundary() {
		$exactly_14_days = gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS );
		$result = Post_Date::convert_to_time_ago( $exactly_14_days, 14 );
		$this->assertNull( $result, 'Post at exact cutoff boundary should return null.' );
	}

	/**
	 * Test time-ago with custom cutoff.
	 */
	public function test_time_ago_custom_cutoff() {
		$three_days_ago = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		$result_within = Post_Date::convert_to_time_ago( $three_days_ago, 7 );
		$this->assertStringContainsString( 'ago', $result_within, 'Post 3 days old with 7-day cutoff should show relative date.' );

		$result_beyond = Post_Date::convert_to_time_ago( $three_days_ago, 2 );
		$this->assertNull( $result_beyond, 'Post 3 days old with 2-day cutoff should return null.' );
	}

	/**
	 * Test cutoff is reduced to 1 day when updated date is enabled.
	 */
	public function test_time_ago_cutoff_reduced_when_updated_date_enabled() {
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$this->assertEquals( 14, Post_Date::get_time_ago_cutoff_days(), 'Cutoff should be 14 days by default.' );

		set_theme_mod( 'post_updated_date', true );

		$this->assertEquals( 1, Post_Date::get_time_ago_cutoff_days(), 'Cutoff should be 1 day when updated date is enabled.' );
	}

	// ─── Time Ago: get_the_date filter (classic theme) ───

	/**
	 * Test get_the_date filter converts date when feature is enabled.
	 */
	public function test_get_the_date_filter_enabled() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$post_id = static::factory()->post->create(
			[
				'post_date' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			]
		);

		// Simulate being in the loop so the filter applies.
		$original_in_the_loop = $GLOBALS['wp_query']->in_the_loop ?? null;

		try {
			$GLOBALS['wp_query']->in_the_loop = true;

			$date = get_the_date( '', $post_id );
			$this->assertStringContainsString( 'ago', $date, 'get_the_date should return relative date when feature is on.' );
		} finally {
			$GLOBALS['wp_query']->in_the_loop = $original_in_the_loop;
		}
	}

	/**
	 * Test get_the_date filter skips conversion outside the loop (e.g. archive titles).
	 */
	public function test_get_the_date_filter_skips_outside_loop() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$post_id = static::factory()->post->create(
			[
				'post_date' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			]
		);

		$date = get_the_date( '', $post_id );
		$this->assertStringNotContainsString( 'ago', $date, 'get_the_date should not convert to time-ago outside the loop.' );
	}

	/**
	 * Test get_the_date filter preserves date when feature is disabled.
	 */
	public function test_get_the_date_filter_disabled() {
		set_theme_mod( 'post_time_ago', false );

		$post_id = static::factory()->post->create(
			[
				'post_date' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			]
		);

		$date = get_the_date( '', $post_id );
		$this->assertStringNotContainsString( 'ago', $date, 'get_the_date should return full date when feature is off.' );
	}

	/**
	 * Test get_the_date filter only converts default format, skips explicit formats.
	 */
	public function test_get_the_date_skips_explicit_format() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$post_id = static::factory()->post->create(
			[
				'post_date' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			]
		);

		$date = get_the_date( 'F j, Y', $post_id );
		$this->assertStringNotContainsString( 'ago', $date, 'Explicit format should not be converted to time-ago.' );

		$unix = get_the_date( 'U', $post_id );
		$this->assertTrue( is_numeric( $unix ), 'Unix timestamp format should return a numeric value.' );
	}

	// ─── Time Ago: render_block filter (block theme) ───

	/**
	 * Test render_block filter converts publish date block.
	 */
	public function test_render_block_time_ago_publish_date() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$two_hours_ago = gmdate( 'Y-m-d\TH:i:sP', time() - 2 * HOUR_IN_SECONDS );
		$block_content = '<div class="wp-block-post-date"><time datetime="' . $two_hours_ago . '">March 11, 2026</time></div>';
		$block = [ 'blockName' => 'core/post-date' ];

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertStringContainsString( 'ago', $result, 'Publish date block should show relative date.' );
		$this->assertStringContainsString( 'datetime="' . $two_hours_ago . '"', $result, 'datetime attribute should be preserved.' );
	}

	/**
	 * Test blocks carrying the absolute date marker keep their date.
	 */
	public function test_render_block_time_ago_skips_absolute_date_marker() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$two_hours_ago = gmdate( 'Y-m-d\TH:i:sP', time() - 2 * HOUR_IN_SECONDS );
		$block         = [ 'blockName' => 'core/post-date' ];

		$marked = '<div class="wp-block-post-date" data-newspack-absolute-date><time datetime="' . $two_hours_ago . '">March 11, 2026</time></div>';
		$this->assertSame( $marked, Post_Date::filter_post_date_block( $marked, $block ), 'Marked block should be left untouched.' );

		$marked_time = '<div class="wp-block-post-date"><time data-newspack-absolute-date datetime="' . $two_hours_ago . '">March 11, 2026</time></div>';
		$this->assertSame( $marked_time, Post_Date::filter_post_date_block( $marked_time, $block ), 'Marked time element should be left untouched.' );

		$unmarked = '<div class="wp-block-post-date"><time datetime="' . $two_hours_ago . '">March 11, 2026</time></div>';
		$this->assertStringContainsString( 'ago', Post_Date::filter_post_date_block( $unmarked, $block ), 'Unmarked block should still convert.' );
	}

	/**
	 * Test render_block filter applies time-ago to modified date blocks
	 * and wraps with "Updated" label.
	 */
	public function test_render_block_time_ago_applies_to_modified_date() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$two_hours_ago = gmdate( 'Y-m-d\TH:i:sP', time() - 2 * HOUR_IN_SECONDS );
		$block_content = '<div class="wp-block-post-date wp-block-post-date__modified-date"><time datetime="' . $two_hours_ago . '">March 11, 2026</time></div>';
		$block         = [ 'blockName' => 'core/post-date' ];

		// Create a post with a modified date well beyond threshold.
		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS )
		);

		global $post;
		$post = get_post( $post_id );

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertStringContainsString( 'Updated', $result, 'Modified date block should have Updated label.' );
		$this->assertStringContainsString( 'ago', $result, 'Modified date block should get time-ago treatment when enabled.' );
	}

	/**
	 * Test render_block filter preserves date beyond cutoff.
	 */
	public function test_render_block_time_ago_beyond_cutoff() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$twenty_days_ago = gmdate( 'Y-m-d\TH:i:sP', time() - 20 * DAY_IN_SECONDS );
		$block_content = '<div class="wp-block-post-date"><time datetime="' . $twenty_days_ago . '">February 19, 2026</time></div>';
		$block = [ 'blockName' => 'core/post-date' ];

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertStringNotContainsString( 'ago', $result, 'Date beyond cutoff should not be converted.' );
		$this->assertStringContainsString( 'February 19, 2026', $result, 'Original date text should be preserved.' );
	}

	/**
	 * Test render_block preserves anchor tag when isLink is enabled.
	 */
	public function test_render_block_time_ago_preserves_link() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$two_hours_ago = gmdate( 'Y-m-d\TH:i:sP', time() - 2 * HOUR_IN_SECONDS );
		$block_content = '<div class="wp-block-post-date"><time datetime="' . $two_hours_ago . '"><a href="/2026/03/11/test/">March 11, 2026</a></time></div>';
		$block         = [ 'blockName' => 'core/post-date' ];

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertStringContainsString( 'ago', $result, 'Linked date should still show time-ago.' );
		$this->assertStringContainsString( '<a href="/2026/03/11/test/">', $result, 'Anchor tag should be preserved.' );
		$this->assertStringContainsString( '</a>', $result, 'Anchor closing tag should be preserved.' );
	}

	/**
	 * Test render_block preserves anchor tag on modified date with Updated label.
	 */
	public function test_render_block_updated_label_preserves_link() {
		set_theme_mod( 'post_time_ago', false );
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		global $post;
		$post = get_post( $post_id );

		$block_content = '<div class="wp-block-post-date wp-block-post-date__modified-date"><time datetime="2026-03-15T10:00:00+00:00"><a href="/2026/03/15/test/">March 15, 2026</a></time></div>';
		$block         = [ 'blockName' => 'core/post-date' ];

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertStringContainsString( 'Updated', $result, 'Modified linked date should have Updated label.' );
		$this->assertStringContainsString( '<a href="/2026/03/15/test/">', $result, 'Anchor tag should be preserved on modified date.' );
	}

	/**
	 * Helper: a published date block's content and data, with the given updated
	 * date setting, for a post set up as the global post.
	 *
	 * @param int         $post_id  Post ID.
	 * @param string|null $position Updated date setting, or null to leave it unset.
	 * @return array{0: string, 1: array} Block content and block data.
	 */
	private function published_date_block( $post_id, $position ) {
		global $post;
		$post = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$block = [
			'blockName' => 'core/post-date',
			'attrs'     => null === $position ? [] : [ Post_Date::UPDATED_DATE_ATTRIBUTE => $position ],
		];
		$content = '<div class="wp-block-post-date"><time datetime="' . esc_attr( get_the_date( DATE_W3C, $post ) ) . '">' . esc_html( get_the_date( '', $post ) ) . '</time></div>';
		return [ $content, $block ];
	}

	/**
	 * Helper: a post published a week ago and edited three days ago, with the
	 * sitewide updated date setting on.
	 *
	 * @return int Post ID.
	 */
	private function create_updated_post() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );
		return $this->create_post_with_modified_date( '2026-12-01 10:00:00', '2026-12-04 10:00:00' );
	}

	/**
	 * Test core/post-date registers the updated date attribute, hidden by default.
	 */
	public function test_updated_date_attribute_registered() {
		$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( 'core/post-date' );
		$this->assertArrayHasKey( Post_Date::UPDATED_DATE_ATTRIBUTE, $block_type->attributes );
		$this->assertSame( 'hide', $block_type->attributes[ Post_Date::UPDATED_DATE_ATTRIBUTE ]['default'] );

		$other = Post_Date::register_block_type_args( [ 'attributes' => [] ], 'core/post-title' );
		$this->assertSame( [], $other['attributes'], 'Other blocks should not get the attribute.' );
	}

	/**
	 * Test the default setting leaves the block as it was.
	 */
	public function test_updated_date_hidden_by_default() {
		$post_id = $this->create_updated_post();
		foreach ( [ null, 'hide', 'unknown' ] as $position ) {
			list( $content, $block ) = $this->published_date_block( $post_id, $position );
			$this->assertSame( $content, Post_Date::filter_post_date_block( $content, $block ), 'Block should be unchanged.' );
		}
	}

	/**
	 * Test "Same line" appends the updated date after a separator, in the same wrapper.
	 */
	public function test_updated_date_same_line() {
		$post_id = $this->create_updated_post();
		list( $content, $block ) = $this->published_date_block( $post_id, 'same-line' );

		$result = Post_Date::filter_post_date_block( $content, $block );

		$this->assertSame(
			'<div class="wp-block-post-date"><time datetime="2026-12-01T10:00:00+00:00">December 1, 2026</time>'
			. ' <span class="wp-block-post-date__separator" aria-hidden="true">·</span> '
			. '<time class="wp-block-post-date__updated" datetime="2026-12-04T10:00:00+00:00" data-newspack-modified>Updated December 4, 2026</time></div>',
			$result
		);
	}

	/**
	 * Test "Next line" puts the updated date on its own line, without a separator.
	 */
	public function test_updated_date_next_line() {
		$post_id = $this->create_updated_post();
		list( $content, $block ) = $this->published_date_block( $post_id, 'next-line' );

		$result = Post_Date::filter_post_date_block( $content, $block );

		$this->assertSame(
			'<div class="wp-block-post-date"><time datetime="2026-12-01T10:00:00+00:00">December 1, 2026</time>'
			. '<div class="wp-block-post-date__updated-line"><time class="wp-block-post-date__updated" datetime="2026-12-04T10:00:00+00:00" data-newspack-modified>Updated December 4, 2026</time></div></div>',
			$result
		);
	}

	/**
	 * Test the updated date uses the block's own date format.
	 */
	public function test_updated_date_uses_block_format() {
		$post_id = $this->create_updated_post();
		list( $content, $block ) = $this->published_date_block( $post_id, 'same-line' );
		$block['attrs']['format'] = 'Y-m-d';

		$this->assertStringContainsString( 'Updated 2026-12-04</time>', Post_Date::filter_post_date_block( $content, $block ) );
	}

	/**
	 * Helper: a post published ten days ago and edited two hours ago, with the
	 * sitewide updated date setting on.
	 *
	 * @return int Post ID.
	 */
	private function create_recently_updated_post() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );
		return $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS )
		);
	}

	/**
	 * Test the time-ago setting shows a recent updated date as relative, while
	 * a published date past the cutoff stays absolute.
	 */
	public function test_updated_date_time_ago() {
		set_theme_mod( 'post_time_ago', true );
		$post_id = $this->create_recently_updated_post();
		list( $content, $block ) = $this->published_date_block( $post_id, 'same-line' );

		$result = Post_Date::filter_post_date_block( $content, $block );

		$this->assertStringContainsString( 'data-newspack-modified>Updated 2 hours ago</time>', $result );
		$this->assertStringContainsString( '>' . esc_html( get_the_date( '', $post_id ) ) . '</time>', $result, 'Published date past the cutoff should stay absolute.' );
	}

	/**
	 * Test the block's relative date format applies to the updated date too.
	 */
	public function test_updated_date_human_diff_format() {
		$post_id = $this->create_recently_updated_post();
		list( $content, $block ) = $this->published_date_block( $post_id, 'next-line' );
		$block['attrs']['format'] = 'human-diff';

		$this->assertStringContainsString( 'data-newspack-modified>Updated 2 hours ago</time>', Post_Date::filter_post_date_block( $content, $block ) );
	}

	/**
	 * Test a block carrying the absolute date marker keeps an absolute updated date.
	 */
	public function test_updated_date_time_ago_skips_absolute_date_marker() {
		set_theme_mod( 'post_time_ago', true );
		$post_id = $this->create_recently_updated_post();
		list( $content, $block ) = $this->published_date_block( $post_id, 'same-line' );
		$content = str_replace( '<div class="wp-block-post-date">', '<div class="wp-block-post-date" data-newspack-absolute-date>', $content );

		$result = Post_Date::filter_post_date_block( $content, $block );

		$this->assertStringContainsString( 'data-newspack-modified>Updated ' . esc_html( get_the_modified_date( '', $post_id ) ) . '</time>', $result );
		$this->assertStringNotContainsString( ' ago', $result );
	}

	/**
	 * Test a post that wasn't updated keeps only its published date.
	 */
	public function test_updated_date_not_shown_when_not_updated() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );
		$post_id = $this->create_post_with_modified_date( '2026-12-01 10:00:00', '2026-12-01 10:30:00' );

		foreach ( [ 'same-line', 'next-line' ] as $position ) {
			list( $content, $block ) = $this->published_date_block( $post_id, $position );
			$this->assertSame( $content, Post_Date::filter_post_date_block( $content, $block ), "Block should be unchanged ($position)." );
		}
	}

	/**
	 * Test choosing "Hidden" on a post hides it here too.
	 */
	public function test_updated_date_hidden_by_post_toggle() {
		$post_id = $this->create_updated_post();
		update_post_meta( $post_id, 'newspack_hide_updated_date', true );

		list( $content, $block ) = $this->published_date_block( $post_id, 'same-line' );
		$this->assertSame( $content, Post_Date::filter_post_date_block( $content, $block ) );
	}

	/**
	 * Test the setting has no effect on a modified date block.
	 */
	public function test_updated_date_ignored_on_modified_block() {
		$post_id = $this->create_updated_post();
		list( , $block ) = $this->published_date_block( $post_id, 'same-line' );
		$content = '<div class="wp-block-post-date wp-block-post-date__modified-date"><time datetime="2026-12-04T10:00:00+00:00">December 4, 2026</time></div>';

		$result = Post_Date::filter_post_date_block( $content, $block );

		$this->assertSame( 1, substr_count( $result, '<time' ), 'Modified block should not get a second date.' );
		$this->assertStringContainsString( 'Updated December 4, 2026', $result );
	}

	/**
	 * Test a block showing a date set by hand doesn't get the post's updated date.
	 */
	public function test_updated_date_skipped_on_custom_date() {
		$post_id = $this->create_updated_post();
		list( $content, $block ) = $this->published_date_block( $post_id, 'same-line' );
		$block['attrs']['datetime'] = '2026-06-01T10:00:00+00:00';

		$this->assertSame( $content, Post_Date::filter_post_date_block( $content, $block ), 'Block with its own date should be unchanged.' );

		$block['attrs']['metadata'] = [
			'bindings' => [
				'datetime' => [
					'source' => 'core/post-data',
					'args'   => [ 'field' => 'date' ],
				],
			],
		];
		$this->assertStringContainsString( 'Updated December 4, 2026', Post_Date::filter_post_date_block( $content, $block ), 'Block bound to the post date should get the updated date.' );
	}

	/**
	 * Test the updated date follows the post in the block's context, as in a query loop.
	 */
	public function test_updated_date_uses_block_context_post() {
		$post_id = $this->create_updated_post();
		$other   = $this->create_post_with_modified_date( '2026-11-01 10:00:00', '2026-11-01 10:00:00' );
		list( $content, $block ) = $this->published_date_block( $other, 'same-line' );

		$instance = new \WP_Block(
			[
				'blockName' => 'core/post-date',
				'attrs'     => $block['attrs'],
			],
			[ 'postId' => $post_id ]
		);

		$this->assertStringContainsString( 'Updated December 4, 2026', Post_Date::filter_post_date_block( $content, $block, $instance ) );
	}

	// ─── Modified Date: should_display_updated_date() ───

	/**
	 * Test modified date shows when sitewide on, beyond threshold.
	 */
	public function test_modified_date_sitewide_on_beyond_threshold() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		$this->assertTrue(
			Post_Date::should_display_updated_date( $post_id ),
			'Modified date should display when sitewide is on and post was modified beyond threshold.'
		);
	}

	/**
	 * Test modified date hidden when sitewide on but within threshold.
	 */
	public function test_modified_date_sitewide_on_within_threshold() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 1 * HOUR_IN_SECONDS )
		);

		$this->assertFalse(
			Post_Date::should_display_updated_date( $post_id ),
			'Modified date should not display when modification is within threshold hours of publish.'
		);
	}

	/**
	 * Test modified date hidden when sitewide off and no per-post override.
	 */
	public function test_modified_date_sitewide_off_no_override() {
		set_theme_mod( 'post_updated_date', false );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		$this->assertFalse(
			Post_Date::should_display_updated_date( $post_id ),
			'Modified date should not display when sitewide is off and no per-post override.'
		);
	}

	/**
	 * Test per-post show override bypasses threshold.
	 */
	public function test_modified_date_per_post_show_override() {
		set_theme_mod( 'post_updated_date', false );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		// Modified only 1 hour after publish (within threshold).
		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS )
		);
		update_post_meta( $post_id, 'newspack_show_updated_date', true );

		$this->assertTrue(
			Post_Date::should_display_updated_date( $post_id ),
			'Per-post show override should bypass threshold.'
		);
	}

	/**
	 * Test per-post hide override when sitewide on.
	 */
	public function test_modified_date_per_post_hide_override() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);
		update_post_meta( $post_id, 'newspack_hide_updated_date', true );

		$this->assertFalse(
			Post_Date::should_display_updated_date( $post_id ),
			'Modified date should not display when per-post hide override is on.'
		);
	}

	/**
	 * Test threshold of zero shows modified date immediately.
	 */
	public function test_modified_date_threshold_zero() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 0 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 1 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS )
		);

		$this->assertTrue(
			Post_Date::should_display_updated_date( $post_id ),
			'Modified date should display immediately when threshold is zero.'
		);
	}

	/**
	 * Test the threshold counts a modified date a plugin reports, not only the stored one.
	 */
	public function test_modified_date_threshold_uses_filtered_modified_date() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		// Saved one hour after publishing, within the threshold.
		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS )
		);
		$this->filter_modified_date( $post_id, time() - 2 * DAY_IN_SECONDS );

		$this->assertTrue(
			Post_Date::should_display_updated_date( $post_id ),
			'The threshold should count the modified date reported through get_the_modified_date.'
		);
	}

	/**
	 * Test the override filter shows the updated date when the sitewide setting is off.
	 */
	public function test_override_shows_updated_date_when_sitewide_off() {
		set_theme_mod( 'post_updated_date', false );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 1 * HOUR_IN_SECONDS )
		);
		add_filter( 'newspack_updated_date_override', '__return_true' );

		$this->assertTrue(
			Post_Date::should_display_updated_date( $post_id ),
			'The override should show the updated date even when the sitewide setting is off.'
		);
	}

	/**
	 * Test the override filter shows the updated date within the threshold.
	 */
	public function test_override_bypasses_threshold() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 1 * HOUR_IN_SECONDS )
		);
		add_filter( 'newspack_updated_date_override', '__return_true' );

		$this->assertTrue(
			Post_Date::should_display_updated_date( $post_id ),
			'The override should show the updated date within the threshold.'
		);
	}

	/**
	 * Test the override filter can hide an updated date the settings would show.
	 */
	public function test_override_can_hide_updated_date() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);
		add_filter( 'newspack_updated_date_override', '__return_false' );

		$this->assertFalse(
			Post_Date::should_display_updated_date( $post_id ),
			'The override should be able to hide the updated date.'
		);
	}

	/**
	 * Test the override filter receives the post.
	 */
	public function test_override_receives_the_post() {
		$post_id  = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 1 * HOUR_IN_SECONDS )
		);
		$received = null;
		add_filter(
			'newspack_updated_date_override',
			function ( $override, $post ) use ( &$received ) {
				$received = $post;
				return $override;
			},
			10,
			2
		);

		Post_Date::should_display_updated_date( $post_id );

		$this->assertInstanceOf( \WP_Post::class, $received, 'The override filter should receive the post.' );
		$this->assertSame( $post_id, $received->ID, 'The override filter should receive the post being checked.' );
	}

	/**
	 * Test an editor hiding the updated date on a post wins over the override filter.
	 */
	public function test_per_post_hide_wins_over_override() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);
		update_post_meta( $post_id, 'newspack_hide_updated_date', true );
		add_filter( 'newspack_updated_date_override', '__return_true' );

		$this->assertFalse(
			Post_Date::should_display_updated_date( $post_id ),
			'An editor hiding the updated date on the post should win over the override.'
		);
	}

	/**
	 * Test a hide flag saved while the sitewide setting was on doesn't veto the
	 * override once the setting is off, where the editor can't see or clear it.
	 */
	public function test_hide_flag_from_sitewide_on_does_not_veto_override_when_off() {
		set_theme_mod( 'post_updated_date', false );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 1 * HOUR_IN_SECONDS )
		);
		update_post_meta( $post_id, 'newspack_hide_updated_date', true );
		add_filter( 'newspack_updated_date_override', '__return_true' );

		$this->assertTrue(
			Post_Date::should_display_updated_date( $post_id ),
			'A hide flag the editor cannot see should not veto the override.'
		);
	}

	/**
	 * Test a date a plugin reports in a form that can't be read doesn't count
	 * as a modification past the threshold.
	 */
	public function test_unreadable_date_does_not_pass_the_threshold() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		// Saved one hour after publishing, within the threshold.
		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS )
		);
		add_filter(
			'get_the_date',
			function ( $the_date, $format, $post ) use ( $post_id ) {
				return $post instanceof \WP_Post && $post->ID === $post_id && DATE_W3C === $format ? 'not a date' : $the_date;
			},
			10,
			3
		);

		$this->assertFalse(
			Post_Date::should_display_updated_date( $post_id ),
			'An unreadable publish date should not count as decades before the modified date.'
		);
	}

	/**
	 * Test the override filter does not apply to unsupported post types.
	 */
	public function test_override_skips_unsupported_post_types() {
		$page_id = static::factory()->post->create( [ 'post_type' => 'page' ] );
		add_filter( 'newspack_updated_date_override', '__return_true' );

		$this->assertFalse(
			Post_Date::should_display_updated_date( $page_id ),
			'The override should not apply to post types without the updated date feature.'
		);
	}

	// ─── Modified Date: classic theme ───

	/**
	 * Test the classic theme's updated date words "time ago" from the modified
	 * date a plugin reports, not only the stored one.
	 */
	public function test_classic_updated_date_time_ago_uses_filtered_modified_date() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		// Stored modified date is beyond the one-day time-ago cutoff.
		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);
		$this->filter_modified_date( $post_id, time() - 2 * HOUR_IN_SECONDS );

		$this->go_to( get_permalink( $post_id ) );
		global $post;
		$post = get_post( $post_id );

		$this->assertFalse( wp_is_block_theme(), 'This test needs a classic theme.' );

		ob_start();
		Post_Date::render_updated_date_classic();
		$output = ob_get_clean();

		$this->assertStringContainsString( '2 hours ago', $output, 'The classic updated date should read "time ago" from the reported modified date.' );
	}
	// ─── Modified Date: render_block filter ───

	/**
	 * Test render_block hides modified date block when sitewide off.
	 */
	public function test_render_block_hides_modified_date_when_off() {
		set_theme_mod( 'post_updated_date', false );

		$block_content = '<div class="wp-block-post-date wp-block-post-date__modified-date"><time datetime="2026-03-10T10:00:00+00:00">March 10, 2026</time></div>';
		$block = [ 'blockName' => 'core/post-date' ];

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		global $post;
		$post = get_post( $post_id );

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertEmpty( $result, 'Modified date block should be hidden when sitewide is off.' );
	}

	/**
	 * Test render_block detects modified date via block bindings attributes.
	 */
	public function test_render_block_detects_modified_via_bindings() {
		set_theme_mod( 'post_updated_date', false );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		global $post;
		$post = get_post( $post_id );

		// Block with bindings attrs (no CSS class in content) should still be detected as modified.
		$block_content = '<div class="wp-block-post-date"><time datetime="2026-03-16T10:00:00+00:00">March 16, 2026</time></div>';
		$block         = [
			'blockName' => 'core/post-date',
			'attrs'     => [
				'metadata' => [
					'bindings' => [
						'datetime' => [
							'source' => 'core/post-data',
							'args'   => [ 'field' => 'modified' ],
						],
					],
				],
			],
		];

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertEmpty( $result, 'Modified date block detected via bindings should be hidden when sitewide is off.' );
	}

	/**
	 * Test render_block detects modified date via displayType attribute.
	 */
	public function test_render_block_detects_modified_via_display_type() {
		set_theme_mod( 'post_updated_date', false );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		global $post;
		$post = get_post( $post_id );

		$block_content = '<div class="wp-block-post-date"><time datetime="2026-03-16T10:00:00+00:00">March 16, 2026</time></div>';
		$block         = [
			'blockName' => 'core/post-date',
			'attrs'     => [ 'displayType' => 'modified' ],
		];

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertEmpty( $result, 'Modified date block detected via displayType should be hidden when sitewide is off.' );
	}

	/**
	 * Test modified date output includes data-newspack-modified attribute.
	 */
	public function test_render_block_modified_has_data_attribute() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		global $post;
		$post = get_post( $post_id );

		// Block without the CSS class (block bindings path).
		$block_content = '<div class="wp-block-post-date"><time datetime="2026-03-15T10:00:00+00:00">March 15, 2026</time></div>';
		$block         = [
			'blockName' => 'core/post-date',
			'attrs'     => [
				'metadata' => [
					'bindings' => [
						'datetime' => [
							'source' => 'core/post-data',
							'args'   => [ 'field' => 'modified' ],
						],
					],
				],
			],
		];

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertStringContainsString( 'data-newspack-modified', $result, 'Modified date block should have data-newspack-modified attribute.' );
		$this->assertStringContainsString( 'Updated', $result, 'Modified date block should have Updated label.' );
	}

	/**
	 * Test Updated label appears even when time-ago is disabled.
	 */
	public function test_render_block_updated_label_without_time_ago() {
		set_theme_mod( 'post_time_ago', false );
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		global $post;
		$post = get_post( $post_id );

		$block_content = '<div class="wp-block-post-date wp-block-post-date__modified-date"><time datetime="2026-03-15T10:00:00+00:00">March 15, 2026</time></div>';
		$block         = [ 'blockName' => 'core/post-date' ];

		$result = Post_Date::filter_post_date_block( $block_content, $block );
		$this->assertStringContainsString( 'Updated', $result, 'Modified date should have Updated label even without time-ago.' );
		$this->assertStringNotContainsString( 'ago', $result, 'Date should not show time-ago when feature is off.' );
	}

	// ─── Time Ago: Newspack Blocks filter ───

	/**
	 * Test filter_blocks_formatted_date converts date when enabled.
	 */
	public function test_blocks_formatted_date_enabled() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$post_id = static::factory()->post->create(
			[
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			]
		);

		$result = Post_Date::filter_blocks_formatted_date( 'March 17, 2026', get_post( $post_id ) );
		$this->assertStringContainsString( 'ago', $result, 'Blocks formatted date should show relative date when enabled.' );
	}

	/**
	 * Test filter_blocks_formatted_date preserves date when disabled.
	 */
	public function test_blocks_formatted_date_disabled() {
		set_theme_mod( 'post_time_ago', false );

		$post_id = static::factory()->post->create(
			[
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			]
		);

		$result = Post_Date::filter_blocks_formatted_date( 'March 17, 2026', get_post( $post_id ) );
		$this->assertEquals( 'March 17, 2026', $result, 'Blocks formatted date should be unchanged when disabled.' );
	}

	/**
	 * Test Homepage Posts' updated date reads "time ago" from the modified date
	 * a plugin reports, not the stored one.
	 */
	public function test_blocks_formatted_updated_date_uses_filtered_modified_date() {
		set_theme_mod( 'post_time_ago', true );
		set_theme_mod( 'post_time_ago_cut_off', 14 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
		);
		$this->filter_modified_date( $post_id, time() - 2 * HOUR_IN_SECONDS );

		$result = apply_filters( 'newspack_blocks_formatted_displayed_updated_date', 'March 17, 2026', get_post( $post_id ) );
		$this->assertEquals( '2 hours ago', $result, 'Homepage Posts updated date should read "time ago" from the reported modified date.' );
	}

	/**
	 * Test a Homepage Posts card shows the updated date another plugin asks for
	 * when the post's updated date may be shown.
	 */
	public function test_blocks_card_keeps_requested_updated_date() {
		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 1 * HOUR_IN_SECONDS )
		);
		add_filter( 'newspack_blocks_display_updated_date', '__return_true' );
		add_filter( 'newspack_updated_date_override', '__return_true' );

		$this->assertTrue(
			apply_filters( 'newspack_blocks_display_updated_date', false, get_post( $post_id ) ),
			'The card should show the updated date when the post may show it.'
		);
	}

	/**
	 * Test a Homepage Posts card keeps its publish date on a site showing
	 * updated dates in bylines, unless a plugin asks for the updated date.
	 */
	public function test_blocks_card_keeps_publish_date_unless_asked() {
		set_theme_mod( 'post_updated_date', true );
		set_theme_mod( 'post_updated_date_threshold', 24 );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);

		$this->assertTrue( Post_Date::should_display_updated_date( $post_id ), 'The byline should show the updated date.' );
		$this->assertFalse(
			apply_filters( 'newspack_blocks_display_updated_date', false, get_post( $post_id ) ),
			'The card should keep its publish date when no plugin asks for the updated date.'
		);
	}

	/**
	 * Test an editor hiding the updated date on a post hides it on its
	 * Homepage Posts card too, whatever other plugins ask for.
	 */
	public function test_blocks_card_updated_date_follows_per_post_hide() {
		set_theme_mod( 'post_updated_date', true );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		);
		update_post_meta( $post_id, 'newspack_hide_updated_date', true );
		add_filter( 'newspack_blocks_display_updated_date', '__return_true' );

		$this->assertFalse(
			apply_filters( 'newspack_blocks_display_updated_date', false, get_post( $post_id ) ),
			'The card should not show an updated date the editor hid.'
		);
	}

	/**
	 * Test Homepage Posts' updated date is left alone when time-ago is off.
	 */
	public function test_blocks_formatted_updated_date_disabled() {
		set_theme_mod( 'post_time_ago', false );

		$post_id = $this->create_post_with_modified_date(
			gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ),
			gmdate( 'Y-m-d H:i:s', time() - 1 * HOUR_IN_SECONDS )
		);

		$result = apply_filters( 'newspack_blocks_formatted_displayed_updated_date', 'March 17, 2026', get_post( $post_id ) );
		$this->assertEquals( 'March 17, 2026', $result, 'Homepage Posts updated date should be unchanged when time-ago is off.' );
	}

	// ─── Theme Switch Migration ───

	/**
	 * Test theme switch copies date settings from old theme to new.
	 */
	public function test_theme_switch_migration() {
		// Simulate old theme having settings.
		$old_theme_slug = 'newspack-theme';
		$old_mods = get_option( "theme_mods_$old_theme_slug", [] );
		$old_mods['post_time_ago'] = true;
		$old_mods['post_time_ago_cut_off'] = 7;
		$old_mods['post_updated_date'] = true;
		$old_mods['post_updated_date_threshold'] = 12;
		update_option( "theme_mods_$old_theme_slug", $old_mods );

		// Create a simple object that implements get_stylesheet().
		$old_theme = new class() {
			/**
			 * Return the old theme stylesheet slug.
			 */
			public function get_stylesheet() {
				return 'newspack-theme';
			}
		};

		Post_Date::migrate_date_settings( 'Newspack', $old_theme );

		$this->assertTrue( get_theme_mod( 'post_time_ago' ), 'post_time_ago should be migrated.' );
		$this->assertEquals( 7, get_theme_mod( 'post_time_ago_cut_off' ), 'post_time_ago_cut_off should be migrated.' );
		$this->assertTrue( get_theme_mod( 'post_updated_date' ), 'post_updated_date should be migrated.' );
		$this->assertEquals( 12, get_theme_mod( 'post_updated_date_threshold' ), 'post_updated_date_threshold should be migrated.' );

		// Cleanup.
		delete_option( "theme_mods_$old_theme_slug" );
	}

	/**
	 * Each meta key the updated date field writes, in both directions.
	 *
	 * @return array
	 */
	public function data_updated_date_toggles() {
		return [
			'hide turned on'  => [ 'newspack_hide_updated_date', '', true ],
			'hide turned off' => [ 'newspack_hide_updated_date', '1', false ],
			'show turned on'  => [ 'newspack_show_updated_date', '', true ],
			'show turned off' => [ 'newspack_show_updated_date', '1', false ],
		];
	}

	/**
	 * With the block editor's Custom Fields panel on, every save is followed by
	 * a post of the panel's form, carrying each field's value from page load.
	 * That stale value must not undo the choice just saved.
	 *
	 * @dataProvider data_updated_date_toggles
	 *
	 * @param string $meta_key  The meta key behind the choice.
	 * @param string $old_value The value stored when the editor loaded.
	 * @param bool   $new_value The value the choice saves.
	 */
	public function test_custom_fields_form_cannot_undo_the_toggle( $meta_key, $old_value, $new_value ) {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		// The test framework unregisters all meta keys after each test.
		Post_Date::register_meta();
		$editor  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$post_id = self::factory()->post->create( [ 'post_type' => 'post' ] );
		wp_set_current_user( $editor );

		// An earlier save left a row, which the panel lists on load.
		$meta_id = add_post_meta( $post_id, $meta_key, $old_value );

		// The choice saves over REST.
		$request = new \WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_body_params( [ 'meta' => [ $meta_key => $new_value ] ] );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame(
			$new_value,
			(bool) get_post_meta( $post_id, $meta_key, true ),
			'The REST save should record the choice.'
		);

		// Then the editor posts the panel's form with the row's page-load value.
		edit_post(
			[
				'post_ID'   => $post_id,
				'post_type' => 'post',
				'meta'      => [
					$meta_id => [
						'key'   => $meta_key,
						'value' => $old_value,
					],
				],
			]
		);

		$this->assertSame(
			$new_value,
			(bool) get_post_meta( $post_id, $meta_key, true ),
			'The Custom Fields form should not overwrite the saved choice.'
		);
	}

	/**
	 * Skip on WordPress versions without the post summary field APIs.
	 */
	private function require_entity_fields(): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Needs the Entity Fields API (WordPress 7.2).' );
		}
	}

	/**
	 * Data provider for the field each setting produces.
	 *
	 * @return array[]
	 */
	public function data_updated_date_field() {
		$always   = 'Readers see the date the post was last updated.';
		$override = 'Another plugin can still show the updated date on this post.';
		$hours    = 'Readers see the updated date if the post was edited at least %s after it was published.';
		return [
			'setting off'                => [ false, 24, false, 'newspack_show_updated_date', $always, null ],
			'setting off, with override' => [ false, 24, true, 'newspack_show_updated_date', $always, $override ],
			'setting on'                 => [ true, 24, false, 'newspack_hide_updated_date', sprintf( $hours, '24 hours' ), null ],
			'setting on, one hour'       => [ true, 1, false, 'newspack_hide_updated_date', sprintf( $hours, '1 hour' ), null ],
			'setting on, no minimum'     => [ true, 0, false, 'newspack_hide_updated_date', $always, null ],
			'setting on, with override'  => [ true, 24, true, 'newspack_hide_updated_date', sprintf( $hours, '24 hours' ), null ],
		];
	}

	/**
	 * The field's meta key and descriptions follow the site's settings.
	 *
	 * @dataProvider data_updated_date_field
	 *
	 * @param bool        $sitewide           Whether the sitewide setting is on.
	 * @param int         $threshold          Minimum hours after publishing.
	 * @param bool        $has_override       Whether the override filter has a callback.
	 * @param string      $field_id           Expected field id.
	 * @param string      $shown_description  Expected "Shown" description.
	 * @param string|null $hidden_description Expected "Hidden" description.
	 */
	public function test_updated_date_field_follows_settings( $sitewide, $threshold, $has_override, $field_id, $shown_description, $hidden_description ) {
		set_theme_mod( 'post_updated_date', $sitewide );
		set_theme_mod( 'post_updated_date_threshold', $threshold );
		if ( $has_override ) {
			add_filter( 'newspack_updated_date_override', '__return_null' );
		}

		$field = Post_Date::get_updated_date_field();

		$this->assertSame( $field_id, $field['id'] );
		$this->assertSame( [ 'shown', 'hidden' ], array_column( $field['elements'], 'value' ) );
		$this->assertSame( $shown_description, $field['elements'][0]['description'] );
		$this->assertSame( $hidden_description, $field['elements'][1]['description'] ?? null );
	}

	/**
	 * Each supported post type, and no other, gets the field with its script module.
	 */
	public function test_updated_date_field_registered_on_supported_post_types() {
		$this->require_entity_fields();
		$this->reset_entity_fields_registry();

		$this->assertContains( 'newspack_show_updated_date', array_column( wp_get_registered_entity_fields( 'postType', 'post' ), 'id' ) );
		$this->assertNotContains( 'newspack_show_updated_date', array_column( wp_get_registered_entity_fields( 'postType', 'page' ), 'id' ) );
		$this->assertContains(
			[
				'id'     => Post_Date::FIELD_SCRIPT_MODULE,
				'fields' => [ 'newspack_show_updated_date' ],
			],
			wp_get_registered_entity_field_modules( 'postType', 'post' )
		);

		$this->reset_entity_fields_registry();
	}

	/**
	 * The registry fills once per request, so drop it to have it filled again.
	 */
	private function reset_entity_fields_registry(): void {
		$instance = new \ReflectionProperty( \WP_Entity_Fields_Registry::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
	}

	/**
	 * Read the post summary's form as the editor preloads it.
	 *
	 * @param string $post_type Post type.
	 * @return string[] Field ids, in order.
	 */
	private function get_post_summary_field_ids( string $post_type ): array {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$path    = '/wp/v2/view-config?kind=postType&name=' . $post_type . '&_fields=form';
		$preload = rest_preload_api_request( [], $path );
		return array_map(
			function ( $field ) {
				return is_array( $field ) ? $field['id'] : $field;
			},
			$preload[ $path ]['body']['form']['fields']
		);
	}

	/**
	 * The field sits right after core's date field, and nothing else moves.
	 */
	public function test_updated_date_field_follows_date_in_post_summary() {
		$this->require_entity_fields();
		remove_filter( 'rest_post_dispatch', [ Post_Date::class, 'add_field_to_post_summary' ] );
		$core_ids = $this->get_post_summary_field_ids( 'post' );
		add_filter( 'rest_post_dispatch', [ Post_Date::class, 'add_field_to_post_summary' ], 10, 3 );

		$ids = $this->get_post_summary_field_ids( 'post' );

		$date = array_search( 'date', $core_ids, true );
		array_splice( $core_ids, $date + 1, 0, [ 'newspack_show_updated_date' ] );
		$this->assertSame( $core_ids, $ids );
		$this->assertNotContains( 'newspack_show_updated_date', $this->get_post_summary_field_ids( 'page' ) );
	}

	/**
	 * Without a date field to follow, the field goes last.
	 */
	public function test_updated_date_field_goes_last_without_a_date_field() {
		$this->require_entity_fields();
		add_filter(
			'get_entity_view_config_posttype_post',
			function ( $data ) {
				return $data->remove( [ 'form' => [ 'fields' => [ 'date' ] ] ], \WP_View_Config_Data::LATEST_VERSION );
			}
		);

		$ids = $this->get_post_summary_field_ids( 'post' );

		$this->assertSame( 'newspack_show_updated_date', end( $ids ) );
	}

	/**
	 * A form another plugin emptied reaches the response as an object, and is left alone.
	 */
	public function test_empty_post_summary_form_is_left_alone() {
		$this->require_entity_fields();
		add_filter(
			'get_entity_view_config_posttype_post',
			function ( $data ) {
				return $data->set( [ 'form' => [] ], 1 );
			}
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$path = '/wp/v2/view-config?kind=postType&name=post&_fields=form';

		$preload = rest_preload_api_request( [], $path );

		$this->assertEquals( new \stdClass(), $preload[ $path ]['body']['form'] );
	}
}
